# 0153. Compare layer membership in the working context

**Date:** 2026-12-20
**Status:** Accepted

## Context

A namespace edit can remove the last forbidden dependency without removing
the dependency itself. A parent or a template witness can also change the
assignment of an untouched class. Git supplies evidence about changed files;
collection reads the working tree, including for staged and historical reports.

## Decision

Measure the effect of the selected PHP delta in the analysed working context.
Pin revision operands, require agreement on present and lost PHP paths, and
verify the selected right versions against final collection, including proof
of generated exclusions. Independently of [line attribution](0152-git-changed-lines.md),
use explicit Git rename detection. Reconstruct the previous graph by replacing
changed source facts with admitted previous blob facts. Rebind the current
policy on each side with the current install, guarding against project facts
leaking through autoload fallback. A second checkout and install would answer
a different historical question at the cost of another full collection.

Match globally by unique case-folded qualified name first. Infer a changed
name only for an unambiguous in-scope rename between whole files containing
one named declaration each of the same kind. Re-evaluate every pair in every
view when looking for moves: a reverse walk alone misses template effects.
Keep comparison evidence bound to one invocation; merging or reprojecting it
with another request could silently substitute a different index or checkout.

## Consequences

Unchanged local edits can influence both sides. A missed rename can appear
as an addition. A nonempty comparison can retain two graphs and requires
previous source parsing. An ambiguous pair or assignment leaves selected
questions partial; unverified inputs or duplicate names can invalidate the
whole comparison. Either outcome makes execution incomplete (exit 4) while
preserving file coverage and ordinary findings. An empty admitted delta
needs no second graph. Inactive checks publish no comparison status.

## Self-analysis boundaries

The following warning ceilings are owned by the named subjects. Remove each
when a complete `src` run without the baseline falls below its warning
threshold (above it for health). Review any deterioration independently.

* Run owns Collection and Contract/Collection (namespace CBO 16 and 17).
  Historical traversal needs the same declaration ranks and dependency
  participant as current collection, with a separate visitor lifetime.
  Moving the traversal into a second collection API would duplicate that
  protocol. Run/Movement (instability 0.92) coordinates the two readers
  with discovery, install and graph inputs; observation ends on every retry.
* Infrastructure owns Git (namespace CBO 16) and ChangeListing (distance
  0.5). The client and scope resolver share the frozen endpoint; listing
  records are concrete facts read by both projections. Splitting reference
  resolution from capture risks resolving a moving reference twice.
* Run owns Discovery/Selection (distance 0.5); Architecture owns
  Movement/Pairing (distance 2/3). Each has one decision procedure used by
  multiple readers. Neither has a second implementation to abstract.
* Evidence owns the coupling health floor of 49.7. Against the changed-line
  control, incoming classes rose from 115 to 127 while outgoing classes
  stayed at 297. The distance term alone moved health from 49.87 to 49.70.
  Hiding the graph behind another copy of declaration and dependency facts
  would increase memory use and split ownership of identity.
