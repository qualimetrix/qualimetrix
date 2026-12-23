# 0179. Observe a linked candidate independently of the publisher

**Date:** 2026-12-23
**Status:** Accepted

## Context

An exclusive link can succeed before a process dies or reports a failure.
The native return value, a surviving stage and a matching ledger intent
are each insufficient evidence of the committed file. The ordinary reader
refuses pending work. Repeating the publication could destroy evidence
needed to resolve the first attempt.

## Decision

Keep ordinary observation unchanged. For one interrupted transaction
require the expected generation as well as the transaction number.
Hold exclusive writers then exclusive catalog for a single bounded
inspection. Reuse `LockedCatalog` for control bindings, independent
scratch checks, canonical ledger comparison and physical project checks.
Only the projection for a matching intent in the before phase admits the
candidate. Require bound peers and retain the original inventory.

Fix the candidate's link count at its first positive inspection. One link
requires the exact committed name; two require the recorded stage and
committed name at the same inode. Reject a visible unrelated stage even
in the one-link case. A negative lookup cannot prove an address vacant.
Require unchanged shape, extent, private permissions and identity on
both sides of the read. Hash only the intended candidate, check actual
EOF and close before rechecking the catalog. Keep byte verification
independent of path checks so a future fixed reader can verify a held
file after release.

## Consequences

The observation describes a verified file at inspection time. It does
not identify the outcome of a particular syscall, authenticate a restored
history, validate snapshot semantics or prove a stage was removed.
Failure is inconclusive. No mutation, retry or recovery is authorized.
The assumptions of ADR 0096 apply. A full digest can hold both locks
for seconds, which is appropriate only for quiescent inspection.

Catalog now groups enumeration, expected contents, project identity,
locked comparisons and candidate shape. Publication groups preparation
and its charges with the independent inspection, evidence and digest.
Registration retains the session, journal and expected project. Keeping
the candidate facts with the project checks avoids another root lookup
implementation; moving lock acquisition into the session keeps the
journal independent of physical access.

The observed inventory must include peer claims and pending maintenance.
Copying its fields into a second inspection model would duplicate these
invariants. Inventory distance is now 15/23 with two new readers of the
inventory vocabulary. Keep ADR 0177's warning-only bound at that value
and its review and removal conditions. `LedgerInventory` has 13 inbound
and seven outbound dependencies. `RootFailure` and `RootRefusal` each
have 23 inbound dependencies and respectively three and zero outbound.
Use inclusive CBO thresholds of 21, 27 and 24. Cache removes each below
20. The three new physical checks use the existing typed failure and
native warning capture to preserve a single interpretation of I/O errors.
`NativeCall` now has 43 direct users; `InvalidLedger` retains 17 and
gains transitive paths. Their measured shares are 6.393287722 and
7.984780180. Keep finite bounds 6.393288 and 7.984781 and the removal
conditions of ADR 0174.
