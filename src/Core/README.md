# Core — Contracts and Primitives

## Overview

Core contains neutral primitives with no natural capability owner. It imports
nothing from the project outside `Core`. PHP-parser types are confined to
`Core/Ast/`; `Version.php` uses `Composer\InstalledVersions` from the declared
`composer-runtime-api` platform package.

No control holds Core to that list. The generated `qmx.architecture.yaml` lets every owner
reach its `external` layer, and
`governance/DeclaredDependencies/ShippedCodeReachesOnlyDeclaredPackagesTest`
checks only that shipped code reaches declared packages, wherever it sits. A new
external import in Core is a review decision, and this paragraph is its record.

> **Note.** Layer primitives, allow-list types, capture grammar, registry, and
> declared-layer policy now belong to
> [`Analysis\\Policy\\Architecture`](../Analysis/Policy/Architecture/README.md).

`Ast/NameResolution` is the neutral wrapper around PHP-Parser's name resolver.
It preserves original nodes (`replaceNodes=false`) and uses a collecting error
handler by default, so collection keeps its established best-effort behaviour.
Readers that publish declaration metadata may pass PHP-Parser's throwing error
handler and turn an ambiguous or duplicate import into an explicit unreadable
answer. Both modes use the same resolver; no consumer implements PHP name
grammar itself. Declaration readers use `resolveNames()` alone. The full
`resolve()` pass also records an unqualified call of a function the file
declares at the top level of its namespace as resolved to that function, as an
import would: PHP declares such a function before the file runs.

`Ast/OwnClass`, `Ast/OwnCallable` and `Ast/CallablePair` answer, for the class
code is written in, which expressions denote it and which of its methods a
callable value names. This is language semantics with no subject owner: Cohesion
and unused-private detection ask the same question through this one recogniser.
`Ast/OwnObjectVariables` answers which variables of a function hold another
object of that class (a parameter typed `self`, a local bound once to `$this` or
`new self`, and such a variable a nested function captures by value), reading
variable scopes through `Ast/VariableScope`. Each owner keeps its own policy on
top: unused-private counts a callable text only as a call argument and a dynamic
method name as no use; Cohesion counts a call on another object as a reference
that keeps a helper, never as an edge, and keeps every helper on a dynamic name.

Trait-composition values are published under `Symbol/TraitComposition/Contract`.
The executable composition service and its recursive scope and method pool stay
beside that contract, depending on its immutable facts and result. Contract
values never import the algorithm.

## Structure

```
Core/
├── Ast/
│   ├── CallTargetName.php  # The function or member a call names as PHP resolves it (aliases, `namespace\`, string callees)
│   ├── CallablePair.php  # The owner and method of a callable array or `new ReflectionMethod(...)`, bound by key or parameter name
│   ├── CaptureInvocation.php  # Whether a call runs its target where written, and with what arguments
│   ├── ClassNameCall.php  # Whether a value is what `get_class()` or `get_called_class()` returns for a given class
│   ├── CaptureMarking.php  # Marks which captures (`f(...)`, `f(?)`) the pipe or an immediate call runs at once, in any branch
│   ├── ConditionalValue.php  # The expressions a ternary, `?:`, `??`, `match`, `=` or `clone` may evaluate to
│   ├── FileParserInterface.php  # AST parsing contract
│   ├── NameResolution.php  # Name resolution before collection, including calls of functions the file declares
│   ├── OwnCallable.php  # The own method a callable array, `ReflectionMethod` or callable text names
│   ├── OwnClass.php  # Whether an expression denotes the class it is written in: name, object or class-name value
│   ├── OwnObjectVariables.php  # The variables of a function that hold an object of the class it is written in
│   ├── ParseException.php  # Parse error value
│   ├── ResolvedName.php  # Resolved declaration-name query
│   ├── SuperglobalRead.php  # Finite direct superglobal read shapes
│   └── VariableScope/
│       ├── LocalScope.php  # The nodes that run in a body's own variable scope, without nested closure, arrow function, function or class bodies
│       └── VariableRebinding.php  # Whether code writes to or binds a local variable in its own scope
├── Environment/
│   └── EnvironmentFailureInterface.php  # Neutral delivery/storage failure marker
├── FileTarget/
│   ├── PrivateGroup/
│   │   ├── CreatedDirectoryOwnership.php
│   │   ├── NativeNssEnumerator.php
│   │   ├── NativePrivateGroupMembership.php
│   │   ├── NssPrivateGroupRoster.php
│   │   ├── NssSourceSelection.php
│   │   ├── PrivateGroupMembership.php
│   │   └── ProcessOwner.php
│   ├── Publication/
│   │   ├── CheckedWrite.php
│   │   ├── FileReplacement.php
│   │   ├── HeldLock.php
│   │   ├── HeldTarget.php
│   │   ├── LockFile.php
│   │   ├── NewName.php
│   │   ├── PreparedTarget.php
│   │   ├── ReplacementDestination.php
│   │   ├── StagedReplacement.php
│   │   └── TargetClaim.php
│   ├── Resolution/
│   │   ├── DirectoryFacts.php
│   │   ├── EntryControl.php
│   │   ├── EntryFacts.php
│   │   ├── PathAbsenceProof.php
│   │   ├── PathExposure.php
│   │   ├── PathInspection.php
│   │   ├── PathWalk.php
│   │   ├── ResolvedTarget.php
│   │   └── TargetPath.php
│   ├── FileIdentity.php
│   ├── FileTargetFailure.php
│   ├── FileTargetFailureKind.php
│   ├── NativeCall.php
│   ├── ReservedBinding.php
│   ├── SiblingCreation.php
│   ├── SiblingIdentity.php
│   ├── TargetKind.php
│   └── TemporarySibling.php
├── Observation/
│   └── WorseDirection.php  # Enum: higher-is-worse / lower-is-worse + the comparison operators
├── Path/
│   ├── AbsolutePath.php  # Absolute file path value object
│   ├── PathFactory.php  # Boundary factory creating absolute/relative paths
│   └── RelativePath.php  # Relative file path value object
├── Pattern/
│   ├── CompiledSelector.php  # Shared separator-bound PCRE execution
│   ├── NamespaceMatcher.php  # Ordered matching for bound namespace selectors
│   ├── NamespacePattern.php  # Namespace-bound exact/subtree/regex selector
│   ├── PathMatcher.php  # Ordered matching for bound path selectors
│   ├── PathPattern.php  # Path-bound exact/subtree/regex selector
│   ├── PatternMatch.php  # The authored selector definition that fired
│   ├── SelectorDefinition.php  # Authored exact/subtree/regex selector and budgets
│   ├── SelectorKind.php  # Explicit open-universe selector grammar
│   └── SelectorMatchFailure.php  # Controlled PCRE resource failure
├── Profiler/
│   └── Contract/
│       └── ProfilerInterface.php  # Neutral instrumentation vocabulary
├── Graph/       # Directed graph algorithms over opaque string IDs
│   ├── StronglyConnectedComponents.php  # Iterative Tarjan, including reachable singletons
│   └── ShortestCycle.php  # Shortest nontrivial cycle through a vertex, deterministic ties
├── SourceText/  # SourceBytes: UTF-8 publication and reversible byte representation
│   └── SourceBytes.php
├── Symbol/
│   ├── TraitComposition/
│   │   ├── Contract/
│   │   │   ├── TraitCompositionFailure.php  # Invalid source composition bound to its declaration
│   │   │   ├── TraitCompositionResult.php  # Imported method sources and unread trait names
│   │   │   ├── TraitDefinitionFacts.php  # Raw own trait methods and nested use facts
│   │   │   ├── TraitMethodSource.php  # Original method identity and effective modifiers
│   │   │   └── TraitUseFacts.php  # Resolved direct traits, aliases and precedences
│   │   ├── TraitComposition.php  # Neutral effective imported PHP method composition
│   │   ├── TraitCompositionScope.php  # Internal recursive raw-fact reads and cycles
│   │   └── TraitMethodPool.php  # Internal direct candidates and adaptations
│   ├── CallableKind.php  # PHP callable declaration kind enum
│   ├── ClassNameSpelling.php
│   ├── ClassType.php
│   ├── DeclarationKey.php  # What the file index groups positions by
│   ├── DeclarationOrdinal.php  # Assigned rank of one declaration in its file
│   ├── DeclarationPath.php  # Durable source declaration identity
│   ├── FileDeclarationIndex.php  # Sole owner of declaration numbering per file
│   ├── LogicalClassPath.php  # Validated class-level logical identity
│   ├── MetricSubject.php  # Declaration, class, or aggregate metric subject
│   ├── MetricSubjectCodec.php  # Scalar wire codec for metric subjects
│   ├── MixedSpelling.php
│   ├── PhpBuiltinClassHierarchy.php  # Parent, interfaces and attributes of each registered
│   ├── PhpBuiltinClassRegistry.php  # Single source of truth for PHP built-in classes,
│   ├── SymbolInfo.php
│   ├── SymbolLevel.php  # The project's one level vocabulary
│   ├── SymbolLevelProjection.php  # The one projection of declaration kind onto level
│   ├── SymbolPath.php  # Stable symbol identifier
│   └── SymbolType.php
├── Time/
│   ├── ClockInterface.php  # "What time is it?" contract
│   └── SystemClock.php  # Wall-clock reading of ClockInterface
├── ProductIdentity.php  # Documentation addresses (site, llms.txt, a page's published URL) and the pointer text every output channel reads
└── Version.php  # Package version at runtime
```

---

## Metric Contracts

### BaseCollectorInterface

Common base interface for all collector types. Defines the shared contract: `getName()`, `provides()`, `getMetricDefinitions()`. Extended by `MetricCollectorInterface`, `DerivedCollectorInterface`, and `GlobalContextCollectorInterface`.

**Methods:**
- `getName(): string` — unique collector name
- `provides(): array<string>` — list of provided metric names
- `getMetricDefinitions(): array<MetricDefinition>` — metric definitions with aggregation strategies

### MetricCollectorInterface

Extends `BaseCollectorInterface`. A metric collector gathers a specific group of metrics from AST.

**Methods:**
- `getName(): string` — unique collector name
- `provides(): array<string>` — list of collected metrics (for dependency resolution)
- `getMetricDefinitions(): array<MetricDefinition>` — metric descriptions and aggregation strategies
- `getVisitor(): NodeVisitorAbstract` — visitor for AST traversal
- `collect(SplFileInfo $file, array $ast): MetricBag` — metric collection after traversal
- `reset(): void` — reset visitor state between files

**DI Tags:** `qmx.collector`

### DerivedCollectorInterface

Extends `BaseCollectorInterface`. Collector that derives metrics from other collectors' results. Executed **after** all regular collectors complete, in a separate phase. Calculates composite metrics from base metrics (e.g., Maintainability Index from Halstead Volume, CCN, and LOC).

**Methods:**
- `getName(): string` — unique collector name
- `requires(): array<string>` — names of required collectors
- `provides(): array<string>` — list of provided metric names
- `getMetricDefinitions(): array<MetricDefinition>` — metric definitions
- `calculate(MetricBag $sourceBag): MetricBag` — calculate derived metrics from source metrics

**DI Tags:** `qmx.derived_collector`

### GlobalContextCollectorInterface

Extends `BaseCollectorInterface`. Collector that computes metrics from global context (cross-file knowledge). Unlike `MetricCollectorInterface` which operates on individual files via AST, this operates on already-collected metrics and the dependency graph. Used for coupling, distance, and other cross-file metrics.

**Methods:**
- `getName(): string` — unique collector name
- `requires(): array<string>` — required metric names; drives topological sorting, and a name no collector provides is rejected when the aggregation service is built
- `provides(): array<string>` — list of provided metric names
- `getMetricDefinitions(): array<MetricDefinition>` — metric definitions
- `calculate(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): void` — compute and store metrics

**DI Tags:** `qmx.global_collector`

### ParallelSafeCollectorInterface

Marker interface for collectors that can be safely instantiated in parallel workers. Parallel workers cannot use DI — collectors are instantiated via `new $className()`. Only collectors implementing this interface will be used in parallel mode; others fall back to sequential execution.

**Requirements for implementing classes:**
- Must have no required constructor parameters
- Must not depend on external services
- All state must be self-contained and resettable via `reset()`

### CallableMetricsProviderInterface

Optional interface for collectors that provide callable-level metrics.

Allows Analyzer to extract detailed metrics without knowledge of specific collector types.
This ensures proper layer separation: Analysis depends on Core abstractions, not on Metrics implementations.

**Methods:**
- `getCallablesWithMetrics(RelativePath $file): list<CallableWithMetrics>` — returns declaration-scoped callable metrics after AST traversal. Each payload carries its exact `DeclarationPath`, `CallableKind`, anonymous syntax metadata where applicable, lexical class context, and nullable class aggregation owner.

**Usage:** Implemented by collectors that gather callable-level metrics (e.g., CyclomaticComplexityCollector).

### ClassMetricsProviderInterface

Optional interface for collectors that provide class-level metrics.

Analogous to `CallableMetricsProviderInterface` but for class-level data. Allows extracting class metrics without knowing concrete collector types.

**Methods:**
- `getClassesWithMetrics(RelativePath $file): list<ClassWithMetrics>` — returns class metrics after AST traversal

**Usage:** Implemented by collectors that gather class-level metrics (e.g., TccLccCollector, [`RfcCollector`](../Analysis/Evidence/Coupling/Rfc/RfcCollector.php)).

### NamespaceMetricProviderInterface

Optional interface for collectors that can attribute file-collected metrics to
individual namespace source blocks. `NamespaceWithMetrics` carries the namespace,
source line, and contribution bag through sequential and parallel collection.

### CallableWithMetrics

Value Object — one concrete callable declaration with collected metrics.

**Fields:**
- `declarationPath: DeclarationPath` — exact source declaration identity: logical symbol, file, and assigned ordinal
- `startFilePos: int` — the position this declaration was collected at; an in-run join key, never part of a stored identity
- `kind: CallableKind` — method, function, property hook, or anonymous callable
- `anonymousSyntax: ?string` — `closure` or `arrow` for anonymous callables
- `lexicalClassContext: ?DeclarationPath` — enclosing class declaration where applicable
- `classAggregationOwner: ?DeclarationPath` — one exact named-class owner for method/property-hook class roll-up; derive its logical name from `owner->logical`. Anonymous contexts have no aggregation owner even when lexical context exists. Construction checks kind, ownership and anonymous-class context together.
- `metrics: MetricBag` — collected metrics

### ClassWithMetrics

Value Object — one concrete class declaration with its collected metrics.

**Fields:**
- `declarationPath: DeclarationPath` — exact source declaration identity: logical symbol, file, and assigned ordinal
- `startFilePos: int` — the position this declaration was collected at; an in-run join key, never part of a stored identity
- `line: int` — line number, presentation only
- `metrics: MetricBag` — collected metrics
- `subject: MetricSubject` — the declaration subject derived from `declarationPath`

### MetricBag

Value Object — metric container for a single entity (file/class/method).

**Methods:**
- `with(string $name, int|float $value): self` — returns new MetricBag with the metric set (immutable)
- `fromArray(array $metrics): self` — static factory method
- `get(string $name): int|float|null`
- `has(string $name): bool`
- `all(): array<string, int|float>`
- `merge(self $other): self` — merge metrics (for parallelization)
- `withPrefix(string $prefix): self` — adds prefix to metric names

**Serializable:** Yes (for inter-process transfer)

### MetricRepositoryInterface

Access to collected metrics for rules. Aggregate APIs remain `SymbolPath`-based;
typed APIs preserve declaration and logical-class identity without collapsing them.

**Methods:**
- `get(SymbolPath $symbol): MetricBag` / `has(SymbolPath $symbol): bool` — aggregate lookup; class, method and function paths refuse, even with one declaration
- `all(SymbolLevel $level): iterable<SymbolInfo>` — aggregation-level iteration except `Class_`, which refuses; `Callable` is the same enumeration as `allCallables()`
- `getSubject(MetricSubject $subject): MetricBag` / `hasSubject(...)` — typed lookup
- `addSubject(...)` and `addCallable(CallableWithMetrics $callable)` — typed writes
- `allDeclarations()`, `allCallables()`, `allClassDeclarations()` — exact declaration iteration
- `allLogicalClasses()` — the separate logical graph-name population

All symbol levels (Callable, Class, File, Namespace, Project) return `MetricBag`.
Aggregated metrics use naming convention: `{metric}.{strategy}` (e.g., `complexity.ccn.sum`, `size.loc.avg`).

**SymbolType (Enum):**
```php
enum SymbolType: string {
    case Method;     // all methods
    case Function_;  // all functions
    case Class_;     // all classes
    case File;       // all files
    case Namespace_; // all namespaces
    case Project;    // project-level (aggregated from all namespaces)
}
```

**Usage examples:**
```php
// Exact callable metrics (raw; duplicate logical declarations stay distinct)
foreach ($repository->allCallables() as $callableInfo) {
    $subject = $callableInfo->subject
        ?? throw new LogicException('Callable metrics require an exact declaration subject');
    $ccn = $repository->getSubject($subject)->get('complexity.ccn'); // int|null
}

// Namespace metrics (aggregated)
$nsMetrics = $repository->get(SymbolPath::forNamespace('App\Service'));
$avgCcn = $nsMetrics->get('complexity.ccn.avg'); // float
$totalLoc = $nsMetrics->get('size.loc.sum'); // int
$classCount = $nsMetrics->get('size.class-count.sum'); // int

```

**Advantages of a unified API:**
- Single `MetricBag` type for all levels — simpler to work with
- Naming convention `{metric}.{strategy}` — clear which aggregation was applied
- SymbolPath is already used for findings — reuse

### AggregationStrategy (Enum)

Defines how metrics are aggregated when transitioning to a higher level.

| Value          | Description             |
| -------------- | ----------------------- |
| `Sum`          | Sum of values           |
| `Average`      | Arithmetic mean         |
| `Max`          | Maximum                 |
| `Min`          | Minimum                 |
| `Count`        | Number of elements      |
| `Percentile95` | 95th percentile (`p95`) |

### MetricDefinition

Value Object — describes a metric and its aggregation strategies.

**Fields:**
- `name: string` — base name (`complexity.ccn`, `size.loc`, `size.class-count`)
- `collectedAt: SymbolLevel` — collection level
- `aggregations: array<string, list<AggregationStrategy>>` — strategies by level
- `classKeyScope: ?ClassKeyScope` — declared class area, declaration or logical name
- `namespaceFileContribution: bool` — namespace totals with a file population, not arbitrary class samples

**Methods:**
- `aggregatedName(AggregationStrategy $strategy): string` — `{name}.{strategy}`
- `getStrategiesForLevel(SymbolLevel $level): list<AggregationStrategy>`
- `hasAggregationsForLevel(SymbolLevel $level): bool`
- `publishedSuffixes(SymbolLevel $level): list<string>` — declared publication, including the count accompanying an average

**Example:**
```php
new MetricDefinition(
    name: 'complexity.ccn',
    collectedAt: SymbolLevel::Callable,
    aggregations: [
        'class' => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max],
        'namespace' => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max],
        'project' => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max],
    ],
);
```

### Metric Aggregation Model

Metrics are aggregated **upward** through the symbol hierarchy: Callable → Class → Namespace → Project.
Each level aggregates only from its **direct children** (flat aggregation):

- **Class** metrics = aggregated from its callables (e.g., `complexity.ccn.sum` = sum of all callable CCN values)
- **Namespace** metrics = aggregated from callables/classes directly in the namespace (not from nested namespaces). For callable-collected metrics (CCN, Cognitive, NPath, MI), `.max`/`.avg`/`.p95` reflect per-callable values.
- **Project** metrics = aggregated from all namespaces

This means namespace metrics describe the namespace **as an organizational unit**, not its entire subtree.
For example, `App\Payment` with `ccn.avg = 4` reflects only callables in classes directly in `App\Payment`,
not callables in `App\Payment\Gateway` or other sub-namespaces.

**Hierarchical (subtree) aggregation** — recursive roll-up across nested namespaces — is not part of the
core metric system. It is a presentation concern, computed on the client side (e.g., JS in the HTML report)
for drill-down navigation and "worst sub-namespaces" views.

**Rationale:** Rules and findings target specific symbols. A finding on `App\Payment` means that
namespace itself has a problem. Hierarchical roll-up would mask issues (averaging hides bad sub-namespaces)
and produce non-actionable findings (e.g., "namespace too large" when it is properly decomposed).

---

## Finding Contracts

Finding owns rule vocabulary, executable rules, finding values, filtering, and
inline control values. Its public class-string metadata boundary is
`Analysis\Finding\Contract\Rule\RuleDefinitionInterface`, which provides only
`getOptionsClass(): class-string<RuleOptionsInterface>`. The extended
`RuleInterface` is the internal executable contract; it does not publish an
instance API, factory, registration mechanism, or optional reflection metadata.

### RuleOptionsInterface

Base options interface for all rules.

**Methods:**
- `fromResolved(ResolvedRuleOptionValues $config): self` — construct from judged resolved values (static)
- `acceptedOptionKeys(): RuleOptionKeySet` — the option keys this class answers for (static)
- `isEnabled(): bool` — whether the rule is enabled
- `getSeverity(int|float $value): ?Severity` — severity for a metric value (null if acceptable)

### HierarchicalRuleOptionsInterface

Extends `RuleOptionsInterface` with level-specific capabilities.

**Methods:**
- `forLevel(SymbolLevel $level): LevelOptionsInterface` — options for a specific level
- `isLevelEnabled(SymbolLevel $level): bool` — whether a specific level is enabled
- `getSupportedLevels(): list<SymbolLevel>` — all supported levels
- `levelOptionsClasses(): array<string, class-string<LevelOptionsInterface>>` — the level options class behind each slot, keyed by the slot name the user writes (static). Declared rather than derived: nothing makes a constructor parameter's name and its type agree

### LevelOptionsInterface

Options for a specific level of a hierarchical rule.

**Methods:**
- `fromResolved(ResolvedRuleOptionValues $config): self` — construct level options from judged resolved values (static)
- `acceptedOptionKeys(): RuleOptionKeySet` — the option keys this slot answers for (static)
- `isEnabled(): bool` — whether this level is enabled
- `getSeverity(int|float $value): ?Severity` — severity for the given metric value

### ThresholdAwareOptionsInterface

Interface for options that support `@qmx-threshold` overrides. Implemented by options with warning/error thresholds. Options without thresholds (boolean rules) do not implement this.

Note that whether a rule *supports* an override is no longer read off this interface. Support is **declared** by the rule itself, as a `SUPPORTS_THRESHOLD_OVERRIDE` constant, so the answer is available without inspecting the options class and can drive both the "did you mean" hint and the `annotation.unsupported-threshold` diagnostic. This interface remains the mechanism by which a supported override is applied.

**Methods:**
- `withOverride(int|float|null $warning, int|float|null $error): static` — returns a copy with overridden thresholds (null keeps original)

### RuleOptionKeySet

Finding owns the declaration returned by `acceptedOptionKeys()`. Each rule or
level states its admitted keys and value forms before an Options instance
exists; constructor reflection is not another schema. `RuleOptionSurface`
combines the owner declaration with framework keys and declared level slots.

A key has exactly one of four states:

- **accepted** — writable with its declared value form and printed as allowed;
- **accepted and validated by the class** — writable with a declared coarse
  ingress form; the owning Options class judges its detailed semantics;
- **answered by the class** — recognized so its owner can give the declared
  refusal rather than a guessed unknown-key message;
- **unknown** — not admitted by this owner at this depth.

The same declaration carries threshold bands, shorthand spreading, override
axes and retired-option hints. `RulesSection` uses it for each authored layer;
`fromResolved` constructs options from the resulting values and judges effective
bands with their real contributing writers. Declared snake, camel and kebab
spellings denote one key; other case variants refuse. Diagnostics retain the
authored spelling and position when available instead of guessing them from a
normalized runtime array. These contracts remain Finding-owned, not Core types.

### NameSelector

A user-authored selector over the rule / channel name space. Exactly two forms;
nothing is inferred from the number of dot-separated segments.

**Forms:**
- `X` — equality. `architecture.coverage-gap` addresses that name and nothing else;
  it does **not** swallow `architecture.coverage-gap.source`
- `X.*` — strict descendants of `X`; `X` itself is not included. A directive
  meaning both is written twice

Anything else is not a selector and `tryParse()` answers `null` for it — in
particular a bare prefix (`coupling`), a lone `*`, and anything carrying `:`,
which addresses a level beside a name and is `ChannelLevelSelector`'s business.
Text that is not a selector matches nothing.

**Methods:**
- `tryParse(string $raw): ?self` — the two accepted forms, or `null`
- `matches(string $subject): bool`
- `anyMatch(array $rawSelectors, string $subject): bool`
- `name(): string` — the `X` half
- `selectsDescendantsOnly(): bool` — whether this is the `X.*` form

There is no second, channel-specific grammar. A channel is one name, so every
surface that addresses one reads `ChannelLevelSelector` — `NameSelector` plus an
optional level — and the name half of it is this type: the three inline
suppression directives, the `suppress_namespace_channels` keys, and rule selection
(`only_rules` / `disabled_rules` / `--only-rule` / `--disable-rule`), which also
matches a producer name. `@qmx-threshold` addresses a rule rather than a channel,
takes no level (ADR 0024, section 2), and reads this grammar for rule names.

### ChannelLevelSelector

A channel selector optionally narrowed to one level of the aggregation tree:
`channel`, `channel.*`, `channel:level`, `channel.*:level`. The level used to be
a segment of the channel's own name; it is a coordinate beside the name now, and
this type is the whole grammar for writing the pair.

The separator is `:` rather than another dot because a dot separates the segments
of a name, so any dotted spelling of a level is one a producer could also have
chosen for a channel. The level half is closed by `SymbolLevel` — `callable`,
`class`, `file`, `namespace`, `project` — and nothing else, so a mistyped level
is refused rather than quietly addressing nothing.

**Methods:**
- `tryParse(string $raw): ?self` / `carriesLevelSeparator(string $raw): bool` /
  `levelHalf(string $raw): ?SymbolLevel` / `channelHalf(string $raw): string`
- `channel(): NameSelector` / `level(): ?SymbolLevel`
- `matches(string $code, ?SymbolLevel $level): bool` — a selector carrying no
  level addresses every level of the channels it names

Whether a written pair *can* exist — whether the addressed channel declares that
level — is a different question, and `ChannelLevelAddressing` is the one place it
is answered. Both families of directive ask it: the configuration and CLI seam
(`RuleNameJudge`) turns its answer into a
refusal that ends the run, and the inline seam (`DirectiveAddressability`) turns
it into `annotation.unresolved-directive`, which is a configuration error and
ends the run too. Neither decides on its own, so the two cannot answer one
mistake two ways.

The retired `ruleName#violationCode` spelling is refused rather than left to
parse into a name nothing carries: `FindingChannel::isRetiredPairSpelling()` and
`FindingChannel::retiredPairAdvice()` are what each of those surfaces uses to say
what to write instead.

### RuleSelector

The single selection policy used by rule execution, expensive prerequisite phases, and CLI
selector validation. It distinguishes a registered **producer rule** from the full
`FindingChannel` values that producer emits; their names need not share a prefix.

A selector (`X` or `X.*`) can address the producer name or a channel's own name.
`--only-rule=coupling.cbo` therefore selects every channel produced by that rule,
while `--only-rule=health.complexity` selects one producer of the computed-metric
family — and still runs the one class that hosts all seven of them, because six
of those producers have no analysis of their own to run.

`RuleChannelRegistryInterface::channelsProducedBy()` — one view of the channel universe — supplies the producer relationship.
Its Infrastructure implementation combines compiler-collected static declarations with
the run-time computed metric definitions. `InMemoryRuleChannelRegistry` provides the
same explicit contract where a composition root already owns the complete declaration map.

### RuleFamily

Located in `Analysis\Finding\Contract\Rule`, not Core. The family a producer
belongs to — the first dot-separated segment of its name, and the heading
`qmx rules` prints it under. A dotless name is its own family, which is how the
open computed-metric producer (`computed`) is registered.

It replaced a `RuleCategory` enum each rule declared beside its name. The two
never disagreed on any registered producer, so the declaration carried no fact
the name did not already hold; deriving it keeps that agreement true by
construction. The derivation happens once — `RuleMetadata::$family`, read by
`qmx rules` for both the heading and the `--group` filter — and a producer whose
name yields no family is refused when the container is built, rather than listed
under an empty heading.

A family is a **label, not an address**, in one exact sense: it decides nothing
about findings. No inline directive resolves against it, no rule selector
matches it, no channel exclusion consults it, and the set of findings a run
reports does not depend on it. Group addressing is written `complexity.*` and is
parsed by `NameSelector`, which reads a whole name rather than a first segment.
That is the difference from the retired group *matcher*, whose derived
membership decided what a directive applied to; behavioural exemptions such as
"always let architecture findings through a `suppress_paths`/`suppress_namespaces`
filter" are declared per channel instead, see `ChannelFileScope` below.

One consumer does read it, and only to display: `qmx rules --group=<family>`
narrows the listing, comparing against the same derived value the group heading
is printed from — one reading, so the filter and the headings cannot name
different sets. The match is exact and case-sensitive, and a family no producer
has lists nothing and exits 0.

---

## Symbol Contracts

### SymbolPath

Stable symbol identifier for baseline. Does not depend on line number. Located in `Core\Symbol` namespace.

**Fields:**
- `namespace: ?string` — `App\Service`; `(project)` for the project aggregate
- `type: ?string` — `UserService` (class/interface/trait/enum)
- `member: ?string` — `calculateTotal` (method/function)

The project aggregate is typed by construction, not by its namespace string:
only `forProject()` yields `SymbolType::Project`. `(project)` is what it shows
in the namespace field, a form no PHP namespace can take; a namespace a file
declares or a user names is never read as the project, whatever it is called.

**Methods:**
- `toCanonical(): string` — canonical format for baseline

**Factory methods:**
- `forMethod(namespace, class, method): self`
- `forClass(namespace, class): self`
- `forNamespace(namespace): self` — use empty string for global PHP namespace
- `forProject(): self` — project-level (aggregated from all namespaces); canonical `project:`
- `forFile(path): self`
- `forGlobalFunction(namespace, function): self`

**Canonical examples:**
- `App\Service\UserService::calculateTotal` — method
- `App\Service\UserService` — class
- `file:src/Service/UserService.php` — file
- `App\Service` — namespace
- `::globalFunction` — global function

### SymbolLevel (Enum)

Hierarchy level of a symbol in the aggregation tree.

| Value        | Description                       |
| ------------ | --------------------------------- |
| `Callable`   | Callable (PHP method or function) |
| `Class_`     | Class, interface, trait, enum     |
| `File`       | File                              |
| `Namespace_` | Namespace                         |
| `Project`    | Project (root)                    |

The level is a coordinate of a symbol, which is why it is owned here rather than
by the capability that walks the aggregation tree: it is declared by rules, read
off the symbol in `Finding::level()`, spelled right of the colon in an inline
directive and in a selector, and filtered on by namespace-channel exclusions.
`Analysis\Evidence\Measurement` owns the traversal, not the vocabulary.

### SymbolLevelProjection

The one projection of "what kind of declaration is this?" (`SymbolType`) onto
"what level of the aggregation tree does it measure at?" (`SymbolLevel`).

**Methods:**
- `ofDeclaration(SymbolType $type): SymbolLevel` — collapses `Method` and
  `Function_` into `Callable`; every other kind maps to its own level

The collapse is stated here once. Do not re-derive it at a call site, and do not
project a level back onto a declaration kind — a consumer that needs the kind
reads it off the symbol it was handed.

A holder of a canonical subject string alone — a baseline file keys its entries
by it — asks `MetricSubject::levelOfCanonical(string): SymbolLevel`, which
strips `DeclarationPath::CANONICAL_PREFIX`, reads the kind with
`SymbolType::ofCanonical()` — the reverse of `SymbolType::canonicalPrefix()`,
the one prefix table `SymbolPath::toCanonical()` writes with — and projects it
here. A string no subject is
written as is refused with `InvalidArgumentException`, never given a default
level.

### Worker symbol values

Within a same-build worker result, `SymbolPath` transfers its four nullable
components and the project flag as a tuple. `DeclarationPath` carries its
logical symbol, file and integer rank. PHP can share the symbol and file
references within one message. Reconstruction checks the declaration kind
and rank and avoids keeping PHP's default unserialized property tables on
these frequently repeated values. This representation is internal to the
running processes. Canonical strings and the DataBag grammar are unchanged.

### MetricSubjectCodec

`MetricSubjectCodec` is the canonical scalar wire grammar for metric subjects.
In structured DataBag entries collectors encode file, class, method, and
function identity as scalar components. Rules decode those components with the
authoritative container `RelativePath`.

`decodeEntry(array<string, scalar>, RelativePath): MetricSubject` is the DataBag
ingress. It selects exactly `subjectKind`, `logicalKind`, `namespace`, `class`,
`member`, and `collisionOrdinal`, retains only `int|string`, and
delegates all grammar validation to `decode()`. Unrelated entry data is ignored;
a retained bool or float is dropped and therefore fails when the component is
required. Entry data can never replace the caller-supplied container path.

## Finding Values and Filtering

Finding owns `Finding`, `Severity`, `Location`, `OccurrenceKey`,
`FindingChannel`, channel declarations, filtering contracts, and rule-exclusion
capture. Their current definitions and lifecycle are documented in
[`Analysis/Finding`](../Analysis/Finding/README.md).

### Finding

A rule finding.

**Fields:**
- `location: Location`
- `symbolPath: SymbolPath`
- `ruleName: string`
- `code: string` — stable machine identifier for baseline hashing
- `message: string`
- `severity: Severity`
- `metricValue: int|float|null` — metric value (for reports)
- `relatedLocations: list<Location>` — additional locations related to this finding (e.g., other occurrences of duplicated code)
- `recommendation: ?string` — human-readable message for summary/detail formatters (e.g., "Cyclomatic complexity: 15 (threshold: 10) — too many code paths")
- `threshold: int|float|null` — threshold that was exceeded (for programmatic comparison)
- `dependencyTarget: ?SymbolPath` — target symbol of the offending dependency edge (for dependency-based rules such as `architecture.layer-violation`); target presence defines whether an edge exists
- `dependencyType: ?DependencyType` — optional reference type for a target-bearing edge; a target without a type is a valid untyped edge
- `occurrenceKey: ?OccurrenceKey` — stable semantic discriminator for repeated findings on one channel and subject

**Methods:**
- `getFingerprint(): string` — formatter identity built from channel, exact subject, optional occurrence, and optional edge. No-edge and fully typed edge bytes retain their established forms; a target-only edge uses the collision-safe `untyped-edge:<byte-length>:<canonical-target>` component. Baseline identity is owned separately by `BaselineIdentity`.
- `channel(): FindingChannel` — the `(ruleName, code)` pair this finding was emitted on

### OccurrenceKey

Immutable semantic discriminator for occurrence-shaped findings that share a
channel and metric subject. `semantic(string $kind, array $scalarEvidence):
self` sorts the named evidence, serializes `{kind, evidence}` with stable JSON
flags, and exposes the resulting 64-character SHA-256 digest through the
readonly `value` field. The kind and every evidence name must be non-empty;
evidence values are scalar. Invalid input throws `InvalidArgumentException`.

The type depends only on PHP scalar/JSON/hash primitives and
`InvalidArgumentException`; it does not depend on Baseline or Reporting.
`OccurrenceKeyTest` directly covers order-independent canonicalization,
kind/evidence separation, digest shape, and an empty-kind rejection. Baseline identity and
serialization are integration consumers, not owners of this contract.

### FindingChannel

The address of a *kind* of finding: one name that can appear on an emitted `Finding` as its `code`. The rule that produces it is a separate published field (`Finding::$ruleName`) and an edge of the registry (`ChannelIdentityInterface::producerOf()`), not a half of the identity.

Channels are **not** in bijection with rule classes, which is why nothing downstream may key on a rule class:

- one rule class can emit several channels, some under rule names no class declares as its own (`LayerDeclarationValidator` emits `architecture.coverage-gap`, `architecture.unreachable-layer`, `architecture.potential-shadow`, `architecture.empty-template` besides its own name);
- one rule class can emit one channel per configured definition (`ComputedMetricRule`, one per `health.*` / `computed.*` metric), each with its own thresholds and inversion;
- one rule class can emit one channel whose boundaries depend on the symbol (`LongParameterListRule`).

**Fields:** `code: string` (non-empty, free of the retired `#` separator and of the `:` level separator).

**Constants:**
- `RETIRED_PAIR_SEPARATOR = '#'` / `LEVEL_SEPARATOR = ':'` — the two characters a channel name may never carry, declared here because this is the type that says what a name is. `ChannelLevelSelector` and `NameSelector` read them rather than restating them, which also keeps the name authority free of an edge onto the selector grammar.

**Methods:**
- `equals(self $other): bool`
- `isRetiredPairSpelling(string $raw): bool` / `retiredPairAdvice(string $raw): string` — how a surface refuses the retired `ruleName#violationCode` spelling by name instead of letting it address nothing
- `__toString(): string` — the name, so it is usable as an array key directly via `$channel->code`

Read the channel of an emitted finding via `Finding::channel()`. There is deliberately no `FindingChannel::fromFinding()` factory — the pair would form a dependency cycle (caught by `architecture.circular-dependency` during dogfooding), and the direction that survives is the one where the richer type knows the primitive.

### ChannelShape (Enum)

What a channel's `Finding::$metricValue` means for baseline purposes — never a rule's options or its severity ladder.

| Value        | Description                                                                                                   |
| ------------ | ------------------------------------------------------------------------------------------------------------- |
| `Magnitude`  | The reported value is a real measured magnitude — a boundary a later run's value can be compared against.     |
| `Occurrence` | The reported value, if any, is not a magnitude (a fixed marker such as `1.0`, or absent). Only count matters. |

### ChannelDeclaration

The two facts a channel declares for baseline purposes: its shape, and — for a `magnitude` shape only — the `WorseDirection` that makes its reported number comparable. Nothing else: no axis name, no threshold binding, no epsilon.

**Fields:** `shape: ChannelShape`, `direction: ?WorseDirection`.

**Invariant** (enforced in the constructor): a direction is present *exactly* when the shape is `Magnitude`. A `Magnitude` declaration without a direction, or an `Occurrence` declaration carrying one, throws `InvalidArgumentException`.

**Factory methods:**
- `magnitude(WorseDirection $direction): self`
- `occurrence(): self`

A channel that declares no `ChannelDeclaration` at all is not an error — it is simply not baselineable. Finding owns declaration discovery and the channel registry, including the run-time `computed.*` / `health.*` family.

### FindingFilterInterface

Foundation for baseline and suppression.

**Methods:**
- `shouldInclude(Finding $finding): bool` — whether to include finding in the report

### PathExclusionFilter

Suppresses findings whose file path matches configured exclusion patterns (the global `suppress_paths` / `--suppress-path` mechanism). Findings without a file (e.g., namespace-level or project-wide architectural diagnostics) are never filtered. Findings on a channel its owner declared **project-scoped**, such as `architecture.circular-dependency` and declaration diagnostics, remain exempt. `architecture.layer-violation` follows the physical source dependency site's file. Scope is declared per channel via `ChannelFileScope`, not derived from the rule name's spelling.

**Constructor:** `__construct(PathMatcher $pathMatcher)`

### NamespaceExclusionFilter

Suppresses findings whose symbol namespace matches configured exclusion patterns (the global `suppress_namespaces` / `--suppress-namespace` mechanism). Declared project-scoped channels, including `architecture.circular-dependency` and declaration diagnostics, remain exempt. `architecture.layer-violation` follows its source declaration's namespace; excluding only its target does not suppress it. The exemption is **declared per channel**, not derived from the `architecture.` spelling: each capability publishes its project-scoped channel keys (`ArchitectureChannels::PROJECT_SCOPED_CHANNELS`, `CircularDependencyPreparationInterface::PROJECT_SCOPED_CHANNELS`) and the filter consults `ChannelFileScope`. A channel nobody declared is file-scoped, which is the right default for the open `computed.*` vocabulary. Occurrence-style findings (code-smell, security) carry a file symbol path whose namespace is `null`; the filter falls back to the declaring namespace on `Finding::$subject` so those findings are still suppressible per namespace.

**Constructor:** `__construct(NamespaceMatcher $namespaceMatcher)`

### RuleExclusionCaptureHolder

Finding-owned static holder controlling whether `Analysis\Finding\RuleExecution`
retains individual `Finding` objects suppressed by per-rule
`suppress_namespaces` / `suppress_paths`, rather than only their counts. It
defaults to `false`; `Infrastructure\Console\AnalysisRuntimeConfigurator`
sets it from `--show-suppressed` before the analysis pipeline runs. This keeps
the CLI option at the Infrastructure boundary and the capture state with
Finding.

**Methods:**
- `set(bool $enabled): void`
- `isEnabled(): bool`
- `reset(): void` — restores the default (disabled)

---

## Dependency Contracts

Dependency edges, types, graph queries, location and builder contracts belong to
[`Analysis/Evidence/DependencyModel`](../Analysis/Evidence/DependencyModel/README.md).
Cycle values and their preparation belong to
[`Analysis/Evidence/CircularDependency`](../Analysis/Evidence/CircularDependency/README.md).

---

## Progress and profiling boundaries

Collection progress is a Run-owned consumer port implemented by the Console
adapter. The Console switch is instance-owned and resets to no-op for quiet
runs, `--no-progress` runs, and runs whose **error** stream is not a terminal —
the bar is drawn there, not on standard output. Core has no progress type.

`Core\Profiler\Contract\ProfilerInterface` contains only neutral
instrumentation operations (`start()` and `stop()`). Profiling session state,
spans, summaries, and exports belong to Infrastructure Profiler. The
per-container session is disabled by default and exposes distinct control/report
contracts to Console; no holder or public no-op implementation exists.

---

## Pattern Matching

### SelectorDefinition and SelectorKind

An authored selector has one explicit kind: `exact`, `subtree`, or `regex`.
There is no punctuation-based fallback. The definition preserves the authored
value for diagnostics and attribution, enforces the shared length/count budget,
and reserves raw `~` in regex fragments for the internal PCRE delimiter.

### PathPattern and NamespacePattern

These immutable values bind a definition to `/` paths or `\` PHP names. Exact
values are quoted, subtree values include the root and separator-bound
descendants, and regex fragments are used unchanged inside fixed full-subject
anchors and resource limits. A positive PCRE result counts only when its
reported span covers the complete subject. Compile failures are rejected while
binding; match-time resource failures raise `SelectorMatchFailure`.

### PatternMatch

The authored selector definition that fired, returned by `PathMatcher::matches()`
and `NamespaceMatcher::matches()` so a caller never has to re-scan the ordered
pattern list or reconstruct provenance from rendered PCRE.

**Fields:** `definition: SelectorDefinition`

### PathMatcher

Matches project-relative paths against already-bound path patterns.

**Constructor:** `__construct(list<PathPattern> $patterns)`

**Methods:**
- `matches(RelativePath $filePath): ?PatternMatch` — the pattern that matched, or `null`; when several patterns match, the first one in configuration order wins
- `isEmpty(): bool` — whether no patterns are configured

### NamespaceMatcher

Matches PHP namespaces against already-bound namespace patterns.

**Constructor:** `__construct(list<NamespacePattern> $patterns)`

**Methods:**
- `matches(string $namespace): ?PatternMatch` — the definition that matched, or `null`; when several patterns match, the first one in configuration order wins
- `isEmpty(): bool` — whether no patterns are configured

---

## Finding Control Values

Finding owns `ControlScope` and `ThresholdOverride` under its `Contract`
surface. Inline extracts those values from source annotations, while Finding
applies them when it resolves effective rule thresholds. See
[`Analysis/Policy/Inline`](../Analysis/Policy/Inline/README.md) for extraction
and suppression lifecycle.

### ControlScope (Enum)

Declaration-ranked scope carried by symbol suppressions and threshold
overrides. Its cases are `Hook`, `Property`, `Callable`, and `Class_`;
`specificity(): int` returns `4`, `3`, `2`, and `1` respectively. Physical
file and next-line controls remain represented by `SuppressionType` and never
enter this precedence enum.

`ControlScope` has no dependencies beyond PHP. `DeclarationControlBindingsTest` and
`PropertyHookControlPrecedenceTest` cover production binding and the exact
hook-over-property-over-class precedence, while `SourceControlExtractorTest` verifies
that controls with different declaration scopes remain distinct.

### Suppression

Inline-owned value object representing a suppression tag from a comment (e.g., `@qmx-ignore complexity.wmc Reason`). The authored text names a channel exactly, or `X.*` for its strict descendants; a bare prefix such as `complexity` is rejected.

**Fields:**
- `rule: string` — the authored text: a fully qualified `code`, `X.*`, or `*` for "no rule filter"
- `reason: ?string` — optional reason for suppression
- `line: int` — line number of the suppression tag
- `type: SuppressionType` — scope of suppression
- `position: int` — required nonnegative byte position of the authored tag
- `binding: ?DeclarationBinding` — Inline-owned subject, scope and required reach
- `refusal: ?DirectiveRefusal` — the authored control could not bind or be admitted
- `silencedLine: ?int` — required for a non-refused next-line control; separate from the tag line

**Methods:**
- `matches(string $code, ?SymbolLevel $level): bool` — checks if suppression applies to a finding on that channel at that level
- `target(): SuppressionTarget` — what the directive filters on: a `ChannelLevelSelector`, or the
  explicit "no rule filter" state that `@qmx-ignore *` and a bare `@qmx-ignore-file` carry

Inline owns `DeclarationReach`, not Core: `whole(endLine, standsOn)` covers
the bound declaration; `lines(start, end, standsOn)` requires the finding's
location in the authored file and its line in that inclusive range. Member
reach is Inline policy.
`authoredSite()` includes physical position, form, argument and refusal,
so identical comments on one line do not collapse.

### SuppressionType (Enum)

Defines the scope of a suppression tag.

| Value      | Description                                                  |
| ---------- | ------------------------------------------------------------ |
| `Symbol`   | Suppress through an Inline declaration binding and its reach |
| `NextLine` | Suppress the next line only                                  |
| `File`     | Suppress all matching findings in entire file                |

### ThresholdOverride

Value Object representing a `@qmx-threshold` annotation from a docblock. Allows per-symbol threshold overrides.

**Syntaxes:**
- Shorthand: `@qmx-threshold complexity.ccn 15` (sets both warning and error)
- Explicit: `@qmx-threshold complexity.ccn warning=15 error=25`
- Partial: `@qmx-threshold complexity.ccn warning=15` (override warning only)
- Explicit keys may appear in either order; only the generic `warning` and `error` keys are accepted
- Values are non-negative integers or decimals
- An optional non-empty reason must follow `--` or an em dash (`—`)

Only the **exact rule name** is supported. A threshold belongs to one rule's options object, so
there is no group form at all — neither a bare prefix (`complexity`) nor `complexity.*` nor `*`
addresses anything, and an annotation written that way applies to no rule. A class annotation
applies to evaluations inside the class, including its methods. When annotations overlap, the smallest source span wins; the first extracted
annotation wins when spans are equal.

**Fields:**
- `rulePattern: string` — the exact rule name
- `warning: int|float|null` — warning threshold override (null = keep default)
- `error: int|float|null` — error threshold override (null = keep default)
- `line: int` — docblock line (for scope matching)
- `endLine: ?int` — symbol end line (scope)

**Methods:**
- `matches(string $ruleName): bool` — string equality against the rule name

---

## Computed Metrics

Formula definitions, defaults, evaluation, Health semantics, and their public
contracts belong to
[`Analysis\\Evidence\\ComputedMetrics`](../Analysis/Evidence/ComputedMetrics/README.md).
Core contains no computed-metric holder or capability-specific value type.

---

## Observation Contracts

### WorseDirection

`Higher` (larger is worse — CCN, CBO) or `Lower` (smaller is worse — Maintainability Index, cohesion, health scores). Per axis, not per rule.

Carries the two comparison operators, so consumers do not each re-derive their own sign handling:

- `morePermissive(int|float $a, int|float $b): int|float` — the primitive behind `baseline:update` (ADR 0017): a boundary may move only toward stricter, never toward more permissive
- `isWorse(int|float $current, int|float $allowance, float $epsilon = 0.0): bool` — the comparison behind an entry's group-acceptance decision (ADR 0017)

Epsilon is a tolerance band around the allowance, never a shift of it: inside the band a value is not worse.

`morePermissive()`'s result type does not depend on argument order, even when the two boundaries are numerically equal but differ in `int`/`float` type: the result is written to the baseline file (ADR 0017), whose byte-stability contract leaves no room for `morePermissive(10, 10.0)` and `morePermissive(10.0, 10)` to disagree. A tie normalizes to `int` only when both inputs are `int`, and to `float` the moment either one is.

---


## File targets

`Core\\FileTarget` is the first filesystem writer in Core. `Publication/`
owns held descriptors and atomic publication, including
`NewName` publication policy. `PrivateGroup/` owns effective-process ownership,
NSS enumeration and the `PrivateGroupMembership` proof port. `Resolution/` owns target
resolution, entry-control judgement and target facts. The root owns native-call
results, identity, failure vocabulary and temporary sibling resources; `Core\\Path` only represents paths and its lexical normalization
is not a safety judgement. `Core\\Environment\\EnvironmentFailureInterface`
marks storage or delivery failures with complete user-facing messages.

`TargetPath::resolve()` delegates component inspection to internal `PathWalk`.
`PathInspection` preserves directory identities and exposure facts in each
`ResolvedTarget`, alongside target kind, resolved path or process descriptor
and inode identity. `EntryControl` judges placement and replacement from directory and entry
facts. `HeldTarget::claim(ResolvedTarget)` uses internal `TargetClaim` to hold
an unchanged regular file, an exclusively created name or a supplied stream; `write()`, `append()` and `release()` own the
resource lifecycle. `HeldTarget::writeToStream()` borrows an already opened
stream and checks complete writes and flush without closing, seeking or truncating
it; a successful write advances its existing offset. `PreparedTarget` creates a
private sibling before a long operation and publishes its completed bytes only
after identity and mode checks. `FileReplacement::replace()` uses that same
publication primitive for immediate replacement,
and `HeldLock::acquire()` holds a named lock without truncating it, using a
monotonic acquisition deadline. Native lock contention waits; another native
lock failure refuses immediately with its cause. Ordinary acquisition also
retries if the name no longer matches the descriptor after locking.
`HeldLock::pending()` lets the caller register `release()` before `acquireFor()`.
That same object holds each descriptor before attempting the lock, including
the interval between successful acquisition and name verification. Release
is terminal and idempotent. Only the owner process explicitly unlocks.
`cleanupFailed()` remembers a PHP `false` or exception from any unlock
or close, including ordinary retries and automatic release. Releasing
again preserves the flag. An interruption can arrive after a successful
unlock; PHP can also hide an underlying close error. The flag records
what PHP reported and cannot establish kernel ownership. Native false
alone does not change the ordinary caller's exception behavior.
Ordinary creation checks ownership before linking the temporary file.
Release cannot revoke a link operation already in flight. Its permanent
name must remain available to other writers even if acquisition fails.

`LockFile` checks the judged name and performs individual native attempts.
`HeldLock` owns the handle and the retry deadline. For permanent files,
use `acquireSharedExisting()` or
`acquireExclusiveExisting()` on a pending owner. Both require the original
regular file at its literal absolute path. Neither creates a lock name.
Use a finite nonnegative timeout; clamp a remaining budget to zero for
one immediate attempt. Invalid waits consume the attempt. The original
descriptor stays open across retries. A changed path or inode takes
precedence over `LockBusy` even on the last attempt. `LockFailed` means
the native lock operation failed without indicating contention.
Call `assertHeld()` to recheck this ownership before a protected operation.
A failed recheck releases the lock permanently. Callers remain responsible
for directory trust, lock ordering and checking permissions. Inherited
descriptors can delay an exclusive acquisition after the owner dies.

`CheckedWrite` consumes byte strings once in encounter order, ignores keys,
limits each write and retry to 64 KiB and checks the final flush even for
empty input. Producers bound their own allocations. `PreparedTarget::publishChunks()`
reserves one attempt before starting the producer. After writing, it rechecks
the judgement, the sibling against its live descriptor, length and permissions.
The optional callback runs once after mode preparation; its return requires
fresh validation. Existing destinations use rename. Exclusive absent names
use a hard link with no rename fallback. `PreparedTarget::siblingIdentity()`
reads the live descriptor with `fstat` until discard, including after either
publication operation. It requires the owner process and a regular file with
a nonzero inode, even if the temporary path has disappeared or been reused.

`ReplacementDestination` compares the original judgement with a fresh
resolution, including exposure and directory identities, and determines
the default mode. The sibling must still belong to the caller on return
from the membership check. `SiblingIdentity` binds the successful temporary
name to the parent observed before the first creation attempt. It compares
fresh path and descriptor facts without owning a handle. `TemporarySibling`
retains the PID, the one reservation and the decision to unlink. Successful
rename consumes the temporary name before final verification, even if someone
links the same inode back there. A hard link leaves cleanup pending. Starting
at preparation, replacement cleanup requires the original directory and matching
regular file identities with nonzero inodes. A proven substitution is left
alone. Only a failed name lookup triggers a directory listing, with the parent
checked again before accepting absence. Uncertain observations fail explicit
discard with the native detail when available. Discard closes the handle even
on failure; another discard cannot retry removal. The destructor makes a
best-effort attempt without throwing if explicit release was skipped.

Cache uses `StagedReplacement::createReserved()` at a fixed address for
the first snapshot root controls (ADR 0171).
`StagedReplacement::create()` takes a physical directory. `seal()` writes
the document, sets mode 0600 and verifies an independent read-only handle
before closing the writer. `publishNew()` accepts only a literal absent child
of that same directory. Its required cancellation check runs after validation,
immediately before the link; it must only inspect latched state or throw.
A signal racing the link may still leave a committed document.

`createReserved()` requires the verified private parent identity, native
effective uid, a mask permitting owner read/write and one exact temporary
leaf. `SiblingCreation` uses `ReservedBinding` before and after the exclusive
open. There is no random fallback. `identity()` observes the privately held
file before writing or after sealing, while it has exactly one name.
Reserved destruction and `abandon()` close without unlinking. Call
`discard()` explicitly under the reservation's writer barrier to attempt
removal of the source. The first owned removal attempt checks descriptor
closure even when verification or unlink fails. The first error wins.
A close failure can follow a successful unlink; never retry the removal.
Verify absence independently before retiring the
reservation. A failed open, abandoned write or uncertain link can leave
residue. See [ADR 0168](../../docs/adr/0168-reserved-staging.md).

`replaceExisting()` consumes the same sealed stage as `publishNew()`.
Only a reserved stage may replace a different, private regular file in
the same directory. The caller must exclude competing changes from
initial judgement through verification. Each literal spelling check
permits 16,384 directory reads including dot entries. The replacement
checks both names together before rename and the destination alone
afterwards. Any attempt at native rename permanently makes `discard()`
close-only, even if the outcome returns to `pending`. Explicit owner
`abandon()` and close-only `discard()` report a failed close or warning
without retrying or removing a name. Keep a prior publication failure
when handling a secondary cleanup error. Reconcile the published file
independently. See [ADR 0170](../../docs/adr/0170-reserved-replacement.md).

Both lifecycles expose `publicationState()`: `pending` before the syscall
or after definite failure, `attempting` for an unknown outcome and `committed`
on native success, before final identity verification. None permits a retry.
Callers release with `discard()` in `finally` and handle cleanup failures
separately. When immediate replacement and its cleanup both fail, the cleanup
exception retains the original failure through `getPrevious()`. Cleanup can
remove only the owned temporary name. A crash can
leave that name behind; age alone cannot distinguish it from a live writer.

`TemporarySibling::ownsName()` supplies the exact temporary-name predicate to
Cache cleanup as well as publication. `TemporarySibling`, `ProcessOwner`, `FileIdentity`, the facts and enum values
support these operations. `NativeCall` captures the warning of one filesystem
call and restores the previous PHP error handler even when the call throws.
`FileTargetFailure` carries an explicit kind, path,
reason and optional detail. Its failure carrier and kind vocabulary are public
only to declared exact consumers; publication and lifecycle policy remain
with each consuming subject. A failed temporary-sibling preparation retains the
requested destination and the native temporary-path cause. An inaccessible
existing parent cannot establish that the final name is absent.

Group write is exposure unless `PrivateGroupMembership` proves that the group
is the effective user's sole primary group, with no other primary or
supplementary members. `NativePrivateGroupMembership` checks keyed POSIX facts
against complete per-source NSS enumeration for supported `files` and `systemd`
configurations; unavailable or ambiguous evidence stays exposed.
`NssSourceSelection` recognizes the supported source configuration, while
`NssPrivateGroupRoster` proves membership from all selected source rows.
`NativeNssEnumerator` owns bounded native enumeration; its two-second deadline
and output cap retain conservative refusal on incomplete evidence. The private
group proof rereads the configuration after its first enumeration. Positive and
conservative negative answers are retained per effective UID/GID for the process;
a fork starts a fresh native membership owner. `PathAbsenceProof`
classifies failed path inspection only after checking the parent evidence.
`TargetPath::resolve()` accepts an optional membership port, and `ResolvedTarget`
retains it through claim, replacement and lock rechecks.
`TargetPath::rememberCreatedDirectory()` lets Cache retain ownership of a private
directory it just created. Internal `CreatedDirectoryOwnership` retains these
process-owned facts separately from the component walk. `PathWalk` reuses its
judgement only while the physical directory's inode, mode, UID, GID and effective
process owner agree.
A changed directory returns to ordinary judgement; a fork drops these facts.
The directory walk and publication identity checks still run on every write.

Held regular files open without truncation and are checked against their judged
inode before a write. Staged replacement preserves the final bytes until atomic
publication; it changes the final inode while preserving the existing mode.
Replacement siblings are created with mode 0600, restricted further by the
caller's umask, before any payload is written. Creation temporarily restricts
the process umask around the synchronous exclusive open and restores it even
on failure. New held targets and locks explicitly retain ordinary 0666 creation
restricted by the caller's umask; replacement publication sets its final mode.
Temporary and held-target cleanup is fenced to its owning process, so an inherited
child does not remove a parent's sibling or log. An unwritten exclusive name is
removed on release only if it still identifies the held file. An attached log
retains its name even when it receives no records. Sticky directory mode protects
existing owned entries from replacement but does not make a link trustworthy.
Without POSIX, effective-uid discovery uses an empty diagnostic temporary file
that must be removed immediately; unsafe cleanup refuses the operation.

A duplicated `php://fd/N` preserves stream offset but may survive `proc_open`;
descriptor and stream handles use blocking writes to complete delivery to a slow
reader. Path-held handles opened with `e` are close-on-exec. Mode-bit judgement does not
cover ACLs, authorized hard-link placement or all component-swap races. A
same-uid swap before FIFO `we` can truncate a replacement before identity
refusal. [ADR 0096](../../docs/adr/0096-file-target-claims.md) records these limits.

## File publication

`PathFactory::published(AbsolutePath file, AbsolutePath canonicalRoot)` publishes
canonical parent plus lexical final basename. Outside or unresolvable parents
throw `LogicException`; `bestEffortRelative()` and `structurePreservingFallback()`
are removed. POSIX backslashes remain literal characters. Run owns input-directory
preflight and captured aliases; Core publication does not reclassify input policy.

## Other Contracts

### FileParserInterface

**Methods:**
- `parseContent(SplFileInfo $file, string $content): array<Node>` — parse caller-supplied bytes with original absolute file identity for diagnostics; no source IO
- Throws: `ParseException`

### NamespaceDetectorInterface

**Methods:**
- `detect(SplFileInfo $file): string` — detect file namespace (empty string for global)

### ProjectNamespaceResolverInterface

Determines whether a namespace belongs to the project (not an external dependency).

**Methods:**
- `isProjectNamespace(string $namespace): bool` — check if namespace belongs to the project
- `getProjectPrefixes(): list<string>` — list of detected prefixes (without trailing backslash)

### ParseException

**Fields:**
- `filePath: AbsolutePath` — path to the file with error
- `message: string` — parse error description

---

## Info Classes for Iterators

### SymbolInfo

**Fields:**
- `symbolPath: SymbolPath`
- `file: ?RelativePath`
- `line: ?int`
- `subject: ?MetricSubject` — exact declaration or aggregate identity when present
- `classAggregationOwner: ?DeclarationPath` — one exact callable owner preserved during registration and merge; its logical name is derived from the declaration

---

## Implementation Stages

### Steps

1. [x] Severity enum
2. [x] RuleFamily (derived; replaced the RuleCategory enum)
3. [x] Location VO
4. [x] SymbolPath VO
5. [x] Finding VO
6. [x] MetricBag VO
7. [x] AggregationStrategy enum
8. [x] SymbolLevel enum
9. [x] MetricDefinition VO
11. [x] MetricCollectorInterface (with getMetricDefinitions)
12. [x] MetricRepositoryInterface (unified MetricBag)
13. [x] RuleInterface
14. [x] FileParserInterface
15. [x] NamespaceDetectorInterface
16. [x] FindingFilterInterface
17. [x] ParseException
18. [x] Unit tests

### Definition of Done

- All contracts and VOs are created
- Unit tests for SymbolPath::toCanonical()
- Unit tests for MetricBag::merge()
- Unit tests for Finding::getFingerprint()
- Unit tests for MetricDefinition::aggregatedName()
- PHPStan level 8 with no errors

## Integer boundary overrides

Finding and Inline own the rule-specific threshold grammar. An integer boundary
refuses a fractional annotation override instead of truncating it and reports
annotation.invalid-threshold; floating boundaries preserve their declared numeric
form. Core supplies neutral values only: typed options, producer enablement and
rule-specific validation do not move into Core.

## Locality

Core publishes only neutral primitives that lack a natural leaf owner. Any new
Core type must satisfy that ownership test and have subject-owned tests and
documentation.

---

## Edge Cases

- Location with null line — display only file
- `Location::none()` — architectural findings without a file; formatters must check `isNone()`
- Global namespace — empty string
- SymbolPath with null namespace — starts with `::` for global functions
- MetricBag::get() for non-existent metric — null
- MetricBag::merge() with key conflict — value from `$other`

Callable SymbolInfo retains the traversal's `anonymousClassContext` fact.
It distinguishes a valid unowned anonymous-class method from a named method
whose owner metadata is missing; consumers do not infer this from the name.
