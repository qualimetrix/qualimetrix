<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootComparison;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Observation\RootCheck;

/** Reconcile the route, parser input and final file, independently of Git line marking. */
final class RootReconciliation
{
    public readonly RootComparison $routes;
    /** @var array<string, 'analyzed'|'generated'|'omitted'> */
    public private(set) array $files = [];

    public function __construct(
        private readonly RootCheck $check,
        private readonly RootInventory $final,
        private readonly InventoryBudget $budget = new InventoryBudget(),
    ) {
        $this->routes = new RootComparison($final, $budget);
    }

    /** @param array<string, SourceOutcome> $observations */
    public function reconcile(AnalysisCoverage $coverage, array $observations): void
    {
        $initial = $this->check->initial;
        if (!$this->routes->compare($initial) || !$this->failures($coverage) || !$this->exclusions($coverage)) {
            return;
        }
        if (!$this->terminals($coverage, $observations)) {
            return;
        }
        foreach ($initial->files as $name => $_) {
            if (!isset($this->files[$name]) && !$this->verify($name, 'omitted', [])) {
                return;
            }
        }
    }

    private function exclusions(AnalysisCoverage $coverage): bool
    {
        foreach ($this->check->winners as $name => $_) {
            if (!isset($this->check->initial->files[$name]) && !$this->routes->unexpected($name, 'Candidate was absent from the initial survey.')) {
                return false;
            }
        }
        foreach ($coverage->excluded as $path) {
            $name = $path->value();
            if (isset($this->check->initial->files[$name]) || isset($this->routes->directories[$name])) {
                continue;
            }
            if ($this->check->relevant($name) && !$this->routes->unexpected($name, 'Excluded input was absent from the survey.')) {
                return false;
            }
        }

        return true;
    }

    private function failures(AnalysisCoverage $coverage): bool
    {
        foreach ($coverage->failures as $failure) {
            $name = $failure->path->value();
            if ($this->check->initial->covers($name) && !$this->routes->unexpected($name, 'Source discovery, collection or inspection failed.')) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, SourceOutcome> $observations */
    private function terminals(AnalysisCoverage $coverage, array $observations): bool
    {
        foreach ($coverage->generatedExcludedFiles as $path) {
            if (!$this->verify($path->value(), 'generated', [])) {
                return false;
            }
        }
        foreach ($coverage->analyzedFiles as $path) {
            $name = $path->value();
            if (!$this->verify($name, 'analyzed', $observations)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param 'analyzed'|'generated'|'omitted' $status
     * @param array<string, SourceOutcome> $observations
     */
    private function verify(string $name, string $status, array $observations): bool
    {
        $sample = $this->check->initial->files[$name] ?? null;
        if ($sample === null) {
            return !$this->check->relevant($name) || $this->routes->unexpected($name, 'PHP source was absent from the initial survey.');
        }
        if ($this->routes->uncertain($name)) {
            return true;
        }
        if (!$this->routes->reserve($name)) {
            return false;
        }
        if (($this->final->files[$name] ?? null) !== $sample) {
            $this->routes->gap($name, 'PHP source disappeared or changed during analysis.');
        } elseif ($status === 'analyzed') {
            $this->analyzed($name, $observations);
        } else {
            $this->excluded($name, $status);
        }

        return true;
    }

    /** @param 'omitted'|'generated' $status */
    private function excluded(string $name, string $status): void
    {
        if ($status === 'omitted' && !$this->check->omitted($name)) {
            $this->unverified($name, 'No matching collection result for the selected PHP source.');
        } elseif ($status === 'generated' && $this->check->classification($name, $this->budget) !== true) {
            $this->unverified($name, 'Generated header could not be verified.');
        } else {
            $this->files[$name] = $status;
        }
    }

    /** @param array<string, SourceOutcome> $observations */
    private function analyzed(string $name, array $observations): void
    {
        $input = $this->check->input($name);
        $answer = $input === null ? null : ($observations[$input] ?? null);
        if ($this->check->generated === GeneratedFilePolicy::Exclude && $this->check->classification($name, $this->budget) !== false) {
            $this->unverified($name, 'Header classification differs from the accepted parser input or is unknown.');
            return;
        }
        if (!CollectionTerminals::verifiedInput($this->check->initial->files[$name], $name, $answer, $this->check->generated, $this->budget)) {
            $this->unverified($name, 'The analyzed bytes could not be reconciled with the current source.');
            return;
        }
        $this->files[$name] = 'analyzed';
    }

    private function unverified(string $name, string $reason): void
    {
        $this->routes->gap($name, $this->budget->refusal !== null
            ? 'Required source verification: ' . $this->budget->refusal
            : $this->check->inputProblem($name, $reason));
    }
}
