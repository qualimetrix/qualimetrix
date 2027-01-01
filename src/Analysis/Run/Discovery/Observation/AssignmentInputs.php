<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
use WeakReference;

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
    /** @var array<string, string> Only additional eligible inputs are visited on retries. */
    public private(set) array $delivered = [];
    private bool $selected = false;

    public readonly InventoryBudget $budget;
    /** @var WeakReference<RequiredHeaders>|null */
    private ?WeakReference $recorder = null;

    public function __construct(private readonly AssignmentBudget $work)
    {
        $this->budget = $work->rereads;
        $this->passes = new CandidatePasses($work);
    }

    /** @param array<string, SplFileInfo> $files */
    public function capture(array $files, RootInventory $initial, ?RequiredHeaders $recorder = null): void
    {
        if ($this->problem !== null) {
            return;
        }
        $this->passes->seal($files);
        if ($this->passes->problem !== null) {
            $this->fail($this->passes->problem);
            return;
        }
        if (!$this->captureSamples($initial)) {
            return;
        }
        if ($recorder !== null && $this->files !== []) {
            $this->recorder = WeakReference::create($recorder);
            $recorder->support($this->files, $this->links, $this->admitHeader(...));
        }
    }

    private function captureSamples(RootInventory $initial): bool
    {
        foreach ($this->passes->winners as $name => $row) {
            if (isset($initial->files[$name])) {
                if ($initial->files[$name] !== $row->binding) {
                    $this->fail('A required source changed before classification.');
                    return false;
                }
                continue;
            }
            if ($row->binding === null) {
                $this->fail('The supporting source inventory is incomplete.');
                return false;
            }
            if (!$this->reserve($this->work->samples, $row->input, $name)) {
                return false;
            }
            $this->files[$name] = $row->binding;
            if ($row->linkFlags[1]) {
                $this->links[$name] = true;
            }
        }

        return true;
    }

    private function admitHeader(string $input, string $name): bool
    {
        return $this->reserve($this->work->headers, $input, $name);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param list<RelativePath> $paths
     * @param list<RelativePath> $generated
     */
    public function selected(array $files, array $paths, array $generated): void
    {
        if ($this->problem !== null || !$this->passes->confirmed()) {
            $this->fail($this->passes->problem ?? 'Candidate selection was not observed.');
            return;
        }
        $this->matchDelivery($files, $paths, $generated);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param list<RelativePath> $paths
     * @param list<RelativePath> $generated
     */
    private function matchDelivery(array $files, array $paths, array $generated): void
    {
        $eligible = $excluded = 0;
        foreach ($this->passes->winners as $name => $row) {
            if (isset($generated[$excluded]) && $generated[$excluded]->value() === $name) {
                ++$excluded;
                continue;
            }
            if (!isset($files[$eligible], $paths[$eligible]) || !$this->matches($row, $files[$eligible], $paths[$eligible])) {
                $this->fail($this->passes->missing($row));
                return;
            }
            if (!$this->recordDelivery($row)) {
                return;
            }
            ++$eligible;
        }
        if ($eligible !== \count($files) || $excluded !== \count($generated)) {
            $this->fail('The delivered inputs differ from the selected candidates.');
            return;
        }
        $this->selected = true;
    }

    private function recordDelivery(SelectedCandidate $row): bool
    {
        if (!isset($this->files[$row->published])) {
            return true;
        }
        if (!$this->reserve($this->work->index, $row->input, $row->published)) {
            return false;
        }
        $this->delivered[$row->published] = $row->input;

        return true;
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
            if (!$this->reserve($this->work->requests, $input, $name)) {
                return [];
            }
            $requests[$input] = true;
        }

        return $requests;
    }

    public function finalProblem(): ?string
    {
        if ($this->problem === null && (!$this->selected || !$this->passes->finalConfirmation())) {
            $this->fail($this->passes->problem ?? 'The supporting candidates could not be verified.');
        }

        return $this->problem;
    }

    private function reserve(InventoryBudget $pass, string $input, string $name): bool
    {
        if (!$pass->admit($input, $name)) {
            $this->fail($pass->stage . ': ' . $pass->refusal);

            return false;
        }

        return true;
    }

    public function fail(string $problem): void
    {
        $this->problem ??= $problem;
        $this->passes->fail($this->problem);
        $this->files = $this->links = $this->delivered = [];
        $this->recorder?->get()?->discardSupport();
        $this->recorder = null;
    }
}
