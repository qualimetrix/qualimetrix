# Circular-dependency evidence

`Analysis\\Evidence\\CircularDependency` owns the SCC detector, immutable cycle
values, `architecture.circular-dependency`, and its per-run prepared result.
`CircularDependencyPreparationInterface::GRAPH_ONLY_PRODUCERS` declares
that the cycle producer needs graph evidence without numeric metrics.
It is independent from declared-layer policy, which lives in
[`Analysis\\Policy\\Architecture`](../../Policy/Architecture/README.md).

When a recommendation suggests dependency inversion, the consumer owns
the interface and the provider implements it. The displayed path identifies
one cycle within the component; other paths can remain after a change.

## Boundary and lifecycle

`CircularDependencyPreparationInterface` is the sole public preparation
contract. `Analysis\\Run` invokes it after graph construction with the rule's
enabled state. `CircularDependencyAnalysis` clears the previous result before
every invocation; disabled preparation performs no SCC work and exposes no
previous cycle result.

`CircularDependencyRule` reads the same leaf-owned analysis service. Cycle
results never enter `AnalysisContext`, transitional enrichment, parallel-worker
payloads, serialization, or cache entries. `prepare()` is the analysis's only
source of cycles; tests hand it exact cycles through a detector double, never
through a setter on the product class.

`CircularDependencyDetector` walks the graph with Tarjan's algorithm over an
explicit stack of frames, not the call stack: the walk is as deep as the
longest dependency chain, and a recursive walk hit Xdebug's nesting limit on a
chain of a few hundred classes. The displayed cycle path is a breadth-first
search that keeps each node's predecessor rather than a copy of its path, so a
long cycle is found in linear rather than quadratic time. Neither change moves
the output: members, representative, path and order are what they were.

`ignore-relations` lists dependency kinds, or the aliases layer `relations:`
accepts, whose records do not form cycles. The preparation reads it from the
run's resolved rule options (`RuleConfigurationInterface`) and hands the
detector a `CycleEdgeFilter`; the preparation contract still takes the graph
alone. The graph keeps
one record per use site, so a class pair stays a cycle edge while any of its
records is admitted. The SCC partition and the displayed path read the same
admitted records. Cycle identity depends on members only: the filter decides
which cycles exist, not how a remaining one is keyed. An empty list is no
filter. `max-cycle-size` and `direct-as-error` judge the filtered cycles.

The positive `max-cycle-size` ceiling declares which prepared cycles can be
judged. A cycle at the ceiling remains eligible; a larger one is unjudged,
before severity selection. Zero or a negative ceiling leaves the population
unrestricted. Selected cycle accounting is separate from emitted findings.

## Layout

```text
CircularDependency/
├── Contract/CircularDependencyPreparationInterface.php
├── CircularDependencyAnalysis.php
├── CircularDependencyDetector.php
├── Cycle.php
├── CycleEdgeFilter.php          # Which dependency records may form a cycle
├── CycleFinding.php             # Cycle message, recommendation and occurrence projection
├── CycleMemberLabels.php
├── CircularDependencyOptions.php
└── CircularDependencyRule.php
```

Only the preparation contract is available outside this leaf. Console and DI
adapters compose it through that contract; no sibling imports detector or
prepared-state internals.

## Definition of Done

- Preserve canonical cycle identity, severity, recommendation, and rule-option
  behavior.
- Test enabled/disabled replacement across sequential runs.
- Keep SCC preparation in the main process after collection and outside worker
  payloads.


## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.
