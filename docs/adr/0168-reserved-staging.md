# 0168. Reserved staging

**Date:** 2026-12-22
**Status:** Accepted

## Context

After process death a random sibling cannot be attributed to one of
several concurrent publications. A stage inside a separate transaction
directory cannot use the existing same-parent publication checks.
An exception trace can also keep a stage alive past its owner's release.
Its destructor must never delete a file after recovery starts.

## Decision

Core supports one exclusive open at a previously reserved physical
address. The caller supplies the original parent identity and a literal
temporary leaf. The leaf identifies an address only. The caller still
needs a unique transaction, persistent evidence of prior vacancy,
continuous control of the namespace, and an independent writer barrier.
Require native effective uid before path judgement, since the ordinary
owner fallback can create a probe. Refuse a mask that would remove owner
read or write permission before creating the stage. Revalidate physical
identity, mode, owner, literal spelling and link count. Exact spelling
requires reading directory entries on case-insensitive filesystems.

The private `SiblingCreation` type carries the opening decision inside
Core. Keep the reservation branch in `StagedReplacement` for callers.
Ordinary temporary files retain random collision retry and best-effort
destructor cleanup. A reserved file is close-only unless its holder
explicitly calls `discard()`. Leave uncertain names for reconciliation.
The cancellation guard immediately before link can only examine local
state or throw. It must never mutate paths or invoke the producer.

## Consequences

The address must be registered before creation. On failure, verify the
actual stage and candidate under the proper locks. Do not retry an
uncertain link, delete its candidate, or assume successful cleanup from
the absence of an exception. This change provides no ledger, recovery,
automatic publication or command activation.

`SiblingCreation` and `SiblingIdentity` use the same typed failure as
other file operations. The two extra callers move the existing exact
CBO exception for `FileTargetFailure` from warning to error (27 to 29
incoming, two outgoing unchanged). Keep that exception: the shared
failure carries a closed kind and implements the environment failure
contract. Separate exceptions would duplicate classification at each
caller. Cache translates both root lifetimes through `RootFailure`.
