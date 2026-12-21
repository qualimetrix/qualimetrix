<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

final readonly class Decision
{
    /**
     * @param list<array{string, int}> $removals
     * @param list<string> $directories
     */
    private function __construct(
        public ?Refusal $refusal,
        public array $removals,
        public array $directories,
    ) {}

    public static function refused(Refusal $reason): self
    {
        return new self($reason, [], []);
    }

    /**
     * @param list<array{string, int}> $removals
     * @param list<string> $directories
     */
    public static function accepted(array $removals, array $directories): self
    {
        return new self(null, $removals, $directories);
    }
}
