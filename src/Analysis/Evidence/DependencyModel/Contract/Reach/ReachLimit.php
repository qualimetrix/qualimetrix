<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use RuntimeException;

final class ReachLimit extends RuntimeException
{
    /** @param 'work'|'output_bytes'|'preview' $dimension */
    public function __construct(public readonly string $dimension, public readonly int $limit)
    {
        parent::__construct(\sprintf('Reach %s limit exceeded (%d).', $dimension, $limit));
    }
}
