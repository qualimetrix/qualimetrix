# Snapshot

## Subject and boundary

`Analysis.Snapshot` owns observation history, selection, queries and comparison under
`src/Analysis/Snapshot/` and `tests/Analysis/Snapshot/`. Retention acts on
one project's history.
Infrastructure owns physical storage, locking and CLI delivery.

Retention remains private. `Contract/Capture` exposes the
observation assembler to Console and defines the installation evidence
required from Composer. `Contract/Storage` exposes `Recording`, `CurrentSnapshot`,
`FixedQuestions`, `SnapshotSelection` and `SnapshotHistory` to Console. Infrastructure Cache
supplies the project-local files through `ProjectFilesInterface`.
`Format/SnapshotSummary` builds the `SnapshotSelection` summary for both
`Recording` and `CurrentSnapshot` from the publication and its observation.
Creation stages one file. Maintenance starts only after successful publication.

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
work for an accepted attempt before storage. Image validation adds independent
passes for the roster, installation, graph decoding, assignment restoration
and graph verification. Each uses the corresponding reader limits. The
writer and reader also hash each ordered section during transfer.
Image verification carries the original read budget through graph admission,
spelling replay, assignment decoding, graph projection and context reconstruction.
For flat sections the cursor uses rows already seen as an upper bound on
the size of each growing table, including transient joins. This can refuse
large sparse sections early. The graph and assignment decoders account for
their own nested populations.
The same initial ceiling applies to both inputs of a comparison and its
projections, including sorting and membership changes.
A memory refusal is operational: it never authorizes a
refresh or marks a valid publication corrupt.
These counters bound the recorded work, not PHP heap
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
evidence in reports. `CaptureRefusal` (printed through `describe()`) leaves an already completed analysis
available to its caller.

`Contract/Capture/MeasurementTransfer::capture()` issues a transfer during
live assembly, checking the exact roster and scope before Run closes its
transfer. Detached observations carry no right to issue another transfer.
`Recording` weakly remembers the transfer and observation, accepts
one delivery, and requires that observation again at publication. The projection
must still have its original result at delivery. The result can be released
before the image is sealed.

## File format

`ProjectFilesInterface` stages a single SQLite image through `beginImage()`.
`MeasurementWriter` streams effective definitions, subjects and scalar values
into separate relations. The measurement section holds mode, scope, absences,
counts and digests. `MeasurementReader` verifies the ordered streams against
those digests, the accepted roster and DependencyModel's canonical declarations.
The value cursor advances alongside the subject cursor, including empty bags.
`MeasurementAbsences` matches each absence group to a configured formula at
its reporting level. It checks ordered, distinct examples against the counts,
recorded subjects and values without retaining unsampled measurements.
For full runs with collected files, every configured formula yields one
value or absence per subject at its level. Reconcile both absence counts
with the population after subtracting recorded values, even when only three
examples survive or a group is missing.
With no successfully collected files, keep definitions and reject measured
subjects. In a full capture with measured files, `MeasurementAggregates`
requires one project, at least one namespace and the namespaces of recorded
declarations including their named ancestors. Files without declarations
can contribute additional namespaces whose identities cannot be recovered.
`SnapshotSummary` checks the summary section against the decoded publication.
Require the producer's return value after each relation: a consumer that stops
early cannot certify a prefix. Check depth against the unresolved flag within
each subject and require the saturation flag exactly at the NPath limit.
Run checks the measured scope against the walk; a complete walk alone cannot
recover the manifest's original assessment of the project universe.
Check the file set against successful collection, including files that failed
later inspection. Check a callable's owner against its class and file, using
the owner's own ordinal. A named class can inherit an anonymous context from
an enclosing class. Its name alone cannot establish that it has an owner.
`Recording` requires the original measurement transfer. `ImageCandidate`
verifies it before publication. `ImageFrame` delimits the closed database and `ImageEnvelope`
binds its length and digest to the same history terminal. `RecordCursor`
feeds decoded records into the existing owner decoders. During creation it
checks each section against the ordered typed tuples sent to storage.
`ObservationReader::image()` uses the accepted observation only during
creation. Without one it independently recomputes the assignments.

`snapshot-v7` starts with SQLite and ends with a versioned length footer and
the history terminal. The `outgoing` section maps graph nodes to runs of
physical occurrences. The `owners` section groups compact assignments and
cycle marks by view. Build them from the accepted graph and assignment
stream. Verify the transfers before publication and reconstruct both from
independently decoded evidence during validation.

The format counts roots, exceptions and selected directions in each assignment `view` row.
After the reach bans, read each `requiredRoot` path and its counted `value`
rows, then each `requiredRootException` file and reason. Check byte order,
static layer references and containment on hydration and independent replay.
Each subsequent `directionUse` carries its index, endpoints, root count
and optional reserve reason, followed by ordered `value` rows for the roots.
Recheck grant uniqueness against the saved `allow` selectors.
The build check rejects earlier snapshots before lazy reads, including those
without views. The history terminal remains readable without SQLite.

Keep ordered entry criteria, compact per-name outcomes, the reach work
limit and per-view bans. Recompute outcomes from verified class evidence
during deep replay even when the live producer was off. The
terminal catalog stays compatible so old pins survive retention. Reading
an old body requires its matching build.

`RecordLine` carries positional tuples, with a leading NUL and base64 for raw
byte strings that start with NUL or are not UTF-8. Each line including LF
fits in 64 KiB. `Publication` binds the body digest to project, scope, build,
ID, timestamp, category and pin. Its terminal checksum lets maintenance
check metadata without restoring the graph. Readers check framing and
publication identity before exposing records. `holdForQuery()` skips the
body digest for ordinary fixed questions only. Checksums
detect damage; they do not establish the origin of the data.

`ScopeRecord` hashes the header and individual ordered selector rows.
`ObservationReplay` compares the recorded roots and generated policy to
the discovery evidence. `Installation/InstallConsistency` checks the
recorded root selection and placement evidence before closed replay.
The assignment owner compares the schedule, names, contexts and declaration
origins to `GraphObservation::facts()` without rebuilding metric indexes.
Deep verification requires exhaustion of all recorded external answers.

## Current selection

`CurrentSnapshot` selects the latest compatible publication for the live
scope before validating its held file. Missing or corrupt data and confirmed
changes can trigger one refresh. An inconclusive live inspection stops the
query. Never search backwards for an older answer. Run compares discovery
and parser inputs. Composer checks installation evidence after admission
of the graph and views. With no reusable result, `select()` returns a bounded reason. Console
can refuse the refresh or measure once under the same resolved configuration.
`Recording::refresh()` includes that reason and warns if the new observation
lacks reusable evidence. The result can still answer the immediate question.

`CurrentSnapshot::fixed()` checks the full envelope, schema and summary offline.
`CurrentSnapshot::questions()` passes a `FixedQuestions` object to a callback.
One image supplies all answers until the callback exits, including on failure.
It has no export operations. Use `fixed()` for export, including graph streams.
`Format/StoredSnapshot` loads the graph on demand. `StoredViews`
admits the assignment stream when first needed, then opens a fresh cursor
on the held image per traversal. `validate()` independently replays the
entire observation and returns a `ValidationSummary`. `compare()`
acquires both inputs with `holdPair()` and admits both graphs and views before
comparison. Missing, damaged or incompatible operands fail the request. Neither
operation consults current project inputs or substitutes a newer publication.
`DiffOperand` keeps coverage, graph and views. Drop parser outcomes and
installation evidence before admitting each operand's views. Pass both projections
directly to `SnapshotDiff::compare()`. It
releases them after projecting graph and coverage changes so the view rows
can reuse that memory. Keeping a caller reference would retain the graph.

## Questions and export

`Graph/ReachQuery` receives collection completeness and declaration lines
from the selection. Consumers use reverse traversal through implementations of demanded types;
unreached delegates to Architecture's `EntryReach`. Stored facts suffice, so
a snapshot answers with the current walk. `path` and the neighbour queries
keep to recorded dependencies. `ReachPreview` bounds rows and path steps,
while `DeclarationSites` counts omitted physical sites. `Diff/EntryDiff`
compares clause order and compact outcome strings. Export streams those
strings by name and includes bans with their view policy.

`SnapshotSelection` pairs a public summary with either an accepted
`AnalysisObservation`, a deferred `StoredSnapshot` or a `LoadedSnapshot`. `Recording::publish()`
and `refresh()` use the accepted observation directly, without reopening the
file. `ask()`, `graph()` and `export()` use that same evidence. Private source
bindings, installation answers and discovery proofs stay inside Snapshot.

- `FixedQuestions::ask()` can resolve one-hop ungrouped `deps` without a kind
  filter from the node catalog and indexed graph ranges. Other graph
  questions use the full graph.
- `CurrentSnapshot::metricShow()` and `metricRank()` materialize one fixed
  answer and release the image even on failure. `Format/MeasurementReader`
  checks the requested rows and their supporting facts. `Query/MetricQuestions`
  loads the graph only for joins. Class declaration hits read their exact
  logical and physical subjects; class rankings read both populations.
  Joins read the selected owner block and use all original graph occurrences.
  `Query/Metrics` compares finite numbers
  without rounding integers, counts quality before limiting the answer and
  joins direct occurrences to the saved assignments. Keep exact source
  declarations and folded logical targets distinct. A logical overlay
  contributes once to a ranking, regardless of its declaration count.
- `Query/Questions` resolves graph and view questions. `Graph/QuestionNames`
  looks up folded class identities, accepts an unambiguous short name and
  checks view subjects against observed names. `NameHints` bounds suggestions.
  `Graph/Grouping` supplies view memberships or namespace prefixes to
  [DependencyModel's graph queries](../Evidence/DependencyModel/README.md#observation-queries).
  Without endpoints `edges` asks for the group matrix. There and in group
  cycles a namespace group accepts declared classes only, as judged by the
  graph, so the answers agree and work without views; a layer over external
  classes stays. `unassignedClasses` counts declared classes without an
  established layer.
  Namespace groups exist only for a query. Preserve uncertainty and provisional
  expansion independently of preview limits. No query executes rules.
  For `cycles` with `proposeCut`, resolve a member as an edge endpoint label.
  `Grouping::returnMarks()` uses only the saved view's exact marked targets
  and expanded kinds. A permission without a relation filter covers every
  kind. Namespace groups supply no marks. `ViewQuery` filters rows after
  evaluation across all views; reuse the membership map across both passes.
- `Query/Views/ViewQuery` selects observed names and views before applying
  list limits. `assignment()` returns `hasViews` and `assignments` with
  `items` and `omitted`. `explain()` returns one assignment, empty templates
  and per-layer tests from Architecture's `AssignmentRead`. A known name
  with no declared views has an empty matrix. Missing required evidence fails.
- `Query/Diff/SnapshotDiff` compares physical occurrence multisets, declarations
  including isolates, node spelling and status, coverage, policy, expansion,
  membership and exposed surfaces. Each `membership` assignment row records
  the selected `layer` (possibly null) and `contender: null`. For uncertain
  assignments, each possible owner gets a separate row with its name in
  `contender`, including the selected layer when it is a candidate. These
  rows share the same preview limit. `exposes` only tracks declared classes
  exposed by their selected layer. Scope and configuration changes have
  separate flags. Truncating a change list preserves its omitted count.
  Compare `requiredRoots`, `requiredRootExceptions` and `directionUses` as declared policy,
  even when assignments agree. Export nonempty collections without writer paths or live verdicts.
  Stored declarations cannot establish current directory or file coverage.
- `Query/Export/SnapshotExport` projects scope, completeness, failures, coverage,
  view names, definitions, policy, assignments, nodes and edges. Keep one node
  per physical declaration plus external and unresolved names. Each recorded
  occurrence retains source declaration identity, observed spellings, shape,
  attribute site, declaration flags and a `sites` list with file, line and kind.
  Console applies preview limits only to text during export. For DOT,
  `graph()` supplies the ordinary graph to Reporting's projection contract.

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

`Recording` runs age maintenance after successful publication. Automatic
check capture (`publishAutomatic()`) and refresh also trim automatic history.
The new ID remains valid on maintenance failure; `maintenanceWarning` carries
the diagnostic. Explicit creation and pinning use `publish()` without trim.
The application chooses when to call these operations.

`ProjectFilesInterface::latest()` returns `missing`, `incompatible` or the
selected ID and held input. `holdPair()` acquires two fixed IDs together.
Open each input once after releasing the catalog lock. Every storage-backed
iterable and active iterator retains its session. A late refusal ends the
answer without reopening history or starting another analysis.

## Test ownership and definition of done

`tests/Analysis/Snapshot/Unit/Retention/` covers all four actions, invalid
inventories, scope isolation and clock rollback. `Unit/Query/` covers question
resolution, view details, export and row comparison. Integration tests exercise
capture, worker fallback, release of the accepted generation and fixed diffs.
The worker fallback lifetime test requires process workers. Xdebug's `develop`
mode retains stack arguments after the simulated submission failure even with
`zend.exception_ignore_args=1`. In that mode each data set runs in a fresh
PHPUnit process with `XDEBUG_MODE=off` so the weak reference measures whether
the observation retains the repository. Coverage alone runs in process.
Keep answers equivalent across capture and replay. Verify duplicate sites,
uncertainty, omitted counts, changed scopes and refusal of either invalid
operand. Preserve the separation of public exports and private proof. Run
`vendor/bin/phpunit tests/Analysis/Snapshot` and `composer selfcheck`
to verify behavior, registered test discovery and ownership. Changes must
preserve pins, input-order independence and idempotence at a fixed time.
