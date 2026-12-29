<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;

interface ComputedMetricConfiguratorInterface
{
    public function resolve(ConfigurationDocument $document): ResolvedComputedMetricDefinitions;

    /** @return Closure():bool Whether this exact installation is still active. */
    public function replace(ResolvedComputedMetricDefinitions $definitions): Closure;
}
