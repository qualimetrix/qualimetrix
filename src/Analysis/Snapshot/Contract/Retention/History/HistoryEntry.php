<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\History;

use InvalidArgumentException;

final readonly class HistoryEntry
{
    public function __construct(
        public int $order,
        public string $scope,
        public HistoryCategory $category,
        public int $publishedAt,
    ) {
        if ($order < 1 || $scope === '' || $publishedAt < 0) {
            throw new InvalidArgumentException('Invalid snapshot history entry.');
        }
    }
}
