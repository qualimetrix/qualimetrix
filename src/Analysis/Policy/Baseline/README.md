# Baseline Policy

Layer-policy occurrences include the view name, even `default`. Keep the
stored format: no separate view key is needed. A different view never spends
another view's ceiling. A rename retires the previous occurrence; re-adopt
reviewed entries. Two shorthand documents still share `default`.

## Overview

The Baseline policy owns versioned snapshots of accepted findings, their
fail-safe application as ceilings, and the generate, update, cleanup,
rename-channels and explain operations. Inline source controls are a separate peer policy under
`Analysis/Policy/Inline`; this capability consumes their Finding-owned contract
values only where an effective boundary must be explained.

`Contract/RunScope` owns portable path normalization and scope comparison, and is
the scope input of `RunCoverage`. Stored entries consume that same normalization.
`Ceiling/UncapturedReason` describes the result of judging a group for capture;
Capture consumes the judgement without defining its result vocabulary.

## Structure

```text
Baseline/
├── Capture/
│   ├── BaselineCapture.php
│   ├── BaselineGenerator.php
│   └── UncapturedGroup.php
├── Ceiling/
│   ├── Absence.php
│   ├── BaselineCeilingStage.php
│   ├── EntryAbsenceProof.php
│   ├── EntryComparability.php
│   ├── EntryJudgement.php
│   ├── ExclusionDelta.php
│   ├── GroupAcceptance.php
│   ├── GroupCapture.php
│   ├── GroupCeilingVerdict.php
│   ├── GroupMeasurement.php
│   ├── IncomparabilityReason.php
│   ├── RecordedRootPresence.php
│   ├── Region.php
│   ├── SubjectRegion.php
│   └── UncapturedReason.php
├── ChannelRename/
│   ├── BaselineChannelRenamer.php
│   ├── BaselineEntryPayload.php
│   ├── ChannelRenameMap.php
│   ├── ChannelRenameRefusal.php
│   └── ChannelRenameReport.php
├── Contract/
│   ├── Entry/
│   │   ├── Baseline.php
│   │   ├── BaselineEdge.php
│   │   ├── BaselineEntry.php
│   │   ├── BaselineEntryMode.php
│   │   ├── BaselineIdentity.php
│   │   ├── EntrySelector.php
│   │   ├── InertBaselineEntry.php
│   │   └── InertEntryReason.php
│   ├── BaselineAuditChannels.php
│   ├── BaselineDocument.php
│   ├── CeilingOutcome.php
│   ├── CurrentMeasurement.php
│   ├── RecordedExclusions.php
│   ├── RunCoverage.php
│   └── RunScope.php
├── DocumentAccess/
│   ├── BaselineConflictException.php
│   ├── BaselineDocumentReader.php
│   ├── BaselineDocumentWriter.php
│   ├── BaselineLockFailure.php
│   └── BaselineReadFailure.php
├── DocumentReading/
│   ├── BaselineEntryParser.php
│   ├── BaselineEntryRejection.php
│   ├── BaselineEntryShape.php
│   ├── BaselineEntryValues.php
│   ├── BaselineExclusionShape.php
│   ├── BaselineFileShape.php
│   ├── BaselineFormatVersion.php
│   ├── BaselineLoader.php
│   ├── CanonicalBaselineReader.php
│   ├── CanonicalEnvelope.php
│   └── CanonicalSubjectReader.php
├── DocumentWriting/
│   ├── BaselineDocumentLayout.php
│   ├── BaselineEntryOrder.php
│   └── BaselineWriter.php
├── EntryBinding/
│   ├── UnusedEntryAudit.php
│   ├── UnusedEntryFinding.php
│   ├── UnusedEntryOptions.php
│   └── UnusedEntryRule.php
├── EntryMaintenance/
│   ├── BaselineCleaner.php
│   ├── BaselineCleanupCandidate.php
│   ├── BaselineCleanupReason.php
│   ├── BaselineCleanupRemoval.php
│   ├── BaselineEntryTightening.php
│   ├── BaselineEntryUpdateOutcome.php
│   ├── BaselineUpdateDisposition.php
│   ├── BaselineUpdateRefusalReason.php
│   ├── BaselineUpdateResult.php
│   ├── BaselineUpdater.php
│   ├── ExclusionRemovedPopulation.php
│   └── NewIdentityAcceptance.php
├── Explanation/
│   ├── BoundaryExplanation.php
│   ├── BoundaryExplanationService.php
│   ├── BoundaryExplanationStatus.php
│   ├── BoundaryRunFacts.php
│   ├── BoundaryThresholdSources.php
│   ├── CurrentAbsentMeasurement.php
│   ├── CurrentBoundaryMeasurement.php
│   ├── EffectiveBoundary.php
│   ├── EffectiveBoundaryBaselineSource.php
│   ├── ExplainedSubject.php
│   └── IdentityBoundaryExplanation.php
└── RunCoverage/
    ├── RunCoverageGap.php
    └── RunRuleCoverage.php
```

The root is a navigation boundary. `Contract/Entry` owns immutable snapshots,
accepted identities, selectors and rejected-entry records promised to Console
baseline commands and Reporting finding projection. Their identity, shape and
normalization checks are value invariants; loading, writing, acceptance,
cleanup and explanation remain private services. `Ceiling/GroupAcceptance`
owns the internal acceptance decision;
`DocumentReading`, `DocumentWriting` and `DocumentAccess` own grammar,
serialization and held-file access respectively. `Capture` measures candidates,
`RunCoverage` supplies comparison evidence, and `EntryMaintenance` shares the
update/cleanup removal proof. `ChannelRename` owns raw entry payload migration;
`Explanation` owns current-boundary interpretation. `Ceiling`, `EntryBinding` and
`Contract` retain their existing policy and outward boundaries.

## Baseline Workflow

```
Findings -> BaselineGenerator -> BaselineCapture -> BaselineWriter -> JSON file
                                    |          `-> uncaptured groups -> reported
JSON file -> BaselineLoader -> Baseline -> BaselineCeilingStage -> Findings
                                                                   (accepted dropped,
                                                                    breaches promoted)
```

For file and declaration identities, `SubjectRegion` restores the canonical file
component to its raw path bytes before comparing it with analyzed-file coverage.
For declarations it removes the terminal occurrence ordinal before decoding,
so a literal filename ending in `#2` remains distinct from an ordinal suffix.

The stage runs **fourth** in Reporting's finding-projection sequence, after `@qmx-ignore` and the
`suppress_paths` / `suppress_namespaces` filters; `UnusedEntryAudit` follows ceiling judgement, then optional annotation
rejoin and Git scope. That
position is what gives the run a single measured set: suppression is per line while an
identity spans a file or a class, so a baseline placed first would judge *n* findings
where capture recorded *n−1*. A consequence worth stating: a hand-written `@qmx-ignore`
now outranks a generated entry, and an excluded finding is neither captured nor judged.
`architecture.layer-violation`, `architecture.internal-access` and
`architecture.group-cycle` follow the source declaration's namespace. Excluding
only the target namespace leaves the edge visible. `ChannelFileScope` exempts
project-scoped channels such as `architecture.circular-dependency` from global
path and namespace filters.

Git change events describe a single comparison. Reporting keeps them out of
the measured set. Even a matching occurrence in `suppress` mode cannot hide
an event, promote it or attach an accepted level. An otherwise valid version
15 entry for such a channel, including one introduced by `rename-channels`,
is inert (`change-event-channel`). Update and exclusion recapture preserve its
payload until explicit selector removal. Explain and the unused-entry audit
name the reason. A baseline command never measures event absence.

Capture refuses undeclared channels, configuration errors, change events,
baseline audit findings and `magnitude` groups with a missing or nonfinite
value. The refusal is **returned** in `BaselineCapture::$uncaptured`
and named in the output. A dropped group is written nowhere, so nothing downstream could
report it otherwise, and "Baseline with 0 entries written" would read as success.

**Version history:**
- **Version 2**: Introduced canonical symbol path keys
- **Version 3**: Rule naming scheme update (`group.rule-name` format)
- **Version 4**: 16-char finding hashes (was 8-char in v3)
- **Version 5**: Relative file paths in canonical keys (no path resolution needed)
- **Version 10**: Entries record accepted magnitudes under logical symbol keys
- **Version 11**: Identity uses exact typed subjects and may include semantic
  occurrence, dependency target, and dependency type
- **Version 12**: A `magnitude`-shaped entry no longer stores `count` (derived
  from the magnitude list's length instead), and the semantic occurrence key
  is 16 hex characters instead of 64
- **Version 13**: A declaration key carries an assigned ordinal instead of a
  byte offset, so editing text above a declaration no longer moves its key
- **Version 14**: Required recorded discovery exclusions and closed document grammar
- **Version 15**: A closure key names the closure's enclosing declaration
  (ADR 0138); a version 14 file still loads with its closure entries retired

An ordinal is a rank, so the three identities that carry a non-trivial one — a
closure, the members of an anonymous class, and a declaration sharing its logical
identity with another in the same file (ADR 0026) — move when the siblings they
are counted against change. A closure is named under its nearest enclosing
declaration (`App\A::rows::{closure#1}`, ADR 0138) and counted inside that
parent only, so it moves when an anonymous callable is added to the same parent
or when the parent is renamed; a closure inside an anonymous class's member
carries that class's rank as well. Such an entry does not become stale: the
vacated rank is reused, so its acceptance silently rebinds to whatever holds that
number now.

Version 15 is current, and version 14 still loads. A version 14 closure key (a subject key whose symbol, before `@`,
contains `{closure#`) counted the closure among all closures of the file. A
file-level closure still spells `App\{closure#N}`, so such a key would bind to
whichever closure holds that number now and never go stale. The loader therefore
makes every entry under such a key inert as `retired-closure-identity`, whatever
its own state, under its unchanged selector: it accepts nothing, `check` reports
it through `baseline.unused-entry`, and `baseline:cleanup` lists it. Every other
version 14 entry loads exactly as under version 15. Retired contenders of one
duplicated identity share one selector, which removes all of them, exactly as
duplicate contenders do; `check` reports them in one warning, and its advice for
any retired entry names every retired selector.

`BaselineWriter` writes version 15 and refuses (exit 3, nothing written) while
any retired entry remains, naming every retired selector, because the same line
under version 15 would bind by name. So `baseline:update` and `baseline:cleanup
--remove` refuse until one `baseline:cleanup --remove` call names all of them;
that call is the only conversion to version 15 that keeps the other entries.
`baseline:generate` reads no previous file. `baseline:rename-channels` is the one
writer that keeps the version it read: it writes version 14 and exits 0, and the
closure entries stay retired. Dropping them silently would be removal nobody
asked for.

Do not convert a version 14 file by editing its number to 15. The number is the
only marker of the old closure keys: under version 15 they load as live keys and
re-attach to whichever closure holds their number, without any entry going
stale.

For a v13 file only, retain entries, scope and generated
time, change version to 14 and explicitly add the original discovery exclusion
definition, so its closure entries are retired as above; then follow the
version 14 procedure, never a second hand edit to 15. Do not infer an old
definition from new configuration. Earlier formats also require deliberate
identity migration; regenerating is a new acceptance.

## Parsing, Capture, and Explanation Boundaries

| Owner                        | Typed input and output                                                                                                                | Responsibility and invariant                                                                                                                                                                                                                                                                                                                                                                                                                                   | Focused contract                                         |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------- |
| `BaselineEntryParser`        | `parse(string, mixed): BaselineEntry\|InertBaselineEntry`                                                                             | Reads the outer JSON object and exact identity/occurrence/edge, delegates count/magnitudes/mode to `BaselineEntryValues`, validates channel declaration shape, and demotes known-key semantic/value rejections into raw-preserving inert entries; unknown keys refuse in preflight. Known identities retain their exact selector; unknown identities receive a deterministic raw selector.                                                                     | `BaselineEntryParserTest`, `BaselineWorkflowTest`        |
| `BaselineEntryValues`        | `decode(array): BaselineEntryValues` exposing readonly `count`, `?list<int\|float> magnitudes`, and `?BaselineEntryMode mode`         | Owns only strict JSON value decoding. `count` is required and must be an integer for an occurrence-shaped entry, and is rejected as malformed when it appears (non-null) alongside `magnitudes`; it also rejects non-list/empty/non-numeric magnitudes and unknown modes, with the parser's existing reason/detail. `BaselineEntry` remains the owner of positive count, finite values, and count/list agreement.                                              | `BaselineEntryValuesTest`, `BaselineEntryParserTest`     |
| `BaselineGenerator`          | `generate(list<Finding>, list<string>, RecordedExclusions): BaselineCapture`                                                          | Groups once by complete `BaselineIdentity`, preserves first-seen group/refusal order, asks the channel registry only while capturing a group, and reads the injected clock exactly once after grouping. It passes typed rejected records to `BaselineCapture::fromRejectedGroups`, which alone materializes `UncapturedGroup`. Occurrence is identified by the declaration's null direction; magnitude groups require one finite number per member.            | `BaselineGeneratorTest`, `BaselineWorkflowTest`          |
| `ExplainedSubject`           | `identities()`, `index()`, `recordFor()`, `subjectFor()` over baseline, measured findings and an optional `MetricRepositoryInterface` | Answers which identities bear on the requested symbol and which exact subject and location the run measured for it. Builds one typed repository index from declarations, callables, logical classes, and aggregate rows. Measured evidence wins over the repository; a logical projection invents no declaration subject. Static because the answer is a pure function of the run data handed in.                                                              | `BoundaryExplanationServiceTest`, `BaselineWorkflowTest` |
| `BoundaryExplanationService` | `BoundaryThresholdSources`, `BoundaryRunFacts` with constructor declarations -> `BoundaryExplanation`                                 | Turns the identities and subject `ExplainedSubject` resolved into boundaries: status, independent CurrentMeasurement, baseline source, configured threshold and annotation. Annotation matching requires the exact subject and `ThresholdOverride::matches()`; highest control specificity wins, then smallest finite span, then first extraction on a tie. Baseline, configured, and annotation sources stay independently nullable and zero remains a value. | `BoundaryExplanationServiceTest`, `BaselineWorkflowTest` |

These owners retain only their subject dependencies: baseline and capture VOs,
channel declarations and the clock, or repository/subject/path and Finding-owned
override VOs. They add no public option, output shape, compatibility shim, or
second definition of identity, matching, or precedence.

## Applying a Baseline: the Ceiling

Comparison requires complete analysis and compatible evidence for the whole
identity group. Baseline-owned `RunCoverage` combines current paths, recorded
paths/exclusions, `AnalysisCoverage`, metadata and subject-region evidence.
It receives the run's required `SubjectCoverageFacts`; its analyzed-file lookup
uses that shared index. A missing exact file or declaration becomes stale only
after a recorded containing root is positively present and exclusions permit
the proof. This also applies to a run-wide producer whose exact subject file
has disappeared. Without a current member proving PSR-4 containment, namespace
absence requires whole-region evidence. For `baseline:explain` without a recorded
entry, missing-file authority instead needs a captured source root, a selected
containing root and positive directory presence.
Exact files can be judged without a complete Composer roster; namespaces and
run-dependent channels require their wider region. Unknown metadata does not
mean absence. Equal path sets and exclusion definitions can establish equality
without a metadata scan; changed definitions require evidence about their delta.
A project subject always requires whole-region coverage. A complete project-tree snapshot covers only the
Composer denominator, not every explicitly analyzed path. When path or exclusion
definitions differ, a whole region remains not-compared unless other evidence
establishes equality; a namespace needs positive denominator coverage of all
its roots before a snapshot can establish that its population is unchanged.

A complete comparable missing group is **stale**. An absent unselected producer
is **unmeasured**; an absent incomparable entry is **outside coverage**. A present
incomparable group is **not-compared** and keeps its own severity, accepted level
and reason. Incomplete analysis never establishes acceptance, breach or staleness.
One nonfinite magnitude makes the entire group's magnitude vector unavailable;
no finite fragment is compared or captured. Occurrence groups count all members.
A comparable breach promotes every group member to Error. Suppress mode waives
quantitative comparison after identity applicability is established.

`EntryBinding\UnusedEntryAudit` emits `baseline.unused-entry` project-level
Warnings for stale and inert entries after the full ceiling and before Git
projection. Inert contenders for one duplicate identity produce one warning
with their contender count, rather than indistinguishable repeated findings. The rule's remediation estimate is 5 minutes. Audit findings never
enter the measured set, capture or accept-new; authored path/namespace
suppression and Git projection cannot hide them. When unselected, stderr reports
counts only. Uncompared entries likewise produce count diagnostics, not path dumps.
Nine finding formats publish the audit; Metrics, Health and Suppressed retain
their own subjects. All twelve preserve the ordinary failure policy: an isolated
audit warning exits 0 by default, with `--fail-on=error` or `none`, and 1 with
`--fail-on=warning` or a `fail_on` map naming `baseline.unused-entry`.
Incomplete analysis has priority and exits 4.

## The Writing Commands' Domain Services

`baseline:update` and `baseline:cleanup` are pure domain logic here — no
`symfony/console` dependency anywhere in this directory. The command classes
that call these services (Infrastructure, a later package) own argument
parsing, the scope-guard refusal message, and writing the result through
`BaselineWriter`.

### Intentionally excluded empty input

An authored exclusion can remove a written file or directory without an input
refusal. `analyzed=0`, `failed=0`, `excluded + generatedExcluded > 0` identifies
a complete intentionally empty result. `baseline:generate` writes an empty file
and exits 0 with the measured scope explanation on stderr. Update/cleanup retain
their existing complete-run and recorded-scope checks; `--force` still has only
its existing meaning. Explain returns 0 after the scope observation without
claiming the requested subject was remediated. Any incomplete input wins with
exit 4 before semantic classification or destination mutation.

Full-universe metadata participates in the shared RunCoverage judgement.
Exclusion or unknown presence is not remediation; unknown/outside entries remain
retained with an explicit reason.

### The scope guard

Writing operations retain their recorded-scope preconditions. `--force` may
bypass the ordinary scope guard, but cannot establish comparability or make
incomplete evidence acceptable. `--record-exclusions` always requires exact
recorded paths. Full ceiling judgement precedes report Git scope and hook
projection; narrow run-dependent channels can therefore become not-compared.
The ordinary guard also applies to `--accept-new`; `--force` bypasses only that
guard, never acceptance coverage.

Uncertain group assignments can hide return paths even when file collection
completed. A group-cycle or reachability evidence gap prevents absence proofs
and smaller counts for that channel across views, including suppress mode. The same safeguard applies
to unused directives in files with affected sites. Positive evidence still
establishes breaches. Generation refuses incomplete cycle or reach evidence even
with `--force`; exclusion recapture cannot drop affected entries.

`RunCoverage` uses the measured subject index for analyzed paths and memoizes
exact file and directory answers. The first distinct file lookup remains exact;
repeated PHP lookups inside the Composer denominator share one complete snapshot
and path set. Incomplete/unknown inventories, paths outside the denominator and
built-in omitted directory floors retain exact metadata queries.

### `BaselineUpdater` — direction-aware monotonic tightening

For a run-dependent edge, a measured source can establish presence while
the omitted targets still affect multiplicity. Tightening a lower count
requires coverage of the whole recorded region, including in suppress mode.
Recording exclusions uses this same proof before publication: an exclusion
change alone permits recapture, while unknown metadata blocks the write.
`baseline:explain` takes the view from the current group when available.
Stored occurrence keys alone cannot identify a view by name.

Ordinary update only tightens existing accepted groups. It preserves recorded
scope, exclusions, inert payload and modes. Equal acceptance is `unchanged`;
a no-op does not publish, change generated time or acquire a writer lock.
Absent or incomparable groups are retained rather than converted into zero.
`updateRemovingStale()` shares that tightening and differs only in dropping stale
entries; inert and incomparable ones stay.

`--accept-new=channel` is repeatable and additive: only new complete comparable
measured identities of named selected channels are admitted. Existing caps are
not tightened by this mode. Exact channel admission follows configuration and
precedes analysis; undeclared, wildcard, level-qualified, configuration-error, change-event
and `baseline.unused-entry` names refuse with exit 3.

`--record-exclusions` requires exactly the recorded paths even with `--force`.
It records the complete current exclusion definition and recaptures only groups
whose sole comparison obstacle is the exclusion change, preserving modes.
Other entries follow ordinary tightening. Unknown delta, changed generated
policy without sufficient proof, incomplete analysis or unavailable required
groups refuses the whole write. The options cannot combine.

An absent `file:` or exact `declaration:` entry can instead be removed as
`exclusions-removed-population` when its own PHP file is present in a complete
inventory, the run covers exactly the recorded paths, generated policy is
unchanged, and the new authored exclusion alone removes that file. Cleanup
offers the same selector for review. `SubjectRegion::subjectFile()` resolves
file and declaration provenance, including escaped path bytes and declaration
ordinals. A source-owned architecture declaration qualifies through its own
file; an occurrence hash or relation counterpart alone cannot establish the
proof, and identities without file provenance still refuse. Update prints every named outcome
before refusing the whole write and never publishes only the successful entries.

Normalized accepted payload is preserved for arbitrary human JSON input.
Exact unchanged entry bytes are guaranteed only for canonical writer-produced
entries; arbitrary field order and numeric spelling may be normalized.

### `BaselineCleaner` — candidate enumeration and selector removal

Cleanup lists reviewed removal candidates without writing by default. A stale
candidate requires complete comparable absence; an unmeasured/outside entry is
retained and named as such. Unknown channel, undeclared level, malformed payload
and audit entries are inert. Repeated `--remove=<selector>` removes exactly the
reviewed entries. `BaselineUpdater::updateRemovingStale()` is the only bulk
removal: on the user's explicit `--remove-stale` it drops the entries `check`
reports as stale and nothing else (ADR 0170). It loses the record of an accepted
level, never a finding: a returning one is reported as new.
A selector shared only by inert DuplicateIdentity contenders for the same
identity removes all of those contenders. Other selector collisions remain
ambiguous and refuse.
Incomplete analysis exits 4 before classification or mutation.

## Explaining a Boundary

`BoundaryExplanationService` answers one `EffectiveBoundary` per identity.
Channel declarations are constructor dependencies. `BoundaryThresholdSources`
retains the invocation's configured and inline threshold arrays;
`BoundaryRunFacts` retains measured findings, coverage and optional repository
locations. These readonly carriers are invocation evidence and are excluded
from the service prototype.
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

## Entry Identity

An entry is about an **identity**: the symbol, the channel (its own name),
and — when the finding carries one — the dependency edge (target plus reference kind).
The set of findings in a run sharing one identity is that entry's **group**.

**Deliberately excluded** (for stability across refactoring):
- Line number (shifts when code is added above)
- Method parameters (renaming should not invalidate baseline)
- Message text (rewording should not invalidate baseline)
- Severity (may change when thresholds are reconfigured)

Declaration subjects retain the declaration file and the assigned ordinal, so two
declarations of one FQN in one file are separate groups. Logical class and aggregate subjects
remain their own typed identities. Optional semantic occurrence and dependency edge
(target plus reference kind) participate in the same complete identity.

### Entry selector

Every entry is addressable by a **selector** — 12 lowercase hexadecimal characters,
the truncated SHA-256 of the complete identity. It is printed next to an entry so a
user copies rather than composes it. `<symbol>#<channel>` cannot serve: `#` already
separates the two halves of a channel key, and two forbidden edges out of one class on
one channel agree on everything else.

## File Contract (version 15)

The file is one JSON document, written in a canonical layout: **one entry per
line**, two-space indentation, a subject key on the line above the entries it
owns.

```json
{
  "version": 15,
  "generated": "2026-08-05T12:00:00+03:00",
  "scope": ["src"],
  "exclusions": {"patterns": [], "generated": "excluded"},
  "entries": {
    "declaration:callable:App\\OrderService::calculate@src/OrderService.php": [
      {"channel":"complexity.ccn","occurrence":"bd41b8a3f6cad9e1","magnitudes":[25]}
    ],
    "declaration:class:App\\Widget@src/Widget.php": [
      {"channel":"code-smell.unused-private","magnitudes":[3,3,3]}
    ],
    "declaration:class:App\\Web\\Controller@src/Web/Controller.php": [
      {"channel":"architecture.layer-violation","occurrence":"a54907c3bf2680da","edge":{"target":"class:App\\Db\\Connection","type":"new"},"count":1}
    ]
  }
}
```

The layout is the schema's presentation, not part of it: the file is ordinary
JSON, and a reformatted copy still loads. What the layout buys is that an entry
is the unit of acceptance *and* the unit of diff — tightening one ceiling is a
one-line change with the subject key visible above it — and that the file is
two thirds the size `JSON_PRETTY_PRINT` produced for the same entries. Version
12 shrinks it further, by 7.2% on this repository's own 264-entry baseline:
`count` is not written for a `magnitude` entry (it is redundant with the
magnitude list's length), and the semantic `occurrence` key is 16 hex
characters instead of 64 (its discrimination domain is one (subject, channel)
pair, not the whole file).

| Field        | Contract                                                                                                                          |
| ------------ | --------------------------------------------------------------------------------------------------------------------------------- |
| `version`    | Exactly `15` when written; `14` is still read, with its closure entries retired                                                   |
| `generated`  | ISO 8601, from an injected clock (`Core\Time\ClockInterface`)                                                                     |
| `exclusions` | Required `{patterns, generated}`; explicit `exact:`, `subtree:` or `regex:` selectors, and `included`/`excluded` generated policy |
| `scope`      | The analysed path set that produced this file, normalized                                                                         |
| `entries`    | Canonical symbol keys → deterministic entry lists                                                                                 |

Entry invariants:

- `count` is a positive integer. It is present for an `occurrence`-shaped
  entry, and **absent** for a `magnitude`-shaped entry — there it is derived
  from the length of `magnitudes` on load, and a file that writes both is
  rejected as malformed rather than trusted to agree with itself.
- `magnitudes` holds exactly `count` finite numbers and is present exactly for
  channels declared `magnitude`; it is absent for `occurrence` channels. Each value is
  `round($v, 6)` and `-0.0` normalizes to `0`. The list is stored ascending — a
  determinism convention only, since the comparison counts members per severity level
  and never reads it positionally.
- `occurrence` is optional and distinguishes semantic occurrences of the same
  channel. It is 16 lowercase hex characters — a truncated SHA-256 of the
  semantic evidence, via {@see \Qualimetrix\Analysis\Finding\Contract\OccurrenceKey}
  — not the full digest: the domain it distinguishes within is one (subject,
  channel) pair, units of members, so 64 bits of headroom is far more than it
  needs. This value also feeds `Finding::getFingerprint()`, so shortening it
  is a breaking change to the GitLab Code Quality `fingerprint` and the SARIF
  `partialFingerprints.primaryLocationLineHash` it derives — every previously
  computed fingerprint changes.
- `edge` is present exactly when the finding carries a dependency target; target and
  optional dependency type are part of the selector-bearing identity.
- `mode` is optional; `suppress` is the only recognized value.

Entries under one symbol key sort by channel and then by edge, **whatever their state** —
an entry that happens to be inert in the writing process sorts exactly where it would if
it were applicable. Only an entry whose channel could not be read at all has nothing to
sort on; those follow, ordered by selector. Order therefore does not depend on which
configuration produced the file: applicability is not a stable fact about an entry — a
different `--preset`, a different `--config`, or a run with `computed_metrics:` absent
can each change whether a `computed.*` entry resolves as applicable or inert from one
invocation to the next — so a valid-block-then-inert-block layout would move those lines
whenever that changed.

Everything except `generated` is deterministic for the same analysis. The writer pins
the float representation at the encode site (`serialize_precision=-1` for the duration
of the encode), so the same analysis produces byte-identical files whatever the
reader's ini says — six-decimal normalization alone would not do it, since `0.1` has no
exact binary form and prints as `0.10000000000000001` at `serialize_precision=17`. A
normalized `40.0` is written as `40` and reloads as an `int`, which is harmless for a
numeric comparison and stable from the first write.

### Entries that cannot be applied

A malformed entry, an undeclared channel, a channel that reports a configuration
error, a shape mismatch in either direction, an unrecognized `mode`, a component
carrying the identity key separator, a duplicated identity, or a version 14 closure key makes an entry **inert**: it does not
suppress, and it does not fail the load — refusing to load would punish a whole run
for one bad line. An inert entry keeps its symbol, channel, selector and reason for
reporting, and its raw payload so a rewrite preserves its normalized contents.
A malformed subject bucket written as a JSON object retains that object container
when another subject is updated. A valid entry cannot share its portable subject
with that whole-bucket payload: the writer refuses before replacing the file.
Review and remove the malformed bucket with `baseline:cleanup --remove=<selector>`
before admitting an entry at the same subject. Updates to other subjects remain
available. A retired closure entry is the one inert entry a rewrite cannot carry:
see the version paragraph above.

### Reads

`BaselineDocumentReader::preflight()` physically acquires one immutable
`Contract\BaselineDocument` before analysis for check, update, cleanup, explain
and rename-channels. `BaselineFileShape` judges closed document grammar, including
unknown envelope, entry, edge and exclusion keys, before configured semantics.
`load(document)` resolves channel and level semantics against the configured run.
The canonical recognizer scans held bytes line by line; a declined layout uses
full-document decoding over those same bytes. No second path acquisition or
alternate grammar is introduced. The snapshot's target and content hash remain
the publication/CAS provenance.

Repeated member names refuse only at the envelope and subject-key levels of a
fully recognized canonical layout, where the existing reader observes decoded
names. Entry objects and noncanonical fallback use native `json_decode`, which
keeps the last repeated member; duplicate detection is not promised there. A
canonical prefix followed by a declined layout retains the same fallback limit.

A single local measurement on identical 185,517-entry inputs compared the old
load(path) with preflight(path) plus configured load(document). Canonical input
changed from 1.302083 to 1.443789 seconds and peak memory from 181,452,800 to
205,586,432 bytes: 24,133,632 additional bytes, roughly 23 MiB of retained raw
content. Pretty input changed from 45.362897 to 90.528244 seconds with the same
436,125,696-byte peak. These are single samples, not statistical or portable
performance promises. Acquisition happens once; grammar and semantic validation
still walk the retained document separately in memory.

### Writes

`BaselineWriter` decides what a `Baseline` serializes to; `BaselineDocumentLayout`
decides how that document is spelled and `BaselineDocumentWriter` how the file is
replaced. The split is not decoration: `BaselineChannelRenamer` renders and replaces
the same document without ever building a `Baseline`, and a second spelling of either
half would show up as an unexplained diff in a user's baseline rather than as a
failing test. `BaselineEntryOrder` is shared for the same reason.

Generate, update and writing cleanup prepare a private sibling before measuring
the project. Existing final bytes remain untouched and a new final name remains
absent until publication. No-op update/cleanup discard the sibling without
changing the final bytes or inode. Console scopes SIGINT/SIGTERM cleanup to the
operation when pcntl and exclusive handler ownership are available. Otherwise
ordinary staged publication proceeds without replacing foreign handlers;
interruption may leave the private sibling. Replacing handlers during a guarded
operation is unsupported. Cleanup also does not cover SIGKILL, cleanup failure
or a target already published.

`BaselineDocumentWriter` publishes the complete sibling atomically. A sibling `<baseline>.lock`
file (worth adding to `.gitignore`) holds an exclusive lock across both the
content-hash check and the rename, so a read-modify-write cannot silently discard a
concurrent writer: a `Baseline` loaded from a file carries that file's content hash,
and writing it back to a file that no longer matches raises
`BaselineConflictException`. A command that observed an absent target carries that
expectation explicitly and is likewise refused if a file appears before the locked
check. The provenance is a property of the guard, never a field of the file.
`write()` returns the token for the bytes it wrote, and
`Baseline::withSourceContentHash()` carries it back — without which a caller writing one
instance twice would be refused by its own first write.
`BaselineWriter::destinationSnapshot()` returns `{target: ResolvedTarget, hash:
?string}` before analysis, including an explicitly absent target. Pass that target
as the second argument of `write()`; the writer does not resolve an independent
string again. Existing targets must be readable and claimable without truncation.
The parent directory must already exist and permit sibling publication: create it
before invoking the command. Replacement preserves an existing file's mode.
Closed symbolic links retain their own entry and publish their resolved referent;
exposed links refuse through Core. An occupied name still needs `--force` when
generating, including a dangling link. Update and cleanup keep the loaded content
hash as their compare-and-swap expectation.

The sibling lock is held across the identity/content check and publication. Its
wait is bounded (10 seconds by default) with monotonic `hrtime`, and its named
entry is retained after release. FileTarget failures preserve the requested path
and available system cause without printing PHP warnings; Console classifies
storage and lock contention as environment exit 3. The Baseline-owned `BaselineLockFailure` wraps only a Core file-target failure
from acquiring that sibling lock; an unopenable lock is not assumed to be a
timeout. `BaselineReadFailure` names an existing file that cannot be read, and
`BaselineConflictException` names an observed identity or content change. All
three implement Core's environment marker and reach Console as exit 3. Other
`RuntimeException`s remain internal errors. Missing, non-regular and malformed
documents retain their input-refusal contract.

**Every entry read is an entry written.** The writer never groups entries under a key two
of them can share, because resolving such a clash by overwriting would delete a line
nobody decided to delete. Two identities that are distinct in memory but collapse onto
one symbol key once `file:` paths are made project-relative are refused outright rather
than merged.

### Carrying a baseline onto renamed channels

`baseline:rename-channels` runs no analysis and does not build a loaded Baseline.
It substitutes named channel values, preserves subject, occurrence, count,
magnitudes, mode, edge, scope, exclusions and generated payload, and uses the
shared `BaselineDocumentLayout`/`BaselineEntryOrder`. Unknown keys refuse through
the same closed `BaselineFileShape` grammar; known unusable entry values remain
carried and counted. Formatting is rendered, not promised byte-for-byte for
arbitrary human input. A newly created identity collision refuses the write;
pre-existing duplicates are retained. No renamed entries means no publication.
New channel names are validated for form, not current registry membership.
The carried document keeps the version it was read with: a carry changes no
identity, so a version 14 file's closure entries stay retired.

## Related Documents

- [Finding](../../Finding/README.md) — finding and filtering contracts
- [Inline policy](../Inline/README.md) — source suppressions and threshold extraction
- [Infrastructure](../../../Infrastructure/README.md) — Console adapters and filter ordering
- [Baseline usage](../../../../website/docs/usage/baseline.md) — user-facing documentation


## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.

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

Source-owned dependency occurrences from a completely analysed source file can
be accepted against a recorded ceiling in a source-only hook run. A larger
visible count still breaches the ceiling. This present-group comparison never
tightens the stored count and does not make absent run-wide entries comparable.
