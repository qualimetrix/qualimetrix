# Run

## Subject and boundary

`Analysis\\Run` owns the execution of one analysis: file discovery, parallel
collection, phase ordering, run coverage, and run-level results. It is a
navigation leaf, not a home for evidence, policy, or reporting state.

The only generic phase extension point is
`Contract\\FileSetInspectionParticipantInterface`. It is intentionally narrow:
Run supplies the eligible `list<SplFileInfo>`, resets the participant before a
run, and invokes it only when its producer rule is selected and its own options
have not switched it off. It neither reads nor stores a capability result.
`FileSetInspectionComposite` orders registered participants deterministically
and emits the generic
`file-set-inspection.<participant-id>` profiling span.

## Structure

```text
Run/
├── Contract/
│   ├── ArchitectureJudgement/  # ArchitectureJudgementInterface and JudgedArchitecture: layer policy over a hypothetical project
│   ├── Collection/             # collection inputs and wire-safe outputs
│   │   ├── CollectionMode.php  # full measurement or declaration evidence
│   │   ├── SourceRequest.php   # per-file version and observation slot
│   │   ├── SourceOutcome.php   # SourceSlot, failure kind and optional SourceProof
│   │   └── SourceVersionInterface.php
│   ├── Configuration/          # mandatory RunConfiguration, captured universe, current measurement and reasons
│   ├── Coverage/               # terminal file coverage, failures and incomplete-run refusal
│   ├── Discovery/              # ProjectFiles and opt-in ProjectTree metadata contracts
│   ├── DirectiveAudit/         # directive-audit entry point and report
│   ├── Movement/               # MovementRequest, MovementOutcome, SourceChange, SourceSide, BaseSourceInterface, ComparisonInstallInterface
│   ├── Observation/            # observed analysis, declaration attempts, transfer, roster and measurement records
│   ├── Pipeline/               # main analysis entry point and measured/final results
│   └── FileSetInspectionParticipantInterface.php
├── ArchitectureJudgement/      # graph, policy preparation and policy-test rules without discovery or collection
├── Collection/                 # per-file processing, DeclarationTraversal, MatchedSourceVersion and private SourceReader;
│                               # SequentialProcessor resolves requests for both strategies;
│                               # CollectionPhaseFold and CollectionObservation validate results
├── Source/                     # SourceStat, SourceStream, GeneratedHeader and RequiredHeaders
├── Configuration/              # run resolution, PathsSection, PathsNormalizer,
│                               # ProjectScopePaths, ProjectScopeDefaults, UniverseAdmission,
│                               # ManifestScopeEvidence for captured Composer interpretation,
│                               # InstalledConfigurationSources for which file sources
│                               # Composer installed, and one project scope measurement
├── Discovery/                  # ProjectFiles, one walk/inspector and metadata queries
│   ├── Observation/            # opt-in walk, deduplication and filter evidence
│   └── Selection/              # CandidateAddress, CandidateSelection, RootCapture, RootAddresses, FileAliases, SelectionRoots and SelectedSources
├── ExcludeBinding/             # per-walk selector facts and audit publication
│   └── ExcludeAuditResult.php  # findings, population and its exact publication
├── FileSetInspection/          # rule-selected composite
│   ├── FileSetSourceRecheck.php
├── Measurement/                # repository creation and completed graph measurement
│   ├── CollectionDemand.php
│   ├── CollectionDemandResolver.php
│   ├── RunMeasurement.php
│   └── CompletedMeasurements.php
├── Observation/
│   ├── Admission/              # ObservationBudget, one allowance per independent pass
│   ├── Measurement/            # effective definitions, subject order and numeric values
│   ├── CurrentSelection.php    # fresh discovery, CurrentSources, CurrentSourceDigest and CurrentCoverage
│   ├── RootCheck.php           # required directory routes, header classification and selected inputs
│   ├── SelectionScope.php      # discovery admission and handoff recheck
│   ├── ObservedPreparation.php # invocation-local policy and declaration ownership
│   └── Roster/                 # selection, coverage and declaration reconciliation
├── Preparation/                # discovery, collection retries and the shared measured rule context
│   ├── CollectionAttempts.php
│   ├── CollectionEvidence.php
│   ├── CollectionRequests.php  # independent snapshot and live demands, discard on retry
│   ├── AssignmentVerification.php  # accepted supporting inputs and final source checks
│   ├── CollectionResult.php
│   ├── DiscoveryResult.php
│   ├── PreparedObservations.php
│   ├── PreparedSelection.php
│   ├── CollectionTerminals.php
│   ├── RootReconciliation.php  # live inventory versus terminal coverage
│   ├── SelectionReconciliation.php
│   ├── RunPreparation.php
│   └── PreparedRun.php
├── Pipeline/                   # report and audit entry points over one prepared run
│   ├── AnalysisPipeline.php
│   ├── RunTransfer.php         # synchronous single-use access to the accepted preparation
│   └── RunPublication.php      # common late findings, logging and result assembly
├── InlineDirectiveRun.php     # authored Inline preparation, usage and ordered verdicts
└── RuleProducerPreparation.php # capability-specific producer gating and reset
```

`PathsSection` declares `paths` to the document engine and shares its value
reader with `RunConfigurationResolver`. Each
writing layer must supply a non-empty list of non-empty strings, including a
layer overridden by CLI paths. Existence and canonical input boundaries depend on the final run and are judged
after merging. Authored exclusions are measured during discovery, including when
they remove a written root.
`Contract\Configuration\PathsAuthorship` distinguishes authored paths from
Composer-inferred defaults. Console input validation consumes that observation
so a missing inferred target names its Composer source; no path provenance is
reconstructed from the selected file spelling.

`AnalysisResult::fromRun()` composes Run's `MeasuredRunResult`, Inline's
`DirectiveObservations`, nullable rule execution, a separate late-published
list, ComputedMetrics' immutable absence summary and the hosted
`JudgedPopulation`. Summary merge combines
reason counts, exact missing keys and deterministic exact samples capped at three,
without adding another repository or coverage carrier. Measurements contain
repository, coverage, namespace tree, final project scope and duration. `findings()` reads canonical execution publication and late
findings; private counts preserve each original run's publication order through
merge, including null execution. The old upper fields and count aliases are
removed.

`RunPathSelection::compareProject()` compares normalized root sets, dev and
generated policies and exclusion sets against `ResolvedDocument::projectPolicy()`.
Resolve inferred roots under each side's own dev policy. Explicit paths can
reproduce inferred or authored roots. Adding roots while keeping every project
root and the same exclusion and generated filters can still prove absence.
Changing the source set or dev policy skips project measurement. Later Git
narrowing cannot restore a missing proof. For required roots, a stable omission
remains an error when the invocation only adds inputs: all original paths
remain selected, exclusions are identical and neither dev nor generated
files were newly filtered out. This does not certify the changed project scope.
Discovery adds evidence from the existing walk: a configured directory outside
Composer can contribute dependencies even if omitting it leaves Composer covered.
The comparison travels separately from the published Composer scope state.
It requires a PSR-4 directory in the selected production or development
roots. A failed resolution withholds proof unless the OS confirms absence
(`ENOENT`); without POSIX access checks or under `open_basedir` an unresolved
target stays unknown. `DeclaredRoots` checks physical directories against
actual run and outside visits, and PHP files against the published candidates
and confirmed aliases before generated filtering. A selected prefix alone
cannot prove traversal. For alternate ASCII case in the last directory name,
`DirectoryCaseCoverage` requires the same parent, an admitted run visit and
matching device and inode before and after the walk. It never credits a file,
an outside probe or a project-only selector search. Authored removals go through the namespace survey;
generated candidates count as reached but can still hide declarations or
dependencies. Measure before `withoutReplay()` releases the candidate index.

Private `ManifestScopeEvidence` interprets the already captured Composer facts
and autoload-development policy. `ProjectScopeCoverage` retains the one reader,
path IO and universe construction; defaults retain their refusal contract.

`InstalledConfigurationSources::of()` classifies, once per resolution, which file
sources of the configuration document (`ResolvedDocument::origins()`) lie in the
Composer install directory (`config.vendor-dir`, default `vendor`) and returns
their `describe()` words; the list rides `ProjectScopeMeasurement` (across
`narrowTo()` and `withDiscoveredFiles()`) and reaches `ProjectScopeJudgement`.
Only positive evidence counts: the manifest was read with no issue at or under
`config` (the decoder's `vendor` fallback after a refused field is not
evidence), the install directory is an existing directory that is neither the
project root nor an ancestor of it, and the origin's file locator leads, through
the links above the install directory but not through any below it, to a
regular file the document was read under that very name — or under a preset
name, the lowest band, which names a file given both as a preset and otherwise
or under two preset spellings. Any other source (command line, built-in preset,
project file) is not installed, and an empty list means every value is judged.
`ConfiguredValueWriters::writtenOnlyBy()` answers true only when every writer is
in the list.
`ProjectScopeMeasurement` then turns an `Unmatched` or `CoveredBySameSource`
exclude selector whose writers are all installed into `InstalledWriter`
(after the open-door downgrade to `NotJudged`; `Unjudgeable`, `Removed` and
`CoveredByOtherSource` are facts of the project's tree and stay) and adds one
`installed-configuration` reason per installed file.

Private `RunPathSelection` chooses authored or inferred paths from the captured
document without rereading Composer. `WalkedEntrySelection` owns admission and
recursive metadata descent; `WalkedEntryOutcome` accumulates passed facts with
no IO. `RemovedRunPhpEvidence` descends every actual removed run entry once and
returns the selector evidence; the namespaces of the PHP files it meets go to the
walk's `RemovedNamespaceSurvey` (ledger and verdicts carry none). Files up to
64 KiB are tokenized by `RemovedNamespaceScan`; larger ones are read as text in
64 KiB chunks by `RemovedNamespaceText`, counting every `namespace` word followed
by a name or `{` (a superset, so it errs toward withholding). The survey is bounded
by 2,000 reads, 8 MiB and 20,000 inspected entries per walk; when a limit is
spent, something is unreadable (a directory link or non-regular `.php` entry inside
a removed directory, an excluded file link, an unlistable child) the namespaces are
unknown and the descent returns to stopping at the first PHP file. The survey runs
only when `RunConfiguration::$hasLiteralNamespaceSuppression` is true (computed by
`RunConfigurationResolver`: a literal global `suppress_namespaces` value or any rule
option other than `suppress_paths`, including a selector key with a complete
namespace limit); otherwise it stays known-empty until a PHP file
is removed, then unknown (entries without PHP do not close it), and discovery keeps
its metadata-only cost. `check` adds its `--suppress-namespace` values through
`RunConfiguration::withNamespaceSuppressionValues()`, so a literal CLI value funds
the survey too. Removed run
entries outside the measured universe are surveyed for namespaces only. The
generated-file policy adds the namespaces of `@generated` files (a full read; the
generated filter itself reads a header only). The result is one
`RemovedCodeNamespaces` in the scope facts (`null` = unknown), carried to
`ProjectScopeJudgement`. This reads removed source beyond the generated-file
header; see
[DECISIONS.md](DECISIONS.md).
These types share the same inspector and ledger, without another classifier or walk.

`Movement/MovementComparison` owns the install window. It retains the raw
collection for an active Git comparison only. A trait retry closes the install
window and resets the prepared policy before collecting survivors. An exception
during analysis also resets the policy. Incomplete file inspection prevents
comparison. `SourceAdmission`
checks final versions independently of line compatibility, with `SourceFailures`
collecting reason counts and up to five sample paths. `PreviousSources`
traverses a verified batch with a private parser and visitor. `PreviousGraph`
replaces changed facts before canonicalization and returns a `PreviousGraphResult`
that distinguishes a proved empty delta from unavailable evidence.
The window closes before rule execution. The measured outcome keeps the
request identity for projection and cannot be merged with another run.

## Phase order

```text
Discovery -> Collection -> DependencyModel build -> Architecture policy ->
Measurement aggregation -> ComputedMetrics evaluation -> CircularDependency
preparation -> FileSet inspection -> Rule execution -> result projection
```

`RunConfiguration` carries mandatory scope measurement, explicit generated and
autoload-development policies, and the invocation's captured `ProjectScopeUniverse`.
Composer facts, authored paths, source reasons and accepted aliases are captured
once. Pure `narrowTo()` retains that evidence without another manifest or IO read.
After discovery, the final measurement captures one Finding-owned
`ValueScopeJudgement` from the original production and development PSR-4 map,
its final paths and its `ProjectScopeJudgement`. Repeated readers of the result
receive that same value; development roots locate values even when excluded
from the coverage denominator.

`ProjectFilesInterface::discover(RunConfiguration)` returns `DiscoveredProjectFiles`.
`select(RunConfiguration)` returns the files the same walk selects — eligible or
generated — before the generated-file filter reads any of them; a command asks
it to refuse writing over a source file.

Inside Run, `ObservedProjectFilesInterface::discoverBounded()` returns an
`ObservedSelection` pairing those live files with `SelectionEvidence` from
the same invocation, or just the ordinary `DiscoveredProjectFiles` if the
journal fills. `discoverObserved()` remains the unbounded entry point for
direct probes without an `ObservationRequest`. `SelectionCapture` records walk names before the keys
are discarded, both deduplication decisions for each `SelectedCandidate`
and the generated filter outcome. `SelectionChecks` checks physical routes
after filtering. Retain only the evidence after consuming the live files:
the pair still owns movement replay. Its paths and samples are private.
Bounded observation declines both scope reconstructions under `open_basedir`.
The initial refusal selects ordinary discovery once; a later refusal drops
the proof. A failed physical recheck cannot establish that a path is not a link.
A null `problem` means these observations agree; parser bytes, configuration
and later filesystem changes require separate checks.

`DeclarationSites` charges each declaration, dependency source and measured
site before constructing its canonical key. The allowance includes both
escaping passes, namespace prefix, qualified name, class key, declaration
and ranked declaration. `MetricSubject` already stores its canonical string.

One `ProjectWalk` and `EntryInspector` own entry inspection and listing. Eligible
files, generated exclusions, named authored exclusions, skips, scope facts and
selector facts travel together. Binding happens before pruning for all matching
selectors, including overlapping selectors and named files. Private per-walk
`ExcludeSelectorLedger` stores passed facts; it performs no filesystem IO and is
not a DI service. The old discovery factory, list/side-channel ports, separate
prune/probe walks and `DiscoveredAnalysisFiles` are retired.

PHP candidates are regular files with the case-sensitive `.php` extension.
Walked directory links are not followed; walked file links and non-regular PHP
entries are failures. A named directory alias is accepted when its canonical
target is inside the captured root. A named file link keeps its lexical basename
when its canonical parent is internal, including a link to an outside file.
An external spelling canonically targeting an internal directory is valid;
a directory alias targeting outside is refused with its input provenance.
Unresolved internal paths retain the existing missing-input refusal. Publication
canonicalizes the parent and preserves the final name via `PathFactory::published()`;
outside or unresolvable parents have no best-effort fallback.

The pipeline combines captured universe and final selection once. Its final
`ProjectScopeMeasurement` contains Finding's `ProjectScopeJudgement`; the same
judgement reaches `AnalysisContext`, threshold counterfactual contexts and
`AnalysisResult`. `PreparedRun` retains context without a duplicate scope field. It carries the
suppressions and threshold overrides separately. After graph construction and
architecture preparation, the attempt releases its local `CollectionPhaseOutput`
before completing measurement. Movement retains that output until comparison
finishes or the attempt is discarded. Ordinary graph builds retain the graph's
own projections; observed builds also keep the original ordered dependency and
declaration lists for the lifetime of the input evidence.
Console publishes final measurement rather than the pre-discovery target state.
`RunPreparation` builds Finding's `SubjectCoverageFacts` after execution.
Run queries `JudgedPopulation` for gaps on `ArchitectureChannels::GRAPH_GAP_CHANNELS`.
A gap in group cycles, forbidden reach or unreached declarations prevents
absence proofs for that channel across files and views. A missing edge can
complete a distant cycle or connect a root to an apparently isolated class.
Ordinary population exclusions leave that proof available.
Inline judges misses against these facts in both audit sweeps. During normal
analysis it also returns every affected directive site file, even beyond the
population example limit. `InlineDirectiveRun` adds those file exceptions for
`annotation.unused-directive` to the final `MeasuredRunResult`. Merging runs
unions both kinds of gaps and rebuilds the file index from combined coverage
and the selected judgement. Neither gap changes terminal file coverage.
`AnalysisPipelineTest`, `DirectiveUsageTest` and `AnalysisResultTest` cover
the transport, site reach and merge respectively.
An omitted empty directory need not narrow final paths: observed missing PHP does.
Git reporting changes publication while preserving analysis paths and universe.

`SelectionRoots` replays the named roots and exclusions for regular files
that may no longer exist. It consults the walk's selector ledger without
recording a match. `RootAddresses` rechecks every named route before comparison,
including the parent of a named file link. Several routes can publish one link
name; they must agree on its target. `FileAliases` confirms each published link
before target deduplication. A named link makes admission unknown for its name;
only selected links also protect their targets.

`DiscoveredProjectFiles::$candidates` holds the count after target deduplication
and before generated-file filtering. Its nullable `sources` holds `SelectedSources`
with confirmed roots and the published inputs at that point. Missing evidence
disables replay while preserving the count. An empty map with confirmed roots
is a valid observation. `DiscoveryResult` keeps discovery facts and the eligible
path multiset used to check terminal coverage after filtering. Only a known
nonempty Git delta retains selection evidence through collection. Other runs
use `withoutReplay()` to release the candidate index. An empty
delta skips the install mask; a nonempty one protects eligible files, generated
exclusions and both changed PHP paths within the project.

The judgement asks two questions. `judgesNamespaceClaims()` withholds declaration
absence when paths omit observed PHP, an authored removed run entry hides PHP
(or its metadata cannot be checked), generated PHP is removed, or the denominator
is unknown. `judgesExcludeSelectors()` uses path completeness and universe certainty
separately, without Exclude/Generated doors as inputs. Settled `Removed` selectors
survive a withheld answer.
Two narrower questions, `judgesExactNamespace()` and `judgesNamespaceSubtree()`,
serve literal (`exact`/`subtree`) namespace suppressions and limits: when the sole
doors are `Exclude` with PHP evidence and `Generated`, they withhold just the values
the removed code's declared namespaces (and their ancestors) could bind, and they
consult those namespaces even when no door is open (removal outside the measured
universe). Every other door, an unknown `RemovedCodeNamespaces` and `regex` values
withhold as under the first question.

`NamespaceRootCoverage` checks both PSR-4 maps against the physical directories
visited in the run. A compatible directory needs a recorded visit or confirmed
absence. An unselected dev root can withhold an answer for its prefix without
changing project measurement. `ProjectScopeMeasurement::withDiscoveredFiles`
freezes each distinct namespace head requested by published audits. `ScopeAdmission`
charges one entry and the bytes of the head and answer. The judgement stays
with the live roster and replay; no new snapshot field is needed.

Path coverage compares PHP files: a complete explicit roster can cover a known
universe. An observed outside-selection regular `.php` is a missing file even
when an authored exclusion matches it. An excluded outside-selection directory
has unseen descendants: a named `IncompleteUniverse` cause withholds both
questions without listing it. An asset or non-regular entry is not inferred
missing PHP. An `autoload` target outside the project root cannot be selected, so
regular PHP seen there narrows every run, the one over the project root included.
It closes the first question and the claims that need the whole selected universe,
such as a stale namespace entry of the baseline or an unused directive. The second
question stays open: an `exclude` or a suppressed path names project
paths, so such code cannot hide its match. The walk counts those
files in `BeyondRoot`, since they have no project-relative path.
Removed-entry and generated-PHP counts keep their different units.

Nine declaration-absence channels ask the first question:
`architecture.empty-template`, `architecture.unmatched-exclude`,
`architecture.unreachable-layer`, `architecture.unmatched-type`,
`cohesion.unmatched-exclude-method`,
`coupling.unmatched-framework-namespace`, `coupling.unmatched-cbo-limit`,
`coupling.unmatched-ce-limit` and `suppression.unmatched-namespace`.
The two limit audits report individual unjudged selectors and name the
channel as unjudged only when all its configured selectors were withheld.
`discovery.unmatched-exclude`, `suppression.unmatched-path` and
`suppression.unmatched-rule-ledger` use selector/path completeness; rule-ledger
namespace values also ask the first question. Finding owns this vocabulary.

`ProjectTreeQueryInterface` exposes opt-in `snapshot(ProjectScopeUniverse)` and
`hasFile(AbsolutePath, RelativePath)` and `hasDirectory(AbsolutePath)` metadata
queries, with `Present`, `Absent`
and `Unknown`. The snapshot sorts distinct regular PHP paths under captured
autoload targets, retains inaccessible metadata, applies the built-in floor,
and ignores authored exclusions and generated policy. It opens no source and
follows no walked directory links. Unknown targets do not become a known empty
universe. Ordinary analysis requests no additional snapshot. Baseline metadata
consumers can request it explicitly; lifecycle integration is separate. It costs
O(entries) time and O(PHP files) memory, with no cap or persistent index.
Directory queries establish positive root presence, including inspectable named
directory links; an unlistable directory remains `Unknown`.

Collection is the only parallel phase. Private `SourceReader` supplies one snapshot
to parsing, LOC and Inline extraction. Read refusal yields `unreadable-file` before
parser invocation. `CompositeCollector` resets before snapshot handoff and AST
traversal; only LOC implements Measurement's narrow
`SourceMeasuringCollectorInterface`. Run owns the read and byte snapshot. Generated-header
inspection and Duplication retain separate reads, so this is not an all-source
read-once promise.

`collect(shouldObserveSources: true)` creates a private `CollectionObservation`
for one attempt. Each `SourceSlot` carries a per-call correlation value, the
original ordinal, lexical and published names, and a nullable `SourceBinding`.
`SequentialProcessor` resolves a `SourceRequest` by original name for the slot
and published path for the Git version. Parallel sends only that request per
task. After successful registration the coordinator checks the list order,
returned slots by value, failure kinds and proof consistency. Duplicate input
names, missing, foreign or reordered slots invalidate the roster
(`CollectionPhaseOutput::$observations` is null, as when disabled). A
verified empty roster is an empty list. `SourceOutcome` retains only the slot,
failure kind and optional `SourceProof`, without measurement payloads or errors.
`requestedObservations` independently publishes verified outcomes for the
original input names in `requestedSources`, even when the full roster is
disabled or rejected. A missing reply leaves the input unknown. A reply
without a proof cannot establish the bytes processed. Both requests share
one slot and read per file. Ordinary failure lists omit this evidence.
Relative filenames are resolved
against the project root in both strategies and during fallback.

Proof requires a complete regular-file read, matching length and stable
descriptor and path samples from slot creation through reading. Full PHP
realpath cache invalidation is process-wide and can reveal changes to later
lookups. These samples do not establish atomicity or cover earlier discovery.
Success and parse failure can retain SHA-256, byte length and generated-header
classification. An unreadable or processing failure keeps its slot without
proof. Missing proof does not discard other files or authorize reuse. No
snapshot is written by collection.

**Live required roots.**

Published root checks and selected direction checks share `RootCheck`.
`RootSurvey` lists the union and its ancestors before discovery and again
after inspection. `HeaderObservationInterface` lets discovery install
`RequiredHeaders` on the existing classification read. The built-in
filter implements the private `Source\Header\HeaderClassifierInterface`
to classify the sampled bytes. Other filters without this capability
keep their own result, including read refusal, without header proof or
a second read. For an additional winner under Exclude, a custom filter
without this capability ends assignment observation at its first answer.
Only a null answer reports an unreadable or unclassified header. Required
parser requests remain independent. For both generated
policies, `CandidateObserverInterface` captures each winning name and original input
before classification. Match the pair again at delivery. A redirected
directory alias cannot turn a selected source into an omission. Authored
exclusions never enter this candidate list. `CollectionRequests`
keeps the accepted binding and sparse replies; rejecting a trait attempt
releases both before recollection. Snapshot admission and Git version
matches do not determine live evidence.

`RootComparison` joins directory identities and gaps. `RootReconciliation`
checks terminal paths inside the requested trees, including paths observed
only between surveys. A missing parent makes absence uncertain from the
first unconfirmed component. A stable regular file blocking a directory
route proves the directory missing. Compare its identity across surveys;
only files inside an actual required subtree participate in placement.
`CollectionTerminals` compares parser proof
with the discovery binding. `CurrentSourceDigest` checks the regular file
again immediately before opening it and streams the final digest. Each
verified analyzed file costs one additional full read and, where generated
filtering applies, a bounded header recheck. Generated exclusions need only
the header recheck. An entry can still change between the last metadata
check and open; a FIFO substituted in that interval could block. The
observations cannot establish atomic filesystem isolation.

Reuse the first inventory's routes when selecting candidates. Each survey,
the required candidate/request index, the required header index and the
final comparison each have an independent allowance of 100,000 entries
and 16,777,216 path bytes. A required file can consume one entry in each
index. Count both path components plus a separator per admission. Surveys
include route prefixes and all names in the directories they list.

`InventoryMemory` reserves 2,048 bytes plus four times the charged path
length per entry and leaves 16 MiB of process headroom. The candidate
and header indexes share this storage allowance. Reserve before retaining
names, including those in an unsorted listing. A failed listing
withholds the whole directory. A failed comparison reservation sets
`RequiredRootEvidence::$incomplete` and stops further reads. Verified files
remain available. Missing rows cannot prove absence. A gap at `.` still
withholds all paths when the project directory itself is uncertain.

**Assignment inputs.** A published placement or direction check calls
`RootCheck::observeAssignments()`. A duplicate spelling, ancestor or template
witness can live in another selected project file. `CandidatePasses` captures
walk names and both selection decisions, including discarded routes. It
samples metadata without flushing the realpath cache during arbitration.
After selection it confirms regular identities and published names, then
rechecks them at delivery and finalization. A discarded route needs no
content read. This pass adds no discovery targets or directory walks.

For direction checks, `DirectionCoverage` matches both captured Composer
sections against actual visits before discovery folds outside probes into
the selection. `DirectionSources` retains individually verified winners
when another file fails verification. Pass this evidence with `RootCheck`
to the accepted graph only. An unvisited development directory prevents
proving absence; discovery never widens the requested scope to inspect it.
`ClassmapOmissions` records pruned directories and uninspected Composer
source extensions against their physical parents, including PSR directories
used by optimized loaders. Without an applicable PSR-4 directory the project
scope lacks the namespace map needed for absence. Keep the specific reason
in the direction evidence even when discovery reports covered paths.

`AssignmentInputs` admits the extra winners, generated header observations
and requests for each attempt. `AssignmentVerification` consumes only the
accepted replies and reuses the required file verdicts for overlapping
inputs. A failed supporting observation sets `supportProblem`; it cannot
create a directory obligation or erase a verified required file. The
stale-only path skips this additional demand.

`AssignmentBudget` gives each supporting pass 100,000 entries and
16,777,216 path bytes: walk names, regular targets, publication, retained
routes, delivery confirmation and final confirmation (including required
files), then additional samples, headers, eligible input index and parser
requests. Repeated calls spend the same pass allowance. All attempts scan
only the extra eligible index and share one request allowance, including
paths rejected before a slot is issued.

Count both strings plus one separator. For supporting work only, omit the
literal canonical project directory prefix through its trailing slash on
absolute paths. Keep full strings for identity and the shared `InventoryMemory`
reservation. Confirmations check headroom without reserving more storage.
The first failure releases supporting rows and header evidence, withholds
any partial request set and remains visible in `supportProblem`. A missing
winner is attributed to header classification only when the filter actually
returned null for that input under Exclude.

Final required and supporting content reads each have a separate
268,435,456-byte (256 MiB) cumulative budget.
Charge the accepted header or parser length plus one EOF probe before
opening. A header read consumes at most 2 KiB plus that probe. Refusals
identify the stage and the exhausted entry, path byte, cumulative reread
or memory limit. These limits are fixed. Inputs
outside ordinary selection and installed dependency sources are not
re-enumerated or verified by this operation.

`RunConfiguration::withSourceVersions()` binds optional serializable expectations
to published paths. Full and declaration collection check the parser input on
success, including cache hits. With no expectation or observation the processor skips both
the digest and the line scan. A mismatch leaves collection successful.
`CollectionPhaseOutput::$versionMatches` and `CollectionResult::$sourceOutcomes['matches']`
retain the matched keys, generated header classification and line compatibility
from the final attempt only. `GeneratedHeader::matches()` applies the
same 2 KiB predicate as discovery to the collected bytes.

`FileSetSourceRecheck` starts with matches whose line breaks are LF or CRLF.
Bare CR can move PHP positions relative to LF-based patches. FileSet participants
receive only a callback for the published path and bytes. Run revokes a match
when an independent read supplies different bytes or fails. The
collection observations remain intact. `MeasuredRunResult::$matchedVersions`
contains only surviving path-to-key pairs. The measured result rejects matches
outside final analyzed coverage; merging independent runs clears the map.

`FileProcessingResult` holds the path and
exactly one terminal state: a `SuccessfulFileProcessing` payload, or a failure
kind plus error. The success payload carries the file metric bag, callable,
class, and namespace measurements, dependencies, suppressions, threshold
overrides, and threshold diagnostics. The same value graph crosses native PHP
worker serialization; services and capability-owned state never cross
it. DependencyModel receives
collected dependency occurrences through its public builder contract.
Measurement owns repository creation and aggregation. ComputedMetrics owns
formula definitions and evaluation. Run invokes its declared evaluation contract
and owns no mutable ComputedMetrics state; the normal result transports the
capability-owned immutable absence summary beside `MeasuredRunResult`.

Analysis and phase durations use monotonic `hrtime` readings, converted from
nanoseconds to seconds. Adjusting the system date cannot make a measured run's
duration negative.

## Contracts and consumers

- `Contract\Observation\DeclarationAttemptsInterface` correlates external
  declarations with collection attempts. Infrastructure Composer implements
  this protocol on a single-use controller. `RunPreparation::prepareObserved`
  accepts a fresh `Observation\ObservedPreparation` wrapping the controller
  and a positive class iteration cap, rejects source versions and takes no
  Movement request. A declined start returns null before discovery. Ownership
  errors propagate. Callers must also exclude Git requests with no versions.
  Before activation, the coordinator must verify that the controller comes
  from the same reader used by both graph spelling and Architecture. An empty
  journal cannot establish this. Test a mismatched reader in compiled DI.
  A recoverable trait failure rotates the interval before the next collection.
  Any exception after a successful start aborts observation. On success the
  caller must finish or abort after the final reference reads. A retry prevents
  current reuse even when the last interval is consistent.
- `AnalysisPipelineInterface::analyze(RunConfiguration, MetricRequirement $requirement = MetricRequirement::Required)`
  collects full metrics by default. Implementations and wrappers must accept
  and forward the optional argument. Passing `MetricRequirement::Optional` lets Run decide whether
  declaration evidence suffices. Directive audit always collects full metrics.
- `DirectiveAuditInterface` publishes the directive audit separately from the
  main analysis contract. Observed analysis supplies evidence for snapshot
  capture through the same pipeline.
- `AnalysisCoverage`, its failure vocabulary and
  `IncompleteAnalysisException` form the shared terminal-state contract read by
  discovery, analysis and reporting.
- `ProjectFilesInterface`, `CollectionOrchestratorInterface`, and
  `FileProcessorInterface` describe Run-owned mechanics.
  `CollectionMode` travels with the project root on every attempt. Declaration
  collection keeps callable bindings local to source-control extraction and
  verifies both owners' completion records and the exact class roster before
  registering a successful result. It skips derived numeric metrics.
- `ExecutionStrategyInterface` runs the selected file processor. The strategy
  selector chooses sequential or parallel execution; the parallel adapter
  checks process capability and probes worker startup during execution.
- `SuccessfulFileProcessing` is the public worker payload used by
  Infrastructure Parallel. `FileProcessingResult` accepts exactly one complete
  success or failure terminal state and delegates successful getters to it.
- `FileSetInspectionParticipantInterface` is implemented by a capability and
  registered by Infrastructure DI. It is not a generic lifecycle, graph, or
  metric-derivation participant port.
- `DependencyTraversalParticipantInterface` belongs to DependencyModel, not
  Run: it promises extraction to its named consumers.
- `LayerPolicyPreparationInterface` and
`CircularDependencyPreparationInterface` are capability-specific
  contracts, not a generic lifecycle or graph-participant registry.
- `RuleProducerPreparation` selects the Architecture return-path channels to
  check for data gaps in the judged population. `RunPreparation` applies those
  gaps to subject coverage after execution. `RuleProducerPreparation` also
  coordinates final producer enablement, reset and
  profiling with file-set inspection while `AnalysisPipeline` retains the
  complete phase order. It stores no capability result. Its Architecture input
  implements `LayerPolicyPreparationInterface` on the same instance that owns
  the prepared views. The pipeline asks the warning query against the captured
  publication only when `ChannelPublication` publishes
  `architecture.layer-declaration` / `architecture.unmatched-type` / `project`,
  then logs a returned warning after execution. The rule and preparation perform
  no logging, and the execution result gains no warning transport state.
- `InlineDirectiveRun` prepares authored Inline state and asks its two
  post-execution questions through `InlineDirectivePolicyInterface` and
  `ThresholdDirectiveAuditInterface`. It retains the same policy and audit
  instances and sorts their combined verdicts by file, line, form and target.
  The pipeline calls it directly, without a generic phase port.

## `discovery.unmatched-exclude`

The shared walk records binding facts independently of Finding configuration.
Run groups effective authored selectors by canonical display and obtains all
origins from `ResolvedWriteHistoryInterface::writes()`: surviving contributors
alone lose later equal writes. Origin kind/name is retained without promising
list-member positions. All matches bind before pruning.

Settled selectors are `Removed`, including outside-selection binding. Unsettled
selectors retain named inaccessible evidence as `Unjudgeable`; withheld path or
universe completeness yields `NotJudged`. Otherwise verdicts distinguish
`Unmatched`, `CoveredBySameSource` and `CoveredByOtherSource`. Hiders are removed
physical directories, including accepted named directory aliases, never walked
links or individual files. Regex may match in any hidden directory; exact/subtree
uses literal containment. A hider is other-source when one of its origins is absent
from the query's source set. Intersections are valid; any other-source hider wins.

The Finding-owned factory accepts measured facts and sources with a closed
constructor, deriving outcomes instead of trusting a caller's free outcome.
It requires nonempty distinct origin lists and rejects duplicates; it does not
repair an invalid source roster.
PHP evidence belongs only to real entries removed from this run. The walker can
search their metadata until the first regular `.php`, continuing to another
removed run entry if the first contains none. It never searches an excluded
outside-selection directory. Its source is read only for the namespace
statements of removed code (see above), never for analysis. Regular PHP or
unavailable search metadata from an actual removed run entry holds declaration
absence closed, with selector/evidence in its Exclude reason; selector
completeness remains independent.

`UnmatchedExcludeAudit` materializes eligible verdicts at the pipeline seam under
final producer selection. Same-source warnings describe what lies outside the hider's
removal without claiming absolute staleness. Other-source skipped values retain
`channel`, `option` and `pattern`; a linked Exclude scope reason names the query,
chosen hider, only its foreign origins and a rerun without that exclusion.
Both
findings end with the sources that wrote the selector. An `InstalledWriter` verdict
produces no finding; its population input fails the second gate,
`installed-writer`, declared a boundary and not a data gap. Occurrence kinds and
producer identity remain unchanged.

## Graph evidence for snapshots

Creation and refresh use the observed analysis pipeline with the configured
universe, generated-file policy, exclusions and final Finding configuration.
The accepted attempt supplies declarations, dependency occurrences, coverage
and assignment evidence. Snapshot uses these facts for queries and export.
A fixed read needs no Run discovery or collection. Current reuse checks
[roster freshness](#current-source-evidence) before any new collection.

The analysis pipeline combines construction-time `MixedSpelling` evidence
with Measurement's logical-class and namespace evidence, deduplicates identities
by their folded name and emits one warning per identity. The graph builder and
metric repository only return typed facts.

Full directive reproducibility executes the producer set before and after its
sweep; narrow reference and counterfactual runs add no declaration execution.

## Measurement evidence

`Contract/Observation/Measurement/MeasurementRecords` borrows the final result synchronously.
Supply the aggregation catalog and resolved formulas of that invocation.
Keep the original result live through delivery. `measures()` checks the weak
references to the final result and its measurement against the exact project
scope. Release the projection and its iterators before sealing the capture.
`mode()` follows the measured reason even for an optional request.
`DEPTH`, `UNRESOLVED` and `PATHS` identify the three keys used to validate
quality evidence. Readers use these names without importing collectors.
`RosterRecords::decode()` exposes the accepted collection's `measuredFiles`
before inspection failures change coverage. Removed attempts and failed
parses never contribute file subjects.

Definition metadata is `[scope, origin, source, detail]`. Scope is `aggregate`,
`declaration` or `logical`. Origin `measured` has two null fields, `aggregation`
names the base key and suffix, and `builtin` or `configured` names the formula
level and expression. A project formula can come from the namespace level.

Subject metadata is `[namespace, type, member, file, line, ordinal, callableKind,
ownerCanonical, anonymousClassContext]`. Kind `logical` precedes exact `class`
rows linked to it; other kinds use `SymbolType` values. Value rows follow
subject and definition IDs. Quality is unknown (0) unless owner evidence
identifies exact (1), lower-bound (2) or saturated (3) measurements.
In the summary, `missing` and `sample` rows belong to the preceding `absence`
group. Samples identify affected subjects without attributing individual causes.

## Analysis and directive audit

`AnalysisPipelineInterface::analyze` accepts an optional canonical
`explainSubject`. `RunPreparation` requests a fresh watch after collection
and publishes its decisions in the same rule execution result. Worker
requests, snapshot capture and directive sweeps carry no explanation request.

`analyze()` answers what the code is like. `auditDirectives()` answers what the
run's own annotations did, and both begin with the same private step: discover,
measure, prepare every rule-producing capability, and execute the rules once.
The step is shared rather than repeated because the directive audit's method is
to re-execute rules **on this run's context** — a second collection would
measure a second world, and a difference between two worlds says nothing about
an annotation. By default a counterfactual re-executes only the rule the
directive addresses (`DirectiveSweepScope::Narrow`); the caller can ask for
every enabled rule instead (`Full`), which answers the same question at higher
cost and exists to measure that the narrowing is safe.

`auditDirectives()` is published as `DirectiveAuditInterface` — a second
contract on the same class rather than a second operation on
`AnalysisPipelineInterface`: the consumers of that contract analyse and do not
audit. The composition root binds one instance under both. `DirectiveAuditReport`
carries the coverage and required `ProjectScopeMeasurement` the verdicts were
measured under, because a verdict is a
statement about one run — a threshold retuning a metric computed over the
analysed subgraph is live over one tree and dead over a subdirectory of it, and
neither answer is wrong. The rule selection is deliberately not carried: it is
Finding's internal type, and the caller that prints it resolved those selectors
itself.

Both entry points share computed preparation and effective-source runtime
refusals. Only normal analysis forwards nonfailure computed absence summaries to
Reporting; directive audit retains its separate verdict, coverage and sweep
document.

## Test ownership

Run owns the subject-first tests under `tests/Analysis/Run/`, including
collection, discovery, pipeline, and FileSet inspection behavior. The essential
regressions prove that a disabled expensive participant performs no inspection,
participant ordering is deterministic, and two sequential runs reset state.

## Definition of Done

Pass measured collection completeness to rule execution separately from
scope selection. A missing input can hide an entire dependency path.

- Discovery, sequential collection, and parallel collection preserve the same
  analysis facts.
- A failed file produces an incomplete `AnalysisResult`, while generated-file
  exclusion remains intentional and complete.
- A late FileSet inspection read refusal is matched to the input identity
  captured before inspection, becomes an unreadable-file failure and makes the
  run incomplete with exit 4. The participant's partial Duplication result is
  cleared rather than published. Its absence in that result is not evidence
  that the project contains no duplicate copies; stale-entry absence authority
  remains a separate policy boundary.
- An entry discovery refused — a directory symlink met inside a walked tree, a
  non-regular file, a directory that would not list before or during the
  descent — carries a terminal state of its own and makes the run incomplete;
  none of them is silently absent from the file set. A symbolic link named as a
  path to scan is followed rather than refused, and so has no terminal state to
  carry.
- A skipped entry names itself by the name the reader was pointed at, whether
  or not the tree lies under the project root.
- An `exclude:` selector the walk could not settle, because a directory would
  not list, is reported as unjudged rather than dropped from the answer.
- Run imports capability promises only through declared contracts and owns no
  mutable capability state. Immutable result values retain their subject owner.
- Observed analysis preserves the ordinary verdict and transfers only accepted
  attempt evidence. History, question selection and export remain outside Run.


## Final producer preparation

Before Discovery, the document is judged and one invocation channel snapshot
feeds decide/build/conclude. `RuleProducerPreparation` reads the committed final
`RuleEnablement::runs` answer, resets participants once and prepares only live
producers. It does not apply a second string-selection algorithm or turn an only
filter into an enable. FileSet inspection uses the same answer.

The mandatory `ProjectScopeMeasurement`, captured universe, authored paths
and whole-project verdict remain the authority. Selection does not manufacture
complete coverage or turn a partial run into a project-wide absence statement.
DoD preserves reset/prepare ordering, independent either-producer participants
and zero inspection for an inactive producer. Architecture preparation consults
`ArchitectureChannels::HEAD_PRODUCERS` and each producer's own gate.
Contract leaks require an active encapsulation mode on a configured layer
or template before expansion. An active Git comparison also requires preparation,
even when all head producers are disabled.

## Policy evidence

`RunPublication` passes the head rule execution to `AnalysisResult::fromRun`.
Its policy coverage stays authoritative through merges. Late audits and the
right side of a merge contribute population partitions only.

## Population transport

`PreparedRun` carries an `ExcludeAuditResult` with the invocation's
`ChannelPublication`, discovery findings and their population. Inline usage
audits return findings and population as one result; selection is checked before
enumerating the native accounting rosters.
`AnalysisResult` combines execution and late hosted populations while keeping
produced findings available to directive audits independently of publication.
Its merge preserves population partition identity as well as the independent
`ComputedMetricEvaluationSummary`.

Discovery counts effective configured selectors after native spelling/origin
coalescing. Removed, unmatched and same-source-covered selectors are judged;
other-source coverage, inaccessible evidence and an unknown universe remain
unjudged. A selected unknown graph is one invocation failure rather than a
fabricated set of declaration failures. Known empty native rosters stay empty.
Population values describe selected rule judgements and do not substitute for
input-file, declaration or score coverage.

## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../docs/DECISIONS.md#module-boundaries).

Trait composition failures name the exact affected declaration. Run removes
that file from the collection input and rebuilds measurement from the remaining
files; its parse failure keeps coverage incomplete (exit 4). Other files and
their findings are published. Invalid input pays for recollection; successful
runs retain one collection pass.

`Measurement/CollectionDemand` decides whether an output with optional metrics
can rely on declaration evidence. It requires a direct architecture selection,
checks every executing producer against owner declarations, and keeps full
evaluation for user formulas. An indirect Inline follower may still run.
`CollectionDemandResolver::mode()` reads the effective rule configuration and
formula catalog for each optional request. `AnalysisPipeline::analyze()`
selects the mode once before discovery and retains it through trait retries.
The internal `prepare()` still accepts an explicit mode for parity tests and
defaults to full for audit.

`Measurement/RunMeasurement` starts each attempt's repository and completes
measurement aggregation before computed-metric evaluation. Its
`CompletedMeasurements` value travels intact as `PreparedRun::$measurements`
with the namespace tree, completed mode and evaluation summary.
`MeasuredRunResult::$metricsNotCollectedReason` is null for full measurement
and carries `CollectionDemand::reason()` for declaration collection, even on
empty input. The repository still supplies namespace membership in that mode.
Merge preserves matching reasons and refuses mismatches.
`RunPreparation::prepare(shouldObserveSources: true)` requests parser evidence
for this invocation. `CollectionAttempts` checks each attempt against discovery
and releases rejected survivors before recollection. `PreparedRun::observations`
is null when disabled. Its `PreparedObservations::collection` is null for an
inconsistent roster. An empty verified roster has a value.
`CollectionEvidence` retains the last observation of every eligible path in
discovery order, the trait removal order and inspection failure paths before
coverage folding. Slot ordinals are local to each attempt. A parse failure may
have complete byte evidence. Any retry, missing proof or inspection failure
prevents certification. Discovery stability and external inputs are separate
checks. These private paths and bindings must stay out of reports.

On observed runs, `ObservationRequest::$onOutcomes` optionally receives the
same ordered `SourceOutcome` objects used by `RosterCapture`, synchronously
after file-set inspection and before rules. `CollectionAttempts::finish()`
supplies one reconciled list (including an empty list) or no evidence, in
which case the consumer is skipped. Delivery does not authorize publication:
later checks can still refuse capture. The consumer handles its own write
failures so analysis can continue. Exceptions and cancellation propagate.
`Contract/Observation/SourceRecord` encodes one outcome, including its private
attempt identity, binding and optional proof, for lossless offline reading.

`Contract/Observation/RosterRecords` streams the rest of `SourceRoster` and
joins it to the ordered outcomes on read. Coverage failures keep the live
`[published path, code]` order in the record and the decoded projection.
Only the presentation boundary changes that order. Roots, selector origins,
target bindings and the measured scope are private.

Capture and restoration share the collection evidence and terminal rules
in `Observation/Roster`. Keeping them together avoids a second consumer
namespace for the same preparation internals. Restoration verifies the walk against collection terminals,
coverage and the measured scope without filesystem access. Selector doors
follow missing paths and outside-tree uncertainty. An unmeasured universe
can also close the question without a walk failure. Namespace doors add
generated exclusions and PHP evidence in that order. The removed namespace
survey, selector order, writers and retained evidence must agree across both
observations. A closed question preserves removed and unjudgeable selectors.

The fixed reader reconstructs each writer chain and uses Configuration's
`writtenOnlyBy()` for installed-writer transitions. Both capture and restore
bound importer chains to 128 origins before recursive description.
The projection alone cannot prove freshness. The live comparison
uses `ProjectScopeMeasurement::withDiscoveredFiles()` to obtain Finding's
actual judgement, including Configuration's installed-writer decision,
and compares its projection and the original walk verdicts by value.

### Current source evidence

`Contract/Observation/RosterFreshness::Fast` and `::Verify` expose
`compare($run, $files, $roster, $maxEntries, $maxBytes)`. Supply the current
`RunConfiguration`, normal `ProjectFilesInterface` service, validated
`RosterRecords::decode()` projection and current observation allowances.
Use only for a current query. An exact historical read needs no live files.

`Observation/CurrentSelection` checks the current universe on
both sides of one bounded discovery. `CurrentSources` compares ordered
roots, aliases, both deduplication passes, generated decisions and winner
identities. `CurrentCoverage` checks named exclusions, outside-tree facts,
skips, failures and analyzed files. A proved parse failure can remain
current without parsing again. Missing proof, a trait retry or failed
inspection prevents reuse. Stored paths are comparison values only.

`CurrentSourceDigest` opens only live winners. The fast path trusts a
readable file at the same target with unchanged device, inode, size and
mtime. An in-place edit preserving size and mtime can escape detection.
Different lengths already prove a change. Verify hashes each matching-length
parser input; Fast does so on stat changes. `SourceStream` buffers only the
generated header and streams the remaining bytes into SHA-256, checking
length, EOF and descriptor stability as for collection.
Identical bytes survive a touch. Both modes recheck the walk
after comparison. Descriptor and route checks do not establish atomicity.

The answer carries `status` (`fresh`, `stale`, `indeterminate`), a nullable
reason and at most one live project-relative example of up to 256 bytes.
Discovery, read, stability and admission uncertainty must not authorize
reuse. Snapshot separately checks compatibility, scope identity, limits
and installation inputs. This comparison never starts measurement.

`Preparation\SelectionReconciliation` joins the walk and collection results.
`RunPreparation::prepare()` requests it independently of Movement.
`prepareForTransfer()` always creates it after observation starts, using
that invocation's limits. If discovery declines collection evidence, the
same run continues without source observation or a second walk.
`Observation\SelectionScope` requests observed discovery only from a
capable provider. `ProjectScopeCoverage::matches()` replays path resolution
with the captured manifest before discovery and at handoff. For inferred paths
both checks compare the ordered lexical names against the reconstruction's
reachable targets under the run's development policy. An empty default list
selects the working root. Authored paths replace these defaults. `ProjectScopePaths`
compares one target at a time without repeating filesystem admission. `SelectionChecks`
rechecks the physical routes. `PreparedSelection` retains `SelectionFacts`
and replaces admitted candidates with indices into the same collection
only on complete agreement. `GeneratedFilePolicy::accepts()` judges the
parser header and both Git sides. Keep the final scope measurement returned
by the same preparation alongside the raw selector decisions. The agreement
does not establish freshness or permit reuse on its own.

### Observation admission

Each `ObservationRequest` supplies an entry limit E and a variable byte
limit B. Run uses up to six independent E/B allowances on the first attempt:

1. Before discovery, `UniverseAdmission` charges the existing universe,
   mappings, issues, reasons and paths, then bounds reconstruction, including
   target expansion, physical resolutions and both comparison projections.
   Each inferred path reserves the joined spelling, split and resolved
   segments and output spellings before lexical normalization.
   Refusal selects a single ordinary walk.
2. One discovery allowance covers roots, walk names, skips, both candidate
   passes, classifications, physical samples, rechecks and compact winner
   indexes and link bits. Charge each skipped entry using its absolute input
   and published name. Include intermediate paths for both skip projections
   and candidate republication. Before the first physical check, admit both
   visits to the recorded addresses, including alias parents and empty roots.
   On overflow the recorder drops its arrays immediately.
   Ordinary candidate selection and generated filtering finish once.
3. Before any collection observation, reserve for all eligible files, including
   coordinator and worker routes, 16-byte correlations, 64-byte digests and
   reconciliation indexes. A retry can repeat up to E/B of work. The initial
   reservation still covers survivors plus retained removals because each
   rejected attempt releases its survivor rows before the next collection.
   Loss of discovery or collection admission disables source observations;
   measurement, graph construction, retries and publication continue.
4. At handoff a fresh allowance covers the second universe comparison. On
   refusal drop the optional evidence without rebuilding the analysis.
5. `Pipeline\RunTransfer::take()` checks the published measurement against
   the prepared judgement and admits the measured scope, including the
   derived path list and merged PSR-4 map. The original maps bound the latter.
6. Roster validation charges the shared judgement, installed configuration
   sources, removed namespace names including ancestors, selection, coverage
   and physical declaration join. `Preparation\CollectionTerminals` checks
   the collection side without depending on the publication consumer.

The graph spelling journal and assignment schedule have separate allowances.
These are conservative work and retention limits, not PHP heap limits.
Physical route reservations use `PHP_MAXPATHLEN`. The per-candidate charge
includes seven path buffers across discovery and publication. A wider
platform limit can exhaust the same budget on a smaller tree, even when
all paths are short. A failed transfer returns null from `take()` while the
caller keeps the ordinary result and still closes the generation.

`Preparation/RunPreparation` owns discovery, trait-failure recollection, graph
preparation and the first rule execution over one measured context. Its
architecture preparation takes one canonical logical class per name from
the graph's named declarations, including isolated declarations. External
edge endpoints cannot instantiate template layers. Exact declaration paths
remain distinct for findings. Its
`discover()` and `collectWithTraitRetry()` operations return named immutable
phase results, keeping the successful path short while preserving one retry
authority. Each `collectAttempt()` owns its repository and graph. Before
recollecting survivors the retry loop records the refusal, releases the
exception chain and clears the prepared layer policy that holds the rejected
graph. It rotates any external declaration observation before recollection.
The configured layers remain available for the next attempt.
`DiscoveryResult` reconciles later collection and inspection terminal
states with its captured input roster. `CollectionResult` carries the accepted
graph build through preparation. Only an observed run with a verified roster
and a capable builder retains its original inputs in `PreparedObservations::graphInput`.
`prepareObserved` and `prepareForTransfer` can additionally provide `assignment`: a current
process-local binding key, producer preparation decision, actual early query
and class paths in evaluation order. Null means unavailable. Disabled producers
and a prepared empty view set both have null paths; `prepared` distinguishes
them. A completed walk over no classes has an empty list. Validate the key
again before using these facts.
`CollectionAttempts` checks eligibility immediately after recording the same
output. An empty roster qualifies; an inconsistent one requires ordinary
construction. A graph exception propagates without a second build. Recollection
discards the rejected build, and Movement always builds the previous side
without observation. Graph inputs alone cannot establish source freshness.
They also lack declaration lines. Before persistence, join each physical
declaration to `allClassDeclarations()` in the same measured repository by
exact `DeclarationPath`. Require one positive line for each declaration;
neither a logical name nor an edge site identifies that line.

The future writer must consume these observations once and release them
before report assembly, including on refusal. Keep them out of `AnalysisResult`
and shared services. Verify release separately from the graph retained by the
prepared policy. In eight alternating preparation runs on 4,710 PHP files
(PHP 8.6, only `duplication.clone`, first pair discarded), warm medians rose from
33.27 to 36.08 seconds with source, selection and graph observation together.
Peak memory grew by 16.5 MB and retained memory by 10.6 MB. With 20,000
spelling misses alone, retaining both raw and canonical graph inputs cost
13.6 MB extra. A second series with phase timing showed 6.74% overhead
(33.68 to 35.95 seconds). Collection rose from 24.52 to 26.65 seconds;
graph construction varied from 0.74 to 0.66 seconds. Neither series
isolates graph capture. The 8.45% overhead in the first series leaves little margin against
the 10% target for a complete `check` with writing. Before enabling automatic
writes, isolate graph capture cost and measure the complete path including
serialization, persistence and peak memory on spelling-heavy inputs.
`Pipeline/AnalysisPipeline`
selects normal publication or directive audit over the shared preparation.
`ObservedAnalysisInterface::analyzeObserved` runs the same demand selection and
`RunPublication` as ordinary analysis. Null declines before discovery. After
publication the caller takes evidence at most once and closes the transfer
in a finally block, even when evidence is unavailable. `ObservedPreparation`
alone releases the generation it still owns. Direct `prepareObserved` callers
retain their original retirement semantics. `RosterCapture` checks terminal
coverage and retains failures in coverage order as `[path, kind]` string
pairs so numeric directory names keep their spelling. It joins exact graph
declarations to measured sites in both directions. `RosterCapture::forTransfer()`
pairs those sites with the live
graph only while `RunEvidence::isCurrent()` confirms the accepted binding.
`RunEvidence::graphLookups()` passes the ordered spelling questions and
answers to installation sealing without exposing graph internals to the assembler.
The transfer also requires the identical published scope judgement.
Compact selection winners keep a link bit per discovery index.
The observed pipeline passes its spelling journal limits into the initial
graph build. Overflow drops that journal and continues ordinary resolution.
The direct collection probe keeps its reconciliation diagnostic; optional
capture does not add it to the check log.
These are concrete internal operations, not new lifecycle ports.
