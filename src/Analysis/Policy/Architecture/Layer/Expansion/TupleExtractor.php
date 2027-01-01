<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Generator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/**
 * Walks a {@see ClassSet} once and collects the distinct observed binding
 * tuples for a {@see TemplateLayerDefinition}.
 *
 * {@see collect()} returns sorted, distinct binding tuples and reports whether
 * any lack a certain witness. Two constraints keep observation aligned with
 * runtime matching:
 *
 * - **Exclude during observation.** The template's {@see ExcludeSpec}
 *   is evaluated AFTER capture binding succeeds, using the substituted
 *   bindings — a class that would be removed from the concrete layer
 *   at runtime is also removed from tuple observation, so excluded classes
 *   do not contribute "phantom" concrete layers.
 *
 * - **First match wins during observation too.** {@see WitnessTally} leaves a
 *   class to the earlier layer that owns it. Instances of one template do not
 *   take from each other: their order is not the author's, and an overlap
 *   between them is a defect of the template worth reporting.
 *
 * - **Mode-aware non-pattern criteria.** Non-pattern criteria
 *   ({@code suffix}, {@code attributes}, {@code implements}, {@code extends})
 *   respect the membership's {@see MatchMode}, and answer it through the same
 *   {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerCriteriaMatcher}
 *   runtime membership uses rather than through a copy kept here. Under
 *   {@see MatchMode::Any} a template may not declare one at all — the
 *   configuration refuses it, because only patterns carry the capture
 *   variables that would bind it to an instance — so what is left is the
 *   {@see MatchMode::All} reading, where every declared kind must match.
 *
 * **Capture-producing vs non-capturing patterns.** Within
 * {@see MembershipSpec::$patterns}, patterns are classified: a pattern that
 * contains at least one `{var}` placeholder is capture-producing; a plain
 * glob is non-capturing. A non-capturing pattern acts as an AND-filter here,
 * regardless of mode — it describes "where the layer lives". Note that
 * runtime matching does NOT read it that way: on the expanded layer both
 * spellings sit in the single {@code patterns} kind, whose entries are OR-ed,
 * so observation is the narrower of the two in this one shape.
 *
 * **Determinism.** Observed tuples are sorted lexicographically by the
 * template's {@see TemplateLayerDefinition::$variables} order so the result
 * is stable across runs even though `metrics->all()` iteration is
 * parallel-collection-sensitive.
 *
 * @phpstan-import-type Observation from WitnessTally
 * @phpstan-import-type Precedence from WitnessTally
 *
 * @qmx-threshold coupling.instability 0.833334 -- Both live and restored contexts use the same criteria and exclusion logic to determine witnesses.
 */
final class TupleExtractor
{
    /**
     * The concrete criteria answer membership under each alternative. Only
     * actual observation captures can make a provisional instance mandatory
     * for the class reaching it. A match on a non-capturing pattern cannot.
     *
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     *
     * @return iterable<string,string> Concrete name => originating template.
     */
    public static function ownInstances(array $entries, ClassContext $context, ExpansionWork $work): iterable
    {
        foreach ($entries as $entry) {
            if (!$entry instanceof TemplateLayerDefinition) {
                continue;
            }
            $work->work->checkMemory(16384);
            $work->template($entry, 1);
            foreach (self::witnesses($entry, [$context], $work) as [$tuple, , $removed]) {
                if ($removed !== CriterionOutcome::Matches) {
                    $work->conditional($entry->nameTemplate, $context->fqn, 0);
                    yield CapturePattern::applySubstitution($entry->nameTemplate, $tuple) => $entry->nameTemplate;
                }
            }
        }
    }

    /**
     * Collects the distinct observed binding tuples for the template, lex-
     * sorted by the template's variable order.
     *
     * Only isolated extractor tests omit the stage's cumulative budget.
     *
     * @param (Closure(string, int): void)|null $reserveOne Template name and one-based position within this template.
     * @param list<LayerDefinition> $earlier Concrete layers of the declarations before this template.
     * @param Precedence|null $precedence Earlier instances for physical placement only.
     *
     * @return Observation
     */
    public function collect(TemplateLayerDefinition $template, ClassSet $classes, ?Closure $reserveOne = null, array $earlier = [], ?array $precedence = null): array
    {
        $budget = $classes->contextFactory->work;

        return $this->collectContexts(
            $template,
            self::contexts($classes),
            \count($classes->classes),
            $budget === null ? null : new ExpansionWork($budget),
            $reserveOne,
            $earlier,
            $precedence,
        );
    }

    /** @return Generator<int,ClassContext> */
    private static function contexts(ClassSet $classes): Generator
    {
        foreach ($classes as $path) {
            yield $classes->contextFor($path);
        }
    }

    /**
     * @param iterable<ClassContext> $contexts Declaration contexts only, resolved lazily or already detached.
     * @param (Closure(string, int): void)|null $reserveOne
     * @param list<LayerDefinition> $earlier Concrete layers of the declarations before this template.
     * @param Precedence|null $precedence Earlier instances for physical placement only.
     *
     * @return Observation
     */
    public function collectContexts(
        TemplateLayerDefinition $template,
        iterable $contexts,
        int $count,
        ?ExpansionWork $work,
        ?Closure $reserveOne = null,
        array $earlier = [],
        ?array $precedence = null,
    ): array {
        $tally = new WitnessTally($earlier, $work, $precedence);
        $reserve = static function (int $position) use ($template, $reserveOne): void {
            $reserveOne?->__invoke($template->nameTemplate(), $position);
        };
        $work?->template($template, $count);
        foreach (self::witnesses($template, $contexts, $work) as $context => [$tuple, $positive, $removed]) {
            $work?->tuple($template, $tuple);
            if ($tally->excludes($tuple, $removed)) {
                continue;
            }
            $work?->precedence($earlier);
            $absorbed = $tally->absorption($tuple, $context);
            if ($absorbed === CriterionOutcome::Matches) {
                continue;
            }
            $own = $removed === CriterionOutcome::DoesNotMatch ? $positive : $removed;
            $tally->witness($tuple, $own, $reserve, $absorbed, $template->nameTemplate, $context->fqn);
        }

        return $tally->observation($template->variables());
    }

    /**
     * Yield before deduplication: the first witness need not be certain.
     * Each class comes with its tuple, the positive outcome and whether the
     * `exclude:` clause removes it.
     *
     * @param iterable<ClassContext> $contexts
     *
     * @return Generator<ClassContext, array{array<string, string>, CriterionOutcome, CriterionOutcome}>
     */
    private static function witnesses(TemplateLayerDefinition $template, iterable $contexts, ?ExpansionWork $work): Generator
    {
        $membership = $template->membership();

        [$captureProducing, $nonCapturePatterns] = self::splitPatterns($membership->patterns, $work);

        \assert($captureProducing !== []);

        foreach ($contexts as $context) {
            if ($context->fqn === '') {
                continue;
            }

            if (!self::passesNonCapturePatterns($nonCapturePatterns, $context)) {
                continue;
            }

            $work?->witness($template, $context->fqn);
            $tuple = self::extractTuple($captureProducing, $context->fqn, $membership->mode, $work);
            if ($tuple === null) {
                continue;
            }

            // Under `match: any` a class that bound through the capture pattern
            // is admitted regardless of the non-pattern criteria.
            $positive = $membership->mode === MatchMode::All
                ? self::nonPatternOutcome($membership, $context)
                : CriterionOutcome::Matches;
            if ($positive !== CriterionOutcome::DoesNotMatch) {
                yield $context => [$tuple, $positive, self::excludeOutcome($membership, $context, $tuple)];
            }
        }
    }

    /**
     * Splits patterns into capture-producing (compiled to {@see CapturePattern})
     * and non-capture raw strings. Both variants use the same Architecture DSL;
     * a bare FQN is a boundary-aware subtree in static and template-expanded
     * membership alike.
     *
     * @param list<string> $patterns
     *
     * @return array{0: list<CapturePattern>, 1: list<string>}
     */
    private static function splitPatterns(array $patterns, ?ExpansionWork $work): array
    {
        $capture = [];
        $nonCapture = [];
        $checkpoint = $work?->checkpoint();
        foreach ($patterns as $pattern) {
            $checkpoint?->__invoke(12 * \strlen($pattern) + 192 * substr_count($pattern, '{'));
            $compiled = CapturePattern::compile($pattern);
            if ($compiled->variableNames !== []) {
                $checkpoint?->__invoke(32 * \count($capture));
                $capture[] = $compiled;
            } else {
                $checkpoint?->__invoke(32 * \count($nonCapture));
                $nonCapture[] = $pattern;
            }
        }

        return [$capture, $nonCapture];
    }

    /**
     * Returns true if the class FQN matches every non-capture pattern
     * (they are an AND-filter). Empty non-capture pattern list trivially passes.
     *
     * @param list<string> $patterns
     */
    private static function passesNonCapturePatterns(array $patterns, ClassContext $context): bool
    {
        foreach ($patterns as $pattern) {
            if (!CapturePattern::matches($pattern, $context->fqn)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the non-pattern criteria admit the class, decided by the same
     * primitive runtime membership uses.
     *
     * Patterns are passed empty on purpose: the capture-producing pattern has
     * already been matched by the caller, and the template's raw {@code {var}}
     * spelling would not match a concrete FQN anyway. What is left is exactly
     * the {@see MatchMode::All} question over the five non-pattern kinds, and
     * {@see LayerCriteriaMatcher} answers it — a second implementation of this
     * predicate lived here once, and it is how observation and matching came to
     * disagree with each other while each looked right on its own.
     *
     * **A kind the run cannot decide admits the class.** Refusing it here would
     * delete the concrete layer, so runtime would never evaluate any class
     * against it and the doubt would come out as a plain non-match with nothing
     * to report. Observing the tuple keeps the layer alive and lets the
     * undecidable membership travel to `architecture.coverage-gap`, where a
     * reader sees it. `architecture.unreachable-layer` may name that layer
     * alongside — noisy rather than silent, which is the failure direction this
     * slice chooses.
     */
    private static function nonPatternOutcome(MembershipSpec $membership, ClassContext $context): CriterionOutcome
    {
        $evaluation = LayerCriteriaMatcher::evaluate(
            $context,
            [],
            $membership->suffix,
            $membership->attributes,
            $membership->memberAttributes,
            $membership->implements,
            $membership->extends,
        );

        return $evaluation->outcome(MatchMode::All);
    }

    /**
     * Whether the template's exclude clause removes the class, evaluated with
     * the bindings produced by the matched capture-producing pattern.
     *
     * Exclude patterns may reference the same capture variables as the template
     * name; substitution happens here and the concrete criteria then go through
     * {@see LayerCriteriaMatcher::excludeOutcome()}, the same entry point runtime
     * membership uses, mode combination included. Non-pattern criteria on
     * exclude do not support captures and pass through verbatim.
     *
     * An exclude clause the run cannot decide does NOT remove the tuple, for
     * the reason {@see nonPatternOutcome()} gives.
     *
     * @param array<string, string> $bindings
     */
    private static function excludeOutcome(MembershipSpec $membership, ClassContext $context, array $bindings): CriterionOutcome
    {
        $exclude = $membership->exclude;
        if ($exclude === null) {
            return CriterionOutcome::DoesNotMatch;
        }
        $substitutedPatterns = array_map(
            static fn(string $pattern): string => CapturePattern::applySubstitution($pattern, $bindings),
            $exclude->patterns,
        );

        return LayerCriteriaMatcher::excludeOutcome($context, $exclude, $substitutedPatterns);
    }

    /**
     * Extracts a binding tuple from the capture-producing patterns, combined
     * per the template's match mode:
     *
     * - {@see MatchMode::Any}: first matching pattern wins; the tuple
     *   contains its captures. Variables not bound by that single match
     *   pass through unbound — they would only be relevant if a later
     *   pattern matches, but {@code any} short-circuits on first hit.
     *
     * - {@see MatchMode::All}: every capture-producing pattern must match,
     *   and the union of bindings must be consistent (same variable mapped
     *   to the same value across patterns).
     *
     * Returns null when no tuple can be produced.
     *
     * @param list<CapturePattern> $patterns
     *
     * @return array<string, string>|null
     */
    private static function extractTuple(array $patterns, string $fqn, MatchMode $mode, ?ExpansionWork $work): ?array
    {
        if ($mode === MatchMode::Any) {
            return self::firstBinding($patterns, $fqn);
        }

        // MatchMode::All
        $union = [];
        foreach ($patterns as $pattern) {
            $bindings = $pattern->match($fqn);
            if ($bindings === null) {
                return null;
            }

            foreach ($bindings as $name => $value) {
                if (isset($union[$name]) && $union[$name] !== $value) {
                    // Conflicting bindings — pattern set is inconsistent for this FQN.
                    return null;
                }
                $work?->binding(\count($union));
                $union[$name] = $value;
            }
        }

        return $union;
    }

    /**
     * @param list<CapturePattern> $patterns
     *
     * @return array<string,string>|null
     */
    private static function firstBinding(array $patterns, string $fqn): ?array
    {
        foreach ($patterns as $pattern) {
            $bindings = $pattern->match($fqn);
            if ($bindings !== null) {
                return $bindings;
            }
        }

        return null;
    }
}
