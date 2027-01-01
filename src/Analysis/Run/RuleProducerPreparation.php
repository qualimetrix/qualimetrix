<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run;

use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\FileSetInspection\FileSetInspectionComposite;
use Qualimetrix\Analysis\Run\FileSetInspection\FileSetSourceRecheck;
use Qualimetrix\Analysis\Run\FileSetInspection\RuleSelectorProducerGate;
use Qualimetrix\Analysis\Run\Movement\MovementComparison;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Observation\RootCheck;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;

/** Coordinates rule-producing preparation while capabilities retain their own state. */
final readonly class RuleProducerPreparation
{
    /**
     * @param RuleSelectorProducerGate $producerGate the one predicate every preparation here is
     *                                               gated on, so that a second way of switching a
     *                                               producer off has one place to be taught. Two
     *                                               preparations asking the selector directly while
     *                                               the file set asked the gate was three answers
     *                                               to one question, and the rule's own
     *                                               `enabled: false` reached none of them. It is
     *                                               the same instance the file set is given, so
     *                                               that one subject has one construction.
     */
    public function __construct(
        private LayerPolicyPreparationInterface $layerPolicyPreparation,
        private CircularDependencyPreparationInterface $circularDependencyPreparation,
        private FileSetInspectionComposite $fileSetInspection,
        private RuleSelectorProducerGate $producerGate,
        public ?MovementComparison $movement = null,
    ) {}

    public function requiredRoots(ChannelPublication $publication, RunConfiguration $configuration): ?RootCheck
    {
        $paths = $this->layerPolicyPreparation->requiredRootPaths();
        if ($paths === []) {
            return null;
        }
        $direction = $this->layerPolicyPreparation->hasDirectionUses()
            && $publication->publishes(ArchitectureChannels::DIRECTION_USE, new FindingChannel(ArchitectureChannels::DIRECTION_USE), SymbolLevel::Project);
        $producer = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;
        $required = $publication->publishes($producer, new FindingChannel(ArchitectureChannels::REQUIRED_ROOT), SymbolLevel::Project);
        $stale = $publication->publishes($producer, new FindingChannel(ArchitectureChannels::STALE_ROOT_EXCEPTION), SymbolLevel::Project);
        if (!$direction && !$required && !$stale) {
            return null;
        }
        $check = new RootCheck($this->layerPolicyPreparation, $paths, $configuration->generatedFilePolicy, $configuration->projectScope->universe->projectRoot);
        if ($direction) {
            $check->observeAssignments()->observeDirections();
        } elseif ($required) {
            $check->observeAssignments();
        }

        return $check;
    }

    public function prepareArchitecture(
        DependencyGraphInterface $graph,
        ProfilerInterface $profiler,
        ?MovementComparison $comparison = null,
        ?ObservedPreparation $observation = null,
    ): ?object {
        $enabled = $comparison !== null;

        // Every producer that reads the prepared policy, not just the first
        // one: `architecture.unassigned-class` used to be a channel of the
        // layer-violation rule and so was covered by asking about that rule
        // alone. As a producer of its own it is not, and asking about one of
        // two left `--only-rule=architecture.unassigned-class` reaching an
        // unprepared policy. The list is the capability's, not the run's.
        foreach (ArchitectureChannels::HEAD_PRODUCERS as $producerRuleName) {
            if (!$this->hasPolicy($producerRuleName)) {
                continue;
            }
            if ($this->producerGate->isEnabled($producerRuleName)) {
                $enabled = true;

                break;
            }
        }

        if (!$enabled) {
            $binding = $this->layerPolicyPreparation->reset();
            $observation?->disabledPolicy($this->layerPolicyPreparation, $binding);

            return null;
        }

        $profiler->start('architecture-prepare', 'pipeline');
        [$paths, $count] = self::collectClassPaths($graph);
        $binding = $this->layerPolicyPreparation->prepare($graph, $paths);
        $observation?->acceptedPolicy($this->layerPolicyPreparation, $binding, $count);
        $profiler->stop('architecture-prepare');
        return $binding;
    }

    private function hasPolicy(string $producer): bool
    {
        return match ($producer) {
            ArchitectureChannels::DIRECTION_USE => $this->layerPolicyPreparation->hasDirectionUses(),
            ArchitectureChannels::CONTRACT_LEAK => $this->layerPolicyPreparation->hasEncapsulation(),
            default => true,
        };
    }

    public function discardArchitecture(?ObservedPreparation $observation): void
    {
        // Observed failures unwind through the invocation's exact generation.
        if ($observation === null) {
            $this->layerPolicyPreparation->reset();
        }
    }

    /** @return list<string> */
    public function architectureGaps(JudgedPopulation $population): array
    {
        return $population->channelsWithDataGaps(ArchitectureChannels::GRAPH_GAP_CHANNELS);
    }

    /**
     * Include isolated declarations and exclude external dependency endpoints.
     *
     * @return array{list<SymbolPath>, int} Logical universe and physical declaration count.
     */
    private static function collectClassPaths(DependencyGraphInterface $graph): array
    {
        $paths = [];
        $declarations = $graph->getClassLikeDeclarations();
        foreach ($declarations as $declaration) {
            $path = $declaration->logical->symbolPath;
            $paths[$path->toCanonical()] = $path;
        }

        return [array_values($paths), \count($declarations)];
    }

    public function prepareCircularDependencies(
        DependencyGraphInterface $graph,
        ProfilerInterface $profiler,
    ): void {
        if (!$this->producerGate->isEnabled(CircularDependencyPreparationInterface::PRODUCER_RULE_NAME)) {
            $this->circularDependencyPreparation->reset();

            return;
        }

        $profiler->start('cycles', 'pipeline');
        $this->circularDependencyPreparation->prepare($graph);
        $profiler->stop('cycles');
    }

    public function unmatchedTypeWarning(ProjectScopeJudgement $scope, ChannelPublication $publication, ?ObservedPreparation $observation): ?string
    {
        $published = $publication->publishes(
            ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME,
            new FindingChannel(ArchitectureChannels::UNMATCHED_TYPE_DIAGNOSTIC_NAME),
            SymbolLevel::Project,
        );
        $observation?->startSchedule($scope);
        if (!$published) {
            return null;
        }

        $observation?->expectQuery();

        return $this->layerPolicyPreparation->notJudgedWarning($scope);
    }

    /**
     * @param list<SplFileInfo> $eligibleFiles
     * @param array<string, RelativePath> $publishedByInput
     * @param array<string, SourceVersionInterface> $expected
     * @param array<string, MatchedSourceVersion> $matches
     *
     * @return array{failures: list<AnalysisFailure>, matchedVersions: array<string, string>}
     */
    public function inspectFiles(array $eligibleFiles, AbsolutePath $projectRoot, array $publishedByInput, array $expected, array $matches): array
    {
        $recheck = FileSetSourceRecheck::begin($expected, $matches);
        $failures = $this->fileSetInspection->inspect(
            $eligibleFiles,
            $projectRoot,
            $publishedByInput,
            $recheck,
        );

        return ['failures' => $failures, 'matchedVersions' => $recheck?->remaining() ?? []];
    }
}
