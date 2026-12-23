<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use WeakMap;

/** Collects and memoizes one run's class-side and edge-side layer evidence. */
final class LayerEvidenceCollector
{
    /** @var WeakMap<AnalysisContext, array<string, LayerEvidence>> */
    private WeakMap $memo;

    /**
     * The collector outlives a command invocation. Resolve its inputs on each
     * new context so a previous invocation cannot mute a newly enabled rule.
     *
     * @param Closure(): RuleOptionsInterface $layerViolation
     * @param Closure(): RuleOptionsInterface $unassignedClass
     * @param Closure(): RuleOptionsInterface $layerDeclaration
     * @param Closure(): RuleOptionsInterface $internalAccess
     * @param Closure(): RuleOptionsInterface $groupCycle
     */
    public function __construct(
        private readonly Closure $layerViolation,
        private readonly Closure $unassignedClass,
        private readonly Closure $layerDeclaration,
        private readonly ArchitecturePolicy $processor,
        private readonly Closure $internalAccess,
        private readonly Closure $groupCycle,
    ) {
        $this->memo = new WeakMap();
    }

    /** @return array<string, LayerEvidence> */
    public function collect(AnalysisContext $context): array
    {
        return $this->memo[$context] ??= $this->walk($context);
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
        $producers = array_keys(array_filter([
            ArchitectureChannels::PRODUCER_RULE_NAME => ($this->layerViolation)()->isEnabled(),
            ArchitectureChannels::INTERNAL_ACCESS => ($this->internalAccess)()->isEnabled(),
            ArchitectureChannels::GROUP_CYCLE => ($this->groupCycle)()->isEnabled(),
        ]));
        if ($architecture === null && $producers === [] && !$unassigned->isEnabled() && !($this->layerDeclaration)()->isEnabled()) {
            return [];
        }
        $architecture ??= $this->preparedArchitecture();
        $views = $architecture->all();
        if ($views === []) {
            return [];
        }

        $schedule = $architecture->beginEvidence($context->projectScope, $context->executionIdentity);
        $edges = (new EdgeEvidenceWalk($architecture, $context, $producers))->collect();
        $classes = (new ClassEvidenceWalk($architecture, $context, $unassigned))->collect($schedule);
        $results = [];
        foreach ($views as $view) {
            $key = $view->name();
            $results[$key] = new LayerEvidence($view, $classes[$key], $edges[$key], \count($views));
        }

        $schedule?->endEvidence();

        return $results;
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
