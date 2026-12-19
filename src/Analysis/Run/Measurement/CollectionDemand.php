<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Measurement;

use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InlineDirectivePolicyInterface;

/** Callers requiring metrics keep Full without consulting the rule selection. */
enum CollectionDemand
{
    case Full;
    case ArchitectureOnly;

    public static function forOptionalMetrics(RuleConfigurationInterface $rules, ComputedMetricDefinitionCatalogInterface $catalog): self
    {
        if (!self::onlyGraphProducers($rules)) {
            return self::Full;
        }

        // Even a disabled findings threshold cannot silence a formula error.
        foreach ($catalog->all() as $definition) {
            foreach ($definition->reportingLevels() as $level) {
                if (!$definition->isBuiltinFormulaForLevel($level)) {
                    return self::Full;
                }
            }
        }

        return self::ArchitectureOnly;
    }

    public function collectsMetrics(): bool
    {
        return $this === self::Full;
    }

    public function reason(): string
    {
        return match ($this) {
            self::Full => 'metrics required',
            self::ArchitectureOnly => 'only architecture rules were selected',
        };
    }

    private static function onlyGraphProducers(RuleConfigurationInterface $rules): bool
    {
        $selection = $rules->enablement();
        if ($selection?->filter() === null) {
            return false;
        }

        $allowed = [...ArchitectureChannels::GRAPH_ONLY_PRODUCERS, ...CircularDependencyPreparationInterface::GRAPH_ONLY_PRODUCERS];
        $direct = [];
        foreach ($selection->decisions() as $decision) {
            if (!$decision->live() || !$selection->runs($decision->producer)) {
                continue;
            }
            if (\in_array($decision->producer, $allowed, true)) {
                $direct[] = $decision->direct;
                continue;
            }
            if ($decision->direct || !\in_array($decision->producer, InlineDirectivePolicyInterface::GRAPH_ONLY_FOLLOWERS, true)) {
                return false;
            }
        }

        return \in_array(true, $direct, true);
    }
}
