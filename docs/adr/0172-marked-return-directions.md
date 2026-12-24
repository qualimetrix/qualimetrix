# 0172. Marked return directions

**Date:** 2026-12-24
**Status:** Accepted

## Context

[ADR 0150](0150-group-cycles-judged-on-declared-views.md) left one way to accept
an intended return port: `acyclic: false`, which gives up the check for the
whole view. In two production applications (26 and 28 permitted directions)
that was the price of 4 and 3 return directions. With those marked, 21 of 46
and 22 of 104 directions not yet permitted are refused if someone adds them.

## Decision

`allow_cycle: true` on an `allow` target takes the dependencies that entry
admits out of the exact permission graph, the allowed graph and the observed
graph. It lives on the permission, beside `relations`, because that is what it
qualifies. The key answers the view's `acyclic`; `return` would read as a return
type next to `relations: [type_hint]`.

- **Exact names on both sides.** A marked pattern would exempt directions
  nobody named, which is `acyclic: false` again. Template instances have exact
  names ([ADR 0168](0168-template-instances-own-a-class.md)).
- **The mark is a property of the site, not of the pair of layers.** A use that
  only a wildcard admits stays in the graph although a marked entry covers
  another kind in the same direction. If the pair decided, a narrow
  `relations:` beside a wildcard would silently exempt every kind. A marked
  site is neither a group-cycle candidate nor given cycle advice.
- **A mark removes a direction, not a cycle.** The promise is that unmarked
  directions form an order. A longer cycle through a marked direction passes;
  8 of the not yet permitted directions in each application would close only
  such a cycle. Naming the exact cycle instead would make the mark stale with
  every new dependency along it.
- **Contradictions are refused at load:** one target with and without the mark,
  and a mark in a view that has no check to relax. The second refusal names the
  switch for a temporary pause, `rules.architecture.group-cycle.enabled: false`.

A mark that closes no cycle hides the one a later permission closes. It is
refused at load when no unmarked permission leads back, with patterns matched
against the declared layers and relations ignored. Permissions decide, not
dependencies: with an exact opposite permission still written, removing the
mark would only move the refusal.

## Consequences

`provenAcyclic` now says that the unmarked permissions are proven acyclic.
Marked ones never count, so the runtime check is still skipped there.

**Views with templates are not told about an unneeded mark.** Their layers are
unknown at load time. Reporting it after analysis takes a channel with its own
completeness gates, because an uncertain assignment or a narrow run can hide the
way back. Neither application needed a mark in such a view. Add the channel when
a consumer does.

The snapshot stores the mark with its target and the decoder rebuilds the same
graph, so a file whose unmarked permissions form a cycle is still refused.
`snapshot:graph:cycles` answers about dependencies, not permission, and keeps
showing marked directions.
