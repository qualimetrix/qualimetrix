<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuild;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ObservedGraphBuilderInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;

/** Invocation-local reconciliation of verified worker replies with discovery. */
final class CollectionAttempts
{
    /** @var array<string, string> Published path to lexical input, in discovery order */
    private array $inputs = [];

    /** @var array<string, SourceOutcome> */
    private array $removed = [];

    /** @var array<string, SourceOutcome>|null */
    private ?array $pending = null;
    private bool $valid = true;

    public function __construct(DiscoveryResult $discovery)
    {
        foreach ($discovery->discoveredFiles->eligibleFiles as $index => $file) {
            $input = $file->getPathname();
            $path = $discovery->publishedByInput[$input] ?? null;
            if ($path === null || !isset($discovery->eligiblePaths[$index]) || !$path->equals($discovery->eligiblePaths[$index])) {
                $this->valid = false;

                return;
            }
            $this->inputs[$path->value()] = $input;
        }
        $count = \count($this->inputs);
        $this->valid = $count === \count($discovery->eligiblePaths) && $count === \count($discovery->publishedByInput);
    }

    public function record(CollectionPhaseOutput $output): void
    {
        if (!$this->valid || $this->pending !== null || $output->observations === null) {
            $this->valid = false;

            return;
        }
        $this->pending = $this->reconcile($output, $output->observations);
        $this->valid = $this->pending !== null;
    }

    /** Called with the output just recorded in the same attempt. Do not retain it across retries. */
    public function tryObservedBuild(
        DependencyGraphBuilderInterface $builder,
        CollectionPhaseOutput $output,
        ?ObservedPreparation $observation = null,
    ): ?DependencyGraphBuild {
        if (!$this->valid || $this->pending === null || !$builder instanceof ObservedGraphBuilderInterface) {
            return null;
        }

        return $builder->buildObserved($output->dependencies, $output->classLikeDeclarations, ...($observation->graphLimits ?? []));
    }

    public function reject(string $path): void
    {
        $row = $this->pending[$path] ?? null;
        // Drop all survivors before the caller starts the next collection.
        $this->pending = null;
        if ($row === null || $row->failure !== null) {
            $this->valid = false;

            return;
        }
        $this->removed[$path] = $row;
    }

    /** @param list<AnalysisFailure> $inspectionFailures */
    public function finish(array $inspectionFailures, ?LoggerInterface $diagnostics = null, ?ObservedPreparation $observation = null): ?CollectionEvidence
    {
        $evidence = $this->evidence($inspectionFailures);
        $observation?->acceptOutcomes($evidence?->outcomes);
        $diagnostics?->debug('Collection evidence reconciliation completed', ['roster_verified' => $evidence !== null]);

        return $evidence;
    }

    /** @param list<AnalysisFailure> $inspectionFailures */
    private function evidence(array $inspectionFailures): ?CollectionEvidence
    {
        if (!$this->valid || $this->pending === null) {
            return null;
        }
        $this->valid = false;
        $ordered = [];
        foreach ($this->inputs as $path => $input) {
            $ordered[] = $this->removed[$path] ?? $this->pending[$path];
        }

        return new CollectionEvidence(
            $ordered,
            array_map(static fn(SourceOutcome $row): string => $row->slot->publishedPath->value(), array_values($this->removed)),
            array_map(static fn(AnalysisFailure $failure): string => $failure->path->value(), $inspectionFailures),
        );
    }

    /**
     * Collection authenticates the attempt against its original slots. Here we
     * check the surviving roster and the terminals actually published by fold.
     *
     * @param list<SourceOutcome> $rows
     *
     * @return array<string, SourceOutcome>|null
     */
    private function reconcile(CollectionPhaseOutput $output, array $rows): ?array
    {
        $expected = array_diff_key($this->inputs, $this->removed);
        if (!array_is_list($rows) || \count($rows) !== \count($expected) || \count($rows) !== $output->totalFiles()) {
            return null;
        }
        $terminals = self::terminals($output);
        $pending = [];
        foreach ($expected as $path => $input) {
            $ordinal = \count($pending);
            $row = $rows[$ordinal];
            if (!self::matches($row, $ordinal, $input, (string) $path, $rows[0]->slot->correlation)
                || !\array_key_exists($path, $terminals) || $terminals[$path] !== $row->failure) {
                return null;
            }
            $pending[$path] = $row;
        }

        return $pending;
    }

    /** @return array<string, \Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind|null> */
    private static function terminals(CollectionPhaseOutput $output): array
    {
        $terminals = [];
        foreach ($output->analyzedFiles as $path) {
            $terminals[$path->value()] = null;
        }
        foreach ($output->failures as $failure) {
            $terminals[$failure->filePath->value()] = $failure->failureKind();
        }

        return $terminals;
    }

    private static function matches(SourceOutcome $row, int $ordinal, string $input, string $path, string $correlation): bool
    {
        $slot = $row->slot;

        return $slot->correlation === $correlation && $slot->ordinal === $ordinal
            && $slot->lexicalPath->value() === $input && $slot->publishedPath->value() === $path
            && $row->isValid();
    }
}
