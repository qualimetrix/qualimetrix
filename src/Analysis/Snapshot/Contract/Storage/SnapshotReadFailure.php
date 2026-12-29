<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use RuntimeException;

/** Storage refused a deferred read after selection. Never refresh this answer. */
final class SnapshotReadFailure extends RuntimeException {}
