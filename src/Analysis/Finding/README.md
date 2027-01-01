# Finding

The Finding capability owns analysis-rule vocabulary, rule execution, rule configuration, emitted finding values, channel declarations, and pre-projection filtering primitives.

## Structure

```text
Finding/
├── Channel/              # Private channel classification (ChannelPurpose)
├── ChannelLevel/         # ChannelLevelRefusalWording renders the addressing verdict
├── Contract/             # Published metadata, configuration, finding, channel, and filter contracts
│   ├── Channel/          # channel identity, declaration, publication and presentation
│   │   ├── AcceptedLevel.php
│   │   ├── ChannelDeclaration.php
│   │   ├── ChannelDeclarationRegistryInterface.php
│   │   ├── ChannelIdentityInterface.php
│   │   ├── ChannelPresentation.php
│   │   ├── ChannelPresentationInterface.php
│   │   ├── ChannelPublication.php
│   │   ├── ChannelSelectionRole.php
│   │   ├── ChannelSelector.php # one authored selector: validity, reach and exactness
│   │   ├── ChannelShape.php
│   │   ├── ChannelUniverseInterface.php
│   │   ├── FindingChannel.php
│   │   ├── JudgedMetrics.php
│   │   ├── LevelActivity.php
│   │   ├── OptionActivity.php
│   │   └── ProducerDeclaration.php
│   ├── Cycle/
│   │   └── CycleExplanationInterface.php # Shared component, optional edge label and advice
│   ├── ThresholdCrossing.php # Raw value against selected effective threshold
│   ├── RulePublicationInterface.php # External selection and activity projection
│   ├── GlobalValueWriters.php # Who wrote each global suppress_paths / suppress_namespaces value
│   ├── Configuration/    # completed carrier and public typed options construction
│   │   ├── FindingConfiguration.php
│   │   └── RuleOptionsBuild.php
│   ├── Selection/        # public authored decisions and their trace
│   │   ├── SelectionCellAddress.php # declared producer/channel/level/role
│   │   ├── AuthoredCellDecision.php # switch, admission and decisive writers
│   │   ├── CellSwitch.php
│   │   ├── CellAdmission.php
│   │   ├── SelectionFilter.php
│   │   ├── SelectionRecord.php
│   │   ├── SelectionTrace.php
│   │   └── StatedEnablement.php
│   ├── Population/       # declared eligibility and immutable selected judgements
│   │   ├── PopulationGate.php
│   │   ├── GatePredicate.php
│   │   ├── GateInput.php
│   │   ├── KeyPresent.php
│   │   ├── KeyThreshold.php
│   │   ├── FlagExcludes.php
│   │   ├── KindIn.php
│   │   ├── NameMatches.php
│   │   ├── RuleValueThreshold.php
│   │   ├── ContextGuard.php
│   │   ├── PopulationIdentity.php
│   │   ├── RuleAbstention.php
│   │   └── JudgedPopulation.php
│   ├── ProjectScope/     # measured judgement, doors, channel lists and selector verdicts
│   ├── Control/          # control scopes, observed namespace gates, bands and comparisons
│   ├── Filter/           # Ordered finding-filter stages and results
│   │   └── FindingNamespace.php # declared namespace of a finding, excluding project subjects
│   ├── Rule/             # Rule authoring contracts
│   │   ├── RuleExecutionIdentity.php # Correlates a traced context with its direct result
│   │   ├── RuleDescriptionReader.php # validates each rule's own declared description
│   │   ├── IntegerThresholdOptionsTrait.php # shared integer-band construction and queries
│   │   ├── MaximumThresholdOptionsTrait.php # typed class-maximum fields
│   │   ├── ThresholdOptionQueries.php # direction-aware severity and override queries
│   │   ├── EnablementOptionsTrait.php # enabled-only construction and queries
│   │   ├── HierarchicalOptionsQueries.php # typed metric-owned level slots
│   │   ├── LevelGatedOptionsInterface.php # boolean option controlling a producer level
│   │   ├── OptionLanguage/
│   │   │   ├── BandDirection.php
│   │   │   ├── FrameworkOptionKeys.php
│   │   │   ├── NoConfiguredBoundary.php
│   │   │   ├── ResolvedRuleOptionValues.php
│   │   │   ├── RuleOptionAddress.php
│   │   │   ├── RuleOptionBand.php
│   │   │   ├── RuleOptionDocumentFormsInterface.php
│   │   │   ├── RuleOptionKey.php
│   │   │   ├── RuleOptionKeySet.php
│   │   │   ├── RuleOptionRefusal.php
│   │   │   ├── RuleOptionRefusalWording.php
│   │   │   ├── RuleOptionShape.php
│   │   │   ├── RuleOptionSurface.php
│   │   │   ├── RuleOptionValueForm.php
│   │   │   ├── RuleOptionWordSet.php
│   │   │   ├── ThresholdBoundary.php # one applied boundary, its axis and worse direction
│   │   │   ├── ThresholdPair.php # typed parsing result and severity comparison
│   │   │   └── ThresholdParser.php
│   │   ├── ChannelLevel/
│   │   │   ├── ChannelLevelAddressing.php
│   │   │   └── ChannelLevelSelector.php
│   │   └── Override/     # numeric validation and authored request
│   │       ├── OverrideValidationFailure.php # public rejected-override value
│   │       ├── ThresholdOverrideRequest.php # values, syntax and written axes
│   │       ├── OverrideAxis.php # warning or error
│   │       └── OverrideSyntax.php # shorthand or explicit axes
│   └── Threshold/        # threshold override value and the per-execution LimitWatch
├── Exclusion/            # Private namespace and path exclusion stores, plus the one reader of a producer's configured suppression options
├── Rule/                 # Executable producer and channel implementations
│   ├── AbstractRule.php # exact named rule-authoring extension; metadata readers use RuleDefinitionInterface
│   ├── RulePopulationAdmission.php # protected runtime admission for subjects, occurrences and declaration rosters
│   ├── RulePopulationDeclarations.php # stateless protected population vocabulary
│   └── Override/
│       └── NonNegativeOverrideThresholds.php # shared numeric judgement and spelling
├── RuleConfiguration/    # private rule configuration language and resolution
│   ├── ProducerOptionsBuild.php # immutable options for one producer
│   ├── NamespaceLimitWrites.php # last surviving pair or effective removal
│   ├── OptionActivityResolution.php # per-cell mode and level activity
│   ├── ThresholdBandRefusal.php # winning authored and default halves
│   ├── Selection/        # authored selection interpretation
│   │   ├── RuleEnablementResolver.php # executable enablement resolution
│   │   └── RuleNameJudge.php # registered/retired name judgement
│   └── OptionForms/      # private declaration interpretation
│       ├── RuleOptionShapeMatcher.php # declaration checks in governance and tests
│       ├── RuleOptionSchemaProjection.php # document form of one declaration
│       ├── RuleOptionDocumentForms.php # root/level/framework document forms
│       ├── RuleOptionDeclarations.php # disjoint recognition states
│       └── RuleOptionKeyMetadata.php # bands, shorthands, axes and retirements
├── RuleMetadata/         # RuleFamily derives display groups; RuleOwnConstantReader checks declaration ownership
├── Selection/            # private authored selection and retired-name advice
│   ├── AuthoredSelection.php # every authored writer and its provenance
│   ├── AuthoredSelectionDiagnostics.php # selector and namespace-channel judgement
│   ├── SelectionSpecificity.php # selector-cell membership and rank
│   ├── SelectionRefusals.php # contradictory or ineffective authored choices
│   ├── SelectionCauses.php # complete decisive ties and source ordering
│   └── EnablementIndex.php # immutable producer/channel cell lookup
├── Population/           # private per-call accumulation
│   ├── PopulationSession.php # selected publication, declaration validation and one freeze
│   └── PopulationTrace.php # unit counts and bounded canonical examples
├── SuppressionBinding/   # Whether a configured suppression value named anything the run holds
│   ├── ConfiguredValueJudge.php # Reach, binding and the installed-writer question for one value
│   ├── PathBinding.php   # Path values against the analysed, failed and generated-excluded files and directories
│   ├── UnboundSuppressionFinding.php # Messages for values that bind to nothing
│   └── UnboundSuppressionPopulation.php # The judged population of one audit call
├── RuleExecution.php     # Selects producers, executes them, and returns what happened as a value
├── RuleMaterialization.php # Ordered deferred rules and validators for one snapshot identity
├── FindingPublication.php # Exclusion accounting and channel-selection projection behind RulePublicationInterface
└── ChannelPresentationView.php # Joins a channel to its description and its producer's docs page
```

`Contract/Channel` promises channel facts and their publication to consumers;
`Contract/Selection` promises authored decisions and their trace.
`Contract/Channel/ChannelSelector` holds the one rank by which a more exact
selector wins; rule selection and Console's `fail_on` policy both read it.
`Contract/Rule/OptionLanguage` owns the complete declared option vocabulary,
including its numeric boundary forms; `Contract/Rule/ChannelLevel` owns
channel/level addressing and passes parsed text and separators to `ChannelLevel`.
These public subsubjects retain Finding as their semantic capability owner.

`RuleMaterialization` owns lazy instance caches and ordered producer metadata;
`FindingPublication` owns the one execution exclusion ledger and reads the live
configuration registry. Execution and publication share this materialization;
the executor asks the publisher for the current enablement and snapshot.
Late publication uses the same channel selection without mutating the completed
ledger. External readers use `RulePublicationInterface` for `publishable()`,
`publication()` and `levelActivity()`; `RuleExecutionInterface` exposes
`execute()` and `allRules()`. Population sessions, per-rule publication and
ledger completion remain internal to Finding.

`ThresholdCrossing` supplies wording from a raw numeric value and the selected
effective threshold: equality reaches it and a strictly greater value exceeds
it, regardless of display rounding. A value below that boundary is not a
crossing. Rule-specific lower-is-worse messages keep their own wording.
`AbstractRule::thresholdFinding()` assembles the selected severity, band,
threshold wording, optional recommendation and exact subject once. Rules retain their
population admission, effective override selection, and subject-specific text;
regular and value-object constructor bands remain separate.
`AnalysisContext` indexes complete threshold-override winners by exact subject
and literal rule name. Selection keeps scope specificity, then the shorter
span, then the first insertion; it never merges partial winning overrides.
Every new context rebuilds its private index from its own raw bindings,
including directive counterfactuals.

Each `RuleExecution::execute()` creates a fresh `RuleExecutionIdentity`.
The traced context shared by producers and validators and the direct result
carry the same object. Compare by identity only. A hand-built context or
result defaults to null, and merging two execution results drops the marker.
It carries no analysis state and cannot certify that an execution returned
successfully. Only the caller can establish that by taking the direct result.

`RuleExecutionInterface::execute()` returns `RuleExecutionResult` (in `Contract/`)
rather than a bare finding list: `$produced` (everything rules and their
configuration validators produced, before the per-rule exclusion ledger and
per-finding channel selection ran), `$published` (the subset `execute()` used
to return), `$exclusions` (`RuleExclusionStats`, unchanged), and
`$levelActivity` (`LevelActivity`), `$selection` (`SelectionTrace`), and
`$population` (`JudgedPopulation`). Reporting's
`SuppressionCompositionBuilder` reads `$produced` and `$exclusions` to publish
`--format=suppressed`. Run's outward `AnalysisResult::findings()` composes
execution `$published` with late Inline usage and unmatched-exclude findings;
those late findings never enlarge execution publication or its audit ledger.

The ledger half of the `$produced`/`$published` difference is in `$exclusions`.
The selection half is in `$selection`: retained produced findings removed by
channel selection carry their deciding statement. Reporting accounts for them
under mechanism `selection`. A producer skipped before execution created no
findings; its reason is separate `notRun` metadata, never an invented removal.
For a skipped producer, any live channel/level cell makes the effective `only_rules`
filter decisive. If every cell is inactive, `notRun()` reports `disabled` with
the first cell's cause. A producer that runs has no `notRun` entry.
Selection has no stale-suppression count because it states what this invocation
asks to publish rather than a premise about accepted code debt.

`SuppressionBinding/` answers a question no rule can: whether a `suppress_paths`
or `suppress_namespaces` value — global or under `rules.<name>` — named any file
this run analysed or any namespace it declared. That is a different zero from
the one `--format=suppressed` publishes: `neverMatched` is built from removals,
so it says "this suppressor removed nothing", which an honest, paid-down
suppression also reaches; binding-zero says "this suppressor named nothing",
which no repaired code can cause. `UnboundSuppressionRule` gives the three
`suppression.unmatched-*` channels their identity, options and place in
`qmx rules`; `UnboundSuppressionAudit` — published beside `ValueScopeJudgement`,
the run shape it is called with —
builds the findings and passes them through `publishable()` itself, and is
called by `FindingProjection` at the reporting seam, the one place the
configured values and the run's universes are both in hand.
Every value is an explicit `exact`, `subtree`, or `regex` selector mapping;
the application and audit carry the same bound Core pattern, while reports use
its authored `kind:value` identity rather than the rendered PCRE.

For configured project obligations, `ProjectScopeJudgement::projectSourcesChanged()`
identifies an override that skips measurement. A wider run can still satisfy
`judgesProjectAbsence()` when it proves coverage of every project root.
`judgesProjectOmissions` preserves independently verified omissions when
local options only expand discovery. Without an override, an incomplete source
proof leaves measurement unjudged. `judgesProjectMeasurement()` requires the
whole source set, including potential incoming consumers. Collection and
dependency completeness remain separate checks. For a missing selector require
`judgesProjectAbsence()` alongside the captured head and exact or subtree
checks. A positive witness needs no absence proof.

The audit consumes the pipeline's single measured `ProjectScopeJudgement`.
Namespace/declaration absence asks `judgesNamespaceClaims()`; path values ask
`judgesExcludeSelectors()`, and rule-ledger namespace values also ask the former.
Literal (`exact`/`subtree`) namespace values ask `judgesExactNamespace()` or
`judgesNamespaceSubtree()` instead: excluded PHP files and generated removal
withhold only a value the removed code could have declared, as
`RemovedCodeNamespaces` (`mayDeclare()` / `mayDeclareWithin()`) records, and they
are consulted even when no door is open. `ValueScopeJudgement::withholdsOnlyForRemovedCode()`
and `UnboundSuppressionAudit::withheldForRemovedCode()` name the values removed
code alone kept unjudged; any entry that failed analysis (the `FileUniverse`
shape every public audit method takes, `AnalysisCoverage::fileUniverse()`)
leaves every namespace value unjudged, and a path value that binds no analysed
file unjudged when an unanalysed entry may hold what it names
(`PathBinding::unanalysedMayHold()`: a failed or `@generated`-excluded file the
value matches, a failed directory its literal lies beneath, any failed
directory for a regex). A literal value
the analysed namespace tree already binds is judged and bound beside removed code,
since removed code can only add namespaces. A `ProjectScopeJudgement` without
removed-code namespaces treats them as unknown (`removedCodeIsKnown()` is false);
a caller that knows nothing was removed passes `RemovedCodeNamespaces::none()`.
`RemovedCodeNamespaces` (`none`/`known`/`unknown`, ASCII case-folded, ancestors of
a declared namespace count as declared) lives in `Contract/ProjectScope`; Run
produces it. Regex namespace values and the six other namespace-claim channels
keep asking `judgesNamespaceClaims()`.
Report state and a second Console boolean do not substitute for those facts.
Accepted PSR-4 records still locate values independently of report state;
without a usable map namespace values remain unjudged.

`ValueScopeJudgement` also checks each location. A literal under a removed-entry
anchor is not judged. Path/ledger regex is unjudged when path completeness is
withheld or authored removal could hide a match; a complete named PHP roster
can satisfy that measured path question just as a directory selection can.
Run constructs this immutable answer once in its final scope measurement from
the captured manifest facts. Console uses that same answer for suppression
findings and the report's skipped values; neither reader reconstructs it.
Namespace regex also needs complete declaration evidence. Generated removal
withholds that namespace question while leaving path completeness open (a path
regex matching a generated-excluded file is still withheld by `PathBinding`). This
conservative rule may leave an unrelated stale regex unjudged; rerun without the exclusion to settle it. The audit opens
no source or manifest. Reports publish skipped `{channel, option, pattern}`
values even on a `covered` run.

`Contract/ProjectScope` owns the judgement, doors, channel lists and selector
verdict vocabulary. Its closed factory derives source/hidden-directory outcomes
from measured facts; nonempty distinct origin lists are required, and duplicates
are refused. Run supplies facts, and readers ask their own question.
Settled `Removed` and named inaccessible evidence survive withheld selector
completeness. See [Finding decisions](DECISIONS.md).

`AnalysisContext::$collectionComplete` records whether the selected inputs
were collected successfully. A deliberately narrow scope can be complete.
Rules that draw conclusions from absent dependencies must check this fact.

`AnalysisContext::requiresEvidence()` lets shared collectors skip work outside
the executing producer restriction and selected channel levels. Without an
execution session it conservatively requests evidence. Hosted population
accounting continues to use the publication address independently.

`SubjectCoverageFacts` indexes the measured run's analyzed and failed files once.
`hasChannelWideGaps()` distinguishes missing graph evidence from incomplete
per-file counts. Both restrict absence proofs for the affected identities.
Its `covers(ValueReach, SymbolLevel, SubjectCoverageObservation)` query separates
an analyzed local file, a positively verified absent file and a nonlocal region.
Local member evidence can survive an unrelated failed file; a nonlocal absence
needs a known complete declaration population. A verified absent exact file can
prove absence even for a run-wide producer. A present run-wide subject still
requires its wider population. For local subjects, a complete selected universe
is not withheld by unrelated generated or configured-excluded files. Explicit
path narrowing, unknown discovery and failed files still withhold Run-wide
claims; namespace/project absence retains its stricter declaration question.
Baseline and Inline use this same Finding-owned answer instead of deriving
separate scope heuristics.

`LevelActivity` records the producer/level cells admitted by the committed
`RuleEnablement`. `RulePublicationInterface::levelActivity()` reads that immutable
answer without running rules. Rule instances no longer provide a second activity
algorithm or reconstruct selection from their options. The directive audit keeps
the distinction between a level not declared and a declared level switched off.

`RulePublicationInterface::publication()` returns `ChannelPublication`; its
`publishes(producer, channel, level, addressedProducer)` query reads the same
completed enablement for Baseline cleanup/explain and other identity-only readers.
Channel/level selection, option activity and declared diagnostic roles therefore
do not drift between execution and those readers.
After checking publication at namespace level, Baseline asks
`ChannelPublication::selectsNamespace()` about each historical namespace.
The query uses the captured producer options implementing
`NamespaceLimitOptionsInterface`, even for namespaces absent from this run.

`RuleExecutionInterface` exposes immutable `RuleMetadata`, not concrete instances.
`AbstractRule` reads each concrete rule's `NAME` and `DESCRIPTION` constants;
`RuleNameReader` and `RuleDescriptionReader` refuse inherited placeholders
when a rule uses those shared methods. A rule with its own description method
may compute that text, as the computed-metric family does.
`RuleConfigurationInterface::replace(FindingConfiguration)` publishes resolved
options, final enablement and the invocation channel snapshot. No raw options,
`RuleSelection` DTO or live catalogue is an alternate committed configuration.
`resetRuntimeState()` clears invocation configuration and exclusions before a new
run; configuration must complete preflight before the next replacement.

A rule instance is reused within one resolved options snapshot and replaced
when the snapshot changes. It is executed more than once per run, so it carries
no state between calls: `RuleInterface::analyze()` states the
contract, including which writes through an injected collaborator stay inside
it, and `governance/RuleDeclaration/RuleInstanceStatelessnessTest` refuses a
registered rule or validator with a reassignable or static property, a readonly
property its source writes outside the constructor, or a `static` variable.

`ThresholdAwareOptionsInterface::warningBoundary()` is how a rule's options
name the warning boundary of the channel they configure, returning the number or
`NoConfiguredBoundary::MoreThanOneBoundary` when the class holds several and
nothing in the question says which applied. Options that hold no boundary at all
express that by not implementing the interface. `baseline:explain` reads it
instead of guessing property names; `getSeverity()` witnesses the declaration
only for rules that delegate to it. Duplication
is a concrete exception to the common pattern: `duplication.clone` declares
only the File channel, publishes one finding per copy that no longer copy covers, with
that copy's covered `codeLines`, and has no configured warning boundary. Its
`SUPPORTS_THRESHOLD_OVERRIDE` metadata is false; Finding rejects
`@qmx-threshold duplication.clone` through the existing unsupported-threshold
diagnostic. The subject and symbol identify the copy's project-relative file;
occurrence distinguishes copies within that file.

`RuleOptionKeySet` is how an options class states which option keys it answers
for, at the rule's own depth and inside each level slot, instead of the reader
reconstructing that set from constructor reflection plus opt-in interfaces. It
holds four disjoint states — accepted, accepted with detailed owner validation,
answered by the class for its declared refusal, and unknown — declared in the
canonical kebab spelling users type, and
compared after `ConfigKeySpelling::normalize()` on both sides so snake, camel
and kebab stay one key. `RuleOptionsInterface::acceptedOptionKeys()` and
`LevelOptionsInterface::acceptedOptionKeys()` publish it; a hierarchical
options class also names the level options class behind each slot through
`HierarchicalRuleOptionsInterface::levelOptionsClasses()`, because slots of one
rule accept different key sets and the map cannot be derived from parameter
types.

Each accepted key carries its form in the same entry, as a `RuleOptionShape`:
an integer, a number, a boolean, a string, a non-empty string, a list or map of
one of those, a nested block, a union of several, or a closed set of words
(`RuleOptionWordSet`), each optionally accepting an explicit `null`. The closed
set is deliberately narrow: a set whose members exist
only at run time, and a value constrained by a pattern rather than by
membership, stay with the readers that own them instead of being spelled as a
shape. A closed set is declared with `RuleOptionShape::words(wordSet)`;
`RuleOptionWordSet::of()` and `::foldingCase()` carry the sensitive/folding
choice on the set itself, matching the reader's own comparison. The shape
publishes its nullable `words` property for declaration/reader agreement.
A declaration on the wrong side of that split either
refuses a spelling its reader would honour or accepts one its reader then
drops without a word. Three readers inside `rules:` fold case and declare
`words(RuleOptionWordSet::foldingCase(...))`: `annotation.directive`'s `unused-directive-severity`,
`architecture.unassigned-class`'s `mode`, and `architecture.layer-violation`'s
`severity`. The form lives *inside* the key set rather than beside it,
so a key cannot be admitted by one declaration and shaped by another; it is
derived from what the reading code does with the value — the cast's target, the
guard's predicate — not from what the key is called, which is what the removed
`validateNumericFields()` judged by. `RuleOptionSchemaProjection` translates
the declaration into Configuration's `NodeSchema`. During layer reading,
`WrittenForm` reports type mismatches and `ScalarConstraints` reports range,
blank text and vocabulary errors. A number carries its range as well as its type:
`integer()` and `number()` are never negative, because every such option is a
count or a boundary on a measurement that is never negative and a negative
boundary inverts the rule rather than tightening it; `signedNumber()` keeps
both signs for a boundary on a user-written computed-metric formula. The range
lives on the form, so the key walk and the `threshold` shorthand unfolding ask
one question, and a value out of range is refused with the value itself
(`got -1`). A hierarchical rule does not restate its level slots
here: both `RuleOptionKeySet::withLevelSlots()` and
`RuleOptionDeclarations::withLevelSlots()` take the list of keys from
`levelOptionsClasses()`. `RuleOptionSurface` retains the full class map
for interpreting each slot's form.

`RuleOptionShape` holds immutable recursive declaration data and preserves the
authoring DSL. Governance and tests use the private `RuleOptionShapeMatcher`
to check declarations independently of document reading.
`RuleOptionShape::removableMapOf()` admits literal `false` beside a named
record. Configuration consumes the removal after judging each layer. CLI
addresses the map as a whole; individual entries remain file-only.
`RuleOptionSurface::shapeAt()` returns the declared root, level or framework
shape. CLI and Inline receive `RuleOptionDocumentFormsInterface` for
`schema(surface)` and `schemaAt(surface, address)`; its private implementation
projects the same declaration facts into `NodeSchema`.
`RuleOptionKeySet` combines recognition and metadata without duplicating either.
Root and level schema projection retain their distinct meaning.
See [Finding decisions](DECISIONS.md).

`RuleOptionsInterface::acceptedOptionKeys()` and each hierarchical
`levelOptionsClasses()` are the owner declarations. `RuleOptionSurface` combines
those declarations with framework-owned `enabled` and suppression keys, and
provides the same accepted root/level sets to the document schema and listing.
Root keys and level segments use only the declared snake, camel and kebab
spellings at every door; a case mismatch is refused with the accepted spelling.
Rule-owner case mismatches suggest the exact registered owner. CLI refusals
retain the complete authored expression rather than reconstructing it from
canonical keys. The constructor is not another dictionary. `RulesSection` is registered for
`rules`, `only_rules` and `disabled_rules`; no undeclared raw rule subtree remains.

The named external operations are published by
`Contract\Configuration\RuleOptionsBuild` and the concrete
`RuleConfiguration\Selection\RuleEnablementResolver` and
`RuleConfiguration\Selection\RuleNameJudge` services. They share the rule configuration
language lifecycle: name judgement validates its authored keys, enablement
resolution interprets its selection statements and option activity. Their public values
remain the vocabulary-only `Contract\Selection` types, including
`StatedEnablement`.
Console preflight consumes Build/Resolver, RulesCommand consumes Resolver,
CliOptionsParser consumes Judge, and DI composes the same concrete services.
The returned StatedEnablement exposes decisions, diagnostics and the only filter.
Build takes only RuleExecutionInterface; its suppression decoder remains private,
not a constructor dependency exposed to consumers.

`RuleEnablementResolver::decide()` reads every authored enabled/disabled writer
and the effective only filter against the invocation's immutable channel universe.
It also refuses a non-empty per-rule `suppress_namespaces` / `suppress_paths` on a
producer whose every channel is out of its reach: project-scoped by
`ChannelFileScope`, a configuration error or a run audit (the scope is injected with
`ChannelPresentationInterface`, which supplies the docs link in the refusal).
Every unknown selector, unknown namespace channel and such suppression of the
document is named in one refusal.
`RuleOptionsBuild::build()` constructs options even for inactive producers.
It calls `fromResolved(ResolvedRuleOptionValues)` by default. Producers owning
policy outside `rules` can implement `Contract/Rule/DocumentRuleOptionsInterface`
to declare their `sectionKey()` and receive `fromDocument` with the rule values,
the section as authored by the project and its effective value. Both section
nodes retain their own writers and can be absent independently.
The builder projects typed suppression values and names every rule whose options
are refused, one refusal per rule. `conclude()` adds each cell's option activity,
refuses contradictory, empty, dead, outside-filter or explicitly muted enables,
and returns the single final `RuleEnablement`. Configuration publishers commit
that completed carrier atomically; lazy rule execution never parses raw arrays.

Forms are expanded in the layer that wrote them, before merging. `threshold`
and its graduated pair are mutually exclusive in one band in one layer. A top
hierarchical shorthand conflicts with an explicit write to the same expanded
leaf in that layer; independent leaves such as level enabled are preserved.
Different layers merge their expanded leaves. Empty rule/level maps and null
write nothing. The boolean rule form changes enabled only and preserves lower
options. A reset without enumerating defaults is not expressed by this language.

`ResolvedRuleOptionValues` exposes the declared values and their authored history.
Owners perform their numeric judgement on effective bands; a refusal retains
full rules/producer/key paths, the real contributing sources and any default half.
No winner masks malformed lower-layer input. Existing academic algorithms and
numeric defaults are independent of these configuration semantics.

The threshold completeness guard checks judge-call counts per path and membership
of named band references. It does not establish a bijection between distinct bands
and calls: a repeated known band can satisfy count/membership while another band
is not independently witnessed. Owner builder differential/drift regressions
observe the resulting behaviour; documentation must not promise exactly one call
per distinct band from that guard alone.

Namespace-channel exclusions use `ChannelLevelAddressing` with the producer's
actual channels and required Namespace level. One channel must witness selector
membership, producer membership and declared level simultaneously. Unknown and
retired keys are refused through the declared vocabulary with one replacement
hint, not by a second raw dictionary walk.

`RuleEnablement` distinguishes execution (`runs`) from finding publication
(`publishes`). Declaration roles are `Selectable`, `FilterExempt` and
`FollowsAddressedRule`; a role is not an implicit exact enable. Produced findings
removed by the final selection are recorded separately from producers that never
ran. Decisive tied writers remain attached to the decision, so listings and audit
publishers do not reconstruct provenance from displayed text.
`EnablementDecision` is constructed from a `SelectionCellAddress`, an
`AuthoredCellDecision` and `OptionActivity`. Its readonly observations remain
available; statement and provenance are projected from the first decisive writer.
`CellSwitch` and `CellAdmission` express the authored choice without independent
boolean constructor switches. Private selection and options builders retain
the same decide/build/conclude publication boundary.

`ControlScope` and `ThresholdOverride` are Finding-owned vocabulary. Inline
produces them from source annotations, Run transports them, and Finding applies
them while selecting effective rule thresholds.

NonNegativeOverrideThresholds owns Warning-first/Error-second non-negativity
and diagnostic number spelling. WarningOnlyValidator asks only about its
Warning before refusing an authored Error; pair strategies judge both values
before their own ordering constraint.

Rule-specific override validators receive one ThresholdOverrideRequest. Its
constructor admits equal non-null shorthand or distinct explicit axes matching
the non-null values. The consumer skips validation when no override exists;
malformed authored input remains a diagnostic. Warning-only validation refuses
actually authored Error, while an implicit equal shorthand stays lawful.

Infrastructure composes these internals through `FindingConfigurator`. Rule discovery and container construction remain Infrastructure concerns.

Finding owns the channel name space as a contract and not as an implementation.
`ChannelUniverseInterface` composes three narrow views —
`ChannelDeclarationRegistryInterface` (what a channel declares),
`RuleChannelRegistryInterface` (what a producer emits) and
`ChannelIdentityInterface` (which names exist, what they belong to, what `X.*`
expands to) — and Infrastructure supplies the single instance behind them.
Matching stays string comparison in `NameSelector`, the one selector grammar
there is now that a channel is one name; it does not consult the universe, and
the universe validates and resolves. `ChannelDeclaration` carries `direction`
(present only for a `magnitude` producer's channel), `levels`,
`configurationError`, `description`, the selection role and warning-boundary
eligibility. These are channel facts, not another producer option store.

`description` is the channel's own display text, declared with `describedAs()`.
The channel named after its producer declares none — the producer's
`getDescription()` describes it — and every other channel must declare one:
`architecture.doubted-assignment` is not a forbidden layer dependency, so the
producer's text published under its name would describe the wrong finding.
`ChannelDeclarationCompilerPass` refuses the container build on either
violation, for rules and validators alike.

`ChannelShape` is a producer property, not a channel one:
`RuleInterface::shape()` and `ConfigurationValidatorInterface::shape()` answer
it once per producer, read by a plain static call the same way
`getOptionsClass()` already is. The computed-metric family is why direction
stayed on the channel instead of moving with shape — its per-dimension direction
comes from each `ComputedMetricDefinition`'s own `inverted` flag at run time, so
one producer answers both `higher` and `lower` depending on the channel, while
its shape is uniformly `magnitude`. `ChannelDeclarationCompilerPass` checks two
things registry assembly alone can: that a producer's declared shape agrees
with whether its independent channels carry a direction, and that a validator agrees
with the rule whose name it borrows.

`ChannelDeclaration::aggregateSite()` describes a class-level occurrence
within a project magnitude. The compiler requires a distinct channel name
and a primary project magnitude declared by the same rule. A site has its
own count ceiling and no additional remediation minutes. It always reads
run evidence and never uses the aggregate's warning threshold.

`ChannelDeclaration::changeEvent()` declares a selectable class occurrence
based on run evidence, without a metric, direction or warning boundary.
`isChangeEvent()` distinguishes it from aggregate sites and configuration
errors. Its producer must declare its own `REMEDIATION_MINUTES = 0`, emit
only that primary channel and have no validator channels or threshold
overrides. Ordinary rules still require a positive estimate.

`LevelGatedOptionsInterface` identifies the boolean option and effective
state controlling all channels of a producer at one level. A null result
leaves the level active. `OptionActivityResolution` retains the last
effective writer and rejects competing mode or hierarchical switches.
`CircularDependencyOptions` implements this contract for `report-edges`.
The same capability's `Edge\SiteExplanation` implements `CycleExplanationInterface`
to share advice across the sites of one class cycle.

`isConfigurationError()`: whether the channel's findings report a mistake in the
configuration rather than debt in the code — such a finding is refused by every
baseline path and fails the run without consulting `fail_on`. **It is not
authored.** `ConfigurationValidatorInterface` is the second kind of finding
producer, and a channel is a configuration error exactly when a validator
declared it. `ChannelDeclaration`'s constructor is private, its public factories
yield `false`, and `asConfigurationError()` is applied in one place — the
channel-registry assembly in `ChannelDeclarationCompilerPass`, where the
declaring type is still known. `ConfigurationErrorClassificationTopologyTest`
counts that place, and pins that no other production file even names the wither, so
an indirect call cannot hide from the count. The six layer-declaration verdicts, three
inline-directive errors and two unmatched namespace limit audits carry it. Layer-policy findings preserve their nullable
`view` attribution across copies. `OccurrenceKey::semantic()` retains string
evidence named `view` alongside its digest. `Finding` derives the published
name from that key so it cannot contradict the accepted occurrence.

A validator is not free-standing: `producerRuleName()` names the rule it belongs
to, and that name is what registers its channels, what `--disable-rule` and
`only_rules` address, what resolves its documentation page and remediation
estimate, and whose `enabled` option it answers to. Only rule selection silences
its findings: `FindingPublication` passes them by the per-rule
exclusion ledger, and `FindingProjector` by every later filter. `RuleExecution` runs it in that rule's slot,
so its findings keep their position in every report that does not sort, and
refuses a finding on a channel the validator does not declare.

`levels`: the `SymbolLevel`s the channel reports at, declared in full and never
empty. It governs what the registry accepts. Emission is a separate path — a
rule builds its finding's subject and the level follows from that — so the two
can disagree, and `ChannelLevelDeclarationDriftTest` runs the external corpus to
find out whether they have.

Three artefacts have to agree about a level, and each pair is compared by a
test rather than by convention: the channel **name** against the channel's
**declaration** (`ChannelLevelAssemblyTopologyTest` — no declared code carries a
level at all, and no level segment may be written as a literal anywhere in
`src/`; the detector is held against a retired level-bearing name so an empty
offender list cannot mean "it stopped recognising anything"),
the declaration against what the product is **observed** emitting
(`ChannelLevelDeclarationDriftTest`), and the declaration against the tracked
fixture (`ChannelDeclarationFixtureDriftTest`). Finding neither resolves computed
definitions nor retains Infrastructure-owned definition state.

`ChannelPresentationInterface` (`presentationFor()` → `ChannelPresentation`)
joins `ChannelIdentityInterface::producerOf()` with the channel's declared
`description`, falling back to the producer's own `RuleMetadata` description
for the channel named after it, and with the producer's declared documentation
page —
`ChannelPresentationView` is the composing service, a small run-time join
rather than a fourth view on the universe (rule *instances* do not exist when
the universe is assembled). It cannot depend on `ComputedMetricDefinition` to
prefer a configured `computed.*`/`health.*` channel's own description without
closing a dependency cycle back onto this capability; that preference is
layered on by `Infrastructure\Rule\ComputedMetricChannelPresentation`, a
decorator registered in front of the public alias.


## Producer and channel identity

The registered metadata set is a set of producers, not a channel count. A producer
may emit several named channels; computed/health channels and their reporting
levels depend on the immutable definition snapshot for this invocation. Never
substitute a static producer list for the channel universe. Level-qualified
selection addresses a declared channel code, not an alias for every producer.

`usesProducerWarningBoundary` defaults to true. A secondary channel may opt out
with `withoutConfiguredWarningBoundary()` without changing its producer's
magnitude shape. The options still own the actual warning number or reason none
exists. LCOM's primary boundary remains 3; `cohesion.unmatched-exclude-method`
uses project magnitude 1 and no configured boundary. Judged catalog membership
is not boundary eligibility: GodClass legitimately has no catalog judge but has
an options boundary.

`FindingNamespace::declared()` reads the symbol namespace and then the exact
declaration subject when needed. Namespace suppression retains this declared
view and never imports file-to-namespace attribution from reporting selection.

## Project obligations

Resolved producer options opt in through `Contract/Configuration/PolicyOptionsInterface`.
Return `PolicyObligation` values using authored enablement before selection. Each
owner/key pair identifies one required channel and level. Mark effective-only
controls `local` and supply `overrideReason` for displaced project controls.
`ResolvedRuleOptions::policySeed` applies the same selection to preflight and
execution. `PopulationSession` creates a `PolicyLedger` for a full execution.
Check `AnalysisContext::expectsPolicy` before recording one final `recordPolicy`
answer. A rule can answer for itself and its explicitly hosted producers. A
validator can answer only for its producer on its own declared audit channels.
Return selected policy audit findings exclusively from `validate()`. Returning
one from `analyze()` fails execution before the two lists are combined.
For each selected audit coordinate, pass the same `Finding` instances to
`recordPolicy` and return them from `validate()`, including each occurrence
exactly once. Order may differ. Supply unresolved reasons alongside known
breaches. Pass positive observations separately as `evidence` so they never
change the verdict. Ordinary measured excess stays in the rule's findings. The immutable `PolicyCoverage`
on `JudgedPopulation` survives even when no population members were admitted.
`PolicyObligation` copies the optional `directionDeclaration` by value before
selection, including roots and relations. A skipped obligation keeps its own
writers and reserve even when another configuration replaces it. The seed
bounds direction selection causes over 256 bytes; `RuleEnablement::notRun()`
retains the full producer explanation. `PolicyLedger` copies root exception
and live direction evidence by value.
Branch on `category: directions` before reading a direction site or
reserve; root exceptions retain their original file and reason fields.

## Selected rule populations

`NamespaceLimitOptionsInterface` adds the project audit switch and requested
heads to hierarchical options. `RuleOptionShape::record` describes the closed
fields of a named entry. `ChannelPublication` selects project producers before
`FindingPublication` asks `ResolvedRuleOptions` for their heads. A bounded list
of withheld namespace limits accompanies the ordinary `JudgedPopulation`
partition: examples alone cannot recover every skipped occurrence. Only the
main execution supplies those facts for reports and `SubjectCoverageFacts`.

`ChannelDeclaration.judges` carries `JudgedMetrics`. Assembly validates its
catalog keys and the runtime channel registry reads their reach. Rule authors
construct those keys through `AbstractRule` without importing the value type.
`PopulationGate.predicate` carries `GatePredicate`. The `api` view permits
direct use of both types by modules allowed to depend on Finding. Trace field
reads separately when changing either contract.

`ContextGuard::namespaceOwnCountExpected()` is the ordinary structural boundary
for namespace rules that require a direct declaration: a namespace with no own
declarations is ineligible. A namespace that does own declarations but lacks
`size.class-count` still reaches the own-count/data-gap judgement.

`ChannelDeclaration` owns the complete ordered population gates, and
`AnalysisContext::admit()` uses the same pure eligibility for direct, selected
and unselected execution. Source-owned inputs are lazy: the first failed gate
ends eligibility without reading the next operand. A reached invalid operand,
source, coordinate or identity is refused. Missing publication and measured zero
are separate observations; the declared predicate chooses whether missing zero
can pass a native threshold.

`PopulationIdentity` frames binary occurrence, edge and cycle components without
changing valid UTF-8 hash inputs. Selector and clause factories retain the owning
canonical identity; bounded abstention examples retain those bytes until report
publication applies the existing UTF-8 repair.

`RuleExecution` derives one context carrying a fresh `PopulationSession` per
execution and shares it across every producer. Architecture evidence therefore
keeps its existing shared-context memoization. Successful eligible native members
are counted before severity selection; the absence of a finding is not the
absence of a judgement. Ungated writers count their native entry or copy events,
while unknown whole evidence uses the declared invocation failure unit.

`AbstractRule` constructs the closed seven predicate forms and their gates for
subclasses. `judgingHigher()` and `judgingLower()` bind raw metric keys to their
declared direction. `admittedMetrics()` consumes source-owned preconditions
before acquiring the exact subject bag, then supplies that bag to the remaining
lazy operands. Callers state their native roster level explicitly when it can
differ from the subject kind. `admittedDeclarations()` streams the admitted
roster with its exact subject and bag, while `admitSubject()` and
`admitOccurrence()` preserve their distinct accounting identities.

`FindingPublication::populationSession()` creates a fresh accounting session from
the resolved channel publication for each execution. Its lifetime follows the
execution, alongside the publication and exclusion ledger.

`ChannelPublication::measure()` streams a hosted audit through the captured
selection into one private session. The session receives the captured publication
query as a callable, preserving the snapshot without importing the publication
service back into its accumulator. `JudgedPopulation` holds the completed
immutable result without importing its accumulator. `PopulationTrace` publishes
its compact summary through `JudgedPopulation::fromSummary()` once and retains
that same partition for repeat freezing.

One immutable partition belongs to a whole execution or hosted audit call.
`JudgedPopulation::channelsWithDataGaps()` checks the requested channels
across frozen partitions without rebuilding the grouped report. A population
boundary alone leaves the channel out of the result.
Repeat adoption of that partition is idempotent; independent calls add.
`PopulationTrace` retains no healthy identity or metric input roster. Abstentions
carry producer, channel, level, failed gate, reason, unit and count, with sorted
distinct canonical examples capped at five. Counts of different units must stay
separate. No abstention is a finding, suppression or severity decision.

`UnboundSuppressionAudit::auditResult()` returns `findings` and `population`
together under the captured `ChannelPublication`. It accounts each configured
value occurrence, including duplicates and values that bind successfully, and
freezes one session after the whole native audit. Unknown namespace evidence
withholds namespace values while leaving independently judged paths measurable.
Selector displays are reversibly byte-framed before internal JSON identity
encoding; a CLI source byte and its literal percent spelling stay distinct.

Every value carries its writers (`ConfiguredValueWriters`), and the last
sentence of each finding names them. A global value's writers
(`Contract\GlobalValueWriters`, carried by Reporting's
`ConfiguredFindingExclusions`) are every layer whose list wrote that spelling
plus `--suppress-path` / `--suppress-namespace` for a command-line value; a
per-rule value's are the contributors of its list, or of its own entry for
`suppress_namespace_channels`. Unknown writers (a carrier built without them)
are judged and worded without a sentence.

`ConfiguredValueJudge` asks each value, apart from where it points, whether the
project answers for it (`installedOnly()`): a value is not judged when it binds
nothing, no later layer can take it away, and every writer is a file an
installed Composer package provides. Global values and each
`suppress_namespace_channels` entry accumulate (a later layer merges a channel
key but cannot drop it, and an empty entry is refused at load); a per-rule
`suppress_paths` or `suppress_namespaces` list is replaced whole, `[]`
included, and stays judged. A value that binds is judged whoever wrote it, as
`discovery.unmatched-exclude` converts only unanswered selectors. The
population fails at the `installed-writer` gate (last on every channel,
`suppression.unmatched-rule-ledger` included), declared a boundary rather than a
data gap and worded so; `auditResult()`, `unjudgedValues()`,
`judgedChannels()`, `withheldForRemovedCode()` and
`installedConfigurationSources()` all go through the one enumeration and the
one judge. Occurrence keys do not include writers.

## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../docs/DECISIONS.md#module-boundaries).

## Stored acceptance and current verdict

`Finding::explainedRecommendation()` supplies publication text for both
standalone advice and structured cycles. `cycleExplanation()` exposes the
parts needed to group selected findings without expanding hidden paths.
Both baseline reconstructions retain the explanation object. Its contents
do not contribute to occurrence identity.

`Finding::$acceptedLevel` is stored acceptance, not a breach predicate.
`baselineVerdict` is `worsened`, `no-entry`, `not-compared` or null; `baselineReason` is a
nullable scalar reason. A comparable breach is promoted to Error; an incomparable
current group keeps its own severity and may retain acceptedLevel.

Population accounting groups observations without JSON keys or per-member
abstention objects. Weak subject identity memoization does not retain subjects
past their repository lifetime. Compact prose distinguishes missing evidence
from ordinary population boundaries. `KeyPresent::absenceBoundaries` declares
measured facts for which an absent value is defined (for example, an interface
has no DIT value); it does not suppress the typed abstention record.

Population groups publish in lexical producer, channel, level and gate order,
then reason, unit and the missing-evidence flag. Judged counts use producer,
channel, level and unit. Internal grouping-key encoding does not define either
publication order.

## Rule declaration and execution boundaries

`RulePopulationDeclarations::judgingNamespaceControl` names a judged own metric.
`Contract/Rule/NamespaceThresholds` converts the rule's comparison inputs
to `DecisionBand` for the same observation contract across controls.
`LimitWatch` keeps directive boundaries separate from the optional `ObservedLimits`
for one namespace. The latter records positive admission, the first failure,
the effective band and the typed comparison. `NamespaceDecisions` joins those
facts to exact measurements and resolved options. Ce and CBO record the band
before admission; an effective override replaces that observation. Only an
unvisited subject needs selection from resolved options. Disabled and filtered
cells keep their causes; `DecisionBand::$outside` excludes a remaining cell
before any population failure or comparison. A selected admission without
a comparison is an execution error, even when collection was incomplete.
`RuleEnablement::selectionFor` describes the publication
cell even when its producer never runs. `RuleExecutionResult::decisions`
holds immutable `NamespaceDecision` rows for that execution; merging results
drops these rows because their comparison belongs to one measured population.

`Contract/Population/DeclaresPopulationGates` supplies the same protected gate
constructor to rule declarations and namespace limit audits.
`Rule/RulePopulationDeclarations` supplies the protected eligibility-declaration
vocabulary used by executable rules through `Rule/AbstractRule`.
`Rule/RulePopulationAdmission` supplies the protected runtime methods that
submit lazy inputs to `AnalysisContext::admit()`. Both traits are stateless.
`AbstractRule` retains the population channel, option validation and finding
construction. Cross-owner metadata
readers continue to depend only on `RuleDefinitionInterface`.

`Contract/Rule/OptionLanguage/ThresholdPair` owns resolved numeric-band values,
typed integer reads and severity comparison. `IntegerThresholdOptionsTrait`
shares integer-band construction; `MaximumThresholdOptionsTrait` adapts the
class-maximum field spelling without copying parsing. `ThresholdOptionQueries` shares band queries,
`EnablementOptionsTrait` shares the resolved enabled-only value, and
`HierarchicalOptionsQueries` queries exact declared level slots. Metric-owned
Options retain their constructor defaults, field names and key/shape declarations.

`ThresholdAwareOptionsInterface::boundaries()` names every boundary an override
moves, each as a `ThresholdBoundary` with its axis and worse direction. A caller
of `RuleExecutionInterface::execute()` that needs the limits actually applied
passes a fresh `LimitWatch` over the producers and subjects it asks about.
`PopulationSession` holds it for that execution, `AbstractRule::getEffectiveOptions()`
and the computed-metric rule report to it through `AnalysisContext::limitWatch()`,
and `AnalysisContext::admit()` reports refusals before the publication check. A
rule may read its options before its gate, so a refused subject has no limit
whatever the order. Call `limitWatch()` with `?->`: an ordinary run then collects
no boundaries.
