<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\HeaderObservationInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootRoute;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** One invocation's independent source demand. Only the last accepted graph can consume it. */
final class RootCheck
{
    private readonly AbsolutePath $project;
    public readonly RootInventory $initial;
    private readonly InventoryBudget $budget;
    private ?RequiredHeaders $headers = null;
    /** @var array<string, string> Original publication before header filtering. */
    public private(set) array $winners = [];
    private bool $complete = false;
    private bool $untrackedRoute = true;
    /** @var array<string, true> */
    private array $requested = [];
    /** @var array<string, RootRoute>|null */
    private readonly ?array $routes;

    /** @param non-empty-list<string> $roots */
    public function __construct(
        private readonly LayerPolicyPreparationInterface $policy,
        private readonly array $roots,
        public readonly GeneratedFilePolicy $generated,
        AbsolutePath $project,
        ?InventoryBudget $budget = null,
    ) {
        $this->project = $project;
        $this->initial = RootSurvey::capture($project, $roots);
        $this->budget = $budget ?? new InventoryBudget();
        $this->routes = RootSurvey::routes($project, $roots, $this->budget);
    }

    public function discovery(ProjectFilesInterface $ordinary): ProjectFilesInterface
    {
        if (!$ordinary instanceof HeaderObservationInterface || !$this->budget->hasHeadroom()) {
            return $ordinary;
        }
        if ($this->generated === GeneratedFilePolicy::Exclude && $this->initial->files !== []) {
            $this->headers = new RequiredHeaders($this->initial->files, $this->project, $ordinary->generatedFilter, $this->budget->admit(...));
        }

        return $ordinary->withGeneratedFilter($this->headers ?? $ordinary->generatedFilter, $this->candidates(...));
    }

    /** @param array<string, SplFileInfo> $files */
    public function candidates(array $files): void
    {
        $complete = true;
        foreach ($files as $name => $file) {
            if (!$this->relevant($name)) {
                continue;
            }
            $input = $file->getPathname();
            if ($complete && $this->budget->admit($input, $name)) {
                $this->winners[$name] = $input;
                continue;
            }
            // Known survey files can still receive per-file gaps. An unrecorded
            // transient winner could also contradict the absence of a directory.
            if (!isset($this->initial->files[$name])) {
                return;
            }
            $complete = false;
        }
        $this->untrackedRoute = false;
        $this->complete = $complete;
    }

    public function omitted(string $name): bool
    {
        return $this->complete && !isset($this->winners[$name]);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param list<RelativePath> $paths
     */
    public function selected(array $files, array $paths): void
    {
        if ($this->winners === [] || !$this->budget->hasHeadroom()) {
            return;
        }
        foreach ($files as $index => $file) {
            $relative = $paths[$index]->value();
            if (isset($this->initial->files[$relative], $this->winners[$relative])) {
                $input = $file->getPathname();
                if ($this->winners[$relative] === $input) {
                    $this->requested[$input] = true;
                }
            }
        }
    }

    /** @return array<string, true> */
    public function requestedSources(): array
    {
        return $this->budget->hasHeadroom() ? $this->requested : [];
    }

    public function input(string $name): ?string
    {
        $input = $this->winners[$name] ?? null;

        return $input !== null && isset($this->requested[$input]) ? $input : null;
    }

    public function classification(string $name): ?bool
    {
        return $this->budget->hasHeadroom() ? $this->headers?->verifiedClassification($name) : null;
    }

    public function relevant(string $name): bool
    {
        return $this->routes !== null && RootRoute::covers($this->routes, $name);
    }

    public function resurvey(): RootInventory
    {
        if ($this->untrackedRoute) {
            return new RootInventory([], [], ['.' => 'The candidate routes could not be verified.']);
        }
        if ($this->routes === null || !$this->budget->hasHeadroom()) {
            return new RootInventory([], [], ['.' => 'Insufficient resources to verify the required roots.']);
        }

        return RootSurvey::capture($this->project, $this->roots);
    }

    /**
     * @param array<string, true> $directories
     * @param array<string, 'analyzed'|'generated'|'omitted'> $files
     * @param array<string, string> $gaps
     */
    public function finish(object $binding, array $directories, array $files, array $gaps, ?string $incomplete): void
    {
        $this->policy->finishRequiredRoots($binding, new RequiredRootEvidence($directories, $files, $gaps, $incomplete));
    }
}
