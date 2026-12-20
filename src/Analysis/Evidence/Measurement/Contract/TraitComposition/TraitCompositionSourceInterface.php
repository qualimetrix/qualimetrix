<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;

/** Implemented by the registered collector in both the parent and the worker. */
interface TraitCompositionSourceInterface
{
    public function owner(): TraitCompositionOwner;

    /** A fresh projection with no metric bodies or state from a previous file. */
    public function forComposition(): MetricCollectorInterface&ClassMetricsProviderInterface&DeclarationIndexAwareInterface;
}
