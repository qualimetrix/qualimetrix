# Git — Git Integration for Change Analysis

## Overview

Git integration enables filtering findings to show only those related to changed files via the `--report` option.

## Components

`ChangeListing/` owns `NameStatusListing`, `NameStatusRecord`, `ChangedFile`
and `ChangeStatus` for name-status parsing and project path translation.
`Diff/Record/` holds `DiffRecord` and `DiffSide`: the raw reader creates
these values, the patch reader enriches them and `Comparison/` checks them
against the repository paths from the name-status listing.

`Base/GitBaseSource` reads previous blobs by full object ID in one
`git --no-replace-objects cat-file --batch` process. `BlobBatch` checks
framing, order and content identity. Each payload is limited to 16 MiB;
the 120-second process budget includes callbacks. A synchronous callback
can overrun the deadline before control returns. Any failure invalidates
the entire batch, including previously delivered files.

### GitClient

Wrapper around git commands for obtaining the list of changed files.

**Methods:**
- `getRoot(): AbsolutePath` — get git top-level (`git rev-parse --show-toplevel`); may differ from the project root passed to the constructor when the project sits in a git subdirectory
- `getChangedFiles(string $scope): array` — get list of changed files by scope

`GitReportOptions` selects namespace widening and supplementary evidence.
`GitScopeResolution` retains one `GitComparison` before collection.
`Comparison/MovementSources` translates each local PHP side independently.
An inbound rename retains its origin even when no old path is visible;
a copy contributes only its destination. The same parent-only request binds
analysis and report projection. Movement owns version expectations for all
its destinations, including those for which it has no usable version.
After `GitClient` resolves endpoints and translates the listing,
`GitClient::capture()` requests movement first. `GitComparison::fromPairs()`
verifies changed lines against those pairs on the same observation.
With both options off it starts no supplementary process.
For literal `HEAD`, `Comparison/WorkingIndex` supplies one private index
to the listing and its supplementary reads. The copy expires before
`GitClient` returns. Direct low-level observations require their caller to
supply the same environment. See ADR 0152 for the split-index limitation.
`Comparison/DiffEndpoints` pins revisions. `ChangedPaths` compares repository
paths before project translation. `DiffObservation` streams raw records,
metadata and line evidence in separate processes.

`Comparison/MovementPairs` takes an unrestricted raw `-M` observation for
movement. It compares present and lost PHP names with the configured
name-status listing before reading any patch. Lost names are deleted and
renamed sources minus present destinations. A failed or conflicting roster
gives `null`; `[]` means a proved empty diff. A valid roster retains raw
order, deletions, non-PHP rows and every known ID. Staged and historical
comparisons need only that raw observation.

For literal `HEAD`, an unknown regular PHP destination ID triggers one
metadata patch. Both sides of all PHP destination pairs participate,
including non-PHP sources and pairs with known IDs, to preserve rename
competition. A unique destination can gain a version only when status,
score, both paths, modes and known IDs agree. A missing or changed known
pair leaves its original facts intact. Failure leaves unresolved versions
in the roster for admission to judge. A newly established ID describes
the later read; there is no atomic snapshot across Git and collection.
Actual source bytes must match, including any generated-file exclusion
that depends on them.

`SiteCandidates` reads its own optional patch for changed lines. A non-null
movement roster requires strict pair and version agreement; line evidence
cannot fill a missing movement version. Without a roster, possible renames
require an independent unrestricted raw `-M` pass before the scoped line
patch. Only in this independent working-tree comparison may the line patch
supply a missing right ID. Collection still verifies the selected bytes.

`DiffObservation` sends `:(top,literal)<name>` for every selected name
and `:(top,exclude,literal)<name>/` for each one without a selected
descendant. This excludes unrelated children when a file becomes a
directory or vice versa. A selected ancestor can still bring in siblings
of a selected descendant. The process clears Git's literal, glob, noglob
and icase pathspec environment variables.

If the full encoded command exceeds 64 KiB, Git receives the original
names under `--literal-pathspecs`. Only when the original path operands
alone exceed 64 KiB does `ChangedPaths` request a global patch. Both budgets count a NUL
and a pointer per argument. Either fallback can read unrelated subtrees.
Selection happens before launching the patch process; a failure never
triggers a second patch. See [ADR 0152](../../../docs/adr/0152-git-changed-lines.md).
`BlobVersion` checks a requested Git blob against the exact analysis bytes.
`ReportingGitScopeQuery` reads namespaces from the working files under the
explicit project root using the captured path list. It never reruns Git.

**Supported scopes:**
- `staged` — files in staging area
- `HEAD` — uncommitted changes (working tree vs HEAD)
- `main..HEAD` — two-dot syntax (changes in current branch)
- `main...HEAD` — three-dot syntax (changes since merge-base)
- `HEAD~3` — last N commits

**Status letters.** `ChangeStatus` names `A`, `M`, `D`, `R`, `C` and `T`. `T`
is a change of the entry's type — a regular file replaced by a symlink or the
reverse — and it is an ordinary change here: the path exists, its bytes
changed, and the run reads it. What the entry became is discovery's question,
not the boundary's, and the boundary answering it by dropping the row is how a
PHP file that had replaced a symlink became invisible to `--report=git:*`.

`U` is refused: an unmerged index entry holds several versions of the file at
once and names no single change. It reaches the tool through `git:staged`
only — measured, the same conflicted repository reports `M` under `git:HEAD`.
`X` and any letter a later git adds are refused by the same branch, quoted
back by letter. Every refusal is a warning naming the path; there is no silent
way out of `NameStatusListing`.

### NameStatusListing

`GitClient` parses each `--name-status -z` stream once. `NameStatusListing`
translates the records into `ChangedFile`s. When supplementary evidence is
requested, `ChangedPaths` uses the same records with their original names.
`getChangedFiles()` resolves the Git root before preparing a private index
for `HEAD`, otherwise on the first supported status.
`GitClient` reports skipped rows once per reason. An inbound rename keeps
its destination even when the source lies outside the project.

Line attribution requests patches for accepted project PHP destinations and
the source names of their authoritative pairs. Rename detection still considers
the entire repository. Supplementary line reads filter out unsupported statuses
after pairing, including when the argument budget requires a global patch.
The initial listing and movement observation retain all statuses.

A missing or contradictory destination invalidates only its own markers.
Malformed framing invalidates the whole observation. Git can assign 100%
similarity to a permutation of lines, so an indexed rename must match the
observed blob IDs even at that score.

### NameStatusRecord

One row of `git diff --name-status -z`, holding the bytes git wrote.

The NUL-separated form is asked for rather than the textual one because the
textual one is not a format. `core.quotePath` defaults to on, so git wraps any
path holding a byte above 0x7F, a `"`, a `\` or a control character in C quotes
and escapes the bytes octally. A reader taking the row literally gets a name no
file has — and since the escaped form still looks like a path under the project
root, nothing refuses it: `--report=git:staged` used to report nothing and exit
0 for a project with a Cyrillic filename. `-z` removes the transformation
instead of inverting it; inverting it would mean carrying a second
implementation of git's quoting rules and keeping it in step with git's.

The price is that the stream is flat: a record's width is decided by its status
letter (`R` and `C` own two path fields, everything else one), so a miscount
shifts every later record. A field that is not where the format puts it stops
the walk with a `RuntimeException` rather than resynchronising — git's machine
format is a contract with the tool, so a stream this cannot walk is a broken
environment, not bad user input.

**POSIX path identity.** Literal backslashes remain filename bytes in
`RelativePath` and published paths; `back\slash.php` does not become the two
segments `back/slash.php`. Git's NUL-separated names, discovery and report/baseline
identities agree without a second separator rewrite. Unsupported names and paths
outside the captured project still retain their named refusal diagnostics.

### Diff stream format

`Diff/DiffStream` accepts arbitrary stdout chunks from one Git invocation.
`Diff/Patch/` owns textual headers, path quoting and the two hunk cursors.
`finish()` returns raw-order `DiffRecord` values, `[]` for empty output or
`null` for a refused stream. The caller must also require process success.
Each `DiffSide` carries repository-relative path bytes, a six-digit mode
and a full hexadecimal object ID when known. A missing side is distinct
from a present working file whose raw ID is all zeros.

`RawListing` and `RawHeader` read `--raw -z --no-abbrev`: a colon, two
modes, two 40- or 64-digit IDs of one width and a status, then one NUL
field per name. `A`, `M`, `D` and `T` take one name; `R` and `C` require a
three-digit similarity percentage and two names. Copies may share a source.
Unsupported statuses (including `U` and `X`), combined diffs, duplicate
destinations and broken framing refuse the observation. The separate
name-status listing retains its own warning policy.

In patch mode an extra NUL separates the records from LF-terminated
ordinary patches (`-p --full-index`, C locale, `core.quotePath=true`,
`a/` and `b/` prefixes). `PatchNames` quotes the known raw bytes to build
the entire expected `diff --git` header. Splitting on spaces would confuse
names containing spaces. `PatchSet` requires a unique claim per record,
with separate deletion and creation claims for `T`. Block order is free.
`PatchMetadata` checks modes, rename/copy fields and both text labels,
allowing a final tab separator. `PatchIndex` checks the full object IDs
and optional unchanged mode against the raw sides. Only a matched block can
supply a missing working ID. For an unscored `M` between distinct regular
modes, exactly the two expected mode lines and no other fields or content
allow the known left ID as a candidate. This supplies no changed lines.
Binary markers and contradictory blocks cannot prove a new version, even
when the metadata pass itself now has a raw right ID. Missing, ambiguous
or repeated claims refuse the stream.

Both passes require LF termination through the last line and a complete
set of claims. In metadata mode `PatchBlock` skips hunk coordinates and
counts. A matching index and labels can therefore supply a candidate even
when the line pass rejects the coordinates. Collection must still verify
the source bytes. A binary deletion or creation in a `T` pair prevents
metadata from proving its version. The line pass can still attribute a
text creation after a binary deletion; a binary creation supplies no lines.

With line collection enabled, `PatchHunks` advances two `HunkCursor`s,
checks equal unchanged gaps and exact counts, and handles the C-locale
missing-newline notice. Malformed hunk framing refuses the stream.
`addedLines` holds coalesced inclusive right-side intervals for `+` lines
in regular files. An empty list means no additions (including a proved
pure rename or mode change); `null` means unavailable or not requested.
Binary, symlink, gitlink and absent right sides have no line attribution.
Each raw field or metadata line is bounded at 64 KiB, with up to eight
extended header lines per block. Inside hunks only the body indicator
survives chunk boundaries. Storage scales with records and intervals.

### GitRepositoryLocator

Locates the `.git` directory for the current repository. Used by hook commands
(`hook:install`, `hook:status`, `hook:uninstall`) to find the hooks directory.

**Strategy:**
1. Primary: `git rev-parse --git-dir` (handles regular repos, worktrees, bare repos)
2. Fallback: manual directory traversal (when git is not in PATH or `proc_open` is unavailable)

**Methods:**
- `findGitDir(AbsolutePath $workingDir): ?AbsolutePath` — locate `.git` from an explicit root
- `findHooksDir(AbsolutePath $workingDir): ?AbsolutePath` — locate hooks from that root

The sole hook delivery boundary captures effective cwd once after Application
applies `--working-dir` and passes it explicitly. The locator has no ambient cwd
fallback; nullable results still mean no repository was found.

### GitScopeParser

Parses strings in format `git:staged`, `git:main..HEAD` into a `GitScope` object.

**Methods:**
- `parse(string $scope): ?GitScope` — parse scope string
- `isValid(string $scope): bool` — check scope validity

### ReportingGitScopeQuery

The Infrastructure adapter for Reporting's
`GitScopeQueryInterface` and `--report=git:...` finding projection.

**Behavior:**
- Resolves changed PHP paths and their declared namespaces for Reporting
- By default includes parent namespaces when a changed file declares one
- Indexes every namespace declaration in a changed PHP file, including multiple bracketed blocks
- Uses `lstat` and does not read namespace source through file links
- `--report-strict` requests no namespace/project widening of file-scoped findings
- Keeps declared project-scoped findings independently of changed files in both modes; this currently includes `architecture.circular-dependency` cycle findings and `architecture.view-refinement` errors. `architecture.layer-violation` and `architecture.internal-access` are source-file findings
- Keeps file-scoped findings located in changed files. In non-strict mode also keeps namespace findings in changed namespaces and ancestors even when their location names another file, and location-free project findings when changed PHP files are nonempty.

Diff paths use `--no-relative` from the captured repository context. Empty range
endpoints become `HEAD` before reference validation. A refusal of this flag names
the Git 2.28 requirement; there is no separate version probe. See the
[Git reporting guide](../../../website/docs/usage/git-integration.md).

## Use Cases

| Scenario      | --report        | Description                                                           |
| ------------- | --------------- | --------------------------------------------------------------------- |
| Full analysis | (not specified) | Analyze everything, show all findings                                 |
| Pre-commit    | git:staged      | Full analysis, show staged-file and declared project-scoped findings  |
| PR review     | git:main..HEAD  | Full analysis, show changed-file and declared project-scoped findings |

## CLI Options

| Option             | Description                                                                                                     |
| ------------------ | --------------------------------------------------------------------------------------------------------------- |
| `--report=<scope>` | Which findings to show in the report                                                                            |
| `--report-strict`  | Changed-file findings plus declared project-scoped findings, including architecture cycles and layer violations |

## Examples

```bash
# Pre-commit: show staged-file and declared project-scoped findings
bin/qmx check src/ --report=git:staged

# PR review: show changed-file and declared project-scoped findings
bin/qmx check src/ --report=git:main..HEAD

# Strict mode: changed-file and declared project-scoped findings
bin/qmx check src/ --report=git:main..HEAD --report-strict

# Combined with baseline
bin/qmx check src/ --report=git:main..HEAD --baseline=baseline.json
```

## Pre-commit Hook Integration

`GitRepositoryLocator` is all this module lends the hook commands: the hook
itself is generated by `Qualimetrix\Infrastructure\Console\Hook\PreCommitHook`,
which belongs to Console because its text is a CLI invocation and changes for
CLI reasons. Install it with `qmx hook:install`; a hook written by hand looks
like this:

```bash
#!/bin/bash
# .git/hooks/pre-commit

bin/qmx check --report=git:staged --format=text

if [ $? -ne 0 ]; then
    echo "Qualimetrix found issues in staged files"
    exit 1
fi
```

## Two ways of running git, on purpose

`GitClient` uses Symfony Process; `GitRepositoryLocator` uses `proc_open`. The
split is deliberate, and one support carries it: `GitClient` reports git's own
error text. A command carrying a user-supplied scope runs through `diff()`,
which relays git's stderr in a `GitScopeRefusedException` — an
`InvalidArgumentException`, so the CLI's ladder reads it as exit 3. `askGit()`
asks one short question, discards stderr and reads a single pipe safely; it has
no such message to build.

`exec()` is the other half of that split and keeps its `RuntimeException`: it
runs only commands with no user input in them (`rev-parse --show-toplevel`), so
a failure there really is the tool's problem and really is an internal error.
Routing a `git diff` through it was how `--report=git:HEAD` in a repository
with no commits reached the user as a Symfony Process dump titled "Internal
error" with exit 1.

One support this section used to claim does not hold: `assertInsideWorkTree()`
reads `isSuccessful()` and stdout, and needs no stderr at all.
`commitId()` does read stderr, but only to relay it — never to
decide anything. It once ran `rev-parse` with `--quiet` and classified on what
survived the flag, and that axis turned out not to exist. Measured over
eighteen forms of refusal in this repository, `LC_ALL=C`: every failure of
`git rev-parse --verify` exits 128, so the code says nothing; and under
`--quiet` the stderr left behind is empty for a plain typo, for a reflog
position git cannot walk (`HEAD@{999}`) and for a *damaged* reflog alike,
while a revision dereferencing to a tree (`HEAD^{tree}`) keeps its `error:`
line. Neither signal separates the user's mistake from a broken repository —
and which cases fall silent is a property of the flag, not of git: `--quiet`
was itself buggy for `@{u}` before git 2.41.

Dropping `--quiet` dissolves the question rather than answering it. All
eighteen forms then carry git's own sentence — `log for 'HEAD' only has 1
entries` for the walked-off position, `log for HEAD is empty` for the damage,
`loose object … is corrupt` for the unreadable one — and every refusal is
raised as `UnresolvedGitReferenceException` quoting it verbatim, so a bad
scope is an input refusal whatever went wrong behind it. Nothing parses that
text, so no locale and no git version can move a verdict; the quote itself is
left in whatever language the user's environment gives git, because relaying
it is all this does. The only refusal without a quote is the empty revision,
caught before git is asked — and the one branch that then has to suppress the
`git:` tail is what keeps the colon from dangling, so it carries its own test
rather than waiting for an input that never arrives.

`GitProcessAvailability` is the single native-process capability check. A
Git scope has no fallback: `GitClient` throws `GitUnavailable`, a Core
environment-marker failure, before constructing Symfony Process. Console
reports exit 3 and advises removing the Git scope or enabling `proc_open`.
`GitRepositoryLocator` instead keeps its directory traversal for hook
install/status/uninstall. That fallback cannot observe `core.hooksPath`.

## What `validateScope()` has to cover

The set of scope shapes validated before analysis has to equal the set that
reaches git, or the difference surfaces as a failed command instead of a
refusal — and a failed command is classified as a bug in this tool. Two shapes
used to fall in that gap: `HEAD`, which returned from validation unchecked and
then failed in a repository before its first commit, and a range of three or
more endpoints (`t1..t2..HEAD`), whose parts each resolve while the range as a
whole does not. `staged` pins the HEAD commit or, for a symbolic branch
whose ref is absent, Git's empty tree ID in the repository's object format.
An unreadable existing commit fails validation.

Together with the `diff()` refusal above, this is fail-closed in both
directions: validation is meant to leave nothing for the backstop to catch, and
the backstop still refuses as input rather than as a bug when something reaches
it — a repository damaged between the two commands is the only measured way in.

## Diagnostics need a logger the container supplies

Rows dropped at the git boundary are the only record that the analysed set is
smaller than the changed set, so they are PSR-3 `warning`s: one per reason, each
naming the measured fact rather than a diagnosis of it. A row whose path does
not resolve inside the project root, an unmerged entry and a status letter
this build does not know are three
different facts and say so separately.

`GitScopeResolver` supplies `GitClient` with the run's `DelegatingLogger`
when capturing the listing. `ReportingGitScopeQuery` uses the same logger
to warn about line candidates outside those frozen paths. Both services
default to a silent `NullLogger` when constructed directly.

The timeout is the second support that does hold, and it cuts both ways.
Process applies 60 s to every call by default, so a git that hangs is bounded.
The same default is also a ceiling: `git diff --name-status` over a large range
in a consumer's repository is aborted at 60 s, and what surfaces is a
`ProcessTimedOutException` carrying no git stderr rather than the wrapped
failure above. `askGit()`, bounded by nothing, has no such failure mode — it
trades this one for hanging instead.

Neither client builds a shell command. `exec()` takes an argument vector, so a
ref or range reaches git as one literal argument; where Symfony falls back to a
shell of its own — a `--enable-sigchild` build, or an array `proc_open` that
failed — it quotes each element itself. That matters because a range is user
input from `--report=git:...` and git accepts refnames holding `;`, `|`, `&`,
`$(` and `>`; quoting them was previously `escapeshellarg`'s job at each call
site, and is now nobody's.

Symfony Process is therefore a production dependency. It once was not, and
every git scope died with a class-not-found on the phar and on `--no-dev`
installs while the dev-graph suite stayed green.
`governance/DeclaredDependencies/` refuses that statically;
`governance/DistributedPackage/GitScopeWorksFromTheDistPackageTest` and the
phar job's git-scope step refuse it by running the thing.

## Definition of Done

- `GitClient` with support for all scope formats (staged, HEAD, two-dot, three-dot)
- `GitScopeParser` parses git:... syntax
- `ReportingGitScopeQuery` resolves git scope for Reporting finding projection
- CLI option `--report` works
- `--report-strict` disables parent namespaces
- Pre-commit hook example works
- Unit tests with real git repo
- End-to-end integration test


## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.
