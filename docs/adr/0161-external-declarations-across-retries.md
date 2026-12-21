# 0161. External declarations across retries

**Date:** 2026-12-21
**Status:** Accepted

## Context

Graph construction and Architecture can read installed declarations before
measurement rejects a trait composition. The next collection can see a different
parent even when the installed spelling stays the same. A single journal would
either reuse the rejected answer or refuse both attempts. Starting a new
observation after collection loses the answers used to build the graph.

## Decision

Run owns the retry decision. Its observed preparation receives one explicit
controller for external declaration attempts. The controller discards rejected
answers before recollection, preserving the existing placement cache. Ordinary
preparation and Movement retain their own read semantics. The protocol has no
participant registry and gives Run no access to Composer data.

The controller holds a weak link to the current reader's private observation
slot and a unique identity for each interval. Losing ownership before retry is
a lifecycle error: continuing could send survivor reads to another interval.
The slot alone records reader events. Separate this lifecycle from parsing under
`Declaration/Observation`, replacing the earlier flat arrangement now that
issuance, rotation and revocation change together. Reconsider the grouping
when another reader needs an independently evolving observation protocol.

`RuleProducerPreparation` selects the Architecture channels whose return paths
require coverage, alongside its existing producer and publication decisions.
This keeps `RunPreparation` within its coupling and instability ceilings at
the cost of a dependency on `JudgedPopulation`. Coverage still applies after
execution. Revisit this split if other producers require similar gap selection.

## Consequences

The accepted interval remains open for late consumers and independent assignment
calculation. A caller must finish or abort it, verify that controller rotations
agree with Run's rejected files, and retire the binding before reuse of the
reader. Neither a matching rotation count nor an empty journal proves which
reader supplied the answers. Before activation, the coordinator must verify
that the controller issuer, graph spelling reader and Architecture source are
the same instance. Require a compiled-container test rejecting a substituted
reader even when its journal seals successfully.

Trace arguments may retain the controller without retaining its services.
The final answers support incomplete fixed observations. A retry still prevents
current reuse under [ADR 0158](0158-collection-evidence-across-retries.md).
