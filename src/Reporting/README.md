# Reporting — Output Formatting

Layer-policy finding records expose `view` (null for unrelated findings),
including suppressed records, rankings, HTML and out-of-scope identities.
SARIF carries it in result properties. `PublishedFinding` prefixes messages
for GitHub, GitLab and Checkstyle even for a single default view.

## Overview

Reporting is responsible for formatting analysis results for user output. It supports different formats through a formatter registry.

## PHPMD Compatibility

**Principle:** output formats should be compatible with PHPMD for a seamless tool replacement.

| Aspect               | Compatibility | Comment                                                |
| -------------------- | ------------- | ------------------------------------------------------ |
| **Output formats**   | Partial       | text, checkstyle — compatible with PHPMD               |
| **Input parameters** | No            | Our options are richer; compatibility would limit them |
| **Configuration**    | No            | Custom YAML format, different structure                |

### PHPMD-Compatible Formats

- **text** — text output (identical format)
- **checkstyle** — Checkstyle XML

**Note:** `--format=json` uses a custom summary structure (health scores, worst offenders, findings) and is NOT PHPMD-compatible.

**Benefits:** seamless PHPMD replacement in CI/CD, use of existing IDE plugins, integration with existing tools.

The public report snapshot (`Report`, `ReportHealth`, `ReportProjectScope`) is
owned by `Contract/Report`; Console assembly and every formatter read those
values. `Contract/Formatting` owns the formatter and registry ports together
with the rendering context and grouping vocabulary consumed by Console format
binding. Services stay outside that surface: `ReportBuilder`, formatters,
registry, health enrichment and finding projection remain implementation.
Coverage projects collection failures; FindingPublication owns shared finding
messages and locations. Publication owns rendered bytes and encoding policy;
Publication/Structured builds shared records and normalizes their numbers.
Each output protocol has its own formatter subject.

## Structure

```text
Reporting/
├── Configuration/
│   ├── OutputFormatResolver.php
│   ├── OutputFormatSection.php
│   └── OutputFormatVocabulary.php
├── Contract/
│   ├── Formatting/
│   │   ├── FormatterContext.php
│   │   ├── FormatterInterface.php
│   │   ├── FormatterRegistryInterface.php
│   │   ├── GroupBy.php
│   │   └── ReportRunFacts.php
│   ├── Report/
│   │   ├── Report.php
│   │   ├── ReportHealth.php
│   │   └── ReportProjectScope.php
│   ├── OutputFormat.php
│   └── OutputFormatResolverInterface.php
├── Coverage/
│   ├── CoverageFailure.php
│   └── ReportCoverage.php
├── DrillDown/
│   ├── DrillDownBinding.php
│   ├── FindingFilter.php
│   ├── OutOfScopeFindings.php
│   └── OutOfScopeIdentity.php
├── FindingProjection/
│   ├── Configuration/
│   │   └── ConfiguredFindingExclusionsResolver.php
│   ├── Contract/
│   │   ├── ConfiguredFindingExclusions.php
│   │   ├── ConfiguredFindingExclusionsResolverInterface.php
│   │   ├── FindingProjectionOptions.php
│   │   ├── FindingProjectionResult.php
│   │   ├── ChangedSites.php
│   │   ├── GitScopeQueryInterface.php
│   │   ├── GitScopeRequest.php
│   │   └── GitScopeResult.php
│   ├── BaselineFindingProjection.php
│   ├── ConfiguredExclusionProjection.php
│   ├── FindingNamespaces.php
│   ├── FindingProjector.php
│   ├── GitScopeFindingFilter.php
│   ├── InertSuppressor.php
│   ├── RuleExclusionLedgerAttributor.php
│   ├── SuppressedFinding.php
│   ├── SuppressionComposition.php
│   ├── SuppressionCompositionBuilder.php
│   └── SuppressionMechanism.php
├── FindingPublication/
│   ├── AcceptedLevelNarrator.php
│   ├── FindingPlace.php
│   └── PublishedFinding.php
├── FormatOptions/
│   ├── FormatOptionKeysInterface.php
│   └── FormatOptionValue.php
├── Formatter/
│   ├── Ansi/
│   │   └── AnsiColor.php
│   ├── Checkstyle/
│   │   └── CheckstyleFormatter.php
│   ├── Detail/
│   │   ├── CycleGroups.php
│   │   ├── DebtBreakdownRenderer.php
│   │   ├── DetailedFindingRenderer.php
│   │   └── FindingDetailRenderer.php
│   ├── GitLab/
│   │   └── GitLabCodeQualityFormatter.php
│   ├── GithubActions/
│   │   └── GithubActionsFormatter.php
│   ├── Health/
│   │   ├── HealthCoverageNarrator.php
│   │   └── HealthTextFormatter.php
│   ├── Html/
│   │   ├── HtmlDebtCalculator.php
│   │   ├── HtmlFindingPartitioner.php
│   │   ├── HtmlFormatter.php
│   │   ├── HtmlProjectMetadata.php
│   │   ├── HtmlTreeBuilder.php
│   │   └── HtmlTreeNode.php
│   ├── Json/
│   │   ├── JsonFindingSection.php
│   │   ├── JsonViolation.php
│   │   ├── JsonFormatter.php
│   │   ├── JsonHealthSection.php
│   │   └── JsonOffenderSection.php
│   ├── MetricsJson/
│   │   └── MetricsJsonFormatter.php
│   ├── Ordering/
│   │   └── FindingSorter.php
│   ├── Prose/
│   │   ├── AsciiGlyphs.php
│   │   ├── ComputedMetricAbsenceNarrator.php
│   │   ├── GlyphMode.php
│   │   ├── ProseText.php
│   │   └── RuleAbstentionNarrator.php
│   ├── Sarif/
│   │   ├── SarifFormatter.php
│   │   └── SarifRuleCollector.php
│   ├── Summary/
│   │   ├── FindingSummaryRenderer.php
│   │   ├── HealthBarRenderer.php
│   │   ├── HintRenderer.php
│   │   ├── OffenderListRenderer.php
│   │   ├── SummaryFormatter.php
│   │   └── TopIssuesRenderer.php
│   ├── Suppressed/
│   │   └── SuppressedFormatter.php
│   ├── Text/
│   │   ├── CoverageNarrator.php
│   │   └── TextFormatter.php
│   └── FormatterRegistry.php
├── GraphProjection/
│   ├── Contract/
│   │   ├── DependencyGraphProjectionInterface.php
│   │   ├── GraphDirection.php
│   │   ├── GraphExportFormat.php
│   │   └── GraphProjectionRequest.php
│   ├── DependencyGraphProjector.php
│   ├── DotExporter.php
│   ├── DotExporterOptions.php
│   ├── JsonGraphExporter.php
│   ├── NamespaceFilter.php
│   └── NamespaceSelection.php
├── Health/
│   ├── HealthHintProjector.php
│   ├── HealthScoreResolver.php
│   ├── InheritanceDepthCompleteness.php
│   └── SummaryEnricher.php
├── Publication/
│   ├── Structured/
│   │   ├── FindingRecord.php
│   │   └── PublishedNumber.php
│   ├── FormattedReport.php
│   ├── PublicationKind.php
│   └── PublishedUtf8.php
├── ReportSelection.php
└── ReportBuilder.php
```

## Contracts

`Report` is the Reporting-owned value passed to `FormatterInterface::format()`
and produced by `ReportBuilder` and summary enrichment. Console's named
`CheckReport/ReportAssembler` and `CheckReport/ReportFormatter` consumers use
that existing typed boundary. Suppression-composition internals remain behind
their public builder operations.

### Published finding records

The JSON formatter keeps each violation as a `JsonViolation` until the encoder
visits it. The normal path holds one expanded row at a time alongside the
encoded string. UTF-8 recovery materializes the repaired document, using
the serialized rows so that grouped findings retain their exact shape.

`Publication\Structured\FindingRecord` builds the same fields for JSON violations,
ranked topIssues and HTML: file, line, subject, symbol, channel, view, occurrence,
edge, namespace, namespaces, rule, code, severity, message, recommendation, metricValue,
threshold, techDebtMinutes, acceptedLevel, baselineVerdict and baselineReason.
`PublishedNumber` preserves integers and finite floats and maps non-finite
values to null before encoding. JSON health and offender sections use the
same conversion for scores and metric maps.
`Report` carries one required `FileNamespaceIndex`. The presenter creates it
once from the measured repository and passes that same instance to selection
and report assembly; enrichment preserves it. A standalone `ReportBuilder`
creates it once from its own metrics when no prepared index was supplied.
`FindingFilter`, `FindingSorter`, detail rendering and `FindingRecord` require
that index explicitly. `FindingNamespaces` gives declarations their own
namespace, file aggregates the sorted union of namespaces from measured exact
declarations, logical classes and the physical file's lexical namespace
statements, and projects no namespace. An empty file membership uses the empty
string as a global reporting fallback. `namespace` is that string
when exactly one namespace applies (including `''`); it is null for multiple
namespaces or a project finding. `namespaces` carries the complete captured membership.
Namespace grouping joins multiple displayed names in one group and keeps each
finding once; `(global)` is a display label, and `[project]` names project scope.
Global drill-down uses `regex:^$`; selectors naming `(global)` are refused.
Hints quote the entire selector with POSIX single quotes, including embedded
apostrophes. The `--show-suppressed` list prints the original diagnostic message;
recommendations remain separate fields on report records.
`Finding::explainedRecommendation()` expands cycle advice only for records
being published, including JSON, HTML, suppressed entries and ranked issues.
Single-message CI formats keep the diagnostic and baseline status.

Display file/symbol differ from exact canonical identity. HTML uses published
repository metric bags and never recomputes subtree health.

### Finding projection

`FindingProjector` partitions the input once into ordinary findings, Git
change events and configuration errors. Exclusions record removals in order:
ordinary findings, events, then inline-suppressed findings. Configuration
errors bypass every stage and rejoin last.

Git change events bypass inline suppression, baseline accounting and Git
file filtering. Configured exclusions still apply to their head subjects.
This keeps indirect moves visible without widening the scope for ordinary
findings in the same file. `ReportCoverage` exposes file coverage separately
from execution completeness. Active comparisons add `movementComparison`
to JSON; an incomplete comparison prevents a successful execution verdict.

`FindingProjector` owns the framework-free projection order: annotation
suppression, configured path exclusion, configured namespace exclusion,
Baseline ceiling, optional annotation rejoin, and Git scope last. Git scope is
queried through `GitScopeQueryInterface`. The frozen request holds changed
paths and optional right-side line intervals. `GitScopeResult` intersects
these with verified source versions. `ChangedSites` checks precise primary
locations by binary search, excluding configuration channels. Both population
and health enrichment preserve this lookup. Only text, summary and JSON
consult it, after ranking and selection. The Infrastructure adapter never
leaks into Reporting. Infrastructure composes the declared `ChannelFileScope`
once and injects it into `FindingProjector`; configured exclusions and Git
projection use that same value. Reporting carries no capability-registration
factory. Git changes only the reported list and cannot alter the measured,
accepted, or stale Baseline facts. `BaselineDocumentReader` acquires and judges
the held document before analysis; `BaselineLoader` interprets those bytes.

`FindingProjector::project` optionally forwards an invocation-local observer
to `NamespaceExclusionFilter`. It receives the removed finding and the first
matching selector from the same matcher call. Ordinary projections retain no
match history.

Reporting-owned `OutputFormat` carries the resolved formatter name to the
Console presenter without adding output policy to the transitional runtime
configuration. `OutputFormatVocabulary` asks `FormatterRegistryInterface`
which names exist and owns the canonical `format` key. `OutputFormatSection` returns an atomic
`SectionDeclaration` through `DocumentSectionSchemaInterface`: the
`format` string scalar declares the registered names as a word set, with a
hint for the retired `text-verbose`, so the engine refuses a typo in every
writing layer before merge, even under a valid command-line override, and
`qmx.schema.json` offers the names. `OutputFormatResolver` returns the winner
and treats a name outside the registry as an internal error. Infrastructure registers the section
with autoconfiguration and the vocabulary and resolver as separate services.

### Suppression composition

`FindingProjection\SuppressionCompositionBuilder` assembles
`SuppressionComposition` — the multiset `SuppressedFormatter` publishes — from
facts the pipeline already computed: `FindingProjectionResult` for the five
global `FindingFilterStage` cases, and `RuleExecutionResult`'s exclusion
ledger (via `RuleExclusionLedgerAttributor`) for the two per-rule halves. It
reads Inline's first actually applied `DirectiveSite` from
`FindingProjectionResult`'s `AnnotationSuppressionResult` for annotations.
It does not repeat declaration placement or matching;
`DirectiveSuppressorResolver` has been removed. Configured path and namespace
patterns retain their own attribution. The public annotation suppressor is
still `file:line`: two physical sites on one line have the same label.

### GraphProjection

[`GraphProjection`](GraphProjection/README.md) owns dependency-graph rendering.
Infrastructure injects `DependencyGraphProjectionInterface` and passes a
`GraphProjectionRequest`; the dispatcher and DOT/JSON exporters are internal.
`snapshot:export --format=dot` adds its own status comment before the projected
bytes. Snapshot's public JSON includes physical occurrences and view evidence;
Console serializes it independently of the aggregate graph JSON API.
The CLI retains analysis paths, destination handling and coverage refusal.

### FormatterInterface

```php
namespace Qualimetrix\Reporting\Formatter;

use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;

interface FormatterInterface
{
    /**
     * Formats the report body and its structured repair count.
     */
    public function format(Report $report, FormatterContext $context): FormattedReport;

    public function publicationKind(): PublicationKind;

    public function needsMetrics(): bool;

    /**
     * Unique formatter name (used in --format=NAME).
     */
    public function getName(): string;

    /**
     * Returns the default grouping mode for this formatter.
     */
    public function getDefaultGroupBy(): GroupBy;
}
```

### FormatterContext

```php
final readonly class FormatterContext
{
    public function __construct(
        public bool $useColor = true,      // from OutputInterface::isDecorated()
        public GroupBy $groupBy = GroupBy::None,
        public array $options = [],        // from --format-opt key=value
        public string $basePath = '',      // retained for SARIF %SRCROOT% URI builder
        public ReportRunFacts $run = new ReportRunFacts(),
        public ?NamespacePattern $namespace = null, // bound exact/subtree/regex selector
        public ?string $class = null,      // --class filter (exact FQCN match)
        public int $terminalWidth = 0,     // adaptive rendering width (0 = default 80)
        public ?int $detailLimit = null,   // --detail mode: null=off, 0=all, N=limit
        public bool $isGroupByExplicit = false, // whether --group-by was set explicitly
        public int $topIssuesLimit = self::DEFAULT_TOP_ISSUES_LIMIT,
        public bool $verbose = false,     // from OutputInterface::isVerbose()
    ) {}

    public function getOption(string $key, string $default = ''): string;
    // Renders a project-relative path as its wire-surface string; '' for null
    // (Location::$file is already RelativePath by construction).
    public function relativizePath(?RelativePath $filePath): string;
}
```

### GroupBy

```php
enum GroupBy: string
{
    case None = 'none';
    case File = 'file';
    case Rule = 'rule';
    case Severity = 'severity';
}
```

### FormatterRegistryInterface

```php
namespace Qualimetrix\Reporting\Formatter;

interface FormatterRegistryInterface
{
    /**
     * Returns formatter by name.
     *
     * @throws InvalidArgumentException If formatter not found
     */
    public function get(string $name): FormatterInterface;

    /**
     * Checks if formatter exists.
     */
    public function has(string $name): bool;

    /**
     * Returns list of available formatter names.
     *
     * @return list<string>
     */
    public function getAvailableNames(): array;

    /**
     * Every `--format-opt` key any registered formatter reads, sorted and deduplicated.
     *
     * @return list<string>
     */
    public function declaredFormatOptionKeys(): array;
}
```

### FormatterRegistry

Registry implementation — stores formatters by name, throws `InvalidArgumentException` when a non-existent formatter is requested.

### FormatOptionKeysInterface

Internal to Reporting: a formatter that reads `--format-opt` keys declares them, and
`FormatterRegistry::declaredFormatOptionKeys()` unites the declarations across
every registered formatter (hidden ones included). `FormatterContextFactory`
refuses a key outside that union with exit code 3 instead of dropping it into an
options array nobody reads. A key belonging to *another* formatter is accepted:
one option set is routinely run through several formats.

The declaration sits on the formatter even when the key is read by one of its
renderers (`rank-by`, `top`, `project-name`), so
`governance/FormatOptionKeys/FormatOptionKeyDeclarationTest.php` enumerates
the reading sites from the source and holds declaration and reader in agreement
in both directions.

Today's union: `contributors` (health), `limit`, `rank-by`, `top`, `violations`
(json), `rank-by`, `top` (summary), `project-name` (html).

### Report (Value Object)

```php
final class Report
{
    public InheritanceDepthCompleteness $inheritanceDepth; // captured once from metrics

    public function __construct(
        public FileNamespaceIndex $fileNamespaces,
        public array $findings,
        public int $filesAnalyzed,
        public int $filesSkipped,
        public float $duration,
        public ?MetricRepositoryInterface $metrics = null,
        public ?ReportCoverage $coverage = null,
        public ReportSelection $selection = new ReportSelection(), // suppression composition, drill-down omissions and changed lines
        public ?ReportProjectScope $projectScope = null, // how the run's paths stood against composer.json autoload; set on every check run
        public array $configurationDiagnostics = [], // list<{message, source}> — warnings about the accepted configuration, already published
        public ComputedMetricEvaluationSummary $computedMetricEvaluation = new ComputedMetricEvaluationSummary(),
        ?JudgedPopulation $population = null, // defaults to an empty immutable population
        public ReportHealth $health = new ReportHealth(),
    ) {}

    public function isEmpty(): bool;
    public function getTotalFindings(): int;
}
```

### SummaryEnricher (Health/)

Enriches a base `Report` with immutable Health summary values, worst offenders,
technical debt, and impact. Health score/decomposition semantics are owned by
[`Analysis\\Evidence\\ComputedMetrics`](../Analysis/Evidence/ComputedMetrics/README.md);
Reporting retains only report assembly. `ReportHealth` carries the original
`HealthSummary` with all three score and offender projections.

`ReportBuilder` accepts the normal analysis `computedMetricEvaluation` separately
from findings and configuration diagnostics. `SummaryEnricher` preserves it in
both its unchanged-report and reconstructed-report paths; direct synthetic
constructors default to an empty immutable summary. Directive audit retains its
separate verdict document.

`ReportBuilder::population()` retains the selected rule population independently
of computed outcomes and findings. `ReportAssembler` combines run and late-filter
partitions once; `SummaryEnricher` preserves that value in both branches. A
repeated adoption of the same frozen partition is idempotent, while independent
calls sum their native counts. Synthetic reports default to an empty population.

JSON always publishes `abstentions`, including `[]`. `dataGap` distinguishes
missing evidence from ordinary population boundaries. Each group contains
`producer`, `channel`, `level`, `gate`, `reason`, `unit`, `count` and at most five
sorted distinct canonical `examples`. SARIF communicates nonempty groups through
an invocation `note` (`QMX-RULE-POPULATION-INCOMPLETE`), GitHub through a
`rule-population.incomplete` notice, and HTML through a banner plus the full
payload. These records remain separate from findings, baseline ceilings,
suppression totals, computed outcomes and file/score coverage; empty findings
still carry the population explanation. Native UTF-8 repair and escaping apply
to its reasons and examples.

`FormatterContext.verbose` comes from actual output verbosity and survives
`withDetailLimit()` and `withDetail()` copies. It defaults to false for synthetic
contexts; destination handling continues to own quiet and silent output.

```php
final readonly class SummaryEnricher
{
    public function enrich(Report $report): Report;
}
```

### HealthHintProjector (Health/)

Projects the immutable metadata returned by
`HealthMetricMetadataProviderInterface` into the existing HTML payload. Labels,
explanations, good values, directions, decompositions, and score-label semantics
remain inside the Health capability.

### SummaryFormatter

**Name:** `summary` (default) | **Default grouping:** `none`

One-screen health overview with worst offenders and contextual hints. Shows health bars for 6 dimensions (complexity, cohesion, coupling, typing, maintainability, overall), top-3 worst namespaces/classes, finding summary, and actionable hints.

Supports `--namespace` and `--class` for drill-down (filtering worst offenders). Handles edge cases: scoped reporting (findings filtered to changed files), missing metrics, single file (no namespace section), zero findings, narrow terminals (no bars).

ASCII fallback with `QMX_ASCII=1` env variable.

### TextFormatter

**Name:** `text` | **Default grouping:** `none`

Compact, parseable text output (one line per finding). GCC/Clang-compatible format.
Supports ANSI colors for severity and summary (auto-detected, disabled with `--no-ansi`).

**Output format:** `file:line: severity[code]: message (symbol)`

Under `--namespace`/`--class` the closing summary line counts the selection
("… in this scope"), names the findings outside it that decide the exit code,
and takes its colour from the whole run; `summary` does the same in its
finding-count line. `--detail=N` selects the worst N by severity, then impact
ranking, before the requested presentation grouping. Unranked findings fall
back to place. `--detail=all` retains every finding.

`Detail\CycleGroups` groups visible events with the same non-null cycle key.
Compact text places each component at its first event, numbers components
within this report and prints the membership list on the first row only.
Each event retains the view, direction and distinct class-pair count.
Compact text never expands observed return paths.

Default detail in text and summary groups ordinary findings by file, including
violations with an observed return path. Allowed components follow, each with
one heading and shared recommendation. Each site keeps its full location,
direction, count and any individual access advice. Membership and directional
counts describe the whole component; only displayed events count towards the
group header. Explicit `--group-by` (including `none`) takes precedence in
both modes; explicit detail repeats the full recommendation per event.
Top issues retain impact order independently of detail grouping.

Detailed text uses `--format=text --detail=all`. `text-verbose` is removed
and refused; it is no longer an alias. Diagnostic, recommendation and accepted
baseline level retain separate meanings in the detailed rendering.

## CLI Options

```bash
# Drill-down (mutually exclusive, works with summary/text/json)
bin/qmx check src/ --namespace='subtree:App\Service' # namespace plus descendants
bin/qmx check src/ --namespace='regex:App\\(?:Service|Controller)(?:\\[^\\]+)*'
bin/qmx check src/ --class=App\\Service\\UserService  # filter by exact FQCN

# Grouping (overrides formatter default)
bin/qmx check src/ --group-by=file      # group by file
bin/qmx check src/ --group-by=rule      # group by rule name
bin/qmx check src/ --group-by=severity  # group by severity
bin/qmx check src/ --group-by=none      # flat list

# Formatter-specific options
bin/qmx check src/ --format-opt key=value

# Disable colors
bin/qmx check src/ --no-ansi
```

## Output Examples

### SummaryFormatter (default)

```
Qualimetrix — 412 files analyzed, 3.2s

Health █████████████████████░░░░░░░░░ 68% Fair

  Complexity      ████████████████░░░░░░░░░░░░░░ 54% Fair
  Cohesion        ███████████████████░░░░░░░░░░░ 63% Fair
  Coupling        ███████████████████░░░░░░░░░░░ 62% Fair
  Typing          ██████████████████████████████ 99% Fair
  Maintainability ██████████████████████░░░░░░░░ 74% Fair

Worst namespaces
  46 App\Metrics\Halstead (3 classes, 29 findings) — Ranking (at or below catalog warning): coupling, complexity
  49 App\Metrics\Complexity (6 classes, 51 findings) — Ranking (at or below catalog warning): coupling

1251 findings (384 errors, 867 warnings) | Tech debt: 63d 5h 35min

Hints: --format=text to see all findings | --namespace='subtree:App\Metrics\Halstead' to drill down | declare architecture views to check module boundaries: qmx man guide modular-monolith-boundaries | --format=html -o report.html for full report
Explain a rule: qmx man rule complexity.ccn
Manual: qmx man · https://qualimetrix.dev
```

### TextFormatter (`--format=text`)

This output comes from `finding-gate/cases/drill-down`, with
`--only-rule=code-smell.eval --workers=0 --no-cache --no-progress --no-ansi`:

```text
src/Cart.php:14: error[code-smell.eval]: eval() usage detected - security risk (Cart::run)
src/Outside.php:11: error[code-smell.eval]: eval() usage detected - security risk (Outside::run)

Qualimetrix dev-main: 2 error(s), 0 warning(s) in 6 file(s)
Analysis complete: 6 analyzed, 0 generated file(s) excluded.
Technical debt: 30min
Explain a rule: qmx man rule code-smell.eval
Manual: qmx man · https://qualimetrix.dev
```

## Implemented Formats

| Format     | Name         | Description                                                   | Integration                |
| ---------- | ------------ | ------------------------------------------------------------- | -------------------------- |
| Summary    | `summary`    | **Default.** Health overview + worst offenders                | CLI                        |
| Text       | `text`       | Compact human-readable text output                            | CLI                        |
| JSON       | `json`       | Summary-oriented JSON (health + findings)                     | AI agents, CI/CD           |
| Checkstyle | `checkstyle` | Checkstyle XML for CI systems                                 | Jenkins, SonarQube         |
| SARIF      | `sarif`      | SARIF 2.1.0 for static analysis                               | GitHub, VS Code, JetBrains |
| GitLab     | `gitlab`     | Code Climate JSON for GitLab MR                               | GitLab CI                  |
| Metrics    | `metrics`    | Raw metric values for all symbols                             | Dashboards, cross-tool     |
| GitHub     | `github`     | GitHub Actions workflow-command annotations                   | GitHub Actions             |
| Health     | `health`     | Text table of health dimensions with scores and decomposition | CLI                        |
| Html       | `html`       | Interactive treemap report with D3.js                         | Browser, CI artifacts      |
| Suppressed | `suppressed` | Machine-readable composition of what was suppressed and why   | Auditing, CI               |

## Incomplete inheritance-depth measurements

`Report::$inheritanceDepth` captures `InheritanceDepthCompleteness` once from
exact class declaration metric bags. An unresolved measured depth is a
`lower-bound`; an unresolved declaration without numeric depth is
`absent-depth`. Exact depths and declarations without collected unresolved
facts contribute neither group. Counts cover distinct canonical exact subjects;
each nonempty group carries up to five sorted unique examples, retaining
physical files and declaration ordinals. The projection describes collected
measurements across the run, independently of rule activation, finding
selection, thresholds, severity, debt and project scope. It is not a rule
abstention or an authored computed-value outcome.

JSON and the HTML payload publish `inheritanceDepthOutcomes` as a list of
`{status, count, examples}` groups, empty when no incomplete DIT was collected.
HTML also shows a visible status banner. SARIF publishes a note under
`QMX-INHERITANCE-DEPTH-INCOMPLETE`, with the same groups in notification
properties, without adding a result or failing execution. Text, summary and
health render the shared bounded explanation, including empty finding and
health reports. Quiet structured output retains the metadata without relying
on logger diagnostics. Checkstyle and GitLab have no metadata seam for this
projection and retain only their ordinary finding entries. Raw metrics retain
the existing `design.dit` and `design.dit-unresolved` evidence.

## Project policy coverage

`RuleAbstentionNarrator` and `JsonFormatter` read the same frozen policy answers.
JSON adds `policy` only for declared obligations. Its `obligations` list retains
reasons and breach references outside the finding limit and drill-down selection.
`evidence` carries root exceptions or live direction answers, including
observed sites. Only skipped directions publish `declaration`, the selection,
grant and optional reserve copied before filtering. Keep it separate from
runtime evidence: it carries no verdict. Long direction selection causes
refer to the full producer record in the suppressed format's `notRun`.

## JsonFormatter

**Name:** `json`

Summary-oriented JSON for AI agents, CI/CD, and programmatic consumption. Includes health scores, worst offenders, and every finding unless `violations=N` caps the list. Every successful report also includes `computedMetricOutcomes`, empty when no authored value is absent, and `abstentions`, empty when no selected population member was left unjudged. Example:

```json
{
  "meta": { "version": "<qmx version>", "package": "qmx", "timestamp": "...", "docs": "https://qualimetrix.dev", "llmsTxt": "https://qualimetrix.dev/llms.txt" },
  "summary": { "filesAnalyzed": 342, "violationCount": 47, "errorCount": 12, "warningCount": 35, "techDebtMinutes": 270, "debtPer1kLoc": 5.4 },
  "outOfScope": null,
  "computedMetricOutcomes": [],
  "abstentions": [],
  "health": { "complexity": { "score": 65, "label": "Fair", "threshold": { "warning": 50, "error": 25 }, "coverage": { "state": "measured", "measured": 2263, "eligible": 2263, "ratio": 1.0, "unit": "callables", "basis": "complexity.ccn.count", "reason": null }, "decomposition": [...] } },
  "worstNamespaces": [{ "symbolPath": "App\\Payment", "healthOverall": 31, "reason": "Ranking (at or below catalog warning): cohesion, complexity" }],
  "worstClasses": [{ "symbolPath": "App\\Payment\\PaymentService", "file": "src/...", "healthOverall": 28, "metrics": {...} }],
  "violations": [{ "file": "src/...", "line": 42, "symbol": "...", "namespace": "App\\Service", "rule": "complexity.ccn", "code": "complexity.ccn", "severity": "error", "message": "...", "metricValue": 15, "threshold": 10, "acceptedLevel": null }]
}
```

**`meta`:** `docs` and `llmsTxt` come from `Core\ProductIdentity`; no formatter
spells a documentation address itself. `suppressed` publishes the same block,
and `directives`, `baseline:rename-channels` and the `snapshot:*` commands
open successful JSON responses with it.

**Options:** `--format-opt=violations=all|0|N` (default: all), `--format-opt=top=N` (default: 10 offenders). An unparsable value is refused with exit code 3 before the analysis runs; the grammar of every key is `FormatOptions\FormatOptionValue`. `limit` sets the same value as `violations` (with `0` meaning no cap), and `FormatOptionValue::spellingsOf()` says so: the command line refuses both together, or `limit` beside `--all`, and `JsonFormatter` treats receiving both as a wiring defect. A capped list selects severity, then impact ranking, before presentation grouping; unranked findings fall back to place. `--detail` shows findings (default limit: 200, `--detail=all` for unlimited). `--namespace`/`--class` filters findings and worst offenders; the `summary` section keeps its keys under a selection — a selection being a report whose `outOfScope` is set, the one fact the `outOfScope` key publishes too — and counts only the selection, with `debtPer1kLoc: null` (the selection's debt over the whole project's LOC would mix two scopes). `coverage` always states whether the result is complete; policy and health results from an incomplete run are not authoritative.

**`violationGroups`:** dictionary keys use total SourceBytes percent encoding,
including a literal `%` as `%25`, keeping byte-distinct groups separate.
Decode a key with `rawurldecode`; `file` remains display text.

**`message` / `recommendation`:** the finding's message and its optional recommendation, under the same two keys in `violations` and `topIssues` (see `Publication\Structured\FindingRecord`).

**`outOfScope`:** always present. `null` without `--namespace`/`--class`; under a selection, `{violationCount, errorCount, warningCount, infoCount, identities}` of the run's findings the selection left out, zeroes when it left none. The exit code is resolved over `summary` and `outOfScope` together. `metrics` publishes the same count names and identities; `sarif`, `github` and `html` add one diagnostic entry under `drill-down.out-of-scope` only when something lies outside (see `DrillDown\OutOfScopeFindings`). `gitlab` and `checkstyle` have no entry that is not a finding to their consumer, so `FormatterInterface::FORMATS_WITHOUT_PARTIAL_VIEW_NOTICE` names them and the command line refuses a selection under them. `suppressed` describes the whole run and refuses either selector before analysis.

Namespace drill-down selects a file finding when any namespace in its captured
file membership matches the selector. A namespace block can select the finding
even without a measured declaration. Empty membership and a missing repository
use the same global reporting fallback. A declaration
finding keeps its declared namespace even in a multi-namespace file. Class
selection never selects a file aggregate. Binding counts retain their existing
namespace and ranked-offender universe.

An ambiguous class binding carries its exact declaration identities, declaring
file count and a sorted list of files containing exactly one matching declaration.
The Console adapter names up to five of those files when suggesting narrower
analysis, with a count of any remaining choices; otherwise it explains that
file selection cannot make the logical class exact.

**`projectScope`:** always has
`{state, uncoveredAutoloadTargets, unjudgedChannels, unjudgedValues, reasons}`.
`state` remains `covered`, `narrowed`, `unknown` or `unmeasured`; the pipeline's
final measured judgement, rather than this enum alone, answers declaration
absence and selector/path completeness separately. Missing observed PHP, authored
PHP removal, generated removal and uncertain denominator are named causes.
`ReportProjectScope::measured` also projects the main rule population's
withheld namespace limits. Installed origin never withholds a limit. Their channels
appear only if at least one selector was withheld and none was judged.

Each published skipped value has `{channel, option, pattern}`.
`unjudgedChannels` lists channels with no judged value; a partially judged channel
can be absent while its skipped values remain named. This now holds for
`suppression.unmatched-namespace` too: removed code (excluded PHP, generated files)
leaves a literal value judged when it cannot declare that namespace, so the channel
is absent from `unjudgedChannels` once one of its values was judged.
The directive audit computes no suppression values and still names it. The six
other namespace-claim channels stay all-or-nothing. A file that failed analysis leaves
every namespace value unjudged, so the channel is named again when none was judged. Reasons retain
flat named cause fields even on a `covered` run. Namespace location still uses
accepted PSR-4 facts independently of state. Human wording names unjudged
channels even when state is `covered`: path coverage alone does not judge every
channel. SARIF (`QMX-RUN-PROJECT-SCOPE`), GitHub (`run.project-scope`), HTML
and human formats name the first three skipped values and count the rest.
`json`, `metrics` and `suppressed` retain every skipped value in the scope object.
`gitlab` and `checkstyle` have no diagnostic entry because their consumers
treat every entry as a finding.
Auxiliary install issues explain ancestry limits without changing main-project
coverage. An `omitted-composer-root` reason retains `cause` and `visitedLevels`.
Its `candidate`, `startDirectory` and `lastDirectory` are published only when
inside the project, relative to its root. An absent main manifest contributes no
omitted-root reason. `coverage.excluded` counts named authored entries separately from
`discovered`: analyzed PHP plus generated-excluded PHP plus selected failed
terminal entries. Named exclusions are outside that sum; failures may name
directories, links or special entries rather than PHP files. A complete
intentionally empty run and an incomplete run remain distinct; failure has
priority and its policy/health result is not authoritative.
Text, summary and health name the first ten failed paths in report order, then count
the remainder. The published prose path encoding keeps those names readable
even when a filesystem path contains bytes outside UTF-8.

**`configurationDiagnostics`:** always present, `[]` when the configuration drew no warning. Each entry is `{message, source}`: the warning as `check` also prints it on stderr, and `source` every layer it is about, lowest precedence first, each as the refusal envelope's `source` entries are — `{kind, name, imported_by}`. The entries arrive already published (`Infrastructure\Console\ConfigurationInputAdapter::publishedDiagnostics()`), so `Reporting` does not read the configuration document.

**`invalidUtf8Replaced`:** appears only when source strings required repair
and counts repaired strings. Invalid bytes display as `%XX`. Structured repairs
also escape literal percent signs in a malformed string; valid strings stay
unchanged. Prose preserves literal percentages and counts the whole repaired
body once. Every format reports a positive count on stderr. JSON, metrics,
suppressed and HTML retain their native marker; SARIF uses a tool
notification. GitLab and Checkstyle emit no synthetic repair finding.
SARIF `uri` encodes the original path bytes, so `%FF` remains an invalid byte
address and literal percent becomes `%25`. Display `file` is not exact identity;
use canonical `subject`, whose components also escape reserved separators.

**`acceptedLevel`:** `null` when no accepted level is available. For a magnitude it carries `{ "shape": "magnitude", "describe": "25", "count": 1 }`; the current value is `metricValue`. A worsened occurrence group carries `{ "shape": "occurrence", "describe": "1 occurrence", "count": 1, "currentCount": 2 }`. Only a measured increase in occurrences includes `currentCount`. Read `baselineVerdict` independently (see [Accepted level and baseline verdict](#accepted-level-and-baseline-verdict)).

**Identity fields:** `symbol` remains the logical/display projection. Stable
machine identity is `channel + subject + optional occurrence + optional edge`:
`subject` is the canonical typed declaration or aggregate subject,
`occurrence` distinguishes semantic evidence within a channel, and `edge`
contains a required logical dependency target plus an optional reference
`type`. A target-only edge is emitted as `{ "target": "..." }`; a typed edge
is `{ "type": "...", "target": "..." }`. JSON ordering and formatter
fingerprints use that tuple, not source line or display text. Target-only
fingerprints therefore differ by target and from a typed edge to the same
target. Established no-edge and fully typed fingerprints remain unchanged.

---

## CheckstyleFormatter

**Name:** `checkstyle`

Checkstyle XML for Jenkins/SonarQube. Every finding is published. A source location
retains its file; an unlocated namespace uses the common containing directory
of its measured declarations, and an unlocated project uses `.`. These directory
anchors use line 1 and do not claim a source line. Baseline audit findings name
the baseline document when it is inside the project. Incomplete-analysis
diagnostics retain their separate `[analysis]` file group. Example:

```xml
<checkstyle version="3.0">
  <file name="src/Service/UserService.php">
    <error line="42" severity="error" message="..." source="cyclomatic-complexity"/>
  </file>
</checkstyle>
```

---

## SarifFormatter

**Name:** `sarif`

SARIF 2.1.0 for GitHub Security, VS Code, Azure DevOps, JetBrains IDEs.

### Level Mapping

| Qualimetrix Severity | SARIF Level |
| -------------------- | ----------- |
| Error                | `error`     |
| Warning              | `warning`   |
| Info                 | `note`      |

### Related Locations

Findings with `relatedLocations` (e.g., code duplication findings pointing to other occurrences) are rendered as SARIF `relatedLocations` entries. This provides clickable cross-references in GitHub Code Scanning, VS Code, and JetBrains IDEs.

### Rule Descriptors

`SarifRuleCollector` carries no description or documentation-URL table of its
own: both are derived per finding code from
`Analysis\Finding\Contract\ChannelPresentationInterface`, which joins the
channel to its producing rule's own description
(`RuleInterface::getDescription()`) and declared documentation page
(`RuleDocsPageReader`). A code no channel carries — including a configured
computed metric whose own description is blank — falls back to a humanised
rendering of the code and the repository URL rather than throwing. This
replaces hand-kept `match` and category-prefix tables, which had drifted from
the rules they duplicated. A presented channel's `helpUri` is
`ProductIdentity::docsPageUrl()` of its declared page;
`SarifRuleCollector::FALLBACK_HELP_URI` is the repository URL used for the
fallback, and is deliberately not the tool's `informationUri`.

### Tool Descriptor

`tool.driver.informationUri` is the documentation site
(`ProductIdentity::docsUrl()`), and `tool.driver.properties.llmsTxt` is the
agent-facing index. The index address sits in the `properties` bag because the
SARIF schema closes `toolComponent` to keys it does not define;
`SarifSchemaValidationTest` holds both halves of that.

### GitHub Actions Integration

```yaml
- name: Run Qualimetrix
  run: bin/qmx check src/ --format=sarif > results.sarif

- name: Upload SARIF results
  uses: github/codeql-action/upload-sarif@v2
  with:
    sarif_file: results.sarif
```

Results will appear in **Security** -> **Code scanning alerts**.

---

## GitLabCodeQualityFormatter

**Name:** `gitlab`

Code Climate JSON for GitLab MR. Uses fingerprinting for tracking fixes.
Every finding is published. Source locations retain their files; namespace
and project aggregates use the same truthful directory anchors as Checkstyle.
A directory anchor satisfies the string path schema but does not link to a source
line in the GitLab UI. The description names the namespace where applicable.
Baseline audit findings use the baseline document path inside the project;
analysis failures keep their real paths.

### Severity Mapping

| Qualimetrix Severity | GitLab Severity |
| -------------------- | --------------- |
| Error                | `critical`      |
| Warning              | `major`         |
| Info                 | `info`          |

### GitLab CI Integration

```yaml
code_quality:
  stage: test
  script:
    - bin/qmx check src/ --format=gitlab > gl-code-quality-report.json
  artifacts:
    reports:
      codequality: gl-code-quality-report.json
```

Results will appear in the **Code Quality** tab with inline comments in the MR.

---

## MetricsJsonFormatter

Each declaration has its own exported record, addressed by `subject`; `name`
may repeat. Classes use declaration metric views, including logical graph
inputs. Namespace and project records have `file: null` and `line: null`.
The HTML class node uses the same subject as its navigation id, keeping
same-name declarations independently selectable.

`MetricsJsonFormatter` and `HtmlTreeBuilder` select scalar keys with
Measurement's `PublicMetric::accepts()`. `PublishedNumber` preserves integers
and finite floats and maps non-finite values to `null` before encoding.
The metrics JSON export omits subjects with no public keys.

**Name:** `metrics`

Exports raw metric values for all symbols (methods, classes, namespaces, files) as JSON. Unlike `json` which outputs findings, this formatter outputs the actual metric data collected during analysis — useful for cross-tool comparison, metrics analysis, and custom dashboards.

### Output Structure

```json
{
  "version": "2.0.0",
  "toolVersion": "0.26.0",
  "package": "qmx",
  "timestamp": "2025-01-15T10:30:00+00:00",
  "docs": "https://qualimetrix.dev",
  "llmsTxt": "https://qualimetrix.dev/llms.txt",
  "symbols": [
    {
      "type": "method",
      "name": "App\\Service\\UserService::calculateDiscount",
      "subject": "declaration:callable:App\\Service\\UserService::calculateDiscount@src/Service/UserService.php",
      "file": "src/Service/UserService.php",
      "line": 42,
      "metrics": {
        "complexity.ccn": 25,
        "complexity.cognitive": 18,
        "complexity.npath": 128,
        "size.loc": 45
      }
    }
  ],
  "summary": {
    "filesAnalyzed": 42,
    "filesSkipped": 0,
    "duration": 1.234,
    "violationCount": 3,
    "errorCount": 2,
    "warningCount": 1,
    "infoCount": 0
  }
}
```

The root plays the role `json`'s `meta` plays, but `version` here is the export
format's own version and `toolVersion` the tool's. So only `docs` and `llmsTxt`
are added from `ProductIdentity`; merging its identity block wholesale would
overwrite `version` with the tool version.

### Usage

```bash
bin/qmx check src/ --format=metrics > metrics.json
```

---

## SuppressedFormatter

**Name:** `suppressed`

Machine-readable composition of what a run held back from its report and why
— a format of its own rather than a section of `json`, so an ordinary `check`
payload never changes shape for a feature it did not ask for. Reads
`Report::$selection->suppressionComposition` (built by
`FindingProjection\SuppressionCompositionBuilder`), never the finding list
every other formatter reads.

The composition is a multiset over mechanism x finding across eight
mechanisms — the five global stages, two per-rule exclusion-ledger halves
and final produced-finding selection — not a set of findings: a finding removed
by more than one mechanism appears once per mechanism, so `byMechanism`
counts do not sum to a distinct-finding total. A separate `neverMatched` list
publishes configured suppressors (a path/namespace pattern, a per-rule
exclusion) that matched nothing this run.

Path and namespace suppressors reach this projection as bound `PathPattern` and
`NamespacePattern` values. Their output is the stable authored `kind:value`
definition, never the implementation's rendered PCRE string.

Each `suppressed` entry carries the identity the `json` report publishes
(`channel` — spelled here as the finding code —, `subject`, `occurrence`,
`edge`), so a suppressed record can be joined to a published one by machine,
and both texts under the keys `json` uses (`message`, `recommendation`). It
deliberately omits the measurement fields (`metricValue`, `threshold`,
`techDebtMinutes`, `acceptedLevel`): the format audits what held a finding back,
and the identity is what reaches the finding's own record. The document
carries `coverage` like every other format, so a suppression audit of an
incomplete run says it is incomplete. A report without a composition is a
wiring defect and fails, rather than publishing "nothing was suppressed".

### Capture

Selecting this format arms the same per-rule ledger capture `--show-suppressed`
arms on the text surface (`RuntimeConfigurator`): the two routes never
disagree, and `format: suppressed` in `qmx.yaml` triggers capture exactly as
`--show-suppressed` does.

### Usage

```bash
bin/qmx check src/ --format=suppressed > suppressed.json
```

---

## Adding a New Formatter

### Steps

1. Create a `*Formatter.php` class in `src/Reporting/Formatter/`
2. Implement `FormatterInterface` (methods: `format(Report, FormatterContext)`, `getName()`, `getDefaultGroupBy()`)
3. Reading a `--format-opt` key? Also implement `FormatOptionKeysInterface` and
   declare it — an undeclared key is refused before your formatter ever runs
4. Use it: `bin/qmx check src/ --format=myformat`

**Automatic registration:** the class will be registered via `FormatterCompilerPass` — no need to modify `ContainerFactory`.

### Available Data in Report

```php
$finding->severity      // Severity enum (Error, Warning, Info)
$finding->message       // Use FindingPublication\PublishedFinding for single-slot messages
$finding->explainedRecommendation()  // ?string — human-readable advice for a selected record
$finding->threshold     // int|float|null — threshold that was exceeded
$finding->ruleName      // Rule name
$finding->code // Stable finding code for identification
$finding->symbolPath    // SymbolPath object
$finding->location      // Location object (file, line); check isNone() for architectural findings
$finding->metricValue   // int|float|null
$finding->acceptedLevel // ?AcceptedLevel — stored cap for worsened or not-compared groups
$finding->baselineVerdict // ?string — worsened / not-compared / no-entry
$finding->uncomparedReason // ?string — scalar comparison reason

$report->findings       // list<Finding>
$report->filesAnalyzed    // int
$report->errorCount       // int
$report->warningCount     // int
$report->duration         // float (seconds)
$report->healthScores     // array<string, HealthScore> — per-dimension health scores
$report->worstNamespaces  // list<WorstOffender> — complete captured namespace offenders
$report->worstClasses     // list<WorstOffender> — complete captured exact-class offenders
$report->techDebtMinutes  // int — total remediation time
$report->debtPer1kLoc     // ?float — debt density (minutes per 1K LOC)
$report->topIssues        // list<RankedIssue> — top findings by impact score
$report->coverage         // ?ReportCoverage — discovered/analyzed/generated/failed verdict
$report->projectScope     // ?ReportProjectScope — covered/narrowed/unknown/unmeasured with source reasons
$report->configurationDiagnostics // list<{message, source}> — warnings about the accepted configuration
$report->computedMetricEvaluation // ComputedMetricEvaluationSummary — bounded authored absence groups
$report->inheritanceDepth // InheritanceDepthCompleteness — collected incomplete DIT groups
```

A health score's coverage is published alongside the score, and every
surface that shows a score shows it: `json` and the HTML payload
(`summary.healthCoverage`) carry the full record, `--format=health` a `Coverage`
column on every row including `overall` and at every terminal width, and the
default `summary` one dimmed line per dimension. The HTML viewer's own
rendering of that payload lives in `html-report/`.

Health coverage has three explicit states: `measured`, `not-measured` and
`not-applicable`. A positive eligible population with no measured participating
input reports 0/N as not-measured; no applicable population carries a reason.
Numeric zero remains a measured input. Missing decomposition values are null
and are branched before numeric sanitization, formatting or target comparison.
Enabled builtin project dimensions remain visible with a nullable score;
disabled dimensions are omitted. Selected class and namespace scores remain
local to that subject and never fall back to a project score.

The JSON `health` object describes coverage and decomposition of the selected
effective formula. An authored constant cannot borrow the inputs of a builtin
with the same name. PHP also prepares project decomposition and coverage for
the HTML payload (`summary.healthDecomposition` and `summary.healthCoverage`);
the viewer renders them without evaluating formulas in JavaScript.

JSON absence records contain `metric`, `level`, `missingKeysCount`,
`noValueCount`, `missingKeys` and `subjects` (canonical exact identities).
Text, summary and health render bounded lines from the same immutable summary,
including before the no-health early return and without logger output.

`ReportCoverage` is the Reporting-layer projection of the pipeline's canonical
coverage state. Every formatter must preserve a useful payload for zero files and
must make incomplete analysis machine-detectable.

CoverageNarrator is the Reporting contract for the human coverage sentence.
`BaselineRun`, snapshot export's `ExportDocument` and `DirectiveAuditPresenter`
construct `ReportCoverage` and reuse that sentence for complete intentionally
empty results. Export also uses it to explain incomplete evidence.

## Accepted level and baseline verdict

`Finding::$acceptedLevel` can accompany a measured breach or a present
incomparable group. `baselineVerdict` and nullable scalar `baselineReason`
provide the judgement: `worsened` promotes to Error, `not-compared` keeps normal
severity, `no-entry` means no recognised identity, and null marks unjudged
findings. For occurrence breaches `acceptedLevel.currentCount` is measured
before selection; a single member cannot tell the size of its group.

`FindingPublication\AcceptedLevelNarrator` renders accepted/current breach values or the explicit
not-compared reason. Text/detail, Summary/detail, Checkstyle, GitLab, GitHub and
SARIF carry that narration. JSON and HTML carry structured acceptedLevel,
baselineVerdict and baselineReason; the HTML viewer also marks `no-entry`. The `baseline` block counts entries before selection.
Metrics, Health and Suppressed do not publish this baseline audit.

`EntryBinding\UnusedEntryAudit` emits `baseline.unused-entry` project-level
Warnings for stale and inert entries after the full ceiling and before Git
projection. The rule's remediation estimate is 5 minutes. Audit findings never
enter the measured set, capture or accept-new; authored path/namespace
suppression and Git projection cannot hide them. When unselected, stderr reports
counts only. Uncompared entries likewise produce count diagnostics, not path dumps.
Eight finding formats publish the audit: Text, JSON, SARIF, GitHub, HTML,
Summary, Checkstyle and GitLab; Metrics, Health and Suppressed retain
their own subjects. All eleven preserve the ordinary failure policy: an isolated
audit warning exits 0 by default, with `--fail-on=error` or `none`, and 1 with
`--fail-on=warning` or a `fail_on` map naming the channel. Incomplete analysis has priority and exits 4.

## Formatter Comparison

| Characteristic          | Summary | Text   | JSON    | Checkstyle        | SARIF        | GitLab | GitHub         | Metrics | Health | Html            | Suppressed |
| ----------------------- | ------- | ------ | ------- | ----------------- | ------------ | ------ | -------------- | ------- | ------ | --------------- | ---------- |
| **ANSI Colors**         | Yes     | Yes    | No      | No                | No           | No     | No             | No      | Yes    | No              | No         |
| **Health overview**     | Yes     | No     | No      | No                | No           | No     | No             | No      | Yes    | Yes             | No         |
| **Grouping**            | No      | No     | No      | No                | No           | No     | No             | No      | No     | No              | No         |
| **Readability**         | High    | High   | No      | No                | No           | No     | No             | No      | High   | Visual          | No         |
| **CI/CD integration**   | No      | No     | Generic | Jenkins/SonarQube | GitHub/Azure | GitLab | GitHub Actions | Custom  | No     | CI artifacts    | Auditing   |
| **IDE support**         | No      | No     | No      | Limited           | VS Code/JB   | No     | No             | No      | No     | No              | No         |
| **PHPMD compatibility** | No      | Full   | No      | Full              | No           | No     | No             | No      | No     | No              | No         |
| **Fingerprinting**      | No      | No     | No      | No                | Yes          | Yes    | No             | No      | No     | No              | No         |
| **Output**              | STDOUT  | STDOUT | STDOUT  | STDOUT            | STDOUT       | STDOUT | STDOUT         | STDOUT  | STDOUT | File (--output) | STDOUT     |

### Choosing the Right Format

- **CLI usage (overview)** -> `summary` (default)
- **CLI usage (compact findings)** -> `text`
- **CLI usage (detailed)** -> `text --detail`
- **Generic CI/CD** (GitLab CI, CircleCI, Travis) -> `json`
- **Jenkins / SonarQube** -> `checkstyle`
- **GitHub** -> `sarif`
- **GitLab** -> `gitlab`
- **VS Code** -> `sarif`
- **JetBrains IDE** -> `sarif`
- **Custom dashboards / metrics analysis** -> `metrics`
- **Health scores (terminal)** -> `health`
- **Visual exploration / stakeholder reports** -> `html`
- **Auditing what a run suppressed** -> `suppressed`

## HealthTextFormatter

**Name:** `health` | **Default grouping:** `none`

Text-based health report for terminal output. Renders a table of health dimensions with scores, status labels, and threshold info, followed by decomposition details showing each contributing metric and the share of the subject the score was computed over. Supports ANSI colors and adapts to narrow terminals.

Supports `--namespace` and `--class` for drill-down (filtering to specific scope).

---

## HtmlFormatter

**Name:** `html`

Self-contained interactive HTML report with D3.js treemap visualization. All CSS, JS, and data are embedded in a single file — works offline, easy to share.

### Features

- **Treemap** — namespace hierarchy colored by health score (blue = healthy, red = unhealthy)
- **Drill-down** — click namespaces to explore deeper
- **Detail panel** — health bars, worst offenders, metrics table, findings
- **Metric selector** — switch coloring between health scores (complexity, cohesion, coupling, etc.)
- **Search** — find namespaces and classes by name
- **URL hash navigation** — deep linking via `#ns:App/Payment`, `#cl:App/Service`
- **Dark mode** — adapts to system preference
- **Partial analysis warning** — banner when using scoped reporting (e.g., `--report=git:staged`)

### Usage

```bash
# Generate HTML report (recommended: save to file)
bin/qmx check src/ --format=html --output=report.html

# Also works with stdout (but warns on TTY)
bin/qmx check src/ --format=html > report.html
```

### Architecture

- `HtmlFormatter` — implements `FormatterInterface`, orchestrates assembly
- `Html/HtmlTreeBuilder` — builds namespace hierarchy from `MetricRepositoryInterface`; namespace and class node construction stay in private methods on the same builder, preserving repository order and exact declaration subjects.
- `Html/HtmlTreeNode` — mutable VO for tree construction
- `Html/HtmlFindingPartitioner` — puts every finding on exactly one node: a
  callable or class finding on its class, a global function or namespace
  finding on its namespace, a file finding on the one class its file declares
  when the file opens only that class's namespace, or else on the namespace `FindingNamespaces` attributes it to (several
  namespaces: their deepest common one), and anything without such a node (a
  project finding, a namespace with no node) on the nearest enclosing node, the
  project root at the latest. So
  `summary.totalViolations` and the root's `violationCountTotal` count the same
  findings, and the root's `debtMinutes` is the report's debt bottom-up. A
  finding the partitioner cannot place fails the run instead of disappearing.

The template placeholders (`__CSS__`, `__DATA__`, `__D3_JS__`, `__APP_JS__`)
are substituted in a single pass, so a symbol spelled like a placeholder stays
a value in the data.

The browser program that renders the report is **not** under `src/Reporting/`.
It lives at `html-report/` in the repository root — an npm project with its own
build and test toolchain, outside the PSR-4 autoload root.
`HtmlFormatter` reads four files from there at run time: `report.html`,
`report.css`, `dist/report.min.js` and `dist/d3.min.js`. See
[html-report/README.md](../../html-report/README.md) for its structure.

**Project metadata and footer:** `HtmlProjectMetadata` assembles the `project` key
of the report data (`name`, `generatedAt`, `qmxVersion`, `scopedReporting`,
plus `docs` and `llmsTxt` from `Core\ProductIdentity`). `name` is
`--format-opt=project-name`, else the `name` of the analysed project's
`composer.json`, else its root directory's name — never the Composer runtime's
root package, which under a phar, a global install or a qmx checkout is qmx
itself. It reads metadata through the same invocation
`ComposerManifestReaderInterface` as configuration and scope, including absent
or invalid snapshots; it does not decode the file independently.
`HtmlTreeBuilder` receives an instance of `HtmlProjectMetadata`.
The browser program's
footer reads this object and renders `docs` and `llmsTxt` as links beside the
existing generated-date and version line, so the same values that reach every
other output channel also reach the HTML report — JavaScript cannot read a PHP
constant, so this is the only path.

### JS Build Pipeline

```bash
composer install:js   # npm ci, first time only
composer test:js       # vitest unit tests
composer build:js      # produces dist/report.min.js + dist/d3.min.js
cd html-report && npm run dev   # vite dev server with HMR (uses dev.html)
```

---

## Planned Formats

Possible extensions:

- **Markdown** — for documentation and PR comments
- **JUnit XML** — for integration with test frameworks

## Selection audit

The suppression composition has eight mechanisms, adding `selection` to the
seven existing mechanisms. Only actually produced findings removed by final
publication selection enter that multiset and its byMechanism counts.
`SuppressionComposition::notRun` separately records producers that never ran:
producer, reason (`disabled` or `filtered`), decisive statement and layer. It is
metadata, not fabricated findings, and contributes no suppression count.
Drill-down and formatter truncation remain presentation operations; neither is
selection. Capture and output use the same committed options/enablement snapshot.
DoD preserves produced-removal identity and empty/not-run separation.

## Locality

Reporting owns output projection and formatter composition, not feature state.
It consumes named capability contracts and resolves its immutable output and
finding-projection values from declared resolved document sections: the output
format and configured suppressions. `configurationDiagnostics` already arrives
from Console as a published value. Delivery adapters remain in Infrastructure.
Keep formatter tests, templates, and documentation with their Reporting subject,
and keep runtime values with their named owners.

Prose formatters produce Unicode. At publication, `ProseText` escapes invalid
UTF-8 bytes with Core's SourceBytes and counts the body as one repaired string.
ASCII mode replaces only the closed product glyph table. It also replaces the
same glyph sequence inside a source identifier or path: the completed body no
longer retains that provenance. Unicode mode preserves such valid characters.
Other Unicode letters, such as Café, remain intact in either mode. Structured
formatters keep their own encoders and canonical identities.

`RuleAbstentionNarrator::lines(Report)` and `verboseLines(Report)` are the shared
Text, Summary and Health routes for incomplete rule populations, including an
empty findings or health-data report. Normal prose indicates only real missing
evidence, with counts separated by affected unit. Kind/name boundaries,
configured minimums and flags, and defined metric absence do not trigger it.
Architecture without configured layers has no population to judge. Verbose prose adds the
producer, channel, level, first failed gate, reason and bounded examples of
each group. These are judgement counts, not globally unique symbol counts.
The formatter context carries console verbosity through copied contexts;
quiet, silent and file publication retain the normal output policy. Native
prose publication repairs invalid source bytes after narration.

## Offender selection and display limits

Reports retain complete namespace and exact-class offender lists from one
Health snapshot. JSON and summary select candidates from those lists, apply
the shared score/density comparator, then apply `top`. Namespace selectors
form a union and the internal class selector preserves every matching exact
declaration. JSON and summary `--class` require one exact declaration for the
separate class health heading; duplicate logical names refuse with exit 3.
A namespace selection retains all those exact offender records. Class offender
drill-down reuses captured records without rebuilding or
intersecting them with a later finding filter.

Offender symbol and file derive from the required exact subject. Namespace
aggregate records have no file; class records retain their declaration file.
In summary's `Worst classes` list, a logical name repeated in the full ranked
list receives a `(<file>)` suffix, or `(<file>#<n>)` for later declarations
in the same file. The first declaration in each file omits the ordinal. The suffix
reuses `DeclarationPath::toCanonical()` file and ordinal encoding.

`rank-by=score` is the default; `density` sorts findings per 100 LOC descending.
`count` refuses with exit 3. Summary colors consume each record's resolved
overall threshold pair. Remaining-count advice uses the full selected total
and `--format-opt=top=<total>`. Namespace class counts are subtree counts,
published as `size.class-count.sum`; component `healthScores` excludes overall.
HTML orders its local children by score, name and exact node ID, displays up
to ten and names the full local available population.

Report severity counts are derived from its published findings. Health enrichment is one
`ReportHealth` value applied with `Report::withHealth()`; enriching a report preserves
its coverage, population, source diagnostics and suppression evidence.

`FormatterInterface::needsMetrics()` declares the minimum for each format.
Summary, text and JSON can render declaration-only results. Output options
may still require full measurement. All other formats require metrics.
`ReportBuilder::build()` accepts the actual reason for skipping metrics.
It retains file namespace membership and the namespace tree, and withholds
the numeric repository. `ReportHealth::metricsNotCollectedReason` distinguishes
that decision from a synthetic report without a repository. Debt minutes
come from findings; health, impact ranking and debt per thousand lines are
unavailable when metrics were skipped.
