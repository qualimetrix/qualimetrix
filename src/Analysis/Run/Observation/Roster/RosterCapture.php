<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\CollectionTerminals;
use Qualimetrix\Analysis\Run\Preparation\PreparedRun;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;

/** @phpstan-import-type Coverage from SourceRoster */
final readonly class RosterCapture
{
    private function __construct(private PreparedRun $run, private ObservationBudget $budget) {}

    public static function capture(PreparedRun $run, int $maxEntries, int $maxBytes): ?SourceRoster
    {
        $observations = $run->observations;
        if ($observations === null || $observations->selection === null || $observations->collection === null
            || $observations->graphInput === null || $maxEntries < 1 || $maxBytes < 1) {
            return null;
        }
        $capture = new self($run, new ObservationBudget($maxEntries, $maxBytes));

        return $capture->reconcile($observations->selection, $observations->collection, $observations->graphInput);
    }

    private function reconcile(PreparedSelection $selection, CollectionEvidence $collection, GraphInputEvidence $graph): ?SourceRoster
    {
        $attempt = new CollectionTerminals($this->budget->row(...));
        if (!$attempt->collect($collection)) {
            return null;
        }
        $context = $this->run->context;
        $discovery = new SelectionProjection($this->budget);
        $facts = $discovery->capture($selection, $collection, $context->projectScope);
        if ($facts === null) {
            return null;
        }
        $coverage = $this->coverage($attempt->terminals, $discovery->terminals);
        if ($coverage === null) {
            return null;
        }
        $lines = (new DeclarationSites($this->budget))->join($graph, $context->metrics->allClassDeclarations(), $attempt->sources);
        if ($lines === null) {
            return null;
        }

        return new SourceRoster($lines, [
            'outcomes' => $collection->outcomes,
            'removedPaths' => $collection->removedPaths,
            'inspectionFailures' => $collection->inspectionFailures,
        ], $coverage, $facts, $context->projectScope);
    }

    /**
     * @param array<string, string> $collected
     * @param array<string, string> $discovered
     *
     * @return Coverage|null
     */
    private function coverage(array $collected, array $discovered): ?array
    {
        $coverage = $this->run->coverage;
        if (\count($collected) + \count($discovered) !== $coverage->discoveredFiles() + $coverage->excludedCount()) {
            return null;
        }
        $groups = ['analyzed' => $coverage->analyzedFiles, 'generated' => $coverage->generatedExcludedFiles, 'excluded' => $coverage->excluded];
        foreach ($groups as $kind => $paths) {
            foreach ($paths as $path) {
                $name = $path->value();
                if (!$this->agrees($name, $kind, $collected, $discovered)) {
                    return null;
                }
            }
        }
        $failures = [];
        foreach ($coverage->failures as $failure) {
            $name = $failure->path->value();
            if (!$this->agrees($name, $failure->kind->value, $collected, $discovered)) {
                return null;
            }
            $failures[$name] = $failure->kind->value;
        }

        return [
            'analyzedFiles' => $coverage->analyzedFiles,
            'generatedExcludedFiles' => $coverage->generatedExcludedFiles,
            'excluded' => $coverage->excluded,
            'failures' => $failures,
        ];
    }

    /**
     * @param array<string, string> $collected
     * @param array<string, string> $discovered
     */
    private function agrees(string $name, string $kind, array $collected, array $discovered): bool
    {
        return $this->budget->row($name) && ($collected[$name] ?? $discovered[$name] ?? null) === $kind;
    }
}
