# Computed Metrics

## Subject and boundary

`Analysis\Evidence\ComputedMetrics` owns formula-defined metrics and their
run-scoped definition lifecycle. It resolves the ordered configuration
document, validates and orders definitions, evaluates formulas after
Measurement aggregation, and emits threshold findings through `ComputedMetricRule`.
There is no process-global definition holder.

One rule class serves seven producers, not one. The six built-in health
dimensions each publish under their own name (`health.complexity`,
`health.cohesion`, `health.coupling`, `health.typing`, `health.maintainability`,
`health.overall`) because that set is closed at container-build time; every
user-defined metric publishes under the shared `computed`, because its name
comes out of someone else's `qmx.yaml` and cannot be validated by the stage
that validates that configuration. A producer here is therefore not in
bijection with a rule class — see
`Contract/Finding/ComputedMetricChannelFamily` for the declared names and the
`producerFor()` arbiter, and `ComputedMetricProducerOptions` for why the rule
asks per-definition options rather than one shared `enabled` flag.

`Health` is a distinct child owner. It owns the six built-in health dimensions,
score/decomposition semantics, contributor ranking, namespace drill-down, and
human explanations. Reporting owns only report assembly and output projection;
it consumes immutable Health contracts and never imports Health internals.

`Metadata` answers two questions that share no data, and holds a class for
each: `HealthDecompositionCatalog` says which metrics a score is made of and
under which keys they are published, `HealthDimensionCatalog` says how a
dimension is worded. They were one class while the decomposition was a single
flat list; once it had to answer per level, the product's own god-class rule
said the class held two subjects.

A decomposition answers per symbol level, because the formulas do: the project
coupling score uses outgoing-only Form B with project Ce aggregates and
eligible-type-weighted own distance, while the namespace score has its own
outgoing formula, and a single list described the wrong score at two
levels out of three. `HealthDecompositionCatalog::inputsFor()` resolves the project
level from the namespace one exactly where `ComputedMetricDefinition`
inherits the namespace formula, and the metadata projection ships every level
resolved so the HTML report picks by the node's own level. Which class dragged a
parent score down is a separate question with a separate list — the contributor
keys — and the two must not be conflated.

Namespace and project cohesion apply the class pure-method correction to the
published means: `cohesion.pure-method-count.avg` and
`cohesion.tcc-method-count.avg` accompany TCC/LCOM averages. A one-class
namespace has the same score as its class. Means of heterogeneous inputs are
not a mean of class scores, so multi-class containment comparisons remain
diagnostic. Health cohesion accepts any nonempty measured LCOM graph rather
than inheriting the LCOM rule's configurable minimum: one vertex necessarily
gives the LCOM contribution 100 (the whole score is 100 when TCC is absent), and two disconnected vertices without purity adjustment score 40.
These are graph-shape scores, not evidence of enough methods to judge a class's
responsibility split.

Project coupling retains Form B's breadth term, but that term was zero on all
17 calibration projects. Its weight four was a grid-order tie-break, not an
identified corpus effect; on that corpus the penalty used only own distance
and the worst outgoing class. It makes no claim to distinguish ordinary
project breadth below the combined knee four.

Cohesion contributors use one ranking axis for the entire selected scope:
TCC when any candidate has it, including measured zero; otherwise LCOM, with
larger values first. Candidates missing that axis do not enter the ranking.
An unaggregated run with no project metrics has no health projection; its
populations are unknown rather than zero.

Class scores and their inputs are read on exact declaration subjects. Class
aggregate samples and `size.symbol-class-count` count declarations, including
duplicate names. Graph inputs remain logical-name values overlaid on each
declaration, so every class input uses the same declaration population.
Class finding counts and LOC density use that declaration's own findings and
`size.class-loc`, rather than mixing findings of namesakes.

Every input line also declares what it covers: the `.count` its aggregate
already publishes and the population that count is a share of. A score reports
the *narrowest* participating input ratio. An input the run did not measure does
not take part, in every built-in dimension: an absent TCC half does not limit
measured LCOM coverage, nor an absent distance the coverage of measured Ce. The
decomposition still shows the absent input as not measured. When no input is
present, the coverage is 0/N. So a distance measured for one of twenty namespaces
is 5%, and one measured for none leaves the coverage to the other inputs. The class TCC purity term uses
`cohesion.tcc-method-count` as its denominator, matching the public-method
population measured by TCC; `size.method-count` is not that denominator. Selected effective formulas
determine which inputs participate; an authored constant cannot borrow builtin
coverage or decomposition by name. Populations are symbol counts
(`size.symbol-class-count`, `size.symbol-method-count`,
`size.symbol-declaring-namespace-count`), never the `.count` of a
neighbouring metric and never the walk an aggregate makes: a denominator that
is itself a measurement shrinks when that measurement fails and hides the very
gap being reported. The namespace population used to be the tree's leaves — the
exact set `NamespaceToProjectAggregator` visits — so a namespace the walk
dropped left both sides of the ratio and the line read 100%. Where no input is
an aggregate over symbols — `health.overall`, `health.typing`, a class score, a
namespace-filtered subtree — the coverage is an explicit "not applicable" with
a reason, never a zero. Scores are never damped by coverage.

An input line declares only the population; the `.count` is derived from the
line's own key, because it is the sample size of the very aggregate the line
displays. Declared beside the key it was a second spelling of one fact, and a
retargeted key with a stale count published "0 of 168 (0%)" in the tone of a
measurement. An absent `.count` means no input was measured: the aggregator
publishes no key when nothing contributed. A positive population then reports
`not-measured` as 0/N; an empty population reports `not-applicable` with a reason.
Measured coverage uses `measured`. Numeric zero remains a measured value.
Negative, fractional and nonfinite counts or an absent population refuse;
every run writes all three populations from its own symbol list.

Project `coupling.distance-own.avg` is the eligible-type-weighted mean over
measured own namespaces; `.count` counts those namespace samples. A namespace
without applicable distance contributes no sample. A ratio below 100% is not automatically a defect. `namespaces declaring a type`
carries a permanent gap: a namespace of bare enums declares a type but has no
abstractness of its own, so it is in the denominator and in no numerator. Beside
measured namespaces it leaves a visible coverage gap in the score; where no
namespace is measured, the gap shows in the decomposition line. Narrowing the denominator to the
namespaces the aggregate reached would print 100% and hide that gap.

Coverage is published on every surface that publishes a score: `json` and the
HTML payload carry the full record, `--format=health` a `Coverage` column on
every row including `overall` and at every terminal width, and the default
`summary` one dimmed line per dimension. A surface that shows the score and not
the share is a score over an unstated part of the subject.

Enabled builtin project dimensions remain visible with nullable scores when
unmeasured, while disabled dimensions are omitted. Decomposition preserves
expected absent inputs as null with their own coverage; renderers branch before
numeric formatting or target comparison. Selected class and namespace scores
never fall back to a project score. PHP prepares project decomposition and
coverage for HTML detail and hints; the viewer adds no formula evaluator.

Health exclusions remove complete canonical weighted-mean terms, preserving
original weights and term order. Evaluation divides by the participating weight
sum; coefficients are neither rounded nor pre-normalized. Excluding a dimension
from an unsupported authored overall formula refuses with the effective source.

Namespace drill-down receives a bound `NamespacePattern`. `exact` aggregates
only the named namespace; `subtree` and `regex` aggregate every matched
namespace with the same class-count weighting used for report health and worst
classes. Renderers retain the authored selector spelling for diagnostics.

The threshold a builtin decomposition line advertises is the knee its formula term
applies, and nothing else. Both had drifted silently while the catalog
transcribed the constants by hand, so
`HealthDecompositionAgreesWithFormulasTest` now reads the formulas and fails on
disagreement: every shown input must be one its level's formula reads, and every
advertised target must be that formula's own knee. A term whose knee sits on a
blend of several signals advertises nothing per key, and a term with no knee is
declared knee-less and rechecked as such.

## Structure

```text
ComputedMetrics/
├── Contract/                         # subject contracts
│   ├── Configuration/                # runtime configuration and Health exclusion promises
│   ├── Definition/                   # definitions, dimensions, and immutable sourced snapshot
│   │   └── ComputedMetricApplicability.php # selected builtin input policy
│   ├── Evaluation/                   # exact Run and Health ports and published absence values
│   │   ├── ComputedMetricEvaluatorInterface.php # Run evaluation port
│   │   ├── ComputedMetricExpressionInterface.php # Health formula operations
│   │   ├── ComputedMetricEvaluationSummary.php # bounded successful absence groups
│   │   └── ComputedMetricValueAbsence.php      # reason counts, keys, and exact samples
│   └── Finding/                      # computed finding channel family
├── Evaluation/                       # internal formula engine and subject evaluation
│   ├── ComputedMetricEvaluator.php
│   ├── ComputedMetricExpression.php
│   ├── ComputedMetricSubjectEvaluation.php
│   ├── ComputedMetricOutcome.php
│   ├── ComputedMetricReads.php
│   ├── ComputedMetricBranchTrace.php
│   └── MetricLookup.php
├── Configuration/
│   ├── ComputedMetricsSection.php            # the `computed_metrics:` section declared to the document, and where an entry sits in it
│   ├── ExcludeHealthSection.php              # the `exclude_health:` section declared to the document
│   ├── HealthDimensionExclusions.php         # resolved exclusion judgement and source-bound application
│   ├── ComputedMetricEntryKeys.php           # one entry's schema, reporting levels, six health names
│   ├── ComputedMetricValueForm.php          # shared context-free formula and level validation in each writing layer
│   ├── ComputedMetricAuthorship.php          # which layers wrote each metric, for a refusal to name
│   └── ComputedMetricRefusalWording.php      # the words of every refusal about what a value means
├── Finding/
│   ├── ComputedMetricFindingBuilder.php
│   └── HealthThresholdOverrideValidator.php # one finite nonnegative class boundary for builtin health producers
├── ComputedMetricAnalysis.php        # instance-owned catalog and configuration facade
├── ComputedMetricsConfigResolver.php # validated definition resolution
├── ComputedMetricFormulaValidator.php
├── ComputedMetricDependencyGraphCalculator.php
├── ComputedMetricDefaults.php
├── ComputedMetricProducerOptions.php # per-definition `enabled` routed through the producer arbiter
├── ComputedMetricRule.php
├── ComputedMetricRuleOptions.php
└── Health/
    ├── Contract/                     # exact Reporting-facing surface
    │   ├── DrillDown/                # score and worst-class queries
    │   ├── Metadata/                 # immutable metadata projection
    │   ├── Offender/                 # exact offender records, rank mode and namespace selection
    │   ├── Score/                    # score, decomposition and covered-share values
    │   └── Summary/                  # summary value and concrete builder
    ├── Configuration/                # formula exclusion
    ├── Metadata/                     # metric hints, decomposition, dimension wording, facade
    ├── Offender/                     # complete per-report ranking and captured thresholds
    │   ├── OffenderRanking.php       # full namespace and exact-class population
    │   ├── RankedOffenders.php       # complete ranked namespace/class lists
    │   ├── OffenderThresholds.php    # resolved dimension and overall threshold pairs
    │   ├── WorstOffenderBuilder.php  # one exact record from measured evidence
    │   └── HealthReasonBuilder.php   # component reason using captured thresholds
    └── Score/                        # project scores, nullable decomposition, contributors and coverage
        ├── ProjectHealthScoreBuilder.php    # one project dimension's selected formula and evidence
        └── HealthDecompositionBuilder.php   # nullable expected inputs and typing percentages
```

## Lifecycle and phase

`AnalysisRuntimeConfigurator` resolves
`ResolvedComputedMetricDefinitions` from the `computed_metrics` and
`exclude_health` sections of the resolved configuration document before
mutating any owner state. It passes that
immutable value to selector validation, which obtains the exact rule-channel
snapshot. Only after all resolution and validation succeeds does the runtime
replace the ComputedMetrics token and commit the selector snapshot. Run reset
discards the selector snapshot; a failed resolution or validation leaves the
previous stores untouched and the selector static-only.

`AnalysisPipeline` calls `ComputedMetricEvaluator::evaluate()` after
Measurement aggregation and before CircularDependency preparation. Evaluation
reads the replaced immutable definitions/source token, mutates only
`MetricRepositoryInterface`, and owns the `computed` profiler span. It returns
an immutable absence summary, empty when no files or definitions exist. The
private resolver's list query projects the same sourced resolution; runtime
configuration retains the sourced snapshot rather than discarding its writers.

Which absent keys a formula would read as `null` is one query,
`ComputedMetricExpression::missingKeysOf()`, asked against three presence
sets. `ComputedMetricFormulaValidator` asks it with every referenced computed
metric present only at its own `levels:`, so a bare cross-level read is a
configuration refusal before the run. The evaluator preserves this measured-level
refusal for authored formulas using the union of keys the level carries. Per-subject evaluation reads the raw values
before constructing its internal lookup. Authored missing inputs or null results
publish no scalar and enter a bounded summary by metric and level: separate
reason counts, exact missing-key union, and at most three deterministic exact
subject samples. This summary does not depend on logger output. The right side
of `??` counts only where its left side is absent. Every non-null raw input the
selected evaluation actually reads must be a finite number; booleans, numeric
strings and nonfinite values refuse before fallback, coercion or clamping.

A ternary branch, the right side of `and`/`or`, and a fallback run only on a
value the symbol carries. Per symbol, `ComputedMetricBranchTrace` records the
reads and conditional operands reached by one native Expression Language run.
An absent strict read stops before `null` reaches arithmetic or a PHP function;
the remaining unconditional sibling operands are then visited once so a reached
invalid value outranks independent absence. This recovery never enters a branch
the native evaluator skipped or a later index or argument after a failed
`GetAttr` base. The reached-read ledger classifies absence after that same run.
Invalid inputs in operands the evaluation never enters remain unjudged. Only
nullable value positions of `weighted_mean` permit absence; weights and strict
nested operands still require their inputs. The exact enclosing
`clamp(weighted_mean(...), bounds)` preserves an empty mean's null result,
whereas ordinary clamp of null fails. One native evaluation selects branches;
the trace does not replay an argument or control position or run a separate
control probe. Expression Language may evaluate a shared Elvis expression at
two native positions.

## Public contracts and named consumers

- `ComputedMetricConfiguratorInterface` —
  `Infrastructure\Console\RunSetup\CapabilityState\AnalysisRuntimeConfigurator`.
- `ComputedMetricEvaluatorInterface` — `Analysis\Run\Measurement\RunMeasurement`.
- `ComputedMetricExpressionInterface` — Health's `HealthFormulaExcluder`,
  `WeightedHealthFormula`, and `HealthDecompositionCatalog`. Composition injects
  the same formula implementation; Health never constructs an internal engine.
- `ComputedMetricEvaluationSummary` and `ComputedMetricValueAbsence` — immutable
  successful absence values transported by normal Run results and Reporting.
  Pure subject evaluation and its closed outcomes remain internal; catalog and
  configuration ports gain no runtime mutation operation.
- `ResolvedComputedMetricDefinitions` — immutable definitions resolved for one
  run. `metadata()` streams the origin and effective formula for each reporting
  level, including inherited project formulas. `ComputedMetricAnalysis::replace()`
  returns a check of that installation which expires on every replacement.
  Infrastructure Rule receives the definitions as the input to its exact
  `RuleChannelSnapshotFactoryInterface`, which builds a preflight channel
  universe over it.
- `ComputedMetricDefinitionCatalogInterface` — Health and Reporting's named
  projection consumers.
- `ComputedMetricChannelFamily` — declares the family's seven producer names
  and every class-keyed fact about them (shape, remediation minutes, docs
  page, threshold-override support) for the channel declaration
  compiler pass, and arbitrates which producer owns a given definition.
- `HealthFormulaExclusionInterface` and `ComputedMetricDefinition` — Health's
  exclusion implementation. The caller supplies a throwing callback for
  formulas that cannot be renormalized. Configuration owns the refusal
  and preserves both the formula and exclusion writers.
- `HealthDimension` — Reporting's HTML, JSON, and summary projections plus
  Health's exclusion, summary, and drill-down services.
- Health contracts — Reporting projections for score/decomposition values,
  summary construction, metadata projection, drill-down, and offenders.

These are usage examples. The `api` view exposes types to permitted modules.
Keep `Contract\Definition` exports and the public validator outside `Contract/`
explicit with `class(FQN)`. A `\*` suffix exposes future direct members of the
selected namespace too.

## Configuration semantics

The two sections are declared to the configuration document
(`ComputedMetricsSection`, `ExcludeHealthSection`); the document engine reads
every layer — defaults, presets, the configuration file, the command line —
recognises its keys, judges the form of its values and merges the layers.
`ComputedMetricValueForm` judges formula syntax, literal metric-index access
and the closed, non-duplicated level list in each layer that writes them. It
shares those algorithms with the resolved readers. Formula availability,
metric references, cycles and reference-level compatibility depend on the
merged definitions and are judged there.
The owner reads the merged result. The policy of every key is published in the
generated table of `manual/getting-started/configuration.md`; the
merge rules and their reasons are in
[Configuration decisions](../../Configuration/DECISIONS.md).

- `computed_metrics` merges by metric name, and each metric key by key: a
  layer changes only the keys it writes. `threshold` stands for `warning` plus
  `error` and is expanded in the layer that wrote it, so a file's `warning`
  over a preset's `threshold` keeps the preset's `error`. Writing
  `threshold` beside `warning` or `error` in one layer is refused.
- `formula` is the formula of every reporting level; `formulas.<level>`
  refines one level beside it, whichever layer wrote either.
  `ComputedMetricDefinition::formulaLevelFor()` selects the stored level
  for both evaluation and authorship. Project inherits namespace only when
  there is no stored project formula; an unchanged built-in project formula
  keeps its default authorship under an authored namespace refinement.
  A refusal about one formula names its exact writing leaf, even when another
  layer changed only the metric's description. Health exclusions use the same
  selection and order their formula and exclusion writers by precedence.
  Bare-name and metadata-only entries retain builtin applicability. An authored
  effective formula, including copied builtin text, uses Always for that stored
  formula; other stored levels keep their own policy and provenance.
- `levels` is replaced whole by the last layer that writes it.
- `~` and `{}` write nothing under the name: a metric written either way
  leaves the metric below it — a built-in dimension or a preset's metric —
  unchanged, and a name nothing below defines is a user metric without a
  formula, refused with the layer that wrote the name. A lower layer's metric
  is removed only by `enabled: false`.
- `exclude_health` accumulates across layers and deduplicates; `[]` adds
  nothing. Each item is judged in the words of the layer that wrote it: a
  file's typo names the file and the item's path, an option's names the
  option.
- Disabled built-in dimensions are folded into exclusions before formula
  validation and canonical overall term removal.
- Definitions may reference other computed metrics; cycles and unknown
  references fail configuration before publication.
- A metric name is judged by the document engine in the layer that wrote it,
  whatever is written under it (`ComputedMetricsSection`'s name predicate): a
  `health.*` name must be one of
  `ComputedMetricEntryKeys::acceptedHealthNames()`, any other must follow the
  name grammar and not end in a level word. Every refusal about a resolved
  definition names the layers that wrote it (`ComputedMetricAuthorship`); a
  built-in definition no layer touched is attributed to the defaults.

Builtin applicability is selected with the effective formula: Always, presence
among exact measured inputs, or a positive summed denominator. Numeric 0 counts
as present. All supplied non-null policy operands are validated first: bools,
numeric strings and nonfinite values fail, and denominators must be nonnegative.
Aggregate typing requires a positive sum of actual parameter, return and property
totals. Inapplicable builtins produce no scalar or summary. An applicable builtin
must yield a finite value; its absence and every evaluation failure refuse with
the effective formula source and exit 3, without a successful partial report.

## Tests

Owned tests live under `tests/Analysis/Evidence/ComputedMetrics/`.
`ChannelUniverse` reads `ComputedMetricDefinitionCatalogInterface`. The resolved
value reaches it through `RuleChannelSnapshotFactoryInterface`.

Check internal dependencies in `computed-parts` in `qmx.architecture.yaml`.
Only the five named Health contract implementations may use Health internals
from the contract subtree. Keep their `class(FQN)` entries and the matching
exclusions together. Descendants stay in the contract group. `Reporting\Health`
can use those implementations and the contracts, never Health internals.
Check `api` separately for cross-module visibility and `computed-di` for the
[two DI restrictions](../../../Infrastructure/DependencyInjection/README.md).

## Definition of Done

- Definitions are resolved as `ResolvedComputedMetricDefinitions` and replaced
  atomically between runs; Infrastructure Rule receives only the run value.
- Run uses the evaluation contract for execution and the resolved definition
  contract for observation. It stores no mutable computed-metric state.
- Health imports no Reporting type; Reporting imports only root/Health
  contracts for computed-metric semantics.
- Applicable all-dimension values retain arithmetic order. Inapplicability,
  authored absence and runtime failure follow distinct contracts; normal result
  copies and merges preserve the bounded absence summary.
- PHPUnit discovers the owned tests and `composer selfcheck` passes.


## Locality

Keep code, tests, fixtures, support and documentation with their owner. Give
mutable state one owner, a reset point and typed readers. For public contracts
and DI exceptions, follow the [module boundaries](../../../../docs/DECISIONS.md#module-boundaries).

## Cohesion score scale

The class LCOM contribution uses span five independently of its purity term.
The declared 27-candidate search selected namespace LCOM span five, project
Form B distance weight six and breadth weight four. It retains the earlier
namespace scale; the class purity denominator is `cohesion.tcc-method-count`.
The built-in project cohesion score inherits the namespace formula and evaluates
project aggregate inputs directly. Correctly pooled inputs can score above every child even with the
same formula and contributor population: complementary TCC/LCOM inputs and the
concave square root give child scores 50/50 and a parent score 60.355339.
Such a parent score is not an error by itself; see
[Computed metric decisions](DECISIONS.md).

Project Form B uses this exact selected expression:

```text
clamp(100 * 18 / (18 + (m["coupling.distance-own.avg"] ?? 0) * 6 + max((m["coupling.ce-packages.avg"] ?? 0) * 3.0 + (m["coupling.ce.avg"] ?? 0) ** 0.5 * 0.5 - 4, 0) * 4 + max((m["coupling.ce.max"] ?? 0) - 30, 0) ** 0.5 * 0.8), 0, 100)
```

Applicability requires at least one finite measured input among
`coupling.distance-own.avg`, `coupling.ce-packages.avg`, `coupling.ce.avg` and
`coupling.ce.max`. The decomposition uses those same inputs. An absent distance
remains absent in metrics and coverage; missing-term expression fallbacks do
not publish measured zero.

## Formula reach for baseline comparison

Reach is determined at the selected level from all transitive formula references.
A Run-dependent input in any branch makes the formula Run-dependent, even when
that branch does not execute for current values. Project-level baseline subjects
always require the whole region. Baseline owns comparability; this capability
provides formula evidence rather than another run lifecycle port.

The rule obtains one full `ComputedMetricChannelFamily` declaration per
definition name, reporting levels and inversion flag, without a reverse
dependency on the definition type, and uses it for pure eligibility and optional selected accounting.
The runtime roster is the actual class, namespace or project roster. Applicable
subjects are judged on the published definition value; non-applicable subjects
remain outside that population. An empty project is still the native project
coordinate. Rule execution never evaluates a formula to reconstruct a missing
value. Computed-value absence summaries remain independent of rule-population
abstentions and survive report/result copies independently.

## Complete offender reports

`HealthSummaryBuilder` captures the current resolved health definitions for one
report and delegates complete namespace/class ranking to `OffenderRanking`.
Namespace candidates declare at least one own class, interface, trait or enum;
their values and finding counts describe the subtree. Class candidates retain
exact declaration identity and their own values. Missing health differs from a
measured zero.

Each `WorstOffender` carries its exact subject and overall threshold pair.
Its symbol and source file derive from that subject; the six constructor
arguments are subject, score, label, reason, evidence and thresholds.
Reasons use the same captured catalog thresholds as labels and console colors.
The reason lists up to two dimensions at or below their catalog warning,
including equality. This ranking context cannot establish a finding: the
rule uses strict comparisons, formula direction and applicable overrides.
Formula names alone do not justify advice about the source.
Its `healthScores` has only available component dimensions, never overall.
`WorstClassDrillDown` selects captured records without repository access or a
second ranking; a later report captures the newly resolved catalog again.
Reporting selects the full offender population, ranks by `RankBy::Score` or
`Density`, then applies a display limit. The separate class health heading
requires a unique declaration: JSON/summary `--class` refuse duplicate logical
names with exit 3; namespace selection retains their exact offender records.

## Exact class health boundaries

The six builtin health producers accept an exact class docblock override such as
`@qmx-threshold health.cohesion 40`. The scalar supplies one boundary to both
severity axes; equal explicit warning/error values also work. Partial or unequal
pairs are refused before rule execution. This single-boundary form stays coherent
when an authored definition changes its direction: comparison follows that
resolved definition, rather than a worker-side assumption about its formula.
Namespace and project judgements keep their configured thresholds. The open
`computed` producer remains unretunable because one producer hosts multiple
runtime-defined metrics and directions. The existing directive audit measures
these class overrides with the same exact declaration identity as other rules.

### Builtin health threshold validation boundary

`Finding/HealthThresholdOverrideValidator` is an executable public capability
service, outside the vocabulary-only `Contract` subtree. Its two named consumers
are `Infrastructure\Parallel\Bootstrap\WorkerBootstrap` and
`Infrastructure\DependencyInjection\RuleCatalog\ThresholdValidatorMapCompilerPass`.
`forBuiltinHealthProducers()` supplies validators for the six declared builtin
health producers; each accepts one finite nonnegative boundary (a scalar or equal
warning/error axes). The resolved definition supplies the comparison direction.
The service does not enrol user-defined computed metrics or publish executable
rule construction. `Contract/Finding/ComputedMetricChannelFamily` publishes the
producer vocabulary and has no dependency on the validator implementation.
