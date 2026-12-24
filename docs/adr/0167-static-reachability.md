# 0167. Static reachability and entry points

**Date:** 2026-12-23
**Status:** Accepted (entry reach extended by [0169](0169-reach-follows-demanded-types.md))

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

Consumers read a `ReachTree` through its query interface. Only DependencyModel
constructs the predecessor and successor tables. Reusing sorted adjacency
between bans keeps each budget independent: every ban pays for indexing,
and a witness still charges the search that produced it.

The class ceilings count shared physical edges, gate vocabulary, prepared
views, assignment readers, external ancestry answers and the explicit CLI
bindings. The ordering and budget operations on the index share no instance
fields; the population adapter has two readers and binds the common gates.
Keep finite bounds on those signals. Splitting the same evidence per reader
would duplicate the ordering, coverage and replay decisions.

The namespace ratchet remains warning-only. Architecture owns the CBO of
Layer, View, Observation and Contract/Observation, and Console owns History.
Each closes below 16. The new readers need the same prepared views, physical
sites and refusal semantics. Architecture owns the distance of Layer and
ClassContext and DependencyModel owns that of Contract/Reach until each falls
below 0.50. The two analysis coupling floors remain with DependencyModel and
Snapshot until they reach 50. Snapshot owns Diff and Export maintainability
until both reach 50: comparing ordered criteria and streaming compact rows
have different memory requirements. Recheck these bounds on a full `src/`
analysis without a baseline.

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
