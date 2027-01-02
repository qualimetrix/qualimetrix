# CLI Options
<!-- man: guide cli-options -->

Use `check` to analyse code. Other commands manage baselines and Git hooks, query snapshots and visualise the dependency graph.

## check command
<!-- man: command check -->

```bash
bin/qmx check [options] [--] [<paths>...]
```

`bin/qmx check --help` lists every option. They are described by subject: [files](#file-options), [presets](#preset-options), [output](#output-options), [cache](#cache-options), [baseline](#baseline-options), [suppression](#suppression-options), [Git scope](#git-scope-options), [execution](#execution-options), [profiling](#profiling-options), [rules](#rule-options).

### Paths argument

Specify one or more directories or files to analyze:

```bash
# Analyze specific directories
bin/qmx check src/ lib/

# Analyze a single file
bin/qmx check src/Service/UserService.php
```

A missing resolved path or an explicitly named existing regular file whose
extension is not `.php` is refused with exit code 3 before discovery. This
applies to CLI, YAML and preset paths in `check`, `directives`, `snapshot:create`,
live snapshot queries and all four measuring baseline commands. Directories
are discovered normally; an empty PHP tree remains a separate analysis refusal.

A path you name that is itself a `vendor`, `node_modules` or `.git` directory (`bin/qmx check lib/vendor`) stops the run with a configuration error: Qualimetrix never walks into one, so the run would analyse nothing. Name a file or a directory inside it instead (`bin/qmx check vendor/acme/`); a `vendor` directory inside a path you name is still skipped.

Authored `exclude:` and `--exclude` apply to named files and directories from
CLI, YAML and presets. `exact:` removes only the named entry; `subtree:` reaches
its descendants. A matching written root is measured as excluded, not refused
as input. When `analyzed=0`, `failed=0` and `excluded + generatedExcluded > 0`,
the result is intentionally empty: `check` and `directives` return 0,
`snapshot:export --format=dot` writes an empty graph, and `baseline:generate` writes an empty
baseline. Its explanation remains on stderr and in formats with a diagnostic
place. Incompleteness takes priority with exit 4: diagnostic output is retained,
but no baseline mutation or authoritative graph is published. Truly undiscovered
empty input retains each command's existing outcome.

`.` and canonically equivalent root spellings are valid. A directory or named
alias must canonically target the captured root or a descendant; an external
alias spelling targeting an internal directory is valid, the reverse refuses
with exit 3. For files, the canonical parent is checked and the final name stays
literal, including a named link to an outside file. `--working-dir` chooses the
invocation root; publication has no outside-root fallback.

If you omit paths, Qualimetrix auto-detects them from every path the `autoload` section of your `composer.json` declares — `psr-4` and `psr-0` roots, `classmap` entries (a `*` wildcard expanded to the directories it matches) and `files` entries alike. These are the same paths a run is judged against when Qualimetrix asks whether it covered the whole project, final scope also measures missing PHP, authored/generated removal and universe certainty. An entry that is, or lies inside, a `vendor`, `node_modules` or `.git` directory — which Qualimetrix never walks into — is left out of both and named in a warning instead: third-party code is not analysed as your project's. A declared path that does not exist on disk stops the run with a configuration error. `autoload-dev` is not included: test code is analysed only when you name its path (`bin/qmx check src/ tests/`, or `paths:` in `qmx.yaml`), or when you count it as part of the project with [`--include-autoload-dev`](#--include-autoload-dev).

---

## File options

### `--config`, `-c`

Path to a YAML configuration file:

```bash
bin/qmx check src/ --config=qmx.yaml
```

An empty value is not an omitted option. `--config=` — typically `--config=$QMX_CONFIG` with
the variable unset — is refused with exit code 3 instead of falling back to the `qmx.yaml` in
the working directory. The same holds for `--baseline=`, `--output=`, `--report=` and
`--preset=` (including an empty name in a list such as `--preset=strict,`): leave the option
out to get its default.

Warnings about a configuration a command accepted — `only_rules: []` lifting a
preset's filter, for example — are written to stderr as `Warning:` lines by every
command that reads the configuration, and `check --format=json` also carries them
under `configurationDiagnostics`. See
[Configuration warnings](../getting-started/configuration.md#configuration-warnings).

### `--exclude`

Exclude directories from analysis with an explicit path selector. Can be repeated:

```bash
bin/qmx check src/ --exclude=subtree:src/Generated --exclude=exact:src/Legacy
```

Binding is reported through
[`discovery.unmatched-exclude`](../rules/discovery.md). PHP-path completeness
and universe certainty permit judging unsettled selectors; authored/generated
removal alone does not close that question. A bound selector remains `Removed`
on a narrow run. A possible hidden subtree from the same source gives a qualified
warning; one from another source gives a named unjudged value and a request to
rerun without that exclusion. A removed written root is measured, not refused.
See [Paths argument](#paths-argument).

### `--include-generated`

By default, Qualimetrix automatically skips files that contain a `@generated` annotation in the first 2 KB. This flag overrides that behavior and includes generated files in the analysis:

```bash
bin/qmx check src/ --include-generated
```

Can also be set in `qmx.yaml`:

```yaml
include_generated: true
```

### `--include-autoload-dev`

Counts the code `composer.json` declares under `autoload-dev` as part of the project. Both halves of a run follow it together:

- a run with no paths analyses every path `autoload-dev` declares, in any autoload form, beside the `autoload` ones;
- a run is judged against `autoload-dev` too when Qualimetrix asks whether it covered the whole project — so `bin/qmx check src/ --include-autoload-dev` warns that `tests/` was not analysed, and the channels that only speak on a whole-project run stay silent.

Paths you name yourself are not widened. Off by default:

```bash
bin/qmx check --include-autoload-dev
```

Can also be set in `qmx.yaml`:

```yaml
include_autoload_dev: true
```

### `--suppress-path`

Suppress violations for files selected by `exact:`, `subtree:`, or `regex:`. CLI values split on the first colon; regex fragments are delimiterless and automatically full-anchored. The files are still analyzed, and the option can be repeated:

```bash
bin/qmx check src/ --suppress-path='subtree:src/Entity' --suppress-path='regex:src/DTO/.*\.php'
```

Merged with `suppress_paths` from `qmx.yaml` — both sources are combined.

!!! warning "Declared project-scoped channels remain visible"
    `architecture.circular-dependency` summaries and project-scoped diagnostics remain exempt.
    The option applies to the source of `architecture.cycle-edge`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` and `architecture.group-cycle` — see [Suppress Paths](../getting-started/configuration.md#suppress-paths)
    for why and for the alternatives.

### `--suppress-namespace`

Suppress violations for classes selected by an explicit namespace selector. `subtree:` follows namespace boundaries; `regex:` is a full-subject PCRE fragment. The classes are still analyzed, and the option can be repeated:

```bash
bin/qmx check src/ --suppress-namespace='subtree:App\Entity' --suppress-namespace='regex:App\\DTO(?:\\[^\\]+)*'
```

Merged with `suppress_namespaces` from `qmx.yaml` — both sources are combined.

!!! warning "Declared project-scoped channels remain visible"
    `architecture.circular-dependency` summaries and project-scoped diagnostics remain exempt.
    The option applies to the source of `architecture.cycle-edge`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` and `architecture.group-cycle` — see [Suppress Namespaces](../getting-started/configuration.md#suppress-namespaces)
    for why and for the alternatives.

---

## Preset options

### `--preset`

Apply a named preset or a custom YAML file. Can be repeated or comma-separated:

```bash
# Built-in presets
bin/qmx check src/ --preset=strict
bin/qmx check src/ --preset=legacy

# Combine presets (merged left-to-right)
bin/qmx check src/ --preset=strict,ci
bin/qmx check src/ --preset=strict --preset=ci

# Custom preset file
bin/qmx check src/ --preset=./my-preset.yaml
```

Available built-in presets: `strict`, `legacy`, `ci`.

Presets are applied after `composer.json` auto-detection but before `qmx.yaml`, so your config file always takes precedence. See [Configuration > Presets](../getting-started/configuration.md#presets) for details.

A built-in preset can also be imported from the configuration file — `imports: [strict]` — which applies it to every run that reads the file, including the pre-commit hook and the GitHub Action, neither of which passes `--preset`. An imported preset sits in the configuration-file band, above `--preset` presets. See [Configuration > Built-in presets](../getting-started/configuration.md#built-in-presets).

---

## Output options

### `--format`, `-f`

Choose the output format. Default: `summary`.

```bash
bin/qmx check src/ --format=json
bin/qmx check src/ --format=sarif
```

Available formats: `summary`, `text`, `json`, `metrics`, `checkstyle`, `sarif`, `gitlab`, `github`, `health`, `html`, `suppressed`.

See [Output Formats](output-formats.md) for details on each format.

### `--output`, `-o`

Write the report to a file instead of stdout:

```bash
bin/qmx check src/ --format=html --output=report.html
```

A named regular destination is prepared after configuration, scope, selector and
baseline-input refusals, before analysis. A private sibling holds the result; a
new final name remains absent and existing bytes stay unchanged until complete
write, flush and identity checks permit atomic publication. Replacement preserves
permissions and changes the final inode; other hard links keep their old bytes.
The parent must already exist and permit creation and replacement, even when
the final file exists and is writable. Move the destination or make its parent
writable/searchable before running qmx.

SIGINT/SIGTERM before publication discard the run's own sibling and return
128 + signal when pcntl and exclusive signal ownership are available. This
includes interruption during worker startup (130 for SIGINT, 143 for SIGTERM).
Otherwise ordinary atomic publication proceeds without replacing foreign handlers, and
interruption may leave the private sibling. Replacing handlers during a guarded
operation is unsupported. SIGKILL, failed cleanup and already published targets
are also outside that cleanup guarantee. A profile already published before a later report failure is not rolled back.

A symbolic link is followed only when another user cannot place that directory
entry; accepted links remain intact and write their resolved referents. This
also applies to a dangling link into an existing parent. A placeable link
refuses on both ordinary and thread-safe PHP. Writable exposure elsewhere in
the path is reported on stderr before analysis. Component swaps, ACLs,
hard-link provenance and non-local filesystems retain their platform limits.

An owned link in a 0775 directory is accepted when the directory group is
proved to be the effective user's private primary group: no other primary or
supplementary member. The native check supports complete per-source `files`
and `systemd` NSS enumeration. Unknown sources, explicit `initgroups`, failed
enumeration or unsupported platforms keep the conservative refusal.

`/dev/stdout`, `/dev/stderr`, `/dev/fd/N`, `/proc/self/fd/N`,
`/proc/thread-self/fd/N`, `php://stdout`, `php://stderr` and `php://fd/N`
address an existing process stream; `/proc` spellings require procfs.
`file:///absolute/path` addresses a file.
Other URI schemes refuse. A named pipe opens only after input refusals and
needs its reader; `/dev/null` remains supported.

Descriptor existence is checked before analysis. Linux fdinfo also permits an
early refusal of a descriptor opened only for reading. On macOS PHP does not
expose that original access flag, so an unknown mode is left to the actual write
and its environment refusal. Descriptor and stream writes use blocking mode.

Report, profile and log targets are judged together. Two targets for one
ordinary inode, or one absent name, refuse before analysis, as does a target
naming the baseline input. A target that is a file the run reads refuses
before analysis too:

- a configuration file — the auto-discovered `qmx.yaml`/`qmx.yml` (or
  `qmx.dist.yaml`/`qmx.dist.yml`) or the `--config` file, each file it imports, each preset file;
- the working directory's `composer.json`, whether or not it declares autoload
  paths;
- a PHP file the run selects, analysed or excluded as generated.

Files are compared by identity, so another spelling, a symbolic link or a hard
link of one refuses alike. A new file among the analysed sources, such as
`--output=src/report.json`, is written. Live `snapshot:export` (without an ID) and the
baseline file written by `baseline:generate`, `baseline:update` and
`baseline:cleanup` follow the same rule. When the `check` or live `snapshot:export`
report goes to standard output and the shell opened standard output on such a
file (`>>`, `1<>`), the run refuses too, before any other target, on stderr
only; with `>` the shell has already emptied the file before qmx starts. A
refusal raised earlier, while options and configuration are still being read,
is written to standard output in the requested format as usual. Selecting the sources costs one
extra walk of the analysed paths, without reading any file, and only when a
target or redirected standard output is an existing regular file.

Both export modes protect snapshot storage. With a fixed ID, `snapshot:export`
skips project discovery and does not check `--output` or redirected stdout
against current sources, configuration, Composer inputs or the stored source
list. Choose a separate file: the export can overwrite a project file.

Commands resolving configuration protect identified inputs from redirected
error messages even if parsing fails. `check` and live `snapshot:export`
also refuse named writes to a skipped dist file or its imports when read
for diagnostics. Keep these files separate from all output destinations.

During snapshot capture and live freshness checks, QMX protects additional
existing Composer inputs such as `composer.lock` as it identifies them.
This cannot undo earlier writes. Outside those operations, do not rely on
checks for additional Composer inputs. Successful baseline output does not check stdout. A
shell-inherited `2>&1` is not a second authored destination. Character devices such as a terminal or
`/dev/null` may coincide. Missing parents, directories, inaccessible paths,
closed descriptors and write failures exit 3; the reason distinguishes
configuration input from an environment failure. A report write failure with
unwritable stdout sends its refusal to stderr.

### `--group-by`

Group violations in the output. Default depends on the formatter.

```bash
bin/qmx check src/ --format=text --detail=all --group-by=rule
```

Available values: `none`, `file`, `rule`, `severity`, `class`, `namespace`.

### `--format-opt`

Pass formatter-specific options as key=value pairs. Can be repeated:

```bash
bin/qmx check src/ --format-opt=key=value
```

A key no formatter reads is refused with exit 3. A key some other formatter
reads stays accepted, so a script that sweeps one option set across formats
still works. Each key may be written once: `--format-opt=violations=2
--format-opt=violations=1` is refused with exit 3 rather than the later value
winning, and every pair is checked as written, so an unparsable value is
refused even when another pair or `--all` would have replaced it. Two keys
that set one value are refused the same way: `violations` beside `limit`, or
`limit` beside `--all` (which writes `violations=all`).

**JSON format options:**

| Option                   | Default | Description                                                                                                              |
| ------------------------ | ------- | ------------------------------------------------------------------------------------------------------------------------ |
| `violations=N\|all`      | all     | Max violations in output (0=none)                                                                                        |
| `limit=N\|all`           | all     | The same value as `violations`, except that `0` means no limit; write one of the two                                     |
| `top=N`                  | 10      | Number of worst offenders to include                                                                                     |
| `rank-by=score\|density` | score   | Order worst-offender lists by ascending health score (default) or descending [violation density](output-formats.md#json) |

```bash
bin/qmx check src/ --format=json --format-opt=limit=100
bin/qmx check src/ --format=json --format-opt=violations=all
bin/qmx check src/ --format=json --format-opt=rank-by=density
```

**Summary format options:**

| Option                   | Default | Description                                                                                    |
| ------------------------ | ------- | ---------------------------------------------------------------------------------------------- |
| `top=N`                  | 3       | Number of worst offenders to include                                                           |
| `rank-by=score\|density` | score   | Order worst-offender lists by ascending health score (default) or descending violation density |

```bash
bin/qmx check src/ --format-opt=rank-by=density
```


Offender selection uses the complete captured population before ranking and `top`. Namespace selectors form a union. JSON/summary `--class` requires a unique exact declaration for its separate class health heading; duplicate logical names refuse with exit 3 and list their exact declarations. Use `--namespace` to retain all their exact offender records. `rank-by=count` is refused with exit 3; use `score` or `density`. Summary shows the true remaining count and advises `--format-opt=top=<total>`.

!!! note "Two unrelated options named `top`"
    `--format-opt=top=N` (JSON and summary formats) caps the worst-namespace/worst-class
    offender lists. The global [`--top`](#--top) flag is a different knob: it caps the
    separate "Top issues by impact" list. The two can be set independently.

**Health format options:**

| Option           | Default | Description                                              |
| ---------------- | ------- | -------------------------------------------------------- |
| `contributors=N` | 3       | Number of worst contributors listed per health dimension |

**HTML format options:**

| Option              | Default       | Description                                         |
| ------------------- | ------------- | --------------------------------------------------- |
| `project-name=NAME` | auto-detected | Overrides the project name shown in the HTML report |

```bash
bin/qmx check src/ --format=html --format-opt=project-name="My Project" -o report.html
```

### `--strict-policy` { #strict-policy }

```bash
bin/qmx check --working-dir=. --config=qmx.yaml --strict-policy --format=json
```

Require evidence for every obligation declared by the project and its imports.
Pin the working directory and config in CI and review changes to both the policy
and the job. Run the CLI directly: the bundled GitHub Action does not forward
this flag. `--preset=strict` changes rule settings; `--report-strict` narrows a
Git report. Neither proves coverage.

- **3**: no obligations (`required: 0`), a project filter disables a required
  check, or the invocation supplies paths, Git scope, drill-down, presets,
  rule settings or selection, exclusions, inclusion or suppression switches.
  Enable this flag only after adopting project controls.
- **4**: execution is incomplete or a required answer is unavailable. Known
  breaches remain visible. Ordinary checks report gaps and apply normal finding
  policy when execution completed.
  For Ce and CBO, excluded or skipped generated PHP files can leave measurements
  unverified even when every selector matched. Check the `policy` reasons and
  `projectScope` in JSON. Include the missing sources in the project configuration.
- **2**: a proven validator breach on a complete check, even with
  `--fail-on=none`, suppressions or a baseline. Otherwise normal finding and
  baseline rules apply. Output, workers, cache, profiling and snapshots retain
  their usual restrictions.

With controls configured, text and JSON (`policy`) show sources and counts:
`required`, `evaluated`, `skipped`, `unjudged`. Inspect `obligations` for reasons
and breach references even if the violations list is capped. Local controls do
not count towards the project total. A scoped ordinary report cannot certify it.

Each [required root](../rules/architecture/coverage.md#required-roots) in
each view adds one project obligation. Disabling `architecture.required-root`
or its producer `architecture.layer-declaration` conflicts with that obligation
(3). Disabling the ordinary `architecture.stale-root-exception` warning alone
does not. A local replacement cannot fulfil the original project obligation.
Unresolved roots take precedence (4) over proven placement errors (2).

Each project [direction](../rules/architecture/dependencies.md#direction-use)
in `require_use.directions` adds a separate obligation in its view, including
reserved directions. Disabling `architecture.direction-use` or displacing the
project selection locally leaves a skipped requirement (3). An `unknown`
answer gives 4 even alongside a stale reserve error. Check the configured
paths for missing Composer development sources.

### `--fail-on` { #fail-on }

Set the minimum severity that causes a non-zero exit code. Default: `error`.

```bash
# Default behavior: only errors cause non-zero exit code
bin/qmx check src/

# Also fail on warnings
bin/qmx check src/ --fail-on=warning

# Never fail on violations
bin/qmx check src/ --fail-on=none
```

By default, warnings are shown in the output but do not cause CI failure. Use `--fail-on=warning` to also fail on warnings.

The option takes one word and replaces the whole `fail_on` policy of the
configuration, including a [map of rules and groups](../getting-started/configuration.md#fail-on-map).
A CI job that passes `--fail-on=error` therefore switches such a map off.

Can also be set in `qmx.yaml`:

```yaml
fail_on: warning   # also fail on warnings
```

### `--exclude-health`

Exclude specific health dimensions from scoring. The excluded dimensions are not shown in the health summary and do not contribute to the overall score. Can be repeated:

```bash
# Exclude typing from health scoring
bin/qmx check src/ --exclude-health=typing

# Exclude multiple dimensions
bin/qmx check src/ --exclude-health=typing --exclude-health=maintainability
```

Available dimensions: `complexity`, `cohesion`, `coupling`, `typing`, `maintainability`.

Can also be set in `qmx.yaml`:

```yaml
exclude_health:
  - typing
```

### `--detail`

`--detail` appends a finding list to `summary` and switches `text` from compact lines to a detailed list. `--namespace` and `--class` enable detail automatically. The default cap is 200; `--detail=N` selects the worst N before grouping; `--detail=all` or `--detail=0` removes the cap. By default, ordinary findings appear by file, followed by class-cycle sites and allowed group cycles by component. Explicit `--group-by`, including `none`, overrides that layout. For JSON, `--detail` sets the finding limit unless `--format-opt=violations` or `--format-opt=limit` specifies it.

```bash
# Default limit (200 violations)
bin/qmx check src/ --detail

# Show all violations (no limit)
bin/qmx check src/ --detail=all

# Custom limit
bin/qmx check src/ --detail=50
```

Auto-enabled when `--namespace` or `--class` is used.

### `--top`

Number of top-impact issues to show. Default: `10`; `0` disables the section.

```bash
# Default: top 10
bin/qmx check src/

# Show the top 25
bin/qmx check src/ --top=25

# Disable the section
bin/qmx check src/ --top=0
```

Controls the "Top issues by impact" section of the `summary` format and the
`topIssues` key of `--format=json` — a list of findings ranked by impact
(combining ClassRank, severity and remediation time), separate from the
worst-namespace and worst-class offender lists. No other format renders it.

This is a different knob from `--format-opt=top=N`, which caps the worst-offender
lists instead — see the [format options tables](#--format-opt) above.

### `--all`

Show all violations without truncation. This removes the same list limits as `--format-opt=violations=all --detail=all`.
For architecture checks in `summary` and `text`, use `--all` to keep the option of skipping numeric metrics.
Explicitly passing the JSON option `--format-opt=violations=all` to either format triggers full measurement, even alongside `--all`.

```bash
# Show all violations in JSON format
bin/qmx check src/ --format=json --all

# Show all violations in summary format
bin/qmx check src/ --all
```

Cannot be combined with `--format-opt=violations=N` (numeric limit) or with `--detail`/`--detail=N` (a capped list; `--detail` alone is a cap of 200) — each is refused with exit 3 before the analysis, rather than one of the two silently winning. Combining `--all` with `--format-opt=violations=all`, `--detail=all` or `--detail=0` is allowed.

### `--namespace`

Filter output with an explicit namespace selector. Use `exact:` for one namespace, `subtree:` for it and its boundary-separated descendants, or `regex:` for a delimiterless PCRE fragment. Bare and empty values are refused; regex always covers the full namespace.

```bash
bin/qmx check src/ --namespace='subtree:App\Service'
bin/qmx check src/ --namespace='regex:App\\(?:Billing|Sales)\\Order'
```

Filters violations and worst offenders to the selected namespaces. Shows subtree health scores. Auto-enables `--detail`.

Project-wide findings (`architecture.coverage-gap` and the other diagnostics that judge the run as a whole) are never selected by a namespace selector: they belong to no namespace.

Named detector findings use their declaration namespace. File-subject findings
still follow the existing file-subject namespace selection behavior; a file in
a namespace is not guaranteed to appear in that namespace's drill-down solely
because of its path.

The same matching rule governs the health drill-down and the worst-offender lists this option turns on, and the `include_namespaces` option of `coupling.distance`.

A pattern that selects no analysed namespace is refused with exit 3, and the
refusal says how many namespaces the run did have. A pattern that does select
something and still reports nothing prints the ordinary empty result — that is
the half of the pair worth telling apart.

Mutually exclusive with `--class`. Refused with exit 3 before the analysis
under `--format=gitlab` or `--format=checkstyle`, including when a configuration
file selects the format: their consumers read every entry as a finding, so
neither can say the report is a [partial view](output-formats.md#summary-default).

### `--class`

Filter output to a specific class by exact FQCN match.

```bash
bin/qmx check src/ --class=App\\Service\\UserService
```

Filters violations to the specified class. Auto-enables `--detail`.

An FQCN matching no analysed class is refused with exit 3, for the same reason
`--namespace` is: an empty report otherwise reads as a clean class.

Mutually exclusive with `--namespace`. Refused under `gitlab` and `checkstyle`
as [`--namespace`](#--namespace) is.

---

## Cache options

Qualimetrix caches parsed ASTs to speed up repeated runs. The default is the platform user cache directory under `qmx`, shared across this user's projects and worktrees; old checkout `.qmx-cache` entries are not read. `XDG_CACHE_HOME` takes precedence when it is a supported POSIX absolute path; otherwise Linux/BSD use `$HOME/.cache`, macOS uses `$HOME/Library/Caches`, and the Windows branch reads `LOCALAPPDATA`. Windows drive and UNC paths are not supported by the current path grammar. An unusable default disables caching with one warning.

### `--snapshot`

Save a [snapshot](snapshots.md) from the same `check` run. This flag takes
no ID. Use the configured scope without positional paths, Git reports, hooks
or a baseline. Combining it with `--no-snapshot` exits 3. Capture needs
[SQLite](../getting-started/installation.md) and extra memory.

### `--no-snapshot`

Keep the default: `check` saves nothing. `--cache-dir` also selects snapshot
storage; YAML `cache.dir` affects only ASTs. Even without SQLite,
`--clear-cache` removes eligible unpinned snapshots across projects before analysis.

### `--no-cache`

Disable AST caching. Snapshot publication is independent:

```bash
bin/qmx check src/ --no-cache
```

### `--cache-dir`

Set a cache directory that resolves to a supported POSIX path outside the project. Relative paths are resolved from the project root; for example, `../external-cache` can be used when it resolves outside the project. The default is the user cache directory under `qmx`. When the project root is `/` (for example, a cron invocation from `/`), containment is not checked; all other location judgements still apply.

```bash
bin/qmx check src/ --cache-dir=/tmp/qmx-cache
```

When caching is enabled or `--clear-cache` uses the location, the path is judged without creating directories. `--no-cache` without clearing skips validation of an unused AST root. An explicitly configured path
inside the project, owned by another user, writable by group/others, or unable
to provide a writable, searchable directory is then refused with exit 3. A path
through a symbolic link works if no other user can replace that link. The cache
root is judged; this does not establish trust for every ancestor.
An unusable implicit default disables caching and produces one warning.
If snapshot storage cannot be inspected, qmx does not append to a nonempty
redirected file that only its owner can access: it may be a snapshot. Only the
exit code then reports the refusal; use a new file or a pipe to read the reason.
An eligible directory is created only after the remaining input checks succeed.

### `--clear-cache`

Clear the cache before running analysis:

```bash
bin/qmx check src/ --clear-cache
```

Clearing starts after input checks and target preparation. A destination or its
temporary sibling inside the physical cache root refuses before clearing or
analysis, including through a symbolic link. A cache entry that
cannot be removed produces an environment error (exit 3), naming the directory,
the remaining entry count and the reason. An incomplete clear never prints
"Cache cleared.". Clearing removes only qmx entries, but includes entries
from every project sharing this user root. AST entries not read for 30 days are
swept incrementally. Each open sweeps 16 of 256 shards; after 16 successful sweep steps, the per-format target is 2 GiB plus entries written since each shard's last sweep and one oversized newest entry per shard, rather than an immediate hard quota. Temporary publication siblings are aged out after 30 days; recent siblings survive quota eviction so active writes keep their names. Their bytes are additional to the cache-entry target. Old temporary siblings in version metadata are swept too. If unrelated contents keep a detached directory present, clearing preserves them and reports refusal instead of "Cache cleared". A later clear retries retained detached directories.

---

## Baseline options

See [Baseline](baseline.md) for the lifecycle and file format.

### `--baseline=BASELINE`

Use a baseline file to apply accepted ceilings to live findings:

```bash
bin/qmx check src/ --baseline=baseline.json
```

### `--show-stale`

Count complete comparable identities that no longer appear in the measured set:

```bash
bin/qmx check src/ --baseline=baseline.json --show-stale
```

Stale requires complete comparable absence. Stale and inert entries publish the project-level baseline.unused-entry Warning, subject to ordinary --fail-on policy. A group that still fires with fewer members is not stale. A higher threshold alone can make an entry stale.

### Baseline lifecycle commands

The commands below are the complete baseline write and inspection surface:

```text
bin/qmx baseline:generate <baseline> [<paths>...] [--mode=MODE] [--force]
bin/qmx baseline:update   <baseline> [<paths>...] [--force] [--accept-new=CHANNEL]... [--record-exclusions] [--remove-stale]
bin/qmx baseline:cleanup  <baseline> [<paths>...] [--remove=REMOVE]... [--force]
bin/qmx baseline:explain  <symbol> [<paths>...] [--baseline=BASELINE] [--channel=CHANNEL] [--format=text|json]
bin/qmx baseline:rename-channels <baseline> <map> [--format=FORMAT]
```

| Option              | Description                                                                                                                              |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `--mode=MODE`       | `baseline:generate`: `ratchet` (default) accepts up to the current level, `suppress` accepts at any level                                |
| `--force`           | `baseline:generate`: overwrite the file; `baseline:update`, `baseline:cleanup`: write although the run does not cover the recorded scope |
| `--remove=SELECTOR` | `baseline:cleanup`: the entry to remove (repeatable)                                                                                     |
| `--channel=CHANNEL` | `baseline:explain`: only this channel                                                                                                    |

The first four commands accept `--config=CONFIG`, `--preset=PRESET`, `--disable-rule=DISABLE-RULE`, `--only-rule=ONLY-RULE`, and `--rule-opt=RULE-OPT`. All four also accept `--include-generated`, `--include-autoload-dev`, `--no-cache`, `--cache-dir`, `--workers`/`-w` and `--memory-limit`. They do not accept any exclusion or suppression option. `baseline:rename-channels` accepts none of them: it runs no analysis, so there is no measured set for them to define.

- `baseline:generate` captures the current measured findings. `--mode=ratchet` is the default; `--mode=suppress` records unconditional acceptance for captured identities. Its `--force` overwrites an existing file.
- `baseline:update` tightens existing entries only; with `--remove-stale` it also removes every stale one in the same run. Its `--force` overrides the recorded-scope coverage guard.
- `baseline:cleanup` lists candidates by default and removes only repeated `--remove=REMOVE` selectors. Its `--force` also overrides the scope guard.
- `baseline:explain` shows the configured threshold, accepted baseline level, and source override for a canonical symbol; `--channel=CHANNEL` narrows the answer. For [namespace decisions](baseline.md#explain-a-boundary), use `baseline:explain ns:NAME --format=json` to see own Ce, CBO and distance even below warning. Even with empty or partial coverage, invalid subject syntax, an unknown channel or a baseline load error returns 3. Use canonical project-relative paths; a literal `%20` in a file name is written `%2520`. An exact inert row remains addressable by its stored key.
- `baseline:rename-channels` rewrites the `channel` field of the entries a declared tab-separated map names, and nothing else, without analysing anything. Content, grammar and environment refusals follow the command refusal policy (exit 3); no partial write is installed. See [Carry a baseline onto renamed channels](baseline.md#carry-a-baseline-onto-renamed-channels) — note that carrying an entry changes its selector.

The five readers preflight present documents once before analysis/carry; closed grammar refuses early and configured semantics are loaded later. On incomplete analysis the three writers stop before classification or writing. `baseline:explain` returns partial evidence when available. All four exit 4. `--force` overrides file/scope guards only; it cannot make
a partial measured set acceptable. Existing destinations remain byte-identical,
and `baseline:generate` does not create a missing destination.

Loadable baseline versions and the migration procedure for an older file are
documented under [Replace an older baseline](baseline.md#replace-an-older-baseline).

The removed `--generate-baseline` and `--baseline-ignore-stale` options have no aliases. Use `baseline:generate`, and `baseline:cleanup --remove` or `baseline:update --remove-stale`, instead.

---

### `--accept-new=CHANNEL`, `--record-exclusions` and `--remove-stale`

These are mutually exclusive baseline:update modes. `--remove-stale` tightens as
usual and removes the entries `check` reports as stale; see
[Inspect and remove stale entries](baseline.md#stale-removal). Repeat --accept-new with
exact selected declared channels to add only new complete comparable measured
identities, preserving existing caps/modes. Wildcards, levels, undeclared,
configuration-error and audit channels refuse with exit 3 before analysis.
--record-exclusions requires exactly recorded paths even with --force, writes the
complete new exclusion definition and recaptures only affected full comparable
groups with their modes. Unavailable required proof refuses the whole write.
Ordinary update preserves scope/exclusions; equal acceptance is unchanged and
no-op preserves bytes/generated. See [Baseline](baseline.md#tighten-after-repairs).

## Suppression options

### `--show-suppressed`

Show violations that were suppressed by `@qmx-ignore` tags, and violations suppressed by a
per-rule `suppress_namespaces` / `suppress_namespace_channels` / `suppress_paths` entry in `qmx.yaml` (see
[Rules](../getting-started/configuration.md#rules)):

```bash
bin/qmx check src/ --show-suppressed
```

Independently of `--show-suppressed`, running with `-v` prints a per-rule count of how many
violations were suppressed this way. The namespace bucket includes both namespace options and
is separate from `suppress_paths`; each is broken down by rule name. Unlike `@qmx-ignore`, this suppression is otherwise silent: nothing in
the default output indicates it happened.

`--show-suppressed` renders part of this as prose on the text surface.
`--format=suppressed` reports the full composition — all eight suppression
mechanisms, not only these two — as machine-readable JSON; see
[Output Formats](output-formats.md#suppressed). Either `--show-suppressed` or
selecting `--format=suppressed` (including `format: suppressed` in
`qmx.yaml`) is enough to arm the per-rule exclusion capture; you do not need
both. The two surfaces are not otherwise equivalent — see
[suppressed](output-formats.md#suppressed) for what each one shows.

Suppression composition includes eight mechanisms, including produced-finding
`selection` removals. A producer that never ran produced nothing to remove and
is reported separately under `notRun`, not byMechanism. Threshold-audit effects,
formatter truncation and namespace/class drill-down retain their separate roles;
truncation/drill-down change presentation, not underlying finding identity.

### `--no-suppression-annotations`

Report every violation, including the ones `@qmx-ignore` tags suppress:

```bash
bin/qmx check src/ --no-suppression-annotations
```

!!! note "It does not change what a baseline measures"

    The flag affects the report only. A baseline measures the findings your
    configuration and your source annotations leave standing, so a finding an
    `@qmx-ignore` tag removes is never captured into a baseline and never
    compared against one — whether or not this flag is passed.

    The visible consequence: under this flag an annotated finding is shown at
    its **own** severity and is never promoted to an error, because no baseline
    entry covers it. A flag can narrow what a baseline measures
    (`--suppress-path`, `--suppress-namespace`); none can widen it.

---

## Git scope options

Publish findings relative to changed files while retaining declared project-scoped diagnostics, including class-cycle summaries. Class-cycle sites, layer violations, internal access, contract leaks and group cycles follow the source file in both modes. See [Git Integration](git-integration.md) for the full guide.

### `--report`

With declared views, Git reports also run selected [Git events](../getting-started/configuration.md#git-events).
`architecture.membership-change` is on by default. To request additions alone:

```bash
bin/qmx check src/ --report=git:staged --only-rule=architecture.new-declaration:class --rule-opt=architecture.new-declaration:report-new=true
```

An incomplete comparison exits 4 regardless of `--fail-on`. Both event
rules bypass the changed-file filter even with `--report-strict`.

Limit publication by Git while preserving selected analysis paths. Non-strict mode also retains relevant namespace/project findings; declared project-scoped findings remain visible:

```bash
bin/qmx check src/ --report=git:main..HEAD
bin/qmx check src/ --report=git:origin/develop..HEAD
```

### `--report-strict`

Limit file-scoped code findings to changed files without namespace/project widening. Declared project-scoped findings, including class-cycle summaries, remain visible even in strict mode. Class-cycle sites, layer violations, internal access, contract leaks and group cycles follow the source file:

```bash
bin/qmx check src/ --report=git:main..HEAD --report-strict
```

---

## Execution options

### `--workers`, `-w`

Control parallel processing. By default, full measurement uses CPU detection.
Architecture checks that skip numeric metrics run in one process unless you
set a worker count. This saves memory, but a memory fatal ends the whole run.
When memory permits, `--workers=2` requests separate worker processes.
With fewer than 100 files or during sequential fallback, processing stays in the main process without fault isolation.

```bash
# Disable parallel processing (single process)
bin/qmx check src/ --workers=1

# Disable parallel processing (sequential)
bin/qmx check src/ --workers=0

# Use exactly 4 workers
bin/qmx check src/ --workers=4
```

!!! tip
    Use `--workers=1` for debugging or single-process environments. `--workers=0` disables parallelism (sequential execution). Worker transport uses processes, not threads or forks. It requires `proc_open` and, outside Windows, `ext-posix`. On an eligible run, an explicit count above one refuses with environment exit 3 if the first worker cannot start or answer within 10 seconds; automatic selection warns and falls back to sequential processing. `NUMBER_OF_PROCESSORS` is read only on Windows and must be a positive decimal integer there.

On Unix, workers need a private socket under PHP's temporary directory.
Keep the directory path within 88 bytes on macOS and 92 bytes on Linux.
If startup reports a long socket path, shorten PHP's `sys_temp_dir`
or, when unset, `TMPDIR`. You can also use `--workers=0`.

### `--memory-limit`

Set the PHP memory limit for analysis. By default, PHP's `memory_limit` from `php.ini` is used.

The limit governs the worker processes too (see [`--workers`](#--workers--w)), where files are parsed and measured. A worker that runs out of memory fails the file it held: the run reports that file as failed, exits with code 4, and the failure names the limit the workers ran with; PHP's own "Allowed memory size … exhausted" line appears on stderr.

The main process also needs room for the collected results and the final
document. If a large `--format=metrics` report reaches the limit, try
`--workers=0` to avoid transferring results between processes.

```bash
# Set memory limit to 1GB for large projects
bin/qmx check src/ --memory-limit=1G

# Unlimited memory
bin/qmx check src/ --memory-limit=-1
```

Valid formats: `-1` (unlimited), or a positive integer with optional `K`/`M`/`G` suffix (e.g., `512M`, `2G`). `0`, a leading zero (`010M`, which PHP would read as octal), and values above `PHP_INT_MAX` bytes are refused with exit code 3. Coordinator OOM after diagnostics binding and reserve allocation exits 4 with the effective limit and its source; an earlier foreign shutdown callback can overwrite the last PHP error before this handler observes it.

Equivalent YAML: `memory_limit: 1G`

### `--log-file`

Write the run's log to a file, one JSON record per line:

```bash
bin/qmx check src/ --log-file=qmx.log
```

The file is appended to; its parent directory must already exist. Log records
produced during input checks are buffered. The target is claimed together with
the report and profile targets after input checks, then buffered records are
appended. Attachment publishes the log name: a successful run leaves an empty
file even when no record passes its minimum level. Invalid input leaves the log
file untouched.

The same link, descriptor and collision rules as `--output` apply. An unwritable
target is refused with exit code 3. If writing fails during analysis, the logger
remembers the first cause and counts lost records; the command reports an
environment error before publishing the report. A partial line can remain.
An empty or blank value, including `--log-file=$LOG` with an unset variable, is
refused with exit code 3. Leave the option out to write no file log. Only `check`
takes the option.

### `--log-level`

Set the minimum level of log lines, for the `--log-file` file and for the
console:

```bash
bin/qmx check src/ --log-file=qmx.log --log-level=debug
```

Available levels: `debug`, `info`, `warning`, `error`. A value outside them is
refused with exit 3 instead of falling back to a default.

| Written                    | Console                                               | `--log-file` |
| -------------------------- | ----------------------------------------------------- | ------------ |
| nothing                    | `warning`; `info` with `-v`; `debug` with `-vv`       | `info`       |
| a level, with `-v` or more | that level                                            | that level   |
| a level, without `-v`      | that level if stricter than `warning`, else `warning` | that level   |

Without `-v` the level can only narrow the console: `--log-level=error` hides
warnings, while `--log-level=debug --log-file=qmx.log` writes a detailed file and
leaves the terminal as quiet as it was. `-q` silences console logs whatever the
level, while command answers and terminal errors remain; the file still receives its lines.

### `--no-progress`

Disable the progress bar. Useful in CI pipelines:

```bash
bin/qmx check src/ --no-progress
```

Accepted by every command that shows a progress bar: `check`, `directives`,
`snapshot:create`, live `snapshot:show` and `snapshot:export`, all live
`snapshot:graph:*` and `snapshot:views:*` queries, `baseline:generate`, `baseline:update`,
`baseline:cleanup` and `baseline:explain`.

The progress bar is written to standard error, so the report on standard output
stays machine-readable even on a terminal — `bin/qmx check src/ --format=json >
report.json` produces valid JSON without this flag. It is drawn only when
standard error is a terminal; redirecting standard error silences the bar
without touching the report, rather than writing control bytes into the file.

The bar shares the error stream with detailed logging (`-v`, `-vv`, `-vvv`) and
with warnings emitted during a run. Both are drawn through one owner: a
diagnostic line pushes the bar down and stays on the screen, and the bar is
redrawn beneath it. Raising verbosity therefore does not turn the bar off, and
the bar does not eat log lines.

### `--silent`, `-q`/`--quiet`

Symfony console flags that suppress normal output. Both are accepted by every
command:

```bash
bin/qmx check src/ --silent
bin/qmx check src/ -q
```

`--silent` and `-q`/`--quiet` suppress progress and status logs, but preserve
the answer of an answer-producing command and terminal error messages.
`SHELL_VERBOSITY=-1` or `-2` has the same answer behavior. A refused input
still writes its reason to **stderr** for prose formats, while JSON formats publish a JSON error envelope on **stdout**; a successful `check --format=json`
writes its complete JSON document to stdout. To consume only the exit code,
redirect stdout; redirect stderr as well only if diagnostics are unwanted.

---

## Global options

Every command accepts them:

| Option                           | Description                                                                                              |
| -------------------------------- | -------------------------------------------------------------------------------------------------------- |
| `-d`, `--working-dir=DIR`        | Work as if started in this directory: the configuration, `src/` and `composer.json` are looked for there |
| `--ansi`, `--no-ansi`            | Force or disable colors                                                                                  |
| `-n`, `--no-interaction`         | Ask no questions                                                                                         |
| `-q`, `--quiet`, `--silent`      | See [above](#--silent--q--quiet)                                                                         |
| `-v`, `-vv`, `-vvv`, `--verbose` | Print more messages                                                                                      |
| `-h`, `--help`                   | List the options of the command                                                                          |
| `-V`, `--version`                | Print the version                                                                                        |

---

## Profiling options

### `--profile`

Enable the internal profiler. Optionally specify a file to save the profile:

```bash
# Show profiling summary on screen
bin/qmx check src/ --profile

# Save profile to file
bin/qmx check src/ --profile=profile.json
```

A target that cannot be written is refused with exit 3 before analysis by
the same target rules as [`--output`](#--output--o). An empty `--profile=` is
also refused. A refusal before analysis starts, including an invalid baseline,
does not publish a profile. Once analysis has started and the command reaches
its completion path, the profile is published before the report; parallel runs
include `collection.workers`. A profile write failure follows the run error
envelope instead of leaving a successful report on stdout. A coordinator OOM
before profile publication writes no new profile. A profile already published
before a later report OOM remains; published targets are not rolled back.
Unpublished named targets are released on the bound OOM path. The guarantee
begins after diagnostics are bound and reserve memory is allocated.

### `--profile-format`

Choose the profile export format. Default: `json`. Any other value is refused with exit
code 3 before analysis starts, whether or not `--profile` names a file.

```bash
bin/qmx check src/ --profile=profile.json --profile-format=chrome-tracing
```

Available formats: `json`, `chrome-tracing`.

!!! tip
    Use `chrome-tracing` format and open the file in Chrome DevTools (chrome://tracing) for a visual timeline.

---

## Rule options

### `--disable-rule`

Disable a producer rule, an entire group, or a finding channel. A selector is either an
**exact** name (a producer rule or a channel), or `X.*` for strictly the **descendants** of
`X` — `X` itself is not included; a group is selected only this way (`complexity.*`). A bare
prefix without the star is an error. A channel selector can be narrowed to one level of the aggregation tree with
`:level`, same as `--only-rule`. Disabling one channel keeps its producer active so that other
channels can still be reported. Can be repeated:

```bash
# Disable one rule
bin/qmx check src/ --disable-rule=size.class-count

# Disable all complexity rules
bin/qmx check src/ --disable-rule=complexity.*

# Disable multiple
bin/qmx check src/ --disable-rule=complexity.* --disable-rule=cohesion.lcom

# Disable only one computed finding channel
bin/qmx check src/ --disable-rule=health.complexity
```

!!! tip "Duplication memory failure"
    If PHP exhausts memory during `duplication.clone`, the detector emits a short
    stderr diagnostic with the failure site and current `memory_limit`, recommends
    `--memory-limit` or `memory_limit` in `qmx.yaml`, and exits with code 4. A
    fatal OOM may interrupt report delivery; valid or complete JSON is not promised.
    A late false read also makes the run incomplete with exit 4 and clears partial
    Duplication output. An empty result from that run is not evidence of zero copies.
    To skip detection deliberately, disable `duplication.clone` itself.

### `--only-rule`

Run only matching producer rules or finding channels. A selector is either an **exact** name
(a producer rule or a channel), or `X.*` for strictly its **descendants** — the only way to
select a group, either optionally narrowed to one level of the aggregation tree with `:level`.
A selector carrying a level keeps its producer running, since a producer filtered out would
never emit the level that was asked for. Can be repeated:

```bash
# Run only complexity rules
bin/qmx check src/ --only-rule=complexity.*

# Run two specific rules
bin/qmx check src/ --only-rule=complexity.ccn --only-rule=size.method-count

# Select one channel of a built-in health dimension: producer and channel
# share the name, since each of the six dimensions is its own producer
bin/qmx check src/ --only-rule=health.complexity
```

Selectors must match a registered producer or emitted channel exactly, or resolve an
`X.*` to at least one descendant. Unknown selectors — including a bare prefix without the
star, or an `X.*` that matches nothing — fail closed with exit 3 before stdout receives a
report payload. When the starred spelling would have matched, the refusal names it:

```text
Rule selector "complexity" does not match any registered producer or channel. Write "complexity.*" to select its descendants.
```

`computed` is the one bare word that is accepted: it is the name of a producer, not a group.

Likewise, the owner before `:` in `--rule-opt=RULE:OPTION=VALUE` must be an exact
producer rule, not a group or channel — a group or channel there is an error. The same rule
governs the `rules:` YAML section keys.

!!! note "Selection roles are declared per channel"
    `annotation.unresolved-directive` and `annotation.unused-directive` are
    directly selectable. Unsupported/invalid thresholds follow the addressed
    producer. Explicitly disabling annotation.directive stops its
    producer. Root path exclusions and namespace exclusions retain their own
    subject-level applicability; they are not a second selection resolver.

### `--rule-opt`

Override rule options from the command line. Format: `rule-name:option=value`, where
`rule-name` must be an exact producer rule — never a group, never a channel, and never a
wildcard. The same exact-producer constraint governs the `rules:` YAML section keys;
level-qualified selection instead addresses a declared channel code. Can be repeated:

```bash
bin/qmx check src/ --rule-opt=complexity.ccn:callable.warning=15
bin/qmx check src/ --rule-opt=complexity.ccn:callable.error=30
```

All three ways of getting it wrong are refused with exit 3, where the option
pair used to be dropped without a word: a value written without `=VALUE`, a
rule name no registered producer answers to, and an option name that rule does
not accept. The refusal for the last one lists the options the rule does
accept.

`suppress_namespace_channels` is configured in YAML, not through `--rule-opt`: each selector
requires a non-empty list of namespace patterns, while channel-keyed dictionaries are not CLI dotted addresses. Its
keys are channel selectors and follow the same exact-or-`X.*` rule as `@qmx-ignore` — a bare
prefix like `health` is now an error, not a shorthand for `health.*`. A key may add `:namespace`
and no other level: the option is offered namespace aggregates only, so any other level would
name a filter that can never fire.

### Rule-specific shortcut flags

Many rules have dedicated CLI flags for quick rule-option configuration:

=== "Complexity"

| Flag                           | Rule                 | Option             |
| ------------------------------ | -------------------- | ------------------ |
| `--cyclomatic-warning=N`       | complexity.ccn       | callable.warning   |
| `--cyclomatic-error=N`         | complexity.ccn       | callable.error     |
| `--cyclomatic-class-warning=N` | complexity.ccn       | class.max_warning  |
| `--cyclomatic-class-error=N`   | complexity.ccn       | class.max_error    |
| `--cognitive-warning=N`        | complexity.cognitive | callable.warning   |
| `--cognitive-error=N`          | complexity.cognitive | callable.error     |
| `--cognitive-class-warning=N`  | complexity.cognitive | class.max_warning  |
| `--cognitive-class-error=N`    | complexity.cognitive | class.max_error    |
| `--npath-warning=N`            | complexity.npath     | callable.warning   |
| `--npath-error=N`              | complexity.npath     | callable.error     |
| `--npath-class-warning=N`      | complexity.npath     | class.max_warning  |
| `--npath-class-error=N`        | complexity.npath     | class.max_error    |
| `--wmc-warning=N`              | complexity.wmc       | warning            |
| `--wmc-error=N`                | complexity.wmc       | error              |
| `--wmc-exclude-data-classes`   | complexity.wmc       | excludeDataClasses |

=== "Coupling"

| Flag                            | Rule                 | Option                |
| ------------------------------- | -------------------- | --------------------- |
| `--cbo-warning=N`               | coupling.cbo         | class.warning         |
| `--cbo-error=N`                 | coupling.cbo         | class.error           |
| `--cbo-ns-warning=N`            | coupling.cbo         | namespace.warning     |
| `--cbo-ns-error=N`              | coupling.cbo         | namespace.error       |
| `--distance-warning=N`          | coupling.distance    | max_distance_warning  |
| `--distance-error=N`            | coupling.distance    | max_distance_error    |
| `--instability-class-warning=N` | coupling.instability | class.max_warning     |
| `--instability-class-error=N`   | coupling.instability | class.max_error       |
| `--instability-ns-warning=N`    | coupling.instability | namespace.max_warning |
| `--instability-ns-error=N`      | coupling.instability | namespace.max_error   |
| `--class-rank-warning=N`        | coupling.class-rank  | warning               |
| `--class-rank-error=N`          | coupling.class-rank  | error                 |

=== "Size"

| Flag                         | Rule                | Option  |
| ---------------------------- | ------------------- | ------- |
| `--class-count-warning=N`    | size.class-count    | warning |
| `--class-count-error=N`      | size.class-count    | error   |
| `--method-count-warning=N`   | size.method-count   | warning |
| `--method-count-error=N`     | size.method-count   | error   |
| `--property-count-warning=N` | size.property-count | warning |
| `--property-count-error=N`   | size.property-count | error   |

=== "Design"

| Flag                                 | Rule                          | Option              |
| ------------------------------------ | ----------------------------- | ------------------- |
| `--dit-warning=N`                    | design.dit                    | warning             |
| `--dit-error=N`                      | design.dit                    | error               |
| `--lcom-warning=N`                   | cohesion.lcom                 | warning             |
| `--lcom-error=N`                     | cohesion.lcom                 | error               |
| `--lcom-min-methods=N`               | cohesion.lcom                 | minMethods          |
| `--lcom-exclude-readonly`            | cohesion.lcom                 | excludeReadonly     |
| `--lcom-exclude-methods='[NAME]'`    | cohesion.lcom                 | excludeMethods      |
| `--noc-warning=N`                    | design.noc                    | warning             |
| `--noc-error=N`                      | design.noc                    | error               |
| `--param-type-coverage-warning=N`    | design.type-coverage.param    | warning             |
| `--param-type-coverage-error=N`      | design.type-coverage.param    | error               |
| `--return-type-coverage-warning=N`   | design.type-coverage.return   | warning             |
| `--return-type-coverage-error=N`     | design.type-coverage.return   | error               |
| `--property-type-coverage-warning=N` | design.type-coverage.property | warning             |
| `--property-type-coverage-error=N`   | design.type-coverage.property | error               |
| `--property-exclude-readonly`        | size.property-count           | excludeReadonly     |
| `--property-exclude-promoted-only`   | size.property-count           | excludePromotedOnly |

=== "Maintainability"

| Flag                    | Rule               | Option        |
| ----------------------- | ------------------ | ------------- |
| `--mi-warning=N`        | maintainability.mi | warning       |
| `--mi-error=N`          | maintainability.mi | error         |
| `--mi-min-statements=N` | maintainability.mi | minStatements |
| `--mi-exclude-tests`    | maintainability.mi | excludeTests  |

=== "Code Smell"

| Flag                                    | Rule                                 | Option              |
| --------------------------------------- | ------------------------------------ | ------------------- |
| `--constructor-overinjection-warning=N` | code-smell.constructor-overinjection | warning             |
| `--constructor-overinjection-error=N`   | code-smell.constructor-overinjection | error               |
| `--data-class-woc-threshold=N`          | design.data-class                    | wocThreshold        |
| `--data-class-wmc-threshold=N`          | design.data-class                    | wmcThreshold        |
| `--data-class-min-members=N`            | design.data-class                    | minMembers          |
| `--data-class-exclude-readonly`         | design.data-class                    | excludeReadonly     |
| `--data-class-exclude-promoted-only`    | design.data-class                    | excludePromotedOnly |
| `--data-class-exclude-exceptions`       | design.data-class                    | excludeExceptions   |
| `--god-class-wmc-threshold=N`           | design.god-class                     | wmcThreshold        |
| `--god-class-lcom-threshold=N`          | design.god-class                     | lcomThreshold       |
| `--god-class-tcc-threshold=N`           | design.god-class                     | tccThreshold        |
| `--god-class-class-loc-threshold=N`     | design.god-class                     | classLocThreshold   |
| `--god-class-min-criteria=N`            | design.god-class                     | minCriteria         |
| `--god-class-min-methods=N`             | design.god-class                     | minMethods          |
| `--god-class-exclude-readonly`          | design.god-class                     | excludeReadonly     |
| `--long-parameter-list-warning=N`       | code-smell.long-parameter-list       | warning             |
| `--long-parameter-list-error=N`         | code-smell.long-parameter-list       | error               |
| `--long-parameter-list-vo-warning=N`    | code-smell.long-parameter-list       | vo-warning          |
| `--long-parameter-list-vo-error=N`      | code-smell.long-parameter-list       | vo-error            |
| `--unreachable-code-warning=N`          | code-smell.unreachable-code          | warning             |
| `--unreachable-code-error=N`            | code-smell.unreachable-code          | error               |

=== "Architecture"

| Flag                                  | Rule                             | Option       |
| ------------------------------------- | -------------------------------- | ------------ |
| `--circular-deps`                     | architecture.circular-dependency | enabled      |
| `--max-cycle-size=N`                  | architecture.circular-dependency | maxCycleSize |
| `--layer-violation`                   | architecture.layer-violation     | enabled      |
| `--layer-violation-severity=SEVERITY` | architecture.layer-violation     | severity     |
| `--unassigned-class-mode=MODE`        | architecture.unassigned-class    | mode         |

---

## Other commands

### architecture:test-policy

The command checks configuration references in `required_roots` and
`require_use` and reports skipped live checks. Use `check --strict-policy`
to verify placement and actual use of selected directions.

Check what the `architecture` configuration allows and refuses, on classes that need not exist. The arguments are YAML files with expectations; see [Policy tests](../rules/architecture/policy-tests.md) for their format:

```bash
bin/qmx architecture:test-policy policy-tests.yaml
bin/qmx architecture:test-policy policy-tests.yaml --fail-on=warning --format=json
```

`--config`, `--preset`, `--fail-on`, `--format=text|json` and `--no-progress` are accepted. Exit codes: 0 when every expectation is met, 2 when some are not, 3 for input or configuration refusals, 4 when a reach limit was exhausted.

### baseline:cleanup

Inspect stale candidates in a baseline. Without `--remove`, it only lists them and never writes the file; remove an explicitly reviewed selector as described in [Baseline](baseline.md):

```bash
bin/qmx baseline:cleanup baseline.json src/
bin/qmx baseline:cleanup baseline.json src/ --remove=<selector>
```

### directives
<!-- man: command directives -->

Report what every inline `@qmx-ignore` and `@qmx-threshold` in the analysed tree actually does. A suppression is judged by what it silenced; a threshold directive is judged by removing it and executing the rules again over the run's own measurements — by default only the rule it addresses, one execution per directive.

```bash
bin/qmx directives src/

# Re-execute every enabled rule instead of just the addressed one — the control the narrow default is measured against
bin/qmx directives src/ --sweep=full

# Machine-readable output — for agents, scripts and CI
bin/qmx directives src/ --format=json
```

| Option                    | Description                                                                              |
| ------------------------- | ---------------------------------------------------------------------------------------- |
| `-c`, `--config=FILE`     | Path to `qmx.yaml` (default: `qmx.yaml` in the current directory)                        |
| `--format=FORMAT`         | `text` (default) or `json`                                                               |
| `--sweep=SCOPE`           | How much of the rule layer each counterfactual re-executes: `narrow` (default) or `full` |
| `--preset=PRESET`         | Apply a named preset (repeatable)                                                        |
| `--only-rule=RULE`        | Judge under a run that ran only these rules (repeatable)                                 |
| `--disable-rule=RULE`     | Judge under a run with these rules off (repeatable)                                      |
| `--rule-opt=RULE:OPT=VAL` | Judge under a run with this rule option (repeatable)                                     |
| `--exclude=SELECTOR`      | Leave directories out, with the selectors of `check` (repeatable)                        |
| `--no-cache`              | Do not read or write the AST cache                                                       |
| `--cache-dir=DIR`         | AST cache directory, judged as for `check`                                               |
| `-w`, `--workers=N`       | Parallel workers (`0` = sequential)                                                      |
| `--memory-limit=LIMIT`    | PHP memory limit, e.g. `512M` or `-1`                                                    |

The four selection options and [`--exclude`](#--exclude) exist because a verdict is relative to the run that produced it: point the command at the same rules, boundaries and files your CI checks with, or it will answer about a different run. An `--exclude` that matches nothing is reported by `check`, not by the audit.

A `@qmx-threshold` names exactly one rule, so under `--sweep=narrow` a counterfactual re-executes only that rule. `--sweep=full` re-executes every enabled rule for the same verdicts, at far higher cost — it is not a slower fallback but the control that measures, rather than assumes, that removing a directive of one rule cannot move another rule's findings: the two scopes are swept over the same tree and compared verdict for verdict. On this project's own `src/` the narrow sweep is several times cheaper and the two scopes agree on every verdict. Both the text report and `--format=json` state the sweep the verdicts were measured under.

The execution options mean what they mean for `check` ([`--no-cache`](#--no-cache), [`--cache-dir`](#--cache-dir), [`--workers`](#--workers--w), [`--memory-limit`](#--memory-limit)), so an audit can run isolated from the shared cache: `bin/qmx directives src/ --no-cache --workers=0`.

Exit codes: `0` no publishable refusal or observable inert directive, including
a complete intentionally empty excluded set; `2` at least one publishable
refusal or inert directive whose boundary is observable; `3` bad
input/configuration, including truly undiscovered empty input; `4` incomplete
input; `5` unexpected internal command failure. Incompleteness takes priority.
Text and JSON retain all sites, including refusals whose channels the final
selection does not publish. A measured scope note appears in text and JSON
`scope.note`. JSON also publishes the measured project scope at
`scope.project_scope`, including state, unjudged channels and source reasons.

There are six verdicts:

| Verdict               | What it states                                                                                                         |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| effective             | It silenced a produced finding or its removal changes the threshold result.                                            |
| applied-boundary-only | It applied; only the boundary printed by the finding moved (JSON: `overrun`).                                          |
| guard                 | A `@qmx-threshold` that only tightens the limit in force without it; removing it changes no finding today. Exit 0.     |
| inert                 | It silenced nothing, or removing it moves no finding and it is not a guard; exit 2 only if the boundary is observable. |
| unmeasured            | Its producer did not run, its subject was not covered, or another threshold directive masks it.                        |
| refused               | It could not be admitted or applied, with a nonempty list of refusal details.                                          |

**Guard or leftover.** When removing a `@qmx-threshold` moves no finding, the audit compares
the limits the rule applied with the directive and without it. With `warning: 10, error: 20`
in the configuration:

| Directive                    | Verdict | Why                                         |
| ---------------------------- | ------- | ------------------------------------------- |
| `9`, `warning=9`, `error=15` | `guard` | stricter on one boundary, looser on none    |
| `25`, `warning=15`           | `inert` | looser, and no finding needs it             |
| `warning=10`                 | `inert` | the limit in force is the same without it   |
| `15`, `warning=5 error=30`   | `inert` | stricter on one boundary, looser on another |

One number sets both boundaries, so a number between them loosens one. The report names the
looser boundary.

A `guard` does not say that the code is still below the boundary. A method with 25 paths is an
error with `warning=9` and without it, and that finding shows the value.

"Without it" includes the other directives. A method limit of 9 inside a class limited to 8 is
looser, hence `inert`; inside a class limited to 30 it is a `guard`. A directive that repeats the
limit of another one is `inert`: it adds nothing where it stands, and the report names that other
directive if both write the same numbers. The other one can still hold a limit elsewhere, for example
on the remaining methods of the class. If removing both would change a finding, the two mask each
other and are `unmeasured` instead.

Every read tag has one site, independent of its declaration bindings.
An otherwise inert suppression stays unmeasured when the run cannot judge its
producer's subject. A narrowed run cannot prove a run-dependent declaration
unused; analyzed local member evidence can still be judged.
Suppression/diagnostic positions distinguish identical comments on one line;
JSON still publishes `file`, `line`, `form` and `target`, not the internal
position. For next-line controls, `line` is the tag line, not the target
after the comment. Refused sites carry required
`refusals: [{channel, message}]`; other effects carry an empty list.
`reason` describes only Unmeasured, with `masked_by` when applicable.
Neither refusal JSON nor site JSON publishes the internal addressed producer.

!!! warning "A verdict is relative to the analysed scope"

    A threshold on a metric computed over the analysed subgraph — coupling above all — can be alive over the whole project and dead over one directory of it, and neither answer is wrong. Point the command at what the project actually analyses. The report prints the scope it measured under, and a run that failed to parse part of the tree exits `4` instead of calling anything dead.

!!! info "Judged against what the rules produced, not against the report"

    `suppress_paths`, `suppress_namespaces` and `suppress_namespace_channels` suppress **publication**, not measurement. A directive that moved a finding inside an excluded namespace still did something, so the audit asks its question against every finding the rules produced, not against the report. The one channel outside that universe is `annotation.unused-directive`, which a run assembles after the rules have run — no directive may address it, so no verdict is judged against it.

    Suppression receives no credit for silencing a configuration error
    (`annotation.unresolved-directive` and its two siblings). Those channels
    are exempt from annotation suppression by construction; admission and
    reach can still refuse a directive before its effect is judged.

    An explicit selector addressing `annotation.unused-directive` or
    `duplication.clone` is **refused**, after reach/level admission. The audit
    carries the same refusal details as `check`. Blanket `*` and bare file
    directives remain effective/inert over other findings and cannot silence
    either banned channel.

The `applied-boundary-only` verdict makes no claim about direction: it covers a directive that tightens a boundary the measured value had already passed as well as one that raises it. In `--format=json` this verdict keeps the stable key `overrun`.

Where a rule publishes no boundary alongside its finding, an `inert` verdict carries a note saying so, and **does not fail the build**: a boundary the value had already passed would have looked identical, so demanding the directive be deleted would report an unasked question as proven debt. `--format=json` reports it as `"boundary_observable": false`.

On error, `--format=json` prints `{"error": "...", "exit_code": N, "position": ..., "source": ..., "manual": "...", "further_errors": [...]}` to stdout instead of the human `<error>` line.

**See also:**

- [Inline suppression](baseline.md#inline-suppression) — the syntax of `@qmx-ignore` and its reach
- [`@qmx-threshold`](baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code
- [`annotation.unused-directive`](../rules/annotation.md#the-four-channels) — the same problem reported by an ordinary run

### Snapshot commands { #snapshot-commands }
<!-- man: command snapshot:create -->
<!-- man: command snapshot:list -->
<!-- man: command snapshot:prune -->
<!-- man: command snapshot:show -->
<!-- man: command snapshot:diff -->
<!-- man: command snapshot:graph:deps -->
<!-- man: command snapshot:graph:dependents -->
<!-- man: command snapshot:graph:path -->
<!-- man: command snapshot:graph:edges -->
<!-- man: command snapshot:graph:cycles -->
<!-- man: command snapshot:graph:consumers -->
<!-- man: command snapshot:graph:unreached -->
<!-- man: command snapshot:views:assignment -->
<!-- man: command snapshot:views:explain -->

All snapshot commands require [SQLite](../getting-started/installation.md).
They accept `--cache-dir=DIR`, `--format=text|json` (default
`text`) and `--limit=N` (positive, default 50 per list, including nested
lists). Previews mark omissions. See [Snapshots and queries](snapshots.md)
for freshness, offline reads, retention and examples. Among snapshot commands,
only `snapshot:export` accepts `-f` for `--format`.

| Command                                                      | Result                                                                                                                                                              |
| ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `snapshot:create [paths...] [--pin=NAME]`                    | Save a new snapshot for the requested or configured scope.                                                                                                          |
| `snapshot:list`                                              | Show newest publications first.                                                                                                                                     |
| `snapshot:prune`                                             | Keep pins and the latest five unpinned snapshots per scope.                                                                                                         |
| `snapshot:show [id]`                                         | Inspect scope, counts, views and failures.                                                                                                                          |
| `snapshot:validate ID`                                       | [Check saved evidence in depth](snapshots.md#validation) offline. The limit shortens the lists of views and failures. Validation always covers the entire snapshot. |
| `snapshot:batch ID --ask=JSON`                               | [Ask several questions offline](snapshots.md#batch) with one fixed ID. `--limit` applies separately to each answer.                                                 |
| `snapshot:diff <a> <b>`                                      | Compare two fixed IDs, from a to b.                                                                                                                                 |
| `snapshot:metrics:show <subject> --snapshot=ID`              | [Read saved values](snapshots.md#saved-measurements) for one canonical subject.                                                                                     |
| `snapshot:metrics:rank <metric> --level=LEVEL --snapshot=ID` | [Rank saved values](snapshots.md#saved-measurements). Optional `--min=N`; for class declarations choose `--consumers=VIEW` or `--marked=VIEW`.                      |
| `snapshot:export [id]`                                       | Preview as text or export complete JSON or DOT.                                                                                                                     |
| `snapshot:graph:deps <class>`                                | Outgoing dependencies.                                                                                                                                              |
| `snapshot:graph:dependents <class>`                          | Incoming references.                                                                                                                                                |
| `snapshot:graph:path <from> <to>`                            | Shortest directed paths with sites; `--max-paths=1` by default.                                                                                                     |
| `snapshot:graph:edges [--from=A --to=B]`                     | Links between two groups, or the [matrix of all groups](snapshots.md#group-matrix); select `--view=NAME` or `--group-by=namespace:N`.                               |
| `snapshot:graph:cycles`                                      | Choose `--level=class`, `--level=view:NAME` or `--level=namespace:N`.                                                                                               |
| `snapshot:graph:consumers <class>`                           | Direct consumers; add `--transitive` for indirect ones, including through interfaces. `--by=entry-point` (default), `--by=class` or `--by=view:NAME`.               |
| `snapshot:graph:unreached`                                   | Declarations outside static entry paths, which include implementations of referenced types. Group with `--view=NAME`.                                               |
| `snapshot:views:assignment [class] [paths] [--view=NAME]`    | List assignments; omit filters for all observed names and views.                                                                                                    |
| `snapshot:views:explain <class> [paths] --view=NAME`         | Inspect criteria for one class in one required view.                                                                                                                |

For `consumers` and `unreached`, `--max-reach-work=N` (positive integer) overrides the saved work limit for the answer, including `--snapshot=ID`. Refresh still uses YAML. See [entry points and limits](snapshots.md#static-reach).

`snapshot:create`, `snapshot:show` and `snapshot:export` without an ID, and
live graph and view queries accept `--config`, `--preset`, `--workers`,
`--no-cache` and `--no-progress`. With a fixed ID, only `--no-progress`
from this list is accepted; no analysis runs.

`snapshot:create` also accepts `--exclude`, `--include-generated`,
`--include-autoload-dev`, `--only-rule`, `--disable-rule`, `--rule-opt`
and `--memory-limit`.
A pin label takes 1–128 UTF-8 characters without control characters.

For live graph and view queries append paths **after** the subjects.
For `snapshot:views:assignment` without a class, use repeatable `--path=src`
to keep the first directory from being interpreted as a class name. With
no paths the configured scope applies. Live reads (including `show` and
`export` without ID) accept `--verify` to hash every file and `--no-refresh`
to refuse a rebuild. For fixed graph and view reads use `--snapshot=ID`.
Combining fixed IDs with live paths or freshness flags exits 3.

`deps` and `dependents` accept `--depth=1` (default), `--kind=KIND` and
`--group-by=view:NAME` or `--group-by=namespace:N`. N is the number of leading
namespace segments. `--view` filters only the query; `check` still evaluates
all configured views for the selected rules.

| Option                       | Description                                                                                                                                       |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| `--snapshot=ID`              | Graph and view queries: read this snapshot instead of the current one; no analysis runs. Metric queries require this option.                      |
| `--verify`                   | Hash every file when checking whether the snapshot is current                                                                                     |
| `--no-refresh`               | Refuse with exit 3 when the snapshot is missing or stale, instead of building it                                                                  |
| `--path=PATH`                | Analysis path of a live read, for `snapshot:export` and `snapshot:views:assignment` (repeatable)                                                  |
| `--limit=N`                  | Entries per list, 50 by default                                                                                                                   |
| `--pin=NAME`                 | `snapshot:create`: keep the snapshot under a label; pruning leaves it                                                                             |
| `--depth=N`                  | `deps`, `dependents`: number of hops, 1 by default                                                                                                |
| `--kind=KIND`                | `deps`, `dependents`: follow only this kind of dependency, such as `extends`, `new` or `type_hint`; an unknown kind is refused with the full list |
| `--group-by=GROUPS`          | `deps`, `dependents`: `namespace:N` or `view:NAME`; `edges`: `namespace:N`                                                                        |
| `--max-paths=N`              | `path`: number of shortest paths, 1 by default                                                                                                    |
| `--from=GROUP`, `--to=GROUP` | `edges`: the two groups; name both, or neither for the matrix of all groups. Needs `--view` or `--group-by`                                       |
| `--view=NAME`                | `edges`, `unreached`, `views:assignment`, `views:explain` (required): the architecture view                                                       |
| `--level=LEVEL`              | `cycles`: `class` (default), `view:NAME` or `namespace:N`                                                                                         |
| `--propose-cut=GROUP`        | `cycles`: [propose links to remove](snapshots.md#cycle-cut) in the group’s component at view or namespace level                                   |
| `--by=KIND`                  | `consumers`: `entry-point` (default), `class` or `view:NAME`                                                                                      |
| `--transitive`               | `consumers`: indirect consumers too, also through interfaces                                                                                      |
| `--max-reach-work=N`         | `consumers`, `unreached`: work limit of this answer                                                                                               |

#### snapshot:export { #snapshot-export }
<!-- man: command snapshot:export -->

Use `--format=dot` for Graphviz. Direction, clusters and namespace selectors
apply only to DOT. `--direction` has no short alias; global `-d` changes the
working directory. Use `snapshot:export --path=src` for an explicit source
scope. To migrate `--exclude`, `--include-generated`, `--include-autoload-dev`
or `--memory-limit`, pass them to `snapshot:create src/`, then run
`snapshot:export ID --format=dot`. The memory limit on creation applies only
to that process. These examples use the configured scope:

```bash
# Export as DOT
bin/qmx snapshot:export --format=dot --output=graph.dot

# Export as JSON (all dependency occurrences)
bin/qmx snapshot:export --format=json --output=graph.json

# Filter by namespace
bin/qmx snapshot:export --format=dot --namespace='subtree:App\Service' --namespace='subtree:App\Repository'

# Exclude namespaces
bin/qmx snapshot:export --format=dot --exclude-namespace='subtree:App\Generated'

# Change layout direction
bin/qmx snapshot:export --format=dot --direction=TB

# Disable namespace grouping
bin/qmx snapshot:export --format=dot --no-clusters
```

| Option                         | Description                                                                        |
| ------------------------------ | ---------------------------------------------------------------------------------- |
| `--output=FILE`, `-o`          | Output file (default: stdout)                                                      |
| `--format=FORMAT`, `-f`        | `text` (default), `dot` or `json`                                                  |
| `--direction=DIR`              | Graph direction: `LR`, `TB`, `RL`, `BT` (default: `LR`)                            |
| `--no-clusters`                | Do not group nodes by namespace                                                    |
| `--namespace=SELECTOR`         | Include only namespaces selected by `exact:`, `subtree:`, or `regex:` (repeatable) |
| `--exclude-namespace=SELECTOR` | Exclude namespaces using the same explicit forms (repeatable)                      |

Every `--namespace` or `--exclude-namespace` selector must bind to an original
graph vertex before filtering; an unbound value is refused with exit 3. Both
doors use the same binding check. A case-only near match suggests the graph's
exact spelling without accepting the wrong case.

An `--output` target is judged and written the way `check` treats its own
[`--output`](#--output--o): a directory or a name ending in `/`, an unwritable
existing file and a new name in a directory that does not exist or does not
allow creating a file are refused with exit 3 before any file is read. A named
regular target is staged and published atomically; a trusted symbolic link keeps
its entry and publishes its referent. `/dev/stdout` and named pipes retain their
stream delivery. The same SIGINT/SIGTERM capability boundary applies.

If any discovered file fails parsing or processing, `snapshot:export` exits 4 and
emits no partial graph. It does not create a missing output file and preserves
an existing destination byte-for-byte.

**See also:**

- [Visualize the dependency graph](../guides/architecture-investigation.md#visualizing-the-dependency-graph) — from the export to a picture
- [`--format=metrics`](output-formats.md#metrics) — every metric of every symbol, without the graph

### hook:install
<!-- man: command hook:install -->

Install a git pre-commit hook:

```bash
bin/qmx hook:install

# Overwrite existing hook
bin/qmx hook:install --force
```

| Option          | Description                                                         |
| --------------- | ------------------------------------------------------------------- |
| `-f`, `--force` | Overwrite an existing hook; one of another tool is kept as a backup |

**See also:**

- [Pre-commit workflow](git-integration.md#pre-commit-workflow) — what the hook checks and how to change it

### hook:status
<!-- man: command hook:status -->

Show the current status of the pre-commit hook:

```bash
bin/qmx hook:status
```

### hook:uninstall
<!-- man: command hook:uninstall -->

Remove the pre-commit hook:

```bash
bin/qmx hook:uninstall

# Restore the original hook from backup
bin/qmx hook:uninstall --restore-backup
```

| Option                   | Description                            |
| ------------------------ | -------------------------------------- |
| `-r`, `--restore-backup` | Restore the hook that was there before |

### man
<!-- man: command man -->

Read this documentation offline. Everything published for agents on the site is built into the package, the PHAR and the Docker image.

```bash
# What the manual has
bin/qmx man

# A name from a finding, an error or a configuration file
bin/qmx man complexity.ccn
bin/qmx man failOn

# A metric key, an option
bin/qmx man size.lloc
bin/qmx man --fail-on

# One section of an entry
bin/qmx man complexity.ccn thresholds

# All entries of a catalog
bin/qmx man rule
```

| Option   | Description              |
| -------- | ------------------------ |
| `--full` | Print a long entry whole |

| Form                               | Result                                     |
| ---------------------------------- | ------------------------------------------ |
| `man`                              | What the manual is, its catalogs, examples |
| `man <catalog>`                    | The entries of a catalog                   |
| `man [<catalog>] <name>`           | The entry                                  |
| `man [<catalog>] <name> <section>` | One section of the entry                   |
| `man --<option>`                   | The section that describes the option      |

The catalogs are `rule`, `metric`, `config`, `command`, `format` and `guide`. Leave the catalog out unless the name is in several: the answer then lists the commands to choose from. Spellings of one key are equal: `failOn`, `fail_on` and `fail-on`.

An entry over 8,000 characters that has subheadings is cut at one of them, and the sections left out are listed with their commands. `--full` prints it whole, with the entries inside it.

An unknown name exits with code 3 and lists close entries; a similar entry is never opened in place of the one you asked for. Some names open the entry that covers them, and the answer says so: the end of one key (`man exposes` for `architecture.layers.exposes`), a key below one that has an entry (`man architecture.layers.name`), a metric of your own (`man computed.risk`), an aggregate of a metric (`man complexity.ccn.avg`), and a rule asked for in the catalog `metric`, which holds only the keys without a rule of that name.

Write an option with its dashes: `man --fail-on` opens the option, `man fail-on` the key `failOn`. If several places describe an option, the answer opens the main one and names the others, or lists them all. Put `--` before an option that every command accepts: `man -- --quiet`. The command does not read the project, so it also answers when `qmx.yaml` is broken.

### rules
<!-- man: command rules -->

Accepts `--config=FILE` and repeatable `--preset=PRESET`, judges the complete
document and includes named computed metrics. It marks rules disabled by the
current final `only_rules`/`disabled_rules` selection. It requests no analysis
paths, so an empty PHP tree does not prevent listing rules. An invalid document
refuses with exit 3. No separate Console parser of `rules: false` or
`enabled: false` drives this mark; those switches belong to rule resolution.


List all available rules with their descriptions and CLI options:

```bash
# List all rules
bin/qmx rules

# Filter by group
bin/qmx rules --group=complexity
```

| Option                | Description                                        |
| --------------------- | -------------------------------------------------- |
| `-g`, `--group=GROUP` | Only the rules of this group, such as `complexity` |

**Example output** (for `--group=complexity`):

```
4 rules available

Complexity
  complexity.ccn                           Checks cyclomatic complexity at method and class levels
    complexity.ccn judges complexity.ccn, complexity.ccn.max
    options: enabled, threshold
    options at callable: enabled, error, threshold, warning
    options at class: enabled, max-error, max-warning, threshold
    --cyclomatic-warning (--rule-opt=complexity.ccn:callable.warning=...)
    --cyclomatic-error (--rule-opt=complexity.ccn:callable.error=...)
    --cyclomatic-class-warning (--rule-opt=complexity.ccn:class.max-warning=...)
    --cyclomatic-class-error (--rule-opt=complexity.ccn:class.max-error=...)
  ...

Every rule also takes: suppress-namespace-channels, suppress-namespaces, suppress-paths

Usage: bin/qmx check --disable-rule=<name> | --only-rule=<name>
        bin/qmx check --rule-opt=<name>:<option>=<value>

Manual: qmx man · https://qualimetrix.dev
```

Rules are grouped by category. `options:` names what the rule accepts in its
own block, and an `options at <level>:` line names what a level slot accepts —
these are the complete set, whether or not an option also has a CLI alias. The
three keys in the footer are legal under every rule. `enabled` is listed with
each rule, including `architecture.unassigned-class`: false disables it even in a reportable mode;
explicit true with `mode: ignore` refuses because the producer would remain inactive.

Each CLI alias is listed with the long `--rule-opt` form it expands to. Default
threshold values are not part of this output — see
[Default thresholds](../reference/default-thresholds.md).

**See also:**

- [Default thresholds](../reference/default-thresholds.md) — the limits of every rule in one table

## Typed rule values and final selection

Both `--rule-opt` and dedicated aliases parse the same declared YAML value form.
For example `--lcom-exclude-methods='[getName, getDescription]'` writes a sequence;
CSV or a scalar is not that sequence. Null does not become text. Writing the same
canonical option twice through aliases or `--rule-opt` in one invocation refuses.
A dotted option address traverses only a declared level slot, never arbitrary
channel-keyed dictionaries. Put `suppress_namespace_channels` maps in YAML.
Use YAML for `namespace.limits` on `coupling.cbo` and `coupling.ce`. `--rule-opt` can adjust shared thresholds and override an existing mode (`--rule-opt=coupling.ce:namespace.selection=named`). The project must be valid on its own.

A bare name selects an exact producer or channel; `X.*` selects strict descendants.
A pair `channel-name:level` requires that declared channel code to report at the
specified level. When producer and channel have the same name, it works as a
channel name; there is no differently named producer:level alias. The same witness
must also belong to the supplied producer/set for namespace-channel exclusions.

Higher-layer decisions win before specificity; at the same layer an exact producer
enable beats a group disable. A later exact enable can cancel a lower disable.
An exact enable and disable of the same producer in one layer refuses even if
later overridden. `only_rules` selects a filter; it does not enable an inactive
producer. Empty effective selection, a dead exact selector, an enable outside its
own/lower effective filter and an explicit enable with muted option activity refuse.
A higher disable may intentionally narrow an earlier filter. Empty only_rules
removes a lower filter, while empty maps never reset options.

Most channels are directly selectable. Declared diagnostic roles admit filter-exempt
channels or diagnostics that follow a selected addressed producer. These are not
extra producer enable statements: explicitly disabling their producer still stops
it. `annotation.unresolved-directive` and `annotation.unused-directive` are
directly selectable; unsupported/invalid threshold errors follow the
addressed producer. Fix the source input rather than hiding a configuration error
with an unrelated only filter.

`bin/qmx rules` prints accepted root/level options independently of CLI aliases,
then the effective only filter and all tied decisive disabled texts. It also prints
`Selection source: ... (...; layer N)` from the actual origin and layer index.
One writer repeated across cells prints once; equal text from distinct layers does
not merge. Listing judges the document and stated selection, not effective-band
build/conclude or runtime state. Directive text/JSON preserve all decisive disabling
texts and omit ones canceled by later enable; JSON selection.disabled stays a string
list. For values and layer forms see [Configuration](../getting-started/configuration.md).


## Prose environment

`QMX_ASCII` is judged before any command runs. Case-insensitive
`1/true/yes/on` enables ASCII; `0/false/no/off`, empty and absence select
Unicode. Other values refuse with exit 3 and name the accepted values;
structured refusals identify `source.kind: environment` and `source.name: QMX_ASCII`.

The mode affects the four prose analysis formats and every ErrorStream
diagnostic, including progress, stdout reports and `--output` report files.
It replaces the closed product glyph table; other Unicode such as `Café`
remains unchanged. A table glyph inside a source name is replaced too:
`K✓` becomes `K+` in ASCII prose. Use Unicode to preserve it. Structured
identities are unchanged. Other commands' stdout, such as rules, directive
text, snapshot queries and DOT, is outside this mode.


Namespace selection uses a finding's declared namespace. For a file aggregate
(`annotation.*`, `duplication.clone`), it matches any namespace the file opens
or declares. A file with neither uses the global namespace.
`--class` never selects a file aggregate. `suppress_namespaces` deliberately
does not take this file step; use `suppress_paths` for a file aggregate.
Overlapping namespace exclusions keep credit for their first match.

`suppressed --namespace/--class` refuses with exit 3 because the composition
document describes the whole run. `--show-suppressed` remains allowed and
labels its stderr list as whole-run with the selector unapplied. The analysis
and exit verdict always cover the whole run.
