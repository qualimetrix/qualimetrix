# 0164. Accepted assignment schedule

**Date:** 2026-12-22
**Status:** Accepted

## Context

The execution identity in [ADR 0163](0163-observing-assignment-evaluation.md)
can correlate a physical walk. A retry can replace the prepared policy before
rule execution, and a profiler can fail after execution. A successful result
alone cannot prove which preparation survived.

## Decision

Run passes a single-use `ObservedPreparation` to `prepareObserved` in place
of the bare external declaration controller. It owns the interval across
attempts and holds only a weak reference to the policy and an opaque key.
It acquires the key immediately after preparation or disabled reset, before
the profiler stops. A retry releases the owned generation before rotating
the declaration interval. Losing that generation prevents recollection.
Exceptions through final assembly abort observation without resetting a
replacement generation.
Before acquisition the caller still owns any earlier preparation and must
release it after its last use. A failed discovery cannot retire it.

The internal `LayerPolicyPreparationInterface` absorbs the former
`UnmatchedTypeWarningInterface`. All consumers required both on the same
instance. As a timing clarification to ADR 0103, the publication decision
and warning query precede execution. Only logging follows it. Run compares
the decision with the observed query even when the warning is null.
The private execution helper returns a pair. Its `RuleExecutionResult` type
is checked by PHPStan through the tuple annotation; the native import
inventory now sees that type at `PreparedRun` rather than the helper.

Run closes the schedule with the immediate execution result before logging
and rechecks ownership after selection reconciliation. A prepared nonempty
view set requires a completed walk. A zero-view set requires an absent walk.
Disabled producers require a current configured reset and no query. Bound
the walk by the caller's cap and the physical declaration count, allowing
one slot for an empty universe. Overflow withholds the schedule.

## Consequences

The mutable observation spans collection, execution and handoff. Its lifetime
differs from the immutable preparation products and the external reader port.
Ordinary analysis, source-only observation and Movement carry no schedule.
No binding key belongs in a persisted record. The future writer still has to
verify current ownership, reader identity, physical declarations, replay and
configuration, exclude Git and audit, and release the preparation before
reporting. The returned observations alone do not ensure one-time consumption.

The observation controller measures WMC 41 against a design estimate of 35.
Its guards check the same generation across acquisition, retry, execution and
release. Splitting them would share mutable ownership across two objects.
Keep those transitions together and reassess before adding another lifecycle.
