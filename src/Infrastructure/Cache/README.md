# Infrastructure Cache

AST caching is shared across projects, content addressed, versioned and bounded.
Cache data is untrusted input. A cache problem costs a miss; the parser still
uses the current immutable source bytes.

## Structure

```
Cache/
├── Snapshot/
│   ├── Catalog.php
│   ├── HeldImage.php
│   ├── ImageSession.php
│   ├── PendingFile.php
│   ├── PendingImage.php
│   ├── ProjectDirectory.php
│   ├── ProjectFiles.php
│   ├── SnapshotInput.php
│   ├── SnapshotRoot.php
│   ├── SQLite/
│   └── TemporarySweep.php
├── Contract/
│   ├── CacheConfiguration.php
│   ├── CacheConfigurationResolverInterface.php
│   ├── CacheConfigurationStoreInterface.php
│   ├── CacheOpener.php
│   └── SnapshotLocation.php
├── AstEntryCodec.php
├── CacheClearOutcome.php
├── CacheConfigurationResolver.php
├── CacheConfigurationStore.php
├── CacheDirectoryContents.php
├── CacheDirectoryEligibility.php
├── CacheFactory.php
├── CacheInterface.php
├── CacheKeyGenerator.php
├── CacheLayout.php
├── CacheLocationJudgement.php
├── CacheRootUntrusted.php
├── CacheSection.php
├── CacheSource.php
├── CacheSweep.php
├── CacheWriteException.php
├── DefaultCacheDirectory.php
├── FileCache.php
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

Explicit AST directories are judged before analysis when caching is enabled or
`--clear-cache` uses the location. `--no-cache` without clearing does not judge
an unused AST root. Snapshot storage checks its own root independently.
A canonical root equal to or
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

## Entry producer

The AST producer creates only `ast-v<N>/` inside the supplied root. Entries are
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

## Snapshot files

`Snapshot/ProjectFiles` implements Snapshot's project storage contract for
creation, acquisition and maintenance. It takes the canonical working root and either
the explicit cache directory or `null` for the environment default. The AST
YAML setting does not participate. `SnapshotRoot` applies the shared root
judgement to the requested spelling, then addresses storage by the physical
path behind any trusted links. Links inside `snapshots/` refuse. `ProjectDirectory` keeps a private
`snapshots/<SHA-256 of canonical working root>/` directory and one stable
`.lock` there. Reads never create directories or a lock. A project without
published names can have an interrupted first stage and no lock.
Concurrent directory creation requires a fresh successful stat, physical
path and trust checks before continuing through the remaining components.

`PendingFile` batches small chunks up to 64 KiB during publication.
Core seals the private sibling before lock acquisition. Under the
project lock, `Catalog` checks recognized names for regular files, distinct
positive orders and an exact ID match. Publication allocates the maximum
order plus one and links exclusively. Callers discard the stage in `finally`;
even a failure after linking leaves the final name alone. The caller retains
the candidate ID for diagnostics.

`beginImage()` returns a `PendingImage` backed by that stage. When signal
masking or asynchronous delivery with explicit dispatch is available,
`WorkspaceCleanup::protect` defers interrupts through stage and scratch
acquisition and scratch removal. The lock wait stays interruptible. The
first lock creation can leave a temporary sibling for the age sweep.
`SnapshotLocation::requireSQLite()` delegates to the same runtime check as
`SQLite/ImageDatabase`. Opening images requires PHP SQLite3 with SQLite 3.31 or newer
and `trusted_schema` disabled. It writes ordered sections in one transaction.
In that same transaction `DatabaseRecords` streams definitions, subjects and
numeric values through prepared statements. `SQLite/Measurements` defines
the three physical tuple shapes and their order. Each traversal checks the
storage classes and field bounds before handing rows to PHP, then checks
the sequence and numeric representation. `verify()` checks SQLite integrity,
foreign keys and section ranges; the validator must also consume each
measurement relation to compare its rows with the accepted observation.
`SQLite/ImageWorkspace` owns the private database and rollback journal.
The writer closes before validation. Only the receipt from that validation
can authorize streaming the same bytes to the stage.

`hold()`, `holdForQuery()` and `holdPair()` acquire regular files under the catalog lock.
Calling the returned factory once consumes a `HeldImage` after unlocking.
Only `holdForQuery()` skips the payload digest for fixed questions. It tries
to link the publication into private scratch, checks the link against the
held descriptor and opens SQLite read-only. If linking is unavailable it
copies from that descriptor. Strict reads always extract a private copy. Frame,
terminal checksum, identity, build and SQLite schema checks still apply.
Use `hold()` for validation and export. `holdPair()` and `latest()` also
verify the full payload digest.
Each `ImageSession` cursor retains the workspace through its final row.
`recordRange()` seeks by section and one-based position and rejects short
ranges. `subjectByCanonical()` and `subjectById()` use the identity index
and primary key. `classSubjects()` filters physical and logical class rows
before decoding. `PendingImage::checkpoint()` uses the current transfer
budget during index construction.
`valuesForSubject()` uses the primary key. `valuesForDefinition()` traverses
the ranking index in its native order to avoid a temporary SQLite sort.
Both use the same scalar projection as the full measurement stream.
The query owner checks subject IDs and orders the final answer independently.
Failed admission explicitly releases the session. After handoff, unwind
only the failed traversal: throw into the suspended generator returned by
`getIterator()` if exception arguments can retain it. `ImageDatabase` closes
that result and statement in `finally`. An extracted session removes its private copy.
A validation session borrows the candidate; `PendingImage` keeps it for
publication or discard.
The exhaustion handler retains only `WorkspaceCleanup`, which owns the
files independently of the session. `ImageBudget` measures headroom at the
start of source transfer, after analysis and when validation starts.

`SnapshotInput` checks the selected inode against the
resolved name and opened handle, then rechecks the name and parent identities.
The reader checks PHP heap growth against 512 MiB and reserves at least 8 MiB and a quarter
of initial headroom under a finite PHP limit. This limits accumulation of
compact records; one allocation can still exceed available memory.
`holdPair()` fixes one absolute ceiling before either extraction. Both
sessions check that same ceiling throughout the comparison.
Snapshot validates the filename suffix against the envelope. Unknown names are ignored. Core's
same-user filesystem race limitations apply; cooperating writers never
remove the lock or modify published files in place.

`latest()` selects the highest order in the exact scope and build, including
pins. It distinguishes missing and incompatible histories. `holdPair()` opens
both names under one lock, even for equal IDs. Both operations return held
inputs for envelope and schema checks after unlocking. There is no fallback to older data.
Output protection inspects all names in the active directory, including
foreign files. Missing directories require proof of absence through a
searchable parent. An inaccessible ancestor or an inconclusive listing
refuses protection. A failed entry stat requires a fresh, successful listing
that contains only inspected names.

`inventory()` scans one project's names and identities under lock, then
reads only the bounded last line from each matching regular file. It
reports unavailable terminals as null. `remove()` reacquires the lock and
checks the selected order, suffix, device, inode, opened file, parent and
unchanged terminal before unlinking. `TemporarySweep` handles only Core
temporary names older than the cache age cutoff and checks the named
identity and age again. Neither operation removes `.lock`. Snapshot owns
the decision to remove published names.

`SnapshotLocation::storageDirectory()` resolves the reserved `snapshots/`
subtree for both the user default and `--cache-dir`. Before claiming files,
`check` and `snapshot:export` refuse named outputs there, including new files,
profiles and logs, even with `--no-snapshot`. Choose a destination outside
that subtree. Directory identities cover symlink parents and case aliases.
Outside the subtree, hard-link protection covers the active history; other
projects are inspected only for explicit clearing.

Only explicit `--clear-cache` calls `SnapshotLocation::prepareClear()`.
It checks the snapshot root and lists literal project keys. The `check`
adapter checks claimed outputs against both the resolved AST directory and
the snapshot cache root before clearing either. When YAML selects another
AST directory, snapshot storage still uses the CLI override or user default.
`SnapshotLocation::clear()` visits one project at a time under its own
stable lock. It needs no checkout for old projects. Pins, unknown files,
fresh temporary files and lock names remain. Unsafe projects and unverifiable
removals make the result incomplete; earlier removals are not rolled back.
Age maintenance uses `SnapshotHistory::age()` on the active project only.

## Definition of Done

- Cold, warm and poisoned cache runs produce source-derived findings.
- Keys reflect source bytes and parsing environment, excluding paths.
- Explicit invalid AST roots refuse when used; default failures disable AST caching once.
  Disabling AST caching leaves snapshot storage and protection active.
- Codec round trips preserve floats/comments and reject foreign objects.
- Open/sweep/warnings occur once per run on both coordinator entry paths.
- Sweep covers shards/versions with age and quota bounds.
- Clear preserves unrelated data and reports failed deletion.
- Reset releases cache and logger state between invocations.
- Fixed snapshot reads hold the verified inode and leave missing storage untouched.
- Snapshot publication refuses duplicate IDs and ambiguous or exhausted orders.
- Snapshot cleanup preserves replacement inodes, changed terminals, links and fresh stages.
- Explicit clear checks both roots before mutation and preserves pins across projects.
- Snapshot protection distinguishes a missing directory from an inaccessible ancestor.

## Locality

Cache owns configuration, trust, codec, layout and storage lifecycle. Named
contracts serve its external consumers; delivery and DI retain their adapters.
