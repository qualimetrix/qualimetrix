<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotConsumersCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\SnapshotUnreachedCommand;

/** The lazy loader and the container must expose exactly the same graph questions. */
final class GraphCommands
{
    public const array NAMES = [
        'snapshot:graph:deps' => SnapshotDepsCommand::class,
        'snapshot:graph:dependents' => SnapshotDependentsCommand::class,
        'snapshot:graph:path' => SnapshotPathCommand::class,
        'snapshot:graph:consumers' => SnapshotConsumersCommand::class,
        'snapshot:graph:unreached' => SnapshotUnreachedCommand::class,
        'snapshot:graph:edges' => SnapshotEdgesCommand::class,
        'snapshot:graph:cycles' => SnapshotCyclesCommand::class,
    ];
}
