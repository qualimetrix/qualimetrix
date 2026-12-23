<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Closure;
use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\SpellingBindingInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use WeakReference;

/**
 * Correlates the accepted policy generation with the external declaration interval.
 *
 * @phpstan-type AssignmentFacts array{binding: object, prepared: bool, queried: bool, paths: list<\Qualimetrix\Core\Symbol\SymbolPath>|null}
 */
final class ObservedPreparation
{
    /** @var WeakReference<LayerPolicyPreparationInterface>|null */
    private ?WeakReference $policy = null;
    private ?object $binding = null;
    private bool $started = false;
    private bool $prepared = false;
    private ?bool $queried = null;
    private int $limit = 0;

    private function __clone() {}

    public function __serialize(): never
    {
        throw new LogicException('A preparation observation belongs to one live invocation.');
    }

    /**
     * @param array{maxEntries: int, maxBytes: int}|null $graphLimits
     * @param (Closure(list<SourceOutcome>): void)|null $onOutcomes
     */
    public function __construct(
        private readonly DeclarationAttemptsInterface $declarations,
        private readonly int $pathLimit,
        private readonly ?ExternalClassSpellingInterface $spelling = null,
        public readonly ?array $graphLimits = null,
        private ?Closure $onOutcomes = null,
    ) {
        if ($pathLimit < 1) {
            throw new InvalidArgumentException('Assignment observation requires a positive path limit.');
        }
    }

    /** @param list<SourceOutcome>|null $outcomes */
    public function acceptOutcomes(?array $outcomes): void
    {
        $consumer = $this->onOutcomes;
        $this->onOutcomes = null;
        if ($consumer !== null && $outcomes !== null) {
            $consumer($outcomes);
        }
    }

    public function begin(?DependencyGraphBuilderInterface $builder = null): bool
    {
        if ($this->started) {
            throw new LogicException('Observed preparation is single-use.');
        }
        $this->started = true;
        if ($this->spelling !== null && (!$builder instanceof SpellingBindingInterface || !$builder->usesSpelling($this->spelling))) {
            return false;
        }

        return $this->declarations->begin();
    }

    public function acceptedPolicy(LayerPolicyPreparationInterface $policy, object $binding, int $declarations): void
    {
        $this->remember($policy, $binding);
        $this->prepared = true;
        $this->limit = min($this->pathLimit, max(1, $declarations));
    }

    public function disabledPolicy(LayerPolicyPreparationInterface $policy, object $binding): void
    {
        $this->remember($policy, $binding);
        $this->prepared = false;
    }

    private function remember(LayerPolicyPreparationInterface $policy, object $binding): void
    {
        $this->policy = WeakReference::create($policy);
        $this->binding = $binding;
        $this->queried = null;
    }

    public function startSchedule(ProjectScopeJudgement $scope): void
    {
        $policy = $this->current();
        if ($policy === null || $this->binding === null || !$policy->isConfigured()) {
            return;
        }
        if (!$this->prepared || $policy->startAssignmentSchedule($this->binding, $scope, $this->limit)) {
            $this->queried = false;
        }
    }

    public function expectQuery(): void
    {
        if ($this->queried !== null) {
            $this->queried = true;
        }
    }

    /** @return AssignmentFacts|null */
    public function finish(ProjectScopeJudgement $scope, ?RuleExecutionIdentity $identity): ?array
    {
        $policy = $this->current();
        if ($policy === null || $this->binding === null || $this->queried === null) {
            return null;
        }
        $facts = $this->prepared
            ? $policy->finishAssignmentSchedule($this->binding, $scope, $identity)
            : ['queried' => false, 'paths' => null];
        if ($identity === null || $facts === null || $facts['queried'] !== $this->queried) {
            return null;
        }

        return ['binding' => $this->binding, 'prepared' => $this->prepared, ...$facts];
    }

    /**
     * Recheck after profiler, logger and discovery reconciliation callbacks.
     *
     * @param AssignmentFacts|null $facts
     *
     * @return AssignmentFacts|null
     */
    public function confirm(?array $facts): ?array
    {
        return $facts !== null && $this->current() !== null && $facts['binding'] === $this->binding ? $facts : null;
    }

    public function retryAfterTraitFailure(): void
    {
        if ($this->binding !== null && $this->current() === null) {
            throw new LogicException('Lost the prepared layer policy before retry.');
        }
        $this->release();
        $this->declarations->retryAfterTraitFailure();
    }

    public function abort(): void
    {
        $this->release();
        $this->declarations->abort();
    }

    private function release(): void
    {
        $this->current()?->reset();
        $this->retire();
    }

    public function retire(): void
    {
        $this->policy = null;
        $this->binding = null;
    }

    public function current(): ?LayerPolicyPreparationInterface
    {
        $policy = $this->policy?->get();

        return $this->binding !== null && $policy?->isCurrentBinding($this->binding) === true ? $policy : null;
    }
}
