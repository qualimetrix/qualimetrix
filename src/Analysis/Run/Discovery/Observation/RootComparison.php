<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

/** Stable directory identities and bounded uncertainty across both walks. */
final class RootComparison
{
    /** @var array<string, true> */
    public private(set) array $directories = [];
    /** @var array<string, string> */
    public private(set) array $gaps = [];
    public private(set) ?string $incomplete = null;

    public function __construct(private readonly RootInventory $final, private readonly InventoryBudget $budget) {}

    public function compare(RootInventory $initial): bool
    {
        // A project-wide survey refusal is already conclusive for every route.
        $projectGap = $initial->gaps['.'] ?? $this->final->gaps['.'] ?? null;
        if ($projectGap !== null) {
            $this->gaps['.'] = $projectGap;

            return false;
        }
        return $this->mergeGaps($initial) && $this->mergeGaps($this->final)
            && $this->compareDirectories($initial) && $this->compareAncestors($initial) && $this->compareFiles($initial);
    }

    private function compareAncestors(RootInventory $initial): bool
    {
        foreach ($initial->fileAncestors as $name => $sample) {
            if (!$this->reserve((string) $name)) {
                return false;
            }
            if (($this->final->fileAncestors[$name] ?? null) !== $sample) {
                $this->gaps[$name] = 'Regular file on a required directory route changed during analysis.';
            }
        }
        foreach ($this->final->fileAncestors as $name => $_) {
            if (!isset($initial->fileAncestors[$name]) && !$this->unexpected((string) $name, 'A regular file appeared on a required directory route.')) {
                return false;
            }
        }

        return true;
    }

    private function compareFiles(RootInventory $initial): bool
    {
        foreach ($this->final->files as $name => $_) {
            if (!isset($initial->files[$name]) && !$this->unexpected($name, 'PHP source appeared during analysis.')) {
                return false;
            }
        }
        return true;
    }

    public function gap(string $name, string $reason): void
    {
        $this->gaps[$name] = $reason;
    }

    public function uncertain(string $name): bool
    {
        return RootInventory::coveringGap($this->gaps, $name) !== null;
    }

    public function reserve(string $name): bool
    {
        if ($this->budget->admit('', $name)) {
            return true;
        }
        $this->incomplete = 'Insufficient resources to verify the remaining required sources.';

        return false;
    }

    private function mergeGaps(RootInventory $inventory): bool
    {
        foreach ($inventory->gaps as $name => $reason) {
            if (!$this->reserve((string) $name)) {
                return false;
            }
            $this->gaps[$name] ??= $reason;
        }

        return true;
    }

    private function compareDirectories(RootInventory $initial): bool
    {
        foreach ($initial->directories as $name => $identity) {
            if (!$this->reserve((string) $name)) {
                return false;
            }
            if (isset($this->final->directories[$name]) && $identity->sameAs($this->final->directories[$name])) {
                $this->directories[$name] = true;
            } else {
                $this->gaps[$name] = 'Directory disappeared or changed identity.';
            }
        }
        foreach ($this->final->directories as $name => $_) {
            if (!isset($initial->directories[$name]) && !$this->unexpected((string) $name, 'Directory appeared during analysis.')) {
                return false;
            }
        }

        return true;
    }

    /** A terminal below a missing directory also contradicts absence of that directory. */
    public function unexpected(string $name, string $reason): bool
    {
        if (!$this->reserve($name)) {
            return false;
        }
        while ($name !== '.' && !isset($this->directories[\dirname($name)])) {
            $name = \dirname($name);
        }
        $this->gaps[$name] ??= $reason;

        return true;
    }
}
