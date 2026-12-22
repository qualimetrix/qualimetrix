<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Qualimetrix\Core\Pattern\PathPattern;

/** Charge the fingerprint and displayed path exclusions before retention. */
final class ScopeBudget
{
    public function __construct(private int $entries, private int $bytes) {}

    public function display(PathPattern $pattern): ?string
    {
        $definition = $pattern->definition;

        return $this->row($definition->kind->value, ':', $definition->value) ? $definition->display() : null;
    }

    public function row(?string ...$parts): bool
    {
        if ($this->entries < 1) {
            return false;
        }
        --$this->entries;
        foreach ($parts as $part) {
            $size = \strlen($part ?? '');
            if ($size > $this->bytes) {
                return false;
            }
            $this->bytes -= $size;
        }

        return true;
    }
}
