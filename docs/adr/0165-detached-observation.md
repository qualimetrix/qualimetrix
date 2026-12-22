# 0165. Detach observations after publication

**Date:** 2026-12-22
**Status:** Accepted

## Context

An analysis can retry collection, evaluate architecture lazily and add
findings after rule execution. Repeating the analysis can select different
inputs. Keeping the prepared run alive also keeps its graph, measurements
and references to mutable policy and installation state.

## Decision

Use the ordinary pipeline through final publication. Offer a single-use
transfer of the accepted preparation to the observation caller. Keep the
conditional release authority with the controller described in
[ADR 0164](0164-accepted-assignment-schedule.md). Close it before reporting,
including on failure or when the transfer has no usable evidence.

Run reconciles physical declarations and coverage. DependencyModel owns
spelling replay and node status. Architecture repeats binding in the observed
evaluation order and compares it with the accepted generation. Snapshot
checks agreement across these owners. Composer isolates additional reads so
they cannot change diagnostics or populate the ordinary reader's caches.
Seal the required answers and replay spelling and assignments without access
to the installation. Both assignment passes use the accepted graph instance
to verify context ownership. Rebuild the graph from detached inputs on demand.
Keep private proof separate from public projections.

## Consequences

Independent binding and replay cost time and memory. Each owner limits the
additional work before expanding its indexes. Refusal after publication
preserves the original result. An incomplete physical proof may still support
a historical observation. Establishing current freshness requires a separate
validation against the requested project and its installation.

The standalone graph export traverses files without the measured pipeline.
Keeping its collection and coverage in `Run/DependencyGraph` separates that
lifecycle from `Pipeline`'s common publication. Combining the two operations
made the namespace depend on the union of traversal and reporting contracts
even though neither operation calls the other.

The shared contracts gain readers for physical site validation, measured
scope, final publication and CLI identity. Their class ceilings admit only
the current dependencies. Splitting the values would let readers combine
facts from different runs. The installation reader and graph replay also
increase the transitive rank of the common warning and spelling primitives.
Both shares remain bounded.

Run owns the existing Collection distance ceiling (0.547786 after the
additional reader); DependencyModel and Snapshot own the Evidence and
Analysis coupling floors (49.5 and 49.4). Recheck these when retiring the
standalone graph analysis path. Remove each residual once distance is
below 0.50 or coupling health is at least 50. The Expansion cohesion and
Preparation and Run configuration instability residuals no longer apply.

The existing exact ClassRank exception for `ConfigurationRefusal` now covers
an error-level share. Scope and CLI checks use this shared carrier for
input errors. Private expansion stops before formatting user diagnostics,
so assignment binding no longer catches this type. Unexpected refusals
from external readers propagate. The Configuration owner keeps the exact
exception for intentional inbound use and reassesses it if the carrier
acquires policy decisions or its share drops below the warning threshold.
