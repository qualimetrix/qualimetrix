# 0178. Separate publication pressure from ledger capacity

**Date:** 2026-12-23
**Status:** Accepted

## Context

Pressure decisions order automatic removals across projects. The
decision can fit every steady budget yet require more ledger revisions
than remain. A publication by another writer can consume part of the
headroom between registration and commit. Removing a future victim
before publication would put its history at risk.

## Decision

`Analysis.Snapshot` owns the root admission contract. Export the
existing immutable usage, history, budget and decision vocabulary to
the two Cache consumers. The shared charge base, retention actions,
queues and implementation remain private. Copy decision lists and
nested scalars by value to break caller references. A trusted policy
selects victims. No query supplies a removal list.

Validate the entire usage and proposal, including integer totals,
before judging the committed population. Preexisting committed excess
requires reconciliation. Only records count in that check. The pressure
calculation then includes all project directories, other reservations
at maximum size and the proposal at actual size. Trim by scope across
builds. Preserve the exact order of each selection phase.

Cache verifies registration identity, order, candidate size and global
snapshot uniqueness. It requires a free record slot before crediting
any victims. A proposal needs two revisions without victims, three for
files alone and four with directories, including the intermediate file
confirmation even when there are no files. Leave one further revision
for every other bound registration. Reuse the maintenance header's
remaining confirmation count so reading and preparing agree.

## Consequences

The resulting immutable image retains the entire ordered decision.
The inventory independently checks identities and victim eligibility.
Optimality belongs to the trusted policy. A future physical caller must
bind that policy at composition, verify the live catalog and stage,
check latest identity and physical turnover space, and hold the locks
through judgement and publication. This change registers no service,
exposes no command and grants no right to mutate files.

## Measured boundaries

`ProjectUsage` describes a whole project, including its eligibility for
directory removal. Keep it with `Proposal` and the admission interface.
`Usage` holds the two individual charge types. Moving the project input
out of `Usage` leaves its distance at 5/7, below the rule's minimum
population of three types. The parent has five incoming and three
outgoing dependencies and distance 0.375. Revisit this split if another
charge type appears or the parent distance reaches 0.5. No namespace
suppression is needed.

The two Cache readers keep physical representation limits distinct
from the policy. Ledger and Inventory now have respective distances
16/30 and 13/21. Keep the two warning ceilings and the removal criteria
of ADR 0177 at these measured levels. Moving projection into Inventory
would mix policy-specific charges with the wire invariants.

Publication admission uses the same incomplete and capacity outcomes
as registration. Duplicating those outcomes would require a second
translation. `RootFailure` and `RootRefusal` each have 20 incoming
dependencies and three and zero outgoing dependencies respectively.
Cache keeps inclusive CBO thresholds of 24 and 21 and removes each
below 20. `InvalidLedger` now has 17 consumers and no outgoing project
dependencies. Keep its shared content refusal for inconsistent
candidates, with a ClassRank ceiling of 7.655104 (measured 7.655103755)
and the removal condition in ADR 0174.
