# Stage 07 — Snapshot and query CLI

## Purpose

Agents that want to explore the architecture export a large JSON graph and write ad-hoc
scripts over it. Those scripts are buggy and need knowledge of Qualimetrix internals.

The export also drops what they need:
- edge sites;
- whether a node is declared in the analysed code, external, or unresolved;
- the analysed scope.

The snapshot persists the evidence a run already holds. Query commands answer bounded
questions from it, so rules, queries and exports describe the same facts.

## Decisions

1. **A snapshot is immutable and identified by id.**
   - Format of the id: `<UTC yyyy-mm-ddThh-mmZ>-<short hash of scope+roster+config>`.
     The date orients readers. It does not prove freshness.
   - A snapshot never changes after it is written. `snapshot:diff <a> <b>` and pinned
     snapshots therefore always mean the same thing.
   - Query commands work on **current** by default: the latest snapshot of the same
     scope, if fresh.
     - If it is stale, a new snapshot is written and used. Unless `--no-refresh` is
       given: then refuse with exit 3 and list the changed files (bounded).
     - `--snapshot=<id>` queries a fixed snapshot without a freshness check, and the
       status line says so.
2. **Scope is part of identity; only full-scope runs write.**
   - The scope key is: analysed roots, exclusions, autoload-dev flag and the resolved
     config fingerprint.
   - `check` writes a snapshot only for a run over the configured full scope.
     `check src/Foo`, Git-scope runs, the hook and `--no-snapshot` write nothing.
     So `current` is never replaced by a narrower run.
   - `snapshot:create [paths]` writes for any scope, under that scope's key. Queries
     select the snapshot by the scope of their own arguments; with none, the configured
     scope.
3. **Persisted evidence; owners serialise their parts; no dependency cycle.**
   - Each owner provides a codec for its part behind its own contract:

| Part                                                                                                                                                             | Owner                               |
| ---------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------- |
| File roster (path, size, mtime, SHA-256), discovery scope, exclusions, failures                                                                                  | `Analysis\Run`                      |
| Declarations (FQN, kind, file, line), dependency records (source, target, kind, shape, site, attribute site), node status `declared` / `external` / `unresolved` | `Analysis\Evidence\DependencyModel` |
| Per-view assignment, match reasons, `exposes` surface                                                                                                            | `Analysis\Policy\Architecture`      |
| Config fingerprint                                                                                                                                               | `Analysis\Configuration`            |

   - The new leaf `src/Analysis/Snapshot/` owns:
     - the envelope (QMX version, schema version, extractor semantics version, scope
       key);
     - lifecycle and freshness;
     - rehydration into the owners' read contracts (`DependencyGraphInterface`, the
       view assignment reader). Queries run on the interfaces the rules use.
   - Snapshot depends on owner contracts. `Analysis\Run` never imports Snapshot.
   - Assignment is always present. If the run did not prepare the architecture policy
     (no architecture producer enabled), the write step resolves view membership from
     the run's declarations before writing. Membership is cheap; the edge judgement is
     skipped. A snapshot never stores an empty assignment as if it were the answer.
   - The write is composed in Infrastructure after the run returns: the `check` command
     and `snapshot:create`, in `src/Infrastructure/Console/Snapshot/`. This avoids a
     Run ⇄ Snapshot cycle, which the project's exact-allow config would refuse.
   - Files are written with Core's file-target lifecycle (`FileReplacement`).
   - Decoding treats the file as untrusted input (ADR 0120). A malformed or foreign
     snapshot is a miss and is rebuilt; it is never an error at query time.
4. **Freshness inputs.**
   - The roster:
     - `stat` size and mtime of every file, measured at 26 ms on a corpus application;
     - discovery, to find new and deleted files;
     - a SHA-256 of only the files whose stat differs, so a content-identical touch
       stays fresh.
   - Inputs outside the roster that change results:
     - `composer.json`;
     - `composer.lock`;
     - `vendor/composer/installed.json`, because assignment reads installed supertypes
       through `DeclaredSupertypeReader`.

     The config fingerprint is not a freshness input: it is part of the scope key, so a
     changed config selects a different snapshot (decision 2).

     A change in any of them makes the snapshot stale.
   - Blind spot: a file replaced with equal size and mtime. `--verify` hashes every
     file, measured at 260 ms on the same application.
   - Every answer starts with a status line: id, age, then `fresh`, or
     `refreshed: N files changed`, or `fixed snapshot`.
5. **Storage and retention.**
   - Snapshots live in the cache directory under a per-project key: the hash of the
     project root's real path.
   - `snapshot:create --pin=<name>` keeps one beyond the 30-day sweep and beyond
     `--clear-cache`. This needs `Infrastructure/Cache/CacheSweep` and
     `CacheDirectoryContents` changes.
   - `snapshot:prune` keeps the last 5 unpinned snapshots per scope key.
   - Format: versioned JSON Lines or one compact JSON document. The executor measures
     size and load time on the largest corpus application and picks.
   - Another schema version → rebuilt, never migrated.
6. **Command family: three-segment names; `CLI_CONVENTIONS.md` rewritten** to allow
   `noun:part:verb`.
   - Lifecycle:
     - `snapshot:create`, `snapshot:list`, `snapshot:prune`;
     - `snapshot:show [id]`: scope, completeness, counts, views;
     - `snapshot:diff <a> <b>`: added and removed dependencies; membership changes per
       view; changes of declared policy and of `exposes` surfaces between the two
       config fingerprints;
     - `snapshot:export [id] --format=json|dot`: replaces `graph:export`.
   - Graph questions:
     - `snapshot:graph:deps <X>` and `snapshot:graph:dependents <X>`, with `--depth`,
       `--kind` and `--group-by=view:<v>|namespace:<n>`;
     - `snapshot:graph:path <A> <B>`: shortest path, `--max-paths=k`, a site per step;
     - `snapshot:graph:edges --from --to (--view | --group-by=namespace:<n>)`;
     - `snapshot:graph:cycles --level=class|view:<v>|namespace:<n>`, using the Core
       primitive of stage 05.
   - View questions:
     - `snapshot:views:assignment [--view] [<X>]`;
     - `snapshot:views:explain <X> --view=<v>`: every criterion that matched or failed.
       Replaces `debug:layer-assignment`.
   - Every command:
     - accepts `--format=text|json`;
     - bounds its output with `--limit` (default 50) and an explicit truncation line;
     - sorts stably;
     - refuses unknown class or group names with exit 3 and the closest declared names.
   - `graph:export` and `debug:layer-assignment` are removed. CHANGELOG `Breaking`,
     naming the replacements.
7. **Namespace groupings are queries only** (overview decision 2).
8. **The exported JSON is the snapshot's own schema.**
   - Nodes carry `status` (`declared` / `external` / `unresolved`), `kind`, `file` and
     `line`.
   - Edges carry `sites[{file, line, kind}]` and `shape`.
   - The top level carries `scope`, `complete` and `failures`.

## Contracts (signatures only)

- `Snapshot\SnapshotStoreInterface`:
  - `write(SnapshotEnvelope): SnapshotId`;
  - `latest(ScopeKey): ?SnapshotId`;
  - `load(SnapshotId): Snapshot`;
  - `list(ProjectKey): list<SnapshotSummary>`;
  - `pin(SnapshotId, string)`;
  - `prune(ScopeKey, int $keep)`.
- `Snapshot\Freshness::judge(Snapshot, FileSystemView, bool $verify): FreshnessVerdict`.
- Owner part codecs in each owner's leaf: `encode(...)` / `decode(...)`.
- Query services reuse the owners' contracts: `DependencyModel` traversal for deps,
  dependents and path; the Core SCC for cycles; Architecture's view reader for
  assignment and explain.

## Registration surface

- The command renames touch 83 files (enumeration-cli-docs-surface.md §1), among them:
  - `ProductCommandLoader::NAMES`;
  - the four diagnostics whose recommendations name `debug:layer-assignment`;
  - finding-gate surface keys and `finding-gate/normalization.tsv`;
  - the llms index (`LlmsIndexRegisteredSurfaceTest`);
  - help pointers (`HelpDocumentationPointerTest`);
  - `CommandLineSpellingDoorTest`, `JsonDocumentMetaParityTest`;
  - website EN+RU.
- Check whether `CommandRegistrationTest` assumes one colon.
- New production classes go through the manifest and generated artifacts. The new
  owner `Analysis\Snapshot` is registered end to end in the first package.

## Cases

- A query on a fresh snapshot: `fresh`, no rebuild.
- A file is edited: a new snapshot is written; the old id is still loadable and
  unchanged.
- A file is touched without a content change: fresh after hashing that one file.
- A file is added or deleted, or `composer.lock` / `installed.json` changes:
  refreshed.
- Config changes: a different scope key, so a new snapshot.
- `check src/Foo` followed by a query without paths: the query uses the full-scope
  snapshot, untouched by the narrower run.
- `--no-refresh` on a stale snapshot: exit 3.
- `--snapshot=<id>` on an old snapshot: answered from it, status `fixed snapshot`.
- An unknown class: exit 3 with suggestions.
- A snapshot from another QMX version, or a corrupted file: rebuilt with a note.
- An incomplete run (parse failure): the snapshot records `complete: false` and its
  failures. Queries warn; `snapshot:export` refuses with exit 4.
- Control case C4:
  - `snapshot:graph:dependents FilterExpressionReader` returns both controllers, with
    sites;
  - `FilterToken` returns the reader only.

## Test plan

- Unit:
  - codec round trip per owner part;
  - untrusted decoding;
  - freshness truth table (stat, content, add, delete, composer inputs, config);
  - scope key;
  - id format;
  - retention and pinning.
- Integration: every command on the Architecture fixtures, in text and JSON; bounded
  output; immutability of written snapshots.
- Functional console tests for exit codes.
- Corpus:
  - snapshot size;
  - write time added to `check`;
  - load time;
  - query latency on the largest corpus application.

  Targets: the write adds no more than 10% to `check`, and a fresh query takes no more
  than 1 s. Revise them with evidence if the corpus disagrees.

## Definition of done

- Decisions 1–8 land; the old commands are removed; the conventions doc is rewritten.
- Docs:
  - a "Snapshots and queries" usage page, EN+RU;
  - guide recipes switched to snapshot queries;
  - the llms index.
- ADR "Analysis snapshots": immutability and scope, the owner-serialised parts, the
  write placement, the freshness inputs and the blind spot.
- CHANGELOG `Breaking` (commands, export schema) and `Changed`.
- `composer check` and the gate are green.

## Packages

| Package                                    | Files                                                                                                                                                                                  | Depends on |
| ------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| 07-A Snapshot leaf + owner registration    | `src/Analysis/Snapshot/**`, manifest and generated artifacts, README, tests                                                                                                            | 03, 06     |
| 07-B owner part codecs                     | `src/Analysis/Run/Snapshot*`, `src/Analysis/Evidence/DependencyModel/Snapshot*`, `src/Analysis/Policy/Architecture/Snapshot*` (one subfolder per owner), tests                         | 07-A       |
| 07-C write and create                      | `src/Infrastructure/Console/Snapshot/SnapshotCreate*`, the `check` command's write step and `--no-snapshot`, `src/Infrastructure/Cache/{CacheSweep,CacheDirectoryContents}.php`, tests | 07-B       |
| 07-D query commands                        | `src/Infrastructure/Console/Snapshot/**` (the other commands), query services in owners' leaves, tests                                                                                 | 07-C       |
| 07-E removal and renames                   | the 83-file surface for `graph:export` and `debug:layer-assignment`, `docs/internal/CLI_CONVENTIONS.md`, governance pins, finding-gate                                                 | 07-D       |
| 07-F docs, ADR, CHANGELOG, control case C4 | `website/docs/**`, `docs/adr/**`, stage 01 expectations                                                                                                                                | 07-E       |
