<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget;
use Qualimetrix\Analysis\Policy\Architecture\Allow\CaptureBinding;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;

/**
 * Direct permissions and independent indirect prohibitions for one view.
 *
 * @phpstan-type ReachBan array{name:string,from:LayerSelector,to:LayerSelector,via:'any'|'unassigned'}
 *
 * The policy is intentionally minimal:
 * - Same-layer dependencies (`A → A`) are always allowed, regardless of entry contents.
 * - Otherwise the entry list is traversed linearly; the first
 *   ({@see AllowListEntry}, {@see AllowTarget}) pair whose source selector
 *   matches `$from` AND whose target selector matches `$to` returns true.
 * - An unknown source layer (no matching source selector at all) means
 *   "no targets allowed".
 *
 * The traversal uses {@see LayerSelector::matchSource()} so captured source
 * selectors emit a populated {@see CaptureBinding} that is threaded into
 * {@see LayerSelector::matchesTarget()} on the target side; this is how
 * {@code 'app-{m}': ['domain-{m}']} accepts {@code app-Order → domain-Order}
 * but rejects {@code app-Order → domain-Inventory}.
 *
 * When {@see AllowTarget::$allowCrossInstance} is true the policy substitutes
 * an empty binding into the target match call, letting any same-shape target
 * layer satisfy the entry regardless of the source-side capture values.
 *
 * Cross-validation against the layer registry (which preserves declaration
 * order) is the factory's responsibility — this class trusts the input.
 */
final readonly class LayerPolicy
{
    /**
     * @var list<AllowListEntry>
     */
    private array $entries;

    private bool $marksReturns;

    /**
     * @param list<AllowListEntry> $entries Allow-list entries in declaration order.
     * @param bool $provenAcyclic Whether the unmarked permissions are known to form no cycle, whatever the code.
     * @param list<ReachBan> $forbidReach
     */
    public function __construct(array $entries, public bool $provenAcyclic = false, public array $forbidReach = [])
    {
        $this->entries = $entries;
        $this->marksReturns = array_any(
            $entries,
            static fn(AllowListEntry $entry): bool => array_any($entry->targets, static fn(AllowTarget $target): bool => $target->allowCycle),
        );
    }

    /** @return list<AllowListEntry> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return array<string, non-empty-list<'allow'|'forbid_reach'>> Each exactly named layer => where it is named. */
    public function exactReferences(): array
    {
        $references = [];
        foreach ($this->entries as $entry) {
            foreach ([$entry->source, ...array_map(static fn(AllowTarget $target): LayerSelector => $target->target, $entry->targets)] as $selector) {
                if ($selector->isExact()) {
                    $references[$selector->originalString()]['allow'] = 'allow';
                }
            }
        }
        foreach ($this->forbidReach as $ban) {
            foreach ([$ban['from'], $ban['to']] as $selector) {
                if ($selector->isExact()) {
                    $references[$selector->originalString()]['forbid_reach'] = 'forbid_reach';
                }
            }
        }

        return array_map(array_values(...), $references);
    }

    /**
     * Returns true if a dependency from `$from` to `$to` is permitted.
     *
     * Same-layer dependencies (`$from === $to`) are always allowed regardless
     * of `$type`.
     *
     * `$type` carries the dependency-edge kind from the collector and is
     * checked against {@see AllowTarget::$relations}:
     *
     * - `$type === null` — relation filter is bypassed entirely. Used by tests
     *   and callers that only care about layer-pair reachability without
     *   per-edge granularity.
     * - `$type !== null` — only allow targets whose `relations` field is null
     *   (any relation) OR contains `$type` accept the edge. The
     *   `relations:` long-form key populates `relations`; bare-string targets
     *   leave it null and continue to accept any relation kind.
     *
     * **Overlapping union semantics.** When several entries match the same
     * (source, target) layer pair, the walk visits each target in declaration
     * order and returns true on the first match-and-accept. A bare-string
     * target (relations=null) therefore dominates any sibling long-form target
     * with `relations:` — if the user wrote `allow: { domain: [contracts] }`
     * the edge is accepted regardless of subsequent `[target: contracts,
     * relations: [extends]]` siblings.
     *
     * Contract: callers MUST first resolve `$from` and `$to` to concrete layer
     * names via {@see LayerRegistry::resolveLayer()}. A source layer name with
     * no matching source selector in the entry list is treated as "no targets
     * allowed" — this is the documented strict behaviour, not a defensive
     * fallback. Unresolved layers should be filtered by the caller before this
     * call (see {@see \Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode} for how
     * out-of-layer classes are handled).
     */
    public function isAllowed(string $from, string $to, ?DependencyType $type = null): bool
    {
        return $from === $to || $this->admits($from, $to, $type);
    }

    /** Whether a target marked {@code allow_cycle} admits this dependency, so that it closes no group cycle. */
    public function allowsReturn(string $from, string $to, DependencyType $type): bool
    {
        return $this->marksReturns && $this->admits($from, $to, $type, marked: true);
    }

    /**
     * The first marked direction whose target cannot get back to its source
     * through unmarked permissions, for any relation. Only a complete list of
     * concrete layers can show that.
     *
     * @param list<string> $layers
     *
     * @return array{string, string}|null
     */
    public function unneededReturn(array $layers): ?array
    {
        foreach ($this->entries as $entry) {
            foreach ($entry->targets as $target) {
                $direction = [$entry->source->originalString(), $target->target->originalString()];
                if ($target->allowCycle && !$this->reaches($direction[1], $direction[0], $layers)) {
                    return $direction;
                }
            }
        }

        return null;
    }

    /** @param list<string> $layers */
    private function reaches(string $from, string $to, array $layers): bool
    {
        $seen = [$from => true];
        $queue = [$from];
        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === $to) {
                return true;
            }
            foreach ($layers as $layer) {
                if (!isset($seen[$layer]) && $this->admits($current, $layer, null, marked: false)) {
                    $seen[$layer] = true;
                    $queue[] = $layer;
                }
            }
        }

        return false;
    }

    /** @param bool|null $marked Null asks every target, otherwise only those with that {@code allow_cycle}. */
    private function admits(string $from, string $to, ?DependencyType $type, ?bool $marked = null): bool
    {
        foreach ($this->entries as $entry) {
            $binding = $entry->source->matchSource($from);
            if ($binding === null) {
                continue;
            }

            foreach ($entry->targets as $target) {
                if (($marked ?? $target->allowCycle) === $target->allowCycle && self::targetAdmits($target, $to, $binding, $type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether one allowed target takes the edge: its layer matches under the
     * source's capture binding (or none, across instances), and its relation
     * whitelist admits the edge type.
     */
    private static function targetAdmits(AllowTarget $target, string $to, CaptureBinding $binding, ?DependencyType $type): bool
    {
        $effectiveBinding = $target->allowCrossInstance ? CaptureBinding::empty() : $binding;

        return $target->target->matchesTarget($to, $effectiveBinding) && self::acceptsRelation($target, $type);
    }

    /**
     * Edge-relation gate. Returns true when:
     *
     * - the caller did not provide an edge type (callers that bypass the
     *   filter), OR
     * - the target accepts any relation (`relations === null`), OR
     * - the target's whitelist contains the edge type.
     */
    private static function acceptsRelation(AllowTarget $target, ?DependencyType $type): bool
    {
        if ($type === null || $target->relations === null) {
            return true;
        }

        return \in_array($type, $target->relations, true);
    }

    /**
     * Returns the list of allowed target descriptors for `$from`, drawn from
     * every entry whose source selector matches `$from`. Each descriptor is
     * the original selector string the user wrote — an exact layer name for
     * {@see Allow\SelectorKind::Exact}, a glob/captured pattern for the other
     * kinds. The recommendation surface in
     * {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerRoutingGuidance::forForbiddenEdge()}
     * renders them verbatim, which is accurate for all three kinds because
     * the original string is precisely the shape the user can copy back into
     * the YAML config to widen the policy.
     *
     * When a target carries a non-null {@see AllowTarget::$relations} list,
     * the descriptor gains a {@code "(relations: extends, implements)"}
     * trailer so the rule's recommendation message tells the user that
     * routing the violating edge through this target only works for specific
     * relation kinds — otherwise the message would mislead users into
     * believing the bare layer name accepts any dependency kind.
     *
     * The list excludes `$from` itself (same-layer is implicit, not declared)
     * and is order-preserved + deduplicated on the full descriptor
     * (so {@code "vendor"} and {@code "vendor (relations: extends)"} are
     * treated as distinct entries — both are surfaced when both shapes coexist
     * in the allow-list).
     *
     * @return list<string>
     */
    public function allowedTargets(string $from): array
    {
        $result = [];
        $seen = [];

        foreach ($this->entries as $entry) {
            if ($entry->source->matchSource($from) === null) {
                continue;
            }

            foreach ($entry->targets as $target) {
                $original = $target->target->originalString();

                if ($target->target->isExact() && $original === $from) {
                    // Same-layer is implicit; do not surface in recommendations.
                    continue;
                }

                $descriptor = self::renderTargetDescriptor($original, $target);

                if (isset($seen[$descriptor])) {
                    continue;
                }

                $seen[$descriptor] = true;
                $result[] = $descriptor;
            }
        }

        return $result;
    }

    /**
     * Combines the target's user-written selector string with a
     * {@code "(relations: ...)"} suffix when {@see AllowTarget::$relations}
     * is non-null. Aliases are NOT round-tripped here — the user sees the
     * expanded {@see DependencyType} values, which is the only honest
     * representation of the actual filter.
     */
    private static function renderTargetDescriptor(string $original, AllowTarget $target): string
    {
        $relations = self::relationNames($target);
        if ($relations === null) {
            return $original;
        }

        return \sprintf('%s (relations: %s)', $original, implode(', ', $relations));
    }

    /** @return list<string>|null Null preserves the absence of a relation filter. */
    public static function relationNames(AllowTarget $target): ?array
    {
        return $target->relations === null ? null : array_map(static fn(DependencyType $type): string => $type->value, $target->relations);
    }
}
