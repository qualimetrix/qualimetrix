# Infrastructure Cache

AST caching is shared across projects, content addressed, versioned and bounded.
Cache data is untrusted input. A cache problem costs a miss; the parser still
uses the current immutable source bytes.

## Structure

```
Cache/
├── Contract/
│   ├── CacheConfiguration.php
│   ├── CacheConfigurationResolverInterface.php
│   ├── CacheConfigurationStoreInterface.php
│   └── CacheOpener.php
├── AstEntryCodec.php
├── CacheClearOutcome.php
├── CacheConfigurationResolver.php
├── CacheConfigurationStore.php
├── CacheDirectoryContents.php
├── CacheFactory.php
├── CacheInterface.php
├── CacheKeyGenerator.php
├── CacheLayout.php
├── CacheSection.php
├── CacheSweep.php
├── CacheWriteException.php
├── FileCache.php
├── Root/
│   ├── CacheDirectoryEligibility.php
│   ├── CacheLocationJudgement.php
│   ├── CacheRootUntrusted.php
│   ├── CacheSource.php
│   └── DefaultCacheDirectory.php
├── Snapshot/
│   ├── Catalog/
│   │   ├── CatalogCheck.php
│   │   ├── CatalogObservation.php
│   │   ├── LockedCatalog.php
│   │   ├── PayloadBinding.php
│   │   ├── ProjectCheck.php
│   │   └── ProjectContents.php
│   ├── Ledger/
│   │   ├── Bounds/
│   │   │   ├── LedgerFields.php
│   │   │   └── LedgerLimits.php
│   │   ├── Inventory/
│   │   │   ├── Descriptor/
│   │   │   │   ├── ObservationStamp.php
│   │   │   │   └── PayloadIdentity.php
│   │   │   ├── InventoryCheck.php
│   │   │   ├── LedgerHeader.php
│   │   │   ├── LedgerInventory.php
│   │   │   ├── ProjectDirectory.php
│   │   │   ├── Publication.php
│   │   │   ├── PublicationClaim.php
│   │   │   ├── Registration.php
│   │   │   └── ReservationProgress.php
│   │   ├── Maintenance/
│   │   │   ├── PublicationProgress.php
│   │   │   ├── PublicationWork.php
│   │   │   ├── VictimCheck.php
│   │   │   └── WorkHeader.php
│   │   ├── InvalidLedger.php
│   │   ├── InventoryRows.php
│   │   ├── LedgerCodec.php
│   │   ├── LedgerReader.php
│   │   └── WorkRows.php
│   ├── Publication/
│   │   ├── LinkEvidence.php
│   │   ├── LinkInspection.php
│   │   ├── PayloadDigest.php
│   │   ├── PublicationAdmission.php
│   │   └── PublicationCharges.php
│   ├── Registration/
│   │   ├── RegistrationJournal.php
│   │   ├── RegistrationSession.php
│   │   └── ReservedProject.php
│   └── Root/
│       ├── BarrierMode.php
│       ├── CatalogInterval.php
│       ├── ControlAccess.php
│       ├── ControlFile.php
│       ├── ControlSet.php
│       ├── DirectoryAuthority.php
│       ├── DirectoryInventory.php
│       ├── DocumentPurpose.php
│       ├── LedgerInput.php
│       ├── PublicationLease.php
│       ├── PublicationPhase.php
│       ├── RootBootstrap.php
│       ├── RootDirectory.php
│       ├── RootFailure.php
│       ├── RootLifetime.php
│       ├── RootRefusal.php
│       ├── RootState.php
│       └── SnapshotRoot.php
├── SweepPolicy.php
└── SweepStepOutcome.php
```

## Directory and trust boundary

`DefaultCacheDirectory::for()` takes an environment snapshot. An absolute
supported `XDG_CACHE_HOME` takes precedence; otherwise Linux/BSD use `$HOME/.cache`,
macOS uses `$HOME/Library/Caches`, and the Windows branch reads `LOCALAPPDATA`.
The root is `<base>/qmx`. Core's existing path contract is POSIX: native Windows
drive and UNC paths cannot be represented, and unsupported defaults are disabled.
Canonicalisation must also retain a supported path. Native Windows operation is
not promised by selecting its environment variable.
The old checkout `.qmx-cache` is not read. The Docker image sets
`XDG_CACHE_HOME=/cache`; retaining entries across containers requires a mounted
volume at `/cache`, with a separate volume for each uid.

The resolver captures `getenv()` for a configured run. The store captures cwd
and environment at its first runtime read after reset, never during container
construction. `CacheSource` retains the explicit writer or default source.

The resolver separates directory selection and provenance from the explicit
directory judgement. Location refusals retain the resolved value and its writers;
trust failures retain the winning source spelling.

Explicit directories are judged before analysis when caching is enabled or
`--clear-cache` uses the location. `--no-cache` without clearing does not judge
an unused root. A canonical root equal to or
below the project root refuses with its source and advice to use a directory
outside the checkout; project root `/` is exempt. The root must be creatable
under Core's link/access policy. On POSIX an existing root must belong to the
effective uid and have no group or other write bits. `CacheRootUntrusted` carries
an environment failure without importing Console. A default failure instead
disables caching with one warning on opening. Ancestor ownership and permissions
are not additional cache-root trust checks.

`Root/` owns `DefaultCacheDirectory`, `CacheDirectoryEligibility`,
`CacheLocationJudgement`, `CacheRootUntrusted` and `CacheSource`: choosing a
location, retaining its provenance and deciding access trust. Configuration,
opening, sweeping and clearing consume that same root judgement; they do not
repeat its policy.

## Snapshot root ownership

`SnapshotRoot` is an internal, single-use operation. The AST factory and
commands do not initialize it. Supply the verified physical working
directory and a separate, existing cache parent. Native effective-uid
support and local POSIX locking are required. Only the creator of the
private `qmx-history-v1` directory can provision its empty `writers`
and `catalog` locks, then publish `ledger` and finally `state`. An incomplete directory can
belong to a live creator. Retry later; if it persists, preserve the
directory and select another local cache parent with working locks.

`initialize()` returns the verified state after releasing both locks.
`enterWriter()` and `enterExclusive()` require a complete, active root
and retain ownership until release. Use `assertActive()` before protected
operations and `release()` in `finally`. `cancel()` records a request;
it never releases a writer's barrier in the middle of protected work.
After winning `mkdir`, finish the bounded handoff before reporting
cooperative cancellation. A thrown interruption can leave partial controls.
For these paths `completed()` records that initial verification produced a state.
It survives cancellation or later loss of ownership and grants no rights.
`cleanupFailed()` reports observed stage and lock release errors, including
automatic lock release on acquisition or verification failure.
Successful explicit release stays silent after cancellation. If release
fails, a pending cancellation takes precedence over the cleanup error.
Keep the first work exception when releasing in `finally`: callers must
catch release failures separately during unwinding. Only render the
public refusal reason. Nested diagnostics can contain local paths.

`RootBootstrap` uses one exclusive `.qmx-ffffffffffff` stage for each
control in turn. It checks each published file against the sealed inode
after removal of the temporary name and retains that identity through
handoff. The directory can contain five names during the last link.
`ControlSet` binds each lock and marker to its literal path in this
directory. A failed lookup immediately after unlink returns `Unavailable`:
PHP cannot distinguish a missing name from an inspection error there.
A stable incomplete listing on a later admission returns `Incomplete`.
`LedgerCodec::initial()` encodes the empty v2 inventory for the state
generation. `ControlSet` inspects and verifies the current ledger under
the catalog lock on each active check, including cleanup. The writer
barrier alone gives no authority to read it. See
[ADR 0171](../../../docs/adr/0171-initial-ledger.md) and
[ADR 0174](../../../docs/adr/0174-physical-ledger-read.md).

Control validation checks physical ownership, mode, link count, device
and inode, then verifies generation and ordered inode bindings. Paired
bounded directory scans can detect inconsistent listings; PHP cannot
distinguish two identical silent short reads from complete enumeration.
Disagreeing scans return `Unstable` even under lock: a short read cannot
prove interference. This differs from a stable partial set (`Incomplete`)
and contention (`Busy`). Exhausting the parent retry after election can
strand an empty directory. Preserve it and select another cache parent.
These root operations do not recover, freeze or publish records.
See [ADR 0167](../../../docs/adr/0167-snapshot-root-handoff.md).

## Physical registration

`RegistrationSession` is internal to Cache and currently exercised only
on disposable roots. `begin()` retains both locks until explicit `abort()`,
`release()` or the transfer phase of `publish()`. Supply a `PublicationClaim`, a maximum byte charge and a
lock timeout. `pending()` accepts only bound empty projects and historical
counters. `forPublication()` also accepts committed history. Both refuse
outstanding registrations and maintenance. `RegistrationSession` acquires its own pair and alone
creates the directory, holds the empty file and publishes each binding
via the first of eight reserved metadata slots. `ReservedProject` checks
paths, permissions and physical facts. `RegistrationJournal` derives
successors and checks readback. `LockedCatalog` checks the pair,
names, expected phase and canonical bytes around each replacement.
Once the starting inventory is verified, an invalid byte charge raises
`InvalidArgumentException`. Exhausted capacity returns `RootRefusal::Limit`
through `RootFailure`. Neither case changes the root.

`abort()` verifies and removes only the owned empty file and retires its
charge, retaining the directory. Cancellation permits this terminal
operation. Release and destruction abandon the file and charge. Capture
the primary error before cleanup. `cleanupFailed()` covers explicit
stage and lock release; transient reads preserve their first failure.
An interrupted transaction can leave a root unusable. Preserve it.
See [ADR 0177](../../../docs/adr/0177-physical-registration.md).

## Sequential physical publication

`RegistrationSession::forPublication()` binds a trusted, deterministic,
side-effect-free `PublicationAdmission`, the bytes and the observation stamp.
`pending()` cannot publish. Both paths require space for the full 64-byte
final name before reservation. `begin()` checks prior locators and exact
project-local pins, then charges the actual nonempty input up to the
smallest of 1 MiB, the reservation and the policy record limit. A quota
refusal or any proposed removal raises `Limit` before changing the root.
A duplicate pin raises `PinConflict`. `publish()` takes only a catalog
lock timeout. An invalid timeout leaves explicit `abort()` available.

The session retains shared `writers` during transfer and readback. It
reacquires the original `catalog`, verifies the unchanged ledger and
all prior file metadata and repeats admission. Disagreement raises
`Unsafe` and preserves the bound stage. The session records the candidate
before exclusive linking, verifies both links and the bytes, then removes
the stage and confirms the record. Only normal return proves completion.
`candidate()` and `publicationState()` preserve diagnostic information:
even `pending` can coexist with a committed name. Never retry or infer
cleanup rights. This path has no CLI, recovery or concurrent publisher.
See [ADR 0180](../../../docs/adr/0180-first-publication.md) and
[ADR 0181](../../../docs/adr/0181-history-admission.md).

## Physical catalog observation

`SnapshotRoot::observeCatalog()` reads an existing active root once under
shared `writers` and exclusive `catalog`. `DocumentPurpose` keeps this
read separate from initial-only admission. `ProjectContents` groups
expected files from the ledger. `CatalogCheck` compares root names and
`ProjectCheck` verifies each project and its children without opening
payloads. Unbound entries or unfinished maintenance prevent observation.
Only after release and owner checks does the operation report completion
and return `CatalogObservation` with its immutable inventory.

The observation cannot establish current ownership after release, prove
absence or authorize a write. See [ADR 0175](../../../docs/adr/0175-catalog-observation.md).

## Interrupted publication inspection

`Publication/LinkInspection` checks one expected generation and transaction
on an existing root. It takes both locks exclusively. A `before` intent
must have an actual candidate at its committed name. `PayloadBinding`
fixes its identity and link count; a second link must be the recorded
stage. `LockedCatalog` verifies both catalog images around the read.
`PayloadDigest` checks a borrowed descriptor in chunks of at most 64 KiB
and requires physical EOF. The byte limit covers payload bytes; a separate
one-byte probe detects trailing data.

After release `LinkEvidence` reports the inventory and whether the stage
was also linked. A refusal leaves the outcome unknown. This operation
cannot publish, retire a reservation, authorize cleanup or certify the
meaning of payload bytes. Do not use the exclusive inspection for normal
queries. See [ADR 0179](../../../docs/adr/0179-interrupted-link.md).

## Detached snapshot inventory

`LedgerCodec::decode()` accepts complete, bounded LF-terminated lines
and an independently supplied generation. It returns an immutable
`Inventory/LedgerInventory` after canonical byte, reference, checksum
and end-of-input checks. `InvalidLedger` reports malformed data without
including the input. Source exceptions propagate. The source must cap
reads and distinguish EOF from a failed read. `encode()` yields complete
lines; a partial iteration cannot be published.

`Root/LedgerInput` borrows the open control descriptor and checks the
physical extent and EOF. `ControlFile` retains identity checks and close
ownership. Only revision zero can pass initialization or `PublicationLease` admission.
The internal v2 codec
uses `InventoryRows` for project, publication and registration rows,
including the candidate of an attempted publication. It describes
expected files. It cannot verify current filesystem contents, grant
permission to mutate them or determine the outcome of an interrupted
publication. `Bounds/LedgerFields` validates scalar fields across inventory
and maintenance. `Bounds/LedgerLimits` caps the representation independently of
admission quotas. See [ADR 0172](../../../docs/adr/0172-ledger-inventory.md).

`Inventory/ReservationProgress` derives registration, directory binding,
stage binding and confirmed abort images. A normal registration step
requires every other reservation to be bound. `LedgerHeader` advances
revision, transaction and order counters without reusing retired numbers.
`tryReserve()` returns null for exhausted row or counter capacity.
`reserve()` still rejects every impossible transition with `InvalidLedger`.
These operations require external physical proof. See
[ADR 0176](../../../docs/adr/0176-reservation-progress.md).

`Maintenance/PublicationProgress` computes immutable successors. `prepare()`
attaches the ordered decision to the candidate before publication.
`confirmPublication()`, `confirmFiles()` and `confirmDirectories()` each
require independent evidence from the future caller. None of these methods
inspects the disk, executes policy or deletes files. `WorkRows` preserves
the decision order across encoding. See [ADR 0173](../../../docs/adr/0173-publication-work.md).

## Publication admission

`PublicationAdmission::prepare()` accepts a bound quiet inventory, the
publisher's transaction and a sealed candidate. `PublicationCharges`
maps committed bytes, publication order, scope and category to the
Snapshot policy. Count each other reservation at its maximum. Keep
empty projects in the input. The publisher's charge is its actual size.
`preflight()` projects a quiet catalog and the proposed registration
before reserving. The policy adds a missing publisher. Directory
selection assumes reclaimable projects; an eventual removal executor
must exclude known residue and verify physical emptiness independently.

The result is a policy refusal or a proposed before-link inventory.
`Incomplete` blocks unresolved work. `Limit` blocks a full ledger or
insufficient revision room for confirmations and all foreign aborts.
An inconsistent candidate or an ineligible victim fails validation.
Neither the projection nor an accepted decision grants filesystem
authority. See [ADR 0178](../../../docs/adr/0178-publication-admission.md).

## Publication ownership

`PublicationLease::pending()` chooses the long lifetime before any
reservation. `enter()` takes shared `writers` and exclusive `catalog`.
`assertActive()` validates the pair. `leaveCatalog()` drops only the
catalog lock. Between intervals, `assertBarrier()` verifies the original
barrier and directory; it cannot authorize metadata decisions.
`reenterCatalog()` takes a fresh lock on the original catalog inode and
verifies the complete generation. Both phases retain the writer barrier.

`enterCleanup()` is a terminal transition, including from the initial
pair, after cancellation or after a clean native reentry timeout. It
reuses an already held catalog lock or acquires it with its own deadline.
Only `assertCleanup()` authorizes reconciliation of the caller's own
operation. Identity loss or failed release ends all authority. After
successful `enter()`, a failed publication unlock reports `Unavailable`
even under cancellation and preserves the first explicit cause across
silent failures. A failed initial `enter()` retains its original refusal;
check `cleanupFailed()` for a secondary release failure. Stop all
mutations, explicitly abandon uncertain stages and release in `finally`.
Keep the primary failure if release also fails. See
[ADR 0169](../../../docs/adr/0169-publication-lease.md).

## Entry producer

Only `ast-v<N>/` is created inside the supplied root. Entries are
`ast-v<N>/<two lowercase hex characters>/<64 lowercase hex characters>`.
Directories use mode `0700`; `CACHEDIR.TAG` belongs to the version directory,
so an explicit root containing unrelated data is not tagged as cache.

`CacheKeyGenerator::generateForContent()` computes SHA-256 over length-prefixed
fields (`<decimal byte length>:<bytes>`): PHP major/minor, exact installed parser
version (including a branch reference), `short_open_tag`, `zend.multibyte`,
`zend.script_encoding`, then source bytes. Paths, project and writer do not enter
the key. An unavailable parser version returns an empty key; `open()` publishes
that verdict after the run logger is configured.

`AstEntryCodec::FORMAT_VERSION` versions the producer. Increase it whenever
encoding, parser construction/options/lexer or pre-write AST processing changes.
PHP and parser versions remain key fields. The producer witness records encoded
AST bytes alongside the parser version: a changed parser requires re-recording;
changed producer bytes require a format bump and re-recording.

The codec serializes under `serialize_precision=-1` and restores the setting in
`finally`. Allowed classes are derived once from the installed parser: concrete
Node implementations and Comment classes. Decode rejects active object cycles while preserving shared nodes in an acyclic
graph. The parser produces no parent links; a cyclic attribute is refused too.
Decode requires `list<Node>` and
rejects foreign or incomplete objects inside nested attributes, uninitialised
mandatory node or comment properties and excessively deep/cyclic array structures. Invalid
entries are deleted and counted; workers' discards are not added to the coordinator count.
The codec walks trees iteratively on both write and read. Its shared depth bound
is 4096 validator levels, matching PHP's default `unserialize_max_depth` and
passed explicitly on read. Trees beyond the bound or with an active cycle are
not cached; skipping their write does not count as a discarded entry.

Writes retain Core's judged full temporary-sibling publication and identity
checks. There is no serializer marker or cross-version invalidation.

## Run lifecycle

`CacheFactory` implements `Contract\CacheOpener`. `open()` is idempotent until
reset: judge the default, emit its verdict once, sweep, then return the directory
or `null`. `StrategySelector` opens before choosing sequential or parallel
execution. Coordinator `CachedFileParser` also opens lazily for parsing outside
the strategy. Workers receive the accepted directory and construct `FileCache`
directly. `create()` never sweeps.

`clear()` reuses the same memoized location judgement, independently of AST
enablement or parser-version availability. It neither opens the current format
nor sweeps. An unusable default returns no clear outcome; an explicit invalid
source retains its named refusal, including with caching disabled.

Runtime configures the factory logger after logging is ready. Completion calls
`reportDiscardedEntries()` once for the final coordinator count. Reset drops the
opened directory, cache instance, count-publication state and logger; the default
logger is `NullLogger`. CachedFileParser does not retain a previous run's cache.

## Bounded storage and clear

Each open sweeps 16 consecutive shards from `ast-v<N>/.sweep`, across all versions.
An unreadable cursor chooses a random start. Entries older than 30 days are
removed. A shard over 8 MiB then loses oldest entries until within quota, except
for its newest entry, which may exceed the quota alone. Hits touch mtime; empty
shards are removed. Concurrent removal failures are ignored. Core publishes the
cursor; a failed cursor write is a debug diagnostic. Temporary publication
siblings use Core's single name predicate for writing, sweeping and clearing.
Old siblings in shards and version metadata are aged out; recent siblings are
kept during sweeping so active writers retain their names.

Sixteen successful cursor steps cover all 256 shards. Per format the bound is
2 GiB plus entries written since their shard's last sweep and one oversized newest
entry per shard. Recent temporary siblings are retained until the same 30-day
age limit and add their bytes beyond that cache-entry target. Foreign names and linked shards are not swept. There is no
configurable quota.

`clear()` atomically detaches each version directory to `.clearing-<random hex>`.
It removes only layout names, retains foreign files and reports incomplete clear
when owned entries remain, the layout cannot be inspected, or a detached
directory remains. Foreign files are preserved and their retained directory
prevents a misleading successful clear. Root-level unrelated
files are untouched. Detached-directory retries enumerate the selected root
literally, including names containing brackets, stars or question marks.
`CacheLayout` enumerates retained directories before current versions; the
clear lifecycle folds both through one path and preserves retained-file refusals.
Clear affects all projects sharing this user's root; an invalid default is not cleared.

## Definition of Done

- A complete snapshot root reopens under the same ordered pair of locks.
  Preserve partial, unsafe and frozen controls without repair. Recheck
  cancellation, fork, interrupted creation and reverse-order release.

- Cold, warm and poisoned cache runs produce source-derived findings.
- Keys reflect source bytes and parsing environment, excluding paths.
- Explicit invalid roots refuse when caching or clearing uses them; default failures disable once. Disabling caching without clearing leaves an unused root unjudged.
- Codec round trips preserve floats/comments and reject foreign objects.
- Open/sweep/warnings occur once per run on both coordinator entry paths.
- Sweep covers shards/versions with age and quota bounds.
- Clear preserves unrelated data and reports failed deletion.
- Reset releases cache and logger state between invocations.

## Locality

Cache owns configuration, trust, codec, layout and storage lifecycle. Named
contracts serve its external consumers; delivery and DI retain their adapters.
