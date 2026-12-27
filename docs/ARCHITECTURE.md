# Qualimetrix — Architecture

## Navigation

| Task                        | Document                                                                            |
| --------------------------- | ----------------------------------------------------------------------------------- |
| **Getting started**         | [CLAUDE.md](../CLAUDE.md) — rules, structure, commands                              |
| **New collector**           | [Analysis capability index](../src/Analysis/README.md#current-leaves)               |
| **New rule**                | [Analysis capability index](../src/Analysis/README.md#current-leaves)               |
| **Understanding contracts** | [src/Core/README.md](../src/Core/README.md)                                         |
| **Analysis pipeline**       | [src/Analysis/README.md](../src/Analysis/README.md)                                 |
| **Formatters**              | [src/Reporting/README.md](../src/Reporting/README.md)                               |
| **Built-in manual**         | [src/Manual/DECISIONS.md](../src/Manual/DECISIONS.md)                               |
| **Project manifest**        | [src/Analysis/ProjectManifest/README.md](../src/Analysis/ProjectManifest/README.md) |
| **Configuration**           | [src/Analysis/Configuration/README.md](../src/Analysis/Configuration/README.md)     |
| **DI, cache, CLI**          | [src/Infrastructure/README.md](../src/Infrastructure/README.md)                     |

---

## Key Concepts

### 1. Capability Boundaries and Current Dependency Graph

The current architecture is a capability-oriented modular monolith
([module boundaries](DECISIONS.md#module-boundaries)). Leaf capabilities
own behaviour, configuration, state, tests and documentation. They expose
`Contract` only to named external owner-consumers. Ports are subject-specific:
Run owns FileSet inspection, DependencyModel owns traversal, and Architecture
and CircularDependency own their preparation contracts. Generic lifecycle,
graph-preparation, and metric-derivation ports remain unapproved.

`Analysis`, `Analysis\Evidence`, and `Analysis\Policy` are navigation
taxonomies, never modules or allow-list targets. `Core` is limited to neutral
primitives, `Infrastructure` to delivery/composition, and `Reporting` to output
projection. Evidence is split among DependencyModel, Duplication,
CircularDependency, ComputedMetrics, CodeSmell, Cohesion, Complexity, Coupling,
Design, Maintainability, Measurement, Prioritization, Security, and Size.
Configuration, Finding, Run, Architecture, Baseline, and Inline each retain
their named policy or orchestration subject. Reporting owns GraphProjection and
FindingProjection; Manual owns the structure and compact rendering of the texts
in `manual/`; Infrastructure owns Console, Git, DI, workers, and other
delivery/composition adapters. Context and runtime state stay with their named
owners. The current
layout has no universal invocation context, generic runtime store, or generic
collector configuration carrier.

The versioned internal manifest implements the current enforcement model. It
covers every production declaration, names its semantic owner, and has no
singleton enforcement seam. Exact composition bindings retain the coarse owner
pairs the qmx projection would otherwise lose; such a binding is one observed DI
source-to-private target reference, neither a public contract nor an owner-wide
permission. Generated artifacts are deterministic projections
rather than a second source of truth, and they — not this document — carry the
counts: see `docs/internal/generated/modular-architecture/`, whose
`manifest-enforcement-summary.tsv` reports the current declaration, owner,
binding, and allow-edge totals.
`external` excludes `Qualimetrix\**`; `coverage: error` makes
an uncovered project class fail even when it has no dependency edges.

Every test, support file, and fixture directory is governed by the same
manifest. `composer architecture:check` validates ownership and suite registration
against the working tree and reports counts. Self-analysis runs against the versioned v15 root baseline, whose
residual rows are for warnings only; error rows still there are open debt. Class
and method model limitations use finite symbol-local thresholds; intentional
public readership uses exact signal exceptions. Who owns an accepted warning and
when it closes is in the [repository decisions](DECISIONS.md#self-analysis).

The manifest checker is the exact owner/visibility/import authority. It runs as
`composer architecture:check` before selfcheck and rejects unlisted imports even
when a coarse qmx owner edge would allow them. The generated inventories are
review projections, not the manifest or a runtime/DI registry. A direct
`bin/qmx check` executes product analysis and the coarse qmx rule only; use
`composer check` for complete repository governance. [Architecture views](../src/Analysis/Policy/Architecture/DECISIONS.md#views-and-permissions) share graph traversal. By default exact declared allow
cycles fail configuration loading, while `architecture.circular-dependency`
checks cycles in actual class dependencies.

`ConfigurationDocument` is the concrete public source seam. It carries the
invocation working directory, a resolved document with provenance and
diagnostics, and Composer's two non-authored discovery target lists; it is not
a generic configuration interface or invocation context. Architecture,
ComputedMetrics, Coupling, Cache, Console, Parallel, Run, Reporting and
FindingProjection read their owner-declared values from the resolved document.
Finding also reads its declared `rules`, `only_rules` and `disabled_rules`
sections. Authored values and history are judged before the one immutable
options/enablement snapshot is published; no temporary raw contribution reads
remain. Mutable state remains only inside the owner that needs a
per-container store.

`Analysis\ProjectManifest` owns the analysed Composer source facts and their
typed integrity issues. Its Infrastructure adapter provides one canonical-root
snapshot per invocation, shared by discovery, Run scope, namespace attribution,
external ancestry and HTML metadata. Run captures an immutable universe, then combines it with final filesystem
selection once. Finding's measured ProjectScopeJudgement asks declaration absence
and selector/path completeness separately; Reporting preserves four states and
named reasons rather than deriving a second authority from the enum. A complete
named PHP roster can cover paths; omitted empty target directories alone are not
missing PHP. Pure narrowing retains captured evidence without another IO read.
The opt-in ProjectTree query supplies full regular-PHP metadata without source
reads; ordinary analysis does not request this extra snapshot.
Console's command profiles restrict consumers without hiding context-free
document invalidity. See the decisions of [Project manifest](../src/Analysis/ProjectManifest/DECISIONS.md)
and [Run](../src/Analysis/Run/DECISIONS.md).

### 2. Five-Phase Pipeline

```
Discovery -> Collection (parallel) -> Aggregation -> RuleExecution -> Reporting
                |                        |              |               |
             MetricBag[]          AggregatedMetrics  Finding[]        Output
```

| Phase         | % of time | Parallel             |
| ------------- | --------- | -------------------- |
| Discovery     | <1%       | No                   |
| Collection    | 85-95%    | Yes (amphp/parallel) |
| Aggregation   | 2-5%      | No                   |
| RuleExecution | 1-3%      | No                   |
| Reporting     | <1%       | No                   |

**Collection** — the only parallelizable phase (AST parsing is the bottleneck).

Run's outward `AnalysisResult` composes a Run-owned `MeasuredRunResult`, an
Inline-owned `DirectiveObservations`, rule execution and late publication.
Measurement and source observations retain their owners. Execution publication
is stored once; late Inline and authored-exclude findings remain separate, and
`findings()` preserves original run order through merge.

### 3. Collector/Rule Separation

| Component     | State             | Task                          |
| ------------- | ----------------- | ----------------------------- |
| **Collector** | Stateful per-file | AST traversal -> MetricBag    |
| **Rule**      | Stateless         | MetricRepository -> Finding[] |

**Collectors** gather metrics (one metric = one AST pass).
**Rules** analyze pre-computed metrics (do NOT perform AST traversal).

### 4. SymbolPath — Stable Identifier

Located in `Core\Symbol` namespace. Used across the entire system for stable symbol identification.

```php
SymbolPath::forMethod('App\Service', 'UserService', 'calculate');
SymbolPath::forClass('App\Service', 'UserService');
SymbolPath::forNamespace('App\Service');
SymbolPath::forFile('src/Service/UserService.php');
```

Used for:
- Identifying findings
- Baseline (ignoring known issues)
- Accessing metrics via MetricRepository
- Dependency graph (class and namespace coupling)

### 5. Automatic Service Registration

Symfony DI with autoconfiguration — components under an existing capability's
exact registration roots are registered automatically:

| Component | Condition                                | DI Tag                    |
| --------- | ---------------------------------------- | ------------------------- |
| Collector | implements `MetricCollectorInterface`    | `qmx.collector`           |
| Rule      | implements `RuleInterface`               | `qmx.rule`                |
| Formatter | implements `FormatterInterface`          | `qmx.formatter`           |
| Stage     | implements `ConfigurationStageInterface` | `qmx.configuration_stage` |

Each capability configurator owns finite collector and rule roots. A new
capability requires explicit composition; it must not be enrolled by a wildcard
over `Analysis/Evidence/*`.

### 6. Baseline Ceiling

The version 15 baseline compares complete compatible identity groups after
source/configuration suppression and before Git projection. Baseline-owned
RunCoverage and one CeilingOutcome distinguish stale, unmeasured, outside and
not-compared entries. A measured breach promotes to Error; present incomparable
findings keep accepted caps and their normal severity. The project-level
baseline.unused-entry audit follows the ceiling and survives Git projection.
See [Baseline](../src/Analysis/Policy/Baseline/DECISIONS.md).



### 7. Analysis Coverage and Verdict

Every selected entry reaches a terminal result: analyzed, intentionally excluded
by authored selection or generated policy, or failed. Named exclusions count
entries separately. `discovered` is analyzed PHP plus generated-excluded PHP
plus selected failed terminal entries; it excludes named authored exclusions.
Failures can name directories, links or special entries as well as PHP files.
Skipped filesystem entries and source-read refusals make the run incomplete. `check` and `directives`
retain diagnostic output with exit 4; baseline lifecycle commands and
`snapshot:export` refuse incomplete input before publishing an authoritative
artifact. A snapshot can still preserve failures for inspection by ID.
A complete intentionally excluded empty set succeeds with a measured explanation,
including empty baseline generation. See the decisions of
[Run](../src/Analysis/Run/DECISIONS.md) and
[Console](../src/Infrastructure/Console/DECISIONS.md).

## Architectural Invariants

### DO NOT Violate

1. **Core imports nothing from the project outside `Core`** — its external types are `Composer\InstalledVersions` and php-parser types confined to `Core/Ast/`; no control enforces that list (see `src/Core/README.md`)
2. **Rules are stateless** — they do not perform AST traversal, only read metrics
3. **Collectors are stateful per-file** — they reset between files via `reset()`
4. **Atomic cache writes** — via tmp + rename (race condition protection)
5. **Anonymous classes are ignored** — only named classes are counted
6. **One way to run a child process** — `Qualimetrix\Subprocess\ChildProcess` at `scripts/subprocess/ChildProcess.php` drains every stream concurrently; any other spawn must be declared and justified in `governance/SubprocessDrain/` (see [its decisions](../scripts/subprocess/DECISIONS.md))

### Verification

```bash
composer architecture:check # exact manifest policy + generated freshness
composer check     # full validation, including manifest check and qmx selfcheck
composer phpstan   # type safety, level 8
composer test      # unit/integration tests
```

---

## Extending the System

### Add a New Metric

1. Identify the owning evidence capability and create the collector below its exact root
2. Implement `MetricCollectorInterface`
3. Extend only that capability configurator's exact collector registration

### Add a New Rule

1. Identify the owning subject; do not create a role bucket for an independent capability
2. Co-locate the rule and its Options class with the owning capability
3. Implement `RuleInterface` + create an Options class
4. Extend only that capability's exact lazy, non-autowired rule registration

Current capability examples include Architecture,
[`Analysis.Evidence.Duplication`](../src/Analysis/Evidence/Duplication/README.md),
[`Analysis.Evidence.DependencyModel`](../src/Analysis/Evidence/DependencyModel/README.md),
[`Analysis.Evidence.ComputedMetrics`](../src/Analysis/Evidence/ComputedMetrics/README.md),
[`Analysis.Evidence.CodeSmell`](../src/Analysis/Evidence/CodeSmell/README.md),
[`Analysis.Evidence.Cohesion`](../src/Analysis/Evidence/Cohesion/README.md),
[`Analysis.Evidence.Complexity`](../src/Analysis/Evidence/Complexity/README.md),
[`Analysis.Evidence.Coupling`](../src/Analysis/Evidence/Coupling/README.md),
[`Analysis.Evidence.Design`](../src/Analysis/Evidence/Design/README.md),
[`Analysis.Evidence.Maintainability`](../src/Analysis/Evidence/Maintainability/README.md),
[`Analysis.Evidence.Security`](../src/Analysis/Evidence/Security/README.md),
[`Analysis.Evidence.Size`](../src/Analysis/Evidence/Size/README.md), and
[`Reporting.GraphProjection`](../src/Reporting/GraphProjection/README.md).

### Add a New Output Format

1. Create a formatter in `src/Reporting/Formatter/`
2. Implement `FormatterInterface`
3. **Done** — automatic registration via DI

### Add a New Config Option

1. Add a constant to `src/Analysis/Configuration/ConfigSchema.php` (e.g., `public const MY_OPTION = 'my.option'`)
2. Add an entry to `ConfigSchema::ENTRIES` (if YAML-configurable)
3. Add handling in the owning resolver or adapter; do not add a mixed runtime
   carrier to Configuration.

**Details** — in the `README.md` or `AGENTS.md` of the corresponding directory.
