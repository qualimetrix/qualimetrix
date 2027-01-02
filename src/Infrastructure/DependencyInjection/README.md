# Infrastructure DependencyInjection

This is the Symfony composition root. Before referencing a project type outside
DI, check the owner direction in `default` and the `services` layer in `wiring`
in `qmx.architecture.yaml`. Add a reviewed target to `services.exposes` with
`class(FQN)`, even for a public type, if it is missing. Keep private services
out of the `api` exports.

The list applies across DI. Review the configurator, operation and string
service IDs separately: QMX checks observed dependencies. Keep the two
`computed-di` prohibitions even if `wiring` admits either target:
`ChannelDeclarationCompilerPass` must not depend on `ComputedMetricRule`, and
`OutputConfigurator` must not depend on `ComputedMetricFormulaValidator`.
See [module boundaries](../../../docs/DECISIONS.md#module-boundaries).

## Registering components

Follow [Extending the system](../../../docs/ARCHITECTURE.md#extending-the-system).
Use Symfony autoconfiguration, autowiring and compiler passes for collectors,
formatters and stages. Keep abstract types, interfaces, visitors and helper
objects out of service scans.

- **Collectors:** implement `MetricCollectorInterface`, `DerivedCollectorInterface`
  or `GlobalContextCollectorInterface` within the owning capability.
  Extend only that capability's exact collector and rule roots.
- **Adding a new formatter:** implement `FormatterInterface` in
  `src/Reporting/Formatter/*Formatter.php` for automatic registration.
  Check `MachineReadableFormats` classification.
- **Stages:** implement `ConfigurationStageInterface` under
  `src/Analysis/Configuration/Pipeline/Stage/`.
- **YAML keys:** add a `ConfigSchema` constant and `ENTRIES` row (source
  path, result key, root type). Use the constant in consumers and handle
  the value in its owning resolver or adapter. Keep cross-owner runtime
  fields out of Configuration.
- **Rules:** name each concrete rule file `*Rule.php`; discovery and the
  registration drift check both filter by this suffix. Keep the rule and
  its `RuleOptionsInterface` implementation in the owning capability.
  Implement the executable rule contract or extend `AbstractRule`. Register
  rules lazily without autowiring in the owning configurator. Keep executable
  construction and registries internal to Finding and Infrastructure.
  Cross-owner class-string consumers may use only `RuleDefinitionInterface`
  metadata for the options class; never expose instances or factories.

## Subject composition

`RuntimePolicyConfigurator` binds `console.exhaustion-cleanup` to the
invocation's `OutOfMemoryHint`. Parallel workers and snapshot workspaces
share this callback. `SnapshotCaptureConfigurator` injects the callback into
`SnapshotAnalysis`. Each registration returns its own release handle.

`ProjectManifest/ProjectManifestConfigurator` composes the analysed Composer
snapshot behind both exact public contracts. CodeSmell, Cohesion, Complexity,
Coupling, Design, Maintainability, Security, Size, CircularDependency, Duplication
and ComputedMetrics, Architecture and Baseline each own their composition in a direct subject directory.
`Configurator/` retains the composition contract and process defaults. Run,
Configuration, Measurement, Finding, DependencyModel, Parsing, Reporting,
Parallel and RuleCatalog own their concrete registrations; the product factory
calls them explicitly and never scans sibling configurators.
`Cohesion/CohesionConfigurator` owns the LCOM resolver, store and tagged collectors.
`Reporting/OutputConfigurator` composes formatters, report enrichment, finding
projection and output-format configuration. `Baseline/BaselineConfigurator`
registers baseline persistence and policy services; `BaselineCommandsConfigurator`
composes its measured run and five lifecycle commands.

`Console/` composes each delivery operation under its own subject: `RunSetup/RunSetupConfigurator`
resolves input and capability state, `RuntimePolicy/RuntimePolicyConfigurator` binds process
limits, logging and target lifetime, and `Check/CheckConfigurator` binds selection and
report publication. `Hook/HookConfigurator`, `Directives/DirectivesConfigurator`
and `RuleListing/RuleListingConfigurator` own their respective command bindings.

`Run/DiscoveryConfigurator` registers project scope coverage, the filesystem roster and generated-file filter;
`Run/AnalysisConfigurator` composes collection and the analysis pipeline.
`Console/Snapshot/SnapshotCaptureConfigurator` aliases observed analysis to this same
pipeline and binds the private Console adapter, installation observer and
Snapshot assembler. Invocation state is created at the call site.
`RunSetupConfigurator` invokes `SnapshotConfigurator` for history, batch and export.
`SnapshotQueryConfigurator` registers diff, metric, graph and view questions.
`SnapshotBatchCommand` creates its answer buffer per invocation.
These public services share `SnapshotSession` through the lazy product loader.
`CurrentSnapshot` receives live discovery, installation and the assignment
codec. `ArchitectureConfigurator` binds `AssignmentRecordsInterface` to the
view owner's `AssignmentStream`; fixed reads need no configured policy.
`CheckConfigurator` wires `AutomaticSnapshot` into `check`.

`Reporting/OutputConfigurator` supplies `DependencyGraphProjectionInterface`
to `SnapshotExportCommand` for DOT. Snapshot builds the JSON evidence and
Console encodes it. Query objects operate on the selected observation and
require no separate traversal or analysis service in the container.

`Inline/InlineConfigurator` owns source extraction and directive policy state.
`ContainerFactory` names every configurator, registers the synthetic Console
diagnostic trio and installs the instances held by one `ConsoleDiagnostics`.
Run preparation and observed scope reasons are services; their immutable result
records are values constructed by the operation, never container services.

`Registration/EvidenceRegistration` creates a fresh loader and fresh collector
and lazy rule prototypes for CodeSmell, Cohesion, Complexity, Coupling, Maintainability, Security
and Size. Coupling and Maintainability pass their ordered exact collector roots
to its registration method; the other configurators keep their own
`registerClasses()` calls. LCOM tagged collections and Coupling aliases remain
explicit in their respective configurators. Prototypes and loaders are not
cached or registered as services.

`ComputedMetricsConfigurator` registers configuration and evaluation separately.
Its metadata catalog and health-summary registrations are separate operations.
Its metadata catalog and health-summary registrations are separate operations.
Its expression and evaluator aliases retain their explicit shared implementation
bindings; configuration and Health consume those same expression services.

## Invocation source bindings

`ComposerManifestReaderInterface` and `ManifestSnapshotControlInterface` alias
one Infrastructure Composer reader. `Application` resolves its snapshot from
the lazy product container at product execution, after working-directory
selection and before the first read; each root caches success,
absence and failure for that invocation. The next invocation clears them.
Measurement's namespace resolver is likewise composed under both its read port
and `ProjectNamespaceSourceControlInterface`. Console's
`ProjectSourceConfigurator` binds current facts and the analysed install anchor
before collection. No configuration field transports a feature's runtime state.

`DependencyModelConfigurator` delegates installed facts to
`Composer/InstalledDeclarationsConfigurator` before registering the ordinary
graph builder. This binds DependencyModel's `ExternalClassSpellingInterface`
to `Composer/Declaration/InstalledExternalClassSpelling`.
It uses the same `DeclaredSupertypeReader` as Architecture's external facts
binding. Placement and directory listings share the captured install anchor;
`pointAt()` refreshes that snapshot. Ordinary reads can parse again.
During a movement comparison, `ComparedInstall` shares exact placements and
unmasked answers across the two graph builders. `movement.previous_supertypes`
creates a non-shared reader on demand. Ending the comparison releases that
reader, its parser, the source mask and the table of external facts.
Only `movement.previous_graph_builder` uses `movement.previous_spelling`.
`DesignConfigurator` anchors their shared map through `Declaration/DeclaredParentReader`.

`ArchitectureConfigurator` binds preparation and `hasDeclaredLayers()` to the
same policy instance. `LayerPolicyPreparationInterface` also owns the warning
query and schedule operations. Run checks exact channel publication before
requesting a warning. Console displays observed assignment evidence independently
of rule enablement.

## Compiler passes that write into named services

`ChannelCatalog/` owns channel declarations, judged-metric validation and file scope.
`RuleCatalog/` owns rule metadata and materialization,
producer Options, configuration validators and threshold-validator composition.
`CompilerPass/` retains collection, file-set, formatting, configuration-stage and
composition-integrity passes. `Parallel/ParallelCollectorClassesCompilerPass` transports the collector and rule
rosters into worker composition, consuming both tag vocabularies without making
the two compiler-pass subjects depend on each other. The product factory registers these explicitly in
their existing order; the consumer-registration witnesses scan these three exact
roots. No future sibling is enrolled implicitly.

A pass that writes into a service it names by id implements
`CompilerPass/ConsumerBoundPassInterface` and lists those ids in
`consumerServiceIds()`, from the same constants it reads. On its own such a
pass skips its step when a named service is absent, which keeps it usable on a
partial fixture container. The product container registers
`ConsumerRegistrationCompilerPass` ahead of them: it reads every registered
consumer-bound pass off the container's own pass configuration and refuses the
build, naming the service and each pass, when one of those ids is not
registered. A renamed service or a mistyped id therefore stops the build
instead of producing a container with a step silently missing.
`ConsumerRegistrationTest` removes each declared service from the real,
uncompiled container (`ContainerFactory::configure()`) and requires that
refusal.

`CompilerPass/TagPopulationFloorCompilerPass` checks the product's explicit
`ContainerFactory::REQUIRED_TAG_POPULATIONS` after interface tagging and before
consumer registration checks. Rules, configuration validators, file collectors,
derived collectors, global collectors, LCOM-configurable collectors, file-set
inspection participants, formatters and configuration stages each require at
least one service. The refusal names the empty tag and its required minimum.
Tags outside that table have no implicit floor; a partial fixture container
running an individual pass does not inherit the product table.

`EvidenceRegistration::ruleOptions` resolves the producer-specific service
reference through `RuleOptionsCompilerPass::optionsServiceIdForRule`. Coupling
injects it into each namespace limit validator. Architecture wraps the same
reference in a deferred lookup for layer evidence.
The validator tag supplies the unmatched channel to both execution and the
static channel registry. The framework namespace audit remains a rule.

`RuleCompilerPass` and `RuleRegistryCompilerPass` order executable producers by
lexicographic `NAME` before publishing materialization and metadata catalogs.
This defines execution order and keeps catalog order stable across registration
permutations and physical moves. Classless producer declarations retain their
separate registration order after the executable producers.

`RuleOptionsCompilerPass` refuses a tagged definition with no class, a class
that is not an executable rule, invalid Options metadata and an unresolved
class-typed constructor collaborator. Optional constructor defaults cannot hide
a missing product registration. Producer validation uses the rule-shape map:
a diagnostic channel's inherited remediation minutes do not make it a rule
that a configuration validator may borrow.
