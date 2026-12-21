# 0158. Collection evidence across retries

**Status:** Accepted

## Context

Trait composition can remove one file and force a fresh collection of the
others. The diagnostic is classified as a parse failure even though the
parser accepted the removed file. Later file inspection can also lose a
source whose declarations already contributed to the graph. Final coverage
keeps only the earlier failure when both stages fail for the same path.

## Decision

Preparation trusts the in-process collection coordinator to authenticate
each worker reply against its original slot (ADR 0157). It checks the
returned roster against the original discovery map and collection terminals.
It cannot detect a substituted coordinator replaying an entire coherent
response. An inconsistent attempt invalidates evidence for the invocation.

Keep the observation for each removed path, discard the rejected survivors
and retain only their replacements. Combine these records in discovery order
without changing attempt-local ordinals. Preserve removal order separately.
Record inspection failure paths before coverage folds duplicate failures.
Keep the graph built from successful collection. Successful duplication
inspection contributes no stored graph facts, so its independent reads need
no additional callback. Revisit this decision if inspection supplies stored
data beyond coverage.

## Consequences

An ordinary parse failure with proven bytes can satisfy the collection
check. A retry cannot: final survivors alone cannot reproduce the earlier
decision to remove a file. Missing proofs and inspection failures also
preclude reuse. A future current query on a persistent trait error may
therefore rebuild once on every request. With refresh disabled it must
explain the unverified input and refuse. Repeated automatic writes remain
subject to retention. A successful collection check alone establishes
neither discovery stability nor overall freshness.

Run retains the finite distance limit from ADR 0157 for
`Run\Contract\Collection`, now 0.5430622. Reconciliation adds one incoming
consumer (30 to 31); outgoing coupling remains 7 and CBO 18. Keeping the
consumer in Preparation avoids giving the collection contract responsibility
for retry and inspection. Restore the earlier limit when measured distance
allows and remove it below 0.50.
