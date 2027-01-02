<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Generator;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerIndex;
use UnexpectedValueException;

/** @phpstan-import-type AssignmentRow from AssignmentRead */
final readonly class AssignmentIndex
{
    private OwnerIndex $owners;

    /** @param Closure(int):void $checkpoint */
    public function __construct(private Closure $checkpoint)
    {
        $this->owners = new OwnerIndex($checkpoint);
    }

    /** @param AssignmentRow $row */
    public function observe(array $row): void
    {
        $this->owners->observe($row);
    }

    /** @return Generator<int,list<mixed>> */
    public function rows(AssignmentRead $facts): Generator
    {
        ($this->checkpoint)($this->owners->directoryBytes());

        yield from $this->owners->rows($facts->viewNames(), $facts->observedNames(), $facts->metadata(...), $facts->policy(...));
    }

    /** @param iterable<list<mixed>> $stored */
    public function verify(AssignmentRead $facts, iterable $stored): void
    {
        $expected = $this->rows($facts);
        foreach ($stored as $row) {
            if ($row !== $expected->current()) {
                throw new UnexpectedValueException('Owner projection contradicts assignments.');
            }
            $expected->next();
        }
        if ($expected->valid()) {
            throw new UnexpectedValueException('Incomplete owner projection.');
        }
    }
}
