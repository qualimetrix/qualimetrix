# 0155. Streamed publication and diagnostic channels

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

Give each invocation one publication authority. A callback broadcasting
suppression to two presenters could diverge as soon as the inner presenter
detached. The outer application still needs the decision during loader
teardown. Keep the decision alive there and discard the discovery callback
before cleanup. Compare resource handles exactly and physical identities
by value. A changed diagnostic destination does not invalidate a safe
answer on an unchanged stream. The emergency handler can consult this
same decision after releasing its reserve, without rebuilding a source index.
Source discovery can run under the startup memory limit before the requested
limit takes effect. While the lookup is pending, neither regular file has
been cleared for emergency output. Withhold writes to those files on an
interrupted lookup. An independent pipe remains available.

`Publication` owns `StagedSignalGuard` because cancellation governs both
baseline replacement and staged run reports. `Exhaustion` owns the memory
reserve, shutdown hook and emergency releases independently of refusal
formatting. Both remain inside the Console owner. Any fatal shutdown freezes
an interrupted input check before deciding whether to report the error.

On a terminal the reader can see a late diagnostic alongside a report.
In a file or pipe the same bytes can invalidate a machine document. Preserve
the terminal diagnostic and reserve the combined noninteractive channel for
structured documents, including DOT, XML and HTML. Check releases the reservation
for line-oriented output once the effective format is known, including one
selected by configuration. Directives and Layer Assignment need that reservation
only for JSON; their text output can include configuration warnings.

The invocation indexes regular files by device and inode. Repeated diagnostics
look up only the live destinations, so a separate error for each named source
does not traverse the whole input list for each message. Emergency sibling
cleanup streams directory entries because a full listing can exceed the
coordinator's released memory reserve.

An option binding failure can precede command execution. Use Symfony's
partially bound output value and fall back to its raw option lookup. This
preserves repeated and grouped options that Symfony has already parsed
without maintaining another argument grammar. Protect the original report
and its staged inode together: an embedder can redirect diagnostics to the
new file as soon as the atomic replacement becomes visible.

An open descriptor has no path identity. Sample its current file when
registering the report as well as when checking for collisions. Keep that
observation even if the descriptor is later rebound. Commands without
file claims still need input checks: use the same live discovery lookup
for standard answers, and retain both explicit inputs of a channel rename.
If discovery throws, freeze immediately so presenting the failure cannot
mistake an interrupted search for a negative result.

## Consequences

Console owns the `Publication` namespace distance warning. Commands, target
claims and terminal writers share concrete process observations and one
decision object. Adding an interface for each would obscure the requirement
that these consumers share the same instance. Keep the measured ceiling in
the ratchet; remove the entry when distance is at most 0.50.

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
