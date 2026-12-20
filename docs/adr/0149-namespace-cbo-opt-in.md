# 0149. Namespace CBO is opt-in

**Date:** 2026-12-19
**Status:** Accepted

## Context

Moving a class beside a dependency can make that edge internal and lower
`coupling.cbo-own` without removing any dependency. Splitting a neighbouring
namespace can raise the count just as easily. A default limit rewards some
moves across ownership boundaries even when the class graph is unchanged.
Reducing the severity to a warning would keep that incentive in CI runs
using `--fail-on=warning`.

## Decision

Keep class CBO active and publish both namespace measurements in full runs.
Projects choose whether to check the breadth of a namespace's own dependencies
in either direction, independently of architecture views. Removing that check
would lose a useful constraint: many individually small classes can collectively
touch many namespaces even when every dependency is allowed.

Treat an explicit namespace limit or minimum class count as a choice to run
the check. Requiring a separate switch would silently discard existing policies
that specify only the population. Honour an explicit namespace switch first,
including an inherited opt-out. Built-in presets supply only class CBO limits
so selecting a preset alone leaves the namespace decision to the project.

## Consequences

An exact namespace-only selection requires an active level. Existing baseline
entries for an inactive level are unmeasured; the numeric metrics alone cannot
establish that a finding has gone away. Projects relying on preset limits must
supply both namespace boundaries to retain their previous severity decisions.
This repository already specifies 16/25 and retains its existing ceilings.
