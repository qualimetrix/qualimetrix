# 0170. Replacing private metadata from a reserved file

**Date:** 2026-12-22
**Status:** Accepted

## Context

An exclusive link can publish a new file. Updating existing metadata
requires atomic replacement. A random scratch address could survive an
interruption without a known reservation. Reusing an old scratch name
after successful rename makes late cleanup of that name unsafe.

## Decision

Use the existing staged publication lifecycle. After sealing, consume
the attempt on either publication method. Before replacing, require a
literal, existing, single-link private regular file with a different
identity in the original private directory. Refuse temporary destinations.
`ReservedBinding` checks both spellings in one bounded scan, then
revalidates parent, descriptor, source and destination in that order.
The final cancellation guard may only inspect local state or throw.
On native success verify the held inode at the destination alone.
Use the same spelling-before-identity order for linked source removal.

The caller owns continuous exclusion, including its own mutations, from
the original target judgement. Core can detect only observable changes.
An inode can be reused after unlink; this protocol assumes no such gap.
See ADR 0096 for inspection/use races and ADR 0168 for stage ownership.

| Observation                                         | State        | Cleanup                                   |
| --------------------------------------------------- | ------------ | ----------------------------------------- |
| Refused or cancelled before rename                  | `pending`    | Explicit, verified source removal allowed |
| Native false                                        | `pending`    | Close only                                |
| Interrupted syscall                                 | `attempting` | Close only                                |
| Native success, even on warning or failed postcheck | `committed`  | Close only                                |

No outcome restores publication authority. Read the actual destination
under lock before interpreting a failure. Never promote a residual file.
No metadata consumer is enabled here. The future store must restrict
replacement to its ledger and to irreversible state change under
exclusive ownership. Never replace either permanent lock.

## Consequences

The scan limit bounds work even if an iterator does not terminate.
An exact name beyond the limit is refused. Repeated reads of a crowded
directory remain a cost to measure before enabling a writer.

FileTarget now has nine direct types. The four sibling types separate
opening, descriptor ownership, ordinary identity and the composite
reservation checks. A change to the latter affects exclusive links and
replacement together. Keeping all checks in `SiblingCreation` would add
the replacement and bounded scan branches to a class already at WMC 49.
Revisit grouping before another sibling responsibility is introduced.
The extra physical reader increases `NativeCall` to 35 incoming and zero
outgoing dependencies. Preserve its single warning handler and set the
existing finite ClassRank ceiling to 5.846876. Delegating through an
unrelated reader would hide a dependency. Remove the ceiling below 5.
