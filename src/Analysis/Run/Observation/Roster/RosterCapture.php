<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\CollectionTerminals;
use Qualimetrix\Analysis\Run\Preparation\PreparedRun;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;

/** @phpstan-import-type Coverage from SourceRoster */
final readonly class RosterCapture
{
    private function __construct(private PreparedRun $run, private ObservationBudget $budget) {}

    public static function forTransfer(PreparedRun $run, ObservedPreparation $owner, int $maxEntries, int $maxBytes): ?RunEvidence
    {
        $facts = $run->observations;
        if ($facts === null || $facts->assignment === null || $facts->graphInput === null) {
            return null;
        }
        $graph = $run->context->dependencyGraph;
        $policy = $owner->current();
        if ($graph === null || $policy === null) {
            return null;
        }
        $roster = self::capture($run, $maxEntries, $maxBytes);
        if ($roster === null) {
            return null;
        }
        $evidence = new RunEvidence($roster, $graph, $facts->graphInput, $policy, $facts->assignment);

        return $evidence->isCurrent() ? $evidence : null;
    }

    public static function capture(PreparedRun $run, int $maxEntries, int $maxBytes): ?SourceRoster
    {
        $observations = $run->observations;
        if ($observations === null || $observations->selection === null || $observations->collection === null
            || $observations->graphInput === null || $maxEntries < 1 || $maxBytes < 1) {
            return null;
        }
        $capture = new self($run, new ObservationBudget($maxEntries, $maxBytes));

        return $capture->reconcile($observations->selection, $observations->collection, $observations->graphInput, $run->context);
    }

    private function reconcile(PreparedSelection $selection, CollectionEvidence $collection, GraphInputEvidence $graph, AnalysisContext $context): ?SourceRoster
    {
        $attempt = new CollectionTerminals($this->budget->row(...));
        if (!$attempt->collect($collection)) {
            return null;
        }
        $discovery = new SelectionProjection($this->budget);
        $facts = $discovery->capture($selection, $collection, $context->projectScope);
        if ($facts === null) {
            return null;
        }
        $coverage = $this->coverage($attempt->terminals, $discovery->terminals);
        if ($coverage === null) {
            return null;
        }
        $lines = $this->declarationLines($graph, $context->metrics, $attempt->sources);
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
     * @param array<string, true> $sources
     *
     * @return array<string, int>|null
     */
    private function declarationLines(GraphInputEvidence $graph, MetricRepositoryInterface $metrics, array $sources): ?array
    {
        return (new DeclarationSites($this->budget))->join($graph, $metrics->allClassDeclarations(), $sources);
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
            $kind = $failure->kind->value;
            if (!$this->budget->reserve(2, 0, $kind) || !$this->agrees($name, $kind, $collected, $discovered)) {
                return null;
            }
            $failures[] = [$name, $kind];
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
