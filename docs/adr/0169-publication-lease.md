# 0169. Publication lease

**Date:** 2026-12-22
**Status:** Accepted

## Context

Holding the catalog lock through streaming would serialize producers.
Dropping both locks would let recovery run while a producer still
owns a stage. A reservation can already exist when cancellation arrives
before the first catalog release. Upgrading a short lease at that point
would lose cleanup authority on a failed precheck.

## Decision

Choose the long lease before admission. Keep the same shared writers
descriptor until the owner stops all mutations and releases it. Use a
fresh catalog descriptor on each reentry. Bind every interval to the
initial generation, directory, marker and lock identities. Short root
operations retain their existing terminal failure behavior.

After cancellation, normal work refuses without consuming cleanup
authority. Complete verification of an acquired pair before reporting
cancellation; keep the pair for cleanup if verification succeeded.
After actual catalog contention with clean close, permit one bounded
cleanup acquisition. Reject normal reentry. On identity loss, failed
cleanup, unsupported locking or an unknown failure, attempt catalog
release and deny all further work. Keep writers until explicit release.
No guarantee of fair scheduling or eventual exclusive acquisition.

## Cohesion

The root contains 13 classes and three enums: directory validation and
election (3), control verification and locking (3), bootstrap and the
two ownership lifetimes (5 including `CatalogInterval` and `RootLifetime`),
state and refusal values (5 including the three enums). Both facades
use `CatalogInterval` to validate the same physical pair. An adjustment
to the final marker check must preserve both short and long admissions.
Moving the interval into a publication-only directory would split that
change across the boundary. Only `PublicationLease` and `PublicationPhase`
are specific to long ownership. The lease and interval each measure TCC
and LCC of 1. Keep them here while they coordinate only root controls.
Put ledger records, transaction dispositions and payload work outside
Root; revisit the split before adding another ownership mode.

## Consequences

The lease authorizes phases only. A future caller must register its own
reservation under the first pair and stop all writes and removals before
releasing writers. Cleanup may record a proven commit and retire its own
verified charge. It cannot retry a link, remove a candidate, evict other
records or return to ordinary work. An uncertain result requires
preserving all evidence for recovery. No writer is enabled until durable
attribution, recovery, deadlines and emergency shutdown have been proven.
