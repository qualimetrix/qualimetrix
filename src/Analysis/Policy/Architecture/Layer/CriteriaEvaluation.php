<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Closure;
use LogicException;

/**
 * The outcome of walking one criterion spec against one class: which kinds
 * fired, and which kinds could not be answered at all.
 *
 * Produced by {@see LayerCriteriaMatcher::evaluate()} for the positive
 * ({@see MembershipSpec}) and the exclude ({@see ExcludeSpec}) side alike.
 * {@see outcome()} is the single place where a {@see MatchMode} turns the two
 * lists into one verdict — positive membership, exclusion, and template
 * observation all ask it, so a mode rule cannot hold on one side of the slice
 * and not the other. That divergence is exactly what let template observation
 * and runtime matching disagree about non-pattern criteria.
 */
final readonly class CriteriaEvaluation
{
    /**
     * @param list<MatchedCriterion> $matched Descriptors of the kinds that
     *                                        fired, in declaration order: at
     *                                        most one per kind.
     * @param list<MatchedCriterionKind> $undecidable Kinds the class declared
     *                                                a criterion for and the
     *                                                run has no facts to
     *                                                answer — see
     *                                                {@see CriterionOutcome::Undecidable}.
     *                                                Disjoint from
     *                                                {@see $matched} by
     *                                                construction: a kind that
     *                                                fired is answered.
     */
    public function __construct(
        public array $matched,
        public array $undecidable,
        private int $declaredKinds,
    ) {
        if ($declaredKinds < \count($matched) + \count($undecidable) || $declaredKinds > 6) {
            throw new LogicException('Invalid number of declared criterion kinds.');
        }
    }

    /**
     * Combines the per-kind outcomes under the spec's own mode, three-valued.
     *
     * {@see MatchMode::Any} is Kleene OR: one firing kind decides the spec
     * regardless of what the undecidable ones would have said, and only a run
     * that decided every declared kind may answer {@see CriterionOutcome::DoesNotMatch}.
     * {@see MatchMode::All} is Kleene AND, mirrored: one kind that definitively
     * did not fire decides, and every declared kind must fire before the spec
     * may answer {@see CriterionOutcome::Matches}.
     */
    public function outcome(MatchMode $mode): CriterionOutcome
    {
        return self::combine($mode, \count($this->matched), \count($this->undecidable), $this->declaredKinds);
    }

    /**
     * @param Closure(MatchedCriterionKind):list<string> $operands
     *
     * @return Closure(int):CriterionOutcome
     */
    public function alternatives(MatchMode $mode, UnresolvedCriteria $facts, Closure $operands): Closure
    {
        $fixed = $this->outcome($mode);
        if ($fixed !== CriterionOutcome::Undecidable) {
            return static fn(int $alternative): CriterionOutcome => $fixed;
        }
        $answers = [];
        foreach ($this->undecidable as $kind) {
            $answers[] = $facts->disjunction($kind, $operands($kind));
        }
        return fn(int $alternative): CriterionOutcome => $this->refined($mode, $answers, $alternative);
    }

    /** @param list<Closure(int):CriterionOutcome> $answers */
    private function refined(MatchMode $mode, array $answers, int $alternative): CriterionOutcome
    {
        $hits = \count($this->matched);
        $open = 0;
        foreach ($answers as $answer) {
            $outcome = $answer($alternative);
            $hits += (int) ($outcome === CriterionOutcome::Matches);
            $open += (int) ($outcome === CriterionOutcome::Undecidable);
        }
        return self::combine($mode, $hits, $open, $this->declaredKinds);
    }

    private static function combine(MatchMode $mode, int $decided, int $open, int $declared): CriterionOutcome
    {
        if ($mode === MatchMode::Any) {
            if ($decided !== 0) {
                return CriterionOutcome::Matches;
            }

            return $open === 0 ? CriterionOutcome::DoesNotMatch : CriterionOutcome::Undecidable;
        }

        if ($decided === $declared) {
            return CriterionOutcome::Matches;
        }

        // Every declared kind is either a hit or unanswerable: the ones left
        // would decide the spec, and the run cannot say which way.
        if ($open !== 0 && $decided + $open === $declared) {
            return CriterionOutcome::Undecidable;
        }

        return CriterionOutcome::DoesNotMatch;
    }
}
