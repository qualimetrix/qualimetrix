# Default Thresholds Reference
<!-- man: guide default-thresholds -->

This page lists the default thresholds for every rule in Qualimetrix. For higher-is-worse metrics, a value at or above the **warning** boundary reports a warning; at or above the **error** boundary it reports an error. Lower-is-worse rules use the opposite direction. Health scores and [computed metrics](health-scores.md) do not fire on the boundary itself: a value equal to it is accepted.

## Complexity Rules

Rules that measure how hard code is to understand and test.

| Rule                  | ID                     | Level       | Warning | Error | Scope            |
| --------------------- | ---------------------- | ----------- | ------- | ----- | ---------------- |
| Cyclomatic Complexity | `complexity.ccn`       | Method      | 10      | 20    | Method           |
| Cyclomatic Complexity | `complexity.ccn`       | Class (max) | 30      | 50    | Class            |
| Cognitive Complexity  | `complexity.cognitive` | Method      | 15      | 30    | Method           |
| Cognitive Complexity  | `complexity.cognitive` | Class (max) | 30      | 50    | Class            |
| NPath Complexity      | `complexity.npath`     | Method      | 200     | 1000  | Method           |
| NPath Complexity      | `complexity.npath`     | Class (max) | 500     | 1000  | Class (disabled) |
| WMC                   | `complexity.wmc`       | -           | 50      | 80    | Class            |

**Cyclomatic Complexity** counts decisions plus one. CCN 10 means nine counted decisions. Feasibility and test coverage require separate evidence.

**Cognitive Complexity** adds control-flow increments, including nesting penalties.

**NPath Complexity** models path combinations. Conditions may rule out some combinations at runtime.

**WMC (Weighted Methods per Class)** sums method CCN. Compare the number of contributing methods and the largest contribution.

## Size Rules

Rules that check if classes and namespaces are too large.

| Rule           | ID                    | Warning | Error | Scope     |
| -------------- | --------------------- | ------- | ----- | --------- |
| Method Count   | `size.method-count`   | 20      | 30    | Class     |
| Class Count    | `size.class-count`    | 15      | 25    | Namespace |
| Property Count | `size.property-count` | 15      | 20    | Class     |

## Design Rules

Rules that check class design and inheritance structure.

| Rule                    | ID                              | Warning    | Error      | Scope |
| ----------------------- | ------------------------------- | ---------- | ---------- | ----- |
| LCOM                    | `cohesion.lcom`                 | 3          | 5          | Class |
| NOC                     | `design.noc`                    | 10         | 15         | Class |
| DIT                     | `design.dit`                    | 4          | 6          | Class |
| Parameter Type Coverage | `design.type-coverage.param`    | 80 (below) | 50 (below) | Class |
| Return Type Coverage    | `design.type-coverage.return`   | 80 (below) | 50 (below) | Class |
| Property Type Coverage  | `design.type-coverage.property` | 80 (below) | 50 (below) | Class |

**LCOM (Lack of Cohesion of Methods)** counts connected components in the method graph. Check which methods each component contains.

**NOC (Number of Children)** counts distinct direct subclass names in the analyzed graph.

**DIT (Depth of Inheritance Tree)** counts parent links. An incomplete chain gives a lower bound.

**Type Coverage** measures the percentage of typed declarations. Unlike most rules, violations are reported when values fall **below** the threshold.

## Coupling Rules

Rules that check how tightly classes and namespaces are connected to each other.

| Rule                          | ID                                       | Warning            | Error | Scope     |
| ----------------------------- | ---------------------------------------- | ------------------ | ----- | --------- |
| CBO                           | `coupling.cbo`                           | 14                 | 20    | Class     |
| CBO (off by default)          | `coupling.cbo`                           | 14                 | 20    | Namespace |
| Ce (off by default)           | `coupling.ce`                            | 14                 | 20    | Class     |
| Ce (off by default)           | `coupling.ce`                            | 40                 | 60    | Namespace |
| Instability                   | `coupling.instability`                   | 0.8                | 0.95  | Class     |
| Instability                   | `coupling.instability`                   | 0.8                | 0.95  | Namespace |
| Distance                      | `coupling.distance`                      | 0.3                | 0.5   | Namespace |
| ClassRank                     | `coupling.class-rank`                    | 5                  | 10    | Class     |
| Unmatched framework namespace | `coupling.unmatched-framework-namespace` | — (warning, fixed) | —     | Project   |
| Unmatched CBO limit           | `coupling.unmatched-cbo-limit`           | —                  | fixed | Project   |
| Unmatched Ce limit            | `coupling.unmatched-ce-limit`            | —                  | fixed | Project   |

With [named limits](../rules/coupling.md#namespace-limits), the most specific pair applies. Other namespaces use the shared pair (14/20 for CBO and 40/60 for Ce unless configured) under `selection: all` and are skipped under `selection: named`.

**Ce** limits outgoing dependencies alone. A level runs once you write a limit for it or `enabled: true`; limits go under `class` and `namespace`, not at rule level. See [Accept popularity, limit outgoing dependencies](../rules/coupling.md#accept-popularity).

**Instability** is the outgoing share of incoming and outgoing coupling. By default, `min_afferent: 1` -- classes and namespaces with no dependents (Ca=0) are skipped. Set to `2` to also skip symbols with only one dependent. At namespace level the rule judges `coupling.instability-own` and `min_afferent` counts `coupling.ca-own`; `namespace.min_type_count` (default `3`) skips a namespace declaring fewer own classes, traits, interfaces and implementing enums.

**Distance from the Main Sequence** measures how far the sum of abstractness and instability is from one.

**ClassRank** judges `coupling.class-rank-share = coupling.class-rank * N`, in multiples of uniform rank over the distinct measured logical graph vertices. Warning 5 and error 10 are fixed share boundaries; raw PageRank probability remains a separate metric.

**Unmatched framework namespace** has no numeric threshold: it reports a `framework-namespaces` prefix that no name in the run falls under, once per prefix, at a fixed warning severity. It is an ordinary finding, so `--fail-on`, `--disable-rule` and the baseline all reach it. See [Coupling rules](../rules/coupling.md#unmatched-framework-namespace).

### CBO

CBO counts connections in both directions. Only the class check runs by default.
To restore namespace checks, set `rules.coupling.cbo.namespace.enabled: true`.
The 14/20 limits count distinct connected namespaces (`coupling.cbo-own`);
the checked namespace must declare at least three classes of its own by default.

**Preset migration.** `strict` and `legacy` now set only class CBO limits.
To retain the previous limits, set `rules.coupling.cbo.namespace` to
`{warning: 10, error: 16}` for `strict` or `{warning: 20, error: 30}` for `legacy`.
If you set only one boundary, the other defaults to its value in 14/20. For
example, with `strict` and `warning: 12`, a value of 17 now warns instead of
failing at error severity. Setting only `error: 12` with `strict` or `warning: 25`
with `legacy` is refused even when disabled because `warning` exceeds `error`.

## Maintainability Rules

These rules are **inverted**: a violation is reported when the metric falls **below** the threshold, not above it.

| Rule                  | ID                   | Warning (below) | Error (below) | Scope  |
| --------------------- | -------------------- | --------------- | ------------- | ------ |
| Maintainability Index | `maintainability.mi` | 40              | 20            | Method |

**Maintainability Index** combines CCN, statement count and Halstead volume on a 0–100 scale. The default error threshold is 20.

## Architecture Rules

Rules that detect structural problems in the dependency graph. These rules do not use numeric thresholds — they either find a structural violation or they don't.

| Rule                          | ID                                   | Severity                               | Default                                                  | Notes                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| ----------------------------- | ------------------------------------ | -------------------------------------- | -------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Circular Dependencies         | `architecture.circular-dependency`   | Error (direct) / Warning (transitive)  | enabled                                                  | Direct cycles (size 2) reported as Error; longer cycles as Warning. See [Architecture rules](../rules/architecture/index.md).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Class-cycle sites             | `architecture.cycle-edge`            | Error (pair) / Warning (otherwise)     | `report_edges: true`                                     | Follows the full component size and `direct_as_error` of [Circular Dependencies](../rules/architecture/cycles.md#cycle-edge).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Layer Violations              | `architecture.layer-violation`       | Warning (configurable)                 | enabled (no-op without declared views)                   | No numeric thresholds; only an `enabled` flag and a `severity` selector. Active only when the top-level `architecture:` YAML section declares layers. See [Architecture rules](../rules/architecture/index.md).                                                                                                                                                                                                                                                                                                                                                                                                                         |
| Internal Access               | `architecture.internal-access`       | Warning (configurable)                 | enabled for restricted surfaces                          | Allowed cross-layer reference to a class outside `exposes`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| Contract leak                 | `architecture.contract-leak`         | Warning (configurable)                 | enabled with `signature` or `strict`                     | Reference from the contract to an internal type of its own layer.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| Group cycles                  | `architecture.group-cycle`           | Warning (configurable)                 | enabled in views with `acyclic: true`                    | Each allowed use of an exposed target in a group cycle.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| Forbidden routes              | `architecture.forbidden-reach`       | Warning (fixed)                        | enabled with `forbid_reach`                              | Connected exit and entry edges.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| Unreached declarations        | `architecture.unreached-declaration` | Info (fixed)                           | disabled; requires `architecture.entry_points`           | Declarations outside all static entry paths.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Membership change             | `architecture.membership-change`     | Warning (fixed)                        | enabled for Git reports with views                       | One [layer transition](../rules/architecture/git-changes.md#membership-change) per paired declaration and view.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| New declaration               | `architecture.new-declaration`       | Info (fixed)                           | `report_new: false`                                      | One [addition](../rules/architecture/git-changes.md#new-declaration) across all views in Git reports.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| View Refinement               | `architecture.view-refinement`       | Error (fixed)                          | enabled with `refines`                                   | Containment must hold for each assigned child class.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| Unmatched Exclude             | `architecture.unmatched-exclude`     | Warning (fixed)                        | enabled                                                  | An exclusion removed no matching member.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Doubted Assignment            | `architecture.doubted-assignment`    | Info (fixed)                           | enabled                                                  | One summary per affected view.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| Layer Declaration Diagnostics | `architecture.layer-declaration`     | Per channel                            | enabled                                                  | Own `enabled`, no severity/numeric threshold; seven FilterExempt configuration errors and five ordinary Selectable channels. See [selection doors](../rules/architecture/coverage.md#layer-declaration).                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Required root                 | `architecture.required-root`         | Error (fixed)                          | enabled with `required_roots`                            | Project validator.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| Direction use                 | `architecture.direction-use`         | Error (fixed)                          | enabled with `require_use`                               | Independent project validator. Only `enabled` is configurable.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| Stale root exception          | `architecture.stale-root-exception`  | Warning (fixed)                        | enabled with `required_root_exceptions`                  | Ordinary project warning.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| Layer Overlap                 | `architecture.layer-overlap`         | Info (fixed)                           | enabled through declaration producer                     | One occurrence per reachable non-pattern pair that loses some classes.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| Unmatched Type                | `architecture.unmatched-type`        | Warning (fixed)                        | enabled through declaration producer                     | Per authored positive/exclude position; requires measured scope and a read Composer install.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Unreachable Layer             | `architecture.unreachable-layer`     | Error (fixed, not configurable)        | enabled (fires only with declared views)                 | One diagnostic per declared layer whose patterns matched zero classes **and** zero dependency-edge ends. Catches a broader pattern earlier in the order silently swallowing a later layer; counting edge ends too keeps vendor-only layers (e.g. `ClickHouseDB\**`, matched only as a dependency target) from being reported unreachable. This is a **configuration error**: it fails the run unconditionally, independent of `--fail-on`, and cannot be baselined or suppressed. The removed `unreachable_layer_severity` option no longer exists — severity is fixed. A layer declared `pending: true` is skipped by this diagnostic. |
| Pending Layer Matched         | `architecture.pending-layer-matched` | Error (fixed, not configurable)        | enabled (fires only for layers declared `pending: true`) | One diagnostic per layer declared `pending: true` — "code not written yet", the declaration that suppresses `architecture.unreachable-layer` for it — whose criteria matched at least one class or dependency-edge end after all. A match counts even when a broader layer declared earlier won every assignment, which is the case a count of assignments would miss. This is a **configuration error**: it fails the run unconditionally, independent of `--fail-on`, and cannot be baselined or suppressed. See [Architecture rules](../rules/architecture/index.md).                                                                |
| Potential Shadow              | `architecture.potential-shadow`      | Error (fixed, not configurable)        | enabled (fires only with declared views)                 | Reports non-exempt established shadow pairs in declaration order. Narrower-first patterns, a residue receiver and incomparable non-pattern precedence are exempt. Partial non-pattern loss is ordinary `architecture.layer-overlap`; complete loss is `architecture.unreachable-layer`. This configuration error cannot be suppressed or baselined.                                                                                                                                                                                                                                                                                     |
| Empty Template                | `architecture.empty-template`        | Error (fixed, not configurable)        | enabled (fires only with template layers)                | One diagnostic per template layer that expanded to zero concrete instances, or per instance named exactly in `allow` or `forbid_reach` that does not exist — silently disables the policy attached to it. Typical causes: typo in the template pattern, every candidate excluded or owned by an earlier layer, or single-segment `{var}` where `{var:**}` is needed. This is a **configuration error**: it fails the run unconditionally, independent of `--fail-on`, and cannot be baselined or suppressed. The removed `empty_template_severity` option no longer exists — severity is fixed.                                         |
| Architecture Coverage Gap     | `architecture.coverage-gap`          | Warning or Error (per `coverage` mode) | disabled (`coverage: ignore`)                            | One summary per view when `coverage` is `warn` or `error` and analysed logical classes (including isolated classes with no edges) or dependency-edge endpoints are outside every declared layer. The printed word matches the configured `coverage:` mode, but this is still a **configuration error**: whenever it fires it fails the run unconditionally, independent of `--fail-on`, and it cannot be baselined or suppressed. `coverage: ignore` remains the way to decline the diagnostic entirely.                                                                                                                                |
| Unassigned Class              | `architecture.unassigned-class`      | Warning or Error (per `mode`)          | disabled (`mode: ignore`)                                | One summary per view counting the analysed class-like declarations (classes, interfaces, traits, enums) that match no declared layer. Unlike `architecture.coverage-gap` it never counts a dependency-edge end, so vendor code the project cannot classify does not enter the number. The reported metric value is the absolute count, so a project can accept the current count in a baseline and ratchet it down. Set with its own `mode` option (CLI: `--unassigned-class-mode`).                                                                                                                                                    |

## Discovery Rules

The built-in `discovery.unmatched-exclude` rule reports on the run's own file selection: an `--exclude` value or an `exclude:` entry that matched no directory. It has no numeric thresholds.

| Channel                       | Severity                          | Default | Notes                                                                                                                                                                                                                                                                           |
| ----------------------------- | --------------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `discovery.unmatched-exclude` | Warning (fixed, not configurable) | enabled | Ordinary finding, not a configuration error: a shared configuration may legitimately name a path one repository does not have. Reported at project level, and only on a run whose paths cover the project's autoload targets (`autoload-dev` too under `include_autoload_dev`). |

## Suppression Rules

The built-in `suppression.configuration` rule reports on the run's own suppression configuration: a `suppress_paths` or `suppress_namespaces` value, global or per-rule, that names nothing this run holds. It has no numeric thresholds.

| Channel                             | Severity                          | Default | Notes                                                                                                                                                                                                                             |
| ----------------------------------- | --------------------------------- | ------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `suppression.unmatched-path`        | Warning (fixed, not configurable) | enabled | A global `suppress_paths` value matching no analysed file. Reported at project level, only on a run covering the project's autoload targets (`autoload-dev` too under `include_autoload_dev`), and never written into a baseline. |
| `suppression.unmatched-namespace`   | Warning (fixed, not configurable) | enabled | The same for `suppress_namespaces` against the namespaces the run declared.                                                                                                                                                       |
| `suppression.unmatched-rule-ledger` | Warning (fixed, not configurable) | enabled | The same for either key configured under `rules.<name>`.                                                                                                                                                                          |

## Annotation Rules

The built-in `annotation.directive` rule reports inline `@qmx-*` directives that address nothing, cannot apply, or no longer do anything. It has no numeric thresholds and reports through four channels, each its own diagnostic. See [Annotation rules](../rules/annotation.md) for the full reference and [Baseline](../usage/baseline.md#when-a-directive-is-wrong) for how directives interact with suppression and baselines.

| Channel                            | Severity                                               | Default | Notes                                                                                                                                                                                                                                                                                                                                |
| ---------------------------------- | ------------------------------------------------------ | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `annotation.unresolved-directive`  | Error (fixed, not configurable)                        | enabled | Configuration error: the directive names a channel that does not exist. Fails the run unconditionally, independent of `--fail-on`; cannot be baselined or suppressed.                                                                                                                                                                |
| `annotation.unsupported-threshold` | Error (fixed, not configurable)                        | enabled | Configuration error: `@qmx-threshold` targets a rule that declares no threshold override support. Fails the run unconditionally; cannot be baselined or suppressed.                                                                                                                                                                  |
| `annotation.invalid-threshold`     | Error (fixed, not configurable)                        | enabled | Configuration error: the `@qmx-threshold` payload itself is malformed. Fails the run unconditionally; cannot be baselined or suppressed.                                                                                                                                                                                             |
| `annotation.unused-directive`      | Warning (configurable via `unused-directive-severity`) | enabled | Ordinary finding, not a configuration error: the directive is valid but nothing it addressed fired this run. Can be baselined, dropped by the top-level `suppress_paths` or narrowed by a git scope; `suppress_namespaces` and the rule's own exclusions do not reach it. Like `duplication.clone`, no `@qmx-ignore` may address it. |

For placement, quoting and member reach, see [Inline suppression](../usage/baseline.md#inline-suppression).

## Code Smell Rules

These rules detect specific patterns that are usually bad practice. Most do not have numeric thresholds -- they either find the pattern or they don't. Two rules (Long Parameter List and Unreachable Code) use numeric thresholds.

| Rule                       | ID                                     | Warning                                            | Error             | Status                                                                                            |
| -------------------------- | -------------------------------------- | -------------------------------------------------- | ----------------- | ------------------------------------------------------------------------------------------------- |
| Constructor Over-injection | `code-smell.constructor-overinjection` | 8 params (non-VO constructors)                     | 12 params         | enabled                                                                                           |
| Data Class                 | `design.data-class`                    | WOC ≤ 33%, WMC ≤ 10                                | —                 | enabled                                                                                           |
| God Class                  | `design.god-class`                     | WMC ≥ 47, TCC < 0.33, LCOM ≥ 3, LOC ≥ 300 (3 of 4) | —                 | enabled                                                                                           |
| Boolean Argument           | `code-smell.boolean-argument`          | —                                                  | —                 | enabled (allowed_prefixes: is, has, can, should, will, did, was; flag_promoted_properties: false) |
| count() in Loop            | `code-smell.count-in-loop`             | —                                                  | —                 | enabled                                                                                           |
| Debug Code                 | `code-smell.debug-code`                | —                                                  | always            | enabled                                                                                           |
| Empty Catch                | `code-smell.empty-catch`               | —                                                  | always            | enabled                                                                                           |
| Error Suppression          | `code-smell.error-suppression`         | always                                             | —                 | enabled (allowed_functions: [])                                                                   |
| eval()                     | `code-smell.eval`                      | —                                                  | always            | enabled                                                                                           |
| exit()/die()               | `code-smell.exit`                      | always                                             | —                 | enabled                                                                                           |
| goto                       | `code-smell.goto`                      | —                                                  | always            | enabled                                                                                           |
| Superglobals               | `code-smell.superglobals`              | always                                             | —                 | enabled                                                                                           |
| Long Parameter List        | `code-smell.long-parameter-list`       | 4 params (methods, functions; VO ctor: 8)          | 6 params (VO: 12) | enabled                                                                                           |
| Unreachable Code           | `code-smell.unreachable-code`          | 1                                                  | 2                 | enabled                                                                                           |
| Unused Private             | `code-smell.unused-private`            | always                                             | —                 | enabled                                                                                           |
| Identical Sub-expression   | `code-smell.identical-subexpression`   | always                                             | —                 | enabled                                                                                           |

## Duplication Rules

Rules that detect duplicated code.

| Rule             | ID                  | Warning        | Error           | Scope |
| ---------------- | ------------------- | -------------- | --------------- | ----- |
| Code Duplication | `duplication.clone` | <50 code lines | >=50 code lines | File  |

**Code Duplication** detects duplicate code blocks. Positive defaults are `min_lines: 5`, `min_tokens: 70`, and `error: 50`. The first two admit a matching block by its greatest covered-code-line count and token count. Every admitted copy is reported with its own covered `codeLines`, unless a longer copy in the same file covers it; that copy is Warning below `error` and Error at or above it. `warning`, `threshold`, and local `@qmx-threshold` are not supported.

## Security Rules

Rules that detect potential security vulnerabilities.

| Rule                  | ID                               | Severity | Default |
| --------------------- | -------------------------------- | -------- | ------- |
| Hardcoded Credentials | `security.hardcoded-credentials` | Error    | enabled |
| SQL Injection         | `security.sql-injection`         | Error    | enabled |
| XSS                   | `security.xss`                   | Error    | enabled |
| Command Injection     | `security.command-injection`     | Error    | enabled |
| Sensitive Parameter   | `security.sensitive-parameter`   | Warning  | enabled |

**Hardcoded Credentials** detects passwords, API keys, and tokens hardcoded directly in source code.

**SQL Injection** detects superglobals used in SQL contexts without parameterized queries.

**XSS** detects unsanitized superglobals in `echo`/`print` statements.

**Command Injection** detects superglobals passed to shell execution functions without escaping.

**Sensitive Parameter** detects parameters with sensitive names missing the `#[\SensitiveParameter]` attribute.

## How to Customize Thresholds

### Using a YAML Config File

Create an `qmx.yaml` file in your project root:

```yaml
rules:
  complexity.ccn:
    callable:
      warning: 15
      error: 30
    class:
      max_warning: 40
      max_error: 60

  size.method-count:
    warning: 25
    error: 40

  coupling.cbo:
    warning: 18
    error: 25

  maintainability.mi:
    warning: 30
    error: 15
```

### Threshold Shorthand

If you want a single pass/fail cutoff where all violations are errors, use the `threshold` key instead of separate `warning`/`error`:

```yaml
rules:
  complexity.ccn:
    callable:
      threshold: 15    # equivalent to warning: 15, error: 15

  size.method-count:
    threshold: 25

  coupling.cbo:
    class:
      threshold: 18
```

This sets both `warning` and `error` to the same value, so every violation at this level is an error. Useful in CI where you want a simple pass/fail threshold. You cannot mix `threshold` with explicit `warning`/`error` keys in the same rule level.

Each type-coverage dimension is its own rule, so each takes its own bare
`threshold`:

```yaml
rules:
  design.type-coverage.param:
    threshold: 90
  design.type-coverage.return:
    threshold: 90
  design.type-coverage.property:
    threshold: 80
```

Computed metrics (health scores) also support `threshold`:

```yaml
computed_metrics:
  health.complexity:
    threshold: 50      # score below 50 → error
```

Then run the analysis with the config file:

```bash
vendor/bin/qmx check src/ --config=qmx.yaml
```

### Disabling Rules

To disable a rule entirely, set `enabled: false`:

```yaml
rules:
  code-smell.boolean-argument:
    enabled: false
```

### Disabling a Group of Rules

You can disable all rules in a group via the CLI:

```bash
vendor/bin/qmx check src/ --disable-rule=code-smell.*
```

`code-smell.*` disables every descendant of the `code-smell` group; the bare `code-smell`
prefix without the star is now an error, not a shorthand for the group.

### Using the CLI

Override thresholds from the command line:

```bash
vendor/bin/qmx check src/ --disable-rule=complexity.npath
```

### Suppressing Individual Violations

Add `@qmx-ignore` in a docblock to suppress a specific violation. `@qmx-ignore` addresses a
channel, and `complexity.ccn` is one channel reporting at two levels (`callable` and `class`).
The bare channel name suppresses both levels; narrow it to one with `:callable` or `:class`:

```php
/**
 * @qmx-ignore complexity.ccn:callable
 */
function complexButNecessary(): void
{
    // ...
}
```

You can also suppress every rule in a group with the same wildcard form:

```php
/**
 * @qmx-ignore complexity.*
 */
```

See [Baseline](../usage/baseline.md#channels-not-rule-names) for the full selector syntax.

## Activation without changing defaults

The numbers in these tables are unchanged. A written NPath class band activates
without a redundant enabled:true; an explicit class.enabled:false turns it off.
Complexity top shorthand no longer switches class off, and effective bands are
validated against default halves. cohesion.unmatched-exclude-method is a secondary
project warning with magnitude 1, not a new LCOM threshold and not a channel with
a configured warning boundary. See [Configuration](../getting-started/configuration.md#declared-rule-forms-and-prepared-execution).
