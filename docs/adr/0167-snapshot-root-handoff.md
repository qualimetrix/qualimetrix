# 0167. Snapshot root handoff

**Date:** 2026-12-22
**Status:** Partially superseded by [ADR 0171](0171-initial-ledger.md)

## Context

An empty directory can belong to a live initializer, a failed attempt or
an unrelated application. Creating a missing lock inside an established
root could split writers across different inodes. Clearing an AST version
can also rename a sibling while the snapshot controls are being checked.

## Decision

Cache owns the physical controls. Only the process that creates the
private `qmx-history-v1` directory under the verified cache parent may
initialize it. This is the single exception to reservation before
creation: one directory, three controls and at most one temporary
sibling at a time. No project data may be written during bootstrap.
Core seals and publishes each control by exclusive link.
Record election at successful `mkdir` before rechecking the directory.
The operation may claim each control once in order, only for the exact
directory it created. Exhausted retries after election leave a partial
root. Never retry as a competing initializer in that case.

The creator establishes two empty files, `writers` and `catalog`, locks
both exclusively in that order, then publishes `state`. Admission
requires three private regular files with distinct identities and one
link each, with no remaining temporary name. A marker can become
visible before this handoff. No process adopts an incomplete directory.
Cooperative cancellation after election is deferred through this bounded
handoff. A crash or I/O failure can strand the directory. Preserve it
and choose another local cache parent if retries keep failing.

The state record contains seven LF-terminated ASCII lines: `qmx-history-v1`,
`active` or `frozen`, a random generation in 32 lowercase hex digits,
the directory, writers and catalog inode numbers in canonical decimal,
and the lowercase SHA-256 digest of all preceding bytes. The limit is
512 bytes. Check device identity within each operation only; device
numbers can change across mounts. A copied or restored directory with
different inodes cannot authorize a writer.

Verification of an existing root requires no writer quiescence. It and
writers hold a shared barrier before acquiring the exclusive catalog
lock. Exclusive operations take both exclusively. Release catalog first,
even on failure or repeated cancellation. The barrier's descriptor is
private to the operation. While catalog is held, verify the barrier
against its original judgement without invoking a self-releasing
assertion on it. See [ADR 0166](0166-permanent-lock-ownership.md).

## Consequences

This requires a local POSIX filesystem, reliable advisory locks, stable
ancestors, native effective uid and cooperating writers. The digest
detects corruption but cannot authenticate a fabricated directory.
Simultaneous unrelated changes can exhaust the bounded inspection
retry. PHP cannot distinguish two identical silently truncated directory
reads from complete listings. Check required controls independently;
never use a listing alone to authorize deletion or recovery.

The internal operation establishes ownership only. A future writer must
register emergency release before acquisition, validate destination and
AST overlap, and account for stages and interrupted publication. Frozen
roots refuse writer admission. Archive, recovery and data publication
need separate protocols.

## Self-analysis

`ControlAccess` is the only new consumer of FileTarget Resolution.
Reusing Core's target judgement raises the namespace distance from
21/31 to 22/32 (0.6875). Keep this warning with FileTarget until
distance falls below 0.50. Reuse the same boundary for subsequent
controls. Two additional consumers at unchanged outgoing coupling
would exceed the error limit.
Review the boundary before granting any data publisher its own target
access. Keep `ControlAccess` restricted to the three bootstrap names.

Four classes use `NativeCall` to capture warnings during directory
validation, enumeration, election and control reads. Moving `mkdir`
to `DirectoryAuthority` would give a read-only validator mutation
authority and split election from its outcome. A second warning
handler would duplicate process-wide behavior. Its 29 to 33 caller
increase moves the existing exact CBO exception from warning to error.
All coupling remains inbound, so the exception still applies. Keep the
ClassRank ceiling at 5.764370, including the transitive dependency
from the operation to the directory it created. Without that edge the
measured share was 5.739097. Keeping just the inode would also admit
a second inspection of the same directory. A transferable token would
need separate issuance, binding and consumption checks. The elected
operation already holds the exact object and consumes its three claims.
`ClassNameSpelling` still has
28 callers; its raw rank fell from 0.0027533 to 0.0027351 while the
graph grew from 1,844 to 1,857 types. Its normalized share now needs
5.079010. Core can remove each ceiling when its share falls below 5.
