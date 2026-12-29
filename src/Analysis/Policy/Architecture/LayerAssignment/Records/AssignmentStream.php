<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentDigest;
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

    /**
     * @param iterable<mixed> $records
     * @param (Closure(int):void)|null $checkpoint
     */
    public function decode(iterable $records, int $maxEntries, int $maxBytes, ?Closure $checkpoint = null): DetachedAssignments
    {
        return self::read($records, $maxEntries, $maxBytes, null, $checkpoint);
    }

    public function verifyCandidate(
        iterable $records,
        AssignmentEvidence $acceptedProof,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): AssignmentEvidence {
        $candidate = new AssignmentDigest();
        $restored = self::read($records, $maxEntries, $maxBytes, $candidate, $checkpoint);
        if (!$acceptedProof instanceof DetachedAssignments || !$restored->equivalentTo($acceptedProof, $checkpoint)) {
            throw new UnexpectedValueException('Assignment evidence differs from admission.');
        }
        if (!$acceptedProof->admits($candidate->seal($schedule))) {
            throw new UnexpectedValueException('Unproven assignment records.');
        }
        $checkpoint?->__invoke(0);

        return $restored;
    }

    /**
     * @param iterable<mixed> $records
     * @param (Closure(int):void)|null $checkpoint
     */
    private static function read(
        iterable $records,
        int $maxEntries,
        int $maxBytes,
        ?AssignmentDigest $candidate,
        ?Closure $checkpoint,
    ): DetachedAssignments {
        try {
            return AssignmentPatterns::evaluate(static function () use ($records, $maxEntries, $maxBytes, $candidate, $checkpoint): DetachedAssignments {
                $work = new AssignmentWork($maxEntries, $maxBytes, $checkpoint);
                $input = new AssignmentInput($records, $work, $candidate === null ? null : $candidate->record(...));
                $facts = self::restore($input);
                self::answers($input, $facts, $candidate);
                $input->finish();
                $work->checkMemory();

                return $facts;
            }) ?? throw new UnexpectedValueException('Invalid assignment evidence.');
        } catch (InvalidArgumentException|ValueError) {
            throw new UnexpectedValueException('Invalid assignment evidence.');
        }
    }

    private static function answers(AssignmentInput $input, DetachedAssignments $facts, ?AssignmentDigest $candidate): void
    {
        if ($candidate !== null) {
            $input->consumeAnswers();

            return;
        }
        $facts->validate(static function (array $row) use ($input): void {
            foreach (AssignmentAnswers::records($row) as $expected) {
                $input->expect($expected);
            }
        }, $input->work->checkpoint);
    }

    private static function restore(AssignmentInput $input): DetachedAssignments
    {
        [, $names, $count, $points, $limit] = $input->read('assignments', 4);
        $names = $input->number($names);
        $count = $input->number($count);
        $points = $input->number($points);
        $clauses = MembershipRecords::entryPoints($input, $points);
        [$contexts, $ends, $declarations] = ContextRecords::observed($input, $names, $count, $points);
        $entries = AssignmentView::entryPoints($clauses, $contexts, $ends, $input->positive($limit), $input->work);
        foreach (AssignmentRows::outcomes($entries->outcomes) as $expected) {
            $input->expect($expected);
        }
        $views = ViewRecords::all($input, $declarations, $names, $count);
        // Parent links, completed names and the longest possible active path.
        $input->work->checkMemory(240 * \count($views));
        $parents = array_map(static fn($view): ?string => $view->policy['refines'], $views);
        self::refinements($parents);

        return new DetachedAssignments($contexts, $ends, $views, $entries);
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
