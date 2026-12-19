<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\CycleComponent;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\Direction;

final readonly class CycleExplanation implements CycleExplanationInterface
{
    private const string REMEDY = 'Forbid a direction in "allow", invert the dependency through a consumer-owned port, or set "acyclic: false" in the named view to accept mutual ports. For shorthand, move the partition under architecture.views.default first.';

    public function __construct(
        private string $view,
        private CycleComponent $component,
        private Direction $direction,
        private bool $observed,
        private ?string $advice,
        private string $adviceDigest,
    ) {}

    public function groupingKey(): ?string
    {
        return $this->observed ? null : serialize(['allowed', $this->view, $this->component->digest]);
    }

    /** Identifies the view and all groups, including those outside report scope. */
    public function heading(): string
    {
        return \sprintf('%s cycle in view "%s": %s.', $this->observed ? 'Observed' : 'Allowed', $this->view, implode(', ', $this->component->members));
    }

    /** Direction and number of distinct class pairs. */
    public function label(): string
    {
        return ($this->observed ? 'Observed cycle: ' : '') . self::describe($this->direction) . '.';
    }

    public function individualAdvice(): ?string
    {
        if (!$this->observed) {
            return $this->advice === null ? null : $this->advice . ' This edge also participates in architecture.group-cycle.';
        }
        $parts = [];
        foreach ($this->component->returnPath($this->direction->from, $this->direction->to) as $hop) {
            $parts[] = self::describe($hop) . ', e.g. ' . $hop->witness;
        }

        return $this->advice . ' Return path: ' . implode('; ', $parts) . '. Witnesses describe individual group transitions.';
    }

    public function sharedAdvice(): string
    {
        return $this->observed ? '' : self::REMEDY;
    }

    public function comparisonKey(): string
    {
        return hash('sha256', serialize([
            $this->view,
            $this->groupingKey(),
            $this->component->digest,
            $this->label(),
            $this->adviceDigest,
            $this->sharedAdvice(),
        ]));
    }

    private static function describe(Direction $arc): string
    {
        return \sprintf('%s → %s: %d class pair%s', $arc->from, $arc->to, $arc->pairs, $arc->pairs === 1 ? '' : 's');
    }
}
