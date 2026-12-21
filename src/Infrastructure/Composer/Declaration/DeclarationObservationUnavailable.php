<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration;

use RuntimeException;

/** The reference cannot obtain an answer bound to its original interval. */
final class DeclarationObservationUnavailable extends RuntimeException {}
