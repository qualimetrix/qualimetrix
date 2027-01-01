<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootInventory;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Analysis\Run\Source\SourceStream;

/** Reconcile the route, parser input and final file, independently of Git line marking. */
final class RootReconciliation
{
    /** @var array<string, true> */
    private array $directories = [];
    /** @var array<string, 'analyzed'|'generated'|'omitted'> */
    private array $files = [];
    /** @var array<string, string> */
    private array $gaps;

    public function __construct(
        private readonly RootInventory $initial,
        private readonly RootInventory $final,
        private readonly InventoryBudget $budget,
    ) {
        $this->gaps = $initial->gaps + $final->gaps;
        foreach ($initial->directories as $name => $identity) {
            if (isset($final->directories[$name]) && $identity->sameAs($final->directories[$name])) {
                $this->directories[$name] = true;
            } else {
                $this->gaps[$name] = 'Directory disappeared or changed identity.';
            }
        }
        foreach ($final->directories as $name => $_) {
            if (!isset($initial->directories[$name])) {
                $this->gaps[$name] = 'Directory appeared during analysis.';
            }
        }
        foreach ($final->files as $name => $_) {
            if (!isset($initial->files[$name])) {
                $this->gaps[$name] = 'PHP source appeared during analysis.';
            }
        }
    }

    /**
     * @param array<string, string> $inputs
     * @param array<string, SourceOutcome> $observations
     */
    public function reconcile(AnalysisCoverage $coverage, array $inputs, array $observations, GeneratedFilePolicy $policy, ?RequiredHeaders $headers): void
    {
        foreach ($coverage->failures as $failure) {
            $this->gaps[$failure->path->value()] = 'Source discovery, collection or inspection failed.';
        }
        $generated = $analyzed = [];
        foreach ($coverage->generatedExcludedFiles as $path) {
            if (isset($this->initial->files[$path->value()])) {
                $generated[$path->value()] = true;
            }
        }
        foreach ($coverage->analyzedFiles as $path) {
            if (isset($this->initial->files[$path->value()])) {
                $analyzed[$path->value()] = true;
            }
        }
        $this->verifyFiles($inputs, $observations, $policy, $headers, $generated, $analyzed);
    }

    /**
     * @param array<string, string> $inputs
     * @param array<string, SourceOutcome> $observations
     * @param array<string, true> $generated
     * @param array<string, true> $analyzed
     */
    private function verifyFiles(array $inputs, array $observations, GeneratedFilePolicy $policy, ?RequiredHeaders $headers, array $generated, array $analyzed): void
    {
        foreach ($this->initial->files as $name => $sample) {
            if (!$this->budget->hasHeadroom()) {
                $this->gaps['.'] = 'Insufficient memory to verify the remaining required sources.';
                return;
            }
            if (($this->final->files[$name] ?? null) !== $sample) {
                $this->gaps[$name] = 'PHP source disappeared or changed during analysis.';
                continue;
            }
            if (isset($this->gaps[$name])) {
                continue;
            }
            if (isset($generated[$name])) {
                $this->generated($name, $headers);
            } elseif (isset($inputs[$name]) !== isset($analyzed[$name])) {
                $this->gaps[$name] = 'No matching collection result for the selected PHP source.';
            } elseif (isset($inputs[$name])) {
                $this->analyzed($name, $observations[$inputs[$name]] ?? null, $policy, $headers);
            } else {
                $this->files[$name] = 'omitted';
            }
        }
    }

    private function generated(string $name, ?RequiredHeaders $headers): void
    {
        if ($headers?->verifiedClassification($name) === true) {
            $this->files[$name] = 'generated';
        } else {
            $this->gaps[$name] = 'Generated header could not be verified.';
        }
    }

    private function analyzed(string $name, ?SourceOutcome $answer, GeneratedFilePolicy $policy, ?RequiredHeaders $headers): void
    {
        if ($policy === GeneratedFilePolicy::Exclude && ($headers?->verifiedClassification($name) !== false || $answer?->proof?->generated !== false)) {
            $this->gaps[$name] = 'Header classification differs from the accepted parser input or is unknown.';
            return;
        }
        if ($answer === null || !$this->verified($name, $answer)) {
            $this->gaps[$name] = 'The analyzed bytes could not be reconciled with the current source.';
            return;
        }
        $this->files[$name] = 'analyzed';
    }

    private function verified(string $name, SourceOutcome $answer): bool
    {
        $proof = $answer->proof;
        if ($answer->failure !== null || $proof === null || $answer->slot->publishedPath->value() !== $name) {
            return false;
        }
        $sample = $this->initial->files[$name];
        if ((array) $proof->binding !== $sample) {
            return false;
        }
        $current = SourceStream::digest($sample['canonicalPath'], $answer->slot->lexicalPath, $proof->length, $stable);

        return $stable === $sample && $current !== false && $current['digest'] === $proof->sha256;
    }

    public function result(): RequiredRootEvidence
    {
        return new RequiredRootEvidence($this->directories, $this->files, $this->gaps);
    }
}
