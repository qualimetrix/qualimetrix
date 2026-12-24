# 0150. Group cycles judged on declared views

**Date:** 2026-12-19
**Status:** Accepted (named return directions added by [0172](0172-marked-return-directions.md))

## Context

Orders can use a Billing contract while a different Billing class uses an
Orders contract. The class graph can be acyclic even though neither subject
is independent of the other. Exact allow-list validation catches explicit
mutual permission, but a glob can admit both transitions only after concrete
groups and dependencies are known. A namespace hierarchy alone supplies no
evidence that its owner intended an acyclic partition.

## Decision

Judge each declared acyclic view independently. Retain the preflight refusal
for cycles of exact permissions. At runtime, use two graphs of certain
cross-group assignments:

- The **observed** graph includes forbidden edges. A layer violation inside
  a nontrivial strongly connected component explains its return path with
  one actual class pair and site per transition. These witnesses need not
  form a continuous class path.
- The **allowed** graph includes only transitions admitted by `allow` for
  the recorded dependency kind. Every public site inside a nontrivial
  component contributes a group-cycle finding. An allowed use of a private
  target contributes to connectivity but retains its internal-access finding,
  with cycle evidence attached. This keeps exposure enforcement independent
  of cycle-rule selection and avoids charging twice for the same site.

The group-cycle identity consists of view, exact source declaration, logical
target and dependency kind. Count physical sites once, even when the target
has multiple declarations. A component total would let one new pair replace
another at the same count. A witness path or membership list in the identity
would invalidate unrelated acceptances as the graph evolves.

Keep iterative component and shortest-cycle algorithms in `Core/Graph`.
Both operate on opaque identifiers and successor functions. Class evidence
owns class-specific filtering and labels; declared policy owns permissions,
group transitions, witnesses and explanations.

## Consequences

One new transition can make hundreds of older sites reportable. Preserve
every finding and group selected sites in human output. A smaller direction
is not necessarily the mistake. Owners can remove a permission, invert a
dependency or explicitly permit mutual ports with `acyclic: false`.

Run both access and cycle checks to see all cyclic uses. An all-private
component has no public sites; accepting its access findings can also hide
new cyclicity. Changing the selected rules never transfers ownership.

When preflight covered every permission, every possible allowed graph is
a subgraph of the checked DAG. Neither uncertain assignments nor a missing
graph can hide an allowed cycle there. Skip runtime group-cycle judgement
for that view, but still explain observed cycles involving forbidden edges.

Otherwise uncertain assignments cannot prove a transition. A missing return path can
affect distant groups, so one such gap prevents negative conclusions across
the group-cycle channel. Stored occurrence digests cannot reliably identify
the affected view. Keep proven sites, withhold reductions and stale verdicts,
and protect affected files' unused-directive counts.

For observed cycles, prefer a direct return. Otherwise two spanning trees
provide a simple path without a separate search per finding. The path need
not be shortest. Share component data and expand paths only for requested
output: printing every return path around a ring can itself take quadratic
space. Directive comparisons use a bounded digest of the evidence.

The Architecture owner retains a distance ceiling of 0.60 for
`GroupCycle\Topology`. Its concrete graph, component and path operations
share the same directed graph invariants. Separating path queries would
expose spanning-tree details to more consumers; adding an interface would
provide no independent implementation. Remove the entry when the measured
distance falls below 0.50. The channel vocabulary has only inbound readers;
the exact class CBO exception covers that shared list of names alone.
`Finding` still has 17 fields. Separating structured advice from text in
the constructor changes its classification under the parameter rules, so
the same exclusive limit of 18 follows it to constructor overinjection.
