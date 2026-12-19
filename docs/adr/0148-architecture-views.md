# 0148. Architecture views

**Date:** 2026-12-19
**Status:** Accepted

## Context

One dependency can violate both business ownership and technical direction.
Combining the two orders in one list discards one answer. A cross product
duplicates permissions. Running separate configurations repeats collection
and lets an acceptance for the same physical edge mask the second violation.

## Decision

Supersede the single-partition part of [ADR 0006](0006-architecture-rules-declaration-order.md).
Keep first match within each named view. Share declaration knowledge and
class and edge traversals, with separate membership caches and judgements.
Bound template expansion across the complete set. Membership costs scale
with criteria per view and each dependency is judged once per view.

`allow` controls direction, `exposes` limits the target surface after permission,
and `refines` tests containment without inheriting permissions. Uncertain
members cannot establish a conflict for their neighbours. A finer partition
makes internal boundaries explicit, so we drop the proposed `allow_same_layer`
switch. Exact allow cycles are refused by default; mutual ports can opt out.
Neither declaration checks nor class cycles prove group acyclicity.

## Consequences

Use `coverage` for the policy and keep `architecture.coverage-gap` for the
finding. Re-adopt layer debt after review: occurrence keys include the view,
even for shorthand `default`. Names are stable policy identities. Separate
shorthand configurations still collide; use named views in one document.

Namespace CBO measures an automatic grouping. Moving a class can lower the
count while preserving every dependency. Review changes in membership and
the edges that became internal. A separate limit on namespace breadth can
still catch dependencies spread over several small classes, even when each
import is permitted. Keep the repository's explicit limits for that purpose.
This stage leaves rule defaults unchanged. Changing the default requires a
separate migration for presets and authored limits. A warning still blocks
CI under `--fail-on=warning`.

The Architecture owner accepts two warning-level `coupling.distance` ceilings:
`Layer` at 0.666667 (previously 0.657143) and `View` at 0.652174. The
declaration, assignment and observation paths read the same concrete policy
values. Each view needs its own registry, while membership and matching
remain independent of how views are selected. Merging these subjects would
hide that dependency direction. An interface for each value would add no
alternative behaviour. Keep the ceilings finite and remove each when a
full `src/` run without the baseline measures it below 0.50.
