<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Support;

final readonly class ControlCaseOutcome
{
    /**
     * @param list<array{string, ?string, string, ?string, ?string, ?int}> $findings Channel, view, source symbol, canonical target, dependency kind, line.
     * @param list<array<string, mixed>> $diagnostics Published records, in tuple order.
     * @param list<string> $staleEntries Stale audit messages, separate from the current findings.
     * @param array<string, mixed>|null $comparison
     */
    public function __construct(
        public int $exitCode,
        public array $findings,
        public array $diagnostics,
        public array $staleEntries,
        public string $stderr,
        public ?array $comparison = null,
    ) {}
}
