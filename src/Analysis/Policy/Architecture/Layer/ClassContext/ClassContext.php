<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

/**
 * Read-only facts about a class used to evaluate layer membership.
 *
 * The six fields back the six criterion kinds:
 *
 * - {@see fqn} → matched against {@code patterns}.
 * - {@see shortName} → matched against {@code suffix}.
 * - {@see attributeFqns} → matched against {@code attributes}.
 * - {@see memberAttributeFqns} → matched against {@code member_attributes}.
 * - {@see interfaces} → matched against {@code implements} (already includes
 *   the transitive closure: direct implements + interfaces inherited from
 *   parent classes + interfaces extending other interfaces).
 * - {@see parentClasses} → matched against {@code extends} (already includes
 *   the transitive parent-class chain).
 *
 * Built by {@see ClassContextFactory} from the analysis-run dependency graph.
 * Construction happens in the main process (outside {@code amphp/parallel}
 * workers) from already-merged collection output, so the VO does not need to
 * be serializable for worker transport.
 *
 * For non-class symbols (pure-namespace {@see \Qualimetrix\Core\Symbol\SymbolPath}
 * or an empty FQN) the factory returns a minimal context with empty lists; only
 * the {@code patterns} criterion can match in that case.
 *
 * {@see $graphBacked} separates that case from the one that used to be
 * indistinguishable from it: a context built before the factory was bound to a
 * dependency graph. Both carry three empty lists, but the first is an answer
 * and the second is the absence of one, and only the flag can tell an
 * evaluator which it is holding.
 *
 * {@see $declarationAnalysed} and {@see $ancestryCuts} separate a third case
 * that a bound graph does NOT rule out: a declaration or one of its
 * ancestors can be unread. An unanswered membership question leaves
 * the earlier layer in contention.
 *
 * The cuts are kept in two lists because they reach different criteria. An
 * unread parent class may extend anything and implement anything, so it leaves
 * both `extends` and `implements` open. An unread interface can only hide
 * interfaces: no interface declares a parent class.
 *
 * @phpstan-type ConditionalAncestry array{interfaces: array<string, true>|null, parents: array<string, true>|null}
 * @phpstan-type AncestryCuts array{parentChain: list<string>, interfaces: list<string>, conditional?: ConditionalAncestry}
 */
final readonly class ClassContext
{
    /**
     * Precomputed `array_fill_keys($attributeFqns, true)` lookup table for
     * attribute haystack queries. Built once at construction so every
     * layer-evaluation pass over this context avoids repeating the
     * O(n) `array_fill_keys` call.
     *
     * @var array<string, true>
     */
    public array $attributeFqnSet;

    /** @var array<string, true> */
    public array $memberAttributeFqnSet;

    /**
     * Precomputed lookup table for the implements haystack. See
     * {@see $attributeFqnSet}.
     *
     * @var array<string, true>
     */
    public array $interfaceSet;

    /**
     * Precomputed lookup table for the extends haystack. See
     * {@see $attributeFqnSet}.
     *
     * @var array<string, true>
     */
    public array $parentClassSet;

    /**
     * Whether the run read this symbol's OWN declaration. False means
     * {@see $attributeFqns} and {@see $memberAttributeFqns} are silence rather
     * than empty answers. External supertype facts can complete ancestry
     * without supplying either attribute fact, so this is independent from
     * {@see $ancestryCuts}.
     */
    public bool $declarationAnalysed;

    /**
     * @param string $fqn Fully-qualified class name without a leading
     *                    backslash (e.g. {@code App\Service\UserService}).
     *                    An empty string is permitted and matches no layer.
     * @param string $shortName Class name without the namespace prefix
     *                          (e.g. {@code UserService}). Empty when the
     *                          FQN itself is empty.
     * @param list<string> $attributeFqns Attribute class FQNs applied to this
     *                                    class via {@code #[Attr]}.
     * @param list<string> $interfaces Interface FQNs the class implements
     *                                 transitively (direct + via parent +
     *                                 via interface-extends-interface).
     * @param list<string> $parentClasses Parent-class FQNs in the transitive
     *                                    extends chain (immediate parent
     *                                    first, then grandparent, etc.).
     * @param bool $graphBacked False only when the context was built without a
     *                          dependency graph, so the three lists above say
     *                          nothing about the class rather than saying it
     *                          has no attributes, interfaces or parents.
     *                          Evaluating a graph-backed criterion against such
     *                          a context is a lifecycle error, not a non-match.
     * @param AncestryCuts $ancestryCuts Where a walk reached a declaration the run did not read.
     *                                   Past a cut a missing entry proves nothing; a present one still does.
     *                                   Live root placement can also bound the names that could be
     *                                   reached through a doubtful implicit Stringable edge. Only the
     *                                   two ordinary cut lists are present in saved contexts.
     * @param list<string> $memberAttributeFqns Attribute FQNs applied to declared members.
     * @param bool $declarationAnalysed Whether the subject's own declaration header was read.
     *
     * @qmx-ignore code-smell.boolean-argument -- declarationAnalysed is a measured completeness fact in this immutable context, not a behavior option.
     *
      * @qmx-threshold code-smell.constructor-overinjection 11 -- Names, ancestry and attributes describe one declaration for all membership criteria; splitting those facts would duplicate declaration identity.
     */
    public function __construct(
        public string $fqn,
        public string $shortName,
        public array $attributeFqns = [],
        public array $interfaces = [],
        public array $parentClasses = [],
        public bool $graphBacked = true,
        public array $ancestryCuts = ['parentChain' => [], 'interfaces' => []],
        public array $memberAttributeFqns = [],
        public bool $implicitStringableKnown = true,
        bool $declarationAnalysed = true,
    ) {
        $this->declarationAnalysed = $declarationAnalysed;

        $this->attributeFqnSet = $attributeFqns === [] ? [] : array_fill_keys($attributeFqns, true);
        $this->memberAttributeFqnSet = $memberAttributeFqns === [] ? [] : array_fill_keys($memberAttributeFqns, true);
        $this->interfaceSet = $interfaces === [] ? [] : array_fill_keys($interfaces, true);
        $this->parentClassSet = $parentClasses === [] ? [] : array_fill_keys($parentClasses, true);
    }

    public function hasConditionalAncestry(): bool
    {
        return isset($this->ancestryCuts['conditional']);
    }

    /**
     * @param 'interfaces'|'parents' $kind
     *
     * @return array<string, true>|null Null opens the whole kind, an empty set proves every miss.
     */
    public function unresolvedAncestors(string $kind): ?array
    {
        if ($kind === 'parents' ? !$this->parentChainKnown() : !$this->interfacesKnown()) {
            return null;
        }
        if (isset($this->ancestryCuts['conditional'])) {
            return $this->ancestryCuts['conditional'][$kind];
        }

        return $this->implicitStringableKnown ? [] : ['Stringable' => true];
    }

    /**
     * Whether a parent class missing from {@see $parentClasses} proves the
     * class does not extend it.
     */
    public function parentChainKnown(): bool
    {
        return $this->ancestryCuts['parentChain'] === [];
    }

    /**
     * Whether an interface missing from {@see $interfaces} proves the class
     * does not implement it — which needs the parent chain too, since an
     * unread parent may implement anything.
     */
    public function interfacesKnown(): bool
    {
        return $this->parentChainKnown() && $this->ancestryCuts['interfaces'] === [];
    }

    /**
     * Where the walks stopped at a declaration the run did not read, each FQN
     * once.
     *
     * @return list<string>
     */
    public function chainStopsAt(): array
    {
        return array_values(array_unique([...$this->ancestryCuts['parentChain'], ...$this->ancestryCuts['interfaces']]));
    }

    public static function deriveShortName(string $fqn): string
    {
        $position = strrpos($fqn, '\\');

        return $position === false ? $fqn : substr($fqn, $position + 1);
    }
}
