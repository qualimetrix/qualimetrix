# 0157. Observing parser inputs

**Date:** 2026-12-21
**Status:** Proposed

## Context

A later read can see different bytes from the parser. A Git expectation
only covers selected paths, and an AST cache hit can skip parsing entirely.
Collection can also retry some files in the parent after worker startup fails.

## Decision

Run optionally records the bytes supplied to the parser by digest and length.
It correlates each input by attempt, ordinal, lexical path and published path.
The parent resolves one request at dispatch. Workers receive neither the
lookup callback nor the other files' expectations. A parse error can retain
evidence; unreadable inputs and processing failures retain only their slots
and failure kinds. Registration must succeed before the caller can receive
the ordered observations.

Path and descriptor samples bracket the read. Clear PHP's realpath cache
before resolving paths: clearing a leaf can leave a stale ancestor link.
Matching samples cannot rule out every intervening change. The guarantee
starts at slot creation and covers neither discovery nor independent reads
by other participants. Missing proof cannot establish freshness.

## Consequences

Run owns three finite warning limits until a full `src/` measurement
without the baseline clears each one:

- `Run\Contract\Collection` distance 0.538084: the request, slot, binding,
  proof and outcome are concrete values shared across worker transport and
  registration. Remove the limit below 0.50.
- `Run\Source` distance 0.625: discovery, movement and collection use the
  same generated-header predicate. Keeping it with file sampling avoids a
  dependency from discovery on collection. Remove the limit below 0.50.
- `Analysis` coupling health 49.5: ten concrete types change the abstraction
  ratio from 118/1104 to 118/1114 with 233 incoming and 247 outgoing
  dependencies unchanged. The score moves from 49.554 to 49.546 before
  rounding. Restore the 49.6 floor when reached; remove it at 50.

Adding interfaces to these values would leave the same readers and one
implementation per value. The limits preserve sensitivity to further drift.
