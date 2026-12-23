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
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;

/**
 * Synchronous bridge from configured analysis to detached facts.
 *
 * @qmx-threshold coupling.instability 0.866667 -- The same input and policy identity governs reuse, capture and release.
 */
final class CaptureInvocation
{
    private bool $started = false;

    private function __clone() {}

    public function __construct(
        private ?ObservedConfiguration $configuration,
        private readonly InstallSessionInterface $install,
        private readonly ObservedAnalysisInterface $analysis,
        private readonly ExternalClassSpellingInterface $spelling,
        private readonly ObservationAssemblerInterface $assembler,
        private readonly InstallLimits $limits,
    ) {}

    /**
     * A standalone refusal means no analysis started. Never analyze again after receiving a pair.
     *
     * @param (Closure(list<SourceOutcome>): void)|null $onOutcomes
     *
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    public function analyze(RunConfiguration $run, MetricRequirement $requirement, ?Closure $onOutcomes = null): CaptureRefusal|array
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

            return $this->observe($run, $requirement, $identity, $this->configuration, $onOutcomes);
        } finally {
            $this->close();
        }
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
            $scope = $this->scope($run, $result, $identity);
            if ($scope === null) {
                return [$result, CaptureRefusal::Observation];
            }

            return [$result, $this->assembler->assemble($evidence, $scope, $request, $this->install)];
        } finally {
            $transfer->close();
        }
    }

    public function requestedScope(RunConfiguration $run): ?CaptureScope
    {
        $identity = $this->configuration?->identity($run);

        return $identity === null ? null : $this->scope($run, null, $identity);
    }

    /** @param array{string, array{paths: list<string>, namespaces: list<string>}} $identity */
    private function scope(RunConfiguration $run, ?AnalysisResult $result, array $identity): ?CaptureScope
    {
        $budget = new ScopeBudget($this->limits->maxEntries, $this->limits->maxBytes);
        if (!$budget->row($identity[0])) {
            return null;
        }
        $exclusions = [];
        foreach ($run->pathExcludes as $selector) {
            $definition = $selector->definition;
            if (!$budget->row($definition->kind->value, ':', $definition->value)) {
                return null;
            }
            $exclusions[] = $definition->display();
        }

        return new CaptureScope(
            $result === null ? $run->projectScope : ($result->measured->projectScope ?? throw new LogicException('Observed analysis requires measured scope.')),
            $identity[0],
            $exclusions,
            $identity[1],
            $run->generatedFilePolicy->name,
            $run->autoloadDevPolicy->name,
            $run->hasLiteralNamespaceSuppression,
        );
    }

    /** Also required when preflight fails before analyze. */
    public function close(): void
    {
        if ($this->configuration !== null) {
            $this->configuration = null;
            $this->install->abort();
        }
    }
}
