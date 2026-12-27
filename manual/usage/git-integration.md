# Git Integration
<!-- man: guide git-integration -->

Git reporting keeps the selected analysis paths and limits published findings relative to a Git reference. It focuses attention on changed code while preserving metric context.

## Why limit the report to changes?

`--report` filters publication after analyzing the selected paths. It does not
promise faster collection or prove that a finding was introduced by this commit.
Changed-file findings remain alongside relevant namespace/project results and
declared project-scoped diagnostics, including class-cycle summaries.
`architecture.cycle-edge`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` and `architecture.group-cycle` belong to their source file.

---

## Quick start

The two most common scenarios:

```bash
# Before committing: install a pre-commit hook
bin/qmx hook:install

# Before merging: check what changed vs main
bin/qmx check src/ --report=git:main..HEAD
```

---

## Pre-commit workflow

Install a Git hook to automatically check staged files before each commit:

```bash
bin/qmx hook:install
```

This creates a `.git/hooks/pre-commit` script that automatically runs Qualimetrix on staged files before each commit. Only PHP files that are currently staged are analyzed, making it fast. If violations with severity `error` are found, the commit is blocked.

The hook follows `fail_on`. Because it analyses the staged files alone, an accepted
finding of a channel that needs the whole project (`cohesion.*`, `coupling.*`) cannot
be compared with the baseline and blocks the commit when the policy fails on its
warnings. With such a [policy](baseline.md#ratchet), run
`bin/qmx check --baseline=baseline.json --report=git:staged` in a hook of your own.

Check the hook status:

```bash
bin/qmx hook:status
```

Remove the hook:

```bash
bin/qmx hook:uninstall
```

If you already had a pre-commit hook, Qualimetrix backs it up. To restore it:

```bash
bin/qmx hook:uninstall --restore-backup
```

!!! warning
    `hook:install` will not overwrite an existing hook unless you pass `--force`.

The backup is a single slot, `pre-commit.backup`, because `--restore-backup` restores from
that one name. If the slot already holds a *different* hook, `hook:install --force` refuses
rather than overwrite it — move the old backup away first. Forcing the same hook again, or
replacing a Qualimetrix hook, leaves the backup as it is.

When a hook command cannot do what it was asked — not a git repository, a hook that is not
Qualimetrix's, an occupied backup slot — it exits with code `3` and prints the reason on
stderr, like every other refused input. `--working-dir` works with all three commands, also
when the binary was started by a relative path (`php vendor/bin/qmx hook:install -d ../app`).

Backups keep the original hook's mode. `--restore-backup` moves the backup
inode to the hook name and consumes the backup slot. An unreadable hook or a
failed filesystem operation refuses with environment exit 3; it is never
reported as a healthy hook. Targets and backups use the same judged link
policy as file output, and writable exposure is reported once per target.

---

The generated hook keeps the analysis exit code. Codes 1/2 mean measured
findings and can recommend reviewing a baseline; 3/4/5 mean refusal, incomplete
analysis or internal failure and give no baseline advice. An older owned hook
is reported by `hook:status` as `Revision: outdated` with informational exit 0.
After upgrading, run `qmx hook:install --force`. A template revision marker
identifies the generating template, not arbitrary edits retaining that marker.

## PR workflow with --report

The `--report` option limits publication relative to a Git reference, retaining the namespace/project results and configuration diagnostics described below:

```bash
# Compare against main branch
bin/qmx check src/ --report=git:main..HEAD

# Compare against a specific branch
bin/qmx check src/ --report=git:origin/develop..HEAD

# Compare against a specific commit
bin/qmx check src/ --report=git:abc1234..HEAD
```

!!! note
    `--report` preserves the selected analysis paths. With architecture views it can also compare layer membership. The generated hook passes individual paths to `check`; use `--report=git:staged` explicitly for this comparison.

---

## How --report works

Git report selection (`--report=git:*`) requires `proc_open`; without it, the command reports an environment refusal with exit 3. Hook commands retain their directory-walk fallback when Git is unavailable.

A code finding with a file location is kept by that file, including duplication.
Non-strict mode also keeps namespace findings in changed PHP namespaces and their
ancestors, and location-free project findings when changed PHP files are nonempty.
Channels declared project-scoped are kept independently of changed files in
both modes. This currently includes `architecture.circular-dependency` cycle
summaries and project-scoped diagnostics, even in strict mode.
`architecture.cycle-edge`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` and `architecture.group-cycle` remain only when their source file changed, in
both modes. Changing only the target does not retain an outgoing violation.
See the channel list and measured questions under
[Project scope](output-formats.md#project-scope-in-every-format).
Namespace queries do not read source through file links.

## Comparing layer membership { #movement }

With declared views, Git reports check [membership changes](../rules/architecture/git-changes.md#membership-change)
by default. You can also request [new declarations](../rules/architecture/git-changes.md#new-declaration).
Both events survive `--report-strict`. Deleting a parent can change a child's
layer in an untouched file. Only the event bypasses the file filter; other
findings in that file and namespace gain no visibility.

If you change a declaration's qualified name and rewrite its file so Git
reports a deletion and an addition, the default rule cannot pair the two.
Enable `rules.architecture.new-declaration.report_new: true` to review
the new declaration separately.

Without a Git report, declared views or an active event rule there is no
comparison or status. Baseline commands, `directives` and all `snapshot:*` commands never request it.

The comparison measures **the selected PHP changes in the analysed working
context**. `staged` compares HEAD (empty tree before the first commit) to
the index. Literal `HEAD` compares HEAD to tracked working files. `A` means
`A..HEAD`, `A..B` compares the commits directly and `A...B` starts at their
merge base. Qualimetrix checks changed right-side bytes, restores previous
source facts from Git blobs and applies today's roots, exclusions, generated
file policy, views and Composer installation to both sides. A policy-only
edit cannot show a historical reassignment.

Files outside the delta retain their working contents. An unstaged edit to
a child can affect the result; a missing unchanged child can escape it.
There is no atomic snapshot of concurrent edits or comparison of two full
historical trees. For reproducible CI, fetch the base, check out the right
commit in isolation, install its dependencies and keep the tree stable.

Read the [comparison status](output-formats.md#movement-status) even with zero findings:

- `complete`: all selected questions answered, including an empty in-scope diff.
- `partial`: some pairings or assignments are uncertain. Review the reported
  paths and layer criteria. Reliable events remain visible.
- `unavailable`: no events. Check for partial staging, line-ending conversion,
  a recreated deletion, duplicate qualified names, missing or unparseable old
  blobs (16 MiB per blob limit), incomplete collection or conflicting autoload
  evidence. Git's configured path listing and explicit rename detection must
  agree on present and lost PHP paths.

Unchanged files also affect completeness. For example, two declarations
with the same qualified name in untouched files can make the comparison
`unavailable`. A template instance supported only by uncertain matches
can leave every pair in its view undecided, even for an unrelated edit.
An unresolved parent can also make an untouched class's layer uncertain.
If Composer resolves a current class through a protected project file,
the comparison reports `install-conflict`. This includes excluded generated
files and changed PHP paths under the project root, even a tracked vendor
file outside the selected source directories.

**CI migration:** `partial` and `unavailable` exit **4** in every format,
even with `--quiet` or `--fail-on=none`. Ordinary findings remain useful;
absence of moves is unproven. Invalid Git input still exits 3. To skip the
comparison, disable both producers (disabling just moves suffices by default):

```bash
bin/qmx check src/ --report=git:staged --disable-rule=architecture.membership-change --disable-rule=architecture.new-declaration
```

When rolling back the CLI, remove these selectors and any configuration for
the two rules at the same time. Earlier versions reject unknown rules.

## Changed lines

For `--report=git:…`, text and summary append `[new]` to findings on added
or replaced lines. JSON adds `changed: true` to the corresponding records.
For example, adding a second forbidden dependency on line 10 can make
both lines 9 and 10 exceed a baseline limit. Only line 10 gets the marker.
The marker has no effect on selection, severity, ranking or exit status.

The marker describes the precise primary location. A formatting edit can
mark an existing problem, and changing another file can introduce a problem
on an untouched line. Declaration hints, related locations and configuration
errors never establish a match.

A new declaration can have a precise site. A move always points to the
current declaration for context, even when that line changed. Missing line
evidence alone does not make the membership comparison incomplete.

Analysis reads the working files even for `staged` and historical ranges.
If the analysed bytes differ from the right side of the diff, the file gets
no markers. This can happen after partial staging or line-ending conversion.
Binary patches, unavailable Git evidence and files with bare CR line breaks
can also lack markers. An absent marker gives no information about the age
of a finding.

## --report-strict

For [forbidden routes](../rules/architecture/reachability.md#forbidden-reach), strict mode selects the file containing the edge entering the target group. Changing only the exit or an intermediate file can leave the report empty. Run a full check to see a new exit even if the entry stayed unchanged.

Strict mode limits file-scoped findings to changed files and removes
namespace/project widening. Declared project-scoped findings, including
class-cycle summaries, remain. Class-cycle sites, layer violations, internal access, contract leaks and group cycles follow their source file:

```bash
bin/qmx check src/ --report=git:main..HEAD --report-strict
```

---

## Scope syntax

The `--report` option accepts scope expressions:

An empty range endpoint becomes `HEAD` before ref validation: `git:..main` means
`HEAD..main`, and `git:main..` means `main..HEAD`. Diff uses repository-root paths
through `--no-relative`, so a subdirectory invocation does not change their meaning.
Git 2.28 with this flag is required; flag refusal reports that requirement without
a second version probe.


| Expression                 | Meaning                                      |
| -------------------------- | -------------------------------------------- |
| `git:staged`               | Files staged for commit                      |
| `git:main..HEAD`           | Files changed between main and HEAD          |
| `git:HEAD`                 | Tracked working files compared with HEAD     |
| `git:origin/develop..HEAD` | Files changed between remote branch and HEAD |
| `git:abc1234..HEAD`        | Files changed since a specific commit        |

---

`git:HEAD` needs temporary space for one private copy of the Git index
outside both the checkout and the directory containing the index. If you
set `GIT_INDEX_FILE`, put the index in its own subdirectory or set PHP's
`sys_temp_dir` to a separate directory. This keeps Git from refreshing the main index during
comparison. Git can still update shared file timestamps in split-index mode.
If the copy cannot be prepared, the command exits with code 3.

## Example workflows

### Local development

```bash
# One-time setup
bin/qmx hook:install

# Now every commit is checked automatically
git add src/Service/UserService.php
git commit -m "refactor: simplify UserService"
# Qualimetrix runs automatically on staged files, blocks commit if errors found
```

### Pull request review

```bash
# On your feature branch, check against main
bin/qmx check src/ --report=git:main..HEAD

# Strict mode: changed-file findings plus declared project-scoped findings
bin/qmx check src/ --report=git:main..HEAD --report-strict

# With JSON output for CI
bin/qmx check src/ --report=git:main..HEAD --format=json --no-progress
```

### CI pipeline (GitHub Actions)

```yaml
- uses: actions/checkout@v5
  with:
    fetch-depth: 0 # the comparison needs the base branch

- name: Run Qualimetrix
  run: vendor/bin/qmx check src/ --report=git:origin/main..HEAD --format=sarif --no-progress > results.sarif

- name: Upload SARIF
  uses: github/codeql-action/upload-sarif@v3
  if: always()
  with:
    sarif_file: results.sarif
```

### CI pipeline (GitLab CI)

```yaml
code_quality:
  variables:
    GIT_DEPTH: 0
  script:
    - git fetch origin main:refs/remotes/origin/main
    - vendor/bin/qmx check src/ --report=git:origin/main..HEAD --format=gitlab --no-progress > gl-code-quality-report.json
  artifacts:
    reports:
      codequality: gl-code-quality-report.json
```

**See also:**

- [Baseline](baseline.md) — accept what is there now and fail only on new or worse findings
- [`hook:install`](cli-options.md#hookinstall) — run the check before every commit
