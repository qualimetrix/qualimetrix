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
- For all plan work, task selection, follow-ups and session handoffs:
  [Planning](docs/internal/PLANNING.md). On resume, start with
  [Execute and revise](docs/internal/PLANNING.md#execute-and-revise).
- To trace consumers, test an architecture policy or explain a green check:
  [Investigate with QMX](docs/internal/SELF_ANALYSIS.md#investigate-with-qmx).
- Adding CLI commands or options: [CLI conventions](docs/internal/CLI_CONVENTIONS.md).
- Editing `manual/` or the website: [Documentation guide](website/CONTRIBUTING_DOCS.md).
- Locating a capability: [Analysis index](src/Analysis/README.md#current-leaves),
  [Reporting](src/Reporting/README.md), [Infrastructure](src/Infrastructure/README.md).
- Web sessions use `scripts/init-environment.sh` for dependencies and tools.
  Check runtime and tool requirements in `composer.json`.

## Project Structure

### Decision framework for new capabilities

Group code by subject and lifecycle; the reasons and rejected layouts are in
[Repository decisions](docs/DECISIONS.md#layout).
Before isolating a submodule, identify the dependency to forbid or the
internal API to protect. Apply the [boundary criteria](docs/DECISIONS.md#module-boundaries).
Name a directory for its subject. If the only common trait is a role, interface
or base class, split it by subject. Check co-change in history: a subject
change should touch its directory and adapters. Share across subjects only
what would otherwise need copying into each. Avoid empty role skeletons.

- Give every production namespace one explicit leaf owner. Never enroll future
  siblings by wildcard. `Analysis`, `Analysis\Evidence` and `Analysis\Policy`
  are navigation only: no types, state, contracts or qmx allow targets.
- Keep contracts with the module promising the behavior. Prefer a narrow
  `Contract/` namespace. Review each export's future reach. Leave private
  leaves private. A port belongs to its consumer. Only neutral primitives
  with no natural owner belong in Core, regardless of import count.
- An internal type may stay in `Contract/` when a public signature carries it,
  including through nested values or typed collections. Trace carriers,
  downstream property reads and PHPDoc-only transfers separately. Keep implementation
  helpers with their subject outside `Contract/`.
- Keep run state with its capability. List private service targets in `wiring`;
  review actual container operations separately.
- Group product tests by owning subject, then level, fixtures and support.
  Keep tool tests with their tool under `scripts/` or `tools/`; register each
  directory separately in PHPUnit's `Tooling` suite.

### Adapter-exclusion principle

Put delivery and composition adapters in `src/Infrastructure/`, including
feature-specific commands, handlers and hooks. Keep application policy and
capability state with their subject. Keep the HTML viewer in `html-report/`
outside PSR-4; check `box.json` separately for PHAR contents.

### Repository controls and test roots

Group `governance/` controls by the subject they guard. Before adding, moving
or renaming a test root, a `governance/` group or a fixture directory, read
[Test roots](docs/internal/TEST_ROOTS.md): a missed registration passes locally
and silently drops the tests or ships their files. In every governance test check
that `\dirname(__DIR__, 2)` resolves to the repository: a wrong depth can
silently pass an assertion over an empty population.

## Key Features

When adding, changing or removing a capability, update this list and
`manual/llms.txt`. Agents start there and must learn from it alone
everything the tool can do. Check `bin/qmx rules` for registered IDs and the
[rules overview](manual/rules/index.md) for descriptions and thresholds.

- Metrics and rules: complexity, maintainability, coupling, cohesion, size,
  design, duplication, code smells, security, layer policy, contract leaks, forbidden routes,
  unreached declarations and dependency cycles.
- Architecture: match one type by `class(FQN)` in layer and entry point
  patterns, their exclusions and layer `exposes`. Require physical directories,
  PHP coverage and permitted layers per view with `required_roots`. Audit
  exact file exemptions with `required_root_exceptions`. Use `require_use`
  to check selected `allow` directions for internal static references and stale reserves.
- Named namespace limits and unmatched selector audits: `coupling.cbo` and
  `coupling.ce` under `namespace.limits`. Set `namespace.selection` to `all`
  or `named`; remove an inherited pair with `false`. Inspect Ce, CBO and distance decisions
  with `baseline:explain ns:NAME [--channel=ID] [--format=text|json]`.
- Analysis: computed metrics and health, debt and impact ranking, presets,
  parallel collection, AST caching and profiling.
- `check --strict-policy`: require configured project obligations, reject scope and policy overrides, and report missing evidence.
- Workflow: baseline ceilings, inline directives and audits, Git reports and
  hooks, a built-in manual (`qmx man`), opt-in saved analyses (`check --snapshot`
  or `snapshot:create`), offline validation (`snapshot:validate ID`), fixed metric lookup
  and ranking (`snapshot:metrics:show`, `snapshot:metrics:rank`, including distinct
  consumer layers and marked directions), dependency queries,
  group cycle cut proposals, comparison and graph export, HTML and machine-readable reports.
  Use `snapshot:batch ID` for summaries, direct dependencies and metrics in one
  offline read. Keep publications immutable. Use `snapshot:validate ID` to
  check the full payload and indexes before relying on fixed query answers.

## Backward Compatibility Policy

Prefer architecture and correctness to compatibility. Change outward contracts
when a cleaner design warrants it. Avoid speculative shims, aliases and
deprecation layers. Preserve internal invariants and test changes.
For each breaking change, name old and new surfaces in `CHANGELOG.md`
under `Breaking`, explain why and give consumer migration steps.
Record non-obvious decisions as [Module documentation](docs/internal/MODULE_DOCS.md) says.

## Metrics Policy

Base metrics must faithfully implement the original academic algorithm. Before
adding a metric, changing a formula or its scope, or describing its algorithm in
docblocks or docs, read [Metrics policy](docs/internal/METRICS_POLICY.md). Only
listed kinds of deviation are acceptable, each documented in code and on the
website; a changed fundamental formula needs a new metric name.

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
- Edit the authored `qmx.architecture.yaml` for owners, directions, exports,
  internal boundaries and service access. Keep one layer per owner in `default`,
  final `external` excluding the project and `coverage: error`. Update `api`
  and check `membership` for a new owner. Keep namespace refinement and cycle
  marks in `qmx.yaml`. Follow [Self-analysis](docs/internal/SELF_ANALYSIS.md)
  before changing permissions. Never derive them from observed imports.

### 2. Stateless Rules, Stateful-per-file Collectors

Traverse the AST in collectors and reset them between files. Keep rules
stateless and read precomputed metrics only.

### 3. Pipeline Phase Separation

Preserve Discovery → Collection → Aggregation → RuleExecution → Reporting.
Parallelize only collection. Skip duplication and circular dependency work
when their rules are disabled. Keep traversal with DependencyModel and
preparation with Architecture and CircularDependency.

When changing Git or hook reports, apply the full baseline ceiling before
Git projection. Keep project baseline audit findings visible alongside
selected files. Narrow run-dependent channels may be not-compared.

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

Before changing services or adding a collector, rule, formatter, configuration
stage or YAML key, read
[Registering components](src/Infrastructure/DependencyInjection/README.md#registering-components)
and [Extending the system](docs/ARCHITECTURE.md#extending-the-system). Use Symfony
autoconfiguration, autowiring and compiler passes for collectors, formatters and
stages. Register rules lazily, without autowiring. Never enroll a capability by
wildcard.

### 8. Quote `@qmx-*` Tags in Documentation

An unquoted directive tag in a PHP comment is executed or refused, even in an example.
Quote it: on one line, put it first inside a backtick span with equal delimiter
runs; for several lines, use a closed fence of at least three backticks or tildes.
See [the canonical syntax reference](manual/usage/baseline.md#comment-line-grammar)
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
composer check:artifacts # verify generated artifacts after config or corpus changes
composer check:self     # what the product says about this repo: qmx ratchet + directive audit
composer check:gate     # gate end-to-end captures
composer selfcheck      # native architecture rules and warning ratchet on src/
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

### GitHub publication

Before publishing any issue, comment or PR, follow the
[publication checks](docs/internal/PLANNING.md#publish).

Report critical or security-sensitive findings privately to the user immediately;
do not publish them. For any other confirmed bug outside the task, immediately search GitHub
issues for the same defect. Add new evidence to an existing report or open one
if none exists. Include the affected revision and environment, minimal steps to
reproduce, expected and actual results, impact and sanitized evidence. Share
the issue link with the user and keep the fix out of the current change.

### Test working directories

Run focused PHPUnit commands with paths relative to the launch directory. Keep
bootstrap and extensions enabled for validation. Before writing a test or
provider that touches files, the working directory, the environment or Git, read
[Test working directories](docs/internal/TEST_WORKING_DIRECTORIES.md).

### Efficient validation order

Start with `php -l` and `vendor/bin/phpunit <relative-test-path>` for PHP,
`composer test:js` for `html-report/`, `composer docs:check` for `manual/`
or `website/`, and the affected governance tests for test roots or packaging.
Run the applicable wider checks below afterwards.

1. Before review, inspect the diff and run applicable lint, style, regression
   and integration tests plus static analysis across affected consumers.
   For new or changed checks, demonstrate rejection and acceptance. Expand
   coverage when impact is unclear; run full PHPStan if you cannot identify
   all affected PHP consumers. Confirm unexpected errors in untouched files
   with `vendor/bin/phpstan analyse --debug --memory-limit=1G`
   (no result cache); use the cold result.
2. Check affected generated artifacts and test ownership early. For production
   PHP or self-analysis configuration changes, run `composer selfcheck` locally.
   When changing a boundary, exercise both directions and a missing assignment
   with `architecture:test-policy` and verify the full `src/` scan.
   Keep the separate reference comparison below when required:
   Gate captures and PHAR parity against HEAD cannot compare product revisions.
3. Start review after focused checks pass.
   Report scope and gaps. After fixes rerun invalidated checks and affected
   integration tests. Cover CI gaps locally, including platform-specific
   behavior and the private-term scan when configured. Run `composer check`
   locally for validation harness changes, unresolved uncertainty about
   impact or failures requiring the aggregate. Time it when the change
   could affect the eight-minute budget; measure `check:gate` separately.
4. Once review passes and any fixes are verified, automatically open or update
   the task's GitHub PR against `main` unless the user specifies otherwise.
   If the task uses an integration branch, target it with each stage PR.
   Open the integration PR into `main` once all stages have merged.
5. Before merging into `main`, verify that CI tested the final PR head
   merged with the current base. Require successful `composer check` and
   Action smoke tests across the full PHP matrix, commit message checks,
   Docker, PHAR, Gate captures, benchmark and any additional required jobs.
   Check workflow triggers: a branch push or a PR targeting a feature branch
   can omit the matrix. Track deferred checks through the integration PR.
   Missing required CI blocks the merge even if local checks pass.
6. Once required reviews and checks for the agreed target branch pass,
   merge the verified PR into that branch at the checked head SHA
   without waiting for another prompt unless the user asked to stop earlier.
   Never bypass branch protections. Watch CI through completion on both the PR
   and the merge commit. Investigate failures, repeat affected checks and review
   after fixes, and report the PR link, CI outcome and any unresolved blockers.

Subagents own focused package gates; the root orchestrator owns full aggregate
gates. For every long-running or redirected command, persist its output under
`/tmp`, wait for completion, and inspect the explicit exit code. Empty or
redirected stdout is never evidence of success.

### Adding checks

Every confirmed defect gets a regression test, at the cheapest level that
reproduces it: a unit or stage-level test, and a test that spawns processes or
builds a repository only when the defect lives in that wiring.

Before adding any other check (governance test, gate form, stand,
freshness-checked artifact, CI job), widening one, or slowing `composer check`, read
[Adding checks](docs/internal/ADDING_CHECKS.md).

### Proving a rename changed nothing else

Before changing a channel, rule, metric key, finding field or publication, or
running or changing the gate, read the [gate guide](finding-gate/README.md). After
such a product change, run `composer gate -- --reference=<the commit before the
change>`. `PARTIAL` is insufficient.

### Self-Analysis

Run `bin/qmx check src/` after modifying metric collection or aggregation logic to catch regressions.

Before reacting to a self-analysis finding, an aggregation invariant or
golden-file failure or a benchmark health regression, and before adding or changing
any suppression, `@qmx-threshold`, exception or `qmx-baseline.json` entry, read
[Self-analysis](docs/internal/SELF_ANALYSIS.md). Refactor first; never
regenerate the full baseline to clear a finding.

## Changelog

For user-facing changes update `CHANGELOG.md` under `## [Unreleased]`.
Group related changes in one concise line from the user's perspective.
Use only applicable categories: Changed (including additions), Fixed,
Deprecated, Removed, Breaking. Skip internal-only changes.

Before preparing or tagging a release, read [Releasing](docs/internal/RELEASING.md).

## Website Documentation

For user-facing changes update both EN and RU pages together using the
documentation guide. Keep metric Implementation notes current. When defaults
change, update the capability README if it still has one, `manual/rules/{group}.md` and
`manual/reference/default-thresholds.md` with their translations.

After documentation changes verify `composer docs:check` (strict MkDocs,
also in `composer check`). For local setup use `website/requirements.txt`
in `website/.venv` or set `QMX_MKDOCS`.
