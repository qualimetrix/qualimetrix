<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Complexity\Npath;

/** Common saturation boundary for expression sums, statement products and their display. */
final class NpathArithmetic
{
    public const int LIMIT = 1_000_000_000;

    private function __construct() {}

    public static function add(int ...$values): int
    {
        $sum = 0;

        foreach ($values as $value) {
            if ($value >= self::LIMIT - $sum) {
                return self::LIMIT;
            }

            $sum += $value;
        }

        return $sum;
    }

    public static function multiply(int $left, int $right): int
    {
        if ($left === 0 || $right === 0) {
            return 0;
        }

        if ($left > intdiv(self::LIMIT, $right)) {
            return self::LIMIT;
        }

        return $left * $right;
    }
}
