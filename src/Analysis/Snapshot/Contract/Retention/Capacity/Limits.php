<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity;

use InvalidArgumentException;

final readonly class Limits
{
    public function __construct(
        public Budget $project,
        public Budget $root,
        public int $directories,
        public int $protectedDirectories,
        public int $maxRecordBytes,
    ) {
        if ($protectedDirectories < 0 || $protectedDirectories >= $directories || !$project->fitsWithin($root)) {
            throw new InvalidArgumentException('Inconsistent snapshot project and root limits.');
        }
        if ($maxRecordBytes < 1 || $maxRecordBytes > $project->bytes - $project->protectedBytes
            || $maxRecordBytes > $root->bytes - $root->protectedBytes) {
            throw new InvalidArgumentException('Snapshot limits must allow a maximum automatic publication.');
        }
    }
}
