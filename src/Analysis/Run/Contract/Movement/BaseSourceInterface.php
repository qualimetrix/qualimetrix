<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

interface BaseSourceInterface
{
    /**
     * Deliver verified previous bytes once per path, in request order.
     * The caller must discard all provisional observations if this throws.
     *
     * @param array<string, SourceVersionInterface> $versions By previous project-relative PHP path.
     * @param Closure(string, string): void $accept Receives the path and exact bytes.
     */
    public function read(array $versions, Closure $accept): void;
}
