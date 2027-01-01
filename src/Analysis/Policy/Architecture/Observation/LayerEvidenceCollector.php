<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionWalk;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use WeakMap;

/** Collects and memoizes one run's class-side and edge-side layer evidence. */
final class LayerEvidenceCollector
{
    /** @var WeakMap<AnalysisContext, array<string, LayerEvidence>> */
    private WeakMap $memo;
    /** @var WeakMap<AnalysisContext, DirectionWalk> */
    private WeakMap $directions;

    /**
     * The collector outlives a command invocation. Resolve its inputs on each
     * new context so a previous invocation cannot mute a newly enabled rule.
     *
     * @param Closure(): RuleOptionsInterface $layerViolation
     * @param Closure(): RuleOptionsInterface $unassignedClass
     * @param Closure(): RuleOptionsInterface $layerDeclaration
     * @param Closure(): RuleOptionsInterface $internalAccess
     * @param Closure(): RuleOptionsInterface $groupCycle
     * @param Closure(): RuleOptionsInterface $contractLeak
     */
    public function __construct(
        private readonly Closure $layerViolation,
        private readonly Closure $unassignedClass,
        private readonly Closure $layerDeclaration,
        private readonly ArchitecturePolicy $processor,
        private readonly Closure $internalAccess,
        private readonly Closure $groupCycle,
        private readonly Closure $contractLeak,
    ) {
        $this->memo = new WeakMap();
        $this->directions = new WeakMap();
    }

    /** @return array<string, LayerEvidence> */
    public function collect(AnalysisContext $context, ?string $producer = null): array
    {
        if ($producer === ArchitectureChannels::CONTRACT_LEAK && !$this->processor->hasEncapsulation()) {
            return [];
        }
        return $this->memo[$context] ??= $this->walk($context);
    }

    public function requiredRoots(AnalysisContext $context): ?RequiredRootEvidence
    {
        return $context->dependencyGraph === null ? null : $this->processor->requiredRootEvidence($context->dependencyGraph);
    }

    public function directions(AnalysisContext $context): ?DirectionWalk
    {
        if (!$this->processor->hasDirectionUses()) {
            return null;
        }
        // Complete the ordinary observation schedule before proving any endpoint.
        $views = $this->reachViews($context);
        $walk = $this->directions[$context] ?? new DirectionWalk($views);
        $walk->collect($context, $this->requiredRoots($context));
        return $walk;
    }

    public function reachViews(AnalysisContext $context): ViewSet
    {
        $views = $this->preparedArchitecture();
        if ($views->all() !== []) {
            $this->memo[$context] ??= $this->walk($context, $views);
        }

        return $views;
    }

    /** @return array<string, LayerEvidence> */
    private function walk(AnalysisContext $context, ?ViewSet $architecture = null): array
    {
        $unassigned = ($this->unassignedClass)();
        $producers = $this->edgeProducers();
        if ($architecture === null && $producers === [] && !$unassigned->isEnabled() && !($this->layerDeclaration)()->isEnabled()) {
            return [];
        }
        $architecture ??= $this->preparedArchitecture();
        $views = $architecture->all();
        if ($views === []) {
            return [];
        }

        $schedule = $architecture->beginEvidence($context->projectScope, $context->executionIdentity);
        $directions = $this->beginDirections($context, $architecture);
        $edges = (new EdgeEvidenceWalk($architecture, $context, $producers))->collect($directions);
        $classes = (new ClassEvidenceWalk($architecture, $context, $unassigned))->collect($schedule);
        $results = [];
        foreach ($views as $view) {
            $key = $view->name();
            $results[$key] = new LayerEvidence($view, $classes[$key], $edges[$key], \count($views));
        }

        $schedule?->endEvidence();

        return $results;
    }

    private function beginDirections(AnalysisContext $context, ViewSet $architecture): ?DirectionWalk
    {
        if (!$this->processor->hasDirectionUses() || $this->requiredRoots($context)?->directionScope === null) {
            return null;
        }
        return $this->directions[$context] = new DirectionWalk($architecture);
    }

    /** @return list<string> */
    private function edgeProducers(): array
    {
        return array_keys(array_filter([
            ArchitectureChannels::PRODUCER_RULE_NAME => ($this->layerViolation)()->isEnabled(),
            ArchitectureChannels::INTERNAL_ACCESS => ($this->internalAccess)()->isEnabled(),
            ArchitectureChannels::CONTRACT_LEAK => $this->processor->hasEncapsulation() && ($this->contractLeak)()->isEnabled(),
            ArchitectureChannels::GROUP_CYCLE => ($this->groupCycle)()->isEnabled(),
        ]));
    }

    private function preparedArchitecture(): ViewSet
    {
        return $this->processor->getPreparedConfiguration()
            ?? throw new LogicException(
                'LayerEvidenceCollector::collect() reached an unprepared ArchitecturePolicy. The layer verdicts'
                . ' read a configuration prepared for the run; a producer whose policy was never prepared must be'
                . ' left out of the selection, not asked for evidence.',
            );
    }
}
