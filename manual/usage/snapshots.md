# Snapshots and queries
<!-- man: guide snapshots -->

Enable [SQLite in PHP CLI](../getting-started/installation.md) for `check --snapshot`
and every `snapshot:*` command, including history. Without it these operations
exit 3 before analysis or publication. Plain checks, help and cache clearing still work.

Save a dependency analysis before a refactoring. Keep the ID printed by
`snapshot:create` to inspect that exact result later.

```bash
vendor/bin/qmx snapshot:create --pin=before
vendor/bin/qmx snapshot:list --limit=10
```

Set `$id` to the full ID printed by `snapshot:create`, then run:

```bash
vendor/bin/qmx snapshot:show "$id"
```

## Current or fixed?

A live query uses the newest compatible snapshot for its scope. The scope
includes roots, exclusions, generated-file and autoload-dev settings and the
resolved configuration fingerprint. Append paths after the class names to
inspect a narrower scope without replacing the full project's result.

```bash
vendor/bin/qmx snapshot:graph:deps 'App\Orders\OrderService' src/Orders/
vendor/bin/qmx snapshot:graph:deps 'App\Orders\OrderService' --verify
vendor/bin/qmx snapshot:show "$id" --format=json
vendor/bin/qmx snapshot:graph:deps 'App\Orders\OrderService' --snapshot="$id"
```

Read the ID, age and status first (after `meta` in JSON).
`fresh` means the previous analysis
passed the freshness check. `refreshed` gives the reason for a new analysis.
`fixed snapshot` answers from that ID regardless of later edits. Check for
clock regression before interpreting the age. The ID contains a UTC minute,
a short hash of the scope, roster and configuration, and a random suffix. Its date
alone cannot establish freshness.

With no paths, `snapshot:create` uses the project's configured scope. Each
successful creation gets a different ID, even within the same minute. A pin
is an immutable label. Use the complete ID for lookup.
Concurrent writers to a new history share its first lock. Each successful
writer receives its own ID.

`snapshot:show` reports the scope fingerprint, completeness, file, declaration
and dependency counts, view names and failures. Repeated sites count separately.

## Save the same run as a check { #automatic-capture }

Plain `check` and `check --no-snapshot` leave no new snapshot. To keep the
evidence behind a report, run `vendor/bin/qmx check --snapshot` over the
configured scope without positional paths, Git reports, hooks or a baseline.
On publication, look for `Snapshot: FULL_ID` on the separate diagnostic stream.
QMX omits it in quiet mode or when diagnostics could overwrite inputs or mix
with the report. Never infer the ID from the newest file: another process
may have published since. `snapshot:create` runs a separate analysis.

History never determines a check verdict. A handled capture failure warns
and preserves the verdict. Capture needs extra memory from the start of the
run; exhausting PHP memory can stop the check with exit 4 before a report
is available. QMX never retries a completed analysis to save a snapshot.

Refreshes triggered by live queries, `snapshot:show` or `snapshot:export`
count toward the same automatic retention limit as `check --snapshot`. Each automatic
publication keeps the latest five automatic snapshots per scope. Successful
publication also removes unpinned snapshots older than 30 days in this
project. Plain checks no longer trigger this maintenance.
`check --clear-cache` clears eligible unpinned history across projects in
the selected snapshot cache.

## Validate saved evidence { #validation }
<!-- man: command snapshot:validate -->

```bash
vendor/bin/qmx snapshot:validate "$id" --format=json --limit=10
```

Run this from the same project root, repeating `--cache-dir=DIR` if used.
The default is text; `--format=json` selects JSON. The command checks one
full ID offline, without repairing, replacing or refreshing it. Read the ID, build
compatibility, validation result and collection completeness separately.
A consistent partial snapshot passes (exit 0) with a warning and failure
details. `--limit` (positive, default 50) shortens the preview only. Missing, incompatible, damaged
or inconsistent snapshots fail with exit 3. `--verify` checks live source
freshness and is unavailable here.

`snapshot-v7` adds indexes for direct dependencies and layer membership.
It retains [required roots](../rules/architecture/coverage.md#required-roots),
file exceptions and the [direction policy](../rules/architecture/dependencies.md#direction-use).
Fixed reads reject `snapshot-v6` and earlier before loading the body, even for projects
without views. Old pins stay in history. Read an old ID with the creating
build or run `snapshot:create` on the original inputs to get a new ID.

QMX verifies each snapshot before publication and never edits it in place.
**Leave published files unchanged.** With a fixed ID, `snapshot:show`, graph,
view and metric queries and `snapshot:batch` can open SQLite read-only through
a private hard link. If linking is unavailable, QMX copies the selected file.
Removing the original name during cleanup does not change the selected version.

These queries check framing, terminal metadata checksum, project, ID, build,
exact schema, bounds and the records needed for the answer. They skip the
full payload checksum and can skip unrelated rows. A damaged index can hide
sites or change a ranking. An external write to the file can even change
answers during a batch.

Export, `snapshot:diff`, live reuse and `snapshot:validate` also verify the
full payload checksum. For an independent check, run `snapshot:validate ID`
before relying on saved evidence. This command checks database
integrity, recorded inputs, graph, summaries and numeric relationships,
recomputes layer assignments and entry point matches, checks alternatives
and compares the indexes with the recorded evidence.
A checksum cannot establish who produced the evidence.

Offline checks are limited to recorded facts. For a standard full analysis
with measured files, QMX requires a project, at least one namespace and the
namespaces of recorded classes and callables with their named ancestors.
It cannot always identify a missing namespace without surviving declarations,
recover a missing callable, reproduce arbitrary formulas or identify every
subject behind a count with only sample cases.

## Ask several questions with `snapshot:batch` and `--ask` { #batch }
<!-- man: command snapshot:batch -->

Use `snapshot:batch` to open one fixed ID once, without reading sources or
refreshing history. For example, inspect a class and rank it alongside its
peers. Substitute names and views from your snapshot. Double each backslash
inside a JSON string.

```bash
vendor/bin/qmx snapshot:batch "$id" --format=json --limit=10 \
  --ask='["show"]' \
  --ask='["deps","App\\Invoice"]' \
  --ask='["metrics:show","declaration:class:App\\Invoice@src/Invoice.php"]' \
  --ask='["metrics:rank","complexity.wmc","class","min=30","consumers=default"]' \
  --ask='["metrics:rank","complexity.wmc","class","marked=namespaces"]'
```

Supply 1–32 `--ask` values, each a JSON array of nonblank strings up to
16 KiB **per encoded array**. These are the only forms:

- `["show"]` returns the summary.
- `["deps","FQN"]` lists direct outgoing dependencies (one hop).
- `["metrics:show","SUBJECT"]` reads an exact canonical subject.
- `["metrics:rank","KEY","LEVEL"]` accepts optional strings `min=N` and
  either `consumers=VIEW` or `marked=VIEW` under the [ranking rules](#saved-measurements).
  Each option may appear once per question.

Set `--cache-dir`, `--format` and `--limit` on the command. The limit
applies to each question (default 50 per list). Questions cannot override
command options, supply analysis paths, run validation or write files.

Text prints the individual answers in order, including repeats. JSON returns
`meta`, `id`, `complete` and an ordered `answers` array. Each entry is the
standalone JSON response with its own metadata, status and precision details
where applicable. `complete` describes collection: an incomplete snapshot
can still yield answers with a warning (exit 0).

QMX buffers all answers before printing. The sum of their standalone sizes
in the selected format, including each final LF and excluding the batch
wrapper, must fit in 16 MiB. Reduce `--limit` or split the request if needed.
An invalid question (numbered from 1), a size violation or a snapshot read
failure stops the batch with exit 3 and no partial answers.

## Saved measurements { #saved-measurements }
<!-- man: command snapshot:metrics:show -->
<!-- man: command snapshot:metrics:rank -->

Start with a full snapshot ID and an exact published metric key. For example,
to find complex classes that other layers refer to, then inspect one result:

```bash
vendor/bin/qmx snapshot:metrics:rank complexity.wmc --level=class --min=30 --consumers=default --snapshot="$id" --format=json
vendor/bin/qmx snapshot:metrics:show 'declaration:class:App\Invoice@src/Invoice.php' --snapshot="$id"
vendor/bin/qmx snapshot:metrics:rank complexity.wmc --level=class --marked=namespaces --snapshot="$id"
```

Use view names from your snapshot. Both commands require `--snapshot=ID`.
Repeat `--cache-dir=DIR` if needed. They accept `--format=text|json` and
`--limit=N` (default 50 per list). Totals include omitted entries. Reduce
the limit if the nested previews make the answer too large. Neither command
accepts live paths or freshness flags.

Copy `subject` from a ranked row or the metrics report. A bare class name
cannot identify a declaration. `class:App\Invoice` selects the logical class
only. An exact declaration also shows values shared by its logical class.
Ranks for a logical metric list each name once with its declarations.

### Ranking options: `--min`, `--consumers`, `--marked`

Choose `--level=project`, `namespace`, `file`, `class`, `method` or `function`.
Ranks use descending numeric value, then subject bytes. `--min` includes
the boundary. Integer literals retain integer precision; a decimal fraction
or exponent selects floating point. Missing values and nonfinite numbers
are counted separately. A measured zero participates in the ranking.
`unknown` means there is no evidence of exactness. A lower bound, a saturated
NPath value or a number of unknown quality below the minimum is excluded
and counted as inconclusive. The counts describe the saved scope, even
when the run completed successfully.

For a class **declaration** metric, choose at most one option:

- `--consumers=VIEW` puts the largest number of distinct other source layers
  first, then the metric and subject. Only direct references count. A repeated
  use in one layer counts once. The ranking lists positive counts; check the
  separate zero and unknown totals. An ambiguous reference to a duplicate
  target never gives credit to either declaration.
- `--marked=VIEW` ranks sources by metric and shows direct sites where the
  direction and relation match `allow_cycle`. Repeated uses count separately,
  including PHPDoc. Overlapping permissions count a site once. Direction totals
  include all matching sites before filtering, with single-site directions first.

Check provisional views, uncertain owners, unassigned names and endpoints
outside the observed assignments. A caller outside the analysed paths cannot
contribute. A caller with no assigned layer contributes no consumer layer.
In `measurement.recordedExclusions`, `excluded` counts explicitly named
entries removed by selectors. A directory counts once regardless of its
contents. `generated` counts skipped generated files. Paths skipped during
directory traversal may leave only an `exclude` scope reason. The number of
files skipped by selectors is then unknown.
`measurement.status` is `unavailable` if the analysis did not
measure metrics (exit 0). Create a measured snapshot explicitly; reading
the old ID never starts another analysis. An unknown key on a measured
snapshot is an input error (exit 3).

### Measured costs

On 2,069 PHP files with a warm AST cache, a plain check took 18.17 s.
`check --snapshot` took 51.90 s and `snapshot:create` took 51.76 s.
Peak allocated PHP memory rose from 472.5 to 500.5 MiB when saving the
check. The snapshot held 453,502 numbers and 30,360 dependency sites
in 42.6 MiB.

With a fixed ID, the summary took 0.34 s, one declaration's metrics
0.55 s, a class WMC ranking 0.56 s and direct dependencies 0.71 s.
Ranking by consumer layers took 1.51 s and listing marked sources took
1.50 s. Structural comparison of two captures of the same inputs took
4.29 s. Independent validation took 14.45 s.

These are medians of three interleaved runs on macOS with PHP 8.6.1,
512 MiB, default workers and JSON output (`--limit=500` for metrics).
Allow temporary space for a private copy when direct opening is unavailable,
and two copies for a comparison. Measure your own project before choosing how often to save.

## Freshness

Without an ID, `snapshot:show` checks the latest compatible snapshot of the
configured scope. Missing, incompatible, damaged or stale data detected
during selection can trigger one new analysis. `--no-refresh` returns exit 3
with a bounded explanation instead. QMX never searches backwards for an
older answer. Memory, temporary storage and I/O errors stop
the query. A read failure after selection also stops it, without a retry.
Discard any partial output if streaming already started.
A changed configuration selects another
scope. The fast check compares file bindings, sizes and modification times,
then hashes changed files. A touch alone keeps a snapshot fresh. An edit
that preserves size and modification time can go unnoticed; use `--verify`
to hash every parser input. Both modes repeat discovery and check Composer
inputs: `composer.json`, `composer.lock`, `vendor/composer/installed.json`
and external class lookups, including previously missing classes. Files may
still change during the check.

To check whether QMX can reuse the analysis without rebuilding, run:

```bash
vendor/bin/qmx snapshot:show --no-refresh
```

Even a `complete: true` analysis can fail this check. If QMX finds no
`composer.json` before reaching the filesystem root or the search limit,
it cannot verify the Composer installation. Even with unchanged sources,
`--no-refresh` exits 3 and a normal live query reruns analysis with a warning.
Use `snapshot:show "$id"` to read the saved result.

## Follow a dependency

```bash
vendor/bin/qmx snapshot:graph:dependents 'App\Orders\FilterToken' --depth=2 --group-by=namespace:2
vendor/bin/qmx snapshot:graph:deps 'App\Orders\FilterExpressionReader' --kind=type_reference
vendor/bin/qmx snapshot:graph:path 'App\Orders\ListProductsController' 'App\Orders\FilterToken' --max-paths=3
vendor/bin/qmx snapshot:graph:edges --view=default
vendor/bin/qmx snapshot:graph:edges --view=default --from=orders --to=billing
vendor/bin/qmx snapshot:graph:cycles --level=view:default
```

Dependencies follow outgoing links; dependents follow incoming links. The
kind filter applies at every hop before grouping. `type_reference` selects
native types; use `docblock` for PHPDoc. Look at the final sites to see why
a class appeared. Equal shortest paths are ordered lexically and show a
site per step. Repeated links between groups count separately.

Text answers put one fact on a line. Several sites of one link share a line:

```text
App\Orders\Export -> App\Orders\Refund  src/Orders/Export.php:21 type_hint, 30 new
Truncated: classes omitted 4; use --limit=5.
```

Class, group and file names are printed as they are. Paste them into the next
command inside **single** quotes: `'App\Orders\Refund'`. In double quotes or
without quotes the shell can drop a backslash. A name with whitespace, a comma,
a double quote, an invisible or control character appears as a JSON string
in double quotes; take the exact value from JSON.

Empty lists and `false` flags stay out of the text. Gaps, undecided layers and
truncation always have a line, and a truncated list names the `--limit` that
shows all of it. JSON keeps every field: use `--format=json` in scripts.

Class cycles use eligible class dependencies. Group cycles consider crossings
between groups, skip internal links and flag uncertain assignments. Namespace
groups exist only for the query. These commands produce no rule findings.
The ordinary list ignores `allow`: a direction marked
[`allow_cycle`](../rules/architecture/dependencies.md#allow-cycle) still appears
in its cycle. Export and diff show the mark as `allowCycle` on the target;
`provenAcyclic` speaks of the unmarked permissions.

### Find the exceptional direction { #group-matrix }

`edges` without `--from` and `--to` prints every direction between different
groups, sorted by source. Read it as a draft of `allow`: one line per permission
the code needs today.

```text
billing -> orders  pairs 1, references 1  App\Billing\Invoice -> App\Orders\Refund  src/Billing/Invoice.php:9 property_type
orders -> billing  pairs 3, references 5  App\Orders\Export -> App\Billing\Invoice  src/Orders/Export.php:21 type_hint
```

`pairs` counts distinct pairs of classes, `references` counts all recorded
sites. The rest of the line is one example. In a group cycle (`cycles` with
`--level=view:NAME` or `namespace:N`) the same lines appear under each
component, rarest direction first: `billing -> orders` above is the likely
exception. Pass a pair to `--from` and `--to` to see all its links. In JSON the
lines are in `crossings`: per component in `cycles`, at the top level in `edges`.

The counts leave out:

- links inside a group;
- links of a class with an undecided layer. `uncertain: true` then warns that
  counts may be low. `edges --from --to` does list such links under every
  possible layer and marks them, so it can show more than the matrix counted;
- links to a class that is neither declared in the analyzed scope nor covered by
  a layer. In the matrix `externalReferences` gives their number. With `namespace:N` every
  undeclared class is external, even in a namespace the project also uses;
- links of declared classes without a layer. `unassignedClasses` gives the
  number of classes.

### Which links would break the cycles? { #cycle-cut }

```bash
vendor/bin/qmx snapshot:graph:cycles --level=view:modules --propose-cut=Orders
vendor/bin/qmx snapshot:graph:cycles --level=namespace:2 --propose-cut='App\Orders' --format=json
```

Name any group in the component, even one beyond `--limit`. Use its exact
spelling or a unique case-insensitive match. Class level is unsupported.
The proposal selects the original component, then excludes each reference
admitted by `allow_cycle` for its kind. Namespaces have no marks. Forbidden
unmarked links still count. A direction can appear in both `excluded` and
`cut`: only remove the indicated unmarked kinds to break the remaining cycles.
The ordinary list can still show cycles through marked references.

`outcome` is `no_cycle` outside a cycle, `nothing_to_propose` if exclusions
leave no cycle, or `proposed` with one cut covering all remaining cycles.
The proposal describes the observed graph (`cutScope: unmarked_observed`).
Check `complete`, `uncertain` and `provisional` before acting. Each direction
shows distinct ordered class pairs, references including repeats, kinds and
one example. The same class pair can count separately on both sides.
`excludedReferences` and `cost` include hidden directions. Raise `--limit`
until `omitted` and `kindsOmitted` are zero: a preview can miss necessary
changes. Inspect sites with `edges --from=… --to=…` on the same snapshot;
match the cut kinds and established owners. That list can also include
marked references, uncertain contenders and external namespace targets.

Through 18 original groups, `minimality: proven` minimizes total pairs,
then references, breaking ties by the sorted source and target names in
byte order. Kinds have no weight. Larger components use a deterministic
ordering by incoming cost and try to restore expensive links first.
`minimality: not_proven` includes `lowerBound`; its reference count applies
only at equal pair count. If `restorationComplete` is false, the search
reached its five-million-step allowance. The cut still works but may contain
redundant directions. Neither result decides which direction is right.

**Verify a change.** Save all original `component.members`. List cycles on a
new snapshot of comparable scope and run `--propose-cut` once for **each**
current component containing any original member. Expect `nothing_to_propose`
in each or no such component. In A ↔ B ↔ C, removing only A → B leaves
`no_cycle` for A while B still gives `proposed` for B ↔ C. Before the edit,
if both directions of each pair have two kinds and equal costs, `--limit=1`
omits two members, one cut direction and one kind on the displayed direction.

## Trace consumers and check entry points (C4) { #static-reach }

Add `entry_points: [{suffix: [Controller]}]` under `architecture` or use the
[Symfony example](../rules/architecture/reachability.md#unreached-declaration).
Capture the configured scope and use its ID:

```bash
vendor/bin/qmx snapshot:graph:consumers 'App\Orders\FilterExpressionReader' --snapshot="$id"
vendor/bin/qmx snapshot:graph:consumers 'App\Orders\FilterToken' --transitive --snapshot="$id"
vendor/bin/qmx snapshot:graph:unreached --snapshot="$id"
```

- **C4a.** If two controllers use the reader and only the reader references
  `FilterToken`, both controllers appear for the reader. The token needs
  `--transitive` to show them. Each consuming class gets one shortest forward
  path with one site per hop. The subject itself is excluded.
- **C4b.** Query each DTO with `--by=class` to find the controller. Follow
  the file and line to inspect the method. For repeated references use
  `dependents` for final sites or export all occurrences. `--by=view:NAME`
  groups classes by layer, including unassigned classes. Check uncertainty
  and provisional assignments before interpreting groups.
- **C4c.** With only production controllers as roots, `PreviewFilter` used
  solely by excluded tests can appear beside `UnusedFilter`. Include tests
  in scope **and** add a test root such as `- suffix: [Test]`, then recapture.
  If a test references `PreviewFilter`, only `UnusedFilter` remains of the two.
  Check DI, reflection, events and string references before drawing conclusions.

Default `--by=entry-point` shows proven roots only. It and `unreached`
require nonempty criteria (exit 3); class and view consumers work without them.
With no proven root expect a gap. Incomplete collection withholds the unreached
list. Even with complete collection, possible roots and their dependencies
stay off that list. `--view=NAME` only groups the result. `--limit` applies
separately to logical names and total displayed declaration sites.

### Implementations { #implementations }

`unreached` and `--transitive` continue from an interface or parent class to
its implementations. Suppose `PayController` takes a `PaymentPort` and
`CardPayment` implements it:

```bash
vendor/bin/qmx snapshot:graph:consumers 'App\Orders\CardPayment' --transitive --snapshot="$id"
```

The path runs from `PayController` to `PaymentPort` by `type_hint` and on to
`CardPayment` by `implementation`. The second step shows the line where
`CardPayment` names the interface.

- The step starts only where a class asks for the type: a type declaration,
  `instanceof`, `::class`, a constant or static member, PHPDoc and similar. `extends`, `implements`, `new` and
  an applied attribute name one exact class. A controller therefore does not
  lead through its abstract parent to other controllers. PHPDoc naming the
  class's own parent (`@extends Base<Item>`) does not count either.
- It continues through interfaces and abstract classes down to every declared
  subtype, including enums. A path can name a class twice, first exactly
  and then as a requested type.
- Interfaces outside the analyzed scope, such as a framework's, lead nowhere.
  Name those roles in `entry_points` with `implements` or `extends`.
- An entry point names only itself. To start from the implementations of an
  interface, use `implements` rather than matching the interface.
- The interface itself is not listed as a consumer of its implementation.

`deps`, `dependents`, `path` and `edges` show recorded dependencies only.
When `path` finds nothing between a class and an implementation, use
`consumers` with `--transitive --by=class`.

### Work and preview limits

Fixed queries and diffs use stored entry point matches. Use
[deep validation](#validation) to recompute them from recorded class facts.

`--max-reach-work` changes only the answer budget. Reducing `--limit` trims
previews; the search still covers the graph. A reach preview allows 64 MiB
estimated and 50,000 paths and displayed steps combined. Overflow refuses
the answer (exit 3). Lower `--limit`; if one path alone exceeds the limit,
inspect `snapshot:export "$id" --format=json` on a complete snapshot.

Exhausting a [YAML reach limit](../getting-started/configuration.md#architecture)
during required analysis stops `check`, `directives`, measuring baseline commands
and `snapshot:create` before publication (exit 4). A live refresh reports
exit 3 instead, even for export. Raise the named setting for refresh.
Snapshot verification has separate limits even with the rule off. If only
capture exceeds them, `check --snapshot` warns and keeps its verdict;
`snapshot:create` or refresh exits 3.

## Check membership and compare revisions

Export and diff include per-view bans, ordered entry criteria, their outcomes
and the work limit.

```bash
vendor/bin/qmx snapshot:views:assignment --view=default --limit=10
vendor/bin/qmx snapshot:views:assignment --path=src/Orders
vendor/bin/qmx snapshot:views:explain 'App\Orders\Refund' --view=default --snapshot="$id"
vendor/bin/qmx snapshot:create --pin=after
vendor/bin/qmx snapshot:diff "$id" "$after" --format=json
```

Use the new ID as `$after`. The diff includes added and removed occurrences,
including duplicates, isolated declarations, spelling, node status and coverage.
It also compares policy, template expansion, membership per view, `exposes`
and `encapsulation` across configurations. Full JSON exports include `encapsulation`
on the layer for active modes and omit `default`. Private snapshot records retain
the mode and each reference's signature flag for exact reconstruction. Graph queries do not rerun `architecture.contract-leak`. In `membership`, `contender: null` marks the assignment
row. A named `contender` identifies a possible owner when the assignment is
uncertain. Both kinds of rows count toward `--limit`.

`--limit` bounds the output. The command still reads both snapshots under
one memory budget and releases their graphs before comparing views. For larger inputs,
set PHP's `memory_limit` on the process running `snapshot:diff`.

Text marks a removed fact with `-` and an added one with `+`:

```text
fixed snapshots
Before: 2026-12-26T10-14Z-…  3600s ago  analyzed files 2
After: 2026-12-26T11-14Z-…  5s ago  analyzed files 3
- App\Orders\Export -> App\Orders\Refund  src/Orders/Export.php:5 type_hint
+ App\Orders\Export -> App\Billing\Invoice  src/Orders/Export.php:6 type_hint
- class App\Orders\Export  src/Orders/Export.php:3
+ class App\Billing\Invoice  src/Billing/Invoice.php:3
+ class App\Orders\Export  src/Orders/Export.php:4
+ node App\Billing\Invoice  declared
+ file src/Billing/Invoice.php  analyzed
```

A new class adds its declaration, its `node` in the graph and its `file`; with
views also an `assignment`. A line shift shows as a removed and an added fact,
because the line is part of the occurrence: here an added `use` moved `Export`.

Lines above the facts say when an analysis was incomplete or the scope or
configuration changed. The same settings written in another place, for example
paths as an argument instead of `paths:`, also count as a changed configuration.
Without differences the answer is `No changes in recorded facts.` Check scope changes before attributing a difference to
code. See [assignment details](../rules/architecture/coverage.md#snapshot-assignment)
for matching, failed criteria and exclusions.

## Limits and complete exports

```bash
vendor/bin/qmx snapshot:export "$id" --format=json --output=graph.json
vendor/bin/qmx snapshot:export "$id" --format=dot --output=graph.dot
vendor/bin/qmx snapshot:export --path=src --path=lib --format=dot
```

Text and JSON previews have stable order and report truncation, including
nested lists. `--limit` defaults to 50. Graph and view queries suggest nearby
names for unknown classes, views or groups (exit 3). Metric queries require
exact keys and view names. To list views, run `snapshot:show ID` with the
same ID and cache directory. A parse failure can leave a valid
snapshot with `complete: false` and `failures`. Queries warn; a missing link
in that result proves little. Export refuses incomplete evidence with exit 4.

View groups with `name: null` contain reached classes without a layer; text
shows `(no layer)`.
When grouped by view, `deps`, `dependents` and `edges` can include alternative
layers for an uncertain assignment. One reference can appear under several
groups, so adding group counts can overcount distinct references.
View cycles skip links with an uncertain endpoint. `uncertain: true` means some
assignments could not be established, so other cycles may be missing.
Path previews allow up to 50,000 paths and displayed steps combined.
Reduce `--limit` or `--max-paths` if the request exceeds this budget.

For live exports, repeat `--path` to select analysis roots. A fixed ID rejects
`--path`. Live exports validate the full analysis configuration, including rules.
`snapshot:export` defaults to a text preview. JSON and DOT exports ignore the
preview limit. JSON includes `scope`, `complete`, `failures`, `coverage`,
`views`, `viewDetails` and `assignments`, without private freshness data.
`viewDetails[].policy` includes nonempty `requiredRoots` (directory to layer
list) and `requiredRootExceptions` (file to reason). When present, `directionUses`
lists `from`, `to`, `roots` and the optional `reserve` reason. Relation filters
remain in `allow`. Run `check` to verify current use. `snapshot:diff` reports
their changes under `policy` even when membership is unchanged. For example,
`requiredRoots[0].layers[0]` and `requiredRootExceptions[0].reason` refer
to entries in byte-sorted path order. Saved policy cannot establish that
the directories and files are present today.

The export also includes selected directions, their root references and
reserves with reasons when configured. `snapshot:diff` reports changes to
this policy even with identical layer assignments. Use `check` on the source
tree for a live verdict: a snapshot stores neither the selected witness nor
proof that the permission is unused.

Read `nodes[]` for each declaration, including isolated ones. `status` is
`declared`, `external` or `unresolved`; `kind`, `file` and `line` are null
for nodes without a local declaration. Each `edges[]` occurrence keeps its
`source`, `target`, `sourceDeclaration`, observed spellings, `shape` and
`sites[]` with `file`, `line` and `kind`. Keep repeated rows even when their
line numbers match. DOT preserves isolated vertices and repeated directed
links. See [CLI options](cli-options.md#snapshot-export) for DOT filters.

In full JSON exports and JSON query results (including `snapshot:diff`),
text values such as names and paths can be strings or single-key objects.
Keep ordinary strings unchanged: `"%FF"` is a literal percent sign and two
letters. For invalid UTF-8, `{"%":"%FF"}` represents the single byte `0xFF`.
Percent-decode only the object's `%` value, exactly once (PHP: `rawurldecode`).
A literal `%` inside that value is encoded as `%25`. History summaries such
as `snapshot:show` display escaped bytes in plain strings without this object
marker. Use the export or a query to recover the original bytes.

## Storage and retention

`snapshot:list` shows the newest publications first. `snapshot:prune` keeps
all pins and the latest five unpinned publications per scope across builds.
Both inspect the publication metadata only. A listed file can still fail
full validation. Entries with unverifiable metadata are skipped.

The SQLite layout is private. QMX keeps the history metadata and pins of
older JSONL snapshots without converting their contents. For an incompatible
ID, use the creating build or rerun `snapshot:create` on the original inputs
for a new ID. Strict reads and the copying fallback need temporary disk
space for each open database, including both sides of a diff.

Run commands from the same project root: history is keyed by its canonical path. Fixed reads need no PHP inputs,
project YAML or installed project dependencies. They do not check freshness.
An unknown ID, incompatible build or detected damage produces an error
(exit 3) without switching to a different analysis.
Use the same QMX and PHP parser builds, PHP and PCRE versions and
`short_open_tag` setting. Even a PHP patch update can make a pinned
snapshot incompatible. A pin protects against cleanup only.

Snapshots use the user cache directory or an explicit `--cache-dir` outside
the checkout. Relative overrides resolve from the working directory.
Pass the same override on every command. YAML `cache.dir` and
`--no-cache` apply to AST caching. Keep the directory private: the file
contains local paths and evidence about the installed dependencies.
Publication requires a filesystem supporting hard links. A failed write
can leave a temporary file; it never replaces an earlier snapshot.

Keep report, profile and log destinations outside the snapshot directory.
`check` and `snapshot:export` refuse named targets there, including other
projects' snapshots. During capture and live verification QMX also protects
existing Composer inputs as it discovers them. This cannot undo earlier
log writes or shell redirection with `>`. Missing files have no identity to
protect. Avoid using dependency files or their aliases as output targets.

## PHP snapshot access { #php-snapshot-access }

For live analysis from PHP, run `snapshot:export --path=src --format=json`.
To keep an ID, run `snapshot:create src/ --format=json` and read `id`.
For an in-process read, inject `Analysis\Snapshot\Contract\Storage\CurrentSnapshot`
into your service. All namespaces here are relative to `Qualimetrix`.
QMX registers `CurrentSnapshot` privately. Register your consumer on the builder
returned by `Infrastructure\DependencyInjection\ContainerFactory::configure()`
before compiling the container.

Call `CurrentSnapshot::fixed($files, $id, $build, $limits)` on that instance:

- From the original project root, obtain `$files` with
  `Infrastructure\Cache\Contract\SnapshotLocation::open($directory, $protect)`.
  Pass the original `--cache-dir` or `null` for the default. Supply a
  `Closure(Core\FileTarget\FileIdentity): void` that registers each snapshot file as protected
  against writes.
- Use the full `$id`. For `$build` and `$limits`, use
  `Infrastructure\Console\Snapshot\SnapshotSession::build()` and
  `SnapshotSession::limits()` from the same QMX installation that created the
  snapshot. A snapshot of another build is refused as incompatible.

`fixed()` verifies the full payload checksum, including when you only need
the summary. The returned `SnapshotSelection` exposes `summary` and `graph()`. Read
`complete`, `failures` and `coverage` from `export()`. For live reuse,
`CurrentSnapshot::select()` also requires the run configuration, capture
scope, freshness mode and a separate `Closure(int, int): void` to register
each Composer input's device and inode. It returns a selection or a string
explaining why a refresh is needed.

`fixed()` loads the summary first. Graph and view reads can fail later;
handle errors through the last iteration. QMX never substitutes another ID
or retries a failed deferred load. A selection, a lazy iterable and its active
iterator can each keep the private copy open. Release all references when
done; no explicit close is required. For independent validation, call
`CurrentSnapshot::validate($files, $id, $build, $limits)` for a `ValidationSummary`.

For several questions on one held snapshot, call
`CurrentSnapshot::questions($files, $id, $build, $limits, $read)` with a
`Closure` accepting `Analysis\Snapshot\Contract\Storage\FixedQuestions`.
Use its public `summary` array and these methods inside the callback only:

- `ask(string $question, array $arguments, int $limit): array` for graph and
  view queries, with the same arguments as `SnapshotSelection::ask()`;
- `metricShow(string $subject, int $limit): array` for a canonical subject;
- `metricRank(array $criteria, int $limit): array` with string `key` and
  `level` and nullable strings `minimum`, `consumers` and `marked`.

Keep the answers. The reader cannot export and closes when the callback
returns or throws. `questions()` and the individual `CurrentSnapshot` metric
methods use the [ordinary fixed read checks](#validation).

Storage adapters implement `ProjectFilesInterface` directly. `beginImage()`
returns a `PendingImageInterface`. `hold()` and `holdPair()` supply one
opener per input. On a hit `latest()` returns the ID and an opener. Invoke
each opener once with the expected build after releasing the catalog lock.
Keep these openers strict. Add `holdForQuery(string $id): Closure` with the
same lifetime as `hold()` for ordinary questions only. Only this opener may
skip the full payload checksum.

Implement `ImageSessionInterface::recordRange($section, $first, $count)` with
one-based positions and exact positive counts. Return the same tuples as
`measurements('subjects')` from `subjectByCanonical()`, `subjectById()` and
`classSubjects()`. The last returns logical classes and declarations in ID
order. `PendingImageInterface::checkpoint($bytes)` checks the next allocation
against the current write budget while building indexes.

**See also:**

- [Modular monolith boundaries](../guides/modular-monolith-boundaries.md) — which query answers which question
- [Investigating architecture](../guides/architecture-investigation.md) — the order of the whole investigation
