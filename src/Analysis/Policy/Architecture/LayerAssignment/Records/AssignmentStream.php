<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentPatterns;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentRows;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use UnexpectedValueException;
use ValueError;

final class AssignmentStream implements AssignmentRecordsInterface
{
    /** @return iterable<list<mixed>> */
    public function encode(AssignmentEvidence $facts): iterable
    {
        if (!$facts instanceof DetachedAssignments) {
            throw new UnexpectedValueException('Expected detached assignment evidence.');
        }
        foreach ((new AssignmentRows())->metadata($facts) as $record) {
            yield $record;
        }
        foreach ($facts->assignments() as $row) {
            foreach (AssignmentAnswers::records($row) as $record) {
                yield $record;
            }
        }
    }

    /** @param iterable<mixed> $records */
    public function decode(iterable $records, int $maxEntries, int $maxBytes): DetachedAssignments
    {
        try {
            return AssignmentPatterns::evaluate(static fn(): DetachedAssignments => self::restore(
                new AssignmentInput($records, new AssignmentWork($maxEntries, $maxBytes)),
            )) ?? throw new UnexpectedValueException('Invalid assignment evidence.');
        } catch (InvalidArgumentException|ValueError) {
            throw new UnexpectedValueException('Invalid assignment evidence.');
        }
    }

    private static function restore(AssignmentInput $input): DetachedAssignments
    {
        [, $names, $count, $points, $limit] = $input->read('assignments', 4);
        $names = $input->number($names);
        $count = $input->number($count);
        $points = $input->number($points);
        $clauses = [];
        for ($i = 0; $i < $points; ++$i) {
            [, $index, $exclude] = $input->read('entryPoint', 2);
            AssignmentInput::same($index, $i);
            $clauses[] = MembershipRecords::decode($input, $exclude);
        }
        [$contexts, $ends, $declarations] = ContextRecords::observed($input, $names, $count, $points);
        $entries = AssignmentView::entryPoints($clauses, $contexts, $ends, $input->positive($limit), $input->work);
        $views = [];
        foreach (AssignmentRows::outcomes($entries->outcomes) as $expected) {
            $input->expect($expected);
        }
        for ($i = 0; $i < $count; ++$i) {
            [$name, $view] = ViewRecords::decode($input, $declarations, $names);
            AssignmentInput::fresh($views, $name);
            $views[$name] = $view;
        }
        $parents = array_map(static fn($view): ?string => $view->policy['refines'], $views);
        self::refinements($parents);
        $facts = new DetachedAssignments($contexts, $ends, $views, $entries);
        $facts->validate(static function (array $row) use ($input): void {
            foreach (AssignmentAnswers::records($row) as $expected) {
                $input->expect($expected);
            }
        });
        $input->finish();

        return $facts;
    }

    /** @param array<string,string|null> $parents */
    private static function refinements(array $parents): void
    {
        $done = [];
        foreach ($parents as $name => $parent) {
            $path = [$name => true];
            while ($parent !== null && !isset($done[$parent])) {
                AssignmentInput::fresh($path, $parent);
                AssignmentInput::same(\array_key_exists($parent, $parents), true);
                $path[$parent] = true;
                $parent = $parents[$parent];
            }
            $done += $path;
        }
    }

}
