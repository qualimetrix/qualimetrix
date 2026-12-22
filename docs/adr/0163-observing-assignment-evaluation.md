# 0163. Observing assignment evaluation

**Date:** 2026-12-22
**Status:** Accepted

## Context

The order in [ADR 0162](0162-assignment-evaluation-order.md) depends on
questions actually asked. A query may yield no warning. A class walk may
visit no classes or never run. Repeating the metric enumeration cannot
establish which happened. Finding creates a new traced context on every
execution, even when the caller passes the same original context, graph,
scope and repository. Only the traced context addresses the evidence memo.

## Decision

Finding gives the traced context and its direct result the same fresh
identity. Comparing this marker requires no reference to the context or
repository. Architecture keeps an optional single-use schedule on the
prepared view set. This set sees both the query and the walk. The policy
does not enumerate classes, and the collector misses the query. Both
services outlive the binding. Keeping the schedule in `View` also avoids
a reverse dependency on `Observation`. A separate directory would isolate
one class with no independent lifetime.

Configuration fields remain readonly. The private schedule slot can be
started after preparation. Entry precedes edge resolution, so a query
during an edge cannot masquerade as an early query. Class enumeration
reserves capacity before each append and transfers the ordered list once
all tallies succeed. Only completion of the combined evidence rows makes
the walk eligible. This avoids exposing partial paths during callbacks.

The prototype stored each path directly in the schedule. The batch transfer
changed the View namespace CBO from 16 to 15 because the list element type
is documented rather than a native parameter. The schedule still depends
on immutable symbol paths supplied by the trusted class walk.
At the next new native namespace dependency in `View`, revisit the placement
of `AssignmentSchedule` and its callers before expanding this group. The
namespace warning threshold is 16.

## Consequences

The path limit counts iterations including duplicates. An overflow or
ambiguous transition invalidates the entire observation without changing
ordinary judgement. The caller must size this limit from the accepted
declarations and a measured resource budget, allowing an empty universe.

The marker correlates a walk with an execution. It cannot certify success
or distinguish executions when there was no walk. Before activation the
coordinator must open on the accepted binding, exclude Git, comparison,
audit and merged inputs, and use only the direct result it just received.
Abort on any exception and discard evidence if a later step fails.
Restrict observation to synchronous, exclusive use. Never persist the marker
or publish a schedule supplied by another holder of the view set.
