<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Filter;

use Qualimetrix\Analysis\Finding\Contract\Finding;

/**
 * One step of the finding pipeline: a list of findings in, a list of
 * findings out.
 *
 * **Why this exists next to {@see FindingFilterInterface} instead of
 * replacing it.** Most stages really are per-finding predicates, and
 * `shouldInclude(): bool` states that plainly; nothing is gained by making
 * `PathExclusionFilter` reason about lists. But a predicate cannot express
 * *rewriting* a finding it keeps, and the baseline ceiling has to: a group
 * measured against an entry it exceeds is reported at Error carrying the
 * level it was accepted at, and
 * {@see Finding} is `final readonly` with no `with*` helper. Nor can a
 * predicate see a *group*: the ceiling's decision is about every finding
 * sharing one identity at once, which no per-finding callback can observe.
 *
 * A predicate becomes a stage through {@see PredicateFilterStage}, so every
 * stage answers with the same {@see FindingFilterStageResult} and names itself
 * by one {@see FindingFilterStage}.
 *
 * **What a stage learns beyond the findings is not part of this contract.**
 * The baseline ceiling also reports the entries whose identity never appeared,
 * as a `list<BaselineEntry>`. That type belongs to Baseline, which depends on
 * Finding, so carrying the list here would close a cycle, and an untyped
 * diagnostics bag would lose the type that makes the report checkable. A caller
 * that wants the entries holds the ceiling stage by its own type and asks it
 * directly; a caller that only filters never learns they exist.
 */
interface FindingFilterStageInterface
{
    /**
     * Which stage this is — the identity a pipeline-order assertion reads.
     */
    public function stage(): FindingFilterStage;

    /**
     * @param list<Finding> $findings
     */
    public function apply(array $findings): FindingFilterStageResult;
}
