# finding-gate — measured changes in an external corpus

The finding gate compares a candidate with a Git reference over the same
external PHP corpus. Every observable change must be explained by an exact
rename, a declared record change, a measured value change, a schema change,
an outcome change, a surface change or an exact measured diff.
A declaration is evidence of what changed; it does not prove the new behaviour
is correct. Product tests make that separate claim.

A complete comparison exits 0 only when all checks agree under the declarations.

A change to the comparator proves its new check bites once, in that change:
plant the defect the check exists for, see the check go red, and keep the
planted input as the check's test in `scripts/finding-gate/tests/`. Nothing
re-proves it afterwards.

## When to run and what to declare

Run `composer gate -- --reference=<the commit before the change>` when changing
a channel, rule, metric key, finding field or publication. The gate compares
an external corpus, complete physical finding authority and ranking values,
all captured formats, exits, stderr, file outputs, baseline lifecycle and
named debug invocations.

Add each new channel with its own independent case (see
[Case definition and coverage](#case-definition-and-coverage)). Inspect derived
declarations, supply reasons and rerun the ordinary comparison. Never hide a
semantic change with an exclusion. `PARTIAL` is insufficient. Use the preceding
product revision and test newly declared values independently.

## Layout

```text
finding-gate/
├── cases/<subject>/
│   ├── case.json              # invocation, claims and expected outcome
│   ├── composer.json          # the analysed project's own root
│   ├── qmx.yaml               # configuration exercising the subject
│   ├── src/                   # independent PHP fixtures
│   └── baseline-src/          # optional earlier source population
├── maps/                      # exact vocabulary translations
├── declared-records.tsv        # selectors for introduced/withdrawn records
├── declared-records.derived.tsv
├── declared-values.tsv         # intentions for fields, metrics, exits and order
├── declared-values.derived.tsv
├── declared-fields.tsv         # added/removed report fields
├── declared-fields.derived.tsv
├── declared-surfaces.tsv        # introduced JSON publications
├── declared-surfaces/          # one diff per row; present only while the index has rows
├── declared-structural-maps.tsv # translated configuration paths
├── declared-delta.tsv           # exact residual diffs, after record/value work
├── declared-delta/             # one diff per row; present only while the index has rows
├── declared-exact-surfaces.tsv # last-resort exact case/surface intentions
├── declared-exact-surfaces/    # one diff per row; present only while the index has rows
├── declared-field-moves.tsv     # exact field moves permitted inside a diff
├── normalization.tsv           # exclusions measured from repeated runs
├── equivalence-tuple.tsv       # physical finding fields derived from code
```

An absent optional declaration table means no declarations. Existing tables
must have their model's exact header. Every authored reason must be nonempty
and must not be `?`. A declaration that nothing consumes is a failure.

The executable and comparator classes live in `scripts/finding-gate/`;
`PublicationForms` classifies each captured case/view/side from its own bytes
before record authority is read. Only these 12 owned JSON views can be
`records`: `format:json`, `check:baseline-source`, `check:baseline`,
`check:output:file`, `check:parallel`, `format:metrics`, `format:suppressed`,
`directives`, `baseline-file`, `baseline:cleanup:file`,
`baseline:rename-channels:file`, and `baseline:update:file`. Each requires its
own positive native typed population. Everything else supplied is
`whole-invocation`; missing prospective captures remain distinct from supplied
empty bytes. No exit code, error envelope or outcome selects the form.

These 11 report and explanation views are always whole invocations:
`format:html`, `format:checkstyle`, `format:sarif`, `format:gitlab`,
`format:summary`, `format:text`, `format:text-detail`,
`format:github`, `show-suppressed`, `format:health`, and
the `explain:<subject>` publications from `baseline:explain`. SARIF and GitLab
are excluded even though their serialization is JSON. The gate gives them no
record, projection, fingerprint or ranking authority. Health and baseline explanations retain
their native process outcomes without exit-value translation. Command
catalogues, graph exports and assignment surfaces retain their own byte and
successful-population contracts.

HTML capture is explicit: `captureHtml` is an optional boolean in `case.json`,
false by default. The real corpus captures the whole HTML viewer only for
`health` and `drill-down`; synthetic alpha fixtures opt in explicitly. Other
formats keep their planned comparisons. The removed `text-verbose` format is
not captured.

Eligible JSON decoding preserves native objects and arrays before associative
conversion: `{}` in a list position is not an empty `[]`. A JSON view must
prove its own named list. Baselines require their supported document, an
entries object map and an actual entry list per subject. The empty entries
object is a valid zero-group baseline. A malformed or missing own population
is a whole invocation, not an empty record population.

If either side is `whole-invocation`, comparison retains normalized stdout,
stderr, exact exit and planned output-file artifacts, including captured missing
markers. It does not extract a payload, translate record vocabulary, substitute
records/values or reorder records. Equal malformed invocations are
equivalent: this gate proves equivalence, while product tests prove health.
Differences require an exact complete-surface declaration covering that whole
invocation. Record/value forms
cannot license these differences. Declaration-form guards require an explicit
applicable declaration and its JSON evidence; they never judge a whole pair.
Product promises, including empty baseline content after failed generation,
remain independent of those forms.

The shared loaders read a fixed set of subject-owned `wiring-*.php` files.
Unknown files, unknown keys, duplicate registrations and unloaded checks are
refused. The retired `pending` key is not accepted, even with an empty value.
Unknown failure vocabulary is refused.

## Case definition and coverage

The corpus is external by construction: it must not read this repository's
product source. Both binaries analyse the candidate's fixtures, so changing
product source cannot silently change their common input.

```json
{
  "id": "example",
  "description": "One subject and the input that exercises it",
  "coverage": "authoritative",
  "paths": ["src"],
  "config": "qmx.yaml",
  "args": [],
  "channels": ["complexity.ccn@callable"],
  "explainSubjects": [],
  "viewAssignmentSubjects": []
}
```

`CaseDefinition::SCHEMA` is the exact schema. `id` must equal the directory
name. `args` and the two subject lists are optional. `coverage` defaults to
`authoritative`. An optional `outcome` declares
`{"kind":"refusal","exit":3}` or `{"kind":"incomplete","exit":4}`;
absence means an analysis outcome. `renameChannelsMap` names a contained map
file used by the baseline lifecycle.

Claims are `channel@level` pairs. Bare names, the retired `rule#code` claim
shape and unknown levels are refused. The level comes from the exact subject's
tag through `SubjectLevel`, which is held against the product's
`SymbolLevel`. Each case must fire exactly its claimed pairs.

An authoritative case owns its channels: exactly one authoritative case may
fire a channel, including a channel that fires at several levels. Auxiliary
cases exercise additional inputs and are compared on every surface, but do
not contribute to the coverage or ownership arithmetic. Empty `channels`
are allowed only when `coverage` is explicitly `auxiliary` and the outcome
is explicitly `refusal`; an analysing or incomplete case must claim evidence.

The late baseline.unused-entry@project audit is outside this corpus coverage
population. Its owning audit and real format/exit regressions cover it; the
corpus does not accept a pre-existing baseline as a common input. All captured
record and surface comparisons still apply.

Coverage compares the observed pairs with the candidate's declarations.
Static declarations come from both its container and the tracked channel-level
fixture; their disagreement is `witness-disagreement`. Dynamic computed
channels have the container's resolved definitions as their declaration.
A missing pair is `coverage-shortfall`, an undeclared pair is
`coverage-surplus`, and two authoritative owners are
`coverage-multiplicity`. Losing one level inside an auxiliary case is still
a case-claim failure.

### Paths and input isolation

Analysis paths, config, preset files, PHP files, the channel map and any
`baseline-src/` population must stay inside the case after resolving links.
Missing inputs, absolute paths, escaping links and a linked case directory
are refused. A directory symlink contained within an analysis tree can be
a deliberate incompleteness fixture: the product reports it rather than
traversing it.

`CaseDefinition::inputFiles()` names the document inputs used by containment
and reference translation. Path-valued options follow
`CaseDefinition::INPUT_OPTIONS`; only presets are comma-separated.
`--baseline` in case arguments is refused: use `baseline-src/`, so each
side generates the format its own binary understands. Output, profiling,
cache-directory and working-directory options are refused in case arguments.
The gate owns their destinations and captures their publications.

Commands receive configuration and analysis inputs relative to the
materialized case directory, which is their working directory.

Reference inputs are mechanically translated by the maps. All config and
preset documents, named PHP input positions, baseline source files, assignment
subjects and rename-channel maps pass through the same translation boundary.
There is no separately hand-fitted reference fixture. Unsupported touched
syntax produces a named refusal instead of silently leaving an input unchanged.

Each command has a separate cold XDG cache directory. The gate also removes
the case's legacy `.qmx-cache` before and after invocations and verifies the
baseline cache behaviour it isolates. This prevents the second binary from
reading the first binary's AST as its own measurement.
The gate runs `check` without `--snapshot`. Positional paths also prevent
implicit capture in older reference builds.
Each assignment or export gets a private `--cache-dir` below its own XDG directory,
removed with that directory on success or failure.

### Outcomes and diagnostic messages

Every supplied publication is judged by its native decoder before outcome forms
are read. A whole invocation retains stdout, stderr, process exit and captured
file bytes for exact comparison. An explicit case outcome or transition can
invoke its JSON form guard only on an eligible records pair; it cannot settle
or license a whole invocation. Candidate analysis that cannot supply complete
ranking metadata still stops capture with `run-failed`. A reference input
refusal is retained and named `reference-input-untranslated` before analysis
records are read; candidate input-translation and ownership checks keep their
existing product promises.

An incomplete case keeps its findings and its incompleteness diagnostics.
The product requires no baseline file for it; the gate verifies exit 4 and
empty captured baseline bytes. Physical absence and an existing zero-byte file
are indistinguishable in both incomplete and declared-refusal captures.

GitHub, GitLab, Checkstyle and HTML retain their complete captured bytes under
whole-invocation comparison, including diagnostics and HTML viewer content.

## Surfaces and invocation provenance

`CapturePlan` is the finite invocation table. It owns stdout, stderr, exit
and output-file keys, their command class and any ranking source. An absent
required key, an unknown key or an invalid source is refused.

Per case, the table captures the eleven `check` formats and detailed text:
`summary`, `text`, `text --detail=all` (capture key `format:text-detail`), `json`, `checkstyle`, `sarif`,
`gitlab`, `github`, `metrics`, `health`, `html` and `suppressed`.
It also captures `--show-suppressed`, `directives`, `rules`,
`snapshot:export`, baseline generation and named baseline explanations,
`check --output=<file>`, and named `snapshot:views:assignment` inspections.

The assignment key always uses the candidate subject. Only a reference whose
loader still registers `debug:layer-assignment` invokes that command with the
translated subject. There is no retry after a refused query. For `scoped-layers`,
`ScopedAssignment` checks both JSON shapes against the same independently
known winner, shadow, patterns, order and absence of uncertainty. It checks
the new preview counts, positions, exemption, completeness, cold refresh and
age within the invocation before normalization. Only the verified ID, elapsed
seconds and metadata timestamp are normalized. These checks add one directory
lookup and a bounded trailer read per query and
depend on the fixture, file naming and nested publication order. A whole
invocation delta still has to explain the change of format, exit and stderr;
it cannot authorize a different assignment.

The `scoped-layers` transition from pretty to compact JSON includes the
unchanged package version on rewritten lines. To reproduce this particular
measurement, install the candidate dependencies with
`COMPOSER_ROOT_VERSION=dev-main composer install` before either comparison
or derivation. Both trees use that installation. Other version strings
change the exact bytes and frame lengths, even when both trees agree. Keep
the version visible when reviewing this delta.

A case with `baseline-src/` additionally captures its source JSON before
generation, `check --baseline`, baseline update, cleanup and, when it names
a map, channel renaming. A case with at least 100 distinct PHP inputs captures
a two-worker check in addition to the sequential check. File publications
retain their creating invocation's exit and stderr; they cannot invent another
process outcome.

Once per tree, `rules` and `snapshot:export` also run from a neutral directory.
Its own empty `composer.json` keeps installation discovery from inheriting
a Composer project above the temporary directory.
The rules publication is a catalogue, not proof that it consumes case
configuration. Graph export follows its CLI paths and working directory;
a declared neutral failure is an outcome, not a successful graph population.

Each export receives the case paths in order as repeated `--path` options
and `--format=dot`. The neutral invocation gets `--path=empty`. Only a
reference still registering `graph:export` uses positional paths and its
default DOT format. Both commands discover configuration in the same working
directory, even on cases where `check` refuses a selector or formula.
`incomplete-directory-symlink` must refuse export with exit 4 and empty
stdout on both sides.

Successful DOT capture checks the exact first line, including the cold status
`refreshed: "missing"`, then compares every byte after that line with the
legacy graph. This avoids a declaration per graph for a single new header.
Repeated DOT bodies must agree; the derivation cannot infer exclusions in
them. The symlink refusal checks the coverage counts, path, failure code and
snapshot ID before replacing only that ID in stderr. The rest of stderr and
the process exit stay in the whole invocation.

The byte comparison also applies when both revisions use snapshot export.
Retire the transition-specific `CaptureCheck` body check together with
`TreeRun::legacyReference()` once the oldest supported reference uses the
snapshot commands. Keep ordinary whole-invocation comparison and the
independent DOT projection tests.

`ColdSnapshot` checks each ID against the only automatic file in the isolated
cache and its terminal record. Creation must fall inside the invocation and
agree with the UTC minute in the ID. Elapsed seconds must be nonnegative and
cannot exceed the interval from creation to process completion. This admits
a second boundary during publication without admitting a stale snapshot.
The checks cost one directory lookup, at most 1 KiB of trailer input and a
linear DOT comparison. A changed header or trailer format, a backwards
clock or a deliberate DOT layout change can require investigation. The gate
does not validate the private snapshot payload or the precise instant of
rendering.

The authoritative record views are:

| Report       | Views                                                    |
| ------------ | -------------------------------------------------------- |
| `json`       | `format:json`, `check:baseline-source`, `check:baseline` |
| `suppressed` | `format:suppressed`                                      |
| `metrics`    | `format:metrics`                                         |
| `directives` | `directives`                                             |

The two baseline JSON views exist only for baseline-source cases.
`check:baseline` owns its records and ranking: accepted-level promotion
changes severity and impact, so it cannot borrow the ordinary check's values.
The output-file and parallel JSON invocations must agree with the ordinary
JSON check's physical records and ranking within the same side.

## Physical records and measured record changes

`ReportRecords::SCHEMAS` classifies every physical field of each report.
An unknown, missing or extra field is refused unless an exact schema
declaration covers it. A producer supplying no data is refused where it is
needed; it does not become an empty record set.

For JSON, the gate obtains complete physical authority even when the published
`violations` list is truncated. It first captures the same invocation with
`--top=<total+1>`. If physical records are capped, it obtains a second
support publication without presentation caps, with `--detail=all` and
`--format-opt=violations=all`. Each original visible record must occur unchanged
in the complete physical population, preserving its multiplicity. Totals,
per-rule population, complete ranking, exit and
semantic stderr must agree. Hidden physical fields remain compared through
this complete authority.

A comparative JSON record is the physical record plus
`ranking.impactScore` and `ranking.coupling.class-rank`, joined from that
side's validated complete ranking. Record correspondence and value declarations
use the comparative form. Tuple supply and owned JSON publication checks use
the physical form. Virtual fields are never
searched for as fields in a physical formatter's output.

`RecordCheck::pair` groups by report identity. A group with exactly one record
on each side is paired and compared by fields. Other groups pair only
byte-equal canonical records, preserving multiplicity. Unpaired instances
are introduced or withdrawn records. A value shift in a repeated identity
therefore needs a withdrawn/introduced pair, not a field intention.

The record intention table has columns
`change, case, report, view, selector, reason`.
Selectors are JSON objects of named scalar equality fields; metric selectors
require exact `type` and `name`. Overlapping selectors are refused.
`--derive-declarations` writes
`change, case, report, view, record` into
`declared-records.derived.tsv`. Each row licenses one exact canonical instance;
equal rows are a multiset. A neighbouring record is never licensed by another
record's declaration.

Each eligible JSON view's records are checked against its own physical
authority before a declared record is removed or substituted.
Baseline entries are joined to their complete source groups; counts and
magnitude lists must agree. Each tree supplies eligibility by running its own baseline generator on
the complete raw source groups under the captured configuration, before
rename maps. The resulting captured/uncaptured partition is complete and
occurrence-preserving. Groups the product does not write are not required to
have a baseline projection; eligible groups still require exact paired entries.
A missing eligibility supplier refuses rather than implying no eligible groups.

## Ranking values, order and published slices

Ranking values use the ordinary field intentions
`ranking.impactScore` and `ranking.coupling.class-rank`.
There is one record correspondence for physical and ranking values.

Every JSON invocation has an exact ranking source. Ordinary JSON and the two
baseline JSON views each capture their own complete ranking. The output-file
and parallel invocations use the ordinary JSON source and must reproduce it.
A new JSON invocation without a valid source is refused while loading the
capture plan.

Within a side, the ranking schema is fully classified: finding projection,
the `debtMinutes` join to physical `techDebtMinutes`, ranking values and
`rank`. Complete physical records and ranked records must join bijectively
as multisets. A repeated join key carrying different ranking values is
`record-ambiguous`. Published ranks must be 1 through the population, and
published impact scores must not increase down the ranking. Added or removed
ranking fields use the `json/ranking` schema view.

The schema belongs to the source tree that produced each side's publication.
The ranked array may end in `...$record` from `formatFinding()`. In that
form the gate derives the spread keys from that tree's `FindingRecord::of()`
and refuses collisions with explicit keys. The tree's tuple must name just
one `FindingRecord.php::of` under `src/Reporting/Publication/Structured/`,
`src/Reporting/FindingPublication/` or `src/Reporting/Formatter/`. Only that
file's literal supplies the keys, even if another location exists. The older
`JsonFindingSection::formatFinding` codec does not supply a record spread.
Candidate `--derive-tuple` always reads `Publication/Structured/FindingRecord.php`
independently of the tracked tuple.
For each own JSON `records/records` pair, declared field changes must reconcile
those source schemas even when both `topIssues` lists are empty. Comparing a
version with itself needs no declaration for fields both publishers already
own. A whole peer or a prospective missing capture retains only the observed
side's own-shape checks and gives no comparative schema credit. Eligibility is
checked per publication key; one view cannot license another. Missing source
trees are refused; a reference schema is never inferred from the candidate
tree. Field measurement waits until every planned ranking source has a known
form and each eligible pair has two completed own observations; buffered rows
from a whole invocation do not enter the measured union. Normalization
derivation uses only the supplied candidate source tree.

### Order

A paired record has its reference comparative record as its label on both
sides. This keeps an explicitly changed message from creating a false
permutation. Equal labels retain their multiplicity.

Order is judged for unchanged ranking-value pairs whose labels occur in a
published JSON slice on either side. Their sequences in the complete rankings
must have a longest common subsequence containing all those occurrences.
An undeclared movement is `ranking-order-mismatch`.

To declare a permutation, author a value intention
`kind=order, key=ranking, level=*`. Derivation writes one row per moved
occurrence, with its case, view, label, occurrence number and positions among
the judged records. `RankingOrder` chooses the lexicographically smallest
sequence of reference/candidate index pairs among maximum-length subsequences;
judgment and derivation use that same algorithm. An unused intention is stale.

### Prefix and limit

Each published JSON `topIssues` must equal the raw prefix of its own complete
ranking. A shifted or malformed prefix is `ranking-projection-mismatch`.

The limit is known exactly when fewer than all records are shown (`=k`);
when all are shown it is known only to be at least their number (`>=n`).
Across sides, these intervals must intersect. A changed limit is declared as
a field intention `topIssues.limit`, with derived `=k`/`>=n` values for
the exact invocation. `--top=0` is a valid empty slice.

Summary top-issue rows have no record or ranking authority in this gate.
The complete summary bytes, including the rows, are compared as a whole
invocation after declared normalization. An intentional change requires an
exact surface delta. Product `TopIssuesRenderer` tests establish the
presentation's correctness, including locations and score precision.

Internal ranking and physical-support publications are evidence inputs, not
additional cross-side surfaces or structural-diff targets. Their metadata is
checked inside the side. Both candidate passes validate complete physical and
ranked multisets, retaining duplicate counts. Support metadata, unrelated
health values and support formatting are not claimed as cross-side publications.

## Value, schema and surface declarations

| Table                          | Authored columns                       | What the run measures                                                     |
| ------------------------------ | -------------------------------------- | ------------------------------------------------------------------------- |
| `declared-values.tsv`          | `kind, key, level, reason`             | Exact values, exits or moved occurrences in `declared-values.derived.tsv` |
| `declared-fields.tsv`          | `change, report, view, field, reason`  | Added values per case and record in `declared-fields.derived.tsv`         |
| `declared-surfaces.tsv`        | `change, surface, file, cases, reason` | Introduced JSON publication; `file` must be `-`                           |
| `declared-structural-maps.tsv` | `document, from, to, shape, reason`    | Exact translated document paths, retaining the declared value shape       |

Value kinds are `field`, `metric`, `exit` and `order`. Field and metric
intentions use an exact subject level or `*`. Exit intentions name a command
class from `DeclaredValues::COMMANDS` and require `*`; process exit
declarations must agree with report exit carriers such as directives'
`exit_code`. A shared key never authorizes an unmeasured neighbouring subject.

Schema changes are `added` or `removed`. Reports and views are exact,
including `json/ranking` and `suppressed/format:suppressed`. The `json-document` report declares a top-level
JSON member, with exact views `format:json`, `check:output:file`,
`check:parallel`, `check:baseline` and `check:baseline-source`. Its measured
record is `$`; the value is the member's complete canonical JSON. Only the
declared member and its own line are removed from comparison.
Derivation must obtain every required supplier;
a missing supplier cannot produce an empty successful table.

Refusal envelope keys come from one explicit array literal passed to
`json_encode` or `PublishedUtf8::encodeJsonObject` in
`RefusalEnvelope::encode`, parsed by `php-parser`. The gate follows a single
explicit `RefusalEnvelope::encode` call in the same tree's presenter. Older
publishers encode the literal directly in `RefusalPresenter::writeEnvelope`.
Dynamic envelope construction is refused. Changing a refusal while it remains a
refusal uses an exact surface delta.

Each case's own `outcome.exit` and refusal envelope are checked independently
on candidate and reference, including two equally wrong whole invocations.
Outcome transitions and withdrawal snapshots are not declaration forms.
Introduced publication forms apply only to JSON, metrics and suppressed JSON
views, with `file=-`. Their `cases` column is `*` or a nonempty JSON list of
exact case names. Selected reference ownership and case-input translation retain
their checks; other formats and excluded cases retain ordinary comparisons.
A differing whole publication requires an exact complete-invocation declaration.

The existing selector/diagnostic predicates do not validate arbitrary
Checkstyle or GitLab whole publications. They cannot veto exact whole evidence
or establish a record population. An eligible view's native JSON decoder is
the sole positive classification predicate.

Structural maps translate named paths in configuration documents. Their
closed document and shape vocabularies live in `DeclaredStructuralMaps`;
the translated input is validated before reference execution.
`same` moves a value intact. Each other shape applies only to the
like-named case's `qmx.yaml` and pins the SHA-256
of the entire authored input and refuses any preceding vocabulary edit.
`internal-access` removes only the second layer's empty `exposes` list.
`contract-leak` removes only `encapsulation: signature` from the billing
layer, preserving its `exposes` list. `view-refinement`
lifts the complete `contexts` policy, discarding the `subjects` refinement.
`forbidden-reach` removes only `forbid_reach` from the `domains` view,
retaining the direct allow policy. `unreached-declaration` removes the entry
criteria and the explicit enablement of `architecture.unreached-declaration`.
`efferent` addresses the whole `rules` map, because a rule name contains dots,
and removes its `coupling.ce` key.
`namespace-limits` removes only `selection: all` from the CBO and Ce
namespace options, preserving both switches, selectors and threshold pairs.
Use this row only against a reference that applies limits with implicit `all`.
`required-root` removes only `architecture.required_roots`, keeping both
layers and `coverage: error` so the moved invoice still has a valid assignment.
`stale-root-exception` removes only `required_roots` and
`required_root_exceptions` from the `domains` view. The payment file stays
in the analysis on both sides.
`direction-use` removes only `architecture.require_use`. Both permissions,
the required consumer directory and the dependency on receipts remain intact.
All retained values come from the case. Product tests judge the new clauses;
the reference cannot evaluate them. Retire these rows when the reference
supports the new grammar.

## Maps and translated inputs

All maps have `old, new, reason` columns. Self-renames, chains, conflicting
roles, duplicate sources and idle rows are refused. Credit belongs to the
exact row and, for a split input, every image must actually be used.

| Map                 | Direction                                            | Subject                                                               |
| ------------------- | ---------------------------------------------------- | --------------------------------------------------------------------- |
| `channels.tsv`      | Forward                                              | Published channel identities and explained producer splits            |
| `symbols.tsv`       | Both                                                 | Named PHP symbols or paths in supported output/input positions        |
| `metric-keys.tsv`   | Forward                                              | Metric keys and their closed aggregation spellings                    |
| `inputs.tsv`        | Both where invertible; split input rows reverse only | Rule option keys, CLI aliases, selector tokens and YAML key spellings |
| `report-values.tsv` | Forward                                              | Enumerated quoted values of `format:suppressed`                       |

Product baseline rename-table inputs use `old/new/reason`. Only the two
channel cells are reversed; reasons, comments and line endings retain their
original bytes.

Forward restates reference output in the candidate vocabulary. Reverse
restates candidate inputs in the reference vocabulary. A channel collapse can
be many-to-one forward; reverse translation must be a function.
A producer split is judged record by record, using identity and the actual
published move. A matched row that moved nothing stays stale.
Its full physical population supplies the matched producer movements, including
records hidden by a publication cap. The comparative `violationsMeta.byRule`
counts follow only those matched rule-field movements. Original counts must
first agree with that side's complete authority, including output-file aliases;
a declaration cannot repair an incorrect bucket or infer an unmatched move.

Metric aggregation suffixes come from both products. A declared strategy
rename is handled by `AggregationRenames`; an unexplained suffix difference,
ambiguous base spelling or doubled suffix is refused. A metric row applies
to the closed aggregated spellings of that same row, not arbitrary substrings.

Input tokens include `rule:option-key`, `--flag`, a dotted selector name
and a YAML key spelling ending in `:`. Bare unqualified words are refused.
One old input token may map to several candidate tokens separated by `|`;
those are usable in the reverse direction only.

Document translation uses `YamlInputMap`, not a blanket text substitution.
It edits named plain block-key or supported scalar positions and verifies the
parsed document changed only where declared. Comments and unrelated strings
stay intact. A touched flow key, quoted key, alias, unsupported selector reach
or formula is refused. A metric formula is a grammar, so a name map does not
silently rewrite its expressions.
Architecture symbol paths cover shorthand and named-view layers, including
`exposes` on the layer itself and the existing criteria inside `exclude`.
The gate translates literal FQNs in list entries only. In those entries,
for a wildcard or capture it refuses
an FQN map if the pattern contains either spelling or either spelling starts
with the literal prefix before the first `*`, `?` or `{`.
This conservative check can reject a disjoint suffix; a
pattern without a literal prefix rules out any FQN map. File paths containing
`/` or `.` do not trigger this check. The gate does not prove equivalence of
subtree membership after a rename. Scalar shorthand for criteria such as
`patterns` and `exclude.patterns` is outside this check: it can pass through
unchanged even when a rename changes which classes it matches. Write such
criteria as lists in cases used with symbol maps.

`PhpInputMap` translates named qmx directive targets in real comments and
exact executable FQNs or explicitly aliased imports. Backtick/fenced examples
remain documentation. Touched namespace declarations, implicit names,
unsupported method/declaration shapes, dynamic names and string literals
refuse; they do not receive inferred renames.

Report-value rows apply only to quoted enumerable values in the suppressed
report. A plain word in its prose is not translated. Renaming a padded display
name can also move alignment, which requires a residual structural diff.

GitLab and SARIF fingerprints remain part of their complete invocation bytes.
There is no standalone fingerprint decoder or substitution authority.
An unmapped channel change remains visible on those whole invocations.

## What publication order is compared by

The ordinary JSON finding array and baseline entries must already obey their
producer's identity order on the raw publication. In every baseline file view
(`baseline-file` and the `cleanup`, `rename-channels` and `update` files) that
order covers both the subject keys of `entries`, in byte order, and the entry
list under each key. A violation is `published-order-drift`. Reference
translation then re-establishes that identity order, so a rename that moves a
subject key or an entry needs only its map row; the gate never repairs a raw
producer-order defect.
Ranking order is judged separately by the occurrence-preserving rule above.

## Normalization and residual diffs

`normalization.tsv` keeps the header
`surface, locator, kind, reason`. It is measured by
`--derive-normalization` over five passes of one unchanged tree.
Every pass is judged. Failed, empty or semantically different captures refuse
the write; a narrowed corpus cannot derive the list.

The namespace summary clock row narrows its measured locator to a numeric
seconds field with one decimal place. Re-measurement can propose a wider
locator; review it against the semantic additions the narrower locator
preserved inside the originally measured interval.

An exclusion must be exercised in a whole run or it is
`normalization-stale`. A locator may not reach compared record fields:
both its spelling and its effect on physical records are checked.
A violation is `normalization-overreach`.

The timestamped warning case keeps the stderr clock row live. It excludes
only a valid `[HH:MM:SS]` clock on a `[WARNING]` line. The level, message,
line ending and other stderr bytes remain compared. Output-path exclusions
are measured separately; they cannot replace a whole diagnostic. Internal
support metadata uses its own exact clock handling and does not credit a
public normalization row.

JSON is compared as published bytes. `JsonText` edits named spans without
re-encoding unrelated layout, escaping or number spelling. HTML retains its
complete invocation, including the viewer bundle.

`declared-delta.tsv` has `surface, file, reason` columns and exact unified
diffs under `declared-delta/`. A row can name one case surface or a surface
class with the same measured diff across its cases. The measured diff must
equal the declaration. Unused rows, excessive changes and unexplained record
field moves are respectively `delta-stale`, `delta-too-large` and
`delta-overreach`. The 200 changed-line limit applies only to record-bearing surfaces.
Non-record surfaces have no changed-line limit. Size counts actual changed
lines, not context padding. Both routes retain the diff computation budget;
a decomposition exceeding that budget is refused.

`declared-field-moves.tsv` has `surface, field, from, to, reason` columns.
It permits one exact typed field move inside a separately declared diff;
it does not authorize a record population change. The field must actually be
published and readable on that surface. An unused row is `field-move-stale`.

`declared-exact-surfaces.tsv` has `case, surface, file, reason` columns.
It names one concrete case and surface with a nonempty reason and a measured
file under `declared-exact-surfaces/`. The case value `tree` names the neutral
tree invocation scope; other values name corpus cases. An intention using
`tree` is refused if the corpus also contains a case named `tree`, because the
address would be ambiguous. It cannot overlap an ordinary delta
intention. Semantic forms run first in an isolated trial. A fully explained
surface has no exact remainder and its exact intention is stale; derive does
not write a measurement for it.

Hidden authority is compared as raw multisets after the trial's effective
semantic operations. A measured transition can erase only its own member
paths; a decoded-equal member retains its original tokens. An authored
intention or another record's measurement is not an erasure licence.
Operations from one record pair remain a joint bundle with an occurrence
budget. Physical and ranked records establish their bindings independently.

A simultaneous schema change can supply a compatibility index for endpoint
binding only when its own publication is registered and supplied, the member
agrees with the classified publisher, and its directed presence agrees with
the complete captured population. The index omits those proved schema members;
original raw records, joint transitions and occurrence budgets remain intact.
All original competing cohorts in that compatibility family participate in
the binding proof. Schema compatibility does not grant measurement credit or
replace the later positive producer checks required for a write.

Erasure requires a unique original endpoint, raw-identical interchangeable
instances with exact counts, or the entire original compatibility family
covered uniformly by the same complete operation. Partial or competing operations on
raw-distinct duplicates leave a remainder; the trial does not choose a
convenient assignment. This conservatively limits what semantic forms can
prove explained in an ambiguous cohort. Such a remainder uses the exact route
without reducing its byte precision. Fully covered operations retain every
untouched raw member and occurrence for comparison.

When semantic forms leave a residual, this last resort compares the whole
normalized publication before semantic fields or records are removed. Records
on that selected surface are judged by the exact delta, without cross-side
pairing. The isolated trial does not credit the main run's semantic intentions.
Retire intentions superseded only by that whole-surface measurement;
intentions genuinely measured on another surface retain their normal credit.
Record-bearing surfaces also retain complete authority: independent
physical finding and ranking identity/value multisets, including hidden
occurrences and their multiplicity. These raw sets preserve JSON scalar tokens
through measurement without attributing occurrences through decoded floats.
Metrics, directives and suppressed findings retain their complete raw population;
baseline surfaces retain their complete canonical documents. Eligible JSON projections and
invocation aliases use their actual complete finding source when judging a
hidden semantic residual, even when their own visible bytes are unchanged.
Record operations, erasure, comparative schema suppliers and owned JSON
projections apply only when both sides supply `records`. Every other pair retains the
complete invocation's normalized stdout, stderr, file bytes and process exit.
Baseline generation inherits a capture boundary: its main publication stores
the generated file bytes in place of native stdout. Baseline comparisons retain
those file bytes, stderr and exit; they do not claim to compare native baseline-generation stdout.
An unexplained change uses an exact surface intention for that invocation;
the measured frame includes all those publications, so a neighbouring stderr
or exit change cannot hide behind an unchanged stdout. Missing invocation
artifacts are explicitly framed and cannot pass capture validity for derivation.
Filtered JSON views use their own source. A finding source used to validate a
baseline document is not part of that document's frame and cannot select its
exact route by itself. Same-side source,
projection, completeness and validity checks still run. Support metadata and
hidden-tail ordering acquire no additional promise.

The measurement is a byte-exact diff of length-framed visible bytes and record
evidence. A neighbouring undeclared byte or hidden record change refuses.
There is no 200-line cap on this route. Derivation requires positive validity
and completeness evidence for the concrete publication and each of its own
suppliers, including repeated candidate authority and applicable declared
schema suppliers. Schema obligations come from the registered report, case,
view and side, including JSON document obligations for the measured document
and its population suppliers. A source used only for an outcome or tuple check
does not acquire an unrelated whole-document schema obligation. An invalid
supplier prevents
its dependent measurement from being written; an independent valid surface
can still be measured. Existing rows and diff bytes for invalid measurements
remain unchanged. Semantic residuals do not make an otherwise valid source
invalid. It is exact but coarse: prefer semantic intentions because their
measurements explain which record or value changed.

Baseline document writes retain the existing physical JSON and ranking schema
prerequisites when those schema changes apply. These validity checks do not
extend the document's frame or make a finding-source residual select its exact
route.

Every baseline invocation with a nonzero captured generation exit must retain
empty captured baseline content. This product promise runs before declaration
form eligibility. Capture stores bytes, so a missing file and an existing
zero-byte file are indistinguishable at that capture boundary. A wholly missing
artifact key stays a capture failure and receives an identity marker in an exact
frame. Whole baseline pairs retain both sides' complete normalized file bytes,
stderr and exact exit without a record or JSON-envelope marker. Prospective
footprints before capture retain side-local obligations; supplied whole pairs
have no comparative record/schema suppliers. Existing field-publication
provenance may retain an own-side parsed snapshot beside a whole side;
`FieldValuesCheck` does not compare, credit, derive or mark it as schema authority.
A supply obligation is not a comparative licence. Outcome snapshots cover only
explicit eligible JSON `check` forms.

Declarations belong to a particular reference comparison. Retire consumed maps
and declarations when the next reference already contains their change;
carrying them forward creates stale exceptions.

## Derivation and verdicts

Author intentions and reasons, then run
`composer gate -- --reference=<commit> --derive-declarations`.
It is the single writer for measured record, value, field, outcome, surface
and residual-diff tables, including exact whole-surface residuals. It writes complete expressible measurements even if
another change remains unexpressed. It lists the written files and refuses
with exit 5 and the remaining failure classes. A form whose own measurement
failed is not written; incomplete capture cannot produce successful data.
Inspect the generated data, supply any new `?` reasons, and run the ordinary
comparison to obtain a verdict.

`--derive-tuple` derives physical finding fields from publishing code.
`--derive-normalization` measures repeatability. They are separate operations
because neither is derived from cross-side change intentions.

| Exit  | Meaning                                                                  |
| ----- | ------------------------------------------------------------------------ |
| 0     | GREEN: the complete comparison agrees under its declarations             |
| 1     | RED: a comparison check failed                                           |
| 2     | PARTIAL: no failure, but no complete equivalence claim                   |
| 3     | The gate could not run its declared comparison                           |
| 4     | A derivation wrote data; this is not a verdict                           |
| 5     | An unexpressed remainder refuses derivation; listed files may be written |
| 128+n | A signal stopped the run, including refusal of a derivation write        |

`--cases=<names>` makes a successful narrowed comparison PARTIAL.
Unknown names are refused even beside valid names.
`--incomplete-corpus` downgrades a coverage shortfall to a warning and makes
that run PARTIAL. With complete coverage, the flag does not change the verdict.
Neither option is accepted for declaration or normalization derivation.
Use `--report=<file>` for the machine-readable outcome.

The channel probe constructs internal product classes directly: a stage
changing those constructors also updates the channel probe.
`ProductProbeTypes` selects the existing current or immediately preceding name
for eight exact namespace transitions shared by the channel and baseline probes.
The current name wins if both exist; a used API missing both names fails explicitly.
Remove a pair once its rename commit is an ancestor of every reference the gate
is still compared against.
An optional constructor-interface comparison checks those exact names without
autoloading the unused interface. Other historical Reflection shapes remain
explicit in the probes; this does not promise support for arbitrary product APIs.

## Execution and independent checks

The Composer gate uses an explicit 1G PHP memory limit.

The reference tree uses the candidate's installed dependencies. Before artifact
comparison, the gate compares both `composer.lock` documents through PHP's native
JSON decoder. Only the top-level `content-hash`, which tracks root
`composer.json` freshness, is excluded. Object member order is insignificant;
all other decoded values, scalar types, object/list distinctions and list order
must match. Malformed JSON and non-object lock documents are refused. This
compares decoded lock facts, not installed vendor contents or lock-file bytes.

`composer check:gate` runs the end-to-end captures.
Its **Gate captures (composer check:gate)** CI context runs on
every pull request and on pushes to `main`. Locally it is required when
changing `scripts/finding-gate*` or `finding-gate/`. It is separate from the
routine `composer check` budget.

The three waves remain ordered: candidate 1, candidate 2, reference.
Cases have independent working directories and a bounded pool
(`--jobs=1..16`, default 4); commands inside one case retain their order.
Completed artifacts are merged in corpus order.

Progress is emitted on the gate's stderr, separately from captured product
stderr. Product commands have bounded deadlines, descendant cleanup and
heartbeats. The runner requires its process-supervision extensions and tools.
Temporary reference worktrees and scratch data are released on normal exits,
failures and handled interruptions. SIGKILL cannot run cleanup.
Recursive cleanup accepts an entry disappearing during traversal only when a
readable parent proves that its name is absent. It still refuses inaccessible
parents, failed removals that leave an entry and residual nonempty directories;
symlinks observed during entry classification are unlinked without walking
their targets. A refusal reports the warning from the failed filesystem call,
the numeric errno when that warning exposes one (otherwise `errno=unknown`), up
to 32 residual entries and up to 16 processes whose current directory is the
tree or one of its descendants. Linux reads `/proc`; macOS uses a supervised
`lsof` probe with a two-second deadline. An unavailable process population,
unreadable Linux process working directories, and either population or result
truncation are marked explicitly instead of implying that no matching process
exists. Diagnostic failures are reported in the same line and never replace
the original cleanup refusal. Cleanup assumes
entries are not concurrently substituted or created: path-based
classification, traversal and removal are not atomic and do not protect
against those races.

`composer gate:phar` compares an existing nonempty `build/qmx.phar` with
its committed tree. It copies the same archive bytes into a private candidate
with real dependencies and a launcher requiring that archive; it does not
build a substitute. Archive digest checks bind the supplied and compared
artifact. Packing defects outside captured publications remain outside this
comparison.

The private candidate carries identity maps and empty transition declaration
tables. Permissions for a product change between commits do not apply to an
archive that must match its own commit. The committed declarations remain
unchanged; the full corpus, equivalence tuple and normalization are preserved.

The corpus is also read by the channel-level drift governance control.

The optional JSON diagnostic report replaces unrepresentable source bytes with
U+FFFD through PHP's native JSON encoder. This is display-only: captured bytes,
comparison verdicts, declaration measurements and the raw text diagnostic retain
the original bytes. The JSON diagnostic is not a reversible source identity.

## What GREEN does not prove

Each limit needs its own product or delivery check:

- Correctness of newly declared values or added field values: product tests and
  direct fixture runs must establish it.
- Git scope and `--report=git:*`: the external corpus is not a Git repository;
  `GitMembershipTest` exercises `architecture.membership-change@class` and
  `architecture.new-declaration@class` in temporary repositories. Those two
  cells are excluded from the non-Git observation requirement.
- Cache correctness: comparisons deliberately use cold caches; use cache tests.
- FIFO, permissions and file-system races: a contained directory symlink is
  covered, other file-system cases need dedicated discovery tests.
- Hooks, worker cgroup or disabled-function environments, and packaging outside
  captured surfaces: use their integration or delivery checks.
- Positions of records with changed ranking values, or introduced/withdrawn
  unpaired records: ranking order judges unchanged paired values only.
- Ranking order outside both published slices: use product ranking tests.
- Correctness of summary top-issue presentation, including `:line` and score
  decimal precision: use product `TopIssuesRenderer` tests. Whole-invocation
  comparison detects undeclared changes; an exact surface delta can authorize
  an intentional layout change but does not prove its correctness.
- No corpus case proves the combined tie-break mutation and an order
  intention; the comparison algorithm has synthetic coverage.
- Ranking schema derivation requires the current literal layout and
  indentation of `JsonFormatter::formatTopIssues`; a behaviour-neutral
  formatter refactor can refuse schema derivation.
- Physical record order or the position of visible records within the complete
  physical population: use formatter tests.
- Algorithmic correctness inside an explicitly changed ranking value: use impact
  and coupling tests.
- Changing which findings participate in complete ranking is not declarable
  here: the physical/ranking join refuses it. Such a change needs an explicitly
  narrower equivalence claim and independent product tests.
- Internal support metadata, health values, aggregates and presentation are not
  independent cross-side surfaces; only their named source-consistency and
  repeatability invariants are checked.
- Capturability of a new baseline channel: the gate checks published source
  groups, not whether the product chose every eligible group; use baseline tests.
- `snapshot:export --format=json` fields, including dependency `shape`, and
  `snapshot:views:assignment` text: graph capture uses DOT and named assignments
  use JSON. `SnapshotExportTest` covers the projected edge fields including
  `shape`. `SnapshotExportCommandTest` and `SnapshotAssignmentCommandTest`
  exercise CLI delivery. Neither capture is a schema-declaration view.
- Configuration consumption by `rules` or `snapshot:export`: their catalogue
  and path/cwd semantics do not prove configured rule execution.
- Selector reach or metric-expression grammar after a split: unsupported touched
  forms refuse; use selector and computed-metric tests.
- Refusal positions can change with configuration-layer placement even where a
  declared delta explains only the published source.
- Backward-moving clocks are exercised only for `AnalysisPipeline` and
  `ProcessHandle::age`; other elapsed-time uses have no clock-rollback check.
- Recorded comparisons do not reproduce `Gate::compare` ordering, reference
  input checks, outcome checks, path leaks, stale declarations or repeat capture.

A GREEN run against identical product code proves the corpus, capture and
normalization are consistent. To claim a product change, compare with the
commit before that change and also supply the independent checks above.

Child invocations receive an explicit reproducible environment from ProcessHandle,
not the parent's complete environment. The shared `GitProcessEnvironment` policy
preserves a valid inherited Git configuration and appends the overrides that
disable automatic maintenance; malformed configuration is transported unchanged
for Git to refuse. The PHPUnit bootstrap uses the same
policy. In particular, a parent's `QMX_ASCII` does not reach captured commands,
so the normal Unicode publication is compared. This does not change the product's
own environment judgement.
