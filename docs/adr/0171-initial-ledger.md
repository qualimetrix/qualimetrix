# 0171. Establish the initial snapshot ledger before the state marker

**Date:** 2026-12-22
**Status:** Partially superseded by [ADR 0174](0174-physical-ledger-read.md)

## Context

A directory scan cannot reconstruct publication order after deletion or
explain a transaction interrupted before publishing its payload. Replacing
the catalog lock with a new inode would split ownership. Writing in place
could expose partial bytes after process death. The initial ledger must
exist before any operation can treat the root as active.

## Decision

Amend ADR 0167. Keep the reserved directory `qmx-history-v1`. Only the
creator can publish `writers`, `catalog`, `ledger`, `state`, in that
order. The two empty permanent locks are held exclusively in that order
through both document publications. Use a single reserved bootstrap
address `.qmx-ffffffffffff`. Each use requires fresh exclusive creation,
the exact predecessor names and the original private directory. Finish
the checked removal and close before advancing. Recheck the published
control with a single link against the identity recorded at seal. Retain
that identity through the handoff for all four controls. Never repair an
incomplete set.

The state magic becomes `qmx-history-v1+ledger1`. Retain the three inode
bindings: directory, writers and catalog. A reader expecting the old
marker must reject the new one even if its directory listing misses the
ledger. The initial ledger has four LF-terminated ASCII lines:
`qmx-ledger-v1`, the state's generation, `0` and lowercase SHA-256 of
the preceding three lines including their line feeds. Require exact
bytes and at most 512 bytes per document. Read and validate contents
before close, keep the first failure and recheck identity after close.

Reopen the ledger under the catalog lock on every active check. A new
inode between intervals is legitimate. Keep the original ledger identity
through the initial marker publication. The creator verifies controls
after each link and discard; the final link can temporarily leave five
names. A second link on the marker prevents admission even if the
temporary name is omitted. A close failure after the final unlink fails
the operation but can leave a complete root for independent verification.

## Consequences

These are provisional, internal formats. Only `.qmx-ffffffffffff` is
authorized for bootstrap. Permanently exclude it from future metadata
slots. No slot family, count or proof of vacancy is established here.
Revisit both magic values, scan limits and byte budgets before introducing
records. Preserve incompatible roots and use a separate location.
No migration, automatic repair, freeze, recovery or command activation
is provided.

Root continues to own directory proof, control handoff and lock lifetime.
Changing the handoff alters inventory, control validation and election
claims together. Ledger owns the image separately so its contents can
evolve without depending on lock management. Core owns checked removal
and closure of the reserved source. The local filesystem, cooperation
and process-death assumptions of ADRs 0167–0170 still apply.

The graph grew from 1,862 to 1,863 types. `ClassNameSpelling` retains
28 incoming and zero outgoing dependencies. Its raw rank fell from
0.002727526 to 0.002727052 while its normalized share rose from
5.078653 to 5.08049844. Raise the ceiling from 5.079010 to 5.080499 and
retain the removal condition in ADR 0167. Combining the ledger representation
with lock management to reduce the type count would couple independent
changes without reducing dependencies on name folding.
