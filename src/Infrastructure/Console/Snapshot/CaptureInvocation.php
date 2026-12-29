<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\MeasurementTransfer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;

/**
 * Synchronous bridge from configured analysis to detached facts.
 *
 * @qmx-threshold coupling.instability 0.866667 -- The same input and policy identity governs reuse, capture and release.
 */
final class CaptureInvocation
{
    private bool $started = false;
    private ?MeasurementTransfer $transfer = null;

    private function __clone() {}

    public function __construct(
        private ?ObservedConfiguration $configuration,
        private readonly InstallSessionInterface $install,
        private readonly ObservedAnalysisInterface $analysis,
        private readonly ExternalClassSpellingInterface $spelling,
        private readonly ObservationAssemblerInterface $assembler,
        private readonly InstallLimits $limits,
        public readonly InvocationScope $scope,
    ) {}

    /**
     * A standalone refusal means no analysis started. Never analyze again after receiving a pair.
     *
     * @param Recording|(Closure(list<SourceOutcome>): void)|null $onOutcomes
     *
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    public function analyze(RunConfiguration $run, MetricRequirement $requirement, Recording|Closure|null $onOutcomes = null): CaptureRefusal|array
    {
        if ($this->started || $this->configuration === null) {
            throw new LogicException('A capture invocation can run only once.');
        }
        $this->started = true;
        try {
            $identity = $this->configuration->identity($run);
            if ($this->configuration->unavailable()) {
                return CaptureRefusal::Observation;
            }
            if ($this->install->limitExceeded()) {
                return CaptureRefusal::InstallationLimit;
            }
            if ($identity === null) {
                return CaptureRefusal::Configuration;
            }
            if (!$this->install->matchesProject($run->projectScope->universe->manifestFacts)) {
                return CaptureRefusal::Binding;
            }

            $pair = $this->observe($run, $requirement, $identity, $this->configuration, $onOutcomes instanceof Recording ? $onOutcomes->sources(...) : $onOutcomes);

            return $this->paired($pair, $onOutcomes instanceof Recording ? $onOutcomes : null, $this->configuration);
        } finally {
            $this->close();
        }
    }

    /**
     * @param CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal} $pair
     *
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    private function paired(CaptureRefusal|array $pair, ?Recording $recording, ObservedConfiguration $configuration): CaptureRefusal|array
    {
        if ($pair instanceof CaptureRefusal || $pair[1] instanceof CaptureRefusal) {
            return $pair;
        }
        $records = $configuration->measurements();
        if ($records === null) {
            return [$pair[0], CaptureRefusal::Observation];
        }
        try {
            // Even a callback-only observer must never receive a reusable pairing right.
            $transfer = new MeasurementTransfer($pair[1], $records($pair[0]));
            if ($recording !== null) {
                $recording->pair($transfer);
                $this->transfer = $transfer;
            }
        } catch (LogicException) {
            return [$pair[0], CaptureRefusal::Binding];
        }

        return [$pair[0], $transfer->observation];
    }

    /**
     * @param array{string, array{paths: list<string>, namespaces: list<string>}} $identity
     * @param (Closure(list<SourceOutcome>): void)|null $onOutcomes
     *
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    private function observe(RunConfiguration $run, MetricRequirement $requirement, array $identity, ObservedConfiguration $configuration, ?Closure $onOutcomes): CaptureRefusal|array
    {
        $request = new ObservationRequest($this->install->attempts(), $this->spelling, $this->limits->maxEntries, $this->limits->maxBytes, $onOutcomes);
        $pair = $this->analysis->analyzeObserved($run, $requirement, $request);
        if ($pair === null) {
            return $this->install->limitExceeded() ? CaptureRefusal::InstallationLimit : CaptureRefusal::Binding;
        }
        [$result, $transfer] = $pair;
        try {
            $evidence = $transfer->take();
            if ($evidence === null || $configuration->identity($run) !== $identity) {
                return [$result, CaptureRefusal::Observation];
            }
            if (!$configuration->matchesPolicy($evidence->policy)) {
                return [$result, CaptureRefusal::Binding];
            }
            $scope = $this->scope->measured($run, $result->measured, $identity);
            if ($scope === null) {
                return [$result, CaptureRefusal::Observation];
            }

            return [$result, $this->assembler->assemble($evidence, $scope, $request, $this->install)];
        } finally {
            $transfer->close();
        }
    }

    /** @param Closure(): void $cancel */
    public function deliver(Recording $recording, Closure $cancel): void
    {
        $transfer = $this->transfer ?? throw new LogicException('Missing measurement transfer.');
        $this->transfer = null;
        $recording->measurements($transfer, $cancel);
    }

    /** Also required when preflight fails before analyze. */
    public function close(): void
    {
        if ($this->configuration !== null) {
            $this->configuration = null;
            $this->scope->close();
            $this->install->abort();
        }
    }
}
