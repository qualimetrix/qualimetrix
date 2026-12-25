# Analysis

`Analysis` is a navigation taxonomy. It owns no shared production type, state,
or dependency allow-list target. Its leaf capabilities define the actual
boundaries.

## Current leaves

| Leaf                                                                   | Subject                                                                   | Read first                                              |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------------- | ------------------------------------------------------- |
| [`ProjectManifest`](ProjectManifest/README.md)                         | analysed Composer manifest facts and invocation snapshot                  | facts, read integrity, named consumers, and IO adapter  |
| [`Configuration`](Configuration/README.md)                             | ordered configuration document resolution                                 | schema, stages, and feature document contributions      |
| [`Evidence/CodeSmell`](Evidence/CodeSmell/README.md)                   | code-smell collection and rules                                           | finding groups, visitors, options, and exact DI root    |
| [`Evidence/Cohesion`](Evidence/Cohesion/README.md)                     | class cohesion evidence and rules                                         | TCC/LCC, LCOM, and unused-private semantics             |
| [`Evidence/Complexity`](Evidence/Complexity/README.md)                 | cyclomatic, cognitive, NPath, and WMC evidence and rules                  | callable/class aggregation and thresholds               |
| [`Evidence/Coupling`](Evidence/Coupling/README.md)                     | coupling evidence, rules, and run configuration                           | framework-namespace parsing and one-run state           |
| [`Evidence/DependencyModel`](Evidence/DependencyModel/README.md)       | dependency evidence, graph construction, and extraction                   | public graph/traversal contracts                        |
| [`Evidence/Design`](Evidence/Design/README.md)                         | inheritance and design evidence and rules                                 | DIT, NOC, data-class, god-class, and coverage semantics |
| [`Evidence/Duplication`](Evidence/Duplication/README.md)               | file-set duplication evidence and one-run result                          | Run-port implementation and result lifecycle            |
| [`Evidence/CircularDependency`](Evidence/CircularDependency/README.md) | SCC evidence, cycle values, rule, and one-run preparation                 | preparation contract and reset semantics                |
| [`Evidence/Measurement`](Evidence/Measurement/README.md)               | metric facts, repository, namespace attribution, and aggregation          | metric/repository contracts and worker reconstruction   |
| [`Evidence/ComputedMetrics`](Evidence/ComputedMetrics/README.md)       | formula-defined metrics, instance-owned definitions, and Health semantics | lifecycle, evaluation contract, and Health contracts    |
| [`Evidence/Maintainability`](Evidence/Maintainability/README.md)       | Halstead and maintainability evidence and rules                           | formula semantics and exact DI root                     |
| [`Evidence/Prioritization`](Evidence/Prioritization/README.md)         | finding impact ranking and technical-debt evidence                        | ranking and debt contracts                              |
| [`Evidence/Security`](Evidence/Security/README.md)                     | security evidence and rules                                               | pattern detectors, findings, options, and visitors      |
| [`Evidence/Size`](Evidence/Size/README.md)                             | size evidence and rules                                                   | LOC and member-count collection and thresholds          |
| [`Finding`](Finding/README.md)                                         | rule language, execution, finding values, and filtering primitives        | public contracts and runtime-state ownership            |
| [`Policy/Architecture`](Policy/Architecture/AGENTS.md)                 | declared-layer policy, preparation and assignment evidence                | contracts and internal-zone topology                    |
| [`Policy/Baseline`](Policy/Baseline/AGENTS.md)                         | accepted-finding ceiling lifecycle                                        | file contract and fail-safe application                 |
| [`Policy/Inline`](Policy/Inline/README.md)                             | source annotation extraction and suppression controls                     | extraction and suppression contracts                    |
| [`Run`](Run/README.md)                                                 | discovery, collection, phase ordering, coverage, and run results          | Pipeline and FileSet inspection contracts               |
| [`Snapshot`](Snapshot/README.md)                                       | analysis observations, history, queries, comparison and public export     | capture, current selection and fixed reads              |

The accepted capability boundaries distribute the former Metrics and Rules
role buckets among the evidence leaves listed above. Architecture, Baseline,
and Inline are current Policy leaves. Their
runtime state and configuration projections remain with their named owners;
the taxonomy itself owns neither.

## Current execution flow

```text
Configuration resolution
  -> Run discovery
  -> Run collection (the only parallel phase)
  -> DependencyModel graph build
  -> Architecture policy preparation
  -> Measurement aggregation and ComputedMetrics evaluation
  -> CircularDependency preparation
  -> rule execution
  -> reporting adapters
```

Run sequencing never creates a generic capability registry or transports
capability result payloads. Its only generic participant port is file-set inspection:
a capability receives the eligible file set and keeps its result privately.
Dependency traversal is separately a DependencyModel promise, not a Run port.
Snapshot consumes observed run evidence through owner contracts. Queries and
exports read one selection; comparisons read two fixed publications. Stored
observations never supply the verdict of a subsequent analysis.

## Reading and test conventions

Read the leaf's documents (`AGENTS.md` and the decisions file, or its README)
before changing a type beneath it. Tests follow the same
subject-first layout under `tests/Analysis/`; a moved production capability moves
its owned tests, fixtures, and support with it. External tests remain with their
semantic owner when imports change.

## Definition of Done

- No type is added directly to `Analysis`, `Analysis\\Evidence`, or
  `Analysis\\Policy`.
- Cross-leaf imports use a declared contract; a taxonomy namespace is never an
  allow-list target.
- A phase change documents its input, output, state owner, and direct tests in
  the owning leaf's documents.


## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.
