<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignments;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\UnmatchedTypeWarningInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentReference;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerAssignmentProjection;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementPreparation;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Instance-owned declared-layer policy configuration and prepared state. */
final class ArchitecturePolicy implements ArchitecturePolicyConfiguratorInterface, LayerPolicyPreparationInterface, LayerAssignmentInspectorInterface, UnmatchedTypeWarningInterface
{
    private ?ViewSet $configured = null;

    private ?ViewSet $prepared = null;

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

    public function resolve(ConfigurationDocument $document): ResolvedArchitecturePolicyInterface
    {
        return $this->factory->fromResolved($document->resolved());
    }

    public function replace(ResolvedArchitecturePolicyInterface $policy): void
    {
        $this->reset();
        if (!$policy instanceof \Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult) {
            throw new LogicException('ArchitecturePolicy accepts only a policy resolved by its Architecture factory.');
        }

        $this->configured = $policy->views;
    }

    public function prepare(DependencyGraphInterface $graph, iterable $classUniverse): void
    {
        $this->prepareClasses($graph, $classUniverse);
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
        [$classes, $views, $provisional] = (new ViewBinding($configured))->bindForAssignments(
            $graph,
            $classUniverse,
            $source,
            $unmatchedTypeScope,
            $metricClasses,
        );

        return new AssignmentReference($classes->contextFactory, $views, $provisional);
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     *
     * @return array{ClassSet, ViewSet}
     */
    private function prepareClasses(DependencyGraphInterface $graph, iterable $classUniverse): array
    {
        $this->reset();
        $configured = $this->configured
            ?? throw new LogicException('ArchitecturePolicy::prepare() requires replace() to have been called.');
        $binding = new ViewBinding($configured);
        [$classes, $views, $provisionalViews] = $binding->bind($graph, $classUniverse, $this->install);
        if ($this->hasDeclaredLayers()) {
            $this->movement->acceptHead($graph, $views, $provisionalViews, $binding);
        }
        $this->prepared = $views;

        return [$classes, $views];
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     *
     * @qmx-ignore code-smell.boolean-argument -- policyDisabled is the resolved policy state reported in the immutable assignment, not a behavior switch.
     */
    public function inspect(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        SymbolPath $subject,
        bool $policyDisabled,
    ): LayerAssignments {
        [$classes, $configuration] = $this->prepareClasses($graph, $classUniverse);

        return LayerAssignmentProjection::inspect($configuration, $classes->contextFactory, $classes->classes, $subject, $policyDisabled);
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

    public function reset(): void
    {
        $this->prepared?->abortSchedule();
        $this->movement->reset();
        $this->prepared = null;
    }
}
