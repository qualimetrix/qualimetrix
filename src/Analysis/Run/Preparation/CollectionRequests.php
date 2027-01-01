<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Observation\RootCheck;

/** Snapshot reconciliation and live policy share parser reads but have independent admission. */
final class CollectionRequests
{
    public private(set) ?CollectionAttempts $roster = null;

    public function __construct(public readonly ?RootCheck $roots) {}

    public function discovery(ProjectFilesInterface $ordinary): ProjectFilesInterface
    {
        return $this->roots?->discovery($ordinary) ?? $ordinary;
    }

    public function selected(DiscoveryResult $result, ?SelectionReconciliation $selection): ?SelectionReconciliation
    {
        $this->roots?->selected($result->discoveredFiles->eligibleFiles, $result->eligiblePaths);
        if ($selection?->canCollect($result) !== true) {
            return null;
        }
        $this->roster = new CollectionAttempts($result);

        return $selection;
    }

    /** @return array<string, true> */
    public function requestedSources(): array
    {
        return $this->roots?->requestedSources() ?? [];
    }

    public function finish(AnalysisCoverage $coverage): void
    {
        $this->roots?->finish($coverage);
    }
}
