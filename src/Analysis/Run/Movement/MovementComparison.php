<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementOutcome;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Preparation\CollectionResult;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;

/**
 * One install observation window per attempt. Only the successful attempt reads previous sources.
 *
 * @qmx-threshold coupling.instability 0.846155 -- The run coordinates coverage, install lifetime and previous graph reconstruction. Splitting the window across participants would distribute retry cleanup.
 */
final class MovementComparison
{
    private ?CollectionPhaseOutput $head = null;

    public function __construct(
        private readonly ComparisonInstallInterface $install,
        private readonly PreviousGraph $previous,
        private readonly MovementPreparationInterface $policy,
    ) {}

    public function begin(CollectionPhaseOutput $head): void
    {
        $this->discard();
        $this->install->begin();
        $this->head = $head;
    }

    public function finish(
        MovementRequest $request,
        RunConfiguration $configuration,
        DiscoveryResult $discovery,
        CollectionResult $collection,
        AnalysisCoverage $coverage,
    ): MovementOutcome {
        try {
            $status = $this->judge($request, $configuration, $discovery, $collection, $coverage);

            return new MovementOutcome($request, $status);
        } finally {
            $this->closeWindow();
        }
    }

    public function discard(): void
    {
        $this->closeWindow();
        $this->policy->clearComparison();
    }

    private function closeWindow(): void
    {
        if ($this->head !== null) {
            $this->head = null;
            $this->install->end();
        }
    }

    private function judge(
        MovementRequest $request,
        RunConfiguration $configuration,
        DiscoveryResult $discovery,
        CollectionResult $collection,
        AnalysisCoverage $coverage,
    ): MovementStatus {
        if (!$coverage->isComplete()) {
            return $this->policy->unavailableComparison(new MovementStatus(
                'unavailable',
                ['incomplete-head' => $coverage->failedFilesCount()],
                array_map(static fn($failure): string => $failure->path->value(), \array_slice($coverage->failures, 0, 5)),
            ));
        }
        if ($request->changes === null) {
            return $this->policy->unavailableComparison(MovementStatus::unavailable('git-observation'));
        }
        if ($request->changes === []) {
            return $this->policy->emptyComparison();
        }
        $this->maskProjectSources($request, $configuration, $discovery);
        $result = $this->previous->rebuild(
            $request,
            $configuration,
            $discovery->discoveredFiles,
            $this->head ?? throw new LogicException('Movement requires a collected head.'),
        );
        if ($result->failure !== null) {
            return $this->policy->unavailableComparison($result->failure);
        }
        if ($result->graph === null) {
            return $this->policy->emptyComparison();
        }

        $status = $this->policy->compare($result->graph, $collection->graphBuild->graph, $result->changed, $request->selection);

        return $this->install->comparable()
            ? $status
            : $this->policy->unavailableComparison(MovementStatus::unavailable('install-conflict'));
    }

    private function maskProjectSources(MovementRequest $request, RunConfiguration $configuration, DiscoveryResult $discovery): void
    {
        $paths = [...$discovery->publishedByInput, ...$discovery->discoveredFiles->generatedExcludedFiles];
        foreach ($request->changes ?? [] as $change) {
            foreach ([$change->previous, $change->current] as $side) {
                if ($side !== null) {
                    $paths[] = $side->path;
                }
            }
        }
        $this->install->mask($configuration->projectRoot, array_values($paths));
    }
}
