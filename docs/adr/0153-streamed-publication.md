# 0153. Streamed publication and diagnostic channels

**Date:** 2026-12-20
**Status:** Accepted

## Context

A report can exceed the memory available to its writer. An immutable cache
document may acquire its final name only after the producer has finished.
An error response also writes bytes: a shell can open stdout or stderr on
an input, and a late failure can append a second document to a complete
or partial answer.

## Decision

Core consumes a sequence of byte strings once. It checks short writes
and flushes, then revalidates the temporary file against its descriptor,
physical parent, expected size and permissions. A deferred publication
holds a read-only descriptor before closing its writer. This keeps the
inode identifiable throughout the handoff. Only a direct, absent child
of that same directory can receive the exclusive link. The caller checks
latched cancellation immediately before commit. The interval between
that check and the native operation remains a race.

Reserve each attempt before invoking the producer. Keep the outcome
separate: a definite native failure, an uncertain attempt and a committed
name require different recovery. After success, subsequent verification
or cleanup errors never authorize replacing the committed answer. A
pending lock can be registered for emergency release before acquisition.
Only the process that acquired it may explicitly unlock it.

Console tracks whether a report was published separately from whether
stdout can safely carry a refusal. Disable fallback before irreversible
stream output. Check physical identities when inputs become known and
again at claim. A diagnostic writer retained by a logger must honor
revocation, including during shutdown. Keep independent file output
available when a standard descriptor aliases an input.

## Consequences

Producers must bound their own allocations. A stream may contain a
prefix after an I/O failure. Check the process exit before parsing.
Opaque embedded outputs support logical single publication only. Files
opened by the shell can already be truncated before PHP runs; an input
identity discovered later cannot protect earlier writes. The filesystem
race limits of [ADR 0096](0096-file-target-claims.md) still apply.

An interrupted writer can leave a temporary name, including a second
link to a committed inode. Age or possession of the publication lock
cannot establish that another writer has stopped staging. Leave unknown
names alone until ownership or abandonment can be established.
