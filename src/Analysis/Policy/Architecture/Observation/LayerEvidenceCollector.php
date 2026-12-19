<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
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
     */
    public function __construct(
        private readonly Closure $layerViolation,
        private readonly Closure $unassignedClass,
        private readonly Closure $layerDeclaration,
        private readonly ArchitecturePolicy $processor,
        private readonly Closure $internalAccess,
    ) {
        $this->memo = new WeakMap();
    }

    /** @return array<string, LayerEvidence> */
    public function collect(AnalysisContext $context): array
    {
        return $this->memo[$context] ??= $this->walk($context);
    }

    /** @return array<string, LayerEvidence> */
    private function walk(AnalysisContext $context): array
    {
        $unassigned = ($this->unassignedClass)();
        if (!$this->hasEnabledConsumer($unassigned)) {
            return [];
        }
        $architecture = $this->preparedArchitecture();
        $views = $architecture->all();
        $edges = (new EdgeEvidenceWalk($architecture, $context))->collect();
        if ($views === []) {
            return [];
        }

        $classes = (new ClassEvidenceWalk($architecture, $context, $unassigned))->collect();
        $results = [];
        foreach ($views as $view) {
            $key = $view->name();
            $results[$key] = self::combine($view, $classes[$key], $edges[$key], \count($views));
        }

        return $results;
    }

    private static function combine(ViewDefinition $architecture, ClassWalkEvidence $classWalk, EdgeWalkEvidence $edgeWalk, int $viewCount): LayerEvidence
    {
        $coverageState = $edgeWalk->coverageState;
        $coverageState['classes'] += $classWalk->uncoveredClasses;
        $coverageState['undecidableOutsidePaths'] = array_diff_key(
            $coverageState['undecidable'],
            $classWalk->undecidableClasses,
        );
        $coverageState['undecidable'] += $classWalk->undecidableClasses;
        $coverageState['doubtedOutsidePaths'] = array_diff_key(
            $coverageState['doubted'],
            $classWalk->doubtedClasses,
        );
        $coverageState['doubted'] += $classWalk->doubtedClasses;

        $symbolSets = $classWalk->symbolSets;
        foreach ($symbolSets as $column => $sets) {
            $symbolSets[$column] = LayerEvidenceTally::mergeSymbols($sets, $edgeWalk->symbolSets[$column]);
        }

        return new LayerEvidence(
            architecture: $architecture,
            forbiddenEdges: $edgeWalk->forbiddenEdges,
            assignedHits: LayerEvidenceTally::mergeHits($classWalk->assignedHits, $edgeWalk->assignedHits),
            symbolSets: $symbolSets,
            shadowEvidence: $classWalk->shadowEvidence,
            unassigned: ['classes' => $classWalk->uncoveredClasses, 'analysed' => $classWalk->analysedDeclarations],
            coverageState: $coverageState,
            excludedNames: $classWalk->excludedNames + $edgeWalk->excludedNames,
            precedenceEvidence: $classWalk->precedenceEvidence,
            assignedClassHits: $classWalk->assignedHits,
            assignments: $classWalk->assignments,
            internalEdges: $edgeWalk->internalEdges,
            viewCount: $viewCount,
        );
    }

    private function hasEnabledConsumer(RuleOptionsInterface $unassigned): bool
    {
        return ($this->layerViolation)()->isEnabled()
            || ($this->internalAccess)()->isEnabled()
            || $unassigned->isEnabled()
            || ($this->layerDeclaration)()->isEnabled();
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
