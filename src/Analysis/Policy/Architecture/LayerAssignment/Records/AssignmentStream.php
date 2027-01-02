<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentDigest;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentPatterns;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentRows;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\EntryAssignments;
use Throwable;
use UnexpectedValueException;
use ValueError;

/** @phpstan-import-type AssignmentRow from AssignmentRead */
final class AssignmentStream implements AssignmentRecordsInterface
{
    public function hydrate(
        Closure $records,
        DependencyFactsInterface $graph,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        Closure $checkpoint,
        ?Closure $observe = null,
    ): AssignmentRead {
        try {
            $work = new AssignmentWork($maxEntries, $maxBytes, $checkpoint);
            $input = new AssignmentInput($records(), $work, stored: true);
            $stored = $this->bindStored($input, $records, $graph, $schedule, $maxEntries, $maxBytes, $checkpoint);
            self::admitRows($stored, $input, $observe);

            return $stored;
        } catch (Throwable $failure) {
            if ($failure instanceof AssignmentLimit) {
                $failure = new UnexpectedValueException('Assignment limits exceeded.');
            }
            if (isset($input)) {
                $input->abort($failure);
            }
            throw $failure;
        }
    }

    /**
     * @param Closure():iterable<list<mixed>> $records
     * @param array{bool,bool,list<string>|null} $schedule
     * @param Closure(int):void $checkpoint
     */
    private function bindStored(
        AssignmentInput $input,
        Closure $records,
        DependencyFactsInterface $graph,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        Closure $checkpoint,
    ): StoredAssignments {
        [$contexts, $ends, $views, $entries] = $this->metadata($input);
        $checkpoint(32 * \count($contexts));
        DetachedAssignments::bindUniverse(
            $graph,
            $schedule,
            \count($views),
            array_keys($contexts),
            $ends,
            AssignmentWork::forGraphVerification($maxEntries, $maxBytes, $checkpoint),
        );
        $cursor = static fn(): AssignmentInput => new AssignmentInput($records(), new AssignmentWork($maxEntries, $maxBytes, $checkpoint), stored: true);

        return new StoredAssignments($contexts, $ends, $views, $entries, $cursor, $input->position, $checkpoint);
    }

    /** @param (Closure(AssignmentRow):void)|null $observe */
    private static function admitRows(StoredAssignments $stored, AssignmentInput $input, ?Closure $observe): void
    {
        if ($observe === null) {
            iterator_count($stored->rows($input));

            return;
        }
        foreach ($stored->rows($input) as $row) {
            $observe($row);
            unset($row);
        }
    }

    /** @return array{array<string,ClassContext|null>,array<string,true>,array<string,AssignmentView>,EntryAssignments} */
    private function metadata(AssignmentInput $input): array
    {
        try {
            return AssignmentPatterns::evaluate(fn(): array => $this->restore($input))
                ?? throw new UnexpectedValueException('Invalid assignment metadata.');
        } catch (InvalidArgumentException|ValueError) {
            throw new UnexpectedValueException('Invalid assignment metadata.');
        }
    }

    /**
     * @param (Closure(AssignmentRow):void)|null $observe Receives assignments in order. Discard on failure.
     *
     * @return iterable<list<mixed>>
     */
    public function encode(AssignmentEvidence $facts, ?Closure $observe = null): iterable
    {
        if (!$facts instanceof DetachedAssignments) {
            throw new UnexpectedValueException('Expected detached assignment evidence.');
        }
        foreach ((new AssignmentRows())->metadata($facts) as $record) {
            yield $record;
        }
        foreach ($facts->assignments() as $row) {
            $observe?->__invoke($row);
            foreach (AssignmentAnswers::records($row) as $record) {
                yield $record;
            }
        }
    }

    /**
     * @param iterable<mixed> $records
     * @param (Closure(int):void)|null $checkpoint
     * @param (Closure(AssignmentRow):void)|null $observe Receives recomputed assignments in order. Discard on failure.
     */
    public function decode(iterable $records, int $maxEntries, int $maxBytes, ?Closure $checkpoint = null, ?Closure $observe = null): DetachedAssignments
    {
        return $this->read($records, $maxEntries, $maxBytes, null, $checkpoint, $observe);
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
        $restored = $this->read($records, $maxEntries, $maxBytes, $candidate, $checkpoint);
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
     * @param (Closure(AssignmentRow):void)|null $observe
     */
    private function read(
        iterable $records,
        int $maxEntries,
        int $maxBytes,
        ?AssignmentDigest $candidate,
        ?Closure $checkpoint,
        ?Closure $observe = null,
    ): DetachedAssignments {
        try {
            return AssignmentPatterns::evaluate(function () use ($records, $maxEntries, $maxBytes, $candidate, $checkpoint, $observe): DetachedAssignments {
                $work = new AssignmentWork($maxEntries, $maxBytes, $checkpoint);
                $input = new AssignmentInput($records, $work, $candidate === null ? null : $candidate->record(...));
                $facts = new DetachedAssignments(...$this->restore($input));
                self::answers($input, $facts, $candidate, $observe);
                $input->finish();
                $work->checkMemory();

                return $facts;
            }) ?? throw new UnexpectedValueException('Invalid assignment evidence.');
        } catch (InvalidArgumentException|ValueError) {
            throw new UnexpectedValueException('Invalid assignment evidence.');
        }
    }

    /** @param (Closure(AssignmentRow):void)|null $observe */
    private static function answers(AssignmentInput $input, DetachedAssignments $facts, ?AssignmentDigest $candidate, ?Closure $observe): void
    {
        if ($candidate !== null) {
            $input->consumeAnswers();

            return;
        }
        $facts->validate(static function (array $row) use ($input, $observe): void {
            foreach (AssignmentAnswers::records($row) as $expected) {
                $input->expect($expected);
            }
            $observe?->__invoke($row);
        }, $input->work->checkpoint);
    }

    /** @return array{array<string,ClassContext|null>,array<string,true>,array<string,AssignmentView>,EntryAssignments} */
    private function restore(AssignmentInput $input): array
    {
        [, $names, $count, $points, $limit] = $input->read('assignments', 4);
        $names = $input->number($names);
        $count = $input->number($count);
        $points = $input->number($points);
        $clauses = MembershipRecords::entryPoints($input, $points);
        [$contexts, $ends, $declarations] = ContextRecords::observed($input, $names, $count, $points);
        $entries = AssignmentView::entryPoints($clauses, $contexts, $ends, $input->positive($limit), $input->work, self::storedOutcomes($input));
        self::verifyOutcomes($input, $entries);
        $views = ViewRecords::all($input, $declarations, $names, $count);
        // Parent links, completed names and the longest possible active path.
        $input->work->checkMemory(240 * \count($views));
        $parents = array_map(static fn($view): ?string => $view->policy['refines'], $views);
        self::refinements($parents);

        return [$contexts, $ends, $views, $entries];
    }

    /** @return (Closure(string,int):string)|null */
    private static function storedOutcomes(AssignmentInput $input): ?Closure
    {
        return $input->stored ? static fn(string $name, int $width): string => StoredAssignments::outcomes($input, $name, $width) : null;
    }

    private static function verifyOutcomes(AssignmentInput $input, EntryAssignments $entries): void
    {
        if ($input->stored) {
            return;
        }
        foreach (EntryAssignments::records($entries->outcomes) as $expected) {
            $input->expect($expected);
        }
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
