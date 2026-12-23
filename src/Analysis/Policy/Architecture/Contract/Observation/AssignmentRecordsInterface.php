<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

/** Positional owner records. Framing and byte encoding belong to the caller. */
interface AssignmentRecordsInterface
{
    /** @return iterable<list<mixed>> */
    public function encode(AssignmentEvidence $facts): iterable;

    /** @param iterable<mixed> $records */
    public function decode(iterable $records, int $maxEntries, int $maxBytes): AssignmentEvidence;
}
