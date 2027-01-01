# Baseline
<!-- man: guide baseline -->

A version 15 baseline records accepted groups as reported-magnitude ceilings.
It preserves a deliberate acceptance, including its discovery exclusions.

## Create and use a baseline

```bash
bin/qmx baseline:generate baseline.json src/
bin/qmx check src/ --baseline=baseline.json
```

Commit the reviewed file with your project. A comparable breach is promoted to
Error; an inapplicable or incomparable group retains its normal severity.

## One-run ratchet { #ratchet }

Accepted debt is a ceiling: an accepted group that grows is reported at Error and
fails the default run. New warnings and entries nobody needs any more do not. Name
them in [`fail_on`](../getting-started/configuration.md#fail-on-map) and one `check`
holds all three:

```yaml
fail_on:
  default: error
  'complexity.*': warning
  design.god-class: warning
  baseline.unused-entry: warning
```

```bash
bin/qmx check --baseline=baseline.json                    # CI: fails and lists what failed it
bin/qmx baseline:update baseline.json --remove-stale      # locally: tighten and remove stale, one run
```

Commit the baseline diff with the code. The CI job must not pass `--fail-on`, which
replaces the map.

A run over part of the project reports no entry outside it as stale. It cannot
compare accepted groups that depend on the whole run, such as `cohesion.*`,
`coupling.*` or `design.dit`: they come back with their own severity and fail the
run if the policy says so, marked `not compared: outside-coverage`. That
includes the [generated hook](git-integration.md), which passes staged files as
paths. Analyse everything and narrow the report instead:

```bash
bin/qmx check --baseline=baseline.json --report=git:staged
```

## Accepting class-cycle dependencies { #class-cycle-sites }

PHPDoc references can close a cycle. On upgrade, inspect the whole component:
native references can become cycle sites too. A `docblock` reference has
its own dependency kind, so accepting a native reference between the same
classes does not cover it. Repeated mentions of the same target in the
same source declaration count toward the `docblock` group's ceiling.

Version 15 still accepts an `architecture.circular-dependency` summary by sorted member list and measures its size in classes. After upgrading, each internal reference also produces an `architecture.cycle-edge` finding by default. Accepting the summary covers none of these sites.

Run the new binary on the verified pre-upgrade revision with the original full inputs and exclusions. Review all new sites before accepting them together:

```bash
bin/qmx check src/ --baseline=baseline.json --format=text --detail=all
bin/qmx baseline:update baseline.json src/ --accept-new=architecture.cycle-edge
git diff -- baseline.json
```

Check that unrelated ceilings and modes stayed intact. Regeneration would accept all measured debt. To keep summaries alone, set `report_edges: false` on `architecture.circular-dependency`. Before downgrading, restore the previous baseline, configuration and source directives together.

Each edge has a count ceiling per exact source declaration, logical target and dependency kind, independent of the view, component, line and severity. A new kind creates a new entry. If two accepted uses become three, even on one line, a comparable ratchet run promotes all three to Error. Suppress mode hides all three. Review the diff to identify the added use.

Disabling or deselecting sites leaves their entries unmeasured. Re-enabling them restores comparison. Changing `ignore_relations` or lowering `max_cycle_size` can instead leave stale entries on a complete run. Confirm disappearance with full coverage before cleanup. A narrow run cannot establish absence outside its scope or reliably tighten a partial count.

## Migrating to views

Replace `coverage-gap` with `coverage` in YAML. Keep one configuration with stable view names. Every layer-policy identity now includes the view in its occurrence, even `default`. The baseline stays at version 15. Class-cycle identities are unchanged. Two shorthand files both mean `default` and can still accept each other's findings.

Review a full run before accepting debt. Generate a candidate **beside** the old file with identical paths, exclusions and enabled rules. Compare both files and keep only reviewed replacements, preserving unrelated ceilings. Renaming or removing a view retires its identities. No converter or channel rename can recover the intended view.

```bash
bin/qmx check src/ --baseline=baseline.json --format=json
bin/qmx baseline:generate candidate.json src/
bin/qmx check src/ --baseline=candidate.json
```

`architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` and `architecture.group-cycle` have separate ceilings per view, exact source declaration (file and ordinal), logical target and dependency kind. Repeated sites increase the count. Multiple declarations of the target multiply the count only for layer violations, internal access and contract leaks. Group cycles count each recorded site once per view. A changed line alone does not reset acceptance. In comparable runs an excess promotes the whole group to Error. Narrow scope can leave present groups `not-compared` at normal severity and absent groups unjudged. Confirm stale entries on a complete run before cleanup. Inline and configuration suppressions by channel still span views.

For `architecture.contract-leak`, the layer name, mode and member visibility stay out of the key. Under `strict`, changing `private` to `public` with the same count in the group preserves acceptance even though the API now exposes the type. Under `signature`, that change can add a counted reference.

For [group cycles](../rules/architecture/cycles.md#group-cycle), changing the component, return route or pair totals leaves the key intact. Replacing a class pair in the same direction can leave the total unchanged but produces a stale entry and a new identity on a complete run. An accepted `architecture.internal-access` can therefore stay accepted when only its cycle explanation changes. Before downgrading to a version without group cycles, restore configuration, inline directives and baseline together. A reader that supports the baseline format but lacks `architecture.group-cycle` loads those entries as inert. Enable `baseline.unused-entry` to see them.

### Incomplete group-cycle evidence

When every permission has exact endpoints, preflight proves that the ones without [`allow_cycle`](../rules/architecture/dependencies.md#allow-cycle) form no cycle, and marked ones never count. Uncertain assignments in that view alone do not block baseline generation, cleanup or directive checks. Previously accepted cycles can become stale when permissions change.

In a view requiring runtime cycle checks, a missing graph or uncertain endpoint can hide a distant return path even when every file was read. This gap affects the whole `architecture.group-cycle` channel across views. A definitely unassigned endpoint simply contributes no edge. Inspect assignments with `snapshot:views:assignment` and rerun over the full scope.

A [forbidden route](../rules/architecture/reachability.md#forbidden-reach) keeps both boundary edges in its identity. A relevant assignment gap can hide a route anywhere in that channel. The unreached channel also loses proof of absence when no root is proven or a possible root reaches additional names. In either case QMX protects existing entries across the affected channel, withholds directive judgements based on absence and refuses `baseline:generate` (exit 4) without replacing the file.

- Proven sites and breaches still count. Absence cannot prove an entry stale (`not-compared`, `analysis-incomplete`), and lower counts cannot tighten the baseline, even in suppress mode. Cleanup cannot retire these entries on that evidence.
- An otherwise unused suppression that could reach such a class finding (exact, prefix or blanket) is unmeasured (`scope-unmeasured`). The same baseline safeguards cover `annotation.unused-directive` in affected files.
- Filtering out a rule can also leave a suppression unmeasured. `baseline:update` keeps the file's existing unused-directive ceiling and cleanup cannot infer that it is stale. Fresh generation captures only visible findings; select all relevant rules before replacing a baseline.
- `baseline:generate` exits 4 without writing even with `--force`. `baseline:update --accept-new` skips affected identities with `analysis-incomplete`; independent complete ones remain eligible. `--record-exclusions` cannot rewrite affected entries on incomplete evidence.

## Earlier declaration-evidence migration

The source declaration determines ownership.
Parameter/return dependencies keep `type_hint`; promoted-property dependencies
use `property_type`, and constant declarations use `constant_type`. Former
`union_type` and `intersection_type` relation entries are inert; these syntax
forms now live in the graph's `shape` object.

The same applies to references inside attribute arguments (`Repo::class`,
`new Foo()`, and the like): their edge kind is now `attribute_argument`, so a
baseline entry for such an edge changes its `edge.type` identity and shows up as
one stale and one new entry. Add `attribute_argument` to the policy's
`relations:` if the reference is allowed.

Review the findings before changing acceptance. Keep the existing baseline;
add new source identities and remove only explicitly selected old identities:

```bash
vendor/bin/qmx check src/ --baseline=baseline.json
vendor/bin/qmx baseline:cleanup baseline.json src/
vendor/bin/qmx baseline:cleanup baseline.json src/ --disable-rule=architecture.layer-violation
vendor/bin/qmx baseline:update baseline.json src/ --only-rule=architecture.layer-violation --accept-new=architecture.layer-violation
vendor/bin/qmx baseline:cleanup baseline.json src/ --remove=SELECTOR_FROM_REPORT
```

The first two cleanup commands are **read-only reports**. The ordinary report
can name retired relation entries as inert; an old valid target-subject entry
can remain outside coverage when exclusions prevent proving its absence.
The second report deliberately leaves layer violations unmeasured and publishes
the old layer selectors as `unmeasured` or `malformed`. Copy those selectors from
that report, then run the final command once for each old layer entry you choose
to remove. Do not reuse hashes from another project or infer a selector from an
occurrence id. `--accept-new` only adds previously unseen groups; it neither
loosens nor tightens existing ceilings. Unrelated tightened and suppress entries,
recorded scope and exclusions remain intact. Neither `--force` nor a regenerated
baseline is needed.

The migration fixture has four old layer entries and five current source
findings: its target annotation no longer hides an incoming violation. Move an
intended outgoing-edge exception to its source declaration. A target annotation
is reported unused only when directive coverage can judge it; a baseline with
exclusions does not guarantee that answer. See [layer suppression](../rules/architecture/dependencies.md#suppression).

## Git events and inline controls { #git-events }

`architecture.membership-change` and `architecture.new-declaration` describe
one [comparison](git-integration.md#movement). Baseline commands never run
it. Generation omits events; `baseline:update --accept-new` rejects their
names before writing. Neither ratchet nor suppress mode can hide, promote
or attach an accepted level to an event. File coverage still governs ordinary
ceilings even when the comparison alone causes exit 4.

The format remains v15. An otherwise valid event row, even after a channel
rename, is inert (`change-event-channel`). Explain and the unused-entry
audit identify it. Update, exclusion recapture and automatic cleanup leave
it intact; remove it explicitly after review.

Inline selectors targeting only events are refused. Mixed prefixes and
blanket ignores still reach eligible ordinary findings. Events cannot count
as directive usage or affect either threshold sweep. Use
[configured exclusions](../getting-started/configuration.md#git-events) instead.

## What is measured

Capture and comparison use the same post-rule findings after inline suppression
and configured path/namespace suppression, before report Git projection.
`--no-suppression-annotations` restores report findings after this seam and does
not widen measurement. Audit and configuration-error channels are not captured.
Magnitude entries store complete vectors; occurrence entries store counts.
Identity includes typed subject, channel, optional occurrence and dependency edge.

The configuration errors include the eight layer-policy diagnostics (
`architecture.coverage-gap`, `architecture.unreachable-layer`,
`architecture.potential-shadow`, `architecture.view-refinement`, `architecture.empty-template`,
`architecture.pending-layer-matched`, `architecture.required-root`, `architecture.direction-use`) and the three inline-directive diagnostics (
`annotation.unresolved-directive`, `annotation.unsupported-threshold`,
`annotation.invalid-threshold`).

Proven [namespace limit misses](../rules/coupling.md#namespace-limits)
(`coupling.unmatched-cbo-limit`, `coupling.unmatched-ce-limit`) are configuration
errors too. Correct the selector and remove an inert old record with
`baseline:cleanup baseline.json --remove=<selector-from-report>`.

Comparison requires complete analysis and compatible evidence for the whole
identity group. Baseline-owned `RunCoverage` combines current paths, recorded
paths/exclusions, `AnalysisCoverage`, metadata and subject-region evidence.
Exact files can be judged without a complete Composer roster; namespaces and
run-dependent channels require their wider region. Unknown metadata does not
mean absence. Equal path sets and exclusion definitions can establish equality
without a metadata scan; changed definitions require evidence about their delta.
A project subject always requires whole-region coverage.

A missing exact file or declaration needs a positively present recorded root
that contains its path before absence becomes stale. A directory alias can
supply that evidence when its canonical target contains the subject. A removed
recorded root or unknown metadata cannot. A run-wide producer's deleted exact
subject can still be stale; a present subject requires its wider population.
Without a current member proving PSR-4 containment, namespace absence needs the
whole region. Without a baseline entry, `baseline:explain` instead requires a
captured source root, a selected containing root and positive directory presence.

A complete comparable missing group is **stale**. An absent unselected producer
is **unmeasured**. An absent entry beyond the selected scope is **outside coverage**.
If exclusions differ or analysis is incomplete, absence can also leave an entry **not-compared**. A present
incomparable group is **not-compared** and keeps its own severity, accepted level
and reason. Incomplete analysis never establishes acceptance, breach or staleness.
One nonfinite magnitude makes the entire group's magnitude vector unavailable;
no finite fragment is compared or captured. Occurrence groups count all members.
A comparable breach promotes every group member to Error. Suppress mode waives
quantitative comparison after identity applicability is established.

## Lifecycle commands

The four analysing commands accept configuration, presets, rule selection/options,
include-generated/include-autoload-dev, cache, workers and memory options.
They do not accept CLI suppression narrowings. Incomplete analysis returns 4
before mutation, even with --force. Existing bytes remain untouched.
Check, update, cleanup, explain and rename-channels preflight present documents
once before analysis/carry. Invalid grammar refuses early; configured channel
semantics are resolved later from the same immutable byte snapshot. Storage and
lock failures, a baseline changed during a write, and an unreadable baseline are
environment exit 3; unrelated runtime defects exit 5. A refusal before analysis
starts publishes no profile.

The top-level `generated` timestamp must include a UTC offset, for example
`2026-08-05T12:00:00+03:00` or `2026-08-05T09:00:00Z`. An invalid timestamp,
including one containing a null byte, causes a configuration error (exit 3).

Generate, update and writing cleanup prepare a private sibling before analysis.
The parent must permit creation and replacement even when the final file exists.
They publish complete bytes atomically after identity and content-hash checks;
no-op update/cleanup preserve the final bytes and inode. SIGINT/SIGTERM before
publication discard the own sibling and return 128 + signal when pcntl and
exclusive signal ownership are available. Otherwise ordinary atomic publication
proceeds without replacing foreign handlers, and interruption may leave the
private sibling. Replacing handlers during a guarded operation is unsupported.
SIGKILL, cleanup failure and already published targets are also outside that
guarantee.

### Generate
<!-- man: command baseline:generate -->

```bash
bin/qmx baseline:generate baseline.json src/
bin/qmx baseline:generate baseline.json src/ --mode=suppress --force
```

Ratchet is the default mode. Suppress accepts a captured applicable identity
regardless of quantitative growth. Force replacement discards old acceptance;
it is not a migration. The destination parent must exist and permit atomic
sibling publication. File modes, locking and content-hash CAS are preserved.

**See also:**

- [`baseline:update`](#tighten-after-repairs) — tighten the file after repairs instead of generating it again

### Replace an older baseline

v15 is current and v14 still loads (its closure entries are retired, see [Migrating from version 14](#migrating-from-version-14)). For v13 only, retain entries, scope and generated time, change
version to 14 and explicitly add the original exclusion definition, then follow
the version 14 migration; never edit the number on to 15. The exclusion
definition looks like this:

```json
"exclusions": {"patterns": ["subtree:vendor"], "generated": "excluded"}
```

Patterns use explicit exact/subtree/regex selectors; generated is included or
excluded. Do not infer the old acceptance definition from current configuration.
Unknown envelope, entry, edge or exclusion keys refuse with their position.
Known unusable entry values remain inert. Older identity formats require
reviewed remapping; fresh generation accepts new debt rather than converting it.
A malformed subject bucket written as a JSON object keeps its object container
when other subjects are updated. Adding an entry at that same subject refuses
before replacing the file. Review the cleanup candidates and remove that bucket
with `baseline:cleanup --remove=<selector>` before accepting the new entry;
cleanup only lists candidates by default.

### Migrating from version 14

Version 14 named a closure by its rank among all closures of the file; version
15 names it under its enclosing declaration (`App\A::rows::{closure#1}`).
A version 14 file still loads, but every entry under a closure key is inert as
`retired closure identity` and accepts nothing. Every command that writes version
15 from it (`baseline:update`, `baseline:cleanup --remove`) refuses (exit 3,
nothing written) while one remains. `baseline:rename-channels` writes the version
it read, so its output stays version 14 with the entries still retired.

Do not convert the file by editing `"version": 14` to 15. The number is the only
marker of the old closure keys: under 15 they load as live keys and silently
accept whichever closure holds their number. One procedure:

```bash
bin/qmx baseline:cleanup baseline.json src/
bin/qmx baseline:cleanup baseline.json src/ --remove=SELECTOR_1 --remove=SELECTOR_2
bin/qmx baseline:update baseline.json src/ --accept-new=code-smell.debug-code
```

1. List the retired entries (the first command is read-only).
2. Remove all of them in one call; it writes version 15 and keeps every other
   entry. Two entries of one duplicated closure identity share one selector,
   which removes both.
3. Findings in those closures now have no baseline entry. Fix them, or accept them with
   `--accept-new=<channel>`, which accepts every new identity of that channel:
   review the diff.

Do not use `baseline:generate --force`: it re-captures unrelated ceilings.

### Tighten after repairs
<!-- man: command baseline:update -->

```bash
bin/qmx baseline:update baseline.json src/
bin/qmx baseline:update baseline.json src/ --accept-new=architecture.layer-violation
bin/qmx baseline:update baseline.json src/ --record-exclusions
```

For `architecture.layer-violation`, `architecture.internal-access` and `architecture.contract-leak`, a scan of the source file can show an edge but miss other declarations of the target class. An update covering less than the recorded scope normally exits with code 3. With `--force`, a lower count on that partial run is marked `not compared` and the limit stays unchanged. Run the update over the recorded scope to confirm a reduction.

Ordinary update only tightens existing accepted groups. Its recorded-scope guard
can be bypassed with --force, which cannot establish comparability or permit
incomplete analysis. It preserves recorded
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
groups refuses the whole write. These options and `--remove-stale` cannot combine.

An absent `file:` or exact `declaration:` entry is removable as
`exclusions-removed-population` only
when a complete inventory and the exact recorded-scope run prove its own
present PHP file newly excluded, with unchanged generated policy. Cleanup
offers the same selector. Relation entries without source provenance still
refuse when their required group is unavailable. Update names every outcome
before refusing the whole write; successful entries are never published alone.
`--accept-new` uses the ordinary scope guard; `--force` bypasses only that guard.

Repeated JSON member names refuse only for envelope and subject keys in a fully
recognized canonical layout. Entry objects and noncanonical fallback retain
native `json_decode` last-member behavior; duplicate detection is not guaranteed
there, including a canonical prefix followed by a declined layout.

Normalized accepted payload is preserved for arbitrary human JSON input.
Exact unchanged entry bytes are guaranteed only for canonical writer-produced
entries; arbitrary field order and numeric spelling may be normalized.

**See also:**

- [`baseline:cleanup`](#stale-removal) — remove only the entries you select
- [`baseline:explain`](#explain-a-boundary) — why an entry has its boundary

### Inspect and remove stale entries { #stale-removal }
<!-- man: command baseline:cleanup -->

```bash
bin/qmx baseline:cleanup baseline.json src/
bin/qmx baseline:cleanup baseline.json src/ --remove=<selector>
bin/qmx baseline:update baseline.json src/ --remove-stale
```

Default cleanup lists candidates without writing. Remove only reviewed selectors;
repeat --remove for several entries. A shrinking group that still fires is not
stale. Unmeasured/outside entries do not prove repair. Old undeclared subject
levels remain inert rather than becoming zero-count groups. If a selector names
only inert duplicate-identity contenders for the same identity, removing it
removes every contender. Other selector collisions still refuse as ambiguous.

`baseline:update` reports the action separately from the comparison. A `not compared`
line can identify an `unmeasured` entry or one `outside coverage` before the reason code.
In either case the entry stays unchanged.

A stale entry means nothing is reported for it, not that the code was fixed: a
loosened threshold silences a finding too. Check which it was first. Then remove
single entries by selector, or all stale entries with `baseline:update --remove-stale`,
which also tightens the rest. It prints each removed entry and, per channel,
`complexity.wmc: removed 40 of 41`; a channel that lost nearly everything usually
means looser settings. Entries that were not compared or cannot be applied stay.

Removing an entry too early loses the record of what was accepted, not the
finding: if it returns, its verdict is `no-entry`. Restore the entry from Git.

**See also:**

- [`baseline:update`](#tighten-after-repairs) — lower the boundaries that the code no longer needs

### Carry a baseline onto renamed channels
<!-- man: command baseline:rename-channels -->

```bash
bin/qmx baseline:rename-channels baseline.json channels.tsv
bin/qmx baseline:rename-channels baseline.json channels.tsv --format=json
```

A tab-separated map has old/new channel names. The command analyses no source,
substitutes only named channel values, preserves entries/scope/exclusions/generated,
and refuses newly created identity collisions. Shared closed grammar applies;
unknown keys are not carried. Entry selectors change when channel identity changes.

`baseline:update` and `baseline:cleanup` refuse with exit 3 and a stderr reason when the run does not cover the baseline's recorded scope and `--force` is absent. A run covering that scope is accepted.

### Explain a boundary
<!-- man: command baseline:explain -->

To see why a namespace has no finding, repeat the paths and rule options from `check`. No snapshot or baseline is required.

```bash
bin/qmx baseline:explain 'ns:App\Billing' src/
bin/qmx baseline:explain 'ns:App\Billing' src/ --channel=coupling.ce --format=json
```

For example, one outgoing dependency under an imported `exact:App\Billing` limit of 2/3 gives `own: 1`, `below warning` and a next warning at 2. The answer names the winning selector and the source of each threshold. The next boundary describes the comparison only. A future finding could be suppressed or accepted by the baseline.

Ce, CBO and distance use the namespace's own declarations. `disabled` and `filtered` identify the selection decision. A failed gate explains why the rule skipped a comparison, for example too few own classes for CBO. Only `applied: true` means the rule judged the value against that band. A breach can be `suppressed`, `accepted` or `live`. A missing value differs from zero. The selected paths matter even on a complete run.

`--format=text` is the default. JSON returns one document with `meta`, `subject`, `status` (`current`, `baseline-only`, `empty` or `incomplete`), `complete`, `scope`, `projectScope`, `analyzedFiles`, `reasons`, `boundaries`, `unidentifiedEntries`, `decisions` and `manual`. Match a boundary's `configuredThreshold.state: decision` to its row by channel and level. Other states are `configured`, `not-applicable` and `unresolved`. Subjects without supported controls have an empty `decisions` list. `--channel` filters both lists by exact identity.

Each `boundaries` row describes one identity:

- `channel` and `level` identify the check and subject level. `occurrence` distinguishes repeated findings. `edge` identifies a dependency by `target` and optional reference `type`. `view` names the current policy view. These three fields can be `null`. `locations` lists current `file:line` sites in report order.
- `current.state`: `reported` means findings exist, `nothing-reported` means none remain, `not-measured` means the run lacks a measurement, `outside-coverage` means the scope cannot establish absence, `not-compared` means comparison was unavailable, and `level-not-reported` means the channel does not cover `subjectLevel`. In the last case `declaredLevels` lists the supported levels. `reason` gives a reason code when available.
- `current.shape` is `occurrence` (count), `magnitude` (numeric values) or `null` when unavailable. `count` counts current findings. `magnitudes` is a complete vector or `null`; `membersWithoutMagnitude` counts missing numeric values.
- `baseline` is `null` without an entry. Otherwise `verdict` (also `decisions[].baselineVerdict`) is `accepted`, `worsened`, `stale`, `unmeasured`, `outside-coverage`, `not-compared` or `inert`. `reason` gives the comparison reason when known. `mode` is `ceiling` or `suppress`; `ceiling` holds the recorded `count` and nullable `magnitudes` (`currentCount` is `null` here). Inert rows have neither mode nor ceiling. Their `inert` object and rows in `unidentifiedEntries` give the stored `selector`, `channel` if readable, `reason` and `detail`.
- `configuredThreshold` gives `state` and a numeric `value` for `configured`, or a null value for `not-applicable` and `unresolved`. A `decision` gives `channel` and `level` instead. `annotation` is `null` or names the matching `rule`, source `line`, `warning` and `error`; a null axis stays unchanged.

`cause` and `exclusion` in `decisions` are descriptive strings. Do not split them on punctuation: a pattern can itself contain commas.

Each `decisions` row describes one control:

- `channel`, `level` (`namespace`) and `metric` identify the comparison. `value` is the own measurement or `null`; `complete` says whether analysis finished.
- `selection` is `selected`, `disabled` by configuration, `filtered` by a rule filter or `outside` for a namespace with no matching limit in `named` mode. `disabled` and `filtered` take precedence. `cause` identifies the deciding statement when available. For `outside`, `cause` is `no-matching-limit`, `eligibility` is `not-judged`, and `gate` and `evaluation` are `null`.
- Only Ce and CBO report `mode` (`all` or `named`), its source `modeSource`, `removed` and `fallbackIgnored`. Each item in `removed` names a removed `selector` and its `source`. Restoring a pair clears its removal. Both source fields use the same structure as `warningSource`. When no limit matches, `all` selects the fallback and `named` sets `fallbackIgnored: true`. The fallback thresholds remain visible in `band`.
- `eligibility` is `not-judged` for an unselected cell, `partial` for incomplete input, `ineligible` for a failed prerequisite, `missing` for unavailable evidence or `evaluated` for a completed comparison. `gate` and `reason` name the first failed prerequisite and its explanation. Without a gate, `subject-absent` means a `baseline-only` subject; `evidence-missing` means the current subject lacks an observation.
- `band.warning` and `band.error` are numeric. Each `warningSource` and `errorSource` has `kind`, `name` and a recursive `imported_by` chain ending in `null`. A file uses `file`, a command-line option uses `cli`; `default`, `override` and `unknown` can have no locator. `selector` names the winning limit or is `null` for fallback. `minClassCount` (CBO), `minTypeCount` and `includeNamespaces` (distance) describe the configured gates. An empty list uses project namespaces.
- `applied` means a comparison can be reported. `evaluation` is `below`, `warning` or `error` **before the baseline ceiling**. A worsened warning can therefore appear as an error in `check`. `next` gives the next `axis`, `value` and `source` in the same format, or `null` if none is known. Crossing it does not guarantee publication.
- `disposition` is `quiet` below warning, `suppressed` after exclusion, `accepted` by the baseline, `live` for a remaining breach or `unknown` when its fate cannot be established. `exclusion` names the stage and matching selector when available, including the first global namespace match or the rule's channel selector. `baselineVerdict` and `baselineReason` describe the separate ceiling decision or are `null` without an entry. A recorded `suppress` mode alone does not establish acceptance.

On partial input `incompleteReason` summarizes `reasons`; evaluation, next boundary and disposition are `null`. Invalid UTF-8 bytes are escaped as `%XX`; `invalidUtf8Replaced` counts repaired strings when present. `manual` is `qmx man`. An impossible subject can address exact inert rows by their stored key and optional channel even on empty input. Only `unidentifiedEntries` carries those selectors; no boundary or decision is inferred.

Complete answers exit 0 even for a breach. Invalid input or a confirmed unknown subject returns exit 3 and a JSON error envelope when requested. A failed analysis exits 4. Returned measurements are partial: check `reasons` and withhold conclusions about severity, acceptance and disappearance. If measurement could not start, JSON reports the error instead.

An audited selector left unjudged is `not-compared` (`configured-value-unjudged`); cleanup does not suggest removing it. Removing the last pair turns off that audit, leaving its entries unmeasured until explicitly removed.

An empty `--channel=` refuses with exit 3.

```bash
bin/qmx baseline:explain 'declaration:class:App\OrderService@src/OrderService.php' src/ --baseline=baseline.json
```

Copy the exact subject from the report. For a measured layer finding, `View:` identifies the policy beside `Occurrence:`. If only the stored entry remains, its occurrence key cannot recover the view name.

Separate baseline and now lines show independent acceptance and current evidence,
including without a baseline or with an inert entry. Current states are reported,
nothing reported, `unmeasured`, outside coverage, not compared and level not
reported. Undeclared levels list admitted levels. Unknown channel shape stays
unknown; nonfinite magnitude groups show total/missing counts without inventing a
partial vector. Stored caps, suppress mode and inert reason stay visible.

For example, if exclusions changed and no finding remains, `baseline: recorded 25 (not compared)`
describes the comparison decision. `now: outside this run's coverage` explains why
the current run cannot establish absence. Count this entry under `notCompared`.

### Intentionally empty excluded input

A complete run with no analysed files but deliberate authored/generated exclusions
can generate an empty baseline. Incomplete input still takes priority (exit 4).
Unknown metadata or exclusion is never proof that an accepted subject disappeared.

## Stale and inert entries

`--show-stale` counts complete comparable identities that disappeared, not
individual members repaired inside a surviving group. Stale and inert entries
produce the [baseline audit warning](../rules/baseline.md). JSON and HTML count entries in `baseline` even with `-q`. A higher threshold
can make an entry stale while the source stays unchanged. `no-entry` means
there is no recognised identity; old code and damaged entries can both lead
to this result. A recognised but inapplicable entry gives `not-compared`.
For duplicates the first reason in the [reason list](output-formats.md#json) wins.
Full ceiling judgement precedes Git/hook projection; project audit warnings remain
visible beside selected file findings. Narrow Run-dependent channels can be
not-compared rather than accepted or promoted.

**See also:**

- [GitHub Actions](../ci-cd/github-actions.md#quick-start) — a workflow with a baseline
- [Git integration](git-integration.md) — report only what a change touched


## Inline suppression
<!-- man: guide qmx-ignore -->
<!-- man: guide qmx-ignore-next-line -->
<!-- man: guide qmx-ignore-file -->

Use an inline suppression for an intentional exception rather than silently accepting it in a baseline. The tags work in PHPDoc, line comments, and block comments; place them on a separate line before their target.

| Tag                                           | Scope                 | Example                                                       |
| --------------------------------------------- | --------------------- | ------------------------------------------------------------- |
| `@qmx-ignore <channel> [-- reason]`           | Symbol                | `@qmx-ignore complexity.ccn:callable -- Legacy state machine` |
| `@qmx-ignore * [-- reason]`                   | All rules on a symbol | `@qmx-ignore * -- Generated mapper`                           |
| `@qmx-ignore-next-line <channel> [-- reason]` | Next line             | `@qmx-ignore-next-line code-smell.exit -- CLI entry point`    |
| `@qmx-ignore-file [channel] [-- reason]`      | Whole file            | `@qmx-ignore-file` or `@qmx-ignore-file -- Generated code`    |

### Comment-line grammar

A tag starts its **physical comment line**, after whitespace and comment
decoration (`//`, `/*`, `*`, `#`). A one-line `/** @qmx-ignore ... */`
is valid: PHP source may precede the comment, but prose inside the comment may
not precede the tag. A later exact tag in prose is refused as
`annotation.unresolved-directive`; write separate comment lines for separate
tags. Arguments must stay on the tag's own line, and a closing `*/` is never
an argument.

The tag spellings `@qmx-ignore`, `@qmx-ignore-next-line`,
`@qmx-ignore-file` and `@qmx-threshold` are exact. Near spellings at line start,
including case changes, underscores, spaces or a missing separator/`@`,
are reported as typos rather than silently ignored. Ordinary prose such as
`qmx ignores` is not a directive.

### Quote examples without addressing them

On a single line, surround an example with matching runs of one or more
backticks. They must have equal lengths; between the opening run and the tag
there may be only whitespace, comment decoration or backticks. A lone tick,
unequal lengths, or prose before the tag inside the span do not quote it.
For example, `` Write `@qmx-ignore complexity.ccn` `` documents a tag,
while `` `example @qmx-ignore complexity.ccn` `` is refused.

For multiline examples, open a fence after whitespace/decoration with at least
three backticks or tildes. The opener may carry an info suffix, but a backtick
opener's suffix cannot contain a backtick. A closer uses the same character
with at least the opening length, followed only by whitespace and an optional
comment closer. A shorter or mixed closer does not close it. A closed fence
quotes its contents; an unclosed fence reports directive-shaped lines inside
it as refusals and names the opening line.

### Declaration binding and member reach

A declaration-form suppression binds to the measured declaration it stands
on. Docblocks anywhere in a declaration header, including between attribute
groups or between `function` and its name, belong to that declaration.
Extraction reads the original source without modifying the cached AST.

A closure or arrow function binds when it is the direct value of an argument,
array element, return statement, expression statement or assignment chain
(`=` or `??=`). A named argument or array key before that value is allowed.
A call, ternary, array wrapper or other expression merely containing a closure
does not bind to it: move the comment directly before `function` or `fn`.
A statement containing no measured declaration is refused; use the physical
next-line form when that is the intended scope.

| Location of `@qmx-ignore`                           | Suppression reach                                                                |
| --------------------------------------------------- | -------------------------------------------------------------------------------- |
| Class, interface, trait or enum                     | Whole class-like declaration and its measured callable members                   |
| Method                                              | Whole method; class findings located on that method's lines                      |
| Function, closure, arrow function or property hook  | Whole callable                                                                   |
| Property with hooks                                 | Whole hooks; class findings on the property's lines                              |
| Property without hooks, class constant or enum case | Class findings on that member's lines                                            |
| Parameter                                           | Callable findings on that parameter's lines                                      |
| Promoted parameter                                  | Parameter lines in callable and class findings; whole property hooks, if present |

A member annotation cannot suppress a whole-class finding located on the class
line or a finding on a neighbouring member. Reach uses inclusive **line**
ranges, so parameters sharing a line cannot be distinguished by column.
An explicit `:level` must be declared by the channel and reachable at this
location: `:class` on a method or promoted parameter is lawful;
`:callable` on a constant or property without hooks is refused.
A bare channel selector covers the reachable levels without inventing another
level check.

`@qmx-threshold` does **not** gain member containment: class-like declarations
retune themselves and their measured callables; methods/functions/closures/
arrows/hooks retune themselves; a hooked property retunes its hooks.
A plain property, constant, enum case or parameter has no threshold binding.

### Physical sites and blanket controls

Every read tag is one authored site even if it creates several declaration
bindings. Suppressions and threshold diagnostics retain the tag's byte
position: identical tags in two comments on one line remain separate sites.
A next-line site's reported line is the tag line; its target is the line
after the end of the comment, including for multiline comments.
Threshold overrides do not carry a position, so overrides of the same rule on
the same line still coalesce.

`@qmx-ignore *` and a bare `@qmx-ignore-file` are judged effective when they
silence a produced finding and inert when they do not. They cannot silence
`annotation.unused-directive` or `duplication.clone`, and configuration-error
findings remain exempt from annotation suppression. An explicit selector
addressing either banned channel is refused; declaration/level reach is checked
before the ban.

### Reason separator

The channel argument and the reason are both bare words, so `--` is how you
tell them apart. It is **mandatory** on `@qmx-ignore-file` whenever the
channel is left out and a reason follows directly: `@qmx-ignore-file
Generated code, do not analyse` reads `Generated` as the channel, which
addresses nothing, and fails with `annotation.unresolved-directive`:

```
Suppression "Generated" addresses no channel. No declared name is close to it. Prose belongs after "--".
```

Write it as `@qmx-ignore-file -- Generated code, do not analyse` instead. On
`@qmx-ignore` and `@qmx-ignore-next-line` the channel is not optional — it is
always the first word — so `--` before the reason is optional there too; the
project's own convention is to write it anyway so all three tags read the
same way.

### Channels, not rule names

`@qmx-ignore`, `@qmx-ignore-next-line`, and `@qmx-ignore-file` address a **channel** — the exact `violationCode` a finding is reported under — not the producer rule that emits it. A channel selector is either:

- an **exact** channel name (`complexity.wmc`, `code-smell.eval`), optionally narrowed with `:<level>` (`complexity.ccn:callable`) when the channel reports at more than one level, or
- `X.*` for strictly the **descendants** of `X` — `X` itself is not included, so write two directives if you mean both.

A bare prefix without the star (`@qmx-ignore complexity`) is an error, not a guess at intent, and an `X.*` that matches nothing is an error too:

```text
Suppression "complexity" addresses no channel. Addressable names closest to it: complexity.wmc.
```

A producer can publish several channels. Each channel can also report at more than one level of the symbol tree — a class-level and a namespace-level view of coupling, or a method-level and a class-level view of complexity. The bare channel name addresses **every** level at once; the rules below are the ones where that matters, because their two levels disagree often enough that suppressing only one is the common case:

| Channel                | Levels               |
| ---------------------- | -------------------- |
| `complexity.ccn`       | `callable`, `class`  |
| `complexity.cognitive` | `callable`, `class`  |
| `complexity.npath`     | `callable`, `class`  |
| `coupling.cbo`         | `class`, `namespace` |
| `coupling.instability` | `class`, `namespace` |

Suppress every level with the bare channel name, or one level with `:level`, e.g. `@qmx-ignore complexity.ccn:callable`.

A channel can also be a computed metric, e.g. `@qmx-ignore health.cohesion` — valid as long as `computed_metrics:` still defines that metric. Removing the metric turns the annotation into an error: a dangling reference is the same mistake as a typo.

!!! warning "Eight layer configuration errors and Git events"
    [Git events](#git-events) are outside inline control even when addressed by a blanket ignore.

    `architecture.coverage-gap`, `architecture.unreachable-layer`, `architecture.pending-layer-matched`, `architecture.potential-shadow`, `architecture.view-refinement`, `architecture.empty-template`, `architecture.required-root` and `architecture.direction-use` are configuration errors, not debt: `@qmx-ignore` cannot suppress them, and a baseline can never accept them. Use `coverage: ignore` for the coverage diagnostic only. `architecture.layer-violation` is unaffected — `@qmx-ignore architecture.layer-violation` and baseline entries still work for it.

### When a directive is wrong

A directive that names something invalid, or that no longer fires, is not silently ignored — it becomes a finding of its own under the built-in `annotation.directive` rule, reported on the file that carries the directive. See [Annotation rules](../rules/annotation.md) for the full reference. Three of its four channels are configuration errors that end the run regardless of `--fail-on` and can never be baselined or suppressed:

| Channel                            | Fires when                                                                                                                                                                                                                                                                                             |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `annotation.unresolved-directive`  | the directive names a channel that does not exist (typo, a rule name where a channel was meant, an `X.*` matching nothing, or a removed computed metric), **or** it never became a directive at all — a `@qmx-` tag this tool does not read, or the declaration form written where nothing is measured |
| `annotation.unsupported-threshold` | `@qmx-threshold` targets a rule that declares no threshold override support                                                                                                                                                                                                                            |
| `annotation.invalid-threshold`     | the `@qmx-threshold` payload itself is malformed                                                                                                                                                                                                                                                       |
| `annotation.unused-directive`      | the directive is valid but nothing it addressed fired this run — ordinary cleanup debt                                                                                                                                                                                                                 |

Only `annotation.unused-directive` behaves like an ordinary finding: it defaults to `Warning`, its severity is configurable via the `unused-directive-severity` rule option (set `info` explicitly for the former severity), and it can be baselined, dropped by the top-level `suppress_paths` or narrowed by a git scope like any other channel. `suppress_namespaces` does not reach it — the finding's subject is the file the annotation sits in, which carries no namespace — and neither do the rule's own exclusions, which run before this channel is assembled. Like `duplication.clone`, no `@qmx-ignore` can silence it — a directive addressing it is refused as an `annotation.unresolved-directive` — so a baseline entry is the way to accept it in place. `@qmx-threshold` never counts toward it.

A tag with a typo, wrong line placement or no valid declaration binding is refused; a property suppression now has bounded member reach. See [Forms that never become a directive](../rules/annotation.md#forms-that-never-become-a-directive).

### View what annotations hide

```bash
bin/qmx check src/ --show-suppressed
bin/qmx check src/ --no-suppression-annotations
```

`--show-suppressed` lists suppressed findings. `--no-suppression-annotations` restores findings hidden by `@qmx-ignore` only for the report: they remain outside the baseline's measured set, keep their own severity, and cannot be promoted by a baseline entry.

**See also:**

- [`@qmx-threshold`](#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code
- [`directives`](cli-options.md#directives) — find directives that no longer do anything
- [`suppressPaths`](../getting-started/configuration.md#suppress-paths) — hide findings by path, without touching the code

## Per-symbol threshold overrides with @qmx-threshold
<!-- man: guide qmx-threshold -->

Use `@qmx-threshold` when a symbol needs a different limit but should still be checked:

```php
/**
 * @qmx-threshold complexity.ccn warning=20 error=40 -- Legacy state machine
 */
final class ComplexStateMachine
{
}
```

```text
@qmx-threshold <rule> <number> [-- <reason>]
@qmx-threshold <rule> warning=<number> [error=<number>] [-- <reason>]
```

The limit can also be stricter than the configured one, as a promise the symbol must keep. [`qmx directives`](cli-options.md#directives) reports such a limit as a `guard` while removing it would change no finding, and an unneeded looser one as `inert`.

Duplication is an explicit exception: `@qmx-threshold duplication.clone` is refused with `annotation.unsupported-threshold` because that rule does not support local overrides.

`@qmx-threshold` addresses the **rule** by its exact name — never a channel, and never a level. A threshold belongs to the rule's one options object, not to an individual level, so `@qmx-threshold complexity.ccn:callable` is an error even though `complexity.ccn` reports at two levels; use the rule name `complexity.ccn` instead, or narrow with `--rule-opt` if only one level's options need to change:

```text
@qmx-threshold "complexity.ccn:callable" addresses a rule at a level, and a threshold addresses the
producing rule by its own name: it does not distinguish levels. Retune the whole rule
"complexity.ccn", or set the level alone with --rule-opt complexity.ccn:callable.<option>=<value>.
```

This is the mirror image of `@qmx-ignore`, which always addresses the channel — the asymmetry is deliberate. `@qmx-threshold` on a disabled rule is valid and silent: enabledness is an execution filter, not a fact about whether the rule name exists.

Numbers are non-negative. The explicit form accepts only `warning` and `error`; a non-empty reason follows `--` or an em dash. Class overrides apply inside the class (including methods), method overrides apply to that method, and the smallest matching source span wins. Prefer this to `@qmx-ignore` when a useful limit remains.

### Byte-named entries

Canonical subject components escape literal `%` as `%25`, invalid bytes as
`%XX`, and reserved declaration-file `#` as `%23`. These identities remain
byte-distinct. Old entries for affected paths can become unmatched after an
upgrade: review and migrate only those entries, without regenerating the
baseline wholesale.

Scope and exclusion selectors still carry raw input facts. A baseline whose
scope or selector is not UTF-8 refuses with a native encoding reason; these
fields cannot be renamed without changing their comparisons. Analyse a
containing UTF-8 directory to record a byte-named entry. Raw-byte JSON
selectors remain unsupported.

**See also:**

- [`@qmx-ignore`](#inline-suppression) — accept one finding in place, with a reason
- [`directives`](cli-options.md#directives) — find limits that no longer do anything
- [Baseline](#baseline) — accept what is there now and fail only on new or worse findings
