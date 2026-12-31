# Baseline policy

Owns snapshots of accepted findings: capture, the ceiling `check` applies, and
the generate, update, cleanup, rename-channels and explain operations.

Not here: inline directives (`Analysis/Policy/Inline`), the order of report
filters (`Reporting/FindingProjection`), command-line parsing and printed text
(`Infrastructure/Console/Baseline`). Nothing in this directory imports
`symfony/console`.

Before changing what is accepted, compared, removed or stored, read
[DECISIONS.md](DECISIONS.md). Behaviour and the file format as users see them:
`manual/usage/baseline.md`.

## Flow

`Document/` owns the file grammar, read and write order, locking and replacement.
Check both the loader and writer when changing the stored format.

- **Capture:** findings → `BaselineGenerator` → `GroupCapture` per identity →
  `BaselineCapture` (entries plus refused groups) → `BaselineWriter`.
- **Read:** `BaselineDocumentReader::preflight()` holds the bytes and judges the
  grammar before analysis; `BaselineLoader::load()` then judges channels and
  levels against the configured run. An unusable entry becomes an
  `InertBaselineEntry`.
- **Judge:** `BaselineCeilingStage::judgeAll()` → one `CeilingOutcome`, read by
  check, update, cleanup and explain. Presence and comparability:
  `EntryJudgement`, `EntryComparability`; absence: `EntryAbsenceProof`; which
  files matter: `SubjectRegion`; what the run saw: `RunCoverage` (paths) and
  `RunRuleCoverage` (rules).
- **Report:** `UnusedEntryAudit` turns stale and inert entries into
  `baseline.unused-entry` after the ceiling and before Git scope.
- **Maintain:** `BaselineUpdater` (per entry: `BaselineEntryTightening`) and
  `BaselineCleaner` return a new `Baseline` and named outcomes; the command
  prints them and writes.

## Common changes

| Change                                          | Start at                                                                                                         | Also touch                                                                                                                                                                                         | Proved by                                                                     |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------- |
| Option or mode of `baseline:update`             | `BaselineUpdateInvocation` in Console                                                                            | `BaselineUpdater`, `BaselineEntryUpdateOutcome`, the result lines in `BaselineUpdateCommand`                                                                                                       | `BaselineUpdateCommandTest`, one Functional test per mode                     |
| Which entries tighten, and when                 | `BaselineEntryTightening`                                                                                        | `BaselineUpdater::recordExclusions()` reaches it by its own path                                                                                                                                   | `BaselineUpdaterTest`, `NamedViewBaselineTest`                                |
| When a group can be compared or called stale    | `EntryComparability`, `EntryAbsenceProof`                                                                        | `IncomparabilityReason`; explain and update print the reason                                                                                                                                       | `EntryComparabilityTest`, `BaselineCeilingStageJudgeAllTest`                  |
| New reason an entry cannot apply                | `InertEntryReason` with its description                                                                          | `BaselineEntryParser` for one line, `BaselineLoader` when it needs the whole file                                                                                                                  | `BaselineLoaderTest`, `UnusedEntryAuditTest`                                  |
| New or changed entry field                      | `BaselineEntryShape`                                                                                             | `BaselineEntryValues` and `BaselineEntryParser` to read it, `BaselineEntry::toArray()` to write it; for an identity field also `BaselineIdentity`, `BaselineEntryPayload` and `BaselineEntryOrder` | `BaselineRoundTripVOTest`, `BaselineWriterTest`, `BaselineChannelRenamerTest` |
| New format version                              | `BaselineFormatVersion`                                                                                          | `REJECTED_VERSION_REASONS` in `BaselineFileShape`, `BaselineWriter`, root `qmx-baseline.json`, DECISIONS.md, version statements checked by `BaselineFormatVersionPublicationTest`                  | that test, `BaselineLifecycleTest`                                            |
| Stale or inert wording and advice               | `UnusedEntryFinding`                                                                                             | help and advice in the update and cleanup commands                                                                                                                                                 | `UnusedEntryAuditTest`                                                        |
| `baseline:explain` output                       | `CurrentBoundaryMeasurement` for the current state, `IdentityBoundaryExplanation` for thresholds and annotations | `ExplanationAnswer` and `BaselineExplanationRenderer` in Console; `ControlExplanation` joins Finding decisions to the ceiling                                                                      | `BaselineExplainCommandTest`, `NamespaceExplanationTest`                      |
| Option that changes which findings are measured | `BaselineCommandDefinition` in Console                                                                           | the same spelling in `check`; the option list in the test, which does not notice a missing one                                                                                                     | `BaselineCommandOptionSurfaceTest`                                            |

A changed option or message also changes `manual/usage/baseline.md`,
`manual/usage/cli-options.md` and their `.ru.md` pages.

## Traps

- When changing synthetic names in Measurement, check `SubjectSpelling` against
  the emitted closure, anonymous class and property hook keys.

- **One judgement.** Take acceptance, absence and comparability from
  `CeilingOutcome`. A second calculation in a command will disagree with `check`.
- **Entry fields are listed by hand on both sides.** A field that is accepted on
  load but missing from `BaselineEntry::toArray()` disappears at the next rewrite.
- **`ChannelRename` never builds a `Baseline`.** It carries raw entries and
  derives their identity in `BaselineEntryPayload`, so an identity rule changed
  only in the loader makes the two sort and detect collisions differently.
- **A present finding does not prove its count.** For run-dependent channels an
  omitted file can lower the count, so lowering a stored count needs coverage of
  the whole recorded region.
- **Suppress mode only skips the quantity check.** Identity, coverage and update
  rules still apply to the entry.
- **Inert entries survive rewrites with their raw payload.** Only removal by
  selector drops them.
- **Two kinds of refusal in update.** Plain update leaves a worsened entry as it
  was and still writes the other improvements. `--record-exclusions` prints every
  outcome and then refuses the whole file if one group lacks evidence. `--force`
  skips the scope guard and never supplies missing evidence.
- **Services are scanned by folder.** Add a new top-level folder to the scan list
  in `BaselineConfigurator`. The scan skips `Ceiling/`, `Contract/` and
  `EntryBinding/`; rules and `UnusedEntryAudit` are registered separately there.
- **Occurrence keys feed published fingerprints.** Changing one changes GitLab
  and SARIF identities as well as baseline entries.
