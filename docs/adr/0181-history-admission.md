# 0181. Judge bounded appends before registration

**Date:** 2026-12-23
**Status:** Accepted

## Context

A rejected publication can still consume a directory slot if the
writer creates its project first. Repeated protected requests could
then exclude new automatic projects. Deleting a sealed stage and
retiring its reservation on refusal would also introduce a point where
process death leaves the entire history unreadable.

## Decision

Bind the complete bounded input before registration. Under the original
pair, require a quiet catalog, verify old file metadata and recompute
every locator from its own generation, claim, observation, order, epoch,
length and digest. Compare project-local pin keys bytewise. Keep ordinary
observation and generic decoding independent of this writer's framing.

Use the real Snapshot policy twice. Before the first ledger replacement,
charge the actual length, category, next global order and scope against
the current inventory. The policy supplies a missing publisher. Refuse
any proposed file or directory removal. A refusal here changes no names
or counters. After transfer, recheck the complete inventory and repeat
the decision with the bound publisher, excluding its own reservation.
Other facts are identical. The proposal's clock can change: the policy
trims by order and never queues the proposal for eviction.

An inconsistent second answer stops publication and leaves the bound
stage for inspection. No retry or new cleanup authority follows. Reject
an invalid reentry timeout before starting the terminal operation, so
the owner can still explicitly abort its empty stage. Cooperative
cancellation ends when the lifetime closes, before terminal unlocks.
Report release failures independently.

## Consequences

Only the bounded test writer admits history. It preserves every old
record, including pins and records from other builds. No old payload is
read; metadata cannot prove its content or freshness. Every physical
projection retains all committed names with exact size and one link.
Explicit abort can leave an empty directory. A failed registration can
leave a reservation even after the final binding rename. Missing stages
or interrupted metadata replacement can block observation of the whole
history. Keep the root intact. Product activation requires recovery,
maintenance, bounded streaming admission and measured lock budgets.

Cancellation during readback of a newly bound stage still fails
registration. The caller has no verified handoff, even if a later
observer finds valid bytes. Keep the reservation and refuse further
writers rather than infer deletion authority from the last rename.
Cache must explicitly reconcile this cut before connecting product
cancellation or admitting another writer on such a root.

Cache reviewed the namespace distance bounds when the first writer
began crossing catalog intervals. Retain the measured warning ceilings
of 16/30 for Ledger and 15/23 for Inventory. Shared validated rows keep
physical verification separate from ledger derivation. Recheck before
enabling peers; remove each below 0.5. This change permits no growth
of either bound.

Preflight projects the same proposed registration that will be written.
Passing category, maximum and project separately would let those facts
drift. Both admission checks share the scalar validation and private
failure of ADR 0180. Their direct consumers remain at 11 and 17;
the additional transitive paths raise ClassRank shares to 5.055879534
and 8.028235002. Cache retains finite limits of 5.055880 and 8.028236,
respectively, and removes each below five. No additional import grants
or namespace exemptions are required.
