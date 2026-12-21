# 0162. Assignment evaluation order

**Date:** 2026-12-21
**Status:** Accepted

## Context

An ancestry lookup can add installed facts while another lookup is walking
a previously captured map of implemented interfaces. For example, an external
class with a string conversion method names a class where PHP requires an
interface. Looking up the latter class before the edge walk can expose an
additional inherited interface and change the matching layer. The unmatched
type query can perform that lookup even when it produces no warning.

Changing the map traversal alone would leave another order dependency:
applying implicit `Stringable` to an external endpoint can change whether
a later class has uncertain membership. Eagerly deciding every type would
change the questions asked, failure timing and potentially ordinary findings.

## Decision

Keep ordinary judgement unchanged. On a fresh assignment binding, reproduce
the early query after expansion when the accepted run asked it. Then visit
ordinary edges in order, source before target, followed by logical classes in
measurement order. Complete the remaining observed names deterministically.
Keep output order independent of this traversal.

When a different spelling wins, measurement can move a logical class to the
end while the graph keeps its first position. In experiments with isolated
classes this changed traversal order without changing membership. With a
shared external parent the ordinary edges reached both classes first.
Carrying the actual metric order makes the walk reproducible without assuming
that every future relation will be order independent.

## Consequences

This costs a second class traversal and additional reference requests. Share
exact typed answers within the accepted interval under [ADR 0161](0161-external-declarations-across-retries.md).
Exclude Git runs: Movement may resolve head assignments before the early query.
Revisit replay if a separate change establishes order-independent contexts
and equivalent external requests, tested against the corpus and malformed
inheritance cases.

Before publication, Architecture must attest the actual early query, its
measured scope and the ordered class walk for the accepted context. Keep an
absent walk distinct from an empty one. Store these facts privately and check
the restored calculation against the live one. Reject unverifiable schedules.
The independent calculation alone does not establish their provenance.
