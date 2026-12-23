# Infrastructure — CLI, DI, Parser and Caching

## Overview

Infrastructure contains external adapters and entry points:
- **Console**: CLI application on Symfony Console with progress reporting
- **DependencyInjection**: Unified Symfony DI container with lazy services
- **Ast**: PHP parser implementation with factory
- **Cache**: AST caching ([details](Cache/README.md))
- **Composer**: safe readers for the analysed project's install and external DIT ancestry
- **Git**: Git integration for analyzing staged/changed files ([details](Git/README.md))
- **Logging**: PSR-3 logging ([details](Logging/README.md))
- **Parallel**: Parallel processing strategies
- **Profiler**: Span-based performance profiler ([details](Profiler/README.md))

## Internal Dependency Layers

Infrastructure sub-packages are `infrastructure-*` owner layers, generated from the internal
manifest into `qmx.architecture.yaml` (imported by the project's `qmx.yaml`), to prevent
circular dependencies (see
[ADR 0014](../../docs/adr/0014-deptrac-retirement.md)):

- **Leaf** (no Infrastructure siblings): Cache, Logging, Profiler, Rule, Git, Composer
- **Mid** (depends on specific siblings): Ast -> Cache, Parallel -> Ast + Cache
- **Hub** (wide dependencies): Console -> Git, Rule, Cache, Logging, Profiler; DI -> all

## Structure

```
Infrastructure/
├── Ast/
│   ├── DocumentedTypeSyntaxFactory.php
│   └── Docblock/               # PHPDoc syntax and lexical name resolution
├── Cache/
│   ├── Contract/
│   └── Root/
├── Composer/
│   ├── Comparison/            # ComparedInstall, PreviousSupertypes, SourceMask
│   ├── Contract/
│   └── Declaration/           # Installed spelling and ancestry
│       └── Observation/       # Declaration attempts, journal, read evidence and reference access
├── Console/
│   ├── Application/
│   ├── BaselineCommand/
│   ├── CacheLifecycle/
│   ├── Check/
│   ├── CheckReport/
│   ├── CheckScope/
│   │   └── Movement/MovementDemand.php  # published Git event channels for declared views
│   ├── Command/
│   ├── Directives/
│   ├── GraphExport/          # DOT input and selector binding
│   ├── Hook/
│   ├── Invocation/
│   ├── Profile/
│   ├── Progress/
│   ├── Refusal/
│   ├── RuleListing/
│   ├── RunSetup/
│   ├── RunTarget/
│   ├── RuntimePolicy/
│   ├── Snapshot/             # Automatic, History, Query and Export
│   └── Terminal/
├── DependencyInjection/
│   ├── CircularDependency/
│   ├── CodeSmell/
│   ├── Cohesion/
│   ├── CompilerPass/
│   ├── Complexity/
│   ├── ComputedMetrics/
│   ├── Configurator/
│   ├── ContainerFactory.php
│   ├── Coupling/
│   ├── Design/
│   ├── Duplication/
│   ├── Maintainability/
│   ├── MeasurementRepositoryFactory.php
│   ├── ProjectManifest/
│   ├── Registration/
│   ├── RuleCatalog/
│   ├── Security/
│   └── Size/
├── Git/
│   └── ChangeListing/
├── Logging/
│   └── Contract/
├── Parallel/
│   ├── Bootstrap/           # worker assembly and process-local state
│   ├── Configuration/
│   ├── Contract/
│   ├── Runtime/
│   └── Strategy/
├── Profiler/
│   ├── Contract/
│   └── Export/
└── Rule/
    └── Contract/
```

---

## Dependency Injection

### Architecture

```
ContainerFactory.create()
        |
   Unified container with:
   - Lazy Rules (created on first use)
   - owner-local runtime stores and sessions
   - Finding RuleConfigurationInterface read by rule construction
   - CacheFactory for lazy cache creation
        |
   CheckCommand receives all dependencies via constructor
        |
   In execute():
   1. Configuration resolution -> ConfigurationDocument
   2. RuntimeConfigurator resets owner-local state
   3. named owner resolvers compute and replace their values
   4. AnalysisPipeline analyzes RunConfiguration; lazy rules read Finding state
```

### ContainerFactory (Decomposed)

Creates a unified Symfony DI ContainerBuilder without parameters. Delegates configuration to specialized configurators implementing `ContainerConfiguratorInterface`:

- `CoreServicesConfigurator` — core services (logger, profiler, etc.)
- `ConfigurationConfigurator` — Analysis.Configuration pipeline and ordered document source seam
- `DependencyModelConfigurator` — graph/traversal contracts and extraction registration
- `ComputedMetricsConfigurator` — private root/Health implementation tree, capability-owned rule, and four public contract aliases
- `MeasurementConfigurator` — repository, aggregation, and worker reconstruction
- `ParserConfigurator` — AST parser and caching, including the non-shared uncached parser for previous Git sources
- `CollectorConfigurator` — collector compiler-pass and parallel-class composition; it does not scan capability implementations
- `RuleConfigurator` — rule registries, channels, selector, and compiler passes; it does not scan capability implementations
- `CodeSmellConfigurator`, `CohesionConfigurator`, `ComplexityConfigurator`,
  `DesignConfigurator`, `MaintainabilityConfigurator`, `SecurityConfigurator`,
  and `SizeConfigurator` — exact owned collector roots plus lazy, non-autowired
  rule roots
- `CohesionConfigurator` also registers the LCOM configuration resolver and
  store, with the tagged LCOM-configurable collectors
- `CouplingConfigurator` — the same exact collector/rule registration for
  Coupling, plus internal `CouplingAnalysis` state and the public
  `CouplingConfiguratorInterface` alias
- `ArchitectureConfigurator` — declared-layer policy contracts and rules, including the independent group-cycle producer. The shared evidence collector resolves each producer's options for the current run.
- `CircularDependencyConfigurator` — SCC evidence preparation and rule
- `DuplicationConfigurator` — internal Duplication detector/provider wiring and capability-owned rule registration; the detector is autoconfigured as a Run-owned FileSet participant
- `DiscoveryConfigurator` — project scope coverage, filesystem roster and generated-file filtering
- `AnalysisConfigurator` — Run pipeline, measurement demand, collection and strategy selection
- `Run/Movement/MovementConfigurator` — comparison service and batch-local previous declaration traversal
- `OutputConfigurator` — formatters, GraphProjection, and exact composition for Reporting finding projection, Inline annotation suppression, and the Git query adapter

`Registration/EvidenceRegistration` supplies fresh loader and collector/rule
prototypes to Cohesion, Complexity, Coupling, Maintainability and Size. Each
configurator retains its literal exact resource roots and special bindings.

**Method:**
- `create(): ContainerBuilder` — runs all configurators and returns a compiled container

**Runtime configuration:**
Configuration is resolved after container creation to `ConfigurationDocument`.
`RuntimeConfigurator` resets Cache, Parallel, Finding, Cohesion LCOM, profiling,
and — through `ProgressConfigurator` — the progress reporter together with the
error stream's section list, before any resolver runs. Run, Finding, Cache, Parallel,
Reporting, and Console each resolve their own immutable values; stores are
replaced only after all resolution succeeds. This prevents a failed or prior run
from leaking values into the next one. There is no transitional provider and no
generic collector-runtime store: Cohesion owns the only collector-specific
configuration projection.

Rule selector validation runs before any store has accepted a value, so it asks
Infrastructure Rule's snapshot factory for a channel universe built over the
candidate computed-metric definitions rather than reading the committed one.
Console and Finding receive that universe through their own narrow contracts.

**Tags:**
- `qmx.collector` — metric collectors
- `qmx.global_collector` — global context collectors
- analysis rules — composed as Finding's private executable set
- `qmx.formatter` — output formatters
- `qmx.configuration_stage` — configuration pipeline stages
- `qmx.analysis.run.file_set_inspection_participant` — Run-owned whole-file-set participants

### Lazy Services

Executable rules are lazy services and are created on first use in
Finding's `RuleExecution`. Options are immutable values built during preflight
for every producer, not lazy services or raw CLI readers.

### CompilerPass

**CollectorCompilerPass:**
- Collects services with tag `qmx.collector`
- Injects into `CompositeCollector`

**GlobalCollectorCompilerPass:**
- Collects services with tag `qmx.global_collector`
- Injects into `GlobalCollectorRunner`

`FindingConfigurator` registers the private document-forms implementation and
its `RuleOptionDocumentFormsInterface` alias. CLI input adapters and validators
receive that contract through autowiring; inline compiler wiring and worker
bootstrap supply the same interpretation. `OutputConfigurator` composes one
`ChannelFileScope` from declared capability channels and supplies it to Reporting.
It also wires the held `BaselineDocumentReader` separately from semantic loading.
`BaselineGenerateCommand` refuses an incomplete group-cycle measurement with
exit 4 before replacing any destination, including when `--force` is present.

**RuleOptionsCompilerPass:**
- Prepares producer-specific options for Finding's private executable rules
- Keeps configured options independent when implementations share an immutable options value

The service identity contains both producer name and Options class. Rules may
share an immutable Options implementation, but their configured instances must
remain independent because configuration is keyed by producer rule name.

**RuleCompilerPass:**
- Composes Finding's private executable-rule set
- Adapters, including `RulesCommand`, consume `RuleExecutionInterface` metadata views
- `RulesCommand` asks `RuleOptionSurface` what each rule accepts at each depth,
  so the listing and the option refusal answer from one declaration; it
  additionally reads `RuleChannelRegistryInterface` and
  `ChannelDeclarationRegistryInterface` to print, under each producer, the
  catalog metrics its channels declare they judge — the rule ID and the metric
  key are separate names, and the listing is where the pair is readable

**RuleRegistryCompilerPass:**
- Collects `RuleDefinitionInterface` class strings for CLI option discovery
- Maintains the metadata boundary without exposing executable rule instances

**ChannelDeclarationCompilerPass:**
- Accepts aggregate sites only beside their producer's primary project
  magnitude. Their channel names must be distinct from all producers.
  Remediation is charged once to the aggregate; its sites add zero minutes.
- Builds Finding's channel-declaration registry in one walk over the container's
  definitions, rules and configuration validators interleaved in registration order
- Directive-name suggestions order candidates by edit distance, then channel code;
  registration and producer order do not decide their published text
- Preserves producer-to-channel topology and adds configured computed channels at run
  time for channel-aware `--only-rule` / `--disable-rule` selection
- Rejects a channel declared by more than one producer, a validator that names a
  producer no rule answers to or declares no channels at all, and a tagged service
  whose definition names no class
- `ChangeEventCostGuard` checks zero remediation cost against the complete producer and validator channel set.
- Delegates single-source reach and judged-metric declaration checks to
  `JudgedMetricDeclarationGuard`, which is the only class on this side that reads the
  metric catalog: a declared judged key must exist in `MetricName` (an aggregate
  spelling counts) and only a `magnitude` producer may name one at all. Run-evidence reach
  and a judged metric cannot be declared together
- **The one place a channel becomes a configuration error.** It applies
  `ChannelDeclaration::asConfigurationError()` to everything a validator declares and
  to nothing else, registering it under the validator's producer rule name so
  selection, exclusion, description, docs page and remediation minutes all resolve as
  before. `ConfigurationErrorClassificationTopologyTest` counts the call sites

**ConfigurationValidatorCompilerPass:**
- Collects services tagged `qmx.configuration_validator` and hands them to
  `RuleExecution`, which runs each in its producer rule's slot
- Refuses a tagged service whose definition names no class, rather than skipping it:
  a dropped validator would neither run nor declare, and no second reader would notice
- Fills `ConfigurationValidatorRegistry` with their class strings — the second witness
  to "which producers are validators", read only by `ChannelUniverseCoverageTest`, so
  that the check does not read the same universe production reads

**FormatterCompilerPass:**
- Collects services with tag `qmx.formatter`
- Registers in `FormatterRegistry`

**ConfigurationStageCompilerPass:**
- Collects services with tag `qmx.configuration_stage`
- Injects into `ConfigurationPipeline` in priority order

**ParallelCollectorClassesCompilerPass:**

`FileProcessingTaskFactory` selects the two registered composition sources
for declaration runs. The probe and every task carry the same `WorkerComposition`,
including its collection mode. The processor cache distinguishes modes even
when the registered source classes coincide.
- Collects base-collector, derived-collector, and rule class names
- Supplies the exact class lists used to reconstruct parallel workers

**FileSetInspectionParticipantCompilerPass:**
- Collects `FileSetInspectionParticipantInterface` implementations
- Fails the container build on duplicate participant ids
- Injects a deterministic participant list into Run's FileSet composite

**ThresholdValidatorMapCompilerPass:**
- Builds the rule-name-to-threshold-validator map from registered rule classes
- Injects it into `ThresholdOverrideExtractor` without instantiating rules

Each compiler pass has a dedicated unit test. Most live in
`tests/Infrastructure/DependencyInjection/Unit/CompilerPass/`, named after the pass; the channel-declaration pass
is tested with its subject in `tests/Analysis/Finding/Unit/`, and threshold
validator wiring by
`tests/Analysis/Policy/Inline/Integration/ThresholdValidatorWiringTest.php`.
The count is deliberately not repeated here — the previous wording said eleven
while `src/Infrastructure/DependencyInjection/CompilerPass/` held thirteen, and
named a directory that had not existed since the tests moved.

---

## PHP Parser

### PhpFileParser

Implementation of `FileParserInterface` via nikic/php-parser.

**Behavior:**
- Creates Parser via `ParserFactory::createForNewestSupportedVersion()`
- Throws `ParseException` on errors

### CachedFileParser (Decorator)

Decorator for `FileParserInterface`.

**Dependencies:**
- `FileParserInterface $inner`
- `CacheInterface $cache`
- `CacheKeyGenerator $keyGenerator`

**Algorithm of `parseContent()`:**
1. Receive caller-owned bytes and the original absolute file identity.
2. Generate the key from those bytes with `generateForContent()`.
3. Cache hit -> return from cache.
4. Cache miss -> parse those bytes via `$inner`, preserving file identity for diagnostics, and save.

Source IO belongs to Run's private `SourceReader`. Parser/cache adapters neither
reopen source nor infer cwd. Generated-header inspection and Duplication retain
separate reads. See [Run](../Analysis/Run/README.md).

### FileParserFactory

Factory with runtime configuration awareness.

**Dependencies:**
- `PhpFileParser $parser`
- `CacheFactory $cacheFactory`
- `CacheKeyGenerator $keyGenerator`
- `CacheConfigurationStoreInterface $configurationStore`

**Methods:**
- `create(): FileParserInterface` — returns a `CachedFileParser` that checks cache configuration per parse.
- `previousSource(): FileParserInterface` — creates an uncached parser for a historical batch. Run reports failures through the comparison status.

---

## Entry Point

### bin/qmx

**Algorithm:**
1. Finding autoloader
2. Creating the product application with `ProductCommandLoader`
3. Resolving the requested command name before loading its service
4. Building the shared container lazily and running the selected command

**Runtime configuration:**
- CLI options are parsed in `CheckCommand::execute()`
- A retired suppression flag (`--exclude-path`, `--exclude-namespace`) is
  refused in `CheckCommand::run()`, out of the binding failure Symfony raises
  for it — the flag is undeclared, so a retired token never reaches
  `execute()`, and only a token the parser itself could not bind is read as one
  (a *path* named `--exclude-path` is not). The refusal text is
  `Analysis\Configuration\RetiredSuppressionOptions`, shared with the
  config-file doors, and exits 3 like them. `snapshot:export --format=dot`
  accepts `--exclude-namespace` as a graph filter.
- `RuntimeConfigurator` resolves the ordered document through exact owner
  resolvers, resets/replaces their local state, then passes RunConfiguration to
  the analysis pipeline
- `Console/Snapshot/SnapshotSession` selects one observation for graph, view
  and export commands. Live reads run full configuration preflight. Fixed
  reads and comparison validate stored evidence without a live analysis.
  `GraphExportInput` supplies DOT options. JSON exports use Snapshot's public
  occurrence and assignment data.
- Lazy rules are created with correct options

---

## Detailed Documentation

- [Cache/README.md](Cache/README.md) — AST caching and project snapshot storage
- [Git/README.md](Git/README.md) — Git Integration
- [Logging/README.md](Logging/README.md) — PSR-3 Logging
- [Console/README.md](Console/README.md) — CLI Commands and Options
- [Profiler/README.md](Profiler/README.md) — Span-based Profiler

---

## Composer declaration observations

`Console/Snapshot/SnapshotAnalysis` opens an optional installation session
after manifest reset and before configuration resolution. Close the invocation
even on preflight failure. `RunSetup/Observation/ObservedConfiguration` checks the same
input, reset, configured run and effective namespace suppression. It admits
CLI spellings in order before retaining each one. It computes the literal
namespace flag using the ordinary projection's decoded CLI selectors
when the invocation requests projection confirmation.
Git reports are excluded. `CaptureInvocation`
returns a standalone refusal before analysis or a final result paired with
an observation or refusal. Only the standalone case allows a caller to run
ordinary analysis after closing the session. The integration test exercises
that fallback. A configured full `check` enables observation unless the
caller selects paths, a Git report, a baseline or `--no-snapshot`.
`snapshot:create` uses the observed path explicitly. `snapshot:show` selects
the current configured scope and checks discovery and the
[Composer installation](Composer/README.md). With an ID it reads only the
recorded evidence through Cache, without opening a new analysis or resolving
project configuration.

`ComposerManifestReader` must have completed a project read before the map
searches for roots. A cached absence counts. `InstallSession::matchesProject()`
compares the measured object to the active reader's canonical snapshot by
identity, without opening the manifest again. Locator probes, isolated reads
and previous invocations cannot supply it.

`Composer/Observation` records install metadata, placement and exact answers.
`MetadataPresence` distinguishes locator hits, missing files and reads.
`MetadataPath` compares presence, length and digest across ordinary, isolated
and hash-only observations of the same path. A locator hit still requires a
read or sentinel. A missing file differs from an empty file. Contradictions
prevent reuse while allowing historical observation. The index and first
digest share the evidence allowance; the distinct metadata allowance charges
only increases in the maximum length at each path. Future reuse must still
check an absence that had no subsequent probe.
Sealing checks installed package metadata and the generated classmap at
each resolved vendor directory even when no placement question was asked.
Exact-case lookup may enumerate every ancestor directory on a cold path.
`InstallObservation` declines to attach when `open_basedir` is set.
Access to the project alone does not establish access to its ancestors.
If PHP tightens the restriction later, extra placement and sentinel checks
decline silently and passive probes cannot establish reusable evidence.
Ordinary Composer diagnostics still belong to the live reader.
Each enumerated name, each root prefix tested during cold placement and
each parent constructed to prove absence consumes installation allowance.
This includes intermediate PSR-4 suffixes, physical path segments and
sentinel names constructed before checking for prior observations.
Extra reads use isolated lookup state and separate diagnostics. A missing
answer prevents capture; incomplete physical proof prevents reuse. Metadata
checks cannot detect every concurrent filesystem replacement. Hash-only
checks stream in 64 KiB chunks. The distinct metadata byte allowance applies
whether the ordinary reader needed the file or sealing requested it. Only
additional parser inputs use the per-file parser cap and memory headroom.
If PHP warns when interpreting `memory_limit`, the additional read refuses
without repeating the startup warning. Known input limits take precedence.
`InstallSession::limitExceeded()` retains the reason across seal and abort.
`ManifestAdmission` bounds additional projections before the project decoder
builds accepted mappings and issue lists. It separately charges the combined
PSR-4 map, including when a root's decoded sections were already cached.
`ClassmapExpansion` uses the current reader's inputs for each section.
It preserves unmatched paths and refuses additional glob expansion.
Additional declaration reads use a separate parser so the shared reader
does not retain tokens from an observation after the read ends.
Cold declaration search folds the request once and charges each named
candidate it compares, including the conditional search after a miss.
Relationship extraction charges the written spelling before resolution
as well as the resolved spelling, even when repeated aliases collapse.

The Composer root groups the manifest, root selection and autoload map used
by both ordinary and isolated placement. Classmap and PSR-4 precedence depend
on the same ordered project roots and vendor resolution. Keep those readers
together. `GeneratedClassmap`, `ClassmapEntries` and `ClassmapPath` share
the placement inputs and ordered first-readable-path rule. The visitor charges
each array item, including unusable keys, before accumulating entries.
Declaration parsing and observation have separate state and lifetimes in
`Declaration/` and `Observation/`. Declaration reads use the standard name
visitor without indexing calls to functions, which cannot affect class facts.

`DeclaredSupertypeReader::declarationAttempts()` lends a single-use
`DeclarationAttempts` controller for the current reader. Only the reader can
record actual reads through its private `DeclarationObservation` slot.
The observation group has its own lifecycle because an analysis may retry
after reading external facts. Keep the protocol together while it serves
one reader. Control and reference access use weak links. The caller must
keep the reader alive and use it exclusively throughout preparation.
An occupied interval or active lookup is a lifecycle error even with a
zero budget. Before activation, verify reader identity across the controller,
installed spelling and Architecture as required by ADR 0161.
Ordinary calls still resolve and parse every placement. `DeclarationJournal`
records configuration questions and `DeclarationRead` results in order, preserving
the exact request, typed answer, private resolved path and digest and length of
the bytes received. The result also records whether the map was configured at
the start, even without a configuration question. A missing placement has no
path. A failed open has no digest. Empty bytes can also come from a directory;
the digest alone proves neither a regular file nor a complete read.

Finish once or discard on abort. A changed map anchor, any intervening Movement
comparison, conflicting answers or bytes, reentry, exceptions and overflow
invalidate the interval. `DeclarationAttempts::finish()` returns null for an invalid or
absent interval. An interval started during Movement is invalid from the outset.
The standalone journal limits event count. Installation sessions also charge
variable evidence and additional work as described in the
[Snapshot limits](../Analysis/Snapshot/README.md#detached-observation).
An interval cannot establish freshness on its own.

After the last ordinary consumer, `referenceSource()` lends a `ReferenceDeclarations`
source for the current interval. It reuses the first consistent answer to each
exact request, including misses. A standalone journal sends a cold request
through the ordinary reader. An installation session uses an isolated map
that inherits existing answers and keeps new lookups out of live caches.
Cached directory listings can hide later additions, so retire this anchor
after the reference calculation and verify placement independently for freshness.

`referenceDemands` records configuration answers and exact names in request
order. `events` records ordinary questions and reads, including cold reads made
for the reference. The two lists have no shared timeline or caller attribution.
Both count against one limit: a cold type request costs two entries, plus one
if the consumer first asks whether the install is configured. A stale, invalid
or over-budget source throws `DeclarationObservationUnavailable`. Bindings can
retain this source without retaining the journal or reaching a later interval.

## Definition of Done

### Core Infrastructure
- `bin/qmx check src/` works
- Unified DI container assembles all dependencies
- Lazy Rules are created with correct runtime options
- FileParserFactory returns the correct implementation
- All CLI options work (including aliases --cyclomatic-warning, --cyclomatic-error)
- Exit codes are correct
- Snapshot commands share the observed analysis pipeline and keep fixed reads
  independent of live PHP sources, project configuration and installed dependencies.
- No ServiceLocator (all dependencies via constructor)


## Atomic typed rule configuration

Infrastructure supplies one immutable channel universe over the candidate
computed-metric definitions, shared by document/selection/option preparation.
Every producer's options are built, even when inactive, before collection. The
completed `FindingConfiguration` carries document, options, enablement, universe
and diagnostics; runtime stores receive it only after all preflight succeeds.
A failed invocation cannot leave part of a candidate configuration committed.
Rules remain lazy executable services. Their Options are already immutable
prepared values, not lazy raw readers. No generic contribution adapter or second
constructor-reflected option catalogue participates in runtime execution.

## Report publication

`CheckReport/ReportAssembler` forwards the normal analysis absence summary to
`ReportBuilder`. For successful check with resolved format exactly `json` and
stdout destination, `Terminal/ReportPublication/ReportPublication` writes the complete raw
document at NORMAL and QUIET verbosity, preserving literal markup. SILENT emits
no bytes. Configuration-selected JSON follows the same route. File destinations
retain judged full publication, and other formats retain their ordinary output
behavior. Formula failures retain the effective-source refusal and exit 3.

Formatters return Reporting's `FormattedReport` (`body`, `escapedStrings`) and
state `PublicationKind`. `CheckReport/ReportFormatter` applies the invocation's prose mode
or preserves a structured body, and reports a positive repair count on the
single ErrorStream. Internal terminal failures use `ConsoleExitCode::InternalError`
(exit 5); typed input/environment refusals remain 3. Generated hooks distinguish
measured findings at 1/2 from refusal/incomplete/internal outcomes at 3/4/5.

## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.

Measurement repository composition resolves the measured and computed definition
catalogs for every fresh store after invocation configuration. Class key scopes
are assembled here; Measurement itself does not import ComputedMetrics. The
container's direct repository service uses the same factory.
