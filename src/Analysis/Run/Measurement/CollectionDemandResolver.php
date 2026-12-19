<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Measurement;

use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;

final readonly class CollectionDemandResolver
{
    public function __construct(
        private RuleConfigurationInterface $rules,
        private ComputedMetricDefinitionCatalogInterface $catalog,
    ) {}

    public function mode(MetricRequirement $requirement): CollectionMode
    {
        if ($requirement !== MetricRequirement::Optional) {
            return CollectionMode::Full;
        }

        return CollectionDemand::forOptionalMetrics($this->rules, $this->catalog)->collectsMetrics()
            ? CollectionMode::Full
            : CollectionMode::Declarations;
    }
}
