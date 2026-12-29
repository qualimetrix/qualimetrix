<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use RuntimeException;

/** A refused image transfer must not interrupt the analysis producing its rows. */
final class ImageWriteFailure extends RuntimeException {}
