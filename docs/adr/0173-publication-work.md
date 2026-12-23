# 0173. Preserve the publication decision before linking

**Date:** 2026-12-23
**Status:** Accepted

## Context

After an exclusive link the new publication may already exist even if
the writer never returned. Recomputing admission later can give different
victims if another reservation was retired or the limits changed.
A single proposal can displace thousands of records. Rewriting the whole
ledger per removal would multiply the cost by the number of victims.

## Decision

Amend the detached v2 format from ADR 0172. The header has an optional
ninth element: phase, publisher key, publication order, file count and
directory count in a dense array. Preserve the original eight elements
when no work exists. Every candidate now requires the decision, even
when both counts are zero. No existing root consumes v2.

After registrations and their candidate, emit ordered `F` rows with
project and order, then ordered `D` rows with project. Include all rows
in the checksum. These rows refer to facts still present in the same
image. Keep the policy order, including a trim that precedes a lower
order. Only automatic records other than the candidate can appear in
`F`. A reservation or protected record can prevent removing a directory
while leaving its other automatic records eligible. A directory must
be bound, outside the publishing project, without reservations or
surviving records.

| Phase         | Required evidence before advancing          | Next image                                                                                      |
| ------------- | ------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| `before`      | Publication and removal of the staging name | Replace the reservation and candidate with one committed record. Enter `files` if work remains. |
| `files`       | Entire ordered file phase completed         | Remove exactly those records. Enter `directories` if needed.                                    |
| `directories` | Entire ordered directory phase completed    | Remove exactly those project rows and close the decision.                                       |

Keep a separate file confirmation even when only directories are due.
Advance the revision once per transition. Reserve room for the complete
sequence and one committed record before linking. After confirmation at
most 31 registrations remain. The `files` and `directories` phases
require at least one and two additional revisions respectively beyond
the transaction and order high-water marks.

## Consequences

The inventory owns cross-row consistency. Maintenance owns eligibility
checks against that inventory and transformations of confirmed work.
Analysis still owns victim selection. Shape checks cannot certify that
a decision matches policy or that its deleted prefix was ever observed.
Future physical use must bind each change to the locked current image,
verify actual outcomes and reconcile any uncertain progress before
allowing unrelated catalog changes. No destructive operation, recovery
authorization or root format change follows from these pure transitions.

All twelve incoming dependencies on `InvalidLedger` are checks within
this private format. The exception has no outgoing project dependencies.
After separating the ordered reference checks from row decoding and
centralizing bounded list copying, its ClassRank share is 5.939497585.
Splitting the exception would force callers to track which check first
identified an invalid inventory. Routing every refusal through a helper
would obscure those dependencies. Keep a finite ceiling of 5.939498;
Cache must revisit any increase or new consumer outside the format and
remove the ceiling when the share falls below 5.
