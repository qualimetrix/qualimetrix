# 0154. Publish Git changes as comparison events

**Date:** 2026-12-20
**Status:** Accepted

## Context

An assignment change warrants review even if the current architecture is
valid. Treating it as a configuration error would force failure on every
move. Treating it as persistent debt would allow one accepted comparison
to hide a change on another branch.

## Decision

Declare two independently selectable class occurrence producers. Warn by
default per certain membership transition and view, including transitions
to or from unassigned. Offer one opt-in information record per new named
declaration with all current assignments. This keeps additions independently
selectable and avoids multiplying their count by the number of views.

Apply configured exclusions at the current declaration. Keep events outside
inline controls, baseline measurement and Git file projection. Rejoin them
only for the originating [comparison](0153-git-layer-membership.md). A move
has a contextual location even when direct; a new declaration can have a
precise primary site. Neither implies a fixed remediation cost.

## Consequences

Strict and deletion-only reports can carry indirect moves without admitting
unrelated findings from the same file. Ordinary severity policy applies.
Existing baseline format and ordinary ceiling proofs remain independent;
event rows are inert until explicitly removed. A change of assignment
cannot establish which team should own a declaration.
