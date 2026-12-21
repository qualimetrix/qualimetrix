# 0157. Observing parser inputs

**Date:** 2026-12-21
**Status:** Accepted

## Context

A later read can see different bytes from the parser. A Git expectation
only covers selected paths, and an AST cache hit can skip parsing entirely.
Collection can also retry some files in the parent after worker startup fails.

## Decision

Run optionally records the bytes supplied to the parser by digest and length.
It correlates each input by attempt, ordinal, lexical path and published path.
The parent resolves one request at dispatch. Workers receive neither the
lookup callback nor the other files' expectations. The processor resolves
relative inputs against the project root even during fallback. A parse error can retain
evidence; unreadable inputs and processing failures retain only their slots
and failure kinds. Registration must succeed before the caller can receive
the ordered observations. Ordinary failure lists discard transport evidence
even when the roster is valid, leaving just one publication path.

Path and descriptor samples bracket the read. Clear PHP's realpath cache
before resolving paths: clearing a leaf can leave a stale ancestor link.
Matching samples cannot rule out every intervening change. The guarantee
starts at slot creation and covers neither discovery nor independent reads
by other participants. Missing proof cannot establish freshness.

## Consequences

Run owns three finite warning limits until a full `src/` measurement
without the baseline clears each one:

- `Run\Contract\Collection` distance initially 0.538084 (see [ADR 0158](0158-collection-evidence-across-retries.md)
  for the current limit): the request, slot, binding,
  proof and outcome are concrete values shared across worker transport and
  registration. The namespace also enforces terminal states and validates
  declaration rosters. It is not exclusively a value vocabulary: keep
  measuring additional dependencies. Remove the limit below 0.50.
- `Run\Source` distance initially 0.625 (see [ADR 0159](0159-observing-file-selection.md)
  for the current limit): discovery, movement and collection use the
  same generated-header predicate. Putting it back in Discovery would make
  Collection depend on both Discovery and Source (measured namespace CBO
  17, up from 16). Putting it in Collection would make Discovery depend on
  collection mechanics. Keep the byte predicate with the source reads.
  Reassess when discovery and movement can consume a shared source observation
  instead of independently classifying bytes. Remove the limit when distance
  falls below 0.50 or the warning no longer applies.
- `Analysis` coupling health 49.5: ten concrete types change the abstraction
  ratio from 118/1104 to 118/1114 with 233 incoming and 247 outgoing
  dependencies unchanged. Maximum outgoing coupling stays at 121. The mean
  package count changes from 0.09022 to 0.08946 and mean outgoing coupling
  from 5.25211 to 5.23829; both combinations contribute zero after clamping.
  The score moves from 49.554 to 49.546 before rounding. Run restores the
  49.6 floor when reached. Core.Neutral retains the previous obligation to
  restore 49.7 (ADR 0143, commit `9755c7a06`). Remove the entry at 50.

Adding interfaces to these values would leave the same readers and one
implementation per value. The limits preserve sensitivity to further drift.
