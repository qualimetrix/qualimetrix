# 0178. Namespace CBO Keeps Counting Namespaces

**Date:** 2026-12-25
**Status:** Accepted

## Context

`coupling.cbo-own` counts the namespaces on the far side of a namespace's
dependencies. Two refactorings raise it although no class starts to depend on
anything new:

- **a neighbour is split** into sub-namespaces, and each reader now touches two
  namespaces instead of one;
- **a helper moves into an own sub-namespace**, which is outside the namespace
  like any other.

[ADR 0126](0126-warning-only-ratchet-and-exact-signal-decisions.md) left a
split-invariant definition as separate work. The candidates were computed next
to the current definition over 1,044 namespaces of this repository and fourteen
packages, and over four applications. Splits were simulated on this repository:
every neighbour with at least four classes was halved, and 625 helpers were
moved down.

| Candidate                    | Neighbour split changes the value          | Helper moved down             | Rank correlation with the current count |
| ---------------------------- | ------------------------------------------ | ----------------------------- | --------------------------------------- |
| current: far namespaces      | 47%                                        | rises in 474                  | --                                      |
| without own descendants      | 45%                                        | never rises, **falls in 148** | 0.93--0.99                              |
| child of the common ancestor | 2% nested, 12% beside (34% in one package) | as above                      | 0.69--0.93                              |
| far classes                  | never                                      | rises in 297, falls in 220    | 0.77--0.95                              |

## Decision

**The definition does not change.** A count that ignores how the far side is
divided depends only on which classes are used, so its unit is the class, and
that count is already published as `coupling.ca-own` and `coupling.ce-own`.
Any other unit moves the sensitivity to another kind of split.

- Leaving out own descendants does nothing about a split neighbour and rewards
  hiding a heavily coupled class one level down: its dependencies leave the count.
- The child of the common ancestor turns a whole vendor into one unit and three
  small packages into three, and collapses an application into one unit for a
  reader outside its root. It measures something else and would need another
  name and other thresholds.
- Truncating names to a fixed depth needs a depth per project, and a split above
  that depth still moves the count.

**A limit that a split neighbour must not move belongs on `coupling.ce`**
([ADR 0171](0171-outgoing-dependency-limits.md)), whose namespace level counts
classes. It is not a cure for both effects: a class moved into an own
sub-namespace becomes outside there too, and it says nothing about consumers.

Namespace CBO is off by default ([ADR 0149](0149-namespace-cbo-opt-in.md)). A
project that switches it on asks how many namespaces its code touches, and the
answer honestly depends on what the project calls a namespace.

## Consequences

- A subject split can still create or worsen a namespace-CBO finding here. Its
  ratchet entry is judged as any other: refactor, or keep the exact ceiling.
- Self-analysis debt no longer waits for another definition of the metric.
