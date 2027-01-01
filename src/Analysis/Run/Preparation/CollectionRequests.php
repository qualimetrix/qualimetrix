<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Observation\RootCheck;

/** Snapshot reconciliation and live policy share parser reads but have independent admission. */
final class CollectionRequests
{
    public private(set) ?CollectionAttempts $roster = null;

    private ?object $binding = null;
    /** @var array<string, SourceOutcome> */
    private array $observations = [];

    public function __construct(private readonly ?RootCheck $roots) {}

    public function discovery(ProjectFilesInterface $ordinary): ProjectFilesInterface
    {
        return $this->roots?->discovery($ordinary) ?? $ordinary;
    }

    public function selected(DiscoveryResult $result): void
    {
        $this->roots?->selected($result->discoveredFiles->eligibleFiles, $result->eligiblePaths);
        $this->roots?->support?->selected($result->discoveredFiles->eligibleFiles, $result->eligiblePaths, $result->discoveredFiles->generatedExcludedFiles);
    }

    public function observe(DiscoveryResult $result): void
    {
        $this->roster = new CollectionAttempts($result);
    }

    /** @param array<string, SourceOutcome> $observations */
    public function accept(?object $binding, array $observations): void
    {
        if ($this->roots === null) {
            return;
        }
        $this->binding = $binding;
        $this->observations = $observations;
    }

    public function reject(string $path): void
    {
        $this->observations = [];
        $this->binding = null;
        $this->roster?->reject($path);
    }

    /** @return array<string, true> */
    public function requestedSources(): array
    {
        return $this->roots?->requestedSources() ?? [];
    }

    public function finish(AnalysisCoverage $coverage): void
    {
        if ($this->roots !== null && $this->binding !== null) {
            $evidence = new RootReconciliation($this->roots, $this->roots->resurvey());
            $evidence->reconcile($coverage, $this->observations);
            $routes = $evidence->routes;
            $problem = AssignmentVerification::problem($this->roots, $evidence, $coverage, $this->observations);
            $this->observations = [];
            $this->roots->finish($this->binding, $routes->directories, $evidence->files, $routes->gaps, $routes->incomplete, $problem);
        }
    }
}
