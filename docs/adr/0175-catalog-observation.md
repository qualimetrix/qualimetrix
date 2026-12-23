# 0175. Observe bound catalog entries separately from writer admission

**Date:** 2026-12-23
**Status:** Accepted

## Context

A valid v2 ledger can describe a missing file or a replaced project.
On a case-insensitive volume a lookup can resolve a different spelling.
Moving the original file into a replacement directory preserves the file
inode. A scan alone can omit entries. Checking the ledger and the
physical names together is necessary before interpreting stored history.

## Decision

Keep the initial-only operations from ADR 0174. Add a private one-shot
observation of an existing active root. Check literal controls, acquire
shared `writers` then exclusive `catalog`, recheck the controls and
read the current ledger for that generation. Reject pending maintenance
and unbound projects or stages. Keep empty projects and historical
high-water marks. Return the inventory only after matching physical
metadata, releasing both locks in reverse order and checking the
original process and outcome. Cancellation cannot release the locks
in the middle of a check.

The 64 lowercase hexadecimal characters of each project key name a
direct child directory. Within it the snapshot token names a committed
file. A stage uses the registration's transaction leaf. No pin, digest,
enumerated string or display label supplies a path. These are private
locators independent of future public handle syntax.

Check exact name sets before and after each level using paired bounded
listings. Require the root device, effective owner, matching nonzero
signed inode and directory mode 0700 or regular file mode 0600. Files
must have a single link. Exclude root and control identities. Recheck
the project around the file checks. Committed lengths must match.
A writer retaining shared `writers` may append to a bound stage while
outside the catalog interval. Its length can range from zero through
the reserved maximum. The maximum remains charged. All future changes
to names must occur under the catalog lock.

Full cache parent enumeration stays outside the project loop. The
observer opens the root at most eight times for enumeration and each
project four times. Independent ownership checks inside the loop
avoid multiplying parent enumeration by the number of projects.

## Consequences

This is positive metadata evidence at observation time. There is no
payload verification, liveness determination, authority to mutate,
proof of vacancy or assurance against rollback. Identical short scans
can hide unexpected names. Missing expected names cause refusal.
Path-based checks assume cooperating writers, stable local filesystem
semantics and no hostile same-user changes or inode reuse between
checks. The final process check covers inherited execution across
cleanup, with no atomicity guarantee between a PID check and a native
call or return.

Root retains lifetime and control verification. Catalog separates
root enumeration from project-level identity and extent checks. The
ledger inventory's `Descriptor` groups the observation stamp and payload
identity common to proposed and committed publications. Registration
and directory transitions stay with the inventory. The two descriptor
types have three incoming consumers and one outgoing dependency. Their
distance is 0.750 before the three-type population gate; revisit
the boundary before adding a third type.

The inventory's own distance falls from 0.538 to 0.467. `ProjectCheck`
adds one direct user of `NativeCall` for checked metadata lookups.
`InvalidLedger` retains all 15 direct consumers; connecting the catalog
changes its transitive rank. Both types have zero outgoing project
dependencies. Retain the single process-wide warning capture and the
common content refusal for the reasons in ADR 0174. The measured shares
are 5.984864625 (37 callers) and 6.882505161 respectively. Set finite
ceilings of 5.984865 and 6.882506. Keep the same owners and removal
condition as ADR 0174.
