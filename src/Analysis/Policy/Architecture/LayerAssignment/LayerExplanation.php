<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use Generator;
use LogicException;
use OutOfBoundsException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriteriaEvaluation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipResult;

/** One concrete layer at the time its class context was resolved. */
final readonly class LayerExplanation
{
    public MembershipResult $membership;
    public CriteriaEvaluation $positiveCriteria;
    public ?CriteriaEvaluation $exclusionCriteria;
    public CriterionOutcome $positive;
    public ?CriterionOutcome $exclusion;
    public bool $exclusionApplied;
    public bool $exposed;

    public function __construct(public LayerDefinition $layer, public ClassContext $context)
    {
        $this->membership = $layer->matches($context);
        $spec = $layer->membership;
        $this->positiveCriteria = LayerCriteriaMatcher::evaluateMembership($context, $spec);
        $this->positive = $this->positiveCriteria->outcome($spec->mode);
        $exclude = $spec->exclude;
        $this->exclusionCriteria = $exclude === null ? null : LayerCriteriaMatcher::evaluateExclusion($context, $exclude, $exclude->patterns);
        $this->exclusion = $exclude === null ? null : $this->exclusionCriteria?->outcome($exclude->mode);
        $this->exclusionApplied = $exclude !== null && ($this->membership->matched || $this->membership->isExcluded());
        $this->exposed = $layer->exposesClass($context->fqn);
    }

    public static function forLayer(LayerRegistry $registry, int $index, string $observedFqn): self
    {
        $layer = $registry->definitions()[$index] ?? throw new OutOfBoundsException('Unknown layer index.');
        $context = $registry->contextFactory->cachedObserved($observedFqn);
        if ($context === null || !$context->graphBacked) {
            throw new LogicException('Layer explanation requires an already resolved class context.');
        }

        return new self($layer, $context);
    }

    /**
     * A failed alternative invalidates the entire explanation, including earlier rows.
     *
     * @return Generator<int, array{side: 'positive'|'exclude', kind: \Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind, position: int, value: string, outcome: CriterionOutcome}>
     */
    public function alternatives(): Generator
    {
        $spec = $this->layer->membership;
        foreach (['positive' => $spec, 'exclude' => $spec->exclude] as $side => $criteria) {
            if ($criteria === null) {
                continue;
            }
            foreach (CriterionAlternatives::evaluate($this->context, $criteria) as $answer) {
                yield ['side' => $side] + $answer;
            }
        }
    }

    /** Exercise even late regex failures without retaining every alternative. */
    public function verify(): void
    {
        iterator_count($this->alternatives());
        iterator_count($this->exposures());
    }

    /** @return Generator<int, array{position: int, pattern: string, matches: bool}> */
    public function exposures(): Generator
    {
        foreach ($this->layer->exposes() ?? [] as $position => $pattern) {
            yield ['position' => $position, 'pattern' => $pattern->rawPattern, 'matches' => $pattern->match($this->context->fqn) !== null];
        }
    }
}
