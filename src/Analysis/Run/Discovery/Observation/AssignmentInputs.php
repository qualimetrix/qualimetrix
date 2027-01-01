<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;

/**
 * Additional project inputs that can affect assignment, without directory obligations.
 *
 * @phpstan-import-type Sample from RootInventory
 */
final class AssignmentInputs
{
    public readonly CandidatePasses $passes;
    public private(set) ?string $problem = null;
    /** @var array<string, Sample> */
    public private(set) array $files = [];
    /** @var array<string, true> */
    public private(set) array $links = [];
    /** @var array<string, string> Original inputs by delivered path. */
    public private(set) array $delivered = [];
    private bool $selected = false;

    public function __construct(AbsolutePath $project, public readonly InventoryBudget $budget)
    {
        $this->passes = new CandidatePasses($project, $budget);
    }

    /** @param array<string, SplFileInfo> $files */
    public function capture(array $files, RootInventory $initial): void
    {
        $this->passes->seal($files);
        if ($this->passes->problem !== null) {
            $this->problem = $this->passes->problem;
            return;
        }
        foreach ($this->passes->winners as $name => $row) {
            if (isset($initial->files[$name])) {
                if ($initial->files[$name] !== $row->binding) {
                    $this->problem = 'A required source changed before classification.';
                    return;
                }
                continue;
            }
            if ($row->binding === null) {
                $this->problem = 'The supporting source inventory is incomplete.';
                return;
            }
            if (!$this->budget->admit($row->input, $name)) {
                $this->problem = 'Assignment source inventory: ' . $this->budget->refusal;
                return;
            }
            $this->files[$name] = $row->binding;
            if ($row->linkFlags[1]) {
                $this->links[$name] = true;
            }
        }
    }

    /**
     * @param list<SplFileInfo> $files
     * @param list<RelativePath> $paths
     * @param list<RelativePath> $generated
     */
    public function selected(array $files, array $paths, array $generated): void
    {
        if (!$this->confirmedSelection()) {
            return;
        }
        $eligible = $excluded = 0;
        foreach ($this->passes->winners as $name => $row) {
            if (isset($generated[$excluded]) && $generated[$excluded]->value() === $name) {
                ++$excluded;
                continue;
            }
            if (!isset($files[$eligible], $paths[$eligible]) || !$this->matches($row, $files[$eligible], $paths[$eligible])) {
                $this->problem = 'The delivered inputs differ from the selected candidates.';
                return;
            }
            $this->delivered[$name] = $row->input;
            ++$eligible;
        }
        $this->selected = $eligible === \count($files) && $excluded === \count($generated);
    }

    private function confirmedSelection(): bool
    {
        if ($this->budget->refusal !== null) {
            $this->problem ??= 'Assignment header observations: ' . $this->budget->refusal;
        }
        if ($this->problem === null && !$this->passes->confirmed()) {
            $this->problem = $this->passes->problem ?? 'Candidate selection was not observed.';
        }

        return $this->problem === null;
    }

    private function matches(SelectedCandidate $row, SplFileInfo $file, RelativePath $path): bool
    {
        return $file->getPathname() === $row->input && $path->value() === $row->published;
    }

    /** @return array<string, true> */
    public function requests(): array
    {
        if (!$this->selected || $this->problem !== null) {
            return [];
        }
        $requests = [];
        foreach ($this->delivered as $name => $input) {
            if (!isset($this->files[$name])) {
                continue;
            }
            if (!$this->budget->admit($input, $name)) {
                $this->problem = 'Assignment input requests: ' . $this->budget->refusal;

                return [];
            }
            $requests[$input] = true;
        }

        return $requests;
    }

    public function finalProblem(): ?string
    {
        if ($this->problem !== null) {
            return $this->problem;
        }
        if (!$this->selected || !$this->passes->confirmed()) {
            return $this->passes->problem ?? 'The supporting candidates could not be verified.';
        }

        return null;
    }
}
