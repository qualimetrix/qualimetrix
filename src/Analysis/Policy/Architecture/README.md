# Architecture policy

`Analysis\\Policy\\Architecture` owns declared-layer policy: the `architecture:`
configuration section, layer membership preparation, diagnostics, and
`architecture.layer-violation`, `architecture.internal-access` and `architecture.group-cycle`. It is a leaf capability, not the old combined
Architecture vertical slice; circular-dependency evidence is owned separately
by [`Analysis\\Evidence\\CircularDependency`](../../Evidence/CircularDependency/README.md).

Layer violations use the dependency extractor's source line, shared with
next-line controls. For `instanceof` this is the start of the expression,
which can precede the target name. Recommendations list
declared targets and explain the ownership decisions behind moving a dependency,
introducing a source-owned port or revising the allowed direction.

## Public contracts

External owners use only the contracts in `Contract/`:

- `ArchitecturePolicyConfiguratorInterface` configures the policy from the
  immutable `ConfigurationDocument` and returns configuration
  warnings after the Console logger is available.
- `LayerPolicyPreparationInterface` offers sequential preparation to Run.
  Preparation and reset return fresh identity keys. Only the current key can
  start or finish observation on the prepared set. With any views, completion
  requires a physical walk, even when expansion produced no layers.
  When no layer-policy producer runs, it clears state and does no
  class-universe or template-expansion work.
- `MovementPreparationInterface` lets Run compare a previous graph with the
  prepared head, publish an empty or unavailable comparison, and clear results.
- `Observation/AssignmentCaptureInterface` lets Snapshot compare the actual
  installed reader by identity and request `AssignmentEvidence` from the
  current generation. `ExternalAnswerUnavailable` propagates to Snapshot
  when the independent reader cannot establish even a negative answer.
- `Observation/AssignmentRecordsInterface` streams positional assignment records for
  Snapshot and restores checked `AssignmentEvidence` from a single pass.
- `ArchitectureChannels` owns the literal channel names, the preparation
  producer names, and their project-scoped subset; it carries no lifecycle.
  `GRAPH_ONLY_PRODUCERS` separately declares whose findings require no numeric
  metrics. Requiring policy preparation alone makes no such guarantee.
- `UnassignedClassLayerRequirementInterface` judges completed Finding options and
  enablement before Console discovers files. Its implementation and mode semantics
  stay in `UnassignedClass/`.
- `LayerPolicyPreparationInterface::notJudgedWarning` explains when authored layer types could not
  be judged. If publication selects the exact unmatched-type project channel,
  Run asks before rule execution and logs any warning after execution.
- `LayerAssignmentInspectorInterface::hasDeclaredLayers()` reads configured
  entries even if preparation is disabled or templates expand to no layers.
  It returns false before the first configuration is installed. Console uses
  this single operation for movement selection and report hints.
- Snapshot queries read `Observation/AssignmentEvidence`, including observed
  spellings, edge-only names, per-view metadata and ordered assignments.
- `ExternalSupertypeSourceInterface` and `ExternalSupertypes` expose source
  facts from the analysed Composer install: exact placement and declaration
  spelling, declaration kind, parent, interfaces, traits, direct
  `__toString`, and a direct trait alias to `__toString`.
- Configuration and preparation failures are surfaced as
  `Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal`.
  A configuration refusal names the layer that wrote the refused value —
  through the resolved node it was read from, see below. Template expansion
  (`Layer/Expansion/`) still refuses through `atResolvedKey()`, addressing
  `ConfigurationSource::Resolved`: it judges the expanded layers at
  preparation time, after the document's provenance is no longer at hand.
  The two capability-owned exception classes this replaced are retired and
  kept only until a later cleanup removes them and their remaining
  Console-side callers.

The concrete `ArchitecturePolicy` owns configured and prepared state for one
run. `replace()` installs the resolved policy. Each `prepare()` call
prepares the supplied graph and class universe afresh, including its observed
name index, so a repeated call cannot retain names from an earlier project.
It resets before a new configuration and before disabled preparation; no
policy state enters worker or AST cache payloads.

The declaration-evidence, producer-selection and consumer migration decisions
are recorded in [ADR 0103](../../../../docs/adr/0103-layer-policy-declaration-evidence-and-selection.md).
The assignment evidence records established shadows and exact exemptions.
`snapshot:views:assignment` shows matches independently of which producers
reported findings. `snapshot:views:explain` reads the recorded alternatives,
exclusions and exposure tests for one observed class and one view.

The evidence walks update each view's symbol sets in place. Exclude
population counts authored clauses even for templates with no instances;
only concrete matches can establish an inert exclude.

`Configuration/` owns authored shape reading, positioned refusals and the
validation operation. `Allow/` owns the selector language and policy values
shared by configuration reading and layer matching, including relation-token
semantics and the self-glob judgement; it imports neither operation.
`LongFormAllowEntryNormalizer` retains each token's authored position before
`AllowValidator` applies that semantic vocabulary. Layer owns criterion values,
including `NamedType`; the whole-layer `LayerCriteriaMatcher` reads declaration
context beside the layer operation.

## Layout

```text
Architecture/
├── Allow/
│   ├── AllowAliasExpander.php          # `relations` refusal text; the vocabulary is DependencyModel's DependencyRelationTokens
│   ├── AllowListEntry.php
│   ├── AllowTarget.php
│   ├── CaptureBinding.php
│   ├── InvalidSelectorException.php
│   ├── LayerSelector.php
│   ├── LayerSelectorParser.php
│   ├── ParseCapturedState.php
│   ├── SelectorKind.php
│   ├── SelectorSegment.php
│   └── WildcardSelfAllowDetector.php
├── Configuration/
│   ├── AllowValidator.php
│   ├── ArchitectureConfigurationFactory.php
│   ├── ArchitectureFactoryResult.php
│   ├── ArchitectureSection.php
│   ├── CarriedValueForm.php
│   ├── CoverageValidator.php
│   ├── DuplicatePatternRejector.php
│   ├── ExactAllowCycleValidator.php
│   ├── ExcludeBlockValidator.php
│   ├── LayerCriterionNormalizer.php
│   ├── LayersValidator.php
│   ├── LongFormAllowEntryNormalizer.php
│   ├── ReachValidator.php
│   └── SectionSpot.php
├── Expectation/            # policy tests: entry reading, substitution, case building, layer answers, comparison
├── Contract/
│   ├── ArchitectureChannels.php
│   ├── ArchitectureConfigurationWarning.php
│   ├── ArchitecturePolicyConfiguratorInterface.php
│   ├── EntryPointRequirement.php
│   ├── ViewName.php            # Shared grammar for configuration, replay and CLI
│   ├── ExternalSupertypeSourceInterface.php
│   ├── ExternalSupertypes.php
│   ├── LayerAssignmentInspectorInterface.php
│   ├── LayerPolicyPreparationInterface.php
│   ├── ResolvedArchitecturePolicyInterface.php
│   ├── Expectation/            # HypotheticalProject, ExpectationCase, LayerAnswer, Objection, Mismatch and their three ports
│   ├── Movement/               # MovementPreparationInterface, MovementSelection, MovementStatus
│   ├── Observation/            # AssignmentCaptureInterface, AssignmentEvidence, AssignmentRecordsInterface, EntryReach, ExternalAnswerUnavailable
│   └── UnassignedClassLayerRequirementInterface.php
├── Movement/
│   ├── MembershipChangeRule.php, MembershipChangeOptions.php
│   ├── NewDeclarationRule.php, NewDeclarationOptions.php
│   ├── MovementPreparation.php # Prepared head and previous-side comparison
│   ├── MovementResults.php    # Current comparison, cleared after rule execution
│   ├── Comparison/            # Assignments, Comparison, ComparisonResult, MoveObservation, NewObservation
│   ├── Publication/           # EventPopulation, EventText, HeadSites
│   └── Pairing/                # DeclarationIndex, Pairing, PairingBasis, PairingEntry, PairingOrigin, PairingResult
├── EntryPoint/                 # EntryCriteria, UnreachedDeclarationRule and options
├── Reach/                      # ForbiddenReachRule and options, ForbiddenRoutes, RouteBoundaries, RouteScope, RoutePosition, RouteEvidence
├── GroupCycle/
│   ├── GroupCycleFinding.php
│   ├── GroupCycleOptions.php
│   ├── GroupCycleRule.php
│   ├── Explanation/
│   │   ├── CycleExplanation.php
│   │   └── ViewCycles.php
│   └── Topology/
│       ├── CycleComponent.php
│       ├── CycleIndex.php
│       ├── Direction.php
│       ├── GroupGraph.php
│       ├── PairTally.php
│       └── ReturnPaths.php
├── InternalAccess/
│   ├── InternalAccessFinding.php
│   ├── InternalAccessOptions.php
│   └── InternalAccessRule.php
├── Layer/
│   ├── ClassContext/
│   │   ├── Admission/         # AssignmentLimit, AssignmentWork
│   │   ├── AnalysedDeclarations.php
│   │   ├── Ancestry.php
│   │   ├── AssignmentMismatch.php
│   │   ├── ClassContext.php
│   │   ├── ClassContextFactory.php
│   │   ├── ContextCoverage.php
│   │   ├── DeclarationRelationIndex.php
│   │   ├── DeclarationRelations.php
│   │   ├── ImplicitStringability.php
│   │   ├── InstalledFacts.php
│   │   └── NameSpellingIndex.php
│   ├── Expansion/
│   │   ├── ExpansionWork.php
│   │   ├── LayerExpansionResult.php
│   │   ├── LayerExpansionStage.php
│   │   ├── LayerInstantiator.php
│   │   ├── TemplateEvidence.php
│   │   ├── TupleExtractor.php
│   │   └── WitnessTally.php
│   ├── Pattern/               # CapturePatternCompiler, PatternEvaluationFailed
│   ├── CapturePattern.php
│   ├── ClassSet.php
│   ├── CriteriaEvaluation.php
│   ├── CriterionListValidator.php
│   ├── CriterionOutcome.php
│   ├── ExcludeSpec.php
│   ├── InvalidLayerDefinitionException.php
│   ├── KnownTypes.php
│   ├── LayerCriteriaMatcher.php
│   ├── LayerDefinition.php
│   ├── LayerLifecycle.php
│   ├── LayerMatch.php
│   ├── LayerPolicy.php
│   ├── LayerRegistry.php
│   ├── LayerShadowVerdict.php
│   ├── LayerShadowing.php
│   ├── MatchMode.php
│   ├── MatchedCriterion.php
│   ├── MatchedCriterionKind.php
│   ├── MembershipResult.php
│   ├── MembershipSpec.php
│   ├── MembershipWork.php
│   ├── NamedType.php
│   ├── PatternScope.php
│   ├── ShadowExemption.php
│   ├── TemplateLayerDefinition.php
│   ├── UnmatchedTypeJudgement.php
│   └── UnmatchedTypeOccurrence.php
├── LayerAssignment/
│   ├── EntryAssignments.php
│   ├── AssignmentAnswers.php
│   ├── AssignmentRows.php      # Stream metadata during capture and publication
│   ├── AssignmentBinding.php
│   ├── AssignmentPatterns.php
│   ├── AssignmentReference.php
│   ├── AssignmentView.php
│   ├── CriterionAlternatives.php
│   ├── DetachedAssignments.php
│   ├── LayerExplanation.php
│   ├── Records/                # AssignmentInput, AssignmentStream, ContextRecords, ViewRecords, LayerRecords, MembershipRecords, InstanceRecords, PermissionRecords
│   └── ViewAssignment.php
├── LayerDeclaration/
│   ├── DeclaredLayerReachability.php
│   ├── DoubtedAssignmentDiagnostic.php
│   ├── LayerDeclarationOptions.php
│   ├── LayerDeclarationRule.php
│   ├── LayerDeclarationValidator.php
│   ├── LayerOverlapDiagnostic.php
│   ├── PotentialShadowDiagnostic.php
│   ├── TemplateInstanceDiagnostic.php
│   ├── UnmatchedExcludeDiagnostic.php
│   ├── UnmatchedTypeDiagnostic.php
│   └── ViewRefinementDiagnostic.php
├── LayerEdge/
│   ├── AbstractLayerEdgeRule.php
│   ├── LayerEdgeAdvice.php
│   ├── LayerEdgeFinding.php
│   ├── LayerEdgeOptions.php
│   └── OwnedLayerTargets.php
├── LayerViolation/
│   ├── LayerRoutingGuidance.php
│   ├── LayerViolationFinding.php
│   ├── LayerViolationOptions.php
│   └── LayerViolationRule.php
├── Observation/
│   ├── ReachEvidence.php
│   ├── ReachPopulation.php
│   ├── ClassEvidenceTally.php
│   ├── ClassEvidenceWalk.php
│   ├── ClassWalkEvidence.php
│   ├── DiagnosticSampleList.php
│   ├── EdgeEvidenceTally.php
│   ├── EdgeEvidenceWalk.php
│   ├── EdgeWalkEvidence.php
│   ├── LayerEdge.php
│   ├── LayerEvidence.php
│   ├── LayerEvidenceCollector.php
│   ├── LayerEvidenceTally.php
│   └── ShadowedClass.php
├── UnassignedClass/
│   ├── UnassignedClassLayerRequirement.php
│   ├── UnassignedClassMode.php
│   ├── UnassignedClassOptions.php
│   ├── UnassignedClassRule.php
│   └── UnassignedClassSummary.php
├── View/
│   ├── AssignmentSchedule.php
│   ├── CoverageMode.php
│   ├── NamedView.php
│   ├── ViewBinding.php
│   ├── ViewDefinition.php
│   └── ViewSet.php
└── ArchitecturePolicy.php
```

`Configuration/`, `View/`, `Allow/`, `Layer/`, `InternalAccess/`, `GroupCycle/`, `Layer/ClassContext/`, `Layer/Expansion/`,
`Movement/`, `Movement/Pairing/`, `Movement/Comparison/`, `Movement/Publication/`,
`LayerAssignment/`, `Observation/`, `LayerEdge/`,
`LayerViolation/`, `LayerDeclaration/`, `UnassignedClass/`, and the policy coordinator are internal zones of one leaf. The
manifest-backed Architecture topology test enforces their exact DAG; sibling
internals are not a public API. The generated qmx projection enforces the leaf owner boundary.

`Movement/Pairing` reserves unique folded names across the whole comparison
before considering a rename. A rename can pair different names only when
both files have one declaration of the same kind and neither is already
paired. Duplicate folded identities invalidate the whole comparison.

`TupleExtractor` records certainty while collecting each template's bindings.
One certain witness suffices for a binding, regardless of iteration order.
A class with an established match in an earlier layer witnesses nothing, so a
binding whose every class is taken becomes no layer. `TemplateEvidence` keeps
what no concrete layer can carry: empty templates, `exclude:` answers and the
absorbed bindings with their owners
([ADR 0168](../../../../docs/adr/0168-template-instances-own-a-class.md)).
`LayerExpansionStage` flags views with any solely provisional binding.
`Assignments` uses these flags without repeating the template walk.

`ArchitecturePolicy` and Run share one `MovementPreparation`. After successful
preparation with layers, the policy supplies the prepared views, provisional
names, a weak graph identity and the `ViewBinding` for the same configuration.
`MovementPreparation::compare()` pairs declarations before binding the previous
graph with its own install reader. A previous expansion refusal makes the
comparison unavailable. A head refusal propagates. Both event rules read the
same `MovementResults`; `clearComparison()` clears only those results so another
comparison can reuse the head. Policy reset, replacement and every preparation
attempt discard both the previous head and results before doing any work.

All paired declarations
participate, including unchanged files affected by a changed ancestor. Only
selected assertions contribute assignment gaps. A missing winner differs
from an uncertain one: the former can establish a move into or out of a
layer, while the latter leaves the comparison partial. A proven new
declaration can still be published with unknown membership.

## Policy expectations

`Expectation/` owns the language of `architecture:test`
([ADR 0175](../../../../docs/adr/0175-policy-expectations.md)). `PolicyExpectations::read()`
judges every entry, then yields one `ExpectationCase` per row of `with` and per
dependency kind. The kinds of one edge that state no fact share a project when
nothing else in it could close a route or a cycle (`CaseLinks::together()`). A case carries a whole `HypotheticalProject`; Run judges it with
the ordinary rules, Console weighs the findings, and `CaseComparison` compares
them. The number of a link stands in the line of its location, so an objection
belongs to an exact link and never to a rule name alone.

`HypotheticalPolicy` prepares the policy with the list of classes whose facts are
stated. The header of any other declared class is unknown: `Ancestry` records it as
a cut wherever it meets it, for any order of the walk. Other names are looked up in
a source that answers for installed packages alone, by the place of the file.

The rules read that policy as `check` would. `LayerAnswer` is open only for doubts
`check` does not share: a project class without stated facts or an unread package class
on the way up, while some layer has no answer. That can ask for a fact the layer does
not need, and `{}` settles it; guessing which doubt is which let a wrong answer through. `given` cannot name a package class; every other class is one of the
project, an interface when `given` says so. `PackageTypes` answers for PHP and packages.

## Configuration and lifecycle

`Configuration/ReachValidator` validates named `forbid_reach` lists
in the default partition or each named view. `LayerPolicy` preserves its
ordered `ReachBan` selectors through expansion. Project `entry_points` reuse
the layer membership grammar and travel with both reach budgets on `ViewSet`.
The prepared set retains its `ClassSet` even without layers.
Keep `ReachValidator` beside the other section validators while it only
coordinates existing selector and membership grammars. A separate reach
configuration directory would add a boundary for one validator. Revisit
when a second parser or normalization stage belongs exclusively to reach.

`LayerRegistry::possibleOwners()` treats provisional instances as optional
until the first certain owner. A trailing null includes the possibility of
no assignment; a singleton null proves that the class is unassigned.

`Reach/ForbiddenRoutes` groups physical boundary edges by their interior
endpoint. Search from the smaller set (forward on ties) and publish every
connected pair. `unassigned` shares an interior across layer pairs; `any`
excludes the two concrete endpoint layers separately for each pair.
Identity includes the view, ban and both physical edge identities. The
entering edge supplies the primary site. Interior path changes alone preserve
the baseline occurrence.

`Contract/EntryPointRequirement` checks final enablement before requiring
criteria. `EntryPoint/EntryCriteria` budgets live evaluation. Both live
analysis and replay use `LayerCriteriaMatcher::entryOutcomes()` to record one
byte per clause and declared logical name. `Contract/Observation/EntryReach` first visits proven roots,
then what possible roots add, following implementations of demanded types.
A proven root may only name a type that a possible root demands, so the
second walk excludes proven vertices rather than names. `ForbiddenRoutes`
never takes that step (ADR 0169). Only a complete collection with
a proven root can identify the complement. Each physical declaration there
gets one informational finding. `Observation/ReachEvidence` shares measured
results and the output allowance across sweeps for one prepared `ViewSet`;
`ReachPopulation` records admissions and gaps again in each population.

`View/` owns `ViewSet`, its ordered `ViewDefinition` entries and `CoverageMode`.
`AssignmentSchedule` belongs to one prepared set because it spans the early
query and the physical evidence walk. The collector misses the early query;
the policy never enumerates the metric classes. Neither service has the
binding's lifetime. Keep the six view files together while the schedule
serves only that binding (ADR 0163).
`NamedView` retains the explicit name, refinement and cycle policy. This keeps
an explicit `views.default` distinct from shorthand when locating errors.
`ArchitecturePolicy` installs and prepares a set, binding one fresh class
context factory to the graph and declaration universe. Each view has its own
membership registry, expansion, permission policy, caches and evidence.
`architecture.layers`, `allow`, `forbid_reach` and `coverage` are shorthand for `default`;
they cannot coexist with `architecture.views` across the resolved document.
Names match `[a-z][a-z0-9-]*`. Every declared view needs a nonempty layer
list. `max_expanded_layers` counts template instances across views only.
`TupleExtractor` asks `LayerExpansionStage` to reserve each distinct binding
before storing it. Repeated witnesses can still establish certainty at the
limit. On the first excess, expansion stops before sorting or instantiating
that template. Counts include the rejected binding; later views are marked
`unprocessed`. The limit does not bound graph preparation or the number of
classes examined for repeated bindings.
`acyclic: false` skips the exact allow cycle refusal and runtime cycle checks for that view.
A target marked `allow_cycle` takes one exactly named direction out of both.
`LayerPolicy::allowsReturn()` decides per dependency; `ExactAllowCycleValidator`
also refuses a mark that no unmarked permission answers, asked only for a view
without templates.
See [ADR 0172](../../../../docs/adr/0172-marked-return-directions.md).
`refines` links must resolve without cycles after merging.
See [ADR 0148](../../../../docs/adr/0148-architecture-views.md).

`ArchitectureSection` declares the `architecture:` section to the
configuration document engine (`DocumentSectionSchemaInterface::declaration()`),
returning an atomic `SectionDeclaration`: its keys at every level, the form of each value and how the configuration layers that
wrote it merge. The engine recognises and shapes every layer before merging,
so a misspelt key — in the section, a `layers[i]` entry or its `exclude:` — is
refused with its writer and spelling whatever its value, `~` included. The
same policies are published, generated from `ArchitectureSection`, in the table
of `website/docs/getting-started/configuration.md`; the decision is
[ADR 0086](../../../../docs/adr/0086-one-configuration-document-merged-by-declared-policy.md).

| Node                                                         | Merge                                                                 |
| ------------------------------------------------------------ | --------------------------------------------------------------------- |
| `views`                                                      | merged by name; the following layer and allow rules apply per view    |
| `layers`                                                     | the last layer that writes it replaces the whole list                 |
| `forbid_reach`, project `entry_points`                       | replace the whole list; an empty list clears inherited entries        |
| root `max_reach_work`, `max_reach_output_bytes`              | the last layer that writes it wins                                    |
| `allow`                                                      | merged by source layer name; one name's target list is replaced whole |
| `coverage`, `acyclic`, `refines`, root `max_expanded_layers` | the last layer that writes it wins                                    |

`~` anywhere is "not written": the lower layer's value stands, and a key no
layer wrote takes its default — `relations: ~` on a long-form allow target is
"any relation", exactly like a target without `relations`. An empty map
(`exclude: {}`, `allow: {}`) writes nothing and changes nothing.

Two values the engine carries unread, because each has two written shapes: a
criterion (`patterns`, `suffix`, … — one string or a list) and an allow target
(a layer name or a long-form map). `LayerCriterionNormalizer` and
`LongFormAllowEntryNormalizer` judge them; the latter recognises the long-form
keys by the document's spelling rule (snake_case, kebab-case or camelCase).
Their form is judged in every layer that writes them, before the merge —
`ArchitectureSection` declares `LayerCriterionNormalizer::ofLayerEntry()` on a layer
entry and `AllowValidator::judgeAuthoredTarget()` on a target — so a preset's
malformed criterion or target is refused even under a file that replaces
`layers` or the target list. Static-layer name grammar, fixed exclude capture
placement, pattern and selector syntax, match and relation kinds, the coverage
mode and a positive expansion ceiling are also judged in each writing layer,
using the same parsers as the resolved validators. `LayersValidator` also judges
each written list for duplicate names or patterns, missing membership criteria
and invalid template bindings before another list can replace it. Allow-layer
references, source/target capture compatibility and cycles require the merged
document and are judged there.
An allow source name's syntax is judged even when its value is `~`. Its
membership is judged after merging against the names the merged `layers`
declares, in the words of its writing layer (`allow: {infrq: ~}` is refused):
an exact name must be declared, or be one a declared template could produce
(`CapturePattern::templatesFor()`, shared by `allow` sources and targets,
`forbid_reach` and snapshot decoding); a glob or captured selector is not
checked. A source written `~` keeps the
targets a lower layer gave it; with none, it allows nothing.

`ArchitectureConfigurationFactory::fromResolved()` reads the section from
`ConfigurationDocument::resolved()` through `SectionSpot`, which pairs each
value with the resolved node it came from: every validator refuses through the
spot, so a refusal names the file or preset that wrote the value — the one
that won a leaf or wrote a list, every contributor of a merged map, and both
halves of a relation (an allow cycle, a `coverage` without `layers`).
`coverage` itself is a declared case-insensitive word set: the engine
refuses any other mode in its writing layer before the factory reads it. The
central Configuration merger has no Architecture-specific branch or
deferred-warning transport.

Run prepares the policy after graph construction. Neither verdict traverses the
AST or constructs lifecycle state.

### Architecture pattern DSLs

Architecture owns two closed pattern languages. Layer membership patterns are
FQN-oriented: a bare value such as `App\\Domain` denotes that namespace and its
descendants, `*` and `?` stay inside one namespace segment, `**` may cross
segments, and `{module}` / `{path:**}` capture one / multiple segments for
template expansion. A trailing `\\**` selects strict descendants. Character
classes and raw PCRE syntax are rejected.

Allow-list selectors address concrete layer names. They support exact names,
anchored `*` / `?` wildcards, and `{name}` bindings shared between an allow
entry's source and targets. Concrete layer names cannot contain namespace
separators, so multi-segment captures are invalid there.

These languages are deliberately separate from the public Core selector
contract (`exact`, `subtree`, `regex`): they express Architecture-specific
capture and binding semantics rather than selecting an open universe of paths
or namespaces.

### What the analysed set can and cannot answer

`extends`, `implements`, class `attributes`, and `member_attributes` are
answered first from the declaration edges this run recorded.
A layer violation or internal access belongs to its exact source declaration. Its occurrence uses
the view, that source, the referenced logical target and dependency kind, so source-only
selection or renaming a target file cannot move the accepted identity. Multiple
owned target declarations remain count units within the same occurrence group.
When the run does not know the target declaration, it emits one logical-target
unit; it cannot infer that target's physical file or declaration cardinality.
Both edge producers read run evidence. An incomparable narrowed run retains
the accepted level as `not-compared`; it cannot tighten the count. In a
comparable run, exceeding the count breaches the whole group.

`ClassContextFactory` coordinates the run's **class universe** alongside its
graph and Architecture's external-supertype source
(`ViewBinding::bind()` binds each side once). It follows a
non-analysed link through an exactly placed Composer source file, without
loading the declaration. An unmapped, unreadable, conditional, or unresolved
declaration remains a cut: `ClassContext::$declarationAnalysed` says whether
the subject's own declaration header was read, independently of whether
external supertype facts completed its ancestry, and `ClassContext::$ancestryCuts`
names where the parent-class chain was cut and, separately, every interface
the walk reached without readable facts. Per-run external facts and contexts
are memoised by the factory and cleared at every binding; Composer placement
and directory-listing snapshots are cleared when the analysed project is
reanchored. `DeclarationRelations` owns declaration identity, kind and observed
spelling; `DeclarationRelationIndex` ingests and indexes direct relation and
attribute facts from graph, external and implicit sources.
`InstalledFacts` caches exact external answers and adds their direct relations
on first lookup. `Ancestry` owns the bounded parent/interface closure, and
`ImplicitStringability` derives PHP's implicit interface without making the
factory a second graph model. `NameSpellingIndex` and `KnownTypes` stay in the
same class-context subject because both answers are rebuilt from that run's
observed identities.

Each parent or interface branch follows at most 256 links. If the declaration
at that depth names another relation, the next FQN is recorded as an ancestry
cut, so a missing criterion remains undecidable instead of becoming a false
negative. This is a per-branch recursion boundary, not a global source-read
budget: independent branches may visit more than 256 declarations in total.
Implicit `Stringable` follows the same per-branch boundary and does not preload
external declarations past it.

A class or interface PHP declares is not a cut. Its parent, interfaces and
class-level attributes come from `Core\Symbol\PhpBuiltinClassHierarchy`, a
static table over `PhpBuiltinClassRegistry`'s names, so membership is the same
whichever PHP runs the analysis and whichever extensions it loads. Nothing in
this slice reads reflection. For an interface, `extends` follows the
interfaces it extends, as PHP's own keyword does.

`UnitEnum` and `BackedEnum` remain declaration edges. Implicit `Stringable` is
derived from `ClassLikeDeclaration` facts and the same mandatory facts read
from external declarations. The derivation follows parents, implemented or
extended interfaces, and nested trait uses, so a direct or inherited
`__toString()` produces the same answer PHP does. An interface gets
`Stringable` in both its interface and interface-parent closure; a class gets
it only in the interface closure. A trait supplies evidence to a class that
uses it but is not itself `Stringable`. A trait adaptation that
aliases some method to `__toString` is carried as a narrow doubt until another
fact proves the result; it does not make unrelated `implements` or `extends`
criteria undecidable.
For repeated declarations of the same kind, a direct method in any body
proves the method exists; otherwise an alias in any body preserves doubt.
Conflicting declaration kinds leave implicit Stringable unresolved and
still count as local declarations, without a Composer fallback.
Criterion FQNs are stored without a leading `\`, which is how a class in the
global namespace is written (`\Throwable`) and how the run records none of
them. A class PHP declares is one name whatever its case, so both sides of the
comparison carry it in `PhpBuiltinClassRegistry::spelling()`:
`LayerCriterionNormalizer` stores a criterion that way, and
`NameSpellingIndex` chooses one observed spelling for every project class-name
identity from analysed declarations and graph endpoints; `ClassContextFactory`
uses it consistently across a closure. Criteria and `KnownTypes::met()` remain
case-sensitive, and an external type is known only when placement and the
declaration's spelling both equal the requested name.

`LayerCriteriaMatcher` turns that into a third answer beside match and
non-match. `CriterionOutcome::Undecidable` is what a declared criterion returns
when the run holds no facts to decide it, and `CriteriaEvaluation::outcome()` —
the single point where a `MatchMode` is applied, for positive criteria, for
`exclude:`, and for template observation alike — combines the kinds
three-valued: under `any` one hit decides and only a fully decided walk may
report a non-match; under `all` one definite miss decides and only a fully
decided walk may report a match. A hit found on a truncated chain still counts,
because truncation can hide evidence but never invent it.

Which kinds this reaches, and why exactly those: `patterns` and `suffix` are
derived from the FQN and are always decided; `attributes` and
`member_attributes` are decided whenever the subject's own declaration was
analysed; `extends` is decided when the
parent-class chain was not cut, and `implements` when neither that chain nor
the interfaces above it were. The two are kept apart because an unread parent
class can hide both a parent and an interface, while an unread interface can
hide only interfaces. A criterion naming the class's own **direct** parent or
interface still matches even when it is vendor code, because the edge was
recorded from the analysed child; what cannot be answered is a miss on a chain
that passes through an unread non-PHP declaration, or any graph-backed
criterion about a subject the run never analysed (a dependency-edge end outside
`paths:`) unless PHP itself declares it.

`docblock` is an independent relation for policy checks and group cycles.
A documented type can add an edge endpoint. Documented `@extends` and
`@implements` tags do not establish native ancestry for membership.

`ClassContextFactory` reads a class's declared supertypes and attributes from
the graph's declaration view, `DependencyFactsInterface::getDeclarationDependencies()`,
not from `getAllDependencies()`. The coupling view leaves out every edge to a
class PHP itself declares, `extends` aside, so that none counts toward coupling;
read from there, a class declaring `implements \JsonSerializable` or carrying
`#[\AllowDynamicProperties]` would be told it does neither. The declaration view
keeps those edges, and from a direct PHP interface the walk continues through
PHP's own hierarchy (`implements: ['\Traversable']` for a class declaring
`implements \IteratorAggregate`). The allow-list check still reads the coupling
view, so no edge to a PHP type is ever judged against a layer.

`MembershipResult::undecided()` carries an unanswered positive criterion out of
the layer, `LayerRegistry::undecidedLayers()` is the third exit of the one
cached walk, and `LayerRegistry::chainStopsAt()` names where the chain stopped,
which `snapshot:views:assignment` exposes. `undecidedLayers()` is also the one place
that decides which unanswered layers bear on an assignment: all of them for a
symbol nothing matched, otherwise those declared before the first match the run
established — a match whose own `exclude:` went unanswered is not established.
Every reader of the doubt takes that list as it comes rather than
re-deriving the rule from the declaration order. `LayerRegistry::contenders()`,
the fifth exit, names the layers that could own the symbol once those are
answered, and `LayerRegistry::establishedMatches()`, the sixth, the matches
whose `exclude:` was answered — the first of them is where the contest stops.
`architecture.coverage-gap` names the
count and a sample of undecided symbols outside every layer — only when such a
symbol exists, so an all-decided project reads the sentence it always read —
and says what a later layer does with them: it assigns them, as a guess.

An unanswered layer never withdraws a match. Neither an undecidable layer
declared before one that matched nor an undecidable `exclude:` on the matching
layer itself removes the class: withdrawing it would leave the class in no
layer, no allow-list would judge its edges, and real violations would stop being
reported. The layer whose `exclude:` went unanswered answers
`MembershipResult::doubtedMatch()`; when it is the assigned layer it is named in
both the match list and `undecidedLayers()`, and whichever layer won it is named
by `unansweredExcludeLayers()`, the fourth exit of the walk.
`LayerEvidenceCollector` counts every symbol that stands assigned with a
non-empty `undecidedLayers()` — analysed classes and dependency-edge ends
alike, each end on its own — and keeps apart those the run did not analyse.
That count is information, not a gap: `architecture.coverage-gap` names it only
when it fires for unassigned or undecidable symbols, and never fires for it.
`architecture.doubted-assignment` publishes it at `info` in every coverage mode,
together with the symbols in no layer only because a layer could not answer,
and names each such layer with its counts — the per-layer `undecided` column of
the walk's symbol sets.

The two declaration verdicts that conclude something from who won or lost read
the walk instead of the bare match list. `LayerEvidence::reachedCounts()` is
the one place that decides which of the `contended` column keeps a layer out of
`architecture.unreachable-layer`. An analysed class the layer's own criteria
matched counts. An analysed class the layer could not answer about counts only
while some type its `attributes:`/`member_attributes:`/`implements:`/`extends:` criteria name is one
the run met — declared in the analysed paths, built into PHP, at an end of a
dependency edge, or declared by the analysed project's composer install
(`KnownTypes`): a class with an unread parent leaves every such criterion
unanswered, a mistyped name included. The install is read through
Architecture's `ExternalSupertypeSourceInterface`; readable vendor chains are
answered fully, while an unreadable or unmapped link remains undecidable and
is named by `architecture.doubted-assignment` rather than called empty. A
symbol outside the analysed paths never counts, for the same reason. The
finding says what it left out in the words true of each share: the unanswered
symbols and the named types the run never met — a typo, or, when no install
was found to ask, a type only unanalysed code reaches — or the outside symbols the layer matched that an earlier
unanswered `exclude:` holds. `LayerShadowing` draws a shadow only
between `establishedMatches()`, the first of them shadowing the rest, and
`snapshot:views:assignment` exposes these shadows with their exact
`exemption` when present. A later match whose own `exclude:` remains
unanswered is still shown as an additional, contending match; it is not
labelled as an established shadow.
A layer repeating the pattern of one that does not take every class it names
(`MembershipSpec::ownsItsPatterns()` — an `exclude:`, or `match: all` beside
another criterion) is the recipient of what that layer leaves over and is not
shadowed by it; `DuplicatePatternRejector` accepts a repeated pattern by the
same predicate, so a configuration that loads is never failed for it.
`LayerShadowing::verdicts()` judges each established late match against the
first established match. A narrower pattern first (a wildcard pattern counts by
its literal leading segments) and a repeating pattern that
receives the earlier layer's residue are exempt before the universal `**` case.
A universal `**` that owns its patterns reports every later match; other
pattern/pattern pairs retain the existing comparison. A non-pattern side is
`NonPatternPrecedence`, rather than a declaration error. The internal
`LayerShadowVerdict` carries the pair and its `ShadowExemption`, if any.
Assignment evidence exposes the exemption's string value or null.

A later non-pattern layer with its own analysed classes and observed precedence
losses emits `architecture.layer-overlap` at `info`, one occurrence per pair,
with the class count and bounded examples. A fully lost layer instead reports
`unreachable-layer` with the earlier owners in layer declaration order. Late pattern layers, including
a catch-all, never emit overlap, but their complete precedence losses still
explain an unreachable layer. An unanswered exclusion establishes no shadow
pair. The walk also retains display names for symbols removed by a layer's own
exclude, so an empty layer can name that cause without reparsing canonical keys.

`architecture.doubted-assignment` names every layer a contest keeps out of
`unreachable-layer`: those that could not answer, and — from the walk's
`ownsIfExcluded` column — those that would own a symbol if an unanswered
`exclude:` in front of them removed it.

Three declarations that used to be accepted are now refused at config load,
because there is no correct silent reading of any of them. A template layer may
not declare `suffix`, `attributes`, `member_attributes`, `implements` or `extends` under
`match: any`: only `patterns` carries capture variables, so the criterion would
be copied into every expanded instance as one project-wide net and the instance
that wins a class would be decided by binding-value order. A non-`ignore`
`coverage:` requires at least one `layers:` entry, because with no layers
every class is outside every layer while the walk short-circuits and the run
exits 0 — the strictest setting producing the quietest outcome. And an `attributes`,
`member_attributes`, `implements` or `extends` entry that is nothing but `\` passed the
namespace-separator check while naming no class; with the leading separator now
dropped it is refused as such.

`ClassContextFactory` skips a `Dependency` flagged
`describesNestedAnonymousClass` when it builds `extendsMap`, `implementsMap`
and the class/member attribute maps: that edge is a declaration fact about an anonymous class
nested inside the source, not about the source itself, so counting it would
match the enclosing class — including transitively, since membership walks
`extendsMap` as a BFS closure — into a layer whose criteria describe the
nested anonymous class instead (ADR 0071). The dependency the edge still
represents is unaffected; only its reading as a declaration fact about its
recorded source is narrowed.

`Observation/` owns `LayerEvidenceCollector`: one `ClassEvidenceWalk` and one
`EdgeEvidenceWalk` per `AnalysisContext`, memoised weakly so nothing survives
into the next run. `LayerEvidenceTally` counts hits and symbols during the walks.
`LayerEvidence` combines both results and carries forbidden, internal and cyclic edges, assignment/match/exclusion
tallies, contested symbols, coverage, shadows, own-exclude samples and precedence
losses. Analysed-class assignments remain separate from dependency-edge hits,
because overlap requires at least one class owned by the late layer. `ClassWalkEvidence` and
`EdgeWalkEvidence` carry the two halves of that observation; `LayerEdge`
and `ShadowedClass` retain their exact dependency and criterion facts.

Only an explicit `ViewSet::startSchedule()` observes a prepared set. Open
before the preliminary query with the measured scope and a positive path
limit. Every yielded class counts, including repeats. The class walk hands
over the list once after the tallies succeed. Memo hits add nothing. Finish
once with that scope and the execution identity from the direct result, or
abort on failure. Reset revokes the old schedule. Null means the whole
observation failed. A successful array records `queried` and `paths`: null
paths mean no class walk, an empty list means a completed empty walk.
Only a physical walk can be compared with the execution identity. Callers
must establish the result's provenance independently before publication.

`DiagnosticSampleList` formats bounded samples without policy semantics.
The collector reads five independent enabled gates through `RuleOptionsInterface`
and returns no evidence when all five are off or no layers are declared.
`AbstractLayerEdgeRule` shares execution and population declarations between
the edge producers. `LayerEdgeOptions` reads their independent enablement and
severity settings. Each producer takes its population declaration from `EdgeEvidenceWalk::channelDeclaration()`. Its `populationGates()` supplies
ordered graph/source/target predicates. Group cycles first require certain
assignments after the graph check; uncertainty is a data gap even when
one endpoint has no winner. A definite non-match is a population boundary.
Both endpoints are resolved and tallied before source and target admission.
Every native dependency-list event is one judgement attempt per view and active
edge producer, even when repeated events share the same logical source,
target and type. The view and canonical triple
identifies bounded examples; it does not collapse judgement counts. Allowed
edges and forbidden edges both complete judgement; unassigned endpoints
withhold it. A memoized collection does not account those edges again.

### Detached assignment observation

`AssignmentCaptureInterface::usesConfiguration()` tests the identity of
the resolved view set installed at preflight. Preparing or resetting a graph
changes the binding key while preserving this identity. Resolving even the
same document again creates a distinct set.

`ArchitecturePolicy::captureAssignments()` runs only after the last live
consumer. The caller must first check `usesInstall()` against the issuing
reader and supply its independent reference source. Keep the same graph,
binding, scope and finished schedule for closed replay. The prepared set
retains its finished paths and a weak scope identity until reset; the policy
keeps provisional view names for that generation. A disabled generation
requires a configured reset, no query and no walk. It still gets an independent
calculation. A prepared set with views requires the exact completed walk,
including an empty walk when there were no classes. Without views there are
no assignment rows. Entry criteria alone require completion and comparison
of declared contexts. With neither views nor criteria, retain names and
origins only.

`AssignmentBinding` prepares the live views and retains provisional view names.
Movement receives the same `ViewBinding` that prepared the head. For capture,
a fresh binding reads canonical logical declarations in graph order.
`AssignmentReference::detach()` compares ordered views, declarations, concrete definitions,
empty templates, provisional names, permissions and the contexts already used
by the accepted run. Only the independent binding may resolve additional names.
Generation loss, disagreement, budget exhaustion, expansion refusal and late
pattern evaluation failure discard the entire attempt. Other failures,
including reader cancellation, propagate. Ordinary preparation has no budget
and keeps its registry cache. `LayerRegistry::evaluate()` is the common pure
walk; `AssignmentAnswers` projects its results and `LayerExplanation` to
scalar fields and lists, keeping configuration provenance private.

`DetachedAssignments` implements the readonly `AssignmentEvidence` contract.
It retains immutable contexts per exact observed name and `AssignmentView`
values per view. `observedNames()`, `viewNames()` and `metadata()` preserve
encounter order. `policy()` includes coverage, refinement, cycle settings and
ordered allow selectors. Its `entries` list preserves `ViewDefinition::entries`
in declaration order, even for templates with no instances. Each entry has
`name`, `template` (boolean), `lifecycle` (`Active` or `Pending` for static
layers, null for templates), `membership`, `exclude` and `exposes`. The last
three use the same shapes as `definitions()` before capture substitution,
including duplicate alternatives and no diagnostic provenance.
`LayerPolicy::relationNames()` supplies the expanded
relation names for both descriptors and detached policy, preserving a null
filter. `definitions()` exposes concrete criteria, including
null for omitted exposure and an empty list for closed exposure. `context()`
returns null for edge-only names without views, and for all names when both
views and criteria are absent. `assignments()` restarts at the first name and
visits views in declaration order. `explain(name, view, zeroBasedLayerIndex)`
includes both sides, duplicate alternatives and all exposure tests. Capture
exhausts these reads before returning; it retains no row matrix, registry,
reader, graph or binding. `equivalentTo()` compares the complete ordered
inputs of those pure reads, including edge-only provenance.

`AssignmentRecordsInterface::encode()` emits a count header, ordered observed names
and contexts, views with their declarations and instances, permissions, then
one assignment and its details per name and view. Variable-length lists use
separate rows. Raw strings retain their bytes. Snapshot owns framing and line
and file limits. It calls `AssignmentEvidence::verifyGraph()` after checking
the document. Context construction and early `KnownTypes` queries read
`DependencyFactsInterface` on both live and fixed graphs.
Architecture checks ordered observed spellings and edge-only
origins against the graph, and requires a prepared walk with views to visit
each logical declaration exactly once in the recorded metric order. The
context factory repeats the first template walk, any early named-type query
and context completion against the closed installation. Every stored context
must agree, and Snapshot requires all installation demands and answers to
be consumed. The edge-only flag survives
even without views. `AssignmentRecordsInterface::decode()` uses `AssignmentWork` to
bound rows, strings and evaluation. It rebuilds `ClassContext` lookup sets
and validates criteria and selectors through their owning value types.
No configuration document, installed reader or source files are consulted.

`TupleExtractor::collectContexts()` applies the same filters and exclusions
to live and restored declaration contexts. Edge-only names never contribute
tuples. Only surviving witnesses pay for instantiation; any certain witness
settles its tuple. `InstanceRecords` checks the complete sorted expansion,
including empty results, against recorded names and substituted membership
patterns. It receives the layers restored before the template and rebuilds
`TemplateEvidence`, which the file does not store. `LayerInstantiator` restores exclusions and exposure. Each view's
provisional flag must agree with the union of its uncertain tuples. Exact
allow sources must name declarations; glob and captured sources need no
current instance. Static declarations
serve directly as concrete layers. `DetachedAssignments::validate()` compares
each computed row with the stream. It exhausts every explanation of a layer
whose patterns need a regex or that declares `exposes` patterns, since only
those can fail after the row. Invalid
records, trailing data and exhausted allowances raise `UnexpectedValueException`
without exposing input strings. `AssignmentPatterns` confines PCRE warnings
to the private evaluation on both capture and read.

`Layer/ClassContext/Admission/AssignmentWork` belongs to one extra binding. It charges graph and prefix
indices, external relationships, recursive paths, traversal queues, cuts and
context sets before growth. Prefix admission uses the full spelling length
per segment. Each factory build admits the full path and escaped cache key
before a possible hit, including template filters that miss. Ancestry and
implicit Stringable checks admit builtin name folds on each lookup, even for
a shared ancestor. Completion admits observed path decoding and each coverage
check admits its own escaped keys. Detachment retrieves one cached context
per observed name when views exist. Row validation and explanations reuse
that context across views and layers without rebuilding its key.
`ExpansionWork` charges witnesses, tuple substitutions and one possible
name-validation message for each tuple. A bounded binding declines excess
expansion, collisions and invalid tuples before rendering contextual
diagnostics. Ordinary expansion retains its detailed configuration errors.
`MembershipWork` admits both sides of each authored entry before expansion
or an early type query. This includes diagnostic names, the nested JSON
encoding of their paths and the full origin chain, even for empty templates.
It charges concrete layers again before retention. `AssignmentView` separately
charges each declaration, criterion and exposure for projection and both
comparisons, including the original string bytes. Before capture returns,
`AssignmentRows` streams the same metadata as publication and reserves
the reader's pattern compilation costs. The existing validation pass emits
each answer through `AssignmentAnswers::records()` while the row is in hand.
Capture and restoration both charge `AssignmentWork::record()` once per
record, including its string bytes. No encoded copy is retained.
Each name can require four
complete scans per side: the row, the explanation's membership decision,
the independent side outcome and every individual alternative. Duplicate
values count separately. Stringable checks, shadow comparisons, exposure
tests and projection walks have their own charges within the same counters.
A bare name or `Name\**` compares bytes without a regex
(`CapturePattern::needsRegex()` is false): budget one compilation for validation
and the pattern's length for each comparison. The entry count bounds the
repeated passes over the pattern and the name. Every potential compilation of
any other pattern is budgeted as a miss, including the substituted patterns
of templates. Capture extraction reserves the full PCRE
match and the non-overlapping captured values before evaluation. Patterns
without variables request only the match status. Each replay uses fresh counters.
Class keys account for intermediate escaped components even on cache hits.
When an early `KnownTypes` query has pending names, the binding pays for
both endpoints on every edge visited in each dependency stream.
Counts and string byte allowances are conservative work limits, not PHP heap
estimates. The normal expansion ceiling still applies.

### Independent assignment reference

`ArchitecturePolicy::assignmentReference()` creates a fresh `AssignmentReference`
using an explicit supertype source without replacing the prepared policy or
its install. Null models an absent install. Capture must supply the source
of the same open observation and independently verify required answers.
Call it only after live consumers finish, outside Movement: a shared install
can affect an active comparison. The reference exposes
ordered names and view metadata even when there are no assignment rows.
Declared templates count as entries even when expansion produces no layers.
`assignments()` yields one immutable `ViewAssignment` per observed name and
view, in that order. Each row uses the exact observed spelling to look up
analysed declarations, independently of builtin normalization. `context()` returns
the immutable context separately for each observed name. The private
registry releases its match cache before yielding. Only established matches
participate in shadow verdicts, regardless of which match won.

Lookups after binding require no install reads. With no views, skip full context comparison:
`coversResolved()` refuses even an empty graph. A consumer staging results must
discard the entire attempt on failure, including failures in later explanations.
Keep layer objects and their configuration origins private.

`LayerExplanation::forLayer()` inspects one concrete layer by registry index.
It requires the exact observed class spelling and an already resolved, graph-backed
context. `ClassContextFactory::cachedObserved()` rejects invalid spellings and
returns null for a cold entry. Resolving a cold class here could change later
ancestry and implicit `Stringable` answers. Rebinding clears the cache; an
existing explanation retains the immutable layer and context it inspected.

`ViewBinding::bindForAssignments()` builds an independent reference. After
template expansion it repeats the unmatched-type query across all views if
given a measured scope, including a narrowed scope. Null means the query did
not run. Then it visits the source and target of each ordinary edge in order,
the supplied logical metric classes in walk order and the remaining names in
first identity order. Each metric path must identify an analysed class with
its exact winning spelling, even for an endpoint visited earlier. With no
views, skip the layer query and metric iteration. Entry criteria still require
declared contexts and their own validation and comparison. An empty
expansion still has a view. Discard the private binding on failure.

`coversResolved()` uses `ContextCoverage` to compare all previously resolved contexts on the same graph
without warming either factory. Compare after the last live consumer and retire
the binding before another lookup. Diagnostics can change external facts before
the edge walk; a spelling winner change can also reorder the metric class walk.
Preserving metric order makes traversal deterministic; the isolated class
examples showed no membership difference. A disagreement rules out using the
reference for the run. Agreement alone cannot establish schedule provenance,
external provenance or parity of policy, expansion and configuration. Exclude
Git runs because Movement can resolve head assignments earlier (ADR 0162).
Ordinary checks use `bind()`.

Only `bindForAssignments()` may complete a fresh binding. Never complete the
accepted factory: even a failed attempt can change subsequent lookups. Before
integrating a writer, verify exclusive handoff after diagnostics and reuse
exact external answers within the same install generation and attempt. A full
second read parsed 1,168 files again on a 4,710-file sample. Budget both edge
visits and retained ancestry: 5,000 classes with 32 interfaces each exceeded
the 100 ms and 16 MiB investigation thresholds even with saved answers.

The explanation preserves the runtime membership decision and separately reports
the positive and exclusion outcomes, including an exclusion skipped at runtime.
Both evaluations retain the first hit per kind and the undecidable kinds even
when the final membership result carries no matching criteria.
`LayerCriteriaMatcher` counts nonempty kinds during evaluation, including definite
misses. `CriteriaEvaluation` uses that count to combine them under the selected
mode. `CriterionAlternatives` evaluates each resolved value in isolation in the
same matcher, preserving duplicates and positions. Exposure uses the context FQN
and does not imply ownership. Neither iterator runs during ordinary checks.

Callers must bound the work and buffer results until both requested streams finish.
A late pattern failure invalidates the whole explanation. `CapturePattern::matches()`
compares subtree patterns directly and gives the others
a process cache of 1,024 slots with at most 4,096 string bytes per slot
(4 MiB total, separate from the per-binding limits). The source, regex,
literal prefix and both variable lists count, so sources over 400 bytes
bypass the cache. A slot hit requires the exact source string; a collision replaces only
that slot. No policy reset clears a live match registry of another binding.
A future query adapter must contain native warnings
and keep raw exception text out of diagnostics.

`LayerViolation/` owns only forbidden-edge findings. `LayerViolationRule` emits
`architecture.layer-violation` per forbidden edge; its CLI aliases and severity
option still govern that producer alone.

`InternalAccess/` owns `architecture.internal-access` (configurable warning).
`EdgeEvidenceTally` tests exposure only for allowed cross-layer edges.
Omitted `exposes` permits all; an empty list exposes nothing. Templates
substitute existing bindings into FQN patterns after tuple discovery.
`LayerEdge/LayerEdgeFinding` shares source attribution. Forbidden and
internal accesses retain their target declaration multiplicity. Every layer-policy finding
includes the view in its occurrence, independently of message formatting.

`GroupCycle/` owns `architecture.group-cycle` (configurable warning).
`ArchitectureChannels::RETURN_PATH_CHANNELS` identifies edge findings that
require certain transitions. The walk uses it for the gate and its input;
Run uses it to withhold absence proofs across files on a measured data gap.
Only acyclic views participate. If `ExactAllowCycleValidator` covered every
unmarked permission, `LayerPolicy` retains that proof across expansion. The view has
no runtime group-cycle population or abstentions, even with no graph.
Observed cycles involving forbidden directions still receive explanations.
The observation walk feeds certain cross-layer
dependencies to the observed graph, and those permitted for their actual
kind to the allowed graph. A site admitted by a permission marked `allow_cycle`
enters neither (`LayerEdge::$joinsCycles`): it is no group-cycle candidate and
its internal-access finding has no cycle advice, while another kind between the
same layers can still have both. Exposure determines which producer owns an
allowed site: closed targets stay with internal access, public sites in a
nontrivial allowed component yield one group-cycle event per physical site.
Selecting only group cycles therefore omits all-private cycles.

`Topology/` counts distinct logical class pairs in each direction and keeps
one deterministic site as witness. It uses Core SCCs. Observed components
build two spanning trees on the first indirect return query. `Explanation/`
shares the component evidence across findings; `LayerEdgeAdvice` shares
routing text per source and explanations per direction. Each transition can
have a different class witness. Group connectivity does not imply a class cycle.

`LayerDeclaration/` owns `LayerDeclarationRule`, its enabled-only
`LayerDeclarationOptions`, and `LayerDeclarationValidator`. The rule emits
`architecture.unmatched-exclude` at fixed warning when an exclusion removed
nothing despite positive matches, and `architecture.doubted-assignment` at
fixed info from the contested population. `LayerOverlapDiagnostic` emits the
third ordinary channel, `architecture.layer-overlap`, at fixed info for partial
non-pattern precedence losses. `UnmatchedTypeDiagnostic` emits `architecture.unmatched-type` at fixed warning
for each authored positive or exclude type this complete run did not meet,
provided the analysed project's Composer install was read. A known neighbour
never conceals a missing type. An occurrence includes the view, exact FQN and
authored key path: `layers` has one writer per view, so the writing file,
its importers, layer index and line would only re-identify the finding when the
criterion moves into an imported file or a preset is added (ADR 0139). Two
writes of one type at one path reaching `namedTypes()` are refused as a
programmer error rather than merged;
expanded template copies share the original occurrence, and an empty template
still has its authored types judged. Messages name the configuration writer and
position. An undecidable exclusion cannot be
called inert. These are ordinary occurrence findings a baseline may accept.
`unmatched-exclude`, `unreachable-layer` and `empty-template` end with the
`Written by ...` sentence of `ConfiguredValueWriters`: `layers` is replaced
whole by its last writer, so `ViewDefinition::$layerWriters` holds
one set per view and `withExpansion()` carries it into the expanded copy. It
never enters an occurrence key, and a configuration built without it names no
author.
The validator belongs to `architecture.layer-declaration` and emits six
configuration-error occurrences: `architecture.coverage-gap`,
`architecture.unreachable-layer`, `architecture.pending-layer-matched`,
`architecture.empty-template`, `architecture.potential-shadow` and `architecture.view-refinement`.
`DeclaredLayerReachability` builds the first three; `TemplateInstanceDiagnostic`
names why a template is empty: earlier owners, its own `exclude:` or no match,
and reports an instance named exactly that the run did not produce;
`PotentialShadowDiagnostic`
renders the fifth from observed shadows. `ViewRefinementDiagnostic` compares
analysed logical assignments, including on narrow runs. It skips unassigned
children, reports missing parents or uncertain assignments individually and
uses only certain pairs as witnesses against other members of the group.

All six validator channels declare `ChannelSelectionRole::FilterExempt`.
An unrelated `--only-rule` filter cannot hide them. Selecting
just one still leaves the other five live. Disable the declaration
producer or its group to turn off validation, or set `enabled: false`. Disabled
layer-violation options do not control declaration findings. The channel names,
levels, descriptions, severities, occurrence shape, documentation page and
15-minute remediation stay unchanged. The declaration producer has no channel
named after itself. Existing channel publication order is retained.

`UnassignedClass/` owns the separate magnitude producer
`architecture.unassigned-class`, its mode options and summary. Preparation
reads `ArchitectureChannels::HEAD_PRODUCERS` and the final `RuleEnablement::runs`
answer for each producer. Git movement requires a separate active comparison
request. The collector's disjunction permits declaration
judgement when the forbidden-edge and unassigned-class consumers are disabled.

`UnassignedClassLayerRequirement` rejects a merged configuration with an enabled
`warn`/`error` mode and no declared views. The factory refuses an explicitly empty final layer list independently.
It reads final `RuleEnablement::isEnabled`, so an `only` filter does not conceal
the invalid document. `ignore`, a disabled producer and a disabled Architecture
group need no declared views. Console invokes the
public requirement after options and enablement are complete and before
discovery; it never reads the private options itself.

`unreachable-layer`, `empty-template`, `unmatched-exclude` and `unmatched-type` infer absence and
require measured `ProjectScopeJudgement::judgesNamespaceClaims()`. Missing
observed PHP, authored/generated removal and an unknown denominator can withhold
that judgement. A whole-root fallback can establish filesystem completeness;
a subset cannot assume it. Coverage, matched pending layers and observed shadows
remain valid on the measured slice. Selection does not manufacture scope.

`unmatched-type` also asks the declaration-absence question and requires the
project Composer install to have been read. Withheld scope or an unread install
produces no finding. Run computes the warning before rule execution, which
can populate the installed type index. After execution it prints the reasons
only if the exact channel is published and unresolved authored types remain.
Rules and preparation do not log, queue messages or alter the execution result.
The policy's query reads already prepared state and fails before preparation.

Spelling suggestions leave matching case-sensitive. Named types use observed
full-name spelling, with exactly placed installed declarations as an additional
source. `unreachable-layer` and `unmatched-exclude` retain their findings and add
these hints as well as pattern hints. The existing capture-pattern compiler
projects only wildcard-free inclusive subtrees and strict trailing `\**`
subtrees. The observed prefix index replaces only that literal prefix; universal,
mid-segment wildcard, `?` and capture patterns receive no suggestion. No second
pattern parser or PHP grammar is involved.

A layer declared `pending: true` — reserved for code not
written yet — is exempt from `architecture.unreachable-layer` and is reported
by `architecture.pending-layer-matched` once its criteria match, which the
matched tally sees even when a broader layer wins every assignment.
Snapshot reads membership from the accepted observation. A fixed explanation
uses the stored view definitions and class evidence without reinstalling policy.

## Definition of Done

- Keep public consumers on the declared contracts; do not import an internal
  Architecture zone from another owner.
- Preserve independent reset semantics across sequential runs. Disabled rules
  skip edge judgement. Snapshot capture still resolves membership when needed.
- Restored evidence preserves the class-by-view matrix, criteria, exclusions,
  shadow exemptions and uncertainty. Distinguish an empty view set from a
  missing assignment row.
- Update this README, the manifest inventory, topology tests, and exact
  generated projection whenever the leaf surface or zone DAG changes.


## Declared options and preparation

`LayerViolationOptions`, `InternalAccessOptions`, `GroupCycleOptions`, `LayerDeclarationOptions` and `UnassignedClassOptions`
use `fromResolved` and owner-declared forms. Framework `enabled` is legal for each producer. Unassigned
mode independently determines reportability: false+warn is lawful and off,
explicit true+ignore refuses, and warn/error activates an otherwise enabled
producer. Retired severity keys refuse through their declared replacement hint.

Preparation reads final `RuleEnablement::runs` for each producer. The shared
layer evidence walk is needed when any lawful producer runs; it must not gate
one producer through a sibling's options. Reset, no-layer short-circuiting, the captured project universe and all layer assignment judgments are unchanged.
The walk records endpoints for declaration diagnostics even with no edge rules.
`AnalysisContext::requiresEvidence()` restricts observed SCCs to layer violations
and allowed SCCs to internal access and group cycles. Only group cycles retain
public sites. Execution restrictions apply before publication selection.
DoD retains shared preparation, no work for muted/off producers and
full authored provenance of malformed options.

## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.

## Rule populations

Every ordinary channel declares and executes its ordered population predicates
through the same full `ChannelDeclaration`, including unbound rule calls and
channels omitted by publication selection. Selection affects accounting only.
The shared `LayerEvidenceCollector` memo remains keyed by the run's exact
`AnalysisContext`; rules and helpers reuse that context rather than deriving a
new context for each coordinate.

When evidence exists, every ordinary unit is counted separately per view.
A prepared policy with no views has no layer population. The entry-point
rule still judges the project's declared classes independently of views.
An unprepared `ArchitecturePolicy` still refuses. With views, a missing graph
yields one invocation abstention per affected edge producer; a known
empty edge roster yields zero members. Successful checks never add an invocation
preflight. Doubted assignment is itself one summary per view. Overlap
accounts native precedence pairs, including pairs that produce no warning;
unassigned class accounts logical class-like identities, including assigned
classes and collapsing duplicate exact declarations through the repository's
native logical roster.

`UnmatchedExcludeDiagnostic::forInertClauses(evidence, channelName, context, populationDeclaration)`
admits each authored exclude clause once before aggregating expanded instances.
`admittedClauses()` tests namespace scope before pending lifecycle; an
inactive pending clause is unjudged, while an absent exclude is outside the
roster. Its `populationGates()` contributes the lifecycle predicate to the
producer's complete declaration. The matched/excluded/unanswered comparison
remains the finding decision after admission.

`UnmatchedTypeDiagnostic::forEvidence(evidence, scope, context, declaration)` judges the full
native authored-type roster once, including met types that emit no finding.
`populationGates()` contributes the complete-scope-and-consulted-install
predicate. Authored provenance distinguishes equal FQNs at separate positions;
expanded copies retain the native coalescing. The six configuration-validator
channels stay outside ordinary rule population accounting.

Configuration reads and validates the layer-policy document. Allow owns the
shared selector language below both Configuration and Layer, including parsing
and capture values; it has no independent lifecycle and imports neither
consumer. Layer owns membership criteria and their evaluation together.

`Layer/KnownTypes` judges whether a type named by a membership criterion was
met in the analysed project. It shares ownership with `NamedType` and unmatched
type judgements. ClassContext keeps ancestry and per-class fact preparation.
