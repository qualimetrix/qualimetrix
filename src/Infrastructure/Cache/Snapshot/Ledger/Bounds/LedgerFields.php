<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/**
 * Scalar bounds shared by the wire reader and the inventory.
 *
 * @qmx-threshold coupling.class-rank 5.055880 -- Proposed, published and decoded rows must enforce identical integer, inode and hex constraints.
 */
final class LedgerFields
{
    public const int MAX_TRANSACTION = 0xfffffffffffe;

    public static function number(mixed $value, int $min = 1, int $max = \PHP_INT_MAX): int
    {
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InvalidLedger();
        }

        return $value;
    }

    public static function inode(mixed $value): int
    {
        if (!\is_int($value) || $value === 0) {
            throw new InvalidLedger();
        }

        return $value;
    }

    public static function hex(mixed $value, int $length = 64): string
    {
        if (!\is_string($value) || \strlen($value) !== $length || preg_match('/\A[0-9a-f]+\z/', $value) !== 1) {
            throw new InvalidLedger();
        }

        return $value;
    }
}
