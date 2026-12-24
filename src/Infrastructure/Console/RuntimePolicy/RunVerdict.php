<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

/** How a run ends, and the lines that name what decided it. */
final readonly class RunVerdict
{
    /** @param list<string> $explanation plain-text lines; empty when the report already explains the exit code */
    public function __construct(
        public int $exitCode,
        public array $explanation = [],
    ) {}
}
