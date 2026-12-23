<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\EntryCriteria;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use UnexpectedValueException;

/** The observation allowance covers evaluation even when the live producer was disabled. */
final readonly class EntryAssignments
{
    /** @var list<array{membership:array<string,mixed>,exclude:array<string,mixed>|null}> */
    public array $criteria;
    /** @var array<string,string> */
    public array $outcomes;

    /**
     * @param list<MembershipSpec> $clauses
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $ends
     */
    public function __construct(array $clauses, array $contexts, array $ends, public int $maxReachWork, AssignmentWork $work)
    {
        $criteria = $outcomes = [];
        if ($clauses !== []) {
            $names = \count($contexts) - \count($ends);
            $work->reserve($names, 2); // Ordered declaration index and compact answer map.
            $work->reserve(\count($clauses), 1 + $names);
            $work->bytes(\count($clauses), $names);
            $membership = new MembershipWork($work);
            foreach ($clauses as $clause) {
                $membership->criteria($clause, $names);
                $criteria[] = AssignmentView::membership($clause, $work);
            }
            $declarations = array_diff_key($contexts, $ends);
            ksort($declarations, \SORT_STRING);
            foreach ($declarations as $name => $context) {
                if ($context === null) {
                    throw new UnexpectedValueException('Missing entry context.');
                }
                $outcomes[$name] = EntryCriteria::outcomes($context, $clauses);
            }
        }
        $this->criteria = $criteria;
        $this->outcomes = $outcomes;
    }
}
