<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

/** Independent demands on one read. Only this file's request travels to a worker. */
final readonly class SourceRequest
{
    public function __construct(
        public ?SourceVersionInterface $version = null,
        public ?SourceSlot $slot = null,
    ) {}
}
