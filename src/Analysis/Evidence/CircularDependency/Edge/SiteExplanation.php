<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency\Edge;

use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;

final readonly class SiteExplanation implements CycleExplanationInterface
{
    public function __construct(
        private string $component,
        private string $heading,
        private string $label,
    ) {}

    public function groupingKey(): string
    {
        return 'class:' . $this->component;
    }

    public function heading(): string
    {
        return $this->heading;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function individualAdvice(): ?string
    {
        return null;
    }

    public function sharedAdvice(): string
    {
        return 'Remove an internal dependency or invert it through an interface owned by the consumer.';
    }

    public function comparisonKey(): string
    {
        return hash('sha256', serialize([$this->groupingKey(), $this->heading, $this->label, $this->sharedAdvice()]));
    }
}
