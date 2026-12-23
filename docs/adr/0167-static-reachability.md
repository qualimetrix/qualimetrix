# 0167. Static reachability and entry points

**Date:** 2026-12-23
**Status:** Accepted

## Context

An unassigned class can connect layers that may never depend on one another
directly. Conversely, a shared reader can serve many controllers through
intermediaries. Both questions need class dependencies, including documented
types. These edges cannot establish method calls or runtime use through DI,
reflection, events, strings or tests outside the selected scope.

## Decision

Keep direct edges under layer policy. For each named ban in a view, identify
an indirect route by the last edge leaving the source group and the first
edge entering the target group. Each edge retains the physical source
declaration including ordinal, logical target and kind. This distinguishes
a new exit into an accepted bridge while keeping repeated sites, line moves
and interior rerouting out of baseline identity.

Require proven boundary assignments. Every interior vertex must exclude
both boundaries; `unassigned` additionally requires proven absence of an
owner. DependencyModel searches from the smaller set of distinct interior
endpoints, forward on ties. A single shared predecessor tree would lose
connected pairs. Choose the shortest witness, then the bytewise least
forward name sequence and sites. Charge work and retained output separately:
even a small subgraph can connect every exit to every entry.

Architecture evaluates project entry criteria on merged logical declarations
using the layer matcher without a framework adapter. The optional info rule
and snapshot query share one calculation. Start from proven roots, then
extend the visited set from possible roots. Only names outside both walks
qualify. Incomplete collection or zero proven roots withholds the entire
complement. Cache evidence within one preparation for directive sweeps.

## Consequences

The entering edge owns the warning. Strict Git reports can omit an exit-only
or interior-only change; the full baseline comparison runs first. A doubtful
transition can hide a route in a distant file. Likewise a possible root can
reach declarations outside its file. Withhold absence across the affected
channel for relevant gaps (including names reached only on the second pass).
Keep incomparable baseline entries and refuse generation instead of accepting
an incomplete result. Other channels retain independent evidence.

[Snapshots](0166-analysis-snapshots.md) v2 retain ordered criteria and checked
outcomes even with the rule disabled. Rebuild traversal from verified facts
on demand. A v1 pin lacks this evidence; preserve it for a compatible reader
or capture a new ID from the original inputs.
