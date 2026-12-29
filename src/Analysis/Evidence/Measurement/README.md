# Measurement

## Subject and boundary

`Analysis\\Evidence\\Measurement` owns metric collection facts, exact
declaration metrics, logical-class and namespace projections, aggregation,
repository implementation, namespace attribution, and the worker-safe
collector contract.

It is the owner of the shared measurement lifecycle, not of pipeline sequencing
or capability-specific evidence. Run passes file facts through its collection
contracts; Measurement returns typed metric/repository data. CodeSmell,
Cohesion, Complexity, Coupling, Design, Maintainability, Security, and Size own
their collectors and rules, while depending on Measurement's public contracts
for collection and repository interchange.

## Structure

```text
Measurement/
├── Aggregation/        # aggregation phases and global collectors
├── Contract/           # named cross-owner metric and repository promises
│   ├── ClassKeyScope.php # declaration or logical-name class key scope
│   ├── TraitComposition/ # declaration evidence and ordered checks
│   │   ├── TraitCompositionOwner.php
│   │   ├── TraitCompositionSourceInterface.php
│   │   └── TraitCompositionCheckInterface.php
│   ├── MetricDefinitionCatalogInterface.php # measured definitions for composition
│   ├── PublicMetric.php # scalar key eligibility
│   └── FileNamespaceIndex.php # declared and lexical namespaces of each measured physical file
├── FileMeasurement/    # file collectors and derived metrics
│   └── DeclarationBindings.php # namespaces and local callable identities
├── Namespace_/         # project namespace attribution
├── Repository/
│   ├── InMemoryMetricRepository.php # routes the public repository contract
│   ├── ClassMetricScopeRegistry.php  # finite class-key scopes and independent merge
│   ├── AggregateMetricIndex.php     # project/file/namespace metrics and source info
│   ├── LogicalClassMetricIndex.php  # folded class metrics and spelling evidence
│   ├── MetricSubjectIndex.php       # exact declarations and callable metadata
│   └── NamespaceMetricIndex.php     # namespace attribution and spelling evidence
└── Visitor/             # AST visitor state and metadata
```

## Public contracts

`PublicMetric::accepts()` excludes scalar keys containing `:`. A producer
whose definition describes only structured entries sets `MetricDefinition::entryOnly`
so consumers can enumerate numeric definitions without sampling bags.
Read values from `MetricBag::all()` unchanged, including non-finite floats.
Structured entries have their own accessors.

For declaration-only collection, the registered Cohesion and RFC sources
each provide a fresh collector through `forComposition()`. Both checks
decode and verify their complete inputs before the first source refusal.
The returned operations run in `TraitCompositionOwner` order. Each owner
retains its own declaration lookup and method admission rules.

`FileNamespaceIndex::fromRepository()` associates physical files with every
namespace in their exact declarations and logical classes, deduplicated in
repository order. The first collector to register a declaration can differ
between modes (for example, an enum and a trait in separate blocks). Compare
membership across modes; Reporting sorts the combined names for publication.
Missing declarations or a missing repository produce an empty
list. `CompositeCollector` also records each file's lexical namespace statements
as structured file-bag entries, including a braced global block. The index
exposes those entries separately through `lexicalNamespacesOf()`; namespace
aggregation continues to read only `namespacesOf()`. Reporting combines both
views for file findings and uses the global fallback only when both are empty.

The `Contract/` namespace is the complete external surface. Important promises
include `MetricRepositoryInterface`, `MetricRepositoryFactoryInterface`,
`MetricCollectorInterface`, `FileMeasurementCollectorInterface`,
`MeasurementAggregationInterface`, `ProjectNamespaceResolverInterface`, and
`ProjectNamespaceSourceControlInterface`.

`SourceMeasuringCollectorInterface` is the narrow byte-handoff contract for
`LocCollector`. Run reads the private source snapshot and supplies the same
bytes to parsing, LOC and Inline extraction. `CompositeCollector` resets before
handoff and AST traversal; the general collector contract does not receive a
source API.

Consumers must not import repository indexes, visitor state, aggregation helpers,
or collector implementations.

`ProjectNamespaceResolver` takes optional explicit PSR-4 prefixes and performs
no constructor filesystem IO. Console binds the current analysed project's
`ComposerManifestFacts` through `ProjectNamespaceSourceControlInterface` before
collection. Accepted production and development PSR-4 records form the namespace
map independently of the run's `ProjectScopeState` and autoload-dev policy.
Binding another invocation resets the old map, including when the new manifest
has no accepted PSR-4 records. Worker reconstruction uses the captured prefixes;
it does not re-read a worker's current directory.

`Core\Symbol\SymbolLevel` is the project's one level vocabulary: the rule
layer, the finding, the channel declaration, the stored metric and this
capability's own `all()` query all name a level with it. `Core\Symbol\SymbolType`
stays a separate question — what kind of declaration this is, a fact about PHP —
and the two meet only in `Core\Symbol\SymbolLevelProjection::ofDeclaration()`,
which collapses `method` and `function` into `callable`. Do not re-derive that
collapse at a call site, and do not project a level back onto a declaration
kind: a consumer that needs the kind reads it off the symbol it was handed.
`all(SymbolLevel::Callable)` is the same enumeration as `allCallables()`, and a
test pins them equal.

**Why the vocabulary is not owned here.** This capability owns the *traversal*
of the aggregation tree — `all()`, the aggregators, the indexes — while the
vocabulary of steps is a coordinate of a symbol, and it belongs in `Core\Symbol`
next to `SymbolType`, `SymbolPath` and `MetricSubject`. What settles that
ownership is that no change to the level stays inside this
capability: the level is read by Finding, Policy/Inline, Reporting,
Infrastructure and twelve evidence capabilities, and `Finding::level()` does not
store it but computes it from the symbol. Reading the vocabulary is not owning
it — this capability and Finding both read it, neither declares it.

## Declaration numbering

A declaration's durable identity carries an ordinal — its rank among the
declarations of the same logical identity earlier in the same file — instead of
its byte position, so text edited above a declaration leaves its key alone. The
positions that rank is computed from are collected by one registrar per
traversal, `DeclarationRegistrarInterface`, created through
`DeclarationRegistrarFactory` and added to the traverser **before** every other
visitor. Producers never count: they receive the file's `FileDeclarationIndex`
through `DeclarationIndexAwareInterface` and ask it. The registrar walks the
whole file on its own before the shared traversal starts, because the parser
visits an anonymous class body before its constructor arguments: a rank asked
for while only the positions met so far are registered would give two
declarations of one key met out of source order the same number.

The factory is a required constructor dependency of `CompositeCollector`
precisely because the parallel worker assembles that constructor positionally: a
dependency that could be omitted would give workers that number files with no
registrar and no error. `CompositeCollector` owns an index per file for
ordinary collection. `DeclarationTraversal` creates a fresh index for every
file traversed to reconstruct the previous graph for Git movement analysis.

`VisitorMethodContext` coordinates traversal and declaration numbering:
`VisitorLexicalScope` knows where the traversal stands, `DeclarationNumbering`
turns that position into the key a declaration is grouped under, and
the scope's `FileEntrySubjectRegistry` holds the wire subjects minted along the way. Which
subject is *current* follows from the traversal and lives with the scope; what a
subject is made of moves with the wire grammar and lives with the registry.

A closure or arrow function is named by the scope under its nearest enclosing
frame — a callable or a class-like declaration — and counted inside that frame:
`App\A::rows::{closure#1}`, `App\A::rows::{closure#1}::{closure#1}`; outside
every frame, `App\{closure#N}` counts per namespace of the file. The composite name is the
callable's member, so its path stays function-shaped (`func:`) and it rolls up
into its namespace, never into a class. `DeclarationNumbering::callablePath()`
is the one rule every projection of a callable reads — numbering key, stored
declaration, wire subject and per-visitor metric-map key.

The position itself does not disappear; it stops being an identity.
`CallableWithMetrics` and `ClassWithMetrics` carry it as `startFilePos`, the
in-run key that joins what several producers said about one declaration, and
`FileProcessor` checks it: two records under one canonical key whose positions
differ are two declarations sharing a number, and that is a `LogicException`.

`MetricRepositoryInterface` retains exact declaration subjects and separately
projects logical classes and namespaces. A duplicate FQN declaration is an
exact fact; a logical-class projection is deliberately deduplicated before
namespace aggregation.

`Core\Symbol\ClassNameSpelling` supplies ASCII-only identity folding and the
byte-smallest canonical observed name. Consumers joining logical findings to
class or namespace measurements use that identity; exact source declaration
subjects retain their authored paths and ordinals.

Logical class and namespace projections use PHP's case-insensitive class-name
identity. Each index retains every observed spelling, chooses the byte-smallest
spelling as its canonical projection, and publishes groups with more than one
spelling through `MetricRepositoryInterface::mixedSpellings()`. Exact
`DeclarationPath` subjects are never rewritten or merged by that projection.
Repository merges carry the complete spelling observations from both inputs;
rebuilding the canonical indexes does not count their metric bags a second
time. Namespace aggregation therefore sees one namespace for case variants and
counts every distinct exact declaration once. Global function writes rekey
existing namespace bags when the canonical spelling changes; repository merges
choose the combined spelling before merging bags and preserve scalar precedence,
structured entries and source metadata.

The repository delegates each identity domain to one internal index. Exact
declarations and callable metadata stay in `MetricSubjectIndex`; folded class
identity and its spelling observations stay in `LogicalClassMetricIndex`;
project, file, and namespace aggregate bags stay in `AggregateMetricIndex`.
`NamespaceMetricIndex` remains the attribution view over those stored facts.
Logical class identity and graph-only metrics remain in the logical index. Both
declaration and logical-class indexes use `RepositoryMerge::store()` for the
same bag and source-metadata merge policy.
Logical callable fallback lookup is absent: declaration reads and scalar writes
require exact subjects. `addScalar(SymbolPath)` accepts aggregate paths only;
class, method and function paths refuse. `addSubjectScalar()` refuses a missing
exact declaration of every kind, and preserves an existing bag's other metrics,
structured entries and source identity.

Declaration values stay in the exact subject index. `allClassDeclarations()`
enumerates the value population; `allLogicalClasses()` enumerates graph names.
Logical `get()`/`has()` for classes or callables and `all(Class_)` refuse even
when a name has only one declaration. An exact class `getSubject()` overlays
its logical graph bag without copying those keys into declaration storage.

Enriching one of those subjects with a single computed value is
`addSubjectScalar()`, the declaration-addressed counterpart of `addScalar()`.
It exists so that a global collector writing one number per declaration does
not have to build a `MetricBag` to do it: that would make every such collector
a dependent of a class this repository already keeps on a point CBO threshold,
and the first one to try it turned the threshold red. Like
`addScalar()`, it enriches an existing subject. Exportable class keys require
owning definitions: `ClassKeyScope` distinguishes `Declaration` from
`LogicalName`, including the definition's published suffixes. Undeclared or
wrong-area scalar writes refuse, and repository merge preserves compatible
registries or refuses a scope conflict. Computed class values remain on their
exact declaration; a same-name declaration cannot overwrite them.

`MetricDefinitionCatalogInterface::all()` exposes the measured definitions to
Infrastructure composition and the published-key control. The aggregation
service implements that catalog. Infrastructure combines it with the computed
catalog when creating a fresh repository after invocation configuration.
Measurement does not depend on ComputedMetrics internals.

`MetricDefinition::publicationLevels()` describes direct base-key publication
separately from `publishedSuffixes()`. It contains `collectedAt` plus finite
`directPublicationLevels`; repeated levels refuse. Collection and aggregation
sample selection still use `collectedAt`. Generic File definitions from a
namespace provider acquire Namespace publication once; provider class
definitions retain their own levels. Class-area registration recognizes both
direct Class publication and class aggregation suffixes.

Callable registration and merge preserve one exact class aggregation owner.
Methods and property hooks belonging to named classes carry their exact owner
declaration; its logical name is derived rather than stored independently.
Construction checks callable kind, owner and anonymous-class context together.
Repository membership and contradictory producer joins retain their checks;
lexical context alone does not make an anonymous callable a member.

## Collection and worker reconstruction

`FileMeasurementCollectorInterface` supplies collectors and derived collectors.
Only `ParallelSafeCollectorInterface` implementations are reconstructed in a
parallel worker. Capability-specific collection values stay with their owning
capability: Cohesion supplies its typed `LcomCollectionConfiguration` through
its exact contract. `WorkerBootstrap` rebuilds the collector graph from
registered class names and receives that value before file processing,
preventing a worker from receiving a container service or state from a prior
run.

A large literal table costs collection time in proportion to its AST node
count: measured on a generated parser file, the time doubled with the node
count and was spread over the registered visitors, with no single one
dominating.

## Aggregation

`MeasurementAggregationService` owns initial aggregation, ordered global
collectors, and re-aggregation of global metric definitions. It consumes the
DependencyModel graph through `DependencyGraphInterface`; the graph itself and
its extraction internals remain DependencyModel-owned.

The aggregation completion log measures elapsed time with monotonic `hrtime`
readings and publishes seconds, independently of adjustments to the system date.

`NamespaceTree` holds the global namespace (the empty string) as an isolated
leaf, so `NamespaceToProjectAggregator` reads its bag like any other one's.
Code written entirely in the global namespace would otherwise publish no
project aggregate for a namespace-collected metric that declares one. The
project value of `coupling.distance-own` is not such a fold: `DistanceCollector`
publishes it.

The project fold admits **every** namespace carrying the key, parent as well as
leaf, and the absence of a value decides membership. That is sound only while
the folded key is an own-scope value: a subtree rollup would put a class under
`P\C` into `P\C`'s value and into `P`'s, and the fold cannot tell the two apart.
Declare a project aggregation on the own-scope key, never on the rollup —
`governance/MeasurementIdentity/NamespaceFoldCountsEachDeclarationOnceTest.php`
measures the difference rather than reading the name, by checking that a parent's
folded value does not move when a child gains a type nothing references.

`size.class-count` is the own namespace count at every namespace level;
`size.class-count.sum` remains the published subtree aggregate. The class-count
rule judges the own value, so a parent's finding is not caused solely by its
children's classes.

Namespace file contributions declare their population and use unpublished
`MetricName::NAMESPACE_FILE_CONTRIBUTION` metadata. Totals and file counts fold
once per own contribution; sums preserve integers and averages divide total by
files. A nonzero total with zero contributing files refuses before Sum, Count
or Average; a genuinely empty population still averages to zero. Sum-only structural definitions do not publish a file-count `.count`
suffix. `MetricDefinition::publishedSuffixes()` is the sole suffix authority,
including the count accompanying an average. Marked namespace contributions
refuse Max, Min and percentile strategies because totals/files cannot recover
their original samples.

> **Note:** Class-derived namespace aggregates sample physical declarations.
> A graph-only value of a logical name with several declarations appears in
> each declaration's view and contributes once for each. Graph algorithms keep
> their logical-name population; class counts and health coverage use the
> declaration population.

`NamespaceToProjectAggregator` also publishes
`size.symbol-declaring-namespace-count`: the number of namespaces that declare
at least one type, counted from the symbols rather than from the tree walk the
aggregate itself makes. It is the population a namespace-collected aggregate is
offered, and Health reads it as the coverage denominator. Counting it from the
walk would make the denominator shrink with the numerator and hide whatever the
walk missed.

The service receives the neutral Core profiler port through constructor
injection. The per-container Infrastructure `ProfileSession` provides disabled
no-op behaviour and deliberately does
not consult mutable global profiler state. The exact span order is initial
`aggregation`, `global`, and optional `aggregation.global`, with the completion
log between the first two spans.

Intentional contract readership is governed by exact CBO and ClassRank path
exclusions and an exact namespace-channel exclusion in `qmx.yaml`, `MetricBag`
among them in both. The internal `DataBag` keeps a finite ClassRank ceiling and
`VisitorMethodContext` a finite CBO ceiling, each as a directive at the class.
Signal exclusions do not remove the underlying metric facts from publication.

## Test ownership and Definition of Done

Owned tests live under `tests/Analysis/Evidence/Measurement/`. They cover
repository identity, file and derived collection, aggregation, namespace
attribution, and sequential/parallel worker equivalence.

- Collectors reset for each file; capability-owned configuration is resolved
  before each analysis run.
- Worker serialization contains only contracts and values, never services.
- Aggregation preserves exact declaration evidence and deterministic namespace
  and project projections.


## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../../docs/DECISIONS.md#module-boundaries).

## Measurement reach and baseline comparison

Measurement publishes Members/Run reach through its metric declarations.
Global producers declare `GlobalContextCollectorInterface::getMetricReach()`
for every key in `provides()`, including facts without aggregation definitions.
Executing after file collection does not itself imply Run reach: local evidence
can be calculated in that phase with Members reach. Graph-dependent producers
declare Run explicitly.
The semantic Cohesion composition producer declares Run for all seven outputs:
trait bodies may lie outside the selected class file. Raw declaration facts
remain Members. The uniform producer contract deliberately requires full-run
baseline coverage even for a class whose own traits happen to be co-selected;
Measurement does not classify individual class or metric names. A narrow run
can publish current values, but cannot apply a whole-run ceiling to those Run
outputs. This follows the declared evidence dependency, not the execution phase.
Baseline owns RunCoverage and the comparability decision over AnalysisCoverage;
this does not introduce a general invocation context or Run phase port. A
nonfinite member makes the entire magnitude group unavailable for comparison
and capture; diagnostic findings and total/missing counts remain available.
Incomplete evidence establishes neither acceptance nor staleness.

The catalog declares Measurement's `size.symbol-method-count`,
`size.symbol-class-count` and `size.symbol-declaring-namespace-count` beside
their writers; declarations are not limited to direct collectors. Class
population counters use physical declarations. Complexity owns WMC, including
zero for a named class-like declaration without methods. Callable-to-class
aggregation groups by the exact declared owner rather than combining all
methods sharing a logical class name.

`MetricRepositoryFactoryInterface::create(array $definitions = [])` constructs a
fresh empty store governed by finite metric definitions. The private default
factory performs native construction inside Measurement. Infrastructure
composition adds its current measured/computed catalogs and delegates through
this promise; class scalars with no declared scope remain refused.
