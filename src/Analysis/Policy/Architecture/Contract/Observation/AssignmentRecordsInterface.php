<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use UnexpectedValueException;

/**
 * Positional owner records. Framing and byte encoding belong to the caller.
 *
 * @phpstan-import-type AssignmentRow from AssignmentRead
 */
interface AssignmentRecordsInterface
{
    /**
     * Each call opens a fresh cursor over the same immutable records.
     * The graph and schedule are borrowed only during admission.
     * During admission the observer receives the same complete rows, in the
     * same order, as AssignmentRead::assignments() on the returned reader.
     * Discard its results if hydration fails.
     *
     * @param Closure():iterable<list<mixed>> $records
     * @param array{bool,bool,list<string>|null} $schedule
     * @param Closure(int):void $checkpoint
     * @param (Closure(AssignmentRow):void)|null $observe
     */
    public function hydrate(
        Closure $records,
        DependencyFactsInterface $graph,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        Closure $checkpoint,
        ?Closure $observe = null,
    ): AssignmentRead;

    /**
     * @param (Closure(AssignmentRow):void)|null $observe Receives assignments in order. Discard on failure.
     *
     * @return iterable<list<mixed>>
     */
    public function encode(AssignmentEvidence $facts, ?Closure $observe = null): iterable;

    /**
     * @param iterable<mixed> $records
     * @param (Closure(int):void)|null $checkpoint Imminent allocation in bytes, or zero to check current usage.
     * @param (Closure(AssignmentRow):void)|null $observe Receives recomputed assignments in order. Discard on failure.
     */
    public function decode(iterable $records, int $maxEntries, int $maxBytes, ?Closure $checkpoint = null, ?Closure $observe = null): AssignmentEvidence;

    /**
     * Creation only. Supply the accepted closed pass from this attempt.
     * As after decode(), call verifyGraph() on the restored evidence with
     * the same schedule, then require exhaustion of the installation reader.
     *
     * @param iterable<mixed> $records
     * @param array{bool, bool, list<string>|null} $schedule
     * @param (Closure(int):void)|null $checkpoint Same budget as decode() and the subsequent verifyGraph().
     *
     * @throws UnexpectedValueException If admission is unavailable or replay disagrees.
     */
    public function verifyCandidate(
        iterable $records,
        AssignmentEvidence $acceptedProof,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
        ?Closure $checkpoint = null,
    ): AssignmentEvidence;
}
