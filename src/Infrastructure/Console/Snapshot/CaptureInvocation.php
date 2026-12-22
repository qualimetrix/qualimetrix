<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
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

/** Synchronous bridge from configured analysis to detached facts. */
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
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    public function analyze(RunConfiguration $run, MetricRequirement $requirement): CaptureRefusal|array
    {
        if ($this->started || $this->configuration === null) {
            throw new LogicException('A capture invocation can run only once.');
        }
        $this->started = true;
        try {
            $identity = $this->configuration->identity($run);
            if ($identity === null) {
                return CaptureRefusal::Configuration;
            }

            return $this->observe($run, $requirement, $identity, $this->configuration);
        } finally {
            $this->close();
        }
    }

    /**
     * @param array{string, array{paths: list<string>, namespaces: list<string>}} $identity
     *
     * @return CaptureRefusal|array{AnalysisResult, AnalysisObservation|CaptureRefusal}
     */
    private function observe(RunConfiguration $run, MetricRequirement $requirement, array $identity, ObservedConfiguration $configuration): CaptureRefusal|array
    {
        $request = new ObservationRequest($this->install->attempts(), $this->spelling, $this->limits->maxEntries, $this->limits->maxBytes);
        $pair = $this->analysis->analyzeObserved($run, $requirement, $request);
        if ($pair === null) {
            return CaptureRefusal::Binding;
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

    /** @param array{string, array{paths: list<string>, namespaces: list<string>}} $identity */
    private function scope(RunConfiguration $run, AnalysisResult $result, array $identity): ?CaptureScope
    {
        $budget = new ScopeBudget($this->limits->maxEntries, $this->limits->maxBytes);
        if (!$budget->row($identity[0]) || !$budget->fields($identity[1]) || !$this->measuredScopeFits($result, $budget)) {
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
            $result->measured->projectScope ?? throw new LogicException('Observed analysis requires measured scope.'),
            $identity[0],
            $exclusions,
            $identity[1],
            $run->generatedFilePolicy->name,
            $run->autoloadDevPolicy->name,
            $run->hasLiteralNamespaceSuppression,
        );
    }

    private function measuredScopeFits(AnalysisResult $result, ScopeBudget $budget): bool
    {
        $scope = $result->measured->projectScope ?? throw new LogicException('Observed analysis requires measured scope.');
        $universe = $scope->universe;
        // The roster admits the identical judgement. ValueScopeJudgement also
        // stores the root, a path list and a merged, deduplicated PSR-4 map.
        $root = $universe->projectRoot->value();
        if (!$budget->row($root, $root) || !$budget->fields([$scope->paths, $scope->paths, $scope->uncoveredRoots, $scope->installedConfigurationSources])) {
            return false;
        }
        foreach ($scope->reasonEntries() as $reason) {
            if (!$budget->row() || !$budget->fields($reason->data)) {
                return false;
            }
        }

        return $budget->fields([$universe->denominator, $universe->prunedTargets, $universe->pathResolutions])
            && $this->manifestFits($result, $budget);
    }

    private function manifestFits(AnalysisResult $result, ScopeBudget $budget): bool
    {
        $manifest = $result->measured->projectScope?->universe->manifestFacts;
        if ($manifest === null || !$budget->row($manifest->root->value(), $manifest->name, $manifest->vendorDirectory)) {
            return false;
        }
        foreach ($manifest->issues as $issue) {
            if (!$budget->row($issue->source, $issue->detail) || !$budget->fields($issue->location)) {
                return false;
            }
        }
        foreach ([$manifest->production, $manifest->development] as $section) {
            // Both maps bound the merged map without rebuilding it.
            if (!$budget->fields([$section->mappings, $section->psr4Roots()])) {
                return false;
            }
        }

        return true;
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
