# AGENTS.md — Guide for AI Agents

**Qualimetrix** — a CLI tool for static analysis of PHP code

---

## Language Policy

The repository language is **English**. All commits, documentation, code comments, docblocks, CLI output strings, and any other text must be written in English. Do not use any other language.

## Required Reading

Before work, read [Architecture](docs/ARCHITECTURE.md) and the documents of the
affected `src/` directory: its `AGENTS.md`, or its README with the Definition of
Done if it still has one, and its decisions file whenever there is one.
Repository-wide decisions are in [`docs/DECISIONS.md`](docs/DECISIONS.md). Before
implementing a component, check related interfaces in [Core](src/Core/README.md).

- Writing module documents or recording a decision:
  [Module documentation](docs/internal/MODULE_DOCS.md). Do not create numbered records.
- Planning a feature: [Product vision](docs/internal/PRODUCT_VISION.md).
- Adding CLI commands or options: [CLI conventions](docs/internal/CLI_CONVENTIONS.md).
- Editing the website: [Documentation guide](website/CONTRIBUTING_DOCS.md).
- Locating a capability: [Analysis index](src/Analysis/README.md#current-leaves),
  [Reporting](src/Reporting/README.md), [Infrastructure](src/Infrastructure/README.md).
- Web sessions use `scripts/init-environment.sh` for dependencies and tools.
  Check runtime and tool requirements in `composer.json`.

## Project Structure

### Decision framework for new capabilities

Group code by subject and lifecycle; the reasons and rejected layouts are in
[Repository decisions](docs/DECISIONS.md#layout).
Name a directory for its subject. If the only common trait is a role, interface
or base class, split it by subject. Check co-change in history: a subject
change should touch its directory and adapters. Share across subjects only
what would otherwise need copying into each. Avoid empty role skeletons.

- Give every production namespace one explicit leaf owner. Never enroll future
  siblings by wildcard. `Analysis`, `Analysis\Evidence` and `Analysis\Policy`
  are navigation only: no types, state, contracts or qmx allow targets.
- Keep contracts with the module promising the behavior. Expose only exact
  types needed by named external consumers in `Contract/`. Leave private
  leaves private. A port belongs to its consumer. Only neutral primitives
  with no natural owner belong in Core, regardless of import count.
- Keep run state with its capability, record each private container reference as
  an exact composition binding, and keep declared layers separate from repository
  governance ([module boundaries](docs/DECISIONS.md#module-boundaries)).
- Group product tests by owning subject, then level, fixtures and support.
  Keep tool tests with their tool under `scripts/` or `tools/`; register each
  directory separately in PHPUnit's `Tooling` suite.

### Adapter-exclusion principle

Put delivery and composition adapters in `src/Infrastructure/`, including
feature-specific commands, handlers and hooks. Keep application policy and
capability state with their subject. Keep the HTML viewer in `html-report/`
outside PSR-4; check `box.json` separately for PHAR contents.

### Repository controls and test roots

Group `governance/` controls by the subject they guard. Register each flat
group separately in `phpunit.xml.dist` (`Governance`) and `testSuitePrefixTable()`
in `scripts/generate-modular-architecture-test-inventory.php`. For fixtures
add the `.gitignore` negation and `phpstan.neon` exclusion explicitly.
Check `\dirname(__DIR__, 2)` resolves to the repository: a wrong depth
can silently pass an assertion over an empty population.

When adding or moving a test root, recheck this list against the tree.
Search by path, name, hardcoded artifact counts and literal commands.
A green aggregate can miss an unregistered root or ship its files.

- Register development namespaces in `composer.json` `autoload-dev.psr-4`;
  only those roots get the production import ban. Check PHPStan `paths`,
  `.php-cs-fixer.dist.php`, PHPUnit suite directories and `.githooks/pre-commit`.
  Verify discovery: empty directories can pass locally and disappear in Git.
- Update `SUITES` in `scripts/phpunit-aggregate.py` and its copy in
  `scripts/phpunit-aggregate/tests/test_phpunit_aggregate.py`.
- Check the test inventory generator's `inventoryScanScope()`,
  `testSuitePrefixTable()`, `currentSuite()`, `classifyOwner()`,
  `dispositionFor()` and `targetPath()`. Justify every
  `NON_SCANNED_TEST_DIRECTORIES` exception. A root without a test-shaped
  name needs explicit suite coverage; discovery can miss it entirely.
- Check `ScratchPathsCarryRealEntropyTest::ROOTS` and other independent
  root lists. Include all configured roots and generator inputs in isolated
  project copy lists (`createIsolatedProject()`); verify the intended refusal.
- Audit `.dockerignore` and `scripts/init-environment.sh`. Each directory
  key in `TOOLING_TEST_ROOT_OWNERS` needs its own final matching exclusion.

## Key Features

When adding, changing or removing a capability, update this list and
`website/docs/llms.txt`. Agents start there and must learn from it alone
everything the tool can do. Check `bin/qmx rules` for registered IDs and the
[rules overview](website/docs/rules/index.md) for descriptions and thresholds.

- Metrics and rules: complexity, maintainability, coupling, cohesion, size,
  design, duplication, code smells, security, layer policy, forbidden routes,
  unreached declarations and dependency cycles.
- Analysis: computed metrics and health, debt and impact ranking, presets,
  parallel collection, AST caching and profiling.
- Workflow: baseline ceilings, inline directives and audits, Git reports and
  hooks, saved analyses with dependency queries,
  comparison and graph export, HTML and machine-readable reports.

## Backward Compatibility Policy

Prefer architecture and correctness to compatibility. Change outward contracts
when a cleaner design warrants it. Avoid speculative shims, aliases and
deprecation layers. Preserve internal invariants and test changes.
For each breaking change, name old and new surfaces in `CHANGELOG.md`
under `Breaking`, explain why and give consumer migration steps.
Record non-obvious decisions as [Module documentation](docs/internal/MODULE_DOCS.md) says.

## Metrics Policy

Base metrics must faithfully implement the original academic algorithm.

**Acceptable extensions** (must be documented in code docblocks AND website docs):
- Modern PHP operators absent from the original paper (e.g., `??`, `match`, `?->` for CCN)
- Scope adaptation for PHP realities (e.g., RFC including global functions)
- Graph extensions standard in modern tooling (e.g., LCOM4 method-call edges)

**Not acceptable:**
- Changing the fundamental formula without renaming the metric
- Claiming "follows the original spec" when using a different approach
- Undocumented deviations

When documenting deviations: use `!!! info "Deviation from original spec"` blocks on the website,
`> **Note:**` blocks in component READMEs that still exist, and accurate phrasing in docblocks
(e.g., "semantic interpretation of" instead of "follows the original").

## Critical Rules

### 1. Dependency Graph (DO NOT VIOLATE!)

- **Leaf capabilities** depend only on declared public contracts; sibling
  internals and taxonomy parents are not approved targets for new imports.
- **Core** contains neutral primitives only and imports nothing from the
  project outside `Core`; PHP-parser types are confined to `Core/Ast/`, and
  `Version.php` uses `Composer\InstalledVersions`. No control enforces that
  external-type boundary — a new external import in Core is a review decision
  (see `src/Core/README.md`).
- **Analysis\Run phase ports** are limited to the FileSet inspection
  participant. Graph preparation and metric derivation remain unapproved ports.
  Pass external declaration attempts explicitly to `prepareObserved`; keep
  their retry protocol out of phase registration and worker payloads.
- **Infrastructure** may depend on capabilities for delivery/composition;
  capabilities do not depend on framework adapters.
- The internal manifest is the current exact owner/visibility/import authority.
  `composer architecture:check` validates exact imports and freshness against
  `docs/internal/modular-architecture-manifest.json`. A coarse owner edge in
  generated `qmx.architecture.yaml` cannot authorize an exact import.
  Preserve one layer per owner, final `external`, `coverage: error` and
  exact composition bindings without singleton layers.

### 2. Stateless Rules, Stateful-per-file Collectors

Traverse the AST in collectors and reset them between files. Keep rules
stateless and read precomputed metrics only.

### 3. Pipeline Phase Separation

Preserve Discovery → Collection → Aggregation → RuleExecution → Reporting.
Parallelize only collection. Skip duplication and circular dependency work
when their rules are disabled. Keep traversal with DependencyModel and
preparation with Architecture and CircularDependency.

### 4. SymbolPath for Identification

Use `MetricSubject::declaration()` for exact declaration metrics and findings.
Require an exact subject for callable metrics. Use `SymbolPath` for logical
symbol, file and aggregate identities; avoid raw FQNs.

### 5. Judged File Writes

Use Core's file-target lifecycle for current report, profile, log, cache-entry,
baseline and hook-content destinations. Judge without opening the target;
claim only after input refusals; keep full writes and identity checks with Core.

Resolve with `TargetPath`, publish replacements atomically via `FileReplacement`
(null mode preserves existing permissions), stream reports with `HeldTarget`
and use its `append()` for logs. Keep identity-checked native hook removal
and backup restoration. Use the Cache codec and Core lifecycle for AST entries
without serializer exceptions. Races and platform limits accepted on purpose are
in the [file target decisions](src/Core/FileTarget/DECISIONS.md).

### 6. Anonymous Classes — Ignore

Count only named classes.

### 7. Symfony DI: Automatic Service Registration

Before changing services, read [DI](src/Infrastructure/DependencyInjection/README.md)
and [Extending the system](docs/ARCHITECTURE.md#extending-the-system).
Use Symfony autoconfiguration, autowiring and compiler passes for collectors,
formatters and stages. Keep abstract types, interfaces, visitors and helper
objects out of service scans.

- **Collectors:** implement `MetricCollectorInterface`, `DerivedCollectorInterface`
  or `GlobalContextCollectorInterface` within the owning capability.
  Extend only that capability's exact collector and rule roots.
- **Adding a new formatter:** implement `FormatterInterface` in
  `src/Reporting/Formatter/*Formatter.php` for automatic registration.
  Check `MachineReadableFormats` classification.
- **Stages:** implement `ConfigurationStageInterface` under
  `src/Analysis/Configuration/Pipeline/Stage/`.
- **YAML keys:** add a `ConfigSchema` constant and `ENTRIES` row (source
  path, result key, root type). Use the constant in consumers and handle
  the value in its owning resolver or adapter. Keep cross-owner runtime
  fields out of Configuration.
- **Rules:** name each concrete rule file `*Rule.php`; discovery and the
  registration drift check both filter by this suffix. Keep the rule and
  its `RuleOptionsInterface` implementation in the owning capability.
  Implement the executable rule contract or extend `AbstractRule`. Register
  rules lazily without autowiring in the owning configurator. Keep executable
  construction and registries internal to Finding and Infrastructure.
  Cross-owner class-string consumers may use only `RuleDefinitionInterface`
  metadata for the options class; never expose instances or factories.

### 8. Quote `@qmx-*` Tags in Documentation

A directive starts its physical comment line after whitespace and comment
decoration. An exact tag embedded in prose is refused as not at line start,
unless it is quoted. On one line, use matching runs of backticks around the
example; only whitespace, comment decoration and backticks may precede the
tag inside that span. A lone tick or unequal delimiter lengths quote nothing.

For a multiline example, use a fence of at least three backticks or tildes
after decoration. A backtick opener's suffix may contain no backtick. Close it
with the same character, at least the opener's length, and only whitespace or
the comment closer afterwards. A fence left open refuses directive-shaped
lines inside it rather than silently hiding them.

See [the canonical syntax reference](website/docs/usage/baseline.md#comment-line-grammar)
for placement, quoting and declaration reach.

### 9. Test Method Naming: `itXxx` + `#[Test]`

All PHPUnit test methods use the BDD-style `itXxx` naming and the `#[Test]` attribute. The legacy `testXxx` prefix is **not** used.

Keep normal names for providers, helpers and lifecycle hooks.

### 10. No Private Identifiers or Absolute Home Paths in Tracked Files

Keep private names, local home paths and identifiable project inventories
out of tracked files and commit messages. Describe private targets generically.
Use ignored `benchmarks/local-projects.json` and `benchmarks/local.env`
with public `.example` templates.

`scripts/check-private-leaks.sh` checks paths and inventory shapes. Name
checks silently lose coverage without `QMX_PRIVATE_TERMS` (newline-separated,
CI secret) or ignored `scripts/private-terms.local.txt`. Never commit the
denylist or echo matches; report only file and line.

## Essential Commands

Use `composer list` and `bin/qmx check --help` for the full command surface.

```bash
# Project validation
composer check          # all groups: code tests first, then PHPStan beside docs/artifacts/self
composer check:code     # what a code change invalidates: cs-check, phpstan, PHPUnit, JS tests, cross-tool
composer check:docs     # what a website change invalidates: a strict mkdocs build
composer check:artifacts # what a manifest, config or corpus change invalidates: every generated artifact
composer check:self     # what the product says about this repo: qmx ratchet + directive audit
composer check:gate     # gate end-to-end captures
composer architecture:check # exact manifest policy + generated-artifact freshness
composer docs:check     # mkdocs --strict build of website/ (broken links, nav gaps)
composer test           # PHPUnit
composer phpstan        # PHPStan level 8

# Finding equivalence between two revisions of the product
composer gate -- --reference=<git-ref>           # compare findings; GREEN 0, PARTIAL 2, RED 1, cannot-run 3, interrupted 128+signal

# What each inline @qmx directive in a tree still does (--sweep=narrow re-executes only the addressed rule; default)
bin/qmx directives src/                          # 0 clean, 2 observable inert/publishable refused, 3 bad config, 4 incomplete
bin/qmx directives src/ --sweep=full             # same verdicts, every enabled rule re-executed instead of one
composer directives:audit                        # bin/qmx directives over src/, part of check:self after selfcheck

composer directives:narrow-control                # 0 agreed, 1 disagreed, 2 population too uniform,
                                                  # 3 a run that cannot be compared, 7 an unreadable report

# Standalone archive
composer phar           # Build build/qmx.phar; needs the GitHub CLI, which fetches the pinned box

# Benchmarks (metric calibration against real projects)
composer install --working-dir=benchmarks --no-scripts
php scripts/collect-benchmark-data.php [output-file.json]
composer benchmark:check       # Regression check: health scores vs expected ranges
composer benchmark:update      # Recalibrate baseline ranges after formula changes
```

## Workflow

- Update the affected `src/` README's structure, classes and contracts. In a
  module with its own `AGENTS.md`, update that map only when a boundary, a change
  path or a trap moves, and the decisions file when a decision does.
  Record non-obvious design decisions with their module.
  Keep commits focused on one logical change.
- For `html-report/` run `composer test:js` and `composer build:js`.
- For `scripts/finding-gate*` or `finding-gate/` run `composer check:gate`.
  It runs separately on every PR and push to `main`.

### Test working directories

Run focused PHPUnit commands with paths relative to the launch directory.
`tests/bootstrap.php` creates a
`QMX_TEST_PROCESS_ROOT` per parent. Providers resolve paths before the
extension enters `<root>/cwd`; keep providers free of writes. Use
`RunsFromRepositoryRoot` for repository configuration or select a fixture
directory explicitly for relative paths. Restore cwd in class hooks.

Keep the execution window clean. Only `declared-residue.tsv` exceptions
apply there; remove stale entries after checking the union of successful
suites. Shard launch directories allow no residue. Keep bootstrap and
extensions enabled for validation. Only the parent cleans the process root.
Use separate subdirectories for new concerns. For XDG cache isolation use
`<root>/xdg-cache` mode `0700`, setting `XDG_CACHE_HOME` via `putenv()`,
`$_ENV` and `$_SERVER`. Create disposable Git repositories for product tests;
governance needs readable checkout Git data.

### Efficient validation order

1. Before review, inspect the diff and run applicable lint, style, regression
   and integration tests plus static analysis across affected consumers.
   For new or changed checks, demonstrate rejection and acceptance. Expand
   coverage when impact is unclear; run full PHPStan if you cannot identify
   all affected PHP consumers. Confirm unexpected errors in untouched files
   with `vendor/bin/phpstan analyse --debug --memory-limit=1G`
   (no result cache); use the cold result.
2. Check affected generated artifacts and test ownership early. For production
   PHP, manifest or self-analysis configuration changes, run `composer selfcheck`
   locally (exact ownership, imports and freshness before the warning ratchet).
   In `composer check`, `check:artifacts` supplies this prerequisite for
   `check:self`. Neither `check:self` alone nor direct `bin/qmx check` verifies
   the manifest. Keep the separate reference comparison below when required:
   Gate captures and PHAR parity against HEAD cannot compare product revisions.
3. Start review after focused checks pass and run full CI in parallel.
   Report scope and gaps. After fixes rerun invalidated checks and affected
   integration tests. Cover CI gaps locally, including platform-specific
   behavior and the private-term scan when configured. Run `composer check`
   locally for validation harness changes, unresolved uncertainty about
   impact or failures requiring the aggregate. Time it when the change
   could affect the eight-minute budget; measure `check:gate` separately.
4. Before merging into `main`, verify that CI tested the final PR head
   merged with the current base. Require successful `composer check` and
   Action smoke tests across the full PHP matrix, commit message checks,
   Docker, PHAR, Gate captures, benchmark and any additional required jobs.
   Check workflow triggers: a branch push or a PR targeting a feature branch
   can omit the matrix. Track deferred checks through the integration PR.
   Missing required CI blocks the merge even if local checks pass.

Subagents own focused package gates; the root orchestrator owns full aggregate
gates. For every long-running or redirected command, persist its output under
`/tmp`, wait for completion, and inspect the explicit exit code. Empty or
redirected stdout is never evidence of success.

### Adding checks

Every confirmed defect gets a regression test, at the cheapest level that
reproduces it: a unit or stage-level test, and a test that spawns processes or
builds a repository only when the defect lives in that wiring.

Anything beyond a regression test — a governance test, a gate form, a
stand, a generated artifact with a freshness check, a CI job — is added only
when it catches a harm no regression test can. Name that harm, its runtime
cost and its false-red modes in the owner's decisions file or review material; if you
cannot name the harm, do not add the check.

Do not add a permanent check whose subject is another check. Prove that a new
check bites once, with a planted defect in the change itself.

`composer check` must stay under 8 minutes on the development machine. A change
that pushes it over reclaims the time in the same change: move the cost to a
narrower group, lower the level of the expensive tests, or delete a redundant
check. Raising a timeout to absorb growth is not a fix.

When review finds a second input form that slips past a check, narrow the
check's promise to what it reliably covers and name the rest as a limitation
in its README. Do not add another form.

### Proving a rename changed nothing else

Run `composer gate -- --reference=<the commit before the change>` when changing
a channel, rule, metric key, finding field or publication. The gate compares
an external corpus, complete physical finding authority and ranking values,
all captured formats, exits, stderr, file outputs, baseline lifecycle and
named debug invocations.

Before running or changing the gate, read the [gate guide](finding-gate/README.md)
for case isolation, ownership, maps, ranking, normalization, derivation and
independent checks. Add each new channel with its own independent case,
exact `channel@level` coverage and one authoritative owner. Keep fixtures
and translated inputs inside their case; never share product source as input.
Inspect derived declarations, supply reasons and rerun
the ordinary comparison. Never hide a semantic change with an exclusion.
`PARTIAL` is insufficient. Use the preceding product revision and test
newly declared values independently. Prove comparator changes with a planted
defect once.

When changing Git or hook reports, apply the full baseline ceiling before
Git projection. Keep project baseline audit findings visible alongside
selected files. Narrow run-dependent channels may be not-compared.

### Self-Analysis: Interpreting Results

Run `bin/qmx check src/` after modifying metric collection or aggregation logic to catch regressions.

**How to interpret findings:**
- **Invariant test failure** (e.g., parent.sum ≠ Σ children): **Bug** — fix immediately, add regression test
  - Not an instance: for `size.loc`/`size.lloc`/`size.cloc` the project level counts whole files and the
    namespace level counts lines inside the `namespace` statement, so project `size.loc.sum` ≠ Σ namespaces
    is two quantities, not a broken invariant. Within the namespace tree it holds: a namespace's
    `size.loc.sum` = its own `size.loc` + its children's `size.loc.sum`.
- **Golden file test failure after intentional algorithm change**: Update expected values in `tests/Analysis/Evidence/Measurement/Integration/Aggregation/GoldenFileAggregationTest.php` after verifying new values are correct
- **Coupling findings** (high CBO, circular dependencies): **Architecture issue** — evaluate refactoring vs. threshold adjustment
- **Complexity findings** (CCN > threshold): **Code quality signal** — normal for complex algorithms, investigate only if unexpected
- **Health score regression** vs `composer benchmark:check`: May indicate **formula bug** if changes touched computed metrics

### Dogfooding: Finding Management Strategy

We analyze `src/` with `qmx.yaml` and the versioned root
`qmx-baseline.json`. The ratchet snapshot is for residual, currently accepted warnings only;
error entries still in it are [open debt](docs/DECISIONS.md#self-analysis).
Class and method model limitations use finite `@qmx-threshold` ceilings;
intentional contract popularity uses exact signal exceptions, never ratchet entries. `composer selfcheck` first checks the exact manifest and generated
architecture projection, then runs the ratchet with `--fail-on=warning`. A direct
`bin/qmx check` omits repository governance.

Resolve each new finding in this order:

1. Refactor a real quality problem, including high outgoing CBO, complexity,
   poor cohesion, duplication or excessive size. Shared code in two rules or
   commands deserves a shared subject-owned helper.
2. Use an exact exception for intentional inbound contract popularity or a
   structurally inapplicable metric. Every currently hidden finding must fit
   the stated reason, and a category selector must also fit every member it
   would enroll by construction. An exception that hides no finding is inert.
3. Where the metric mis-models a specific design but still measures a quality
   signal, keep a finite ceiling: `@qmx-threshold` for a class or method, or a
   precise warning-only ratchet entry for a namespace or project finding.
   Error-level quality findings require refactoring. Accepted quality debt needs
   a named owner and a measurable closure condition.
4. If an intended change increases an accepted magnitude, recalibrate only its
   specific ratchet entry with a reviewed reason.

Keep the `duplication.clone` exception limited to the exact Options paths
in `qmx.yaml` with declaration and metadata clones only. Refactor executable
clones; never suppress the entire Options category.

A quality signal must remain bounded. Never move it into an indefinite
`suppress_paths`, `suppress_namespaces`, or `suppress_namespace_channels`
exception. Before adding any suppression, evaluate a refactor and record why
the exception is warranted. Inline tags need a reason. Prefer a category
selector only when its reason holds for the entire category and it currently
suppresses at least one finding; otherwise use an exact selector or a finite
ceiling. A selector whose activity changes only because unrelated subjects
change needs a different model or a precise ceiling.

`composer suppression-snapshot:check` refuses every `neverMatched` suppressor
in the current self-analysis and checks the suppression composition snapshot.
An inert suppression or directive is removed in the same change that makes it
inert; judge any returned finding afresh by the order above. Run
`bin/qmx directives` for inline-directive usage. Never regenerate the full
baseline as a routine response to self-analysis drift; review a targeted
snapshot diff when an accepted residual magnitude intentionally changes.
Never use suppress-mode or legacy baselines for dogfooding.

## Changelog

For user-facing changes update `CHANGELOG.md` under `## [Unreleased]`.
Group related changes in one concise line from the user's perspective.
Use only applicable categories: Changed (including additions), Fixed,
Deprecated, Removed, Breaking. Skip internal-only changes.

**When releasing** (tagging a new version):
1. Rename `## [Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`
2. Add a fresh empty `## [Unreleased]` section above it
3. Update the comparison links at the bottom of the file
4. Commit: `chore: release vX.Y.Z`
5. Tag and push: `git tag vX.Y.Z && git push origin vX.Y.Z`
6. CI workflow (`.github/workflows/release.yml`) creates a GitHub Release automatically; its notes are the version's CHANGELOG section, install commands and a compare link to the previous tag
7. Monitor CI runs on the tag to confirm all checks pass — the release should be green

## Website Documentation

For user-facing changes update both EN and RU pages together using the
documentation guide. Keep metric Implementation notes current. When defaults
change, update the capability README if it still has one, `website/docs/rules/{group}.md` and
`website/docs/reference/default-thresholds.md` with their translations.

After documentation changes verify `composer docs:check` (strict MkDocs,
also in `composer check`). For local setup use `website/requirements.txt`
in `website/.venv` or set `QMX_MKDOCS`.
