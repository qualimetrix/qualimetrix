<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentReference;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementPreparation;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;
use stdClass;
use WeakReference;

/**
 * Instance-owned declared-layer policy configuration and prepared state.
 *
 * @qmx-threshold coupling.instability 0.85 -- External readers use the contracts this service implements, so only the owning capability counts as incoming.
 */
final class ArchitecturePolicy implements ArchitecturePolicyConfiguratorInterface, LayerPolicyPreparationInterface, LayerAssignmentInspectorInterface, AssignmentCaptureInterface
{
    private ?ViewSet $configured = null;

    private ?ViewSet $prepared = null;
    /** @var WeakReference<DependencyGraphInterface>|null */
    private ?WeakReference $preparedGraph = null;
    private ?object $binding = null;
    private ?RequiredRootEvidence $roots = null;
    /** @var array<string,true> */
    private array $provisional = [];

    /**
     * @param ExternalSupertypeSourceInterface|null $install The analysed project's Composer install,
     *                                                       read as data through Architecture's own
     *                                                       supertype port. Null reads as "no install found".
     */
    public function __construct(
        private readonly ArchitectureConfigurationFactory $factory = new ArchitectureConfigurationFactory(),
        private readonly ?ExternalSupertypeSourceInterface $install = null,
        private readonly MovementPreparation $movement = new MovementPreparation(),
    ) {}

    public function hasDeclaredLayers(): bool
    {
        return $this->configured !== null && $this->configured->all() !== [];
    }

    public function configuredViews(): ViewSet
    {
        return $this->configured ?? throw new LogicException('ArchitecturePolicy::configuredViews() requires replace() to have been called.');
    }

    public function hasEncapsulation(): bool
    {
        return array_any($this->configured?->all() ?? [], static fn($view): bool => $view->hasEncapsulation);
    }

    public function requiredRootPaths(): array
    {
        $paths = [];
        foreach ($this->configured?->all() ?? [] as $view) {
            $paths += $view->declarations->requiredRoots->roots;
        }

        return array_keys($paths);
    }

    public function finishRequiredRoots(object $binding, RequiredRootEvidence $evidence): void
    {
        if ($binding !== $this->binding || $this->prepared === null || $this->roots !== null) {
            throw new LogicException('Required roots need a current, unfinished architecture preparation.');
        }
        $this->roots = $evidence;
    }

    public function requiredRootEvidence(DependencyGraphInterface $graph): ?RequiredRootEvidence
    {
        return $this->preparedGraph?->get() === $graph ? $this->roots : null;
    }

    public function resolve(ConfigurationDocument $document): ResolvedArchitecturePolicyInterface
    {
        return $this->factory->fromResolved($document->resolved());
    }

    public function replace(ResolvedArchitecturePolicyInterface $policy): void
    {
        $this->reset();
        $this->configured = $this->factory->viewsOf($policy);
    }

    /** @phpstan-impure */
    public function prepare(DependencyGraphInterface $graph, iterable $classUniverse): object
    {
        $this->prepareClasses($graph, $classUniverse, $this->install);

        return $this->binding = new stdClass();
    }

    /**
     * The same preparation for classes that exist by name.
     *
     * @param list<SymbolPath> $classUniverse
     * @param array<string, true> $stated the classes whose parents, interfaces and attributes the graph holds whole
     */
    public function prepareHypothetical(
        DependencyGraphInterface $graph,
        array $classUniverse,
        array $stated,
        ExternalSupertypeSourceInterface $packages,
    ): ViewSet {
        return $this->prepareClasses($graph, $classUniverse, $packages, $stated);
    }

    public function isConfigured(): bool
    {
        return $this->configured !== null;
    }

    public function isCurrentBinding(object $binding): bool
    {
        return $this->binding === $binding;
    }

    public function usesInstall(ExternalSupertypeSourceInterface $source): bool
    {
        return $this->install === $source;
    }

    public function captureAssignments(
        object $binding,
        DependencyGraphInterface $graph,
        ExternalSupertypeSourceInterface $source,
        ProjectScopeJudgement $scope,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
    ): ?AssignmentEvidence {
        if ($this->configured === null || $this->install === null || !$this->isCurrentBinding($binding)) {
            return null;
        }
        if ($this->prepared !== null && $this->preparedGraph?->get() !== $graph) {
            return null;
        }
        $capture = AssignmentBinding::forReference($this->configured, $this->prepared, $this->provisional);
        $result = $capture->capture($graph, $source, $scope, $schedule, $maxEntries, $maxBytes);

        return $this->binding === $binding ? $result : null;
    }

    public function usesConfiguration(ResolvedArchitecturePolicyInterface $resolved): bool
    {
        return $this->configured === $this->factory->viewsOf($resolved);
    }

    public function startAssignmentSchedule(object $binding, ProjectScopeJudgement $scope, int $limit): bool
    {
        return $this->binding === $binding && $this->prepared?->startSchedule($scope, $limit) === true;
    }

    /** @return array{queried: bool, paths: list<SymbolPath>|null}|null */
    public function finishAssignmentSchedule(object $binding, ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?array
    {
        if ($this->binding !== $binding || $this->prepared === null) {
            return null;
        }
        $schedule = $this->prepared->finishSchedule($scope, $identity);
        if ($schedule === null || ($schedule['paths'] === null) !== ($this->prepared->all() === [])) {
            return null;
        }

        return $schedule;
    }

    /**
     * Only after live consumers finish and outside any Movement install comparison.
     *
     * @param iterable<SymbolPath> $classUniverse
     * @param ProjectScopeJudgement|null $unmatchedTypeScope Null only when the early query did not run.
     * @param iterable<SymbolPath> $metricClasses Logical classes in the accepted walk's order.
     */
    public function assignmentReference(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        ?ExternalSupertypeSourceInterface $source,
        ?ProjectScopeJudgement $unmatchedTypeScope,
        iterable $metricClasses,
    ): AssignmentReference {
        $configured = $this->configured ?? throw new LogicException('Assignment reference requires a configured policy.');

        return AssignmentBinding::forReference($configured)->reference(
            $graph,
            $classUniverse,
            $source,
            $unmatchedTypeScope,
            $metricClasses,
        );
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     * @param array<string, true>|null $stated
     */
    private function prepareClasses(DependencyGraphInterface $graph, iterable $classUniverse, ?ExternalSupertypeSourceInterface $source, ?array $stated = null): ViewSet
    {
        $this->reset();
        $configured = $this->configured
            ?? throw new LogicException('ArchitecturePolicy::prepare() requires replace() to have been called.');
        $assignments = AssignmentBinding::prepare($configured, $graph, $classUniverse, $source, $stated);
        $views = $assignments->accepted;
        \assert($views !== null);
        if ($this->hasDeclaredLayers()) {
            $this->movement->acceptHead($graph, $views, $assignments->provisional, $assignments->binding);
        }
        $this->prepared = $views;
        $this->preparedGraph = WeakReference::create($graph);
        $this->provisional = $assignments->provisional;

        return $views;
    }

    public function getPreparedConfiguration(): ?ViewSet
    {
        return $this->prepared;
    }

    public function notJudgedWarning(ProjectScopeJudgement $scope): ?string
    {
        $configuration = $this->prepared
            ?? throw new LogicException('ArchitecturePolicy::notJudgedWarning() requires prepare() to have been called.');
        $judgement = $configuration->unmatchedTypes($scope);
        if ($judgement === null || $judgement->occurrences === [] || $judgement->isJudged()) {
            return null;
        }

        $reasons = [];
        if ($judgement->withheldBy !== []) {
            $reasons[] = 'project scope is narrowed by ' . implode(', ', array_map(
                static fn($door): string => $door->value,
                $judgement->withheldBy,
            ));
        }
        if (!$judgement->installConsulted) {
            $reasons[] = 'the project Composer install was not read';
        }

        return \sprintf(
            'Architecture unmatched type names were not judged: %s.',
            implode('; ', $reasons),
        );
    }

    /** @phpstan-impure */
    public function reset(): object
    {
        $this->prepared?->abortSchedule();
        $this->movement->reset();
        $this->prepared = null;
        $this->roots = null;
        $this->preparedGraph = null;
        $this->provisional = [];

        return $this->binding = new stdClass();
    }
}
