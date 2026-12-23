# Snapshots

Save a dependency analysis before a refactoring. Keep the ID printed by
`snapshot:create` to inspect that exact result later.

```bash
vendor/bin/qmx snapshot:create src/ --pin=before
vendor/bin/qmx snapshot:show <id> --format=json
vendor/bin/qmx snapshot:show --no-refresh
vendor/bin/qmx snapshot:list --limit=10
vendor/bin/qmx snapshot:prune
```

With no paths, `snapshot:create` uses the project's configured scope. Each
successful creation gets a different ID, even within the same minute. A pin
is a label on that publication. Use the complete ID for lookup.

`check` saves a snapshot when you run it over the configured scope without
positional paths, a Git report or a baseline. Use `--no-snapshot` to opt
out. Snapshot write errors leave the analysis verdict intact. Automatic
publication keeps the latest five automatic snapshots per scope. Successful
publication also removes unpinned snapshots older than 30 days in this
project. `check --clear-cache` clears unpinned history across projects in
the selected snapshot cache.

Without an ID, `snapshot:show` checks the latest compatible snapshot of the
configured scope. A missing, damaged or stale result triggers a new analysis.
`--no-refresh` returns exit 3 instead. A changed configuration selects another
scope. The fast check compares file bindings, sizes and modification times,
then hashes changed files. A touch alone keeps a snapshot fresh. An edit
that preserves size and modification time can go unnoticed; use `--verify`
to hash every parser input. Both modes repeat discovery and check Composer
inputs. Files may still change during the check.
If QMX cannot establish complete evidence, for example when Composer root
discovery stops early, a new result may answer this invocation only. A fixed
ID remains readable.

`snapshot:list` shows the newest publications first. `snapshot:prune` keeps
all pins and the latest five unpinned publications per scope across builds.
Both inspect the publication metadata only. A listed file can still fail
full validation. Entries with unverifiable metadata are skipped.

`snapshot:show` reports the scope fingerprint, completeness, file, declaration
and dependency counts, view names and failures. Repeated dependency sites
count separately. Both commands accept `--format=text|json` and `--limit=N`
(default 50 per list). The result identifies omitted entries. Check `complete`
before relying on the counts: a parse failure can produce an incomplete snapshot.

Run both commands from the same project root. Fixed reads need no PHP inputs,
project YAML or installed project dependencies. They do not check freshness.
An unknown ID, incompatible build or damaged snapshot produces an error
instead of switching to a different analysis.
Use the same QMX and PHP parser builds, PHP and PCRE versions and
`short_open_tag` setting. Even a PHP patch update can make a pinned
snapshot incompatible. A pin protects against cleanup only.

Snapshots use the user cache directory or an explicit `--cache-dir` outside
the checkout. Pass the same override on both commands. YAML `cache.dir` and
`--no-cache` apply to AST caching. Keep the directory private: the file
contains local paths and evidence about the installed dependencies.
Publication requires a filesystem supporting hard links. A failed write
can leave a temporary file; it never replaces an earlier snapshot.
