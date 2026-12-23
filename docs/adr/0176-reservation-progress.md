# 0176. Derive reservation and binding images before physical adoption

**Date:** 2026-12-23
**Status:** Accepted

## Context

Reserving capacity precedes creation of a project directory or a
payload stage. Multiple writers can hold reservations of equal size
and category for the same project. An abort must identify one transaction
even after a different writer has advanced the ledger.

## Decision

`ReservationProgress` computes immutable successors. `reserve` increments
the global transaction counter, adds a registration and, only for a new
project, records its pending directory. `bindDirectory` associates that
directory with its observed inode. `bindStage` associates the transaction
with its stage inode in an already bound project. Each binding is final.
All three steps require a quiet ledger and bound foreign registrations.
Every successor must satisfy the same inventory checks as decoded bytes.

`LedgerHeader` advances the revision on every transition. Only reservation
allocates a transaction; only preparing a publication allocates an order.
Keep both high-water marks after abort, even if a pending project vanishes.
Reserve space for one more committed row without crediting future removals.
After each normal registration step leave at least `N + B + 3` revisions:
one abort per outstanding registration, one step per pending directory
or stage binding, and three more to replace one abort with the longest
four-step publication. This covers one publication and retirement of the
others. Reassess capacity before each further publication.

`confirmAbort` requires independent proof of nonpublication and complete
cleanup. Remove only the named registration. Drop its project row only
if the directory was still unbound and vacancy was established. Keep
bound empty projects. During `before` only the attempting transaction
may abort; discard its intent and unapplied decision together. Preserve
all committed rows and foreign reservations. After publication no abort
is valid until maintenance has finished. An abort needs only its own
revision, so a nearly exhausted imported image can still make progress.

## Consequences

`PublicationProgress::prepare` still describes a candidate with foreign
unbound claims. It cannot authorize a physical link. A future adapter
must separately verify the current generation, transaction, bindings,
outcome, quota and recovery headroom under the original locks. An
uncertain link cannot be treated as an abort. No physical writer,
cleanup or recovery action is enabled here.

The new registration checks bring `InvalidLedger` to 16 direct consumers.
Checking increments against the existing scalar bounds before addition
keeps counter validation in one place. A separate refusal for registration
would expose which transition failed without changing the caller's action.
Keep the single content refusal and raise its finite ClassRank ceiling
to 7.156308 (measured 7.156307536). Cache reviews increases and removes
the ceiling below five.
