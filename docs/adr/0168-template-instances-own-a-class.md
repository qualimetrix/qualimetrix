# 0168. A Template Instance Exists Only for a Class It Can Own

**Date:** 2026-12-24
**Status:** Accepted

## Context

Expansion made one layer per binding observed in the code and ignored the
layers declared before the template. Assignment did not: the first matching
layer owns a class ([ADR 0006](0006-architecture-rules-declaration-order.md)).
With `shared` over `App\Shared\**` in front of `{bc}-domain`, the run created
`Shared-domain`, gave it nothing and failed twice, with `unreachable-layer` and
`potential-shadow`. The cure was an `exclude:` repeating the earlier layer's
pattern on every template.

## Decision

A binding becomes a layer only when at least one of its classes has no
established match in a layer declared earlier. The question goes to
`LayerRegistry::evaluate()`, the walk assignment uses, so the two cannot
disagree. Earlier templates are already concrete at that point and count.

- An earlier layer the run could not answer, or a match whose own `exclude:`
  went unanswered, takes nothing: the instance is created. Its existence is
  not marked provisional, because no analysed class changes its owner if it
  disappears, and the mark would switch off movement comparison for the view.
- Instances of one template do not take classes from each other. Their order is
  alphabetical, not the author's, and an overlap there is worth reporting.
- `architecture.empty-template` reports a template left without any instance and
  names the layers that own its classes.
- An `exclude:` that answered for a binding without an instance leaves no layer
  to carry the answer. Expansion records whether it removed a class or went
  unanswered; neither can be called inert.

**A partly absorbed template is silent.** A layer that takes every context but
one looks exactly like an intended `shared`, so nothing is reported until the
template is empty. This is a relaxation: a misplaced broad layer used to fail
the run. `absorbedBindings` in `snapshot:views:explain` names each binding left
without an instance and the layers that took it. A finding was rejected: it
would fire on the very configuration this decision makes legitimate.

Snapshots replay expansion while they are read, so they reproduce this evidence
instead of storing it. The file format is unchanged. A snapshot of another
build is refused by the build fingerprint in its filename before its body is
decoded, because records written under other rules can fail anywhere.

**An exact selector may name an instance.** `allow` and `forbid_reach` accept
a name some declared template could produce. The selector stays exact, so this
adds no open-universe form
([ADR 0077](0077-open-universe-selectors-are-explicit.md)). The check at load
is only a filter: a captured value is a fragment of one namespace segment and
holds no hyphen. After a complete run a name without a layer is an
`architecture.empty-template` error, because the policy under it is as dead as
the policy of a template without instances. Silence, as for a glob, was
rejected: a typo would disable a permission or, worse, a ban. A shared base
configuration keeps a glob or a capture for contexts that may be absent.

## Consequences

An `exclude:` that only repeats an earlier layer is no longer needed, and
removing it changes nothing. `max_expanded_layers` counts fewer instances. An
absorbed binding cannot fail for an invalid or colliding name.

Only analysed classes bear witness. A dependency edge end the run did not read,
inside the namespace of an absorbed binding, stays outside every layer.

When the only witness of an instance is a class an earlier layer *might* own,
the instance is treated as certain. For analysed classes that is exact. For an
unread edge end `forbid_reach` may take membership in such an instance as
proven, although a run that answered the earlier layer would not create it.

With a template whose name is a single variable, any identifier could be an
instance, so a mistyped layer name is found after analysis, not while loading,
and never on a narrowed run.
