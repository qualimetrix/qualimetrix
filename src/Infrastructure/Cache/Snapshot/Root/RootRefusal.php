<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

/**
 * @qmx-threshold coupling.cbo 24 -- Physical operations, interrupted reads and publication admission share one set of typed storage refusals.
 */
enum RootRefusal: string
{
    case Absent = 'Snapshot storage has not been initialized.';
    case Incomplete = 'Snapshot initialization may still be in progress. Retry later. If this persists, preserve the directory and choose a different local cache directory with working file locks.';
    case Busy = 'Snapshot storage is busy. Retry later.';
    case Unstable = 'Snapshot directory listings disagreed. Initialization may be incomplete. Preserve the directory and use another local cache directory if this persists.';
    case Frozen = 'Snapshot storage is frozen.';
    case Unsafe = 'Snapshot storage failed its ownership or identity checks.';
    case Invalid = 'Snapshot controls are inconsistent or damaged.';
    case Unavailable = 'Cannot access snapshot storage. Use a local cache directory with working file locks.';
    case Limit = 'Snapshot storage inspection exceeded its limits.';
    case PinConflict = 'The snapshot pin is already in use in this project.';
    case Cancelled = 'Snapshot operation cancelled.';
}
