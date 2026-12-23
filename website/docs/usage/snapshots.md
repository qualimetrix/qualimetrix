# Snapshots

Save a dependency analysis before a refactoring. Keep the ID printed by
`snapshot:create` to inspect that exact result later.

```bash
vendor/bin/qmx snapshot:create src/ --pin=before
vendor/bin/qmx snapshot:show <id> --format=json
```

With no paths, `snapshot:create` uses the project's configured scope. Each
successful creation gets a different ID, even within the same minute. A pin
is a label on that publication. Use the complete ID for lookup.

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
