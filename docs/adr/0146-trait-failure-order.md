# 0146. Check trait consumers before resolving calls

**Date:** 2026-12-19
**Status:** Accepted

## Context

Two enums A and B make invalid adaptations of a trait defined in B's file.
If an earlier method calls B, resolving that call can force B's composition
first. Removing B's file also removes the trait. On retry A sees an unread
trait and survives. Removing the call makes both files fail. A body edit
therefore changes coverage even though the declarations are unchanged.

## Decision

Keep Cohesion's checks first. Within RFC, visit exact consumers in graph
declaration order before resolving any calls. Reuse the effective members
for response counts. Preserve input positions when a parallel batch partly
falls back to sequential execution. Keep the existing one-file retry:
removing all apparently invalid consumers at once could discard a file
whose composition becomes valid after a conflicting definition disappears.

## Consequences

The first failure still depends on input order. Resolving a call can no
longer move a later failure ahead of it. Counts on valid inputs use the same
composition and response algorithms. On invalid inputs, compare coverage
again after correcting the reported adaptations; the surviving files can
differ from earlier releases.
