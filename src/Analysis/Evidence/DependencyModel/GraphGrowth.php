<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Closure;

/** Heap checks for append-only graph tables. The caller owns the absolute ceiling. */
final readonly class GraphGrowth
{
    /** @param Closure(int):void $checkpoint */
    public function __construct(private Closure $checkpoint) {}

    public function check(int $bytes = 0): void
    {
        ($this->checkpoint)($bytes);
    }

    public function append(int $count): void
    {
        $this->check(self::growth($count, 16));
    }

    public function index(int $count): void
    {
        $this->check(self::growth($count, 40));
    }

    /** @param array<string, array<string, true>> $groups */
    public function spelling(array $groups, string $fold, string $spelling): void
    {
        if (!isset($groups[$fold])) {
            $this->index(\count($groups));
        } elseif (!isset($groups[$fold][$spelling])) {
            $this->index(\count($groups[$fold]));
        } else {
            $this->check();
        }
    }

    // At a power of two Zend can allocate the doubled table while still holding
    // the original. Allow 16 bytes per packed value or a bucket plus hash slot.
    private static function growth(int $count, int $width): int
    {
        return $count >= 8 && ($count & ($count - 1)) === 0 ? $count * 2 * $width + 64 : 0;
    }
}
