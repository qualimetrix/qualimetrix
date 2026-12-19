<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation;

use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\CycleIndex;

final readonly class ViewCycles
{
    public function __construct(
        private string $view,
        private ?CycleIndex $allowed,
        private ?CycleIndex $observed,
    ) {}

    public function containsAllowed(string $from, string $to): bool
    {
        return $this->allowed?->forDirection($from, $to) !== null;
    }

    public function observed(string $from, string $to, ?string $advice, string $digest): ?CycleExplanation
    {
        $component = $this->observed?->forDirection($from, $to);
        if ($component === null) {
            return null;
        }

        return new CycleExplanation($this->view, $component, $component->direction($from, $to), true, $advice, $digest);
    }

    public function allowed(string $from, string $to, ?string $advice, string $digest): ?CycleExplanation
    {
        $component = $this->allowed?->forDirection($from, $to);
        if ($component === null) {
            return null;
        }

        return new CycleExplanation($this->view, $component, $component->direction($from, $to), false, $advice, $digest);
    }
}
