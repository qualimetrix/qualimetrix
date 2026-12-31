# Coupling

## Subject and boundary

`Analysis\\Evidence\\Coupling` owns graph-derived coupling evidence, RFC
collection, threshold options and rules, and framework namespace
classification for `coupling.cbo-app` and `coupling.ce-framework`. It consumes the public
DependencyModel, Measurement, Finding, ConfigurationDocument, and neutral Core
contracts; it publishes one configuration contract for the runtime adapter.

`CouplingAnalysis` owns the framework-prefix state for one analysis run. Its
owner-declared `coupling` map merges key by key, so an empty map keeps lower
values. The `framework_namespaces` list replaces as one ordered value, including
an empty list. `FrameworkNamespaceSelectorParser` judges every written list and
the resolved list with the same namespace-selector grammar: exactly one kind,
a nonempty pattern, valid PCRE and the 256-selector ceiling. A later list cannot
hide an invalid lower list. Coupling reads the resolved selector list before replacing
its run-local matcher. Sequential runs therefore cannot leak classification
state.

```text
Coupling/
├── Cbo/
│   ├── CboFindingText.php
│   ├── CboLimitValidator.php
│   ├── CboOptions.php
│   ├── CboRule.php
│   ├── ClassCboOptions.php
│   └── NamespaceCboOptions.php
├── ClassRank/
│   ├── ClassRankCollector.php
│   ├── ClassRankOptions.php
│   └── ClassRankRule.php
├── Configuration/
│   ├── CouplingSection.php
│   ├── FrameworkNamespaceSelectorParser.php
│   └── ThresholdSources.php
├── Contract/
│   └── Configuration/
│       ├── CouplingConfiguratorInterface.php
│       └── FrameworkNamespaces.php
├── Distance/
│   ├── DistanceCollector.php
│   ├── DistanceNamespaces.php
│   ├── DistanceOptions.php
│   └── DistanceRule.php
├── Efferent/
│   ├── ClassEfferentOptions.php
│   ├── EfferentLimit.php
│   ├── EfferentLimitValidator.php
│   ├── EfferentOptions.php
│   ├── EfferentRule.php
│   └── NamespaceEfferentOptions.php
├── Instability/
│   ├── ClassInstabilityOptions.php
│   ├── InstabilityOptions.php
│   ├── InstabilityRule.php
│   └── NamespaceInstabilityOptions.php
├── NamespaceLimit/
│   ├── LimitAudit.php
│   ├── LimitedCoupling.php
│   ├── LimitMetric.php
│   ├── LimitMiss.php
│   ├── LimitValidator.php
│   ├── NamespaceBand.php
│   ├── NamespaceLimit.php
│   ├── NamespaceLimits.php
│   ├── NamespaceMeasurements.php
│   ├── NamespaceObligations.php
│   ├── NamespaceRoster.php
│   ├── NamespaceSelection.php
│   └── ReadsNamespaceLimits.php
├── Rfc/
│   ├── RfcBodyResponses.php
│   ├── RfcClassFacts.php
│   ├── RfcCollector.php
│   ├── RfcCompositionRows.php
│   ├── RfcDeclarationFacts.php
│   ├── RfcDeclarationIndex.php
│   ├── RfcEffectiveMembers.php
│   ├── RfcGlobalCollector.php
│   ├── RfcLocalFlow.php
│   ├── RfcPropertyTypes.php
│   ├── RfcReceiverTypes.php
│   ├── RfcResponseResolver.php
│   ├── RfcTraitUseRows.php
│   └── RfcVisitor.php
├── UnmatchedFramework/
│   ├── UnmatchedFrameworkFinding.php
│   ├── UnmatchedFrameworkNamespaceOptions.php
│   └── UnmatchedFrameworkNamespaceRule.php
├── AbstractnessCollector.php
├── CoupledNamespaces.php
├── CouplingAnalysis.php
├── CouplingCollector.php
├── FrameworkClassificationSites.php
└── TopDependencies.php
```

`CouplingCollector` remains the shared producer of Ca, Ce, CBO and instability;
`Cbo/` owns interpretation, while `Distance/` and `ClassRank/` keep each derived
collector with its options and rule. `Instability/` owns instability judgement
and all its option bands; `UnmatchedFramework/` owns unmatched framework-selector
judgement. Shared graph collection and run classification state remain at the
capability root. These are internal subjects of one capability.

## Metrics

Coupling metrics measure dependencies between components. Graph collectors use
`GlobalContextCollectorInterface`; RFC first collects raw facts from each named
class declaration, then resolves responses globally. Same-name declarations retain independent RFC evidence, including
when they occur in one file. Graph values remain logical-name measurements and
appear in every exact declaration view. Class-derived aggregates sample those
views once each; the logical graph record is not an extra sample.

---

## Coupling (Ca, Ce, Instability)

**Collector:** `CouplingCollector`
**Type:** `GlobalContextCollectorInterface`
**Provides:** `coupling.ca`, `coupling.ce`, `coupling.cbo`, `coupling.instability`, `coupling.ce-packages`, `coupling.cbo-app`, `coupling.ce-framework`, `coupling.ca-own`, `coupling.ce-own`, `coupling.cbo-own`, `coupling.instability-own`
**Level:** Class and Namespace (`coupling.ca`, `coupling.ce`, `coupling.cbo` and
`coupling.instability` are published on both; the `-own` keys on namespaces only,
and `coupling.cbo-own`/`coupling.instability-own` only on a namespace declaring
a type the run analysed)

### Metrics

| Metric                     | Description                                           | Formula                                         |
| -------------------------- | ----------------------------------------------------- | ----------------------------------------------- |
| `coupling.ca`              | Afferent Coupling — incoming dependencies             | count(dependents)                               |
| `coupling.ce`              | Efferent Coupling — outgoing dependencies             | count(dependencies)                             |
| `coupling.cbo`             | Coupling Between Objects (C&K) — all dependencies     | \|Ca ∪ Ce\| (classes; see below for namespaces) |
| `coupling.instability`     | Class instability (Qualimetrix extension)             | Ce / (Ca + Ce)                                  |
| `coupling.ce-packages`     | Distinct external top-level namespaces in Ce          | count(distinct external packages)               |
| `coupling.cbo-app`         | Application-only CBO (excludes framework deps)        | \|Ca_app ∪ Ce_app\|                             |
| `coupling.ce-framework`    | Framework efferent coupling (outgoing framework deps) | count(framework Ce targets)                     |
| `coupling.ca-own`          | Namespace Ca over its own declarations only           | count(dependents of this namespace)             |
| `coupling.ce-own`          | Namespace Ce over its own declarations only           | count(dependencies of this namespace)           |
| `coupling.cbo-own`         | Namespace CBO over its own declarations only          | count(namespaces coupled to this namespace)     |
| `coupling.instability-own` | Instability of that own scope                         | Ce_own / (Ca_own + Ce_own)                      |

> **Note:** A namespace that both declares classes and contains sub-namespaces
> has two coupling scopes, and both are published. `coupling.ca`/`coupling.ce`
> on such a namespace are the **subtree rollup**: a dependency on one of its
> sub-namespaces is internal, and does not count. The `-own` pair is the same
> measurement taken over exactly the classes that namespace declares, where a
> sub-namespace is outside like anything else. For a namespace without
> sub-namespaces the two coincide. The rollup is what a reader of one namespace
> expects; the own scope is what folds into a project number, because only it
> partitions the declarations.

> **Note:** On a namespace `coupling.cbo` counts **namespaces**, not classes:
> the distinct namespaces declaring a class on the far side of an edge that
> crosses the namespace's region, in either direction. `coupling.ca` and
> `coupling.ce` on the same namespace count classes, so CBO is usually smaller
> than either. The region is the subtree, the same one the published Ca and Ce
> are counted over (`CoupledNamespaces`): a parent namespace is coupled to what
> lies outside it, never to its own sub-namespaces, and a leaf's answer is its
> own. The far side is named by its declaring namespace and never truncated, so
> the number depends on how finely the code outside is split into namespaces:
> dividing a directory into sub-namespaces raises the CBO of its neighbours
> while their Ca and Ce stay put. This is kept on purpose: a count of
> namespaces cannot ignore the split without counting classes, which `coupling.ce`
> already limits. The namespace thresholds are the same numbers
> as the class ones but measure this different quantity; they were not
> calibrated separately.

> **Note:** When enabled, `CboRule` judges a namespace on `coupling.cbo-own`, the same
> count over the classes it declares itself, where a sub-namespace is a
> namespace like any other (`CoupledNamespaces::ownCountFor()`). The subtree
> value grows with the subtree, and its region depends on which sub-namespaces
> the run holds, so a narrowed run and a whole one would judge different code;
> the own scope's boundary does not move with that. Its count does, like every
> coupling count: an edge is read from the class it starts at, so a dependent
> the run did not analyse is not counted, and a narrowed run can judge a lower
> value. It is published only on a
> namespace declaring a type the run analysed, which is the population of the
> project fold, and `min_class_count` counts that namespace's own
> classes. The finding's direction reads `coupling.ca-own`/`coupling.ce-own`.
> The subtree `coupling.cbo` is still published on every namespace.
> `CboRule` decides whether there is a finding. `CboFindingText` shows both
> counts so readers can distinguish consumers from outgoing dependencies.
> A class in both sets contributes once to class CBO. Class CBO and Ce
> list outgoing targets for the logical name across all its declarations.
> The five selected target identities keep their occurrence
> ordering; colliding short names expand to the shortest distinguishing
> namespace suffix, with full names as the final fallback.

> **Note:** Robert C. Martin (1994) originally defined Instability only at the **package** (namespace) level. Qualimetrix extends it to the class level for finer-grained analysis. The namespace-level instability is Martin's package metric, but the rule judges it over the namespace's own declarations (`coupling.instability-own`), not the subtree, as described in the note below.

> **Note:** `InstabilityRule` judges a namespace on `coupling.instability-own`,
> for the reason `CboRule` judges `coupling.cbo-own`: the subtree value folds
> in every outward dependency of the sub-namespaces while few dependents reach
> the parent itself, so the root of a context that declares nothing of its own
> reads close to 1 by construction. Like `coupling.cbo-own`, the own
> instability is absent on a namespace declaring no type, so such a namespace
> is never judged; a declaring namespace without own edges carries 0 by the
> convention below. The namespace `min-type-count` option (default 3) counts
> own classes, traits, interfaces and explicitly implementing enums, as
> `DistanceRule`'s does; the `min-afferent` gate and the message's Ca/Ce read
> `coupling.ca-own`/`coupling.ce-own`. The retired `min-class-count` spellings
> are refused. The subtree `coupling.instability` stays published and feeds
> subtree distance, `health.coupling` and the HTML report's Martin diagram.

> **Note:** The dependency graph is seeded with every named project class,
> interface, trait, and enum, including degree-zero declarations. CBO/Ca/Ce
> deduplicate logical endpoints, retain undeclared external targets, and count
> no PHP built-in, however it is named: an `extends` edge to one stays in the
> graph for DIT and NOC but is not in the per-class dependency lists these
> metrics read. One logical class score is
> projected to every exact owned declaration so declaration controls, baseline
> identities, and fingerprints remain independent.

### Instability Interpretation

| Value | Description                                                                                                           |
| ----- | --------------------------------------------------------------------------------------------------------------------- |
| 0.0   | Maximally stable (only incoming dependencies), or no dependencies at all (Ca = Ce = 0 is reported as 0 by convention) |
| 0.5   | Balanced                                                                                                              |
| 1.0   | Maximally unstable (only outgoing dependencies)                                                                       |

The ratio alone says little about volume: one outgoing dependency and no
incoming dependencies already give 1. Class findings show `unknown` for a
missing count so a measured zero remains visible.

### Framework CBO Distinction

`coupling.cbo-app` excludes framework names in both directions.
`coupling.ce-framework` counts only outgoing framework targets. The finding
shows that count when available and labels Ca, Ce and the top targets as
unfiltered. They cannot establish which direction dominates the filtered union.

**Configuration:**

```yaml
# qmx.yaml
coupling:
  framework-namespaces:
    - subtree: Symfony
    - subtree: PhpParser
    - subtree: Psr
    - exact: Amp
```

Each entry is an explicit namespace selector: `exact` matches one name,
`subtree` matches the named namespace and separator-bound descendants, and
`regex` accepts a delimiterless PCRE fragment. For example, `subtree: Psr`
matches `Psr\Log\LoggerInterface` but not `PsrExtended\Custom`.

**Partition property:** `Ce = Ce_app + Ce_framework` (outgoing dependencies partition cleanly).

#### When a prefix classifies nothing

`UnmatchedFrameworkNamespaceRule` reports `coupling.unmatched-framework-namespace`
(warning, project level, one finding per selector) for a configured selector that no
name in the run falls under. Nothing was moved out of the application scope for
it, and before the channel existed the miss and a run with no prefix at all
produced byte-identical reports — the classification is only observable through
`coupling.cbo-app` / `coupling.ce-framework`, never through the finding set.

`UnmatchedFrameworkFinding` owns the message and stable occurrence projection;
the rule retains selector enumeration and eligibility. The message ends with the
sources that wrote `coupling.framework_namespaces`: the list is replaced whole, so
`FrameworkNamespaces` carries one sentence for every selector
(`ConfigurationDocument::writtenBy()`). A carrier not built from a document has
none and the sentence is omitted; the occurrence key never depends on it.

Two facts about the shape, both measured rather than chosen:

- **Framework classification has its own occurrence rule.** It runs independently
  of the class and namespace CBO switches.
- **It is a rule and not a `ConfigurationValidatorInterface`.** A validator's
  channel bypasses `fail_on` and can never be accepted by a baseline. A prefix
  that binds nothing is ordinary debt — a shared `qmx.yaml` may name a
  framework one repository does not use — so the finding answers to `fail_on`,
  `--disable-rule` and the baseline. Three mechanical guards hold that: the
  compiler pass refuses a channel declared by both producer kinds, the
  declared-channel fixture carries no `config-error` token, and an integration
  case pins exit 0 under `--fail-on=none` against the warning exit 1 under
  `--fail-on=warning`.

The binding universe is `FrameworkClassificationSites::names()` — the two
positions where the collector's own walk calls `isFrameworkSymbol()`: the target
of a measured class's outgoing edge, and the source of its incoming one.
`CouplingAnalysis` owns the predicate for both answers, so the rule cannot
disagree with the metric, and the universe is asked of the collector rather than
re-derived, so it cannot be wider than the classification. It was wider once:
enumerating both ends of every edge counted a measured class whose only edge
points at unmeasured code, which the collector never classifies, so a prefix over
it read as bound while it moved no metric. A test pins the number of call sites
the enumeration mirrors.
Two preconditions keep it quiet where a prefix is inert for a reason other
than its spelling: no dependency graph at all, and a graph with no edge in
it — the collector then had nothing to classify, and a correct project-wide
`qmx.yaml` must not be reported because someone checked one self-contained
file. The precondition is deliberately not "the run depends on code it did
not analyse": a prefix naming the project's own namespaces moves
`coupling.cbo-app` too, so a run whose edges all stay inside the analysed
set is one where prefixes bind and the channel must still speak.

When no `framework-namespaces` are configured, `coupling.cbo-app` = `coupling.cbo` and `coupling.ce-framework` = 0.

**CBO rule scope:** The `coupling.cbo` rule supports a `scope` option:

```yaml
rules:
  coupling.cbo:
    scope: application  # 'all' (default, uses coupling.cbo) | 'application' (uses coupling.cbo-app)
```

`scope` is a recognized rule-level option. It selects the class-level CBO metric;
namespace CBO configuration remains under `namespace:`.

---

## RFC — Response for a Class

`RfcCollector` provides entry-only `coupling.rfc-facts` on exact declarations.
Its file bag and numeric definitions are empty. `RfcVisitor` extracts each
`RfcClassFacts`; `RfcBodyResponses` retains scalar response rows per method or
property hook, with `RfcReceiverTypes` for declared/local type recognition and `RfcLocalFlow`
for conservative invalidation across uncertain flow. Metric-bag entries
survive worker serialization, repository merge and AST cache reuse.

`RfcGlobalCollector` alone declares and publishes `coupling.rfc`,
`coupling.rfc-own`, and `coupling.rfc-external`. It requires the raw entry key
and consumes exact callable owners and declaration-level inheritance edges.
`RfcTraitUseRows` encodes Core's `ResolvedTraitUse` in source order for both
projections, writing one row per excluded trait in an `insteadof` clause.
`RfcDeclarationFacts` decodes the rows. `RfcDeclarationIndex` owns the exact
roster, folded lookup candidates, callable joins and declaration parent edges.
`RfcEffectiveMembers` owns trait composition and original body/property
sources. `RfcPropertyTypes` resolves declared property types in their original
class or consuming-trait context. `RfcResponseResolver` resolves direct targets
and response membership. Namespace and project
sum/average/max/p95/count aggregates sample the final declarations once.

`RfcCollector::forComposition()` creates a fresh visitor for declaration-only
checks. Every named class, interface, enum and trait contributes an exact
header, even without imports: all four kinds affect unique trait lookup.
Only traits and consumers retain direct method headers. An anonymous ancestor
prevents callable ownership, so nested named declarations keep their imports
and adaptations but contribute no methods. Bodies, properties and hooks are
never scanned for responses in this mode.

`RfcGlobalCollector::prepareCompositionCheck()` checks the complete graph
roster and `RfcCompositionRows` validates identity, kind, row count and row
shapes before any source refusal. Validated method rows supply admission
without a callable join. The returned operation composes consumers in the
same graph order as full RFC, without resolving responses or publishing metrics.

```text
Coupling/
└── Rfc/
    ├── RfcCollector.php          # entry-only per-file facts
    ├── RfcVisitor.php            # exact named declaration traversal
    ├── RfcClassFacts.php         # scalar row extraction
    ├── RfcTraitUseRows.php       # ordered imports and adaptations for both projections
    ├── RfcCompositionRows.php    # compact header and row validation
    ├── RfcBodyResponses.php      # invocation traversal
    ├── RfcReceiverTypes.php      # declared/local receiver type evidence
    ├── RfcLocalFlow.php          # local invalidation across uncertain control flow
    ├── RfcDeclarationFacts.php   # global row decoding
    ├── RfcDeclarationIndex.php   # exact declaration/name/parent index
    ├── RfcEffectiveMembers.php   # trait members, hook and property sources
    ├── RfcPropertyTypes.php      # declared property type context and ancestry
    ├── RfcResponseResolver.php   # declared targets and response membership
    └── RfcGlobalCollector.php    # sole final metric publisher
```

These internal subjects change for different reasons: type recognition when
supported receiver evidence changes; local flow when invalidation changes;
the index when exact collection joins change; composition when effective
member selection changes; property types when declaring context or property
lookup changes; response resolution when target membership changes.
They share no generic run port, type engine or cross-capability state.

RFC is `|M| + |Ri outside M|`. M contains all declared methods, including
abstract methods, effective imported trait methods, and an enum's implicit
members. Every enum contributes `cases`; a backed enum also contributes `from`
and `tryFrom`. Aliases contribute separate exposed names; calls to their shared
original body remain inside M.
Class overrides and trait precedence exclude discarded bodies. Inherited
methods enter Ri only when invoked; their own bodies are not scanned for the
consumer. Effective imported trait bodies resolve `this/self/static/parent`
in the consuming declaration's context. Hooks keep their property spelling:
`p::get` and `P::get` are distinct members. Trait property hooks are imported
separately from method adaptations; conflicting property sources are omitted,
without attempting PHP property-compatibility validation.

Class-name aliases, fully qualified names and letter-case variants collapse
through Core name resolution and PHP class-name folding. A known receiver
without a declared method retains its class and method identity when ancestry
and trait composition are readable. Missing, ambiguous or cyclic ancestry
or unread trait composition uses the method-name
fallback; a directly named external class retains its resolved class name.
Unknown receivers share a lowercased method response. Typed non-variadic parameters,
properties, promoted properties, explicit construction, local assignment and
a direct positive `instanceof` branch supply narrow evidence. Reassignment
and compound write targets invalidate it. Alternative control-flow paths keep
independent local evidence; uncertain regions invalidate their written variables.
Return chains, array
contents and PHPDoc do not supply receiver types.

> **Note:** Global functions contribute separate response identities; property
> hooks contribute members. These adapt the original C&K class metric to PHP.
> First-class callables and PHP 8.6 partial applications are excluded unless
> the pipe or an immediate call runs them at once; dynamic method
> names are excluded, as are nested
> anonymous-class bodies and expressions outside methods. Unread traits add
> no invented methods; unresolved invocation targets retain their known
> receiver or the documented fallback. This is static evidence, not complete
> runtime dispatch resolution.

---

## Abstractness

**Collector:** `AbstractnessCollector`
**Type:** `GlobalContextCollectorInterface`
**Requires:** `size.class-count.sum`, `size.abstract-class-count.sum`, `size.interface-count.sum`, `size.implementing-enum-count.sum`, `size.trait-count.sum`
**Provides:** `coupling.abstractness`, `coupling.abstractness-own`
**Level:** Namespace

### Formula

```
A = (size.abstract-class-count + size.interface-count)
  / (size.class-count + size.trait-count + size.interface-count + size.implementing-enum-count)
```

> **Note:** Enums are not a construct of Martin's 1994 model, so mapping them onto it
> is a deliberate scope adaptation for PHP. A bare literal enumeration offers no
> substitution point -- it cannot be extended, subtyped or implemented -- so it is
> neutral: excluded from the denominator rather than counted as concrete. An
> `enum X implements Y` *is* a substitution point, a concrete implementation of a
> declared contract, and stays in the denominator via `size.implementing-enum-count`.
> Without that split, a namespace holding one interface and N enums implementing it
> would report `A = 1.0` while its implementations sit right beside it. The shape of
> the formula is unchanged; only the classification of one construct is.

`coupling.abstractness-own` applies the same formula to the unsuffixed counts —
the types declared in exactly this namespace — rather than to their `.sum`
subtree rollups. A namespace that declares no type of its own carries no
unsuffixed count at all and gets **no key**, not a zero: how far a package sits
from the main sequence is undefined where there is no package, and that silence
is what keeps a pure container out of the project average.

A namespace whose only declarations are bare enums has `totalTypes = 0`,
so its abstractness is absent. Distance is absent in that scope as well: a
missing denominator is not a measured concrete value.

The count inputs are exact discrete namespace sums. They are not fractionally distributed
over source contributors, so a namespace with one abstract class or interface and five
concrete types still computes as `1 / 6` rather than losing the abstraction in aggregation.

### Interpretation

| Value | Description                         |
| ----- | ----------------------------------- |
| 0.0   | All classes are concrete            |
| 0.5   | Balanced abstraction                |
| 1.0   | All classes are abstract/interfaces |

---

## Distance from Main Sequence

**Collector:** `DistanceCollector`
**Type:** `GlobalContextCollectorInterface`
**Requires:** `coupling.instability`, `coupling.abstractness`, `coupling.instability-own`, `coupling.abstractness-own`
**Provides:** `coupling.distance`, `coupling.distance-own`, project `coupling.distance-own.avg` and `.count`
**Level:** Namespace

### Formula

```
D = |A + I - 1|
```

A namespace missing either input gets no distance in that scope, not a
distance computed from 0: a namespace declaring only functions is in the
repository but not in the class graph, so it has no instability, and reading
that as 0 used to publish D = 1.0 for it.

`DistanceRule` reads only the own-scope `coupling.distance-own`,
`coupling.abstractness-own`, `coupling.instability-own`, `coupling.ca-own` and
`coupling.ce-own`. Its `min-type-count` option (default 3) counts own classes,
traits, interfaces and explicitly implementing enums; bare enums do not count.
The retired `min-class-count` spellings are refused. CBO keeps its existing
`min-class-count` option over own classes.

When `Ca = Ce = 0`, distance is absent in that scope: instability is a
convention rather than measured edge evidence. `DistanceRule` consequently has
no distance to judge there. No project sample or health input is fabricated
from that scope. Its population records that zero-edge namespace as outside the
distance population. Missing coupling inputs remain a data gap; when coupling
is positive, a missing distance remains a separate data gap.

`coupling.distance` stays the subtree value and carries **no project
aggregation**. The project publisher folds measured `coupling.distance-own`
values, weighting each own namespace by its eligible declaration count:
classes + traits + interfaces + explicitly implementing enums. Bare enums do
not enter this denominator. Each declaration belongs to one own namespace, so
parents with own types and their children are represented without double
counting. A namespace without measured own distance contributes neither a
zero nor a weight. `.count` reports measured namespace samples; if there are
none, the project average and count are absent.

The optional `rules.coupling.distance.include-namespaces` override uses the
same explicit namespace selectors. YAML takes a list of one-entry mappings;
the CLI takes one typed scalar, for example
`--rule-opt=coupling.distance:include-namespaces=subtree:App\\Domain`.
Auto-detected Composer namespaces remain a separate exact inferred set when
the override is absent.

`DistanceRule` requires the composed project namespace resolver and diagnostic
logger. Missing registrations refuse container construction, so namespace
admission and warnings cannot silently disappear through constructor defaults.

### Main Sequence

The main sequence is the line `A + I = 1`. The same distance can occur on
either side. The finding shows both inputs, marking missing values as
`unknown`. A threshold crossing alone gives no reason to add an interface.

---

## ClassRank

**Collector:** `ClassRankCollector` (PageRank, damping 0.85)
**Provides:** `coupling.class-rank`, `coupling.class-rank-share`
**Level:** Class

Raw PageRank `r` remains probability mass: ranks sum to 1 over the distinct
measured logical graph vertices. The new share is `r / (1 / N) = r * N`, where
`N` includes graph class-like vertices with a logical subject in the metric
repository, including isolates; unmeasured external vertices stay outside this
analysed PageRank population. Duplicate declarations do not increase `N`. An empty graph publishes
neither metric; a singleton publishes raw 1 and share 1. Both values are
projected to each exact declaration and have namespace/project max, average
and p95 aggregates.

`ClassRankRule` judges the share of exact PHP classes, including abstract
classes, with positive `coupling.ca`. Interfaces, traits and enums retain graph
rank evidence but are outside that rule population. The fixed share defaults
are warning 5 and error 10, in multiples of the uniform rank; equality reaches
the boundary. Overrides use the same units, with no project-size scaling.
The recommendation labels Ca as the number of direct dependents. PageRank
also reflects transitive dependency paths but the report does not count
transitive dependents. A single direct dependent can itself be a hub.
ClassRank, Distance and Instability messages use the shortest common precision from two through six decimal places
that distinguishes unequal value and threshold; a remaining collision is marked
as rounded. The underlying comparison always uses the unrounded share.

The share is relative to the current measured graph. Comparing different graph
populations requires keeping that scope in view. Prioritization reads only the
share, including its native measured-median fallback; raw probability is never
substituted for absent share. JSON top issues publish `coupling.class-rank-share`.

---

## Aggregation

### CouplingCollector

```php
new MetricDefinition(
    name: 'coupling.instability',
    collectedAt: SymbolLevel::Class_,
    classKeyScope: ClassKeyScope::LogicalName,
    directPublicationLevels: [SymbolLevel::Namespace_],
    aggregations: [
        SymbolLevel::Namespace_->value => [Average],
    ],
)
```

### AbstractnessCollector

```php
new MetricDefinition(
    name: 'coupling.abstractness',
    collectedAt: SymbolLevel::Namespace_,
    aggregations: [], // Computed globally
)
```

### DistanceCollector

```php
new MetricDefinition(
    name: 'coupling.distance',
    collectedAt: SymbolLevel::Namespace_,
    aggregations: [], // Subtree value; folding it would double-count
)

new MetricDefinition(
    name: 'coupling.distance-own',
    collectedAt: SymbolLevel::Namespace_,
    aggregations: [],
)

new MetricDefinition(
    name: 'coupling.distance-own.avg',
    collectedAt: SymbolLevel::Project,
)

new MetricDefinition(
    name: 'coupling.distance-own.count',
    collectedAt: SymbolLevel::Project,
)
```

---

## Declared options and effective bands

Ce, CBO and distance expose `NamespaceControl::decisionBand` for one
namespace. Effective options retain each threshold's source through level
selection and overrides. An unjudged subject can show configured options;
only an observed comparison establishes that the rule applied them.

`Configuration/ThresholdSources` keeps each winning scalar origin through selection and overrides.
Finding's `NamespaceThresholds` freezes the comparison. Distance
keeps its inclusion list in `DistanceOptions`; `DistanceNamespaces` owns
selector validation. For Ce and CBO, `ReadsNamespaceLimits` reads each concrete
class's fallback, `NamespaceBand` selects the pair and
`LimitedCoupling` supplies the shared audit switch, scope heads and limits.
`LimitMetric` pairs each producer with its audit channel. `LimitValidator`
checks that the injected options belong to that producer before using them.
`NamespaceLimits` validates selector spelling even on removals. Configuration
consumes `false` at the exact key and retains the removal writer.
`NamespaceSelection` checks the mode after activation, independently for the
project and invocation. A null result of `NamespaceBand::forNamespace()` skips
the subject before admission and comparison. Both rules record the selected
options (or the ignored fallback on a miss) for the watched subject before
this return. The selection retains the mode writer and effective removal
origins across named pair selection and threshold overrides.
`NamespaceObligations` reconciles selector witnesses and measurement coverage
before rule filtering. Local measurements never certify a changed project band.
`NamespaceLimits` validates complete pairs in every layer and picks exact
before deepest subtree. A resolved pair opts the namespace level in, unless
disabled. `LimitAudit` tests every selector against `NamespaceRoster`, which
joins exact declarations to graph facts independently of aggregate rows.
`NamespaceMeasurements` reconciles each selected namespace with a real
comparison or a verified size exclusion and reports source gaps from the
measured scope. `LimitMiss` names the canonical spelling when a selector
matches only a variant and keeps occurrence identity stable across writer
changes. `CboLimitValidator` and `EfferentLimitValidator` declare the
project audit channels. A proven miss is a configuration error, including for
installed limits. An observed witness stands even with incomplete scope. Active
selectors request scope evidence via `NamespaceLimitOptionsInterface`.
The validator records `selector:` followed by the displayed selector on its
producer when the execution requests that answer.

Class CBO is active by default. `NamespaceCboOptions` defaults to inactive
without changing either namespace measurement in a full run. An explicit
resolved `namespace.enabled` wins, including inherited `false`. Otherwise a
written namespace `warning`, `error`, `threshold` or `min_class_count` enables
the check even at its default value. Rule-level bands reach both levels;
`scope`, class settings, an empty map and root `enabled: true` alone do not
activate the namespace. Root `enabled: false` disables both levels.

The namespace fallback is 14/20 with at least three own classes. `strict`
and `legacy` set only class CBO bands. Both boundaries are validated even
when disabled. Selection and inline overrides cannot activate an inactive
level. See [Coupling decisions](DECISIONS.md).

`EfferentRule` (`coupling.ce`) limits outgoing dependencies alone and is off
until a level gets a limit or a switch. Rule-level `enabled: true` reaches both
levels, a level's own `enabled: false` wins, and a limit never switches
anything off. The rule takes no rule-level band: a class and a whole namespace
share no sensible number. The defaults are 14/20 and 40/60; the namespace level
has no class-count floor, because Ce is a count and not a ratio. See
[Coupling decisions](DECISIONS.md).

CBO and instability declare their class/namespace forms and bands. A top-level
band shorthand spreads to both levels in its own layer before winners are chosen;
explicit writes to the same expanded leaves conflict in that layer. Independent
level settings such as enabled are preserved. Different layers merge leaf
writes. `fromResolved` constructs typed options and judges each effective
band including default halves. Direction, formulas, default numbers and the
framework-namespace evidence model are unchanged. DoD includes lower-layer
malformed refusal, distinct-level writes and coherent effective bands.

## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../../docs/DECISIONS.md#module-boundaries).

CBO and instability reuse their full source declarations at each native
class or namespace invocation. Missing publications, own class or type minima
and afferent minima are eligibility gates before severity selection. CBO
retains its scope-specific metric choice; instability keeps publication
presence before its afferent check. Framework-selector accounting first
judges whole-project scope, then graph availability, then the actual names
classified by coupling. An unknown graph contributes one invocation; an
empty configured selector roster contributes none. Known selector rosters
retain their configured-selector unit.

Coupling rules use Finding’s protected population declaration factories. Their
source-owned lazy inputs retain namespace admission before metric reads and
exact PHP-kind checks before class bag acquisition. The ClassRank finding
builder receives the same full declaration used by its invocation.

> **Note:** `coupling.class-rank` is computed on logical class names. Namespace
> aggregates sample physical declarations, so a logical name's graph value
> contributes once per declaration. Namespace sums/counts/averages are
> declaration-weighted, rather than graph-node or inheritance-edge counts.

Invalid trait method composition carries the exact declaration through
`TraitCompositionFailure`; Run refuses that source file and publishes the rest
of the analysis with incomplete coverage.
RFC resolves trait consumers in graph declaration order before inspecting
calls. Both passes use the same effective-member cache. A call to a later
consumer cannot cause its file to be refused first.
