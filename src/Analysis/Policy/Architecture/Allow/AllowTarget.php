<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Allow;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

/**
 * One target on the right-hand side of an {@code architecture.allow} entry.
 *
 * Carries the target's {@see LayerSelector} plus three optional fields:
 *
 * - {@code $relations} — null by default (no relation filter).
 *   ({@code relations: [method_call, ...]} long-form key) populates it with a
 *   non-empty list of {@see DependencyType} values; {@see LayerPolicy::isAllowed()}
 *   gains a {@code DependencyType} overload that consults this list.
 * - {@code $allowCrossInstance} — false by default. Set to true via the
 *   {@code allow_cross_instance: true} long-form key written on the **target
 *   entry** (not the source); the policy then substitutes an empty binding
 *   into the target's captured segments, letting captured template instances
 *   on the source side reach any other instance on the target side. Example
 *   YAML:
 *   {@code 'app-{m}': [{target: 'domain-{m}', allow_cross_instance: true}]}
 *   accepts {@code app-Order → domain-Inventory}. Two targets under the same
 *   source can independently opt in (each long-form map carries its own
 *   {@code allow_cross_instance} flag).
 * - {@code $allowCycle} — false by default. The {@code allow_cycle: true} key
 *   marks an intended return direction between two exactly named layers: the
 *   dependencies this entry admits do not form group cycles.
 *
 * The VO is immutable; later steps construct fresh instances rather than
 * mutating an existing one.
 */
final readonly class AllowTarget
{
    /**
     * @param list<DependencyType>|null $relations Optional whitelist of dependency
     *                                             types (null = "all relations").
     *                                             Read by {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy::isAllowed()}.
     * @param bool $allowCrossInstance When true, the policy passes an empty
     *                                 binding into the target's
     *                                 {@see LayerSelector::matchesTarget()}
     *                                 call, allowing any same-shape target
     *                                 layer regardless of the source-side
     *                                 capture values.
     * @param bool $allowCycle When true, the dependencies this entry admits
     *                         stay out of the group cycle graphs.
     */
    public function __construct(
        public LayerSelector $target,
        public ?array $relations = null,
        public bool $allowCrossInstance = false,
        public bool $allowCycle = false,
    ) {}
}
