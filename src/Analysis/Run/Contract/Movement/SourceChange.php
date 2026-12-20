<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

/** An inbound rename retains its origin even when the previous path is outside the project. */
final readonly class SourceChange
{
    public function __construct(
        public ?SourceSide $previous,
        public ?SourceSide $current,
        public bool $rename,
    ) {}
}
