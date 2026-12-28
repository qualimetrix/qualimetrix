<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use UnexpectedValueException;

/** Positional owner records. Framing and byte encoding belong to the caller. */
interface AssignmentRecordsInterface
{
    /** @return iterable<list<mixed>> */
    public function encode(AssignmentEvidence $facts): iterable;

    /** @param iterable<mixed> $records */
    public function decode(iterable $records, int $maxEntries, int $maxBytes): AssignmentEvidence;

    /**
     * Creation only. Supply the accepted closed pass from this attempt.
     * As after decode(), call verifyGraph() on the restored evidence with
     * the same schedule, then require exhaustion of the installation reader.
     *
     * @param iterable<mixed> $records
     * @param array{bool, bool, list<string>|null} $schedule
     *
     * @throws UnexpectedValueException If admission is unavailable or replay disagrees.
     */
    public function verifyCandidate(
        iterable $records,
        AssignmentEvidence $acceptedProof,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
    ): AssignmentEvidence;
}
