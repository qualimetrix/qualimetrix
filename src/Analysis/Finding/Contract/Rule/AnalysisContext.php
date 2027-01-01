<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** @phpstan-import-type Evidence from \Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage */
final readonly class AnalysisContext
{
    /** @var array<string, array<string, ThresholdOverride>> */
    private array $thresholdWinners;

    /**
     * The default describes a complete hand-built test context. Production
     * passes the measured judgement explicitly, including counterfactual rule
     * executions that must answer the same scope question as their baseline.
     *
     * @param array<string, list<ThresholdOverride>> $thresholdOverrides Per-file threshold overrides
     *
     * @qmx-threshold code-smell.constructor-overinjection 9 -- One rule execution carries its measured evidence and population binding; collection completeness cannot be inferred from scope selection.
     */
    public function __construct(
        public MetricRepositoryInterface $metrics,
        public ?DependencyGraphInterface $dependencyGraph = null,
        public ?NamespaceTree $namespaceTree = null,
        public array $thresholdOverrides = [],
        public ProjectScopeJudgement $projectScope = new ProjectScopeJudgement(),
        private ?PopulationSession $populationSession = null,
        public ?RuleExecutionIdentity $executionIdentity = null,
        public bool $collectionComplete = true,
    ) {
        $winners = [];
        foreach ($thresholdOverrides as $overrides) {
            foreach ($overrides as $override) {
                $key = $override->subject->toCanonical();
                $winner = $winners[$key][$override->rulePattern] ?? null;
                if (self::wins($override, $winner)) {
                    $winners[$key][$override->rulePattern] = $override;
                }
            }
        }
        $this->thresholdWinners = $winners;
    }

    /** @internal Finding execution binds a fresh accounting session. */
    public function withPopulationTrace(PopulationSession $session, ?RuleExecutionIdentity $identity = null): self
    {
        return new self($this->metrics, $this->dependencyGraph, $this->namespaceTree, $this->thresholdOverrides, $this->projectScope, $session, $identity, $this->collectionComplete);
    }

    public function expectsPolicy(string $owner, string $key): bool
    {
        return $this->populationSession?->policy?->expects($owner, $key) ?? false;
    }

    /**
     * @param list<string> $reasons Every unresolved reason, even alongside proven breaches.
     * @param list<\Qualimetrix\Analysis\Finding\Contract\Finding> $breaches The validator findings returned for this obligation.
     * @param list<Evidence> $evidence Positive observations independent of breaches and unresolved reasons.
     */
    public function recordPolicy(string $owner, string $key, array $reasons = [], array $breaches = [], ?string $skipped = null, int $outside = 0, array $evidence = []): void
    {
        $ledger = $this->populationSession->policy ?? throw new LogicException('No policy obligations in this execution.');
        $ledger->record($owner, $key, $reasons, $breaches, $skipped, $outside, $evidence);
    }

    public function requiresEvidence(string $producer, FindingChannel $channel, SymbolLevel $level): bool
    {
        return $this->populationSession?->requiresEvidence($producer, $channel, $level) ?? true;
    }

    /** @param iterable<GateInput> $inputs */
    public function admit(string $producer, FindingChannel $channel, SymbolLevel $level, PopulationIdentity $identity, ChannelDeclaration $declaration, iterable $inputs): bool
    {
        $failed = $declaration->populationFailure($channel, $level, $identity, $inputs);
        if ($failed !== null) {
            $this->limitWatch()?->recordNotAdmitted($producer, $identity);
        }
        $this->limitWatch()?->observation?->admission($channel, $level, $identity, $failed);
        $this->populationSession?->record($producer, $channel, $level, $identity, $declaration, $failed['gate'] ?? null, $failed['reason'] ?? null, $failed['dataGap'] ?? true);
        return $failed === null;
    }

    public function compared(string $producer, MetricSubject $subject, ?\Qualimetrix\Analysis\Finding\Contract\Severity $severity): void
    {
        $this->limitWatch()?->observation?->compared(
            $producer,
            $subject,
            \Qualimetrix\Analysis\Finding\Contract\Control\ComparisonOutcome::from($severity->value ?? 'below'),
        );
    }

    /** Resolve exact spelling once: a repository lookup alone can fold the name. */
    public function watchSubject(?string $subject): ?LimitWatch
    {
        if ($subject === null || !str_starts_with($subject, 'ns:')) {
            return null;
        }
        foreach ($this->metrics->all(SymbolLevel::Namespace_) as $info) {
            if ($info->symbolPath->toCanonical() === $subject) {
                $metrics = $this->metrics->get($info->symbolPath);
                return LimitWatch::forSubject($subject, static fn(string $key): int|float|null => $metrics->get($key));
            }
        }
        return LimitWatch::forSubject($subject, static fn(string $key): null => null);
    }

    /**
     * Where a rule reports the boundaries it judges a subject against, or null
     * when this execution is not watched. Call it with `?->`, so that an
     * ordinary run does not build the boundaries at all.
     */
    public function limitWatch(): ?LimitWatch
    {
        return $this->populationSession?->limitWatch;
    }

    /**
     * Finds the most specific threshold override bound to an exact subject.
     *
     * FileProcessor expands class and property controls to their applicable
     * declaration subjects before transport. Rules therefore never reconstruct
     * ownership from presentation file/line metadata.
     */
    public function getThresholdOverride(string $ruleName, MetricSubject $subject): ?ThresholdOverride
    {
        return $this->thresholdWinners[$subject->toCanonical()][$ruleName] ?? null;
    }

    /** Lines the override covers; one without an end covers everything after it. */
    private static function span(ThresholdOverride $override): int
    {
        return $override->endLine !== null ? $override->endLine - $override->line : \PHP_INT_MAX;
    }

    private static function wins(ThresholdOverride $override, ?ThresholdOverride $winner): bool
    {
        if ($winner === null) {
            return true;
        }
        $specificity = $override->controlScope->specificity();
        $winnerSpecificity = $winner->controlScope->specificity();

        return $specificity > $winnerSpecificity
            || ($specificity === $winnerSpecificity && self::span($override) < self::span($winner));
    }
}
