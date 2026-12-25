# Circular-dependency evidence

`Analysis\\Evidence\\CircularDependency` owns class cycle detection, immutable cycle
values, `architecture.circular-dependency`, and its per-run prepared result.
`CircularDependencyPreparationInterface::GRAPH_ONLY_PRODUCERS` declares
that the cycle producer needs graph evidence without numeric metrics.
It is independent from declared-layer policy, which lives in
[`Analysis\\Policy\\Architecture`](../../Policy/Architecture/AGENTS.md).

Both detection and site enumeration use `getCycleDependencies()` over
the ordinary class inventory. Documented type references participate by
default. `ignore-relations: [docblock]` removes them from both steps.
The native coupling indexes remain independent of this choice.

When a recommendation suggests dependency inversion, the consumer owns
the interface and the provider implements it. The displayed path identifies
one cycle within the component; other paths can remain after a change.

`architecture.cycle-edge` counts all internal sites by exact source
declaration, logical target and kind. Multiple sites on one line count
separately. The detector revisits each member's outgoing dependencies
with the same filter and retains references to admitted internal records.
Self-loops and edges leaving the component are excluded. The summary
includes identity and site counts even when `report-edges: false` mutes
the class level. Both levels apply the same size ceiling and severity.
Only the project summary contributes remediation minutes.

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

`CircularDependencyDetector` supplies canonical class keys and reads admitted
dependency targets on demand. The graph and symbol lookup stay local to
`detect()`. `Core\Graph\StronglyConnectedComponents::of()` returns components
in representative order, with the smallest key first in each component.
The detector skips singletons and restricts `Core\Graph\ShortestCycle::through()`
to the current component. Core deduplicates and orders neighbours to break
ties between shortest paths through the representative. The detector resolves
both the full membership and the displayed path back to `SymbolPath` values.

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
├── Edge/
│   ├── InternalSites.php        # All admitted internal records
│   ├── SiteExplanation.php      # One heading and recommendation shared by all sites in the component
│   └── SiteFinding.php          # Exact occurrence identity and location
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
