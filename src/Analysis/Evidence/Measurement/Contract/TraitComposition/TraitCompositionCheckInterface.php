<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;

interface TraitCompositionCheckInterface
{
    public function owner(): TraitCompositionOwner;

    /**
     * Decode and verify the complete input now. Only the returned operation
     * may report a source failure: retry could remove a corrupt file payload.
     *
     * @return Closure(): void
     */
    public function prepareCompositionCheck(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): Closure;
}
