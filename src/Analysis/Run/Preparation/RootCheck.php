<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;

/** One invocation's independent source demand. Only the last accepted graph can consume it. */
final class RootCheck
{
    private readonly AbsolutePath $project;
    private readonly RootInventory $initial;
    private readonly InventoryBudget $budget;
    private ?RequiredHeaders $headers = null;
    /** @var array<string, string> Published PHP name to original input. */
    private array $inputs = [];
    /** @var array<string, SourceOutcome> */
    private array $observations = [];
    private ?object $binding = null;

    /** @param non-empty-list<string> $roots */
    public function __construct(
        private readonly LayerPolicyPreparationInterface $policy,
        private readonly array $roots,
        private readonly GeneratedFilePolicy $generated,
        AbsolutePath $project,
    ) {
        $this->project = $project;
        $this->budget = new InventoryBudget();
        $this->initial = RootSurvey::capture($project, $roots, $this->budget);
    }

    public function discovery(ProjectFilesInterface $ordinary): ProjectFilesInterface
    {
        if (!$ordinary instanceof ProjectFiles || $this->generated === GeneratedFilePolicy::Include) {
            return $ordinary;
        }
        $this->headers = new RequiredHeaders($this->initial->files, $this->project, $ordinary->generatedFilter);

        return $ordinary->withGeneratedFilter($this->headers);
    }

    public function selected(DiscoveryResult $discovery): void
    {
        foreach ($discovery->discoveredFiles->eligibleFiles as $index => $file) {
            $relative = $discovery->eligiblePaths[$index]->value();
            if (isset($this->initial->files[$relative])) {
                $this->inputs[$relative] = $file->getPathname();
            }
        }
    }

    /** @return array<string, true> */
    public function requestedSources(): array
    {
        return array_fill_keys($this->inputs, true);
    }

    public function accept(object $binding, CollectionPhaseOutput $collection): void
    {
        $this->binding = $binding;
        $this->observations = $collection->requestedObservations;
    }

    public function finish(AnalysisCoverage $coverage): void
    {
        if ($this->binding === null) {
            return;
        }
        $final = RootSurvey::capture($this->project, $this->roots);
        $evidence = new RootReconciliation($this->initial, $final, $this->budget);
        $evidence->reconcile($coverage, $this->inputs, $this->observations, $this->generated, $this->headers);
        $this->policy->finishRequiredRoots($this->binding, $evidence->result());
    }
}
