# 0160. Reconciling source selection

**Date:** 2026-12-21
**Status:** Accepted

## Context

An eligible roster alone cannot explain selection. A link may lose to a
regular target. A generated exclusion can change the namespace survey.
An outside autoload target can change the denominator without affecting a
single eligible path. The parser sees bytes later than discovery.

## Decision

Run preparation joins the observations from ADRs 0157–0159. Only observed
calls allocate the reconciliation state. Reuse the universe builder with
captured manifest facts before the walk and at handoff. Compare exact
spellings, resolutions, pruned and missing targets and reasons. Compare
effective paths separately in walk order: the resolution index is sorted
by spelling length. A narrowed request with a different inventory cannot
confirm agreement. Preserve the final measurement from this same call;
its selector judgements can differ from the raw verdicts.

Recheck names, physical samples and skips after analysis. Use the same
candidate publication rule for selection and verification. Keep both
targets as scalar fields. Use the effective generated policy to check
parser classification and to distinguish unconditional inclusion from
admission after filtering. Git still checks its own versions.

Keep selection and collection together in `PreparedObservations`. Derive
the collection from a prepared selection whenever available, so indices
cannot point to another roster. Providers without observed discovery
can still supply collection evidence. Retain raw candidates until handoff.
Replace every eligible winner with its discovery index on agreement;
on refusal retain all rows, with a reason. No partial index conversion.

## Consequences

Peak memory includes the raw candidates during analysis. Compaction only
reduces retained memory after a successful join. A future current query
must repeat discovery and independently verify input contents, configuration
and external sources. No atomic filesystem view or ABA detection is implied.
The selection and parser evidence remain private.

Run accepts a finite Preparation namespace CBO ceiling of 24, up from 22
in ADR 0126. The added dependencies are Run Configuration for replay and
Discovery Observation for decisions and physical checks. Moving the join
to either would make that subject coordinate the other and own retry
semantics. The preparation coordinator adds one collaborator (CBO 32 to
33); namespace instability remains below its existing ceiling. Restore 22
when these dependencies or equivalent prior edges retire. Reassess at
the next handoff change. CBO 25 requires refactoring.
