<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use RuntimeException;
use Throwable;

final class RootFailure extends RuntimeException
{
    public function __construct(public readonly RootRefusal $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason->value, 0, $previous);
    }
}
