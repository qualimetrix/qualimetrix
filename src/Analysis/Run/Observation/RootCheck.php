<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\AssignmentInputs;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidateObserverInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\HeaderObservationInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/** One invocation's independent source demand. Only the last accepted graph can consume it. */
final class RootCheck implements CandidateObserverInterface
{
    private readonly AbsolutePath $project;
    public readonly RootInventory $initial;
    private readonly InventoryBudget $budget;
    private readonly InventoryBudget $headerBudget;
    private ?RequiredHeaders $headers = null;
    public private(set) ?AssignmentInputs $support = null;
    /** @var array<string, string> Original publication before header filtering. */
    public private(set) array $winners = [];
    private bool $complete = false;
    private bool $untrackedRoute = true;
    /** @var array<string, true> */
    private array $requested = [];

    /** @param list<string> $roots */
    public function __construct(
        private readonly LayerPolicyPreparationInterface $policy,
        private readonly array $roots,
        public readonly GeneratedFilePolicy $generated,
        AbsolutePath $project,
        ?InventoryBudget $budget = null,
        ?InventoryBudget $headerBudget = null,
    ) {
        $this->project = $project;
        $this->initial = RootSurvey::capture($project, $roots);
        $this->budget = $budget ?? new InventoryBudget();
        $this->headerBudget = $headerBudget ?? clone $this->budget;
    }

    public function observeAssignments(InventoryBudget $budget = new InventoryBudget(), ?int $headerEntries = null, ?int $requestEntries = null): CandidatePasses
    {
        $this->support ??= new AssignmentInputs(new AssignmentBudget($this->project, $budget, $headerEntries, $requestEntries));

        return $this->support->passes;
    }

    public function passes(): ?CandidatePasses
    {
        return $this->support?->passes;
    }

    public function discovery(ProjectFilesInterface $ordinary): ProjectFilesInterface
    {
        if (!$ordinary instanceof HeaderObservationInterface || !$this->budget->hasHeadroom()) {
            return $ordinary;
        }
        if ($this->generated === GeneratedFilePolicy::Exclude && ($this->initial->files !== [] || $this->support !== null)) {
            $this->headers = new RequiredHeaders($this->initial->files, $this->project, $ordinary->generatedFilter, $this->headerBudget->admit(...));
        }

        return $ordinary->withGeneratedFilter($this->headers ?? $ordinary->generatedFilter, $this);
    }

    /** @param array<string, SplFileInfo> $files */
    public function candidates(array $files): void
    {
        $this->support?->capture($files, $this->initial, $this->headers);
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

    public function inputProblem(string $name, string $fallback): string
    {
        if (!isset($this->winners[$name])) {
            return $this->budget->explain('Required candidates', $fallback);
        }

        return $this->headers?->recorded($name) === false
            ? $this->headerBudget->explain('Required headers', $fallback)
            : $fallback;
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
        if (!$this->budget->hasHeadroom()) {
            return [];
        }

        return $this->support === null ? $this->requested : $this->support->requests($this->requested);
    }

    public function input(string $name): ?string
    {
        return isset($this->winners[$name], $this->requested[$this->winners[$name]]) ? $this->winners[$name] : null;
    }

    public function classification(string $name, ?InventoryBudget $budget = null): ?bool
    {
        $budget ??= $this->budget;

        return $this->headers?->verifiedClassification($name, $budget->reread(...));
    }

    public function relevant(string $name): bool
    {
        return !isset($this->initial->fileAncestors[$name]) && $this->initial->covers($name);
    }

    public function resurvey(): RootInventory
    {
        if ($this->untrackedRoute) {
            $reason = $this->budget->explain('Required candidates', 'The candidate routes could not be verified.');

            return new RootInventory([], [], ['.' => $reason]);
        }
        if (!$this->budget->hasHeadroom()) {
            return new RootInventory([], [], ['.' => 'Required roots: ' . $this->budget->refusal]);
        }

        return RootSurvey::capture($this->project, $this->roots);
    }

    /**
     * @param array<string, true> $directories
     * @param array<string, 'analyzed'|'generated'|'omitted'> $files
     * @param array<string, string> $gaps
     */
    public function finish(object $binding, array $directories, array $files, array $gaps, ?string $incomplete, ?string $supportProblem): void
    {
        $direction = $this->passes()?->direction?->evidence();
        $this->policy->finishRequiredRoots($binding, new RequiredRootEvidence($directories, $files, $gaps, $incomplete, $supportProblem, $direction));
    }
}
