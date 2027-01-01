<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;

/**
 * Stateless evaluator that walks the six criterion kinds (patterns,
 * suffix, attributes, member attributes, implements, extends) against a {@see ClassContext}
 * and returns a {@see CriteriaEvaluation}.
 *
 * Shared between positive ({@see MembershipSpec}) and exclude
 * ({@see ExcludeSpec}) evaluation, and between runtime membership
 * ({@see LayerDefinition::matches()}) and template observation
 * ({@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor}).
 * The mode-combining rules do not differ per call site either: they live once,
 * in {@see CriteriaEvaluation::outcome()}. A second copy of this predicate is
 * how observation and matching came to disagree about non-pattern criteria
 * while each looked right on its own.
 *
 * Lives next to {@see LayerDefinition} because it implements the
 * criterion-walking primitive that {@see LayerDefinition::matches()}
 * orchestrates. Architecture patterns retain their own capture-aware DSL and
 * therefore compile through {@see CapturePattern}, not the Core selector
 * language.
 *
 * @internal Shared by concrete layers, template observation and assignment explanations.
 */
final class LayerCriteriaMatcher
{
    /** A declaration exists, but neither its header nor any ancestry is usable. */
    public static function nameOnlyContext(string $name): ClassContext
    {
        return new ClassContext(
            $name,
            ClassContext::deriveShortName($name),
            ancestryCuts: ['parentChain' => [$name], 'interfaces' => []],
            implicitStringableKnown: false,
            declarationAnalysed: false,
        );
    }

    /**
     * Walks the six criterion kinds against the class context and returns
     * both halves of the answer: the matched-criterion descriptors (in
     * declaration order: patterns, suffix, attributes, member attributes, implements, extends)
     * and the declared kinds this run has no facts to decide. Empty/missing
     * criterion kinds appear in neither list.
     *
     * **Which kinds can be undecidable, and why exactly those.** `patterns`
     * and `suffix` are derived from the FQN the caller already holds, so they
     * are always decided. `attributes` is decided iff the run analysed this
     * symbol's own declaration — attributes sit on the class itself and reach
     * no further. `implements` and `extends` read a transitive closure, so
     * they are decided only when the closure THEY read was not cut: a
     * truncated chain can still PROVE a hit (the evidence found stands), but it
     * cannot prove the absence of one. `extends` reads the parent-class chain
     * alone, since no interface declares a parent class; `implements` reads
     * that chain and the interfaces above it.
     *
     * @param list<string> $patterns Patterns exactly as the user wrote them.
     * @param list<string> $suffix
     * @param list<string> $attributes
     * @param list<string> $memberAttributes
     * @param list<string> $implements
     * @param list<string> $extends
     */
    public static function evaluate(
        ClassContext $context,
        array $patterns,
        array $suffix,
        array $attributes,
        array $memberAttributes,
        array $implements,
        array $extends,
    ): CriteriaEvaluation {
        if ([$suffix, $attributes, $memberAttributes, $implements, $extends] === [[], [], [], [], []]) {
            return self::evaluatePatterns($context, $patterns);
        }

        self::refuseUnbackedCriteria($context, $attributes, $memberAttributes, $implements, $extends);

        $parentChainKnown = self::decidable($extends, $context->unresolvedAncestors('parents'));
        $interfacesKnown = self::decidable($implements, $context->unresolvedAncestors('interfaces'));

        return self::evaluateKinds([
            [self::matchPatterns($context, $patterns), $patterns, true, MatchedCriterionKind::Pattern],
            [self::matchSuffix($context, $suffix), $suffix, true, MatchedCriterionKind::Suffix],
            [self::matchFromSet($attributes, $context->attributeFqnSet, MatchedCriterionKind::Attribute), $attributes, $context->declarationAnalysed, MatchedCriterionKind::Attribute],
            [self::matchFromSet($memberAttributes, $context->memberAttributeFqnSet, MatchedCriterionKind::MemberAttribute), $memberAttributes, $context->declarationAnalysed, MatchedCriterionKind::MemberAttribute],
            [self::matchFromSet($implements, $context->interfaceSet, MatchedCriterionKind::Implements), $implements, $interfacesKnown, MatchedCriterionKind::Implements],
            [self::matchFromSet($extends, $context->parentClassSet, MatchedCriterionKind::Extends), $extends, $parentChainKnown, MatchedCriterionKind::Extends],
        ]);
    }

    /** @param list<array{0: ?MatchedCriterion, 1: list<string>, 2: bool, 3: MatchedCriterionKind}> $kinds */
    private static function evaluateKinds(array $kinds): CriteriaEvaluation
    {
        $declaredKinds = 0;
        $matched = [];
        $undecidable = [];
        foreach ($kinds as [$criterion, $declared, $decidable, $kind]) {
            if ($declared === []) {
                continue;
            }
            ++$declaredKinds;
            if ($criterion !== null) {
                $matched[] = $criterion;

                continue;
            }

            if (!$decidable) {
                $undecidable[] = $kind;
            }
        }

        return new CriteriaEvaluation($matched, $undecidable, $declaredKinds);
    }

    /**
     * Refuses the four criteria that can only be answered from a dependency
     * graph when the context was built without one.
     *
     * Such a context carries three empty lists, which read as "this class has
     * no parents, no interfaces, no attributes" — a plausible answer that no
     * caller can tell from silence. That is how these criteria came to be
     * evaluated during template expansion against a factory nothing had bound
     * yet, and nothing anywhere went red. Patterns and suffix are derived from
     * the FQN alone and stay answerable.
     *
     * @param list<string> $attributes
     * @param list<string> $memberAttributes
     * @param list<string> $implements
     * @param list<string> $extends
     */
    public static function refuseUnbackedCriteria(
        ClassContext $context,
        array $attributes,
        array $memberAttributes,
        array $implements,
        array $extends,
    ): void {
        if ($context->graphBacked) {
            return;
        }

        $declared = array_keys(array_filter([
            'attributes' => $attributes,
            'member_attributes' => $memberAttributes,
            'implements' => $implements,
            'extends' => $extends,
        ], static fn(array $criteria): bool => $criteria !== []));

        if ($declared === []) {
            return;
        }

        throw new LogicException(\sprintf(
            'Layer criteria %s were evaluated for "%s" against a ClassContext built without a dependency graph. '
            . 'Bind the graph to the ClassContextFactory before anything reads a context from it.',
            implode(', ', $declared),
            $context->fqn,
        ));
    }

    /** Evaluate the complete positive side of a concrete layer. */
    public static function evaluateMembership(ClassContext $context, MembershipSpec $membership): CriteriaEvaluation
    {
        return self::evaluate(
            $context,
            $membership->patterns,
            $membership->suffix,
            $membership->attributes,
            $membership->memberAttributes,
            $membership->implements,
            $membership->extends,
        );
    }

    /**
     * Whether the exclude clause fires, does not fire, or cannot be told
     * apart.
     *
     * @param list<string> $patterns Exclude patterns as the caller wants them
     *                               evaluated. Template observation passes the
     *                               substituted forms; a concrete layer passes
     *                               what the spec carries.
     */
    public static function excludeOutcome(ClassContext $context, ExcludeSpec $exclude, array $patterns): CriterionOutcome
    {
        return self::evaluateExclusion($context, $exclude, $patterns)->outcome($exclude->mode);
    }

    /** @param list<MembershipSpec> $clauses */
    public static function entryOutcomes(ClassContext $context, array $clauses): string
    {
        $row = '';
        foreach ($clauses as $clause) {
            $row .= match (self::reachMembership($context, $clause)) {
                CriterionOutcome::Matches => '1',
                CriterionOutcome::DoesNotMatch => '0',
                CriterionOutcome::Undecidable => '?',
            };
        }

        return $row;
    }

    /** A proven exclusion settles even an unanswered positive criterion for reach. */
    public static function reachMembership(ClassContext $context, MembershipSpec $clause): CriterionOutcome
    {
        $positive = self::evaluateMembership($context, $clause)->outcome($clause->mode);
        $exclude = $clause->exclude;
        if ($positive === CriterionOutcome::DoesNotMatch || $exclude === null) {
            return $positive;
        }

        return $positive->excluding(self::excludeOutcome($context, $exclude, $exclude->patterns));
    }

    /** @return Closure(int):CriterionOutcome */
    public static function alternatives(ClassContext $context, MembershipSpec $spec, UnresolvedCriteria $facts): Closure
    {
        $positive = self::evaluateMembership($context, $spec)->alternatives(
            $spec->mode,
            $facts,
            static fn(MatchedCriterionKind $kind): array => self::unresolved($context, $spec, $kind),
        );
        $exclude = $spec->exclude;
        if ($exclude === null) {
            return $positive;
        }
        $negative = self::evaluateExclusion($context, $exclude, $exclude->patterns)->alternatives(
            $exclude->mode,
            $facts,
            static fn(MatchedCriterionKind $kind): array => self::unresolved($context, $exclude, $kind),
        );
        return static fn(int $alternative): CriterionOutcome => $positive($alternative)->excluding($negative($alternative));
    }

    /**
     * Only called for a kind with no hit and incomplete evidence. A list can
     * be open solely because implicit Stringable is unknown.
     *
     * @return list<string>
     */
    private static function unresolved(ClassContext $context, MembershipSpec|ExcludeSpec $side, MatchedCriterionKind $kind): array
    {
        return match ($kind) {
            MatchedCriterionKind::Attribute => $side->attributes,
            MatchedCriterionKind::MemberAttribute => $side->memberAttributes,
            MatchedCriterionKind::Implements => self::openNames($side->implements, $context->unresolvedAncestors('interfaces')),
            MatchedCriterionKind::Extends => self::openNames($side->extends, $context->unresolvedAncestors('parents')),
            default => throw new LogicException('A name criterion cannot be unresolved.'),
        };
    }

    /**
     * @param list<string> $names
     * @param array<string, true>|null $open
     */
    private static function decidable(array $names, ?array $open): bool
    {
        return $open === [] || ($open !== null && !array_any($names, static fn(string $name): bool => isset($open[$name])));
    }

    /**
     * @param list<string> $names
     * @param array<string, true>|null $open
     *
     * @return list<string>
     */
    private static function openNames(array $names, ?array $open): array
    {
        if ($open === null) {
            return $names;
        }
        if (\count($open) === 1) {
            return [array_key_first($open)];
        }

        return array_values(array_filter($names, static fn(string $name): bool => isset($open[$name])));
    }

    /** @param list<string> $patterns */
    public static function evaluateExclusion(ClassContext $context, ExcludeSpec $exclude, array $patterns): CriteriaEvaluation
    {
        if (\count($patterns) !== \count($exclude->patterns)) {
            throw new LogicException('Exclusion substitution must preserve every pattern.');
        }

        return self::evaluate(
            $context,
            $patterns,
            $exclude->suffix,
            $exclude->attributes,
            $exclude->memberAttributes,
            $exclude->implements,
            $exclude->extends,
        );
    }

    /** @param list<string> $patterns */
    private static function evaluatePatterns(ClassContext $context, array $patterns): CriteriaEvaluation
    {
        $pattern = self::matchPatterns($context, $patterns);

        return new CriteriaEvaluation($pattern === null ? [] : [$pattern], [], $patterns === [] ? 0 : 1);
    }

    /**
     * @param list<string> $patterns
     */
    private static function matchPatterns(ClassContext $context, array $patterns): ?MatchedCriterion
    {
        foreach ($patterns as $pattern) {
            if (CapturePattern::matches($pattern, $context->fqn)) {
                return new MatchedCriterion(MatchedCriterionKind::Pattern, $pattern);
            }
        }

        return null;
    }

    /**
     * @param list<string> $suffix
     */
    private static function matchSuffix(ClassContext $context, array $suffix): ?MatchedCriterion
    {
        if ($context->shortName === '') {
            return null;
        }

        foreach ($suffix as $candidate) {
            if (str_ends_with($context->shortName, $candidate)) {
                return new MatchedCriterion(MatchedCriterionKind::Suffix, $candidate);
            }
        }

        return null;
    }

    /**
     * @param list<string> $declared
     * @param array<string, true> $available
     */
    private static function matchFromSet(
        array $declared,
        array $available,
        MatchedCriterionKind $kind,
    ): ?MatchedCriterion {
        foreach ($declared as $candidate) {
            if (isset($available[$candidate])) {
                return new MatchedCriterion($kind, $candidate);
            }
        }

        return null;
    }
}
