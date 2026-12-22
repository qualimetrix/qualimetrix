<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission;

use RuntimeException;

/**
 * Declines private binding on exhausted work or invalid expansion.
 * A collision or invalid tuple can also trigger this signal, so callers
 * cannot infer that a larger budget would allow the binding.
 */
final class AssignmentLimit extends RuntimeException {}
