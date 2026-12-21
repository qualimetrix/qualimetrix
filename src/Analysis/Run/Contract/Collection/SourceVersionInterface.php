<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

/** Immutable, serializable expectation for one published file. */
interface SourceVersionInterface
{
    public function matches(string $bytes): bool;

    public function key(): string;
}
