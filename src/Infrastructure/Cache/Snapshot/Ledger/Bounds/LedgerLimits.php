<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** Hard representation bounds, independent of the lower admission quotas. */
final class LedgerLimits
{
    public const int PROJECTS = 1_024;
    public const int RECORDS = 10_000;
    public const int RESERVATIONS = 32;
    public const int LINE_BYTES = 2_048;
    public const int DOCUMENT_BYTES = 24 * 1024 * 1024;

    /**
     * Bound and detach direct input before sorting or indexing.
     *
     * @template T of object
     *
     * @param array<mixed> $items
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    public static function copy(array $items, string $type, int $limit): array
    {
        if (\count($items) > $limit || !array_is_list($items)) {
            throw new InvalidLedger();
        }
        $copy = [];
        foreach ($items as $item) {
            if (!$item instanceof $type) {
                throw new InvalidLedger();
            }
            $copy[] = $item;
        }

        return $copy;
    }
}
