<?php

declare(strict_types=1);

namespace Qualimetrix\Manual;

use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use RuntimeException;
use Throwable;

/** The texts of the manual are missing, unreadable or damaged. */
final class ManualUnavailable extends RuntimeException implements EnvironmentFailureInterface
{
    public static function in(string $directory, string $problem, ?Throwable $previous = null): self
    {
        return new self(\sprintf('Cannot read the manual in "%s": %s', $directory, $problem), 0, $previous);
    }
}
