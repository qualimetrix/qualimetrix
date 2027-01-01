<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission;

use RuntimeException;

/**
 * Declines private binding on exhausted work, invalid expansion or incomplete contexts.
 * A collision, invalid tuple or missing metric class can trigger this signal, so callers
 * cannot infer that a larger budget would allow the binding.
 */
final class AssignmentLimit extends RuntimeException
{
    public const int WITNESS = 1;

    public function __construct(string $message = '', public readonly bool $expansionOnly = false, int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
