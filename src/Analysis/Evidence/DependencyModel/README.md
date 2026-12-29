# DependencyModel

## Subject, promise and ownership

- **Subject:** dependency evidence between logical PHP classes and namespaces.
- **Promise:** preserve collected dependency occurrences and expose a graph with
  deterministic class, namespace, afferent, and efferent coupling views — for a
  namespace, in both of the two scopes it can have.
- **Semantic owner:** `Analysis.Evidence.DependencyModel`.
- **Owned paths:** `src/Analysis/Evidence/DependencyModel/` and
  `tests/Analysis/Evidence/DependencyModel/`.
- **Non-goals:** collection sequencing remains with `Analysis.Run`; cycle
  detection belongs to its own leaf and is not DependencyModel state.

## Structure

```text
DependencyModel/
├── Contract/
│   ├── Dependency.php
│   ├── AttributeSite.php
│   ├── ClassLikeDeclaration.php
│   ├── DependencyFactsInterface.php
│   ├── DependencyGraphBuild.php
│   ├── DependencyGraphBuilderInterface.php
│   ├── DependencyGraphInterface.php
│   ├── DependencyLocationInterface.php
│   ├── DependencyRelationTokens.php
│   ├── DependencyTraversalParticipantInterface.php
│   ├── DependencyType.php
│   ├── DocumentedTypeSyntaxInterface.php
│   ├── ExternalClassSpellingInterface.php
│   ├── GraphInputEvidence.php
│   ├── Observation/
│   │   ├── GraphObservation.php
│   │   ├── GraphQueries.php
│   │   ├── GraphRecords.php
│   │   └── SpellingBindingInterface.php
│   ├── ObservedGraphBuilderInterface.php
│   ├── Reach/
│   │   ├── ReachIndex.php         # ordered adjacency, physical site order, optional implementation steps
│   │   ├── ReachLimit.php         # exhausted dimension and configured limit
│   │   ├── ReachOutput.php        # cumulative result, hop and preview allowances
│   │   ├── ReachTree.php          # distances and forward steps
│   │   └── ReachWork.php          # one operation's work allowance
│   └── TypeShape.php
├── Extraction/
│   ├── DependencyContext.php     # current declaration shared by native and documented references
│   ├── DependencyRecorder.php
│   ├── DependencyResolver.php
│   ├── DependencyVisitor.php     # records documented sites before native dispatch
│   ├── Docblock/
│   │   ├── DocblockScope.php      # binding scopes and resolved sites in occurrence order
│   │   ├── DocumentedClassName.php
│   │   └── DocumentedTypes.php    # admitted tags and local binders
│   └── Handler/                  # position/site-aware extraction family
├── Observation/
│   ├── DeclarationRecord.php     # exact declaration identities and body facts
│   ├── GraphAdmission.php         # detached input and physical occurrence sites
│   ├── GraphRecord.php           # typed positional fields
│   ├── GraphRecordStream.php     # bounded record consumption, nodes and spelling calls
│   ├── OccurrenceRecord.php      # original dependency kinds and sites
│   ├── ReplayBudget.php           # preflight for canonicalization and graph indexing
│   └── SpellingReplay.php         # exact ordered answers for one pass
├── Projection/
│   ├── DependencyFacts.php       # declaration and ordinary facts for assignment verification
│   ├── NativeGraph.php           # native inventory and coupling
│   └── OrdinaryGraph.php         # architecture, exports and cycle adjacency
├── Query/
│   ├── Crossings.php             # established directions and occurrence counts
│   ├── CycleComponents.php       # eligible class and projected group SCCs
│   ├── CycleCut.php              # one cut across the residual cyclic components
│   ├── EdgeSelection.php         # directed ordinary occurrence previews
│   ├── Membership.php            # per-query endpoint labels and uncertainty
│   ├── OccurrenceSite.php        # directed site order and relative locations
│   ├── Reachability.php          # grouped neighbor previews
│   ├── ShortestPaths.php         # bounded lexical path selection
│   └── Traversal.php             # minimum distances and tied final occurrences
├── Reach/
│   ├── Adjacency.php             # outgoing and incoming hops per vertex
│   ├── Allowance.php             # checked reservations before multiplication
│   ├── BreadthFirst.php          # search queue and reverse successor selection
│   ├── DemandedTypes.php         # second vertex per demanded type, leading to its subtypes
│   ├── Hop.php                   # one occurrence between two vertices
│   └── ShortestPaths.php         # private link tables behind the read-only ReachTree
├── CanonicalGraphInput.php       # canonical logical projections plus spelling evidence
├── DependencyIdentityCanonicalizer.php # PHP class identity folding for graph inputs
├── ClassCouplings.php        # class boundary-crossing occurrences and distinct degrees
├── DeclarationEvidence.php       # exact facts, named self-inheritance and declaration occurrences
├── DependencyGraph.php
├── DependencyGraphBuilder.php
├── GraphGrowth.php              # heap checkpoints for growing graph tables
├── LogicalGraphInventory.php     # logical class universe and namespace regions
├── NamespaceCouplingBuilder.php  # own and subtree namespace coupling construction
├── NamespaceCouplings.php        # both coupling scopes of every namespace
├── SpellingObservation.php       # ordered external spelling calls for one build
├── StringSet.php                 # unique-dependency counting for coupling
└── UnplacedExternalClassSpelling.php
```

## Public surface

The model exposes graph/value contracts, `DependencyTraversalParticipantInterface`
and `DocumentedTypeSyntaxInterface`. Each participant receives a fresh syntax
adapter at construction. Infrastructure's `PhpDocSyntax` implements this
port; `DocumentedTypeSyntaxFactory` and `DependencyModelConfigurator` use
it to compose workers and the coordinator. The participant controls file
resets, statement order, accepted tags and dependency emission.
`DependencyGraph`, `DependencyGraphBuilder`, `NamespaceCouplings`,
`ClassCouplings`, `LogicalGraphInventory`, `DeclarationEvidence`,
`StringSet`, and every type under `Extraction/` are internal implementation
details.
`DependencyLocationInterface` exposes a structured relative file and line so
Finding consumers can project DependencyModel-owned extraction locations
without parsing their wire representation. `Analysis\Finding\Contract\Location` also
implements the contract; when dependency evidence already carries that type,
findings preserve the same object identity.

`DependencyGraphBuilderInterface` accepts dependency occurrences together with
named `ClassLikeDeclaration` facts. The facts retain degree-zero declarations,
their exact `DeclarationPath`, declaration kind, direct `__toString()` state and
trait-alias state. Each fact also has an independent logical projection for
graph canonicalization. Rewriting that projection never rewrites the exact
declaration identity. The builder derives all ancestor namespaces locally and
preserves dependency encounter order and coupling semantics.

`ObservedGraphBuilderInterface::buildObserved()` also returns `GraphInputEvidence`
in `DependencyGraphBuild::$input`. Ordinary builds leave it null. The evidence
shares the ordered occurrences and declarations supplied to canonicalization,
including repeated occurrences and edges later filtered out. Names are resolved
FQNs, so PHP aliases and tokens cannot be reconstructed. `SpellingObservation`
records only actual resolver calls, including misses, and releases the resolver
with the build frame. Optional `maxEntries` and `maxBytes` limit this journal
per build. Each call costs one row and the byte lengths of the question and
any positive answer. Overflow immediately drops the journal and leaves
`DependencyGraphBuild::$input` null. The resolver still answers every ordinary
question in the same build. Direct calls without limits keep their original
behaviour. A miss does not distinguish an absent declaration from an
unreadable one. Replay must derive the canonical map from these inputs and
compare it with `canonicalByFold` before trusting the result.

`SpellingBindingInterface::usesSpelling()` checks the builder's actual adapter
by identity even when no placement was attempted. `GraphObservation::capture()`
accepts an independent closed source. The existing canonicalizer must make
exactly the recorded calls, receive the same answers and reproduce the ordered
canonical map. A mismatch or insufficient budget returns null. A missing
answer in the closed source must signal unavailability separately from an
observed miss. No source, original graph or arbitrary location adapter survives
capture. Run checks the physical roster and declaration sites. At capture,
`GraphAdmission` reads each occurrence's file and line once and validates
the exact values it retains: the file must match the source declaration's
relative path and the line must be positive. A foreign location can change
after the roster check, so that earlier read alone cannot establish the site.

`GraphObservation::$input` preserves all resolved occurrences in order.
`$statusByFold` covers every key in the canonical map, including targets
filtered from ordinary projections. A local declaration wins (`declared`),
then an installed declaration or supported PHP built-in (`external`); the
rest are `unresolved`. External declaration locations are unknown; an edge's
location is always the source site. `facts()` projects the verified spelling
map directly into `DependencyFactsInterface`: named declarations, declaration
edges, ordinary classes and ordinary occurrences in encounter order. It uses
the full builder's retention and inventory rules and skips coupling, cycle
and namespace indexes. `graph()` still builds the full `DependencyGraphInterface`,
which extends that contract, with a new replay cursor on each call.

`GraphRecords::encode()` yields positional lists: `counts` for the four
groups, then `declaration`, `edge`, `node` and `lookup` rows in order.
The encoder indexes physical declarations only. Each occurrence references
its declaration by zero-based position, inheriting its exact file and source
spelling, and carries its own line. Repeated edges remain separate. Each node
stores its fold, winner and status. Strings retain their original bytes.
`decode()` bounds the input lists, checks source links and occurrence shapes,
then calls `GraphObservation::capture()` with the closed spelling source and
compares the ordered statuses. Invalid records raise `UnexpectedValueException`.
`decode()` and `facts()` accept a heap checkpoint for the duration of the call.
It receives bytes for an upcoming table allocation or zero to check current use.
Keep the same ceiling through admission, spelling replay and projection, including
work after the last row. Checkpoint failures propagate unchanged. Only a failure
from the closed spelling source becomes an unavailable spelling during decode.
Snapshot owns framing, byte transport and record length limits. On a fixed
read, `Snapshot/Format/ObservationReader` joins graph declarations to the
independent declaration sites supplied by Run.

`Observation/` owns admission and replay. `GraphObservation` checks the shared
`DependencyIdentityCanonicalizer::spellings()` result and requires all lookups
to be exhausted before `SpellingReplay` classifies names. Only full builds collect mixed-spelling
diagnostics. Rewritten declarations and occurrences share immutable canonical
paths within a projection and retain their individual declaration sites.
`CanonicalGraphInput::project()` applies
the winners to declarations and occurrences when building a graph. Capture
therefore checks the spelling decisions without constructing rewritten edges.
Positive entry and byte limits reserve
index slots and string storage before reconstruction, including both inventories,
escaped keys, every occurrence's parent scopes and the opposite endpoint in
each crossing. ASCII folding preserves byte lengths and separator counts.
These conservative charges can refuse a graph with many duplicate edges;
they estimate simultaneous storage, not total allocation traffic or PHP heap size.

PHP class identities are folded case-insensitively before the graph is built.
Resolve native spellings first. A documented variant of an existing name
inherits its spelling without another placement attempt or a change to the
native diagnostic. Only new logical names need a second resolution pass.
For analysed declarations, the byte-smallest observed spelling is canonical.
For external classes, `ExternalClassSpellingInterface` supplies an installed
declaration's spelling only when at least one observed variant places with exact
case. Otherwise the observed byte-smallest spelling is used. Mixed-spelling
warnings describe only groups with two or more observed variants; a singleton
has no placement-status warning. Both edge endpoints and the logical projection of declaration facts are
rewritten, while every exact `DeclarationPath`, declaration kind and body fact
is preserved. Canonical self dependencies are discarded from ordinary graph
views. A named class's self-`extends` alone survives in the declaration view,
with its original exact source ordinal and location; this preserves an
inheritance-loop fact without adding a coupling edge.
`DependencyGraphBuild` returns the graph together with deterministic
`MixedSpelling` evidence; the evidence is kept outside
`DependencyGraphInterface` because it describes construction input rather than
a graph query.

An edge keeps its source and target logical projections independently from its
exact source declaration for the same reason. Type edges name a declaration
position (`type_hint`, `property_type`, or `constant_type`) and carry a separate
`TypeShape` (`single`, `nullable`, `union`, `intersection`, or `dnf`). Attribute
edges carry an `AttributeSite`; member, promoted-parameter, hook, nested-callable
and nested-class sites remain distinguishable without inventing relation kinds.

`Dependency::isSignature()` identifies direct named `extends` and `implements`
and public or protected native member types on each occurrence. A promoted
type qualifies through either the constructor or the property. An explicit
setter parameter follows write visibility, including on promoted properties.
Nested functions, closures and anonymous class members contribute no signature
to the enclosing declaration. A nested named class starts its own scope.
The flag survives worker transport, canonicalization and the mandatory last
field of the private `edge` record. It does not change relation kinds, site
ordering, coupling counts or the snapshot export schema.

A reference recorded while the traversal is inside an attribute's arguments —
`Foo::class`, a constant or enum case, `new Foo()`, or a closure's signature and
body there — has the kind `attribute_argument`, not the kind the same expression
has in code. The attribute's own name keeps `attribute`, including an attribute
on a closure inside an argument, and an anonymous class's `extends`,
`implements` and `trait_use` keep theirs. The edge carries no `AttributeSite`
and no `TypeShape`. `DependencyVisitor` counts the attributes it is inside, per
named declaration, and brackets each handler dispatch with that state, so no
handler knows the kind. Coupling counts distinct targets, so the kind moves no
coupling value; it does move layer `relations:` matching, layer-violation
identity and the `sites[].kind` of a JSON snapshot export.

`DependencyRelationTokens` owns the vocabulary users write to name dependency
kinds in `relations:` and `ignore-relations`: every `DependencyType` value plus
the aliases `inheritance`, `static_access`, `type_reference` and
`runtime_check`. `attribute`, `attribute_argument` and `docblock` belong to no alias.

### Documented types

The visitor reads attached PHPDoc blocks once by physical offset inside a
named class-like declaration. It skips comments on empty statements and
trailing comments without a statement. `phpstan/phpdoc-parser` supplies the type tree
and tag line. The visitor replays namespace and import statements as it
encounters them. A reference keeps the exact owning declaration, its
resolved logical target and the physical line of the tag, even when the
type spans multiple lines. A matching native reference remains a separate
occurrence.

Read `@param`, `@return`, `@var`, `@property`, `@property-read`,
`@property-write`, `@method`, `@throws`, template bounds, `@extends`,
`@implements` and `@use`. Local aliases and templates shadow class names.
Explicit class imports take precedence over pseudo-types such as `resource`.
The syntax adapter identifies positioned blocks and deduplicates offsets
per file before returning their bindings and raw names.
A malformed supported tag prevents publication from its block. Recovered
binders still shadow names; if recovery loses a binder, skip unqualified
names in that scope. If speculative parsing exhausts its allowance,
the adapter withholds all references in the block and reports unknown
bindings only when it encountered a possible binder tag. Reset imports
and bindings for every file.

### Graph projections

`ClassCouplings` carries each class's outgoing occurrences, incoming occurrences,
Ce and Ca in one canonical-key row. The graph builds that row from the supplied
views without changing occurrence order, duplicates or precomputed degrees.
`NamespaceCouplings` remains the sole holder of namespace coupling scopes;
`Projection/OrdinaryGraph` holds the ordered ordinary stream.
`LogicalGraphInventory` carries the independently supplied logical class universe
and namespace regions. `DeclarationEvidence` carries exact named declaration
facts and ordered declaration occurrences. Each view preserves its supplied
keys, duplicates and encounter order, including through cloning and serialization;
none derives inventory membership from coupling degrees.

`getAllDependencies()`, `getOrdinaryClasses()` and `getOrdinaryNamespaces()`
include documented types for policy and export. `getCycleDependencies()`
indexes outgoing occurrences for class cycles before relation filtering.
The per-class coupling lists, degrees, `getAllClasses()`, `getAllNamespaces()`
and namespace rollups use native evidence only.

### Observation queries

`GraphQueries` takes a verified `GraphObservation`. Snapshot's `Questions`
resolves class names to canonical spellings, receives positive limits from
Console and supplies group membership. `neighbors()` indexes
`getAllDependencies()` for one call, filtering by kind or relation alias before traversal.
`deps` follows outgoing references;
`dependents` follows incoming ones. Both exclude the root and keep every
occurrence at the minimum distance, including duplicate sites and ties across
parents. Sites always describe the original direction.

The callback runs once per reached class after traversal. Its distinct labels
select the groups containing that class; an empty list puts the reached
class in the last bucket, identified by a null name. Without
a callback each class forms its own group. Groups and members sort by name
bytes; sites sort by source, target, relative file, numeric line and kind.
Each list has its own limit and `omitted` count.

`paths()` walks backwards from the destination through the full level where
the source appears. It counts logical suffixes once per distinct next class
and selects only the first `min(maxPaths, limit)` sequences in byte order,
using the first sorted site per step. Counts saturate at the platform integer
maximum; `lowerBound` marks a potentially understated omitted path count.
Each path retains both endpoints and reports omitted steps beyond `limit`.
Identical endpoints yield one empty path; disconnected endpoints yield none.

`edges(from, to, limit, groups)` selects directed ordinary occurrences by
exact endpoint membership, including within a group. Each matching occurrence
appears once, even with repeated labels. Equal sites retain their multiplicity.
`cycles(limit, groups)` returns sorted multi-member strongly connected
components with separate omitted counts for components and members. With no
callback, labels are class names and cycles apply the same `cycleEdges()`
filter as `getCycleDependencies()` directly to ordinary facts, without building
coupling indexes.

`Crossings` counts ordinary links between different established groups: distinct
class pairs, references and the first site in site order. An established class
has one group; two are refused. A class without a group or with contenders
contributes to no direction, so it cannot bridge unrelated edges, and alternative
owners cannot jointly establish a crossing. Skipped uncertain endpoints set the
uncertainty flag. Group cycles are the components of these directions; each
carries its own `crossings` from the fewest pairs, then references, then names.
`matrix(limit, groups)` returns every direction by source and target name, plus
`externalReferences`: references to an undeclared class without a group.
Both make one pass over the facts and keep one entry per direction and class
pair. For uncertain owners `edges()` lists links these counts leave out.
No query produces findings.

`GraphQueries::proposeCut()` selects the original component before partitioning
its occurrences through the caller's mark predicate. `Crossings` counts each
partition independently. `CycleComponents::internalLinks()` drops links between
residual components. `CycleCut` uses endpoint byte order for equal costs and
returns the combined selection before any preview. Its restoration allowance
belongs to one question. Keep the ordinary list independent of marks.

For both methods the callback returns `groups`, `uncertain` and `provisional`
once per distinct class encountered. Top-level flags cover all ordinary
endpoints, including unassigned classes and hidden rows: a missing assignment
can hide a match or a return path even when the answer is empty. Individual
edge flags cover just the two endpoints of that occurrence.

### Bounded static reach

Architecture and Snapshot build a run-local `Contract/Reach/ReachIndex` from
`DependencyFactsInterface` and one `ReachWork` per operation. Both the live
graph and detached facts supply the same canonical class spellings
(`SymbolPath::toString()`), isolated declarations and ordinary occurrences,
including documented references. Only declarations can start a forward
search. An external or unresolved target is terminal; a reverse question
can start there after resolving its subject against the observed names.

`multiSourceReach()` admits roots and subsequent vertices, in either
direction. Supply a stable predicate or null for unrestricted admission.
Pass `depth: 1` for direct consumers. For a second pass over possible roots,
reject vertices the proven tree reaches in the node predicate, including at
seeding. Treat a vertex as opaque: only `ReachTree::reaches()` accepts it.

`throughImplementations()` returns an index that also descends from a
*demanded* type to its declared subtypes, transitively. A reference demands
its target unless it names one exact class (`extends`, `implements`,
`trait_use`, `new`, an applied attribute) or is PHPDoc naming the source's
own parent (`@extends Base<Item>`). So inheritance
alone never leads to siblings; naming the parent in a type hint, a constant or a
static call does. A subtype's own `@param Base` is given up with it, because
the graph does not record the tag. Roots name themselves only. A supertype
outside the project, a trait and an edge describing an anonymous class lead
nowhere. Policy bans use the plain index ([why](../../Policy/Architecture/DECISIONS.md#indirect-reach)).

A demanded type with subtypes has a second vertex whose neighbours include
them. It replaces the plain vertex among the neighbours of any one source,
keeping one vertex per class sequence, which the lexical order relies on.
Its first occurrence is one that demands the target, then a descent, then
the rest. A path can therefore name a class twice: `Base`, `Helper`, `Base`
as a demanded type, `Impl`. A reverse tree omits a type that only leads down
to the target. Steps carry `from` and `to` along the path; an
`implementation` step keeps the subtype's `extends` or `implements` occurrence.

`ReachTree::names()` yields
discovery order including roots; `distance()` returns null for absence.
`shortestPath()` returns null for absence, an empty list for a root and
otherwise one complete list of forward steps with their occurrences. The existing
`neighbors()` preview keeps every tied final site and has separate limits.

FIFO over ordered roots and outgoing sites chooses the bytewise least
forward class sequence among shortest paths. A reverse search chooses the
first admitted forward successor reducing distance by one at each reached
non-root, once per search. `ReachIndex::compareSites()` extends the ordinary
site order with exact declaration (including ordinal), shape, attribute site
and declaration flags. After adjacency sorting, a search takes linear time
in vertices and occurrences, plus root sorting; reconstruction takes one
step per hop. No tree retains the adjacency or predicates.

`ReachWork::charge(units, count)` checks the product before multiplication.
Indexing charges each physical declaration and ordinary occurrence once.
Adding implementation steps charges every hop of the resulting adjacency.
`forOperation()` shares sorted adjacency across bans and charges this same
cost to each independent budget. Previously returned trees keep their budget.
Search charges each discovered vertex and each inspected adjacency, including
reverse successor selection. Callers charge classification, joins, gaps and
other policy work against the same allowance. The default is 100,000,000.

Share a `ReachOutput` across prepared results. Call `reserveResult()` before
retaining a result, passing every repeated identity and label component;
`reserveText()` covers additional fields before concatenation. Each result
reserves 4096 bytes and each `reserveHop()` reserves 512 bytes plus four
times the byte lengths of names, kind and file. Text fields also cost four
times their lengths. `shortestPath()` charges work and reserves output before
appending each hop. Callers do both for any boundary steps they add.
`ReachOutput::preview()` allows 50,000 combined results and steps within the
default 64 MiB estimate. Only reconstruct selected rows. On `ReachLimit`
(`work`, `output_bytes` or `preview`) discard the operation; no partial
witness is returned. Console owns diagnostics and remedies.

### Built-in targets and declaration evidence

The builder leaves every edge whose target is a class PHP itself declares out
of the coupling view — the per-class dependency lists,
`getAllClasses()`, Ce/Ca and both namespace scopes — because coupling to the
standard library is not architectural risk. An `extends` edge is kept in
`getAllDependencies()` (and its target in `getAllClasses()`), because NOC
reads inheritance from it, but it is in no per-class dependency list and
counts toward no Ce, Ca or namespace scope: `extends \RuntimeException` is no
more coupling than `implements \Countable`, and a consumer computing CBO from
the per-class lists agrees with Ce and Ca without deciding again what a PHP
class is.

`getDeclarationDependencies()` answers a different question — what a
declaration states about itself — and keeps every `extends`, `implements`,
`trait_use` and attribute edge, PHP target or not, in encounter order. Layer
membership reads it (`Policy\Architecture\Layer\ClassContext\ClassContextFactory`): read from
the coupling view, a class declaring `implements \JsonSerializable` is
indistinguishable from one that does not. Adding an edge to this view moves no
coupling metric; adding one to the coupling view does. DIT also reads this
declaration view, including named class self-`extends` after case folding, so a
self cycle is distinguishable from a root. Ordinary self references, interface
self-`extends`, and nested-anonymous declaration policy are not widened.
`getAllDependencies()`, per-class lists, Ce/Ca, namespace coupling, ClassRank,
DOT projection and circular-dependency views remain free of canonical self
edges. Snapshot JSON exposes the recorded input occurrences before ordinary
graph filtering.

`ClassLikeHandler` records the interfaces PHP gives an enum without their being
written: `UnitEnum` on every enum and `BackedEnum` on a backed one. Direct
`__toString()` declarations and direct trait adaptations that alias a method to
`__toString` are stored on `ClassLikeDeclaration`; they are not synthetic
`Stringable` edges. A declaration reader can therefore evaluate class, parent
and trait closure without changing coupling or inventing an edge for a
degree-zero trait. An anonymous class never publishes a declaration fact, so a
nested `__toString()` cannot mark its named owner.

### The two namespace coupling scopes

A namespace that both declares classes and contains sub-namespaces is two things
at once, and the graph answers for both:

- `getNamespaceCe()` / `getNamespaceCa()` — the **subtree rollup**, over
  prefix-based boundary semantics: a dependency is a crossing when one side is
  inside the namespace or below it and the other is outside. An edge between two
  of its sub-namespaces is internal.
- `getNamespaceOwnCe()` / `getNamespaceOwnCa()` — the **own scope**, over exact
  namespace equality: only the classes declared in that namespace itself, with a
  sub-namespace outside like anything else.

Both scopes travel in one `NamespaceCouplings`, as one row of four counts per
namespace rather than as four separate maps: nothing reads a Ce without meaning
a scope, and a caller holding the four apart can pair a subtree Ce with an own
Ca — a ratio of two different regions, and one nothing would report. The rollup
pass names parent namespaces the own-scope pass never saw, so a namespace
present in one scope only answers zero in the other instead of falling out of
the index.

For a namespace without sub-namespaces the two coincide. The builder computes
the own scope for every namespace first and then derives the rollup from it, so
the rollup pass returns a changed copy rather than overwriting what it read:
the parent's own value has to survive the pass that replaces its published one.
Only the own scope partitions the declarations, which is what a project-level
fold of a namespace-collected metric is taken over.

`Dependency::$describesNestedAnonymousClass` marks an edge whose type is a
declaration fact (`extends`, `implements`, an attribute, or `trait_use`) of an
anonymous class nested in `$source`, rather than of `$source` itself — an
anonymous class has no declaration identity of its own, so
`DependencyVisitor` has nowhere else to attach the edge. The field changes
nothing about the edge's `DependencyType`, coupling or ClassRank. Snapshot JSON
preserves `describesNestedAnonymousClass` on the occurrence. Declaration readers
outside this module (`Design\Inheritance\DitGlobalCollector`, `NocCollector`,
`Policy\Architecture\Layer\ClassContext\ClassContextFactory`) skip a flagged edge instead.
See [Dependency model decisions](DECISIONS.md).

`Dependency::$interfaceExtends` marks an `extends` edge an interface declares
(`interface I extends J`). The same `DependencyType::Extends` names a parent
class when a class declares it, and the graph carries no declaration kind
otherwise, so a reader asking which interfaces a declaration has needs the
flag to count `J` for `I` without counting a parent class for its subclass.
Declaration readers use the flag to distinguish interface inheritance from
class inheritance: DIT and NOC do not count an interface as a parent class or
child class. Coupling retains its dependency semantics. `snapshot:export`
includes `interfaceExtends` in each JSON occurrence.

`DependencyGraphInterface` exposes the named declaration stream beside edge and
coupling queries. Declaration facts are graph evidence, not a lifecycle port or
metric. The graph query boundary remains the stable contract used by graph
builders, analysis, projection and measurement consumers.

## StringSet

An immutable set of unique strings, used by the builder to accumulate each
namespace's efferent and afferent dependencies without counting a class twice.
It lived in `Core` until its subject was named: `Core` holds primitives with no
natural leaf owner, and this one has exactly one.

It is immutable: `add`, `addAll`, `filter`, `union`, `intersect`, `diff` and
the static `fromArray` never modify the receiver. They do not always allocate,
though — `add` returns the receiver when the value is already present, and
`addAll` returns it when every value is, which is what
`itReturnsTheSameInstanceWhenAddingADuplicate` pins. Identity is therefore not
a safe proxy for "nothing changed". It implements `Countable` and
`IteratorAggregate`, and answers `contains`, `isEmpty` and `toArray`.

`StringSet` is private to DependencyModel. Before sharing it, review the owner
and the API needed by the other module. Exposing the type in `api` would make
it available to all ordinary consumers allowed to depend on DependencyModel.

## Extraction and worker reconstruction

`DependencyTraversalParticipantInterface` is a DependencyModel-owned promise
to its named consumers and extends php-parser's `NodeVisitor`. The caller invokes
`beginFile(RelativePath, FileDeclarationIndex)` before traversal, feeds AST
events through the visitor lifecycle, and reads the exact `list<Dependency>`
from `dependencies()` plus the exact `list<ClassLikeDeclaration>` from
`classLikeDeclarations()` after traversal. The collection fold and worker wire
format carry both streams; graph building must not reconstruct declarations
from edge endpoints. The index is handed over per file
because the same participant instance serves both traversal paths, and the
number it puts in an edge's source declaration must belong to the path it is
currently taking part in. `DependencyResolver`,
`DependencyVisitor`, `DependencyRecorder`, and the handlers remain private to
the extraction family. Parallel worker bootstrapping reconstructs the participant from the
same internal configuration used sequentially; it does not serialize a visitor
or allow other modules to import extraction internals.

Same-build worker messages transfer `Dependency` and `DependencyLocation` as
tuples to avoid retaining PHP property tables for every occurrence. Keep the
exact declaration and both logical endpoints separate. Each edge retains its
location object, carries one optional syntax value and restores flags from the
same bits used during extraction. Extraction locations recheck the positive
line on restoration. Snapshot records have their own codec.

## Test ownership

The module owns these Unit test classes under
`tests/Analysis/Evidence/DependencyModel/Unit/`:

- `DependencyTest`, `DependencyGraphTest`, `DependencyGraphBuilderTest`, `GraphObservationTest`, `GraphQueriesTest`, `CycleCutTest`, `GraphRecordsTest`,
  `NamespaceCouplingsTest`, and `StringSetTest` at the root
- `AttributeSiteTest`, `ClassLikeDeclarationTest`, `DependencyRelationTokensTest`,
  and `TypeShapeTest` in `Contract/`
- `DependencyResolverTest`, `DependencyVisitorTest`, and
  `DuplicateDeclarationEdgeSourceTest` in `Extraction/`
- `TypeDependencyHelperTest` in `Extraction/Handler/`
- `ReachIndexTest`, `ImplementationReachTest` and `ReachBudgetTest` in `Reach/`

Run them with:

```bash
vendor/bin/phpunit --no-coverage tests/Analysis/Evidence/DependencyModel/Unit
```


## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../../docs/DECISIONS.md#module-boundaries).
