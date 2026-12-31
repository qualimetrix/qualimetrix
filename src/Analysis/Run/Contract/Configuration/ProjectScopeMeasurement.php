<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Configuration;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\SuppressionBinding\ValueScopeJudgement;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Core\Path\AbsolutePath;

/**
 * Current selection and verdict over one captured source universe.
 *
 * @qmx-threshold coupling.cbo 21 -- Final publication and capture share the measured paths, reasons and judgement. The extra reader keeps the original verdict attached to its universe.
 */
final readonly class ProjectScopeMeasurement
{
    private ?ValueScopeJudgement $valueScopeJudgement;
    private ProjectSourceSelection $selection;

    /** @var list<AbsolutePath> */
    public array $paths;

    /**
     * @param list<AbsolutePath>|ProjectSourceSelection $paths
     * @param list<string> $uncoveredRoots
     * @param list<ProjectScopeReason> $measuredReasons
     * @param list<string> $installedConfigurationSources `describe()` of each configuration source
     *                                                    established as installed by Composer
     */
    public function __construct(
        public ProjectScopeUniverse $universe,
        array|ProjectSourceSelection $paths,
        private ProjectScopeState $scopeState,
        public array $uncoveredRoots,
        private ?ProjectScopeJudgement $judgement = null,
        private array $measuredReasons = [],
        public array $installedConfigurationSources = [],
    ) {
        $this->selection = \is_array($paths) ? new ProjectSourceSelection($paths) : $paths;
        $this->paths = $this->selection->paths;
        $this->valueScopeJudgement = $judgement !== null
            ? new ValueScopeJudgement(
                $universe->projectRoot->value(),
                $universe->manifestFacts->psr4Roots(),
                array_map(static fn(AbsolutePath $path): string => $path->value(), $this->paths),
                $universe->namespaceMapUsable,
                $judgement,
            )
            : null;
    }

    public function state(): ProjectScopeState
    {
        return $this->scopeState;
    }

    public function judgement(): ProjectScopeJudgement
    {
        return $this->judgement ?? throw new LogicException('Project scope has not been measured against discovered files');
    }

    public function hasConsistentInstalledSources(): bool
    {
        return $this->installedConfigurationSources === $this->judgement()->installedConfigurationSources();
    }

    public function valueScopeJudgement(): ValueScopeJudgement
    {
        return $this->valueScopeJudgement ?? throw new LogicException('Value scope requires measured project scope');
    }

    /** @return list<ProjectScopeReason> */
    public function reasons(): array
    {
        return array_values([...$this->universe->reasons, ...$this->measuredReasons]);
    }

    /** @return iterable<ProjectScopeReason> Both sets without allocating a combined list. */
    public function reasonEntries(): iterable
    {
        foreach ([$this->universe->reasons, $this->measuredReasons] as $reasons) {
            foreach ($reasons as $reason) {
                yield $reason;
            }
        }
    }

    /** @param list<string> $namespaceHeads */
    public function withDiscoveredFiles(DiscoveredProjectFiles $files, array $namespaceHeads = []): self
    {
        $facts = $files->scopeFacts;
        $pathsMissing = $facts->pathsNarrowed();
        $unknownDenominator = $facts->denominatorUnknown();
        $codeMissing = $facts->missingFiles() > 0;
        $state = $this->measuredState($codeMissing, $unknownDenominator);
        $selectorDoors = self::selectorDoorsFor($pathsMissing, $unknownDenominator, $this->measuredState($pathsMissing, $unknownDenominator));
        [$selectors, $selectorReasons, $excludeDoors] = self::selectorMeasurements($files, $selectorDoors, $this->installedConfigurationSources);
        $namespaceDoors = [...$selectorDoors, ...$facts->absentCodeDoors(), ...$excludeDoors];
        $reasons = [...$selectorReasons, ...$this->selectionReasons($files, $codeMissing, $unknownDenominator)];

        return new self(
            $this->universe,
            $this->selection,
            $state,
            $codeMissing ? $this->universe->uncoveredBy($this->paths) : [],
            new ProjectScopeJudgement(
                self::uniqueDoors($namespaceDoors),
                self::uniqueDoors($selectorDoors),
                $selectors,
                $facts->removedCode,
                $this->installedConfigurationSources,
                $this->captureHeads($namespaceHeads),
                $this->selection->proof($state, $this->universe, $files),
            ),
            $reasons,
            $this->installedConfigurationSources,
        );
    }

    /**
     * @param list<string> $heads
     *
     * @return array{declared: bool, available: array<string, bool>}|null
     */
    private function captureHeads(array $heads): ?array
    {
        if ($heads === []) {
            return null;
        }
        return [
            'declared' => $this->universe->namespaceMapUsable,
            'available' => ValueScopeJudgement::availableHeads(
                $heads,
                $this->universe->projectRoot->value(),
                $this->universe->manifestFacts->psr4Roots(),
                array_map(static fn(AbsolutePath $path): string => $path->value(), $this->paths),
            ),
        ];
    }

    private function measuredState(bool $hasMissingPaths, bool $hasUnknownDenominator): ProjectScopeState
    {
        $sourceIncomplete = \in_array($this->scopeState, [ProjectScopeState::Unknown, ProjectScopeState::Unmeasured], true);

        return match (true) {
            $hasUnknownDenominator => ProjectScopeState::Unknown,
            $hasMissingPaths => ProjectScopeState::Narrowed,
            $sourceIncomplete && !$this->universe->containsProjectRoot($this->paths) => ProjectScopeState::Unmeasured,
            $sourceIncomplete => ProjectScopeState::Unknown,
            default => ProjectScopeState::Covered,
        };

    }

    /** @return list<ProjectScopeDoor> */
    private static function selectorDoorsFor(bool $hasMissingPaths, bool $hasUnknownDenominator, ProjectScopeState $state): array
    {
        $selectorDoors = [];
        if ($hasMissingPaths) {
            $selectorDoors[] = ProjectScopeDoor::Paths;
        }
        if ($hasUnknownDenominator || $state === ProjectScopeState::Unmeasured) {
            $selectorDoors[] = ProjectScopeDoor::UnknownUniverse;
        }

        return $selectorDoors;
    }

    /**
     * @param list<ProjectScopeDoor> $selectorDoors
     * @param list<string> $installedSources
     *
     * @return array{list<ExcludeSelectorVerdict>, list<ProjectScopeReason>, list<ProjectScopeDoor>}
     */
    private static function selectorMeasurements(DiscoveredProjectFiles $files, array $selectorDoors, array $installedSources): array
    {
        $namespaceDoors = [];
        $reasons = [];
        $selectors = [];
        foreach ($files->selectorVerdicts as $selector) {
            if ($selector->phpEvidence !== null) {
                $namespaceDoors[] = ProjectScopeDoor::Exclude;
                $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::Exclude, [
                    'selector' => $selector->display,
                    'removedEntries' => \count($selector->removedEntries),
                    'evidence' => $selector->phpEvidence,
                ]);
            }
            if ($selectorDoors !== []) {
                $selector = $selector->withoutSelectorJudgement();
            }
            if ($selector->writers()->writtenOnlyBy($installedSources)) {
                $selector = $selector->withInstalledWriter();
            }
            if ($selector->coveredByOtherSource()) {
                $reasons[] = self::otherSourceReason($selector);
            }
            $selectors[] = $selector;
        }

        return [$selectors, [...$reasons, ...self::installedWriterReasons($selectors)], $namespaceDoors];
    }

    /**
     * One reason per installed file that wrote a selector left unjudged for it.
     *
     * @param list<ExcludeSelectorVerdict> $selectors
     *
     * @return list<ProjectScopeReason>
     */
    private static function installedWriterReasons(array $selectors): array
    {
        $sources = [];
        foreach ($selectors as $selector) {
            if ($selector->withheldForInstalledWriter()) {
                $sources = [...$sources, ...array_map(static fn($origin): string => $origin->describe(), $selector->writers()->origins)];
            }
        }

        return array_map(ProjectScopeReason::installedConfiguration(...), array_values(array_unique($sources)));
    }

    private static function otherSourceReason(ExcludeSelectorVerdict $selector): ProjectScopeReason
    {
        $sources = array_map(static fn($source): string => $source->describe(), $selector->coveredBySources);
        return new ProjectScopeReason(ProjectScopeReasonKind::Exclude, [
            'selector' => $selector->display,
            'coveredBy' => $selector->coveredBy ?? throw new LogicException('Other-source verdict requires a hider'),
            'sources' => $sources,
            'rerun' => 'Rerun without the exclude from ' . implode(', ', $sources) . ' to judge this selector.',
        ]);
    }

    /** @return list<ProjectScopeReason> */
    private function selectionReasons(DiscoveredProjectFiles $files, bool $hasMissingPaths, bool $hasUnknownDenominator): array
    {
        $facts = $files->scopeFacts;
        $reasons = [];
        if ($facts->generatedExcluded > 0) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::Generated, ['removedFiles' => $facts->generatedExcluded]);
        }
        if ($facts->namedFilesOnly && $hasMissingPaths) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::ExplicitFiles, [
                'namedFiles' => \count($this->paths),
                'missingFiles' => $facts->missingFiles(),
            ]);
        }
        if ($hasUnknownDenominator) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::UnlistableOutsidePaths, [
                'unlistable' => array_map(static fn($path): string => $path->value(), $facts->unlistableOutside),
                'hidden' => array_map(static fn($path): string => $path->value(), $facts->hiddenOutsideDirectories),
            ]);
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::IncompleteUniverse, ['source' => 'project-tree']);
        }

        return $reasons;
    }

    /** @param list<ProjectScopeDoor> $doors
     * @return list<ProjectScopeDoor>
     */
    private static function uniqueDoors(array $doors): array
    {
        return array_values(array_column($doors, null, 'value'));
    }

    /**
     * A wider final path cannot reopen a closed gate. Only captured path facts are used.
     *
     * @param list<AbsolutePath> $finalPaths
     */
    public function narrowTo(array $finalPaths): self
    {
        $uncovered = $this->universe->uncoveredBy($finalPaths);
        return new self(
            $this->universe,
            $this->selection->narrowTo($finalPaths),
            $this->scopeState->narrowed($this->universe, $finalPaths, $uncovered),
            $uncovered,
            installedConfigurationSources: $this->installedConfigurationSources,
        );
    }
}
