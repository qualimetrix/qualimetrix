<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Finding\Contract\Control\DecisionBand;
use Qualimetrix\Analysis\Finding\Contract\Control\NamespaceControl;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;

/**
 * Freeze the selected numeric pair together with its writers and comparison prerequisites.
 *
 * @phpstan-import-type Selection from DecisionBand
 */
abstract readonly class NamespaceThresholds implements ThresholdAwareOptionsInterface, NamespaceControl
{
    use StandardOverrideValidatorTrait;

    /** @return array{warning: int|float, error: int|float, sources: array{warning: ConfigurationOrigin|string, error: ConfigurationOrigin|string}, selection?: Selection, minClassCount?: int, minTypeCount?: int, includeNamespaces?: list<string>} */
    abstract protected function comparison(?string $namespace): array;

    final public function decisionBand(?string $namespace = null): DecisionBand
    {
        return new DecisionBand(...$this->comparison($namespace));
    }
}
