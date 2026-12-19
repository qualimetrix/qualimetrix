<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/** Collects class-side layer evidence from one prepared run. */
final readonly class ClassEvidenceWalk
{
    public function __construct(
        private ViewSet $views,
        private AnalysisContext $context,
        private RuleOptionsInterface $unassignedClass,
    ) {}

    /** @return array<string, ClassWalkEvidence> */
    public function collect(): array
    {
        $tallies = [];
        foreach ($this->views->all() as $view) {
            $tallies[$view->name()] = new ClassEvidenceTally($view, $this->unassignedClass);
        }
        if ($tallies === []) {
            return [];
        }
        foreach ($this->context->metrics->allLogicalClasses() as $classSymbol) {
            foreach ($tallies as $tally) {
                $tally->observe($classSymbol->symbolPath);
            }
        }

        return array_map(static fn(ClassEvidenceTally $tally): ClassWalkEvidence => $tally->evidence(), $tallies);
    }
}
