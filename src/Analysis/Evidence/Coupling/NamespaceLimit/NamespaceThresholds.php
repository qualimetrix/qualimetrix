<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Threshold\DecisionBand;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceControl;

/** A namespace comparison keeps the two numeric axes paired with their writers. */
abstract readonly class NamespaceThresholds implements ThresholdAwareOptionsInterface, NamespaceControl
{
    use StandardOverrideValidatorTrait;

    /** @param array{warning: string, error: string} $sources */
    public function __construct(public array $sources) {}

    /** @return array{warning: string, error: string} */
    protected function overrideSources(int|float|null $warning, int|float|null $error): array
    {
        if ($warning === null && $error === null) {
            return $this->sources;
        }

        return [
            'warning' => $warning === null ? $this->sources['warning'] : 'override',
            'error' => $error === null ? $this->sources['error'] : 'override',
        ];
    }

    /** @return array{warning: int|float, error: int|float, selector?: ?string, minClassCount?: int, minTypeCount?: int, includeNamespaces?: list<string>} */
    abstract protected function comparison(): array;

    protected function selectedFor(string $namespace): self
    {
        return $this;
    }

    public function decisionBand(?string $namespace = null): DecisionBand
    {
        $options = $namespace === null ? $this : $this->selectedFor($namespace);

        return new DecisionBand(...$options->comparison(), sources: $options->sources);
    }
}
