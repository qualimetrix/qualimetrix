# Stage 03 — Architecture-only run

## Purpose

An architecture-only run pays for the whole metric pipeline today. Measured on a private
application:

| Run                                                          | Wall time | Peak RSS                                                 |
| ------------------------------------------------------------ | --------- | -------------------------------------------------------- |
| `check --only-rule=architecture.layer-violation --workers=0` | 13.2 s    | 238 MB; out of memory at the default `memory_limit=128M` |
| `graph:export` on the same files                             | 1.55 s    | about 100 MB                                             |

Views (stage 04), group cycles (05) and snapshots (07) all ride on this run, so it must be
cheap first.

## Facts the design rests on (verified in plan review)

- **No demand-driven collector selection.** Every `qmx.collector` service is injected
  into `CompositeCollector` (`CollectorCompilerPass.php:36`), and workers rebuild all of
  them (`WorkerBootstrap.php:134`). The container is compiled before rule enablement is
  known.
- **`CompositeCollector` accepts an empty collector list.** The dependency visitor is a
  separate participant (`CompositeCollector.php:76`). Aggregation, computed metrics and
  `SourceControlExtractor` (inline directives) always run.
- **Channel declarations do not reveal what a rule reads.** Code-smell rules read
  `codeSmell.*` entries from the metric repository (`AbstractCodeSmellRule.php:101,126`),
  and security rules read collector output (`HardcodedCredentialsRule.php:79,152`).
  Neither declares a judged metric. Deriving demand from judged-metric declarations
  would silently drop their findings.
- **The architecture class universe comes from the metric repository.**
  `RunPreparation.php:242,342` reads `MetricRepository::allLogicalClasses()`, which
  class-metric collectors fill. `ClassLikeDeclaration` facts carry the same universe
  independently.

Premise to measure before packages:
1. Build a throwaway prototype: empty collector list, aggregation skipped, on the same
   private application.
2. The target is less than twice `graph:export`'s time and memory.
3. If the prototype misses the target, find the remaining cost first (start with
   `SourceControlExtractor` and declaration metrics), then re-plan.

## Decisions

1. **The reduced run is fail-closed and owner-declared.** A run skips metric collection
   only when every enabled producer is in the closed set of producers that read nothing
   but declarations, dependencies and inline directives.
   - Each producer's owner declares the set in a new constant of its own:
     `ArchitectureChannels::GRAPH_ONLY_PRODUCERS`, and the circular-dependency
     equivalent next to its producer name. `Analysis\Run` unions them and holds no
     list of its own.
   - `ArchitectureChannels::PRODUCERS` keeps its single meaning: which producers need
     the prepared policy. It is not reused for this.
   - Any producer outside the set, including every future one, forces the full run.
   - A wrong entry is caught by decision 5's equivalence test, not by trust.
2. **Output needs are part of the demand.** The run also needs metrics when the
   selected output needs them: health, worst namespaces and classes, the `metrics`
   format, HTML.
   - Formatters declare `needsMetrics(): bool` on the formatter contract (a
     Reporting-owned change).
   - The package decides every formatter explicitly; there is no default.
3. **Where the switch lives.** Demand is a per-run value computed in `Analysis\Run`
   before collection. It flows in two places:
   - in the parent process, the file measurement composition takes the
     collector-participant filter per run, instead of the compiled `CompositeCollector`
     singleton deciding;
   - in workers, the value travels inside the worker request, and `WorkerBootstrap`
     builds the same reduced composition.

   The executor designs the exact seam inside `Analysis\Evidence\Measurement` and
   `Infrastructure\Parallel`. It reports the alternative it rejected (for example two
   compiled compositions) and why.
4. **The architecture class universe comes from declarations.** `RunPreparation` reads
   `ClassLikeDeclaration` facts for architecture preparation.
   - Before the switch, a test asserts on the whole Architecture fixture set that the
     declaration universe equals today's metric universe.
   - Differences found (anonymous classes, enums, traits) are listed and decided one by
     one.
5. **Equivalence is proved, not assumed.**
   - For every producer in the closed set, a full run and a reduced run on every
     Architecture and CircularDependency fixture give identical findings.
   - Workers 0 and 2 agree.
6. **Text states what was not collected.**
   - The summary prints "metrics not collected: only architecture rules were selected"
     instead of a health block of zeros.
   - JSON publishes `"metrics": null` with a reason. Use the abstention mechanism where
     it fits.
7. **The OOM at 128M is investigated.**
   - Compare against release 0.24 on the same application, with `--workers=0` and the
     default limit.
   - Regression → find the root cause and add a regression test at the cheapest level.
   - Otherwise → document the default-limit expectation in the performance docs.

## Contracts

- `CollectionDemand` (internal to `Analysis\Run`): `collectsMetrics(): bool`,
  `reason(): string`.
- Formatter contract: `needsMetrics(): bool`, Reporting-owned.
- A per-run collector-participant selection in the measurement composition. The name is
  the executor's choice; it is not a port.

## Cases

| Invocation                                                         | Run     | Expectation                                                                     |
| ------------------------------------------------------------------ | ------- | ------------------------------------------------------------------------------- |
| `--only-rule=architecture.*`                                       | reduced |                                                                                 |
| `--only-rule=architecture.layer-violation --format=summary`        | reduced | health replaced by the line                                                     |
| `--only-rule=architecture.circular-dependency`                     | reduced |                                                                                 |
| `--only-rule=code-smell.*`                                         | full    | must not lose findings                                                          |
| `--only-rule=security.*`                                           | full    | must not lose findings                                                          |
| default rules, no `--only-rule`                                    | full    | unchanged                                                                       |
| `--format=html` with architecture-only rules                       | full    |                                                                                 |
| baseline with metric-channel entries, architecture-only run        | reduced | those entries are `not-compared`, never stale (extend the existing test family) |
| inline `@qmx-ignore architecture.layer-violation` in a reduced run | reduced | still applies                                                                   |

## Test plan

- Unit: the `CollectionDemand` truth table over the cases.
- Integration: decision 5's equivalence suite, the universe equality test of decision 4,
  and the inline-suppression case.
- Performance, in review material and not in CI: corpus timings and RSS before and
  after, at `--workers=0` and the default worker count, with 128M and unlimited memory.
- Control cases: unchanged outcomes.

## Definition of done

- On the medium-size private application, the reduced run is under twice
  `graph:export`'s wall time and peak RSS, and fits in 128M.
- CHANGELOG `Changed`: architecture-only runs skip metric collection.
- Run and Measurement READMEs are updated.
- `composer check` is green, and its own time does not grow.

## Packages

| Package                              | Files                                                                                                                                                                                                                                                                                                    | Depends on           |
| ------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| 03-A measurement prototype           | none in repo (`mktemp -d` copy)                                                                                                                                                                                                                                                                          | —                    |
| 03-B universe from declarations      | `src/Analysis/Run/Preparation/RunPreparation.php`, tests                                                                                                                                                                                                                                                 | 03-A                 |
| 03-C demand and composition          | `src/Analysis/Run/{Collection,Preparation}/**` except the 03-B file, `src/Analysis/Evidence/Measurement/FileMeasurement/**`, `src/Infrastructure/Parallel/**`, DI collector pass, producer-set constants in `ArchitectureChannels` and `CircularDependencyPreparationInterface`, manifest entries, tests | 03-B                 |
| 03-D formatter needs and output line | `src/Reporting/Formatter/**`, tests                                                                                                                                                                                                                                                                      | 03-C contract agreed |
| 03-E OOM investigation               | none, or the regression test where the cause lives                                                                                                                                                                                                                                                       | 03-C                 |
