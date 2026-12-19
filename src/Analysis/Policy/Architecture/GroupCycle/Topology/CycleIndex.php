<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

final readonly class CycleIndex
{
    /** @param array<string, CycleComponent> $byMember */
    public function __construct(private array $byMember) {}

    public function forDirection(string $from, string $to): ?CycleComponent
    {
        $component = $this->byMember[$from] ?? null;

        return $component?->contains($from, $to) === true ? $component : null;
    }
}
