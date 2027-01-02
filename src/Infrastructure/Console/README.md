# Console — CLI Application

## Overview

CLI application based on Symfony Console with support for:
- Multiple analysis commands
- Flexible configuration via options
- Progress reporting for large projects
- Git integration for change analysis
- Baseline management
- Snapshot history, validation, dependency and architecture queries, comparison and export

Terminal diagnostics own one progress/diagnostic stream lifecycle. Glyphs own
the selected output alphabet, its environment spelling and Symfony output
adapters. ReportPublication owns raw answer writes and completed report
publication; neither writer reinterprets serialized payloads as console markup.

Configuration input owns CLI adaptation and diagnostic publication. Hook
owns the binary-location port it consumes. Terminal owns raw output, while
`Terminal/ReportPublication` owns a completed report awaiting publication.
`Baseline/` and `Snapshot/` group commands with their respective delivery logic.

Application command loading owns lazy product-container lookup and container-build
failures separately from process-wide diagnostic setup. Check-report assembly,
finding projection and format binding have separate lifecycles: assembly builds
the published snapshot, projection selects findings, and format binding judges
rendering options before analysis. `--format-opt` belongs to that binding.
Run setup separates input preflight, finding configuration, execution settings
and capability-state replacement; its root coordinates runtime effects and the
analysed project source.

## Structure

```text
Console/
├── Application/
│   ├── CommandLoading/
│   │   ├── ContainerBuildFailure.php
│   │   └── ProductCommandLoader.php
│   ├── Application.php
│   └── ConsoleDiagnostics.php
├── Baseline/
│   ├── ChannelRename/
│   │   ├── BaselineRenameChannelsCommand.php
│   │   └── ChannelRenameReporter.php
│   ├── Coverage/
│   │   └── BaselineProjectionCoverage.php
│   ├── Explanation/
│   │   ├── BaselineConfiguredThresholds.php
│   │   ├── BaselineExplainCommand.php
│   │   ├── BaselineExplanationRenderer.php
│   │   ├── ControlExplanation.php
│   │   ├── CurrentReading.php
│   │   └── ExplanationAnswer.php
│   ├── Generation/
│   │   ├── BaselineCaptureReporter.php
│   │   └── BaselineGenerateCommand.php
│   ├── Maintenance/
│   │   ├── BaselineCleanupCommand.php
│   │   ├── BaselineUpdateCommand.php
│   │   ├── BaselineUpdateInvocation.php
│   │   └── StaleRemovalSummary.php # what each channel lost to --remove-stale
│   ├── Measurement/
│   │   ├── BaselineRun.php
│   │   └── MeasuredFindingSet.php
│   ├── BaselineCommand.php
│   ├── BaselineCommandDefinition.php
│   ├── BaselineRunContext.php
│   ├── BaselineRunInterface.php
│   ├── LoadedBaselineRun.php
│   └── MeasuredAnalysisRun.php
├── CacheLifecycle/
│   └── CacheRunLifecycle.php
├── Check/
│   └── CheckCommand.php
├── CheckReport/
│   ├── Assembly/
│   │   ├── ReportAssembler.php
│   │   └── ReportCoverageProjection.php
│   ├── FormatBinding/
│   │   ├── BoundCheckReportFormat.php
│   │   ├── FormatOptionPairs.php
│   │   ├── FormatterContextFactory.php
│   │   └── ReportFormatter.php
│   ├── Projection/
│   │   ├── BaselineFilterReporter.php
│   │   ├── CheckFindingProjection.php
│   │   ├── FindingDiagnostics.php
│   │   └── FindingProjection.php
│   ├── CheckReportDelivery.php
│   ├── CheckReportRenderer.php
│   └── CheckResponse.php
├── CheckScope/
│   ├── CheckScopeResolver.php
│   ├── FindingProjectionOptionsResolver.php
│   ├── Composer/ObservedProjectScopeReasons.php
│   ├── Movement/MovementDemand.php
│   ├── ProjectScopePresenter.php
│   ├── ResolvedCheckScope.php
│   └── ScopeWarningChecker.php
├── Answer/                     # AnswerDelivery: format check, refusals and output of a text-or-JSON command
├── Directives/
│   ├── DirectiveAuditPresenter.php
│   ├── DirectiveAuditTextPresenter.php
│   ├── DirectiveVerdictTally.php
│   └── DirectivesCommand.php
├── Exhaustion/
│   └── OutOfMemoryHint.php
├── Hook/
│   ├── AbstractHookCommand.php
│   ├── HookBackupTransaction.php
│   ├── HookEntryAccess.php
│   ├── HookFileTransaction.php
│   ├── HookInstallCommand.php
│   ├── HookStatusCommand.php
│   ├── HookUninstallCommand.php
│   ├── PreCommitHook.php
│   ├── RunningBinaryLocator.php
│   └── RunningBinaryLocatorInterface.php
├── Invocation/
│   ├── CommandDefinition/
│   │   ├── AnalysisReportCommandDefinition.php
│   │   ├── CheckCommandDefinition.php
│   │   └── FilteredInputDefinition.php
│   ├── Configuration/
│   │   ├── Diagnostics/
│   │   │   └── ConfigurationDiagnosticsPublisher.php
│   │   ├── ConfigurationInputAdapter.php
│   │   └── WorkerCountParser.php
│   ├── RuleOptions/
│   │   ├── AuthoredRuleOptionWrites.php
│   │   ├── CliOptionsParser.php
│   │   ├── CliRuleOptionAddressing.php
│   │   └── RuleOptionArgv.php
│   ├── CliSelectorDecoder.php
│   └── CommandLineSpelling.php
├── PolicyTest/                 # architecture:test-policy: PolicyTestCommand, PolicyTestRun, ObjectionWeight (root suppressions
│                               # and fail_on per finding), PolicyNotices, PolicyTestReport, PolicyTestPresenter
├── Profile/
│   ├── ProfilePresenter.php
│   └── ProfileSummaryRenderer.php
├── Progress/
│   ├── ConsoleProgressBar.php
│   ├── ProgressConfigurator.php
│   └── SwitchableProgressReporter.php
├── Publication/
│   ├── AnswerChannel.php
│   ├── InvocationChannels.php
│   ├── ProcessStreams.php
│   ├── ProtectedFiles.php
│   └── StagedSignalGuard.php
├── Refusal/
│   ├── ConsoleExitCode.php
│   ├── EnvironmentRefusal.php
│   ├── FileTargetRefusal.php
│   ├── MachineReadableFormats.php
│   ├── RefusalEnvelope.php
│   └── RefusalPresenter.php
├── RuleListing/
│   ├── RuleListingPresenter.php
│   └── RulesCommand.php
├── RunSetup/
│   ├── CapabilityState/
│   │   ├── AnalysisRuntimeConfigurator.php
│   │   └── PreparedAnalysisRuntimeConfiguration.php
│   ├── Execution/
│   │   ├── ResolvedRunConfiguration.php
│   │   └── RunConfigurationPreparation.php
│   ├── Finding/
│   │   ├── CheckConfigurationResolvers.php
│   │   ├── CheckResolvedConfiguration.php
│   │   └── FindingConfigurationPreparation.php
│   ├── Input/
│   │   ├── AnalysisInputPathValidator.php
│   │   ├── AnalysisPreflight.php
│   │   └── PreparedAnalysisInput.php
│   ├── Observation/
│   │   ├── ObservedConfiguration.php
│   │   └── ObservedOptions.php
│   ├── ProjectSourceConfigurator.php
│   └── RuntimeConfigurator.php
├── RunTarget/
│   ├── DocumentPublication.php
│   ├── ExplicitFiles.php
│   ├── RunInputs.php
│   ├── ClaimedTargets.php
│   ├── RunTargetClaimLifecycle.php
│   ├── RunTargetSession.php
│   ├── RunTargets.php
│   ├── StandardOutput.php
│   ├── TargetAccess.php
│   ├── TargetIdentity.php
│   └── TargetCollisions.php
├── RuntimePolicy/
│   ├── ExitCodeResolver.php
│   ├── ExitPolicy.php
│   ├── ExitPolicySection.php
│   ├── FailingFindingList.php # findings a fail_on map fails the run on
│   ├── RunVerdict.php # exit code with the lines naming what decided it
│   ├── MemoryLimitSection.php
│   ├── RuntimeEffects.php
│   ├── RuntimeLimits.php
│   ├── RuntimeLimitsController.php
│   └── RuntimeLoggerConfigurator.php
├── Snapshot/
│   ├── Automatic/              # full check eligibility, input protection and optional publication
│   ├── Export/                 # SnapshotExportCommand, ExportTarget and Document/{DotInput,ExportInput,ExportDocument,ExportJson}
│   ├── Query/                  # QuestionCommand, FixedQuestionCommand, QueryAnswer, fixed diff and metric commands with their input and output; Graph/, Reach/ and Views/ hold live questions with their text
│   ├── CaptureInvocation.php
│   ├── InvocationScope.php
│   ├── ScopeBudget.php
│   ├── SnapshotAnalysis.php
│   ├── SnapshotFailure.php
│   ├── SnapshotRuntime.php
│   ├── SnapshotSession.php
│   └── History/
│       ├── BatchAnswers.php
│       ├── BatchInput.php
│       ├── HistoryInput.php
│       ├── SnapshotBatchCommand.php
│       ├── SnapshotCommand.php
│       ├── SnapshotCreateCommand.php
│       ├── SnapshotListCommand.php
│       ├── SnapshotPresenter.php
│       ├── SnapshotPruneCommand.php
│       ├── SnapshotShowCommand.php
│       └── SnapshotValidateCommand.php
└── Terminal/
    ├── Diagnostics/
    │   ├── ErrorSections.php
    │   └── ErrorStream.php
    ├── Glyphs/
    │   ├── GlyphConsoleSection.php
    │   ├── GlyphOutput.php
    │   └── OutputEncoding.php
    └── ReportPublication/
        ├── OutputHelper.php
        ├── RenderedCheckReport.php
        └── ReportPublication.php
```

`ExitPolicySection` and `MemoryLimitSection` declare the Console-owned
`fail_on` and `memory_limit` roots. `fail_on` is a named map a bare word may
state whole, as its `default` entry. Each entry is a declared word set with
hints for the retired `false` and the report-only `info`, so the engine refuses
any other value in every writing layer. `ExitPolicy` judges the merged map's
selectors against the resolved channel universe through Finding's
`ChannelSelector`, naming every refused one in one refusal, and answers which findings fail the run: the most exact
selector decides, `default` answers for the rest. `ExitCodeResolver` returns
one `RunVerdict`: the exit code and, when the policy has selectors, the lines
`FailingFindingList` writes to stderr about the same findings, configuration
errors apart. `memory_limit`'s context-free form is judged in every writing
layer through the same validator the resolved runtime value uses.
`ExitPolicy::CONFIGURATION_KEY` and `RuntimeLimits::MEMORY_LIMIT_KEY` name
those owner roots; `ConfigSchema` retains the flat ingress mappings.
Whether PHP can apply a valid memory limit depends on the running process and
is judged only when configuring that runtime. `fail_on: false` is refused;
`fail_on: none` selects the policy that does not fail for findings.

The pipeline result exposes `measured` for repository, coverage, namespace tree,
final project scope and duration, and `directives` for observed suppression and
threshold-override maps. Console reads `findings()` for execution publication
plus late findings. Baseline's `MeasuredAnalysisRun.findings` remains its
post-suppression set; it is not the pipeline's late-published list. Hand-built
fixtures without rule execution explicitly pass null and their findings as late.

`Hook`, `RuleListing` and `Directives` keep their commands beside their
existing publication and lifecycle operations. `Snapshot/Export` uses
`Snapshot/Export/Document/DotInput` for DOT options and selector binding only.

Baseline's common invocation owns `BaselineRunInterface` and its returned
`BaselineRunContext`, together with the shared scope guard. Its measurement
implementation lives in `Measurement`; generation, entry maintenance, channel
rename and explanation retain their own command operations. The configured
threshold reader belongs to explanation. `Coverage` builds a fresh `RunCoverage`
from each measured run for both baseline commands and `check`. A check without
a baseline skips that step.

`BaselineRun::explain` shares measurement with `measure` and requests one
subject's decisions and exclusion evidence. `ExplanationAnswer` assembles
one typed document for JSON and text. `AnswerDelivery` normalizes nested values and backed enums before `PublishedUtf8` repairs any invalid bytes. `CurrentReading` describes the current
measurement in text. `ControlExplanation` joins each observed namespace
control to the matching identity, including quiet controls. It renders the
observed mode, writer, effective removals and ignored fallback without
matching namespace selectors. The baseline
service owns the ceiling and the reasons it cannot compare an entry.

`Invocation/CommandDefinition` owns declared command forms and help visibility;
`AnalysisReportCommandDefinition` supplies shared option groups to `check`,
`directives`, live snapshot operations and measuring baseline commands.
All snapshot commands accept `--cache-dir`, including offline operations.
`SnapshotAnalysis` passes the invocation's exhaustion registration callback
to automatic capture, history and export. Private image workspaces register
only while held, including during validation.
`RuleOptions` preserves authored rule-option occurrences and binds them to
document writes; `Configuration` constructs the configuration request, including
workers parsing. Common scalar spelling and selectors stay in `Invocation`.
`Terminal/ReportPublication` publishes serialized reports and prose command
reports through checked stdout or held-target writes. The single stderr and
progress-frame owner, its sections and glyph mode stay in `Terminal`.

## Response and runtime operations

`Invocation` owns CLI spelling, option definitions and worker-count parsing.
`WorkerCountParser` applies PHP's integer validator before a CLI worker value
enters the document. YAML values remain subject to
Parallel's own semantic validation.

`CheckConfigurationResolvers` resolves run/cache/parallel, exclusions, output
format and Finding configuration from the same document in that order. The
mandatory `CheckResolvedConfiguration` result carries those accepted parts.
Resolved-format binding and ExitPolicy judgement retain their order before
runtime commit; the configuration resolver performs no runtime effects.

`CheckScopeResolver` accepts Git scope, validates selected paths, publishes scope
warnings and preflights projection selectors and baseline in that order. Its
mandatory `ResolvedCheckScope.projectionOptions` is the same value late
projection receives. Scope preparation finishes before targets are claimed,
cache is cleared or analysis starts; it does not reread the manifest or document.

`RunSetup` resolves and commits accepted owner values. `RuntimeEffects` owns
limits, logger, progress and profiler effects after that commit; those effects
are fallible and do not roll committed stores back. `CacheRunLifecycle` resets
cache state and reports discarded entries once across both session and loader
completion. The committed ComputedMetrics catalog intentionally has no reset.

`AutomaticSnapshot` opens one capture for `check --snapshot` without
positional paths, Git reports, baseline or `--no-snapshot`. `AutomaticCheck`
reports the ID returned by publication only on separate, protected diagnostics
at normal verbosity or higher. The command
protects existing history even when publication is disabled. A refusal
before discovery allows ordinary analysis. After an analysis result exists,
publication failure issues a warning and returns that result unchanged.
`--clear-cache` checks both storage roots before it clears either.

Check and export reject named destinations under the shared snapshot root.
Live installation reads mark regular input identities on the invocation's
`ProtectedFiles`. Named documents recheck their destinations before writing,
including profile delivery on failure. The attached logger checks its held
identity before each append. Protection starts when an identity is observed;
it cannot recover earlier writes or reserve a missing installation path.
Fixed reads never inspect Composer. Ordinary commands do not enumerate
foreign projects to find hard links outside the snapshot directory.

`SnapshotSession` opens capture for `snapshot:create` between application
manifest reset and the single runtime reset in analysis preflight. It passes
the final source outcomes to the pending writer before rule execution.
`snapshot:show` with an ID opens that exact publication without loading
configuration. `snapshot:validate` always runs the independent decoder on the
specified ID. With no ID, `snapshot:show` uses the same preflight as creation to select
current, retaining the invocation for one refresh if needed. List and prune
inspect descriptors independently of the payload.
History commands protect the physical files before publishing an answer,
including on argument binding failure. A shared stream reserves the answer
for either format. If the history cannot be inspected, `ProtectedFiles` closes
a regular process stream that is both nonempty and private to its owner: snapshots
are created that way. A history file whose mode the user widened is missed.
The facts are taken before the first write. An undefined default cache
directory leaves no history to inspect, so nothing is closed.
Other files, pipes and terminals still carry the answer and the refusal.
This includes an early failure with an embedded `--` separator: Symfony's
raw option lookup can miss bound options that change the history scope.
`SnapshotFailure` preserves the primary diagnostic,
any cleanup failure and the candidate ID once publication starts. A latched
signal takes precedence for the exit status after cleanup.

The optional `SnapshotAnalysis` adapter observes one configured run. At bind,
`ObservedConfiguration` requests a bounded document fingerprint, then
`ObservedOptions` uses an independent allowance for repeated CLI suppression
spellings in order. Only an observed `CheckCommand` requests confirmation
for its configured run. After successful projection preflight,
`FindingProjectionOptionsResolver` passes the input, both lists used for
decoding, the first literal namespace spelling identified before
deduplication and Git scope presence to that invocation's callback. A missing,
duplicate or foreign confirmation, a change in spelling, order or multiplicity,
or a Git scope refuses capture before analysis. Duplicate compiled selectors
are released before baseline preflight. Direct `AnalysisPreflight`
does not request confirmation. When it needs to decode a namespace, it
reserves space for intermediate representations from the remaining CLI
allowance first. Only ordinary preflight reports invalid input.
Identity checks reuse the combined literal namespace flag and compare it
with the effective run. A missing digest or exhausted
CLI allowance yields `Observation` before checking installation limits.
A different configuration or Git report yields `Configuration`. This
includes a mismatch between the manifest passed to namespace binding by
`ProjectSourceConfigurator` and the one measured by the resolved run.
`CaptureInvocation` then requires the issuer to recognize that exact object
before requesting attempts. A foreign object yields `Binding`. Run owns
measured scope admission. `InvocationScope` derives requested and measured
scope. `ScopeBudget` charges the digest and each exclusion
before constructing its display string. The
[session lifecycle](../README.md#composer-declaration-observations) permits
ordinary fallback only after a standalone refusal before analysis.

`ObservedConfiguration` keeps the projection factory pinned to the installed
catalogs. A replaced formula installation prevents capture even if the same
definitions are installed again. `CaptureInvocation::deliver()` consumes the
accepted pair inside the caller's publication error handling. `AutomaticCheck`
keeps the result for reporting; `SnapshotSession` releases it before sealing.

`CheckScope` binds projection selectors and preflights the baseline before
claiming targets. Its `ProjectScopePresenter` reads the pipeline's final measured
scope. `FindingProjection` performs late projection and population accounting;
`FindingDiagnostics` publishes baseline, annotation and exclusion diagnostics
through the shared `ErrorStream`.

`ReportAssembler` constructs the report, including computed evaluation,
population, drill-down and suppression composition. `ReportFormatter` binds one
formatter instance and preserves its structured or prose publication contract.
`CheckReportRenderer` owns the reporting span and calculates the whole-run exit
before report drill-down can hide findings. `ReportPublication` owns terminal
and held-target report delivery.

`CheckReportDelivery` prepares one invocation-local `CheckResponse`. The response
starts analysis only after the command's remaining preflight and target claim,
then projects findings, settles targets, renders, records one profile outcome,
exports the profile, settles targets again, publishes the report and marks
publication. The once flag is set before profile export, so an export failure
cannot retry the profile or publish the ready report. Snapshot and baseline runs
do not enter this check-only response operation.

## Commands

### CheckCommand

**Name:** `check`

`CheckCommand` orchestrates the shared document, runtime, rule inputs, scope
and report adapters. `ConfigurationInputAdapter` and
`CheckConfigurationResolvers` prepare its inputs through `RunConfigurationPreparation`; the command does not perform
another manifest read.

`RunConfigurationResolver` captures the invocation's universe and input evidence.
`CheckScopeResolver` resolves Git publication scope without widening analysis paths
or rereading the manifest. The pipeline adds final filesystem facts once and
publishes the final `ProjectScopeMeasurement`; initial target state alone is not
the report. A complete file roster can cover PHP paths, and an omitted empty
directory alone is not missing PHP evidence.

Finding's single `ProjectScopeJudgement` travels in the result/context and copied
threshold contexts. Declaration absence and exclude-selector completeness are
separate questions; Console does not synthesize another coverage boolean.
`FindingProjection` uses that judgement for per-value suppression binding.
It reads the final measurement's single `ValueScopeJudgement` for both late
suppression findings and skipped-value reporting. The main manifest source and
state also come from Run's captured facts, without another Console read.
Reports preserve reasons and each skipped `{channel, option, pattern}` value.
`AnalysisInputPathValidator` still refuses missing paths and explicitly named
non-PHP regular files before discovery.

Authored excludes remove named entries. If `analyzed=0`, `failed=0` and
`excluded + generatedExcluded > 0`, the complete intentionally empty result
succeeds with measured counts and an explanation; an empty unrelated named root
is not described as excluded. Incomplete analysis takes priority with exit 4
for `check`, `directives`, baseline measurement and `snapshot:export`.
The first two and `baseline:explain` retain diagnostic reports; baseline commands do not mutate
and export publishes no artifact. Snapshot inspection and queries can answer
with a warning and `complete: false`. Truly undiscovered empty input retains
each command's existing outcome.

`DirectiveAuditPresenter` owns shared text/JSON values and JSON serialization;
private `DirectiveAuditTextPresenter` renders human wording from those values. Text
also explains an inert threshold through `DirectiveVerdict::$limit`; JSON carries
only the effect. For intentionally
empty coverage it builds `ReportCoverage` from its report and asks
`CoverageNarrator` for the note, rendered as text and `scope.note` in JSON beside
the existing verdict/selection/sweep fields. The command passes no separate note
parameter. `ReportCoverageProjection` transfers named `excluded` independently
of `discovered`: analyzed PHP plus generated-excluded PHP plus selected failed
terminal entries. Diagnostics remain on stderr and structured stdout retains its format.
The report also carries the measured project scope: JSON publishes it as
`scope.project_scope`, and text combines its explanation with the coverage note.

The Console package is an adapter. It imports Run, Configuration, Finding, and
Reporting contracts, parses options, configures one run, and renders
diagnostics; it does not own a pipeline phase or finding-policy state. The
Reporting-owned `FindingProjector` is the single authority for suppression,
configured exclusions, baseline judgment, annotation rejoin, and Git-last
projection.

`CliSelectorDecoder` owns the scalar form of the shared selector language:
`exact:value`, `subtree:value`, or `regex:value`. It splits at the first colon
only, refuses bare values through `ConfigurationRefusal::aboutCommandLineInput`,
and delegates binding and PCRE validation to Core. `CliOptionsParser` retains
the Finding-owned `RULE:OPTION=VALUE` grammar; selector-valued rule options are
wired only once their Finding owners accept the bound values.

`FindingConfigurationPreparation` validates selectors against one immutable rule-channel
snapshot for the resolved run. The snapshot is assembled by Infrastructure Rule
from `ResolvedComputedMetricDefinitions`; Console consumes only that resolved
snapshot while processing the invocation.

Finding's `RuleNameJudge::namespaceChannel()` answers the one question that needs
the universe rather than the input: whether a `suppress_namespace_channels` key
addresses a channel the rule it is written under actually produces. Keys read
`NameSelector`, the one selector grammar; a key left in the retired
`ruleName#violationCode` spelling is refused by name rather than treated as an
unknown channel. `ChannelLevelRefusalWording` carries the wording, split along
the same seam as `Inline\Directive\DirectiveAddressability` /
`DirectiveNameHints`: one decides whether a name is wrong, the other what to say
about it.

**Arguments:**
- `paths` (optional, array) — paths for analysis; defaults to the configured scope

**Exit codes:**

| Code | Description                                 |
| ---- | ------------------------------------------- |
| 0    | No findings                                 |
| 1    | Warnings present (but no errors)            |
| 2    | Errors present                              |
| 3    | Configuration, input or environment refusal |
| 4    | Analysis incomplete or coordinator OOM      |
| 5    | Internal error                              |

Missing inferred autoload targets are attributed to `composer.json`, with the
offending target and a single error prefix. Explicit paths retain their own source. Automatic
configuration discovery names both files when exact names collide. A near-name
warning is suppressed only for the same physical file already selected as a
custom preset; an unrelated file with the same basename still warns. An
unlistable working directory is a directory failure, not a fictitious file.

Unknown `--only-rule` / `--disable-rule` selectors and unknown rule-option
owners are input errors (exit 3); a bare group prefix is refused with the
`NAME.*` spelling named when that spelling would match. `ConfigurationInputAdapter`
refuses an empty value for the five doors whose owners would read it as
"not given" (`--config`, `--preset`, `--baseline`, `--output`, `--report`), and
`ProfilePresenter::refuseImpossibleExport()` refuses a `--profile-format` outside
its closed set and a `--profile` target the export cannot be written to, and
`ReportPublication::assertOutputIsWritable()` the same for `--output` — all before
analysis. `RunTargets` owns report, profile and log target judgement and collision
checks. Run targets and baseline generation supply their own labels to
`ResolvedTarget::exposureWarnings()` and escape the warnings at output.
`RunTargetClaimLifecycle` coordinates staged publication, signals and
teardown. `ClaimedTargets` owns the handles and prepared siblings. It supplies
their identities lazily, in claim-group order. `TargetCollisions` compares
them with the names and physical evidence in `TargetIdentity`, sampling
descriptors again at each decision. Check, Directives and live snapshot commands
protect the document lookup immediately after configuration resolution.
Before validation, `ExplicitFiles` observes bound path arguments and file
options, including individual preset paths. On early application failures,
Symfony's raw option lookup covers standalone options up to `--`, including
repeated presets. Bound scalar values take precedence. It cannot infer unparsed groups,
indirect paths or the contents of a directory.
Check also registers the explicit baseline. After run resolution these commands
protect run inputs before path validation, exclusions, output or rule checks.
All channels are checked against known documents and explicit inputs before
lazy source discovery can refuse or exhaust memory. `claim()` checks these inputs again,
including configuration files, Composer manifests and analysed sources,
against report, profile and log targets. Descriptor spellings are resolved
by identity on both sides. Protection starts when the inputs are known;
an earlier refusal cannot account for undiscovered inputs.
The configuration adapter registers file identities on the current invocation
during resolution, including failed imports and diagnostic dist reads. A
held document checks its own handle before each chunk; an atomic replacement
checks the original destination after the last yield. A recycled descriptor
number cannot redirect these checks. A bound diagnostic writer and native
fatal output on process stderr use their respective file identities.
An interrupted lookup keeps a redirected process stderr closed to native
fatal output even with an independent diagnostic stream. Native diagnostics
also respect a committed answer on a shared pipe or file. The invocation
retains the identity of an explicit report descriptor through shutdown,
including a duplicate of the process stderr pipe. On a shared stream,
secondary log or profile failures leave room for the primary JSON refusal.
The baseline writers hand
`BaselineRunInterface::measure()` a closure refusing their baseline file, which
it calls with the same question before analysis. Core resolves target components and trusted links;
unknown wrappers, exposed links and unsupported targets refuse. Pure preflight
checks writable regular targets and writable/searchable parents without opening
them. Descriptor existence is checked on both platforms; Linux fdinfo also
identifies descriptors opened only for reading. On macOS an unknown original
access mode is left to the actual write and its typed environment refusal.

Check and snapshot export report judged directory exposures on stderr before claiming
targets or entering analysis, naming the option, target, directory and actor.
`OutputHelper` publishes command answers at QUIET verbosity. `-q`, `--silent`
and `SHELL_VERBOSITY=-1|-2` keep answers while muting progress and status.
For a borrowed `StreamOutput` resource it checks complete writes and flush,
preserving raw bytes; other `OutputInterface` implementations retain their own
write contract. Multiline answers are assembled in a `BufferedOutput` with the
caller's formatter and decoration before publication.
Baseline explanation groups are printed in lexicographic channel-identity order.
Multiple occurrences of one channel retain their measured report order.

The styled `Manual:` pointer for `directives`, `hook:status`, and `baseline:explain`
is included in that same answer publication, not written to the stream later.

Preparation happens after configuration, scope, selector and baseline input
checks, before cache clearing or analysis. Named regular report, profile and export
targets hold a private sibling; a new final name remains absent and existing bytes
remain unchanged until complete writes, flush and identity checks permit atomic
publication. Replacement changes the final inode and preserves its mode; other
hard links retain the old bytes. Closed symbolic links keep their entry and
publish the resolved referent. The parent must already exist and allow creation
and replacement, including for a writable existing final file. Explicit
descriptors retain offset and use blocking writes. Equal authored destination
inodes or absent names refuse, including collisions with explicit configuration
and baseline inputs. A shell-inherited `2>&1` is not a second authored target.
Character devices may coincide. `--clear-cache` refuses a destination or its
sibling inside the physical cache root before clearing or analysis.

`Publication/InvocationChannels` owns one invocation's answer and diagnostic
permissions. The application opens the scope before loading commands and closes
it after loader teardown. A standalone command opens its own scope. Session and
application presenters share the same object, including when their section
lists differ. Only the outermost exit replaces it. A prohibited fallback
leaves the pre-publication exception classification intact. A started answer
also changes an untyped delivery failure to an internal error.

`AnswerChannel` identifies the fallback and diagnostic streams independently
of each other. On an option binding error, Symfony's last parsed `--output`
value takes precedence. If parsing stopped earlier, the raw lookup sees
standalone occurrences of `--output` or `-o` before `--`; it cannot interpret a
later group of short flags. An invocation protects both the original regular
file and the replacement inode, including while post-write messages run.

The fallback and diagnostic checks operate independently
of the requested targets. A redirected stdout on an input disables the JSON
fallback even with a named report. It refuses an actual report on that input.
A profile or log sharing stdout disables fallback before attachment or delivery.
`ErrorStream` checks the current resources before issuing writers and progress
sections. It revokes retained `GlyphOutput` delegates between messages and
retires unsafe progress sections without clearing the frame. It checks accessible stream
resources; opaque embedder outputs expose only logical channels. Deliberately
merged streams can still carry prior warnings or requested profile and log
bytes alongside the report.
An admitted diagnostic write on a merged noninteractive stream rules out
a subsequent JSON envelope. Decoration probes and messages filtered by
verbosity leave the envelope available. Terminal fatals release an unused
reservation while respecting physical blocks and committed answers.

`DocumentPublication` reserves each subject before entering its producer.
`RunTargets::writeChunks()` consumes a named document once;
`writeStandardOutput()` requires a claimed stdout report. A producer may yield
empty chunks. The first nonempty stream write closes the answer before the
attempt, even on failure. A successful empty answer closes it too. Snapshot
export uses these operations for single and multi-chunk answers. Each nonempty write
checks the exact borrowed stream against inputs, original targets and held
siblings, including the inode of a profile already published by rename.
Check and snapshot export initially reserve merged noninteractive diagnostics. Once
Check resolves text, summary, health or GitHub output, it releases warnings
until publication. Directives reserve them for JSON only. Snapshot history and
queries reserve one answer in both formats. A shared interactive terminal remains
available for diagnostics.
An independent named report leaves safe diagnostics available even if stdout
and stderr share a terminal. An existing report is protected from fallback
as soon as the command can observe its explicit name or descriptor.
Channel rename protects the bound baseline and map before validation and
observes the baseline again after a replacement attempt, including failures.
Regular files stay private until atomic publication.
The owner process checks interruption between chunks and before commit. Claims,
signal ownership and exhaustion cleanup survive until explicit teardown.
`RefusalEnvelope` encodes before the first write. The presenter commits the
answer before delivery. `OutputHelper::writeJson` checks the borrowed stream
before committing answers for directives, snapshot history and queries, and
baseline channel renames. Cleanup freezes the last
verified pair and drops the live input lookup. A late write requires the same
resource and equivalent physical identity on its channel. Shutdown uses
the recorded channel restrictions even for unrelated fatal errors and never
restarts discovery.

`StagedSignalGuard` scopes SIGINT/SIGTERM to the current staged operation, latches
the first interruption across worker recovery, checks it before publication and
restores handlers and asynchronous-signal mode after cleanup. Repeated signals
do not throw again while the first interruption unwinds. Its own siblings are removed
before returning 128 + signal when pcntl and exclusive signal ownership are
available. Missing pcntl, foreign handlers or pending Revolt signal callbacks
leave ordinary private-sibling and atomic publication available, without
installing a guard or replacing foreign handlers. `RunTargetSession` supplies
the cooperative cancellation callback to Parallel. While a pool is active,
the guard cancels its token so pending starts can release their processes
before the coordinator propagates `Amp\CancelledException`.
Revolt's public callback inspection does not expose the signal number, so even a
pending callback for another signal prevents guard installation. Replacing
handlers during a guarded operation is unsupported. Without a safely attached
guard, interruption may leave the private sibling; cleanup is also not guaranteed
for SIGKILL, cleanup failure or an already published target. Each target has
its own atomic publication. Check renders a report in memory, publishes its
profile, and then publishes the report. A failed profile export therefore
produces a run refusal in place of an unpublished report. Coordinator OOM
before profile publication releases claimed unwritten targets without exporting
a profile. If OOM occurs after a profile is atomically published but before
the report is complete, that published profile remains; an existing profile
is never removed to mimic a rollback.
The shared logger buffers early records, attaches its claimed target, latches
append failures and reports lost records at settle before report publication.
`RunTargetSession` runs Check and snapshot export, attempts target cleanup, then
classifies the primary and cleanup failures. After successful report or export
publication, both diagnostics use stderr without another stdout envelope.
An environment cleanup failure overrides a findings exit code; an internal
failure keeps exit 5. Failed cleanup can leave an unwritten new target behind,
and names that failure. The invocation guard covers partial writes, exceptions
inside delivery and loader finalization. After an irreversible attempt only an
independent diagnostic channel may receive a failure; a single-channel caller
gets the exit status alone. `FormatOptionPairs` judges every written `--format-opt` pair
before any fold by key and refuses a key written twice, and two keys that set
one value (`violations` and `limit`, or `limit` beside `--all`);
Before analysis `CheckResponse::bindFormat()` returns whether the effective
format and options require numeric metrics. An explicit `--top`, even at
the default value, requests full measurement. JSON uses the same limit
calculation before analysis and when rendering. `ReportAssembler` passes
the completed run's omission reason into `ReportBuilder` after capturing
file namespaces for the projection.

At report time `FormatterContextFactory` snapshots Git reporting scope and
whether the configured policy declares layers into `ReportRunFacts`. The
summary can therefore distinguish an undeclared policy from a clean run.

`FormatterContextFactory` refuses `--detail` or `--detail=N` beside `--all` the
same way, and — in `bindFormatBeforeAnalysis()`, against the resolved format,
and again in `create()` — a `--namespace` or `--class` selection under a format
`FormatterInterface::FORMATS_WITHOUT_PARTIAL_VIEW_NOTICE` names. `--report`
is read here, through `CommandLineSpelling`, and handed to
`Git\GitScopeResolver` as a string.
`--format=suppressed` with `--namespace` or `--class` is refused before analysis
because suppression composition describes the whole run. With either reporting
selector, `--show-suppressed` still lists the whole run and says that selectors
are not applied in both the inline and per-rule suppression headings.

Every valued option and argument is read through `CommandLineSpelling`: argv
delivers strings, and an embedder's array input may deliver any PHP value, so an
integer is read as its digits and any other shape is refused (exit 3) instead
of reaching a string-typed reader as a type error (exit 5) or being dropped.
Flags are read as booleans, and a value-optional option decides its "written
alone" forms (`null`, or `true` from an array input) before spelling the value.
`Application::doRun()` reads the long `--format` off the raw tokens, so a
refusal it catches is enveloped for the JSON formats like one a command catches,
and `RefusalPresenter` frames the fallback path exactly like a carried refusal.
Check and snapshot export replace that initial spelling with Symfony's bound option.
Check then records the resolved report format as soon as the resolver returns,
before Finding and output validation. The session, loader and exhaustion handler
share this selection. Secondary failures still use diagnostics only.
The JSON envelope is `{error, exit_code, position, source, manual, further_errors}`: `position` publishes a
refusal's `RefusedPosition` (`path`, `written`, `accepted`, `closed`) — the
refused spot as its throw site located it — and is `null` for every outcome
without one, including a merged value whose sentence names its key. On incomplete analysis, the selected report is
still rendered for diagnosis and exit 4 takes precedence over finding policy.
Non-payload diagnostics from `check` are written to stderr.
`further_errors` lists the other refusals the same check raised, as `{error,
position, source, manual}`. The key is always present; an empty list does not mean the
input is sound, because later checks have not run. In text every refusal is
printed, each with its own `Source:` line, followed by their number.
`manual` is the command that explains the refusal. `ManualPointer` derives it
from the refusal and `ErrorStream::command()`, which `Application` names at
dispatch and restores after a nested run; text prints each distinct one as a `Manual:`
line. `ProductCommandLoader` appends the same line to the `--help` of a command.

`ConfigurationInputAdapter` resolves the document for `check`, `rules`,
`directives`, the four measuring baseline commands, `snapshot:create` and
live snapshot reads. Fixed reads, diff, list and prune bypass configuration.
For commands reading the document, the adapter also reports diagnostics:
`writeDiagnostics()` prints each warning about the accepted configuration on
stderr as one `Warning:` line, after the runtime is configured, and
`publishedDiagnostics()` gives `check`'s report the same warnings with their
sources in the refusal envelope's `source` form.

The adapter and runtime resolvers read `fail_on`, `memory_limit` and `format`
from resolved leaves. When PHP rejects a requested memory limit, the runtime
wrapper preserves the refusal's sources, position, summary and previous cause
through `ConfigurationRefusal::acrossLayers()`. `RuntimeLimits` refuses a
byte count above `PHP_INT_MAX` before changing ini, without a float conversion.
The controller sends the successfully applied leaf's `ConfigurationOrigin` to
the shared `OutOfMemoryHint`; resetting the run restores the startup limit and
clears that authored source, so an unconfigured run reports `php.ini`.

### BaselineCleanupCommand

Inspect stale candidates; comparable absence does not itself prove that code was fixed.
The command reports removal counts only after the guarded atomic baseline write
has completed; count pluralization is separate from selection and publication.

**Name:** `baseline:cleanup`

**Arguments:**
- `baseline-file` (required) — path to baseline file

### BaselineUpdateCommand

Tightens accepted groups in place. `--accept-new`, `--record-exclusions` and
`--remove-stale` are mutually exclusive modes; the last also drops stale entries
and ends with `StaleRemovalSummary`, the count each channel lost out of what it had.

### Snapshot commands

`Snapshot/History/SnapshotCommand` handles history and query responses. It
validates `--format=text|json` and a positive `--limit` (default 50 per list).
`snapshot:create [paths...]` always measures and can label a pin with `--pin`.
`snapshot:list` and `snapshot:prune` work on project history. `snapshot:show [id]`
reports the scope, counts, views and failures. `snapshot:diff <before> <after>`
uses two fixed IDs and marks the comparison incomplete if either side is incomplete.

`SnapshotSession::resolve()` returns one `SnapshotSelection`. Without an ID,
`AnalysisPreflight` validates the full configuration including Finding options
before the freshness check. `--verify` hashes all parser inputs; `--no-refresh`
refuses a required refresh (exit 3). A refresh reuses the prepared invocation.
A fixed ID bypasses live configuration, discovery and Composer lookups.
Conflicting live inputs are refused before selection; fixed reads never refresh.

`Snapshot/Query/QuestionCommand` declares live paths after the subject arguments
and accepts `--snapshot=ID` for a fixed answer. `QueryArguments` validates the
question before selection. Fixed questions use `SnapshotSession::questions()`;
live questions use `SnapshotSelection::ask()`. Both resolve names against
observed evidence. Unknown names exit 3 with bounded suggestions.

- `snapshot:graph:deps` and `snapshot:graph:dependents` take a class, `--depth`
  (default 1), optional `--kind` and optional `--group-by=view:NAME|namespace:N`.
- `snapshot:graph:path` takes two classes and `--max-paths` (default 1).
- `snapshot:graph:consumers` takes a class, `--by=entry-point|class|view:NAME`
  and optional `--transitive`. `snapshot:graph:unreached` accepts `--view`.
  Both accept a positive `--max-reach-work` for the question alone.
  Exhaustion during a question or refresh exits 3. Mandatory analysis work
  or output exhaustion exits 4, including explicit `snapshot:create`.
- `snapshot:graph:edges` requires exactly one of `--view` or
  `--group-by=namespace:N`. With `--from` and `--to` it lists the links of one
  pair, without both it prints the group matrix; one of the two is refused.
- `snapshot:graph:cycles` takes `--level` with `class` (default), `view:NAME`
  or `namespace:N`. Group levels also print the links of each cycle.
  Only group levels accept `--propose-cut=GROUP`. `QueryArguments` reads the
  value. `SnapshotCyclesCommand` rejects blank names and class mode before
  snapshot selection. `GraphText` distinguishes
  absence, an acyclic remainder and a proposal. Show exclusions, uncertainty,
  omitted kinds and any unfinished restoration alongside the full cost.
- `snapshot:views:assignment` optionally filters by class and `--view`.
  Repeat `--path` for a live scope without a class.
  `snapshot:views:explain` requires both. The answer preserves the complete
  query object, including `hasViews` and `assignments.items` for assignment,
  or `assignment`, `emptyTemplates`, `absorbedBindings` and `layers` for
  explanation.

`snapshot:metrics:show` and `snapshot:metrics:rank` require a full `--snapshot`
ID. Use the fixed history options and `SnapshotSession` metric methods so
omitting the ID cannot trigger a live analysis. Keep measurement availability
separate from the snapshot status and preserve floating-point precision.

`snapshot:batch ID` shares the history entry and presentation of `snapshot:show`.
It accepts 1–32 repeated `--ask` JSON arrays of strings.
`BatchInput` checks the grammar and the 16384-byte limit per option.
`BatchAnswers` runs show, direct dependencies and metric questions inside one
`SnapshotSession::questions()` callback. It counts each standalone answer
including its final LF toward 16 MiB and excludes the outer JSON envelope.
`QueryAnswer::rendered()` carries the result to `SnapshotCommand` for the
same interruption check, incomplete warning and protected write as a single read.

`QueryAnswer` renders text or JSON with stable list order and explicit omissions.
Each command supplies the text lines of its own answer from the class beside it
(`GraphText`, `ReachText`, `AssignmentText`, `ExplanationText`): one fact per line, one shared form for links (`LinkText`). `PlainText::name()`
leaves a name bare only when it is valid UTF-8 without separators, control or
format characters, commas and double quotes; otherwise it prints a quoted JSON
string. Fixed notes such as `(no layer)` contain a space, so no name imitates
them. Text drops an empty or false field only when its absence is unambiguous.
Every gap, doubt, truncated list and declared exposure keeps a line, and a
criterion that decided an answer appears even when the limit hides its test.
`DiffText` prints the comparison of `snapshot:diff`: a signed line per fact, with every column that
tells two facts apart. It throws on a comparison section without a text form.
JSON starts with `meta`, then status fields and completeness, then the query's
own fields. Single-snapshot questions include ID, age, clock regression and
`fresh`, `refreshed` with reason or `fixed snapshot`. Diff identifies its two
operands in `before` and `after`. `SourceBytes::framed()` protects query and
diff strings before JSON encoding, as in the complete export.

### SnapshotExportCommand

`snapshot:export [id]` reserves its positional argument for an offline ID.
For a live scope repeat `--path=src --path=lib` or omit paths for the configured
scope. `ExportInput` validates `--format`/`-f`, `--limit` and option
combinations before a refresh. `ExportTarget` judges `--output`/`-o` and
combines history and live input protection through claim and publication.
A selection with failures
exits 4 before publishing an artifact; a missing destination remains absent
and an existing file retains its bytes.

- `text` (default) previews the summary, nodes and edges with independent limits.
- `json` publishes full public evidence from `SnapshotSelection::export()`.
  `ExportJson` checks the encoded byte budget before yielding the document
  again for incremental publication. `SourceBytes::framed()` leaves UTF-8
  strings intact and represents malformed bytes as a one-key object, e.g.
  `{"%":"a%FF"}`, distinct from the valid literal string `"a%FF"`.
- `dot` prefixes a `//` status line to Reporting's graph projection. The
  adapter passes `text` to live analysis preflight on a cloned input so DOT
  remains a delivery format. `DotInput` binds repeatable `--namespace`
  and `--exclude-namespace` filters against the original graph and supplies
  `--direction` and `--no-clusters`. All four options require DOT. An unbound
  namespace selector exits 3 before filtering. Exclusion wins over inclusion.

Preview limits never truncate JSON or DOT exports.

### Rule listing

`rules` reads and judges the document without requesting a Run configuration or
refusing an empty analysis tree. It includes named computed metrics and marks
the current stated `only_rules`/`disabled_rules` selection. Finding owns the
shared resolver; Console has no second raw rule parser.

### Hook Commands

**HookInstallCommand** — write `.git/hooks/pre-commit`
**HookStatusCommand** — check hook status
**HookUninstallCommand** — remove the hook, if it is ours

`HookFileTransaction` owns target judgement, identity checks, backup, replacement,
removal and restoration. Commands retain option parsing, repository discovery,
messages and the exit ladder; status reads the same hook-owned file facts.
`HookBackupTransaction` performs judged backup creation while the file
transaction retains removal and restoration. Both share `HookEntryAccess` for
guarded reads, identity checks and one set of directory-exposure warnings.

The hook's contents are generated rather than shipped: `/scripts/` is excluded
from the composer distribution, so a script living there reaches no consumer.
All three commands test `is_link` before `file_exists`, because a hook
installed by an earlier release is now a symlink leading nowhere, and
`file_exists` follows the link and calls it absent.

They refuse the way every other command does: by throwing a typed input or
environment refusal, which `Application::doRun()` turns into exit 3 and a
line on stderr — no hook command writes its reason to stdout or returns 1.
The `.backup` slot is single because `--restore-backup` reads it by that name,
so `hook:install --force` refuses to overwrite a slot holding a different hook
rather than lose it. `RunningBinaryLocator` resolves a relative
`SCRIPT_FILENAME`/`argv[0]` through the entry script PHP opened at startup,
not against the working directory `--working-dir` has since changed.

## Strict policy

`RunSetup/Finding/StrictPolicy` checks the bound command including hidden aliases,
then the resolved obligations before any target claim or cache clearing.
Use `ConfigurationDocument::projectPolicySources()` for both policy coverage
and strict refusals. The verbose configuration trace uses `appliedSources()`
to include invocation overrides.
`CheckReportRenderer` passes a proof callback from the full report population to
`ExitCodeResolver`. Incomplete proof takes precedence over validator failures.

## CLI Options (main)

### Configuration and Formatting

| Option     | Short | Default   | Description                                              |
| ---------- | ----- | --------- | -------------------------------------------------------- |
| `--config` | `-c`  | —         | Path to config file                                      |
| `--format` | `-f`  | `summary` | Check report format; snapshot commands default to `text` |

### Caching

| Option          | Default          | Description                                            |
| --------------- | ---------------- | ------------------------------------------------------ |
| `--no-cache`    | false            | Disable AST caching only                               |
| `--snapshot`    | false            | Save the same configured check in snapshot history     |
| `--no-snapshot` | false            | Explicitly keep the default check without publication  |
| `--cache-dir`   | user cache `qmx` | Select an external POSIX root for ASTs and snapshots   |
| `--clear-cache` | false            | Clear AST entries and unpinned history across projects |

YAML `cache.dir` selects only the AST directory. Fixed queries use the same
working root and snapshot cache as creation, even when AST caching is off.

### Git Integration

| Option            | Default | Description                         |
| ----------------- | ------- | ----------------------------------- |
| `--report`        | —       | Finding scope for report            |
| `--report-strict` | false   | Show only findings in changed files |

### Logging and Progress

| Option          | Default | Description                                                                                                                                                              |
| --------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `--log-file`    | —       | Log file path (JSON Lines); a path that cannot be written is refused with exit 3                                                                                         |
| `--log-level`   | —       | Minimum log level for `--log-file` and, with `-v` or more, the console; without `-v` it can only narrow the console. Not given: verbosity chooses, the file takes `info` |
| `--no-progress` | false   | Disable progress bar                                                                                                                                                     |

### Baseline

| Option                         | Description                                                                                                                                                                                                                                                                                                                                                                                              |
| ------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `--baseline`                   | Use baseline file                                                                                                                                                                                                                                                                                                                                                                                        |
| `--show-stale`                 | Show count of stale baseline entries                                                                                                                                                                                                                                                                                                                                                                     |
| `--show-suppressed`            | Show suppressed findings — `@qmx-ignore` tags and per-rule `suppress_namespaces` / `suppress_namespace_channels` / `suppress_paths` exclusions, each listed in its own block. `--format=suppressed` (or `format: suppressed` in `qmx.yaml`) reports the same composition, across all eight suppression mechanisms, as machine-readable JSON — either route arms the same capture (`RuntimeConfigurator`) |
| `--no-suppression-annotations` | Report findings `@qmx-ignore` suppresses. It does **not** change what a baseline measures: the annotated findings never reach the baseline stage and are never captured, so they are shown at their own severity and compared against no entry. A flag may narrow the measured set (`--suppress-path`, `--suppress-namespace`), never widen it                                                           |

### `check`'s baseline reporting

`EntryBinding\UnusedEntryAudit` emits `baseline.unused-entry` project-level
Warnings for stale and inert entries after the full ceiling and before Git
projection. The rule's remediation estimate is 5 minutes. Audit findings never
enter the measured set, capture or accept-new; authored path/namespace
suppression and Git projection cannot hide them. When unselected, stderr reports
counts only. Uncompared entries likewise produce count diagnostics, not path dumps.
Six finding formats publish the audit; Checkstyle and GitLab Code Quality omit
its fileless project subject, while Metrics, Health and Suppressed retain their
own subjects. All eleven preserve the ordinary failure policy: an isolated
audit warning exits 0 by default, with `--fail-on=error` or `none`, and 1 with
`--fail-on=warning` or a `fail_on` map naming the channel. Incomplete analysis has priority and exits 4.

The five document readers preflight once before analysis: check, update, cleanup,
explain and rename-channels. Grammar refusal is early; configured entry semantics
follow configuration. Incomplete lifecycle analysis exits 4 before mutation.

Ordinary update only tightens existing accepted groups. It preserves recorded
scope, exclusions, inert payload and modes. Equal acceptance is `unchanged`;
a no-op does not publish, change generated time or acquire a writer lock.
Absent or incomparable groups are retained rather than converted into zero.

`--accept-new=channel` is repeatable and additive: only new complete comparable
measured identities of named selected channels are admitted. Existing caps are
not tightened by this mode. Exact channel admission follows configuration and
precedes analysis; undeclared, wildcard, level-qualified, configuration-error
and `baseline.unused-entry` names refuse with exit 3.

`--record-exclusions` requires exactly the recorded paths even with `--force`.
It records the complete current exclusion definition and recaptures only groups
whose sole comparison obstacle is the exclusion change, preserving modes.
Other entries follow ordinary tightening. Unknown delta, changed generated
policy without sufficient proof, incomplete analysis or unavailable required
groups refuses the whole write. The options cannot combine.

Normalized accepted payload is preserved for arbitrary human JSON input.
Exact unchanged entry bytes are guaranteed only for canonical writer-produced
entries; arbitrary field order and numeric spelling may be normalized.

`BaselineDocumentReader` acquires and judges the held input before analysis;
`BaselineLoader` loads semantic entries from that same `BaselineDocument`.

`BoundaryExplanationService` answers one `EffectiveBoundary` per identity.
Channel declarations are constructor dependencies. Invocation threshold arrays
travel in `BoundaryThresholdSources`; measured findings, coverage and optional
symbol locations travel in `BoundaryRunFacts`.
Its mandatory `Contract\CurrentMeasurement now` is independent of its nullable
baseline source, configured threshold and inline override. No baseline or an
inert entry can still have a current measured group. Known valid entries read
one full `CeilingOutcome`; stored acceptance does not cause a second absence
classification or synthetic baseline.

The renderer prints separate baseline and now lines. Current states are
`reported`, `nothing-reported`, `not-measured`, `outside-coverage`,
`not-compared` and `level-not-reported`. Undeclared subject levels are identified
before coverage classification, with the currently declared levels. Current
channel declarations determine shape; an inert payload does not. Unknown
channels retain an unknown shape. A nonfinite magnitude group retains its total
count and count without a finite magnitude, but no partial magnitude vector.
Accepted caps, suppress mode and inert reason remain on the baseline source.
Unreadable identities are listed separately. Exact subject/repository evidence
continues to own annotation binding; logical identity never invents a declaration.

### Rules

| Option                 | Description                                                           |
| ---------------------- | --------------------------------------------------------------------- |
| `--cyclomatic-warning` | Cyclomatic complexity warning threshold                               |
| `--cyclomatic-error`   | Cyclomatic complexity error threshold                                 |
| `--disable-rule`       | Disable a rule or channel by exact name, or a group as `X.*`          |
| `--only-rule`          | Run only the specified producer, group, finding code, or full channel |
| `--rule-opt`           | Rule option `RULE:OPTION=VALUE`                                       |

Full list of options available via `bin/qmx check --help`.

## Progress Reporter

Analysis progress display for large projects.

### ConsoleProgressBar

Implementation using Symfony ProgressBar.

**The bar is drawn on standard error.** The report is the payload of standard
output, and a bar written there prefixes `--format=json` with terminal control
bytes on a TTY. The section is built by `ErrorStream` — `getErrorOutput()`
returns a plain `StreamOutput`, which has no `section()` — and handed to the
bar. The bar no longer asks its output whether it can make a section; whether
progress is possible at all is `ProgressConfigurator`'s decision, taken on the
same four gates as before — an error stream of its own, decoration,
`--no-progress`, quiet mode.

**Diagnostics share the frame's owner.** `ErrorStream` holds the section list
and creates the diagnostic section before the progress section, which puts the
frame at the bottom of the screen: a log line, a preflight warning, a report
note or an uncaught throwable erases the frame, is written permanently, and the
frame is redrawn beneath it. Progress and detailed logging are therefore both
shown at `-v`, `-vv` and `-vvv`; neither erases the other.
`ErrorStream` implements Parallel's `WorkerDiagnosticsInterface` for the
strategy and its worker-note reader. The container passes the same run-bound
instance, so child diagnostics cannot enter report stdout or bypass the
progress frame. The command's memory refusal remains with `OutOfMemoryHint`;
worker fatal-note state belongs to Parallel.

**Features:**
- Shown only for projects > 10 files
- Automatically disabled when standard error is not a terminal (CI, pipes)
- Disabled in quiet mode (`-q`)
- Shows current file, progress, ETA, memory usage
- `--no-progress` is shared by `check`, `directives`, live snapshot operations
  and the four measuring `baseline:*` commands

**Output format:**
```
Analyzing src/...
 142/500 [========>-------------------]  28% < 1 min  16 MB
 Analyzing UserService.php
```

**Automatic disabling:**
- Standard error is not a terminal (CI, pipes, redirected stderr)
- The output has no distinguishable error stream (a buffer, `NullOutput`)
- Quiet mode (`-q`)

## Usage Examples

```bash
# Full project analysis
bin/qmx check src/

# With config file
bin/qmx check src/ --config=qmx.yaml

# Different output formats
bin/qmx check src/ --format=json
bin/qmx check src/ --format=checkstyle

# PR review: full analysis, report only for changes
bin/qmx check src/ --report=git:main..HEAD

# With baseline
bin/qmx check src/ --baseline=baseline.json

# Generate baseline
bin/qmx baseline:generate baseline.json src/

# Inspect dependencies and export the selected scope
bin/qmx snapshot:graph:dependents 'App\Orders\FilterToken' src/
bin/qmx snapshot:views:assignment --view=default
bin/qmx snapshot:export --path=src --format=dot --output=graph.dot

# Git hooks
bin/qmx hook:install
bin/qmx hook:status
bin/qmx hook:uninstall
```

## Definition of Done

`ProjectScopePresenter` and `DirectiveAuditPresenter` use the main execution's
population for skipped namespace limit selectors. The latter builds one
`ReportProjectScope` for both outputs. `BaselineConfiguredThresholds` retains
an ambiguous namespace slot so a missing subject cannot inherit a class limit.

- `CheckCommand` works with all options
- Exit codes are correct (0/1/2 policy, 3 input/configuration, 4 incomplete analysis, 5 internal error)
- Progress bar works for large projects
- Git integration via --report option
- Baseline management via options
- Live snapshot reads validate configuration; fixed IDs work without project inputs.
- History, graph, view and diff answers preserve status, omissions and incomplete evidence.
- Export rejects incomplete input and conflicting options, preserves complete JSON
  occurrences and DOT output, and protects snapshot files and both output streams.
- Hook commands manage pre-commit hook
- Output formatting via FormatterRegistry
- Unit tests for commands
- End-to-end integration tests


## Prepared rule handoff and listing

The configuration input adapter resolves the complete declared document and
builds the actual invocation channel snapshot. Measurement commands perform
RuleEnablementResolver decide → RuleOptionsBuild build → conclude before runtime
publication. Aliases and rule-opt contribute to one authored CLI layer with the
same YAML value grammar, duplicate-write refusal, actual option locator and
complete authored flag/value expression.
`RuleOptionArgv` preserves repeated tokens before Symfony folds scalar options;
`AuthoredRuleOptionWrites` retains the bound-input fallback.
`CliRuleOptionAddressing` judges aliases and addresses through the single
`RuleOptionSurface` declaration and receives `RuleOptionDocumentFormsInterface`
for its document interpretation. `ConfigurationInputAdapter` owns ingress
and delegates diagnostic publication to `ConfigurationDiagnosticsPublisher`.
The shared document/run doors and mandatory scope remain unchanged.

`rules` reads declared forms and resolves stated selection without build,
conclude or store commit. It lists accepted root and level options separately
from aliases and shared framework footer. It retains the effective only filter
and all tied decisive disabling writers. `Selection source` names actual
origin.describe() and zero-based layerIndex; repeated cells of a writer collapse,
while identical displayed text from distinct writers remains distinct.
`RuleListingPresenter` renders the selected rows, computed-metric footer and
selection sources together. DoD distinguishes a valid listing from successful
effective-band preflight.

## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../docs/DECISIONS.md#module-boundaries).

### Terminal refusals

The final application and command catch branches use `RefusalPresenter::unhandled()`
to classify configuration refusals, environment refusals and raw Core environment
failures. Refusals exit with code 3; unrelated exceptions remain internal errors
with code 5. Configuration source metadata, including import chains, survives
the shared `RefusalInterface`. A failure after report publication is written to
stderr so stdout retains one report document. `Application::forProduct()` shares
one `ConsoleDiagnostics` with the container and places its lazy construction
inside the exit ladder. `--version` and a rejected top-level command name never
build the container. Vendor lists, help and completion retain their resolution
and can build it. Top-level names require exact spelling and case; suggestions
never execute another command. The manifest resolver obtains the same container's
`ManifestSnapshotControlInterface` at product execution, after working-directory
selection; a later invocation begins a fresh manifest snapshot.

After the memory hint is registered and bound, coordinator exhaustion uses exit
4 and the requested JSON envelope or a text diagnostic on stderr. It names the
failure site, current `memory_limit`, authored limit source (otherwise `php.ini`)
and remediation. Exhaustion before registration, or a foreign shutdown callback
that overwrites PHP's last error before this callback runs, can retain PHP's exit
255. The hint captures its decision before its own target-release callbacks;
their warnings and exceptions cannot replace the outcome. Before releasing
claims it probes the regular report's publication state. An attempted or
committed publication, a stream prefix or an attempted refusal envelope
precludes a second answer. A definite precommit failure still allows the
envelope when stdout is safe. A forked child cannot use inherited releases
or answer on behalf of its parent.

For a stream output, the JSON refusal writer verifies every write and the final
flush. If stdout cannot accept the envelope, the same terminal diagnostic is
published on stderr. Partial delivery can leave incomplete JSON on stdout; the
stderr diagnostic still explains the refusal. Buffered outputs retain their raw
quiet output semantics.

## Hook publication

Hook commands receive the shared `ErrorStream` as their third constructor
argument. Core judgement precedes writing and reports the first writable exposure
for each hook or backup target. An unreadable existing hook refuses with
environment exit 3 rather than being reported healthy or replaced as foreign.
Installing a foreign-hook backup preserves its mode; restoring it moves the inode
back and consumes the backup name. Content publication uses a complete temporary
sibling. The subject-owned unlink and restore rename repeat entry identities
immediately beforehand, with a remaining inspection/use race.

`BaselineGenerateCommand` requires the same stream as its fourth argument and
reports destination exposure before measurement. It passes a prepared target to
the Baseline writer; parent creation is the caller's responsibility.

`Application::doRun()` judges `QMX_ASCII` before working-directory selection or
command execution, inside the common refusal ladder. Case-insensitive
`1/true/yes/on` enables ASCII; `0/false/no/off`, empty and an absent variable
select Unicode. Other values produce a configuration refusal, including for
commands that never analyse PHP. ErrorStream defaults to Unicode until the
mode is bound; rebinding a different mode is an internal lifecycle error.

Prose report publication and all error-stream diagnostics use the closed
Reporting glyph table. Progress sections transform before Symfony accounts
for their content. ASCII replaces identical table glyphs occurring in source
names too; choose Unicode to preserve those. Other Unicode characters remain
unchanged. Other commands' stdout, including rule listings, directive text,
snapshot answers and DOT, is outside this presentation choice.

### Generated hook revision

`PreCommitHook::isCurrent()` recognizes the current generating template's
SHA-256 revision. `hook:status` names an owned older revision as outdated,
suggests `qmx hook:install --force` and retains informational exit 0. Ownership
recognition and third-party hook handling are unchanged. Analysis codes 1/2
are measured findings; 3/4/5 carry failure reasons without baseline advice.
A revision marker does not prove arbitrary edited content equivalent.
