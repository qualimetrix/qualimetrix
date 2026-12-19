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
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerAssignmentProjection;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Instance-owned declared-layer policy configuration and prepared state. */
final class ArchitecturePolicy implements ArchitecturePolicyConfiguratorInterface, LayerPolicyPreparationInterface, LayerAssignmentInspectorInterface, UnmatchedTypeWarningInterface
{
    private ?ViewSet $configured = null;

    private ?ViewSet $prepared = null;

    private readonly LayerExpansionStage $expansionStage;

    /**
     * @param ExternalSupertypeSourceInterface|null $install The analysed project's Composer install,
     *                                                       read as data through Architecture's own
     *                                                       supertype port. Null reads as "no install found".
     */
    public function __construct(
        private readonly ArchitectureConfigurationFactory $factory = new ArchitectureConfigurationFactory(),
        ?LayerExpansionStage $expansionStage = null,
        private readonly ?ExternalSupertypeSourceInterface $install = null,
    ) {
        $this->expansionStage = $expansionStage ?? new LayerExpansionStage();
    }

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
        if (!$policy instanceof \Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult) {
            throw new LogicException('ArchitecturePolicy accepts only a policy resolved by its Architecture factory.');
        }

        $this->configured = $policy->views;
        $this->prepared = null;
    }

    public function prepare(DependencyGraphInterface $graph, iterable $classUniverse): void
    {
        $this->prepareClasses($graph, $classUniverse);
    }

    /** @param iterable<SymbolPath> $classUniverse */
    private function prepareClasses(DependencyGraphInterface $graph, iterable $classUniverse): ClassSet
    {
        $this->prepared = null;
        if ($this->configured === null) {
            throw new LogicException('ArchitecturePolicy::prepare() requires replace() to have been called.');
        }

        $configured = $this->configured;

        // Materialised once, before the binding: the universe is read twice
        // from here — once as the set of declarations this run analysed, once
        // as the classes template observation walks — and a generator handed in
        // by a caller would be empty by the second read.
        $analysedClasses = \is_array($classUniverse)
            ? array_values($classUniverse)
            : iterator_to_array($classUniverse, false);

        // The run's single binding point: every reader of a class context,
        // template observation included, runs after this line. The universe
        // goes in with the graph, because a context that knows the graph but
        // not the universe cannot tell an inheritance chain that ended from one
        // that was cut at the edge of the analysed set.
        $contextFactory = new ClassContextFactory();
        $contextFactory->bindExternalSupertypeSource($this->install);
        $contextFactory->bindGraph($graph, $analysedClasses);
        $classes = new ClassSet($analysedClasses, $contextFactory);
        $entries = [];
        foreach ($configured->all() as $view) {
            $entries[$view->name()] = $view->entries();
        }
        $expanded = $this->expansionStage->expand($entries, $classes, $configured->maxExpandedLayers);
        $prepared = [];
        foreach ($configured->all() as $view) {
            $result = $expanded[$view->name()];
            $prepared[] = $view->withExpansion($result->expandedLayers, $result->emptyTemplateNames, $contextFactory);
        }
        $this->prepared = new ViewSet($prepared, $configured->maxExpandedLayers);

        return $classes;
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
        $classes = $this->prepareClasses($graph, $classUniverse);
        $configuration = $this->prepared
            ?? throw new LogicException('ArchitecturePolicy::inspect() reached an unprepared policy after prepare() returned.');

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
        $views = $configuration->all();
        if ($views === []) {
            return null;
        }
        $types = array_merge(...array_map(static fn(ViewDefinition $view): array => $view->namedTypes(), $views));
        $judgement = $views[0]->registry()->contextFactory()->knownTypes()->unmatched($types, $scope);
        if ($judgement->occurrences === [] || $judgement->isJudged()) {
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
        $this->prepared = null;
    }

}
