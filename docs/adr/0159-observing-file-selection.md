# 0159. Observing file selection

**Date:** 2026-12-21
**Status:** Accepted

## Context

Selection checks exclusions against a published name. Deduplication later
publishes each file again. If a parent directory becomes a link between
these operations, the new name can pass every subsequent check even though
the original selection never applied exclusions to it. Named root addresses
alone do not detect a change below the named directory.

## Decision

Run offers an optional private discovery operation. It returns live files
and immutable observations together. Keep the public discovery port and
ordinary selection free of observation state proportional to input size.
Capture the actual keyed walk decisions, ordered roots, regular targets,
link choices including discarded aliases, and generated classifications.
Wait until filtering ends before additional filesystem checks clear the
realpath cache. Do not read file contents again. Preserve the existing
namespace survey budget and distinguish unknown from known empty results.

Keep the recorder independent of the result it helps build. Having the
recorder consume the discovery result creates a class cycle through
candidate selection. The observation directory groups this short-lived
recording, the final checks and the values that survive them. The live
pair must be released to drop the movement ledger and file objects.

Discovery and Selection already import each other's internal types.
Observation joins this namespace cycle: selection reports decisions to
the recorder, and checks reuse the walk's kinds and root addresses. All
three share the same Run owner and discovery lifetime. Revisit these
edges if selection becomes independently reusable. Keep the class graph
acyclic. Use the native inspector for the physical check independently
of the walk's reported kind. Keep both pass targets even on disagreement;
the candidate's verdict uses only the sample taken after filtering.

Check deterministic skips by published name and entry kind. Retain the
link flag separately because links to special files and special files
share a kind. A dangling target cannot be confirmed, even when stable.
Never open a special file for proof. An optional check that loses a route
withholds evidence; mandatory discovery refusals keep their semantics.

## Consequences

The evidence covers observed decisions only. It cannot detect every
transient change, establish the target of a skipped link before its first
resolution, or prove that a directory contained no other entries. Current
reuse requires another live discovery, matching configuration and scope
measurements, and agreement with the actual parser inputs (ADRs 0157–0158).
Private routes must stay out of public reports.

Use the existing `SourceStat` sample shape inside Run. Converting it to
the worker `SourceBinding` in Source added two namespace dependencies to
`Contract\Collection` (CBO 18 to 20) and introduced a path back to Source
through Collection. Keep the transport conversion at the collection boundary.

Run accepts the finite Source distance limit of 0.666667 (previously
0.625 in ADR 0157). One new caller of the existing stat operation raises
incoming coupling from five to six; outgoing coupling stays at three.
Copying the stat logic would split the definition of a stable sample.
Restore the earlier limit when measured distance permits, and remove this
entry below 0.50. Reassess when movement shares source observations.
With three outgoing dependencies, a seventh reader would reach the 0.70
error threshold. Keep candidate sampling and rechecks in one place.
