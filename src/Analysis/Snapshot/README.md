# Snapshot

## Subject and boundary

`Analysis.Snapshot` owns the lifecycle of analysis observations under
`src/Analysis/Snapshot/` and `tests/Analysis/Snapshot/`. Retention acts on
one project's history.
Infrastructure owns physical storage, locking and CLI delivery.

Retention remains private. `Contract/Capture` exposes the
observation assembler to Console and defines the installation evidence
required from Composer. `Contract/Storage` connects the recording and fixed
summary operations to project-local files supplied by Infrastructure Cache.
Explicit creation uses one staged file without reserving space or evicting history.

## Detached observation

`Capture/ObservationAssembler` consumes Run's live evidence synchronously.
Before collection, `InstallSessionInterface::matchesProject()` checks the
identity of ProjectManifest's measured facts against the issuing reader.
The namespace source must have received that same object, even for an
absent manifest. A locator probe cannot establish this identity.
It checks the measured judgement, policy generation and installation binding,
then asks Architecture for an independent assignment against the recorded
installation. Sealing keeps only the answers required by graph spelling and
that independent pass. `ClosedInstall` supplies them to DependencyModel and
Architecture during replay. It requires exact spelling, question order
including configuration probes, and complete consumption of answers.

`InstallLimits` supplies **per-pass** allowances. With `E = maxEntries`
and `B = maxBytes`, installation evidence (including declaration events),
the spelling journal, roster, measured scope, graph replay, reference binding
and closed binding each get at most E charged entries and B charged bytes.
Seven further passes each have E/B: resolved document fingerprinting, CLI
suppressions, the resulting digest and displayed path exclusions, discovery,
collection, and the two scope reconstructions.
The schedule allows E paths. Distinct installation metadata and cumulative
cold parser input each have B bytes. Only cold parser input also has a
per-file cap. `InstallationLimit` distinguishes exhausted installation
allowances from a missing binding or unavailable evidence.

Together those counters allow up to 15E entries and 16B bytes of charged
work for an accepted attempt. They bound the recorded work, not PHP heap
or ordinary analysis. Retries can repeat attempt-local work. Installation,
CLI spelling and discovery counters span attempts. Architecture separately
limits its process cache to 1,024 slots of 4,096 string bytes each.
Physical path reservations scale with `PHP_MAXPATHLEN` (1,024 on the
development macOS build and 4,096 on Linux). Activation must measure the
combined cost on both platforms before choosing defaults. Include projects
under crowded parent directories: even with no declaration requests, a
cold vendor check charges the names listed in each ancestor directory.

`AnalysisObservation` holds the scope, physical roster and declaration sites,
original graph inputs, detached assignments and private replay evidence.
`hasReuseProof()` reports availability of evidence, without checking the
current filesystem. Do not expose paths from installation or selection
evidence in reports. `CaptureRefusal` leaves an already completed analysis
available to its caller. See [ADR 0165](../../../docs/adr/0165-detached-observation.md).

## File format

`Format/Document` hashes the header and ordered record lines incrementally.
`RecordLine` carries positional tuples, with a leading NUL and base64 for raw
byte strings that start with NUL or are not UTF-8. Each line including LF
fits in 64 KiB. `Publication` binds the body digest to project, scope, build,
ID, timestamp, category and pin. Its terminal checksum lets maintenance
check metadata without restoring the graph. Readers must exhaust the document
and check the returned publication before exposing any records. Checksums
detect damage; they do not establish the origin of the data.

`ScopeRecord` hashes the header and individual ordered selector rows.
`ObservationReader` compares the recorded roots and generated policy to
the discovery evidence. `Installation/InstallConsistency` checks the
recorded root selection and placement evidence before closed replay.
The assignment owner compares the schedule, names, contexts and declaration
origins to `GraphObservation::facts()` without rebuilding metric indexes.
All recorded external answers must be consumed.

## Current selection

`CurrentSnapshot` selects the latest compatible publication for the live
scope before validating its held file. Missing or corrupt data and confirmed
changes can trigger one refresh. An inconclusive live inspection stops the
query. Never search backwards for an older answer. Run compares discovery
and parser inputs. Composer checks installation evidence only after closed
replay. `Recording` returns a summary from the accepted observation on a
successful write, without reopening the published file.

## Retention

`Retention/HistoryRetention` validates a single project's list of `HistoryEntry`
values across builds and returns publication orders for removal in ascending order.
The caller supplies a nonnegative Unix time in seconds. Orders are unique
positive integers within the project. Scope identities are opaque strings.

`HistoryCategory` distinguishes automatic publications, explicit creations
and pins. Pins survive every `HistoryAction` and do not count toward the
five-entry retention windows.

| Action | Removal rule                                                         |
| ------ | -------------------------------------------------------------------- |
| Trim   | Automatic entries beyond the newest five automatic entries per scope |
| Prune  | Unpinned entries beyond the newest five unpinned entries per scope   |
| Clear  | Every unpinned entry                                                 |
| Age    | Unpinned entries older than 30 days, strictly                        |

Publication order determines which entries count as newest. Age uses each
publication's own timestamp. After clock rollback even the highest order can
expire first. Future timestamps survive the age sweep.

`Contract/Storage/SnapshotHistory` validates each terminal checksum and the
project and filename binding before passing entries to `HistoryRetention`.
This deliberately counts publications across builds even when their bodies
are no longer readable. Unknown or invalid descriptors stay on disk.
`trim()`, `prune()`, `age($now)` and `clear($now)` return counts of removed
publications, removed temporary names and skipped entries. Age and clear
also request the cache's old temporary file sweep. Uncertain removal is
reported as skipped; a failure to inspect the catalog refuses the operation.

`Recording::publishAutomatic()` runs trim only after successful publication.
The new ID remains valid on maintenance failure; `maintenanceWarning` carries
the diagnostic. Explicit creation and pinning use `publish()` without trim.
The application chooses when to call these operations.

`ProjectFilesInterface::latest()` returns `missing`, `incompatible` or the
selected ID and held input. `readPair()` acquires two fixed IDs together.
An input is the filename suffix and one pass over its lines, as for `read()`.
Consumers must still verify the complete document and requested identity
before answering. Selection alone says nothing about freshness or integrity.

## Test ownership and definition of done

`tests/Analysis/Snapshot/Unit/Retention/` covers all four actions, invalid
inventories, scope isolation and clock rollback. `tests/Analysis/Snapshot/Integration/` exercises
capture, worker fallback and release of the accepted generation. Run
`vendor/bin/phpunit tests/Analysis/Snapshot` and `composer selfcheck`
to verify behavior, registered test discovery and ownership. Changes must
preserve pins, input-order independence and idempotence at a fixed time.
