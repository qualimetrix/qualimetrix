<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Policy\Architecture\View\AssignmentSchedule;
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
    public function collect(?AssignmentSchedule $schedule = null): array
    {
        $tallies = [];
        foreach ($this->views->all() as $view) {
            $tallies[$view->name()] = new ClassEvidenceTally($view, $this->unassignedClass);
        }
        if ($tallies === []) {
            return [];
        }
        $schedule?->beginClasses();
        $paths = [];
        foreach ($this->context->metrics->allLogicalClasses() as $classSymbol) {
            if ($schedule !== null) {
                if ($schedule->reservePath()) {
                    $paths[] = $classSymbol->symbolPath;
                } else {
                    $paths = [];
                    $schedule = null;
                }
            }
            foreach ($tallies as $tally) {
                $tally->observe($classSymbol->symbolPath);
            }
        }

        $evidence = array_map(static fn(ClassEvidenceTally $tally): ClassWalkEvidence => $tally->evidence(), $tallies);
        $schedule?->endClasses($paths);

        return $evidence;
    }
}
