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

Namespace CBO measures an automatic grouping. Moving a class across a real
boundary can improve that score while hiding a dependency. With views,
review coupling on the declared boundaries and keep namespace thresholds
at warning level. The rule and its defaults stay unchanged; direct coupling
queries over views remain future work.
