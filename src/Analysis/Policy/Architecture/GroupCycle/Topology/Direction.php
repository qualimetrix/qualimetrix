<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

/** One transition between groups. Adjacent transitions can have unrelated class witnesses. */
final readonly class Direction
{
    public function __construct(
        public string $from,
        public string $to,
        public int $pairs,
        public string $witness,
    ) {}
}
