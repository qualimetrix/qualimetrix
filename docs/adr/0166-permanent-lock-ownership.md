# 0166. Permanent lock ownership

**Date:** 2026-12-22
**Status:** Accepted

## Context

Baseline writers can race to create a missing lock name. A permanent
writer barrier has a different constraint: creating a replacement would
let two owners proceed under unrelated locks. A process can even get a
contention result on an inode whose name has already been replaced.

## Decision

`HeldLock` owns the descriptor, process identity and monotonic deadline.
`LockFile` binds native attempts to the judged path. This keeps filesystem
operations together without putting the lifetime of a lock in Resolution.
The existing Baseline route retains ordinary creation and retries a
changed name after locking. Both routes retry a failed native lock
operation only when the operating system reports contention.
Ordinary creation rechecks ownership before linking. Once the link
operation starts, release cannot prevent publication. Removing the
resulting name could split writers across two different inodes.

For an existing-only lock, open the original regular file once and verify
its name, directory chain and descriptor before waiting, on acquisition
and before reporting contention. Recheck before a protected operation.
Release permanently on verification failure. An inherited descriptor
may delay recovery; only the owning process explicitly unlocks it.
Callers must establish trust, order locks and prevent name reuse.

## Consequences

Core FileTarget owns these self-analysis decisions:

- The public acquisition signatures and the internal file check both
  need the original resolution. With 21 incoming classes and 10 outgoing,
  Resolution's distance ceiling rises from 0.666667 to 0.677419. Two
  more readers would remain below 0.70; a third would exceed it. Keep
  resolution in the storage boundary and revisit its responsibilities
  before adding that third reader. Lower the ceiling as distance falls;
  remove the entry below 0.50.
- `NativeCall` still has 29 direct readers. The additional indirect path
  raises its ClassRank share to 5.3616303. Keep the finite ceiling
  5.361631 to expose further growth. Remove it below 5.
- The 20 incoming classes of `FileTargetFailureKind` alone reach the
  CBO warning level. It has no outgoing dependencies. Apply the exact
  public vocabulary exception from [ADR 0126](0126-warning-only-ratchet-and-exact-signal-decisions.md).
  It also hides outgoing growth for this enum. Remove it if readership
  falls below 20 or the enum acquires executable policy.
