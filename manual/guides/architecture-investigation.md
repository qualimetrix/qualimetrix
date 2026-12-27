# Investigating Architecture with Qualimetrix
<!-- man: guide architecture-investigation -->

This guide walks you through practical workflows for analyzing PHP project architecture using Qualimetrix. It is based on real-world analysis of projects like Doctrine ORM, Laravel, Symfony Console, Composer, PHP-Parser, Guzzle, Monolog, and Flysystem.

---

For rules about who may depend on whom, see [Modular monolith boundaries](modular-monolith-boundaries.md).

## The Drill-Down Workflow

<!-- llms:skip-begin -->
The most effective way to investigate a codebase is the **summary-to-detail drill-down**. Think of it like a map: start with the continent, then zoom into countries, then cities.
<!-- llms:skip-end -->

### Step 1: Get the Big Picture

```bash
bin/qmx check src/
```

The summary view shows overall health scores across five dimensions (complexity, cohesion, coupling, typing, maintainability), the worst namespaces, and the worst classes. This tells you where to look first.

<!-- llms:skip-begin -->
!!! tip
    Health score labels (Excellent / Good / Fair / Poor / Critical) communicate severity at a glance. But compare the **numeric scores**, not just labels -- six projects scoring "Fair" might range from 45 to 68.
<!-- llms:skip-end -->

<!-- llms-only
Compare numeric scores within a health band.
-->

### Step 2: Drill Into Problem Namespaces

```bash
bin/qmx check src/ --namespace='subtree:App\Domain\Order'
```

The namespace view shows per-namespace health, child namespaces, and the worst classes within that scope. Look for namespaces with health below 50 (Poor or Critical).

!!! note
    Repeat the command with `--namespace='exact:App\Domain\Order'` to inspect just the named namespace. Compare its health and worst classes with the subtree report. A healthier subtree can hide problems in the parent.

### Step 3: Investigate Specific Classes

```bash
bin/qmx check src/ --class=App\\Domain\\Order\\OrderService --detail
```

Use `--detail` to locate individual findings. “Technical debt by rule” groups estimates; inspect the relevant declarations before choosing a change.

### Step 4: Verify with Source Code

Check the source before deciding what to change. Some findings, including class-cycle summaries, describe the project as a whole and have no source line. Use `architecture.cycle-edge` to locate the references.

---

## Analyzing Coupling and Dependencies

Coupling analysis reveals how tightly your classes and namespaces are interconnected.

### Recommended Workflow

1. **Start with the coupling dimension:**

    ```bash
    bin/qmx check src/ --only-rule='coupling.*'
    ```

2. **Check circular dependencies separately:**

    ```bash
    bin/qmx check src/ --only-rule=architecture.circular-dependency
    ```

3. **Drill into the worst namespaces** and look at instability (I), abstractness (A), and distance from the main sequence (D):

    ```bash
    bin/qmx check src/ --namespace='subtree:App\Infrastructure'
    ```

4. **Check the direction.** If all observed references are incoming, inspect consumers of the contract you plan to change.

### Interpreting Coupling Metrics

**Class CBO** counts distinct neighbours in either direction. A class that both uses and is used by the target counts once.

!!! warning
    With Ca = 44 and Ce = 1, look at the single outgoing dependency separately from the 44 direct dependents. These graph counts cannot explain a CBO filtered to application dependencies.

**Instability** of 1 means the run saw outgoing dependencies and no incoming ones. Check whether the analysis included the consumers. For namespace findings use the counts for types declared directly in the namespace.

**ClassRank** weights references by the rank of their sources. A single highly ranked consumer can account for a large share. Trace the references that use the member you intend to change.

!!! note
    ClassRank values are project-size-dependent. In a 1500-class project, even the most central class may have a low absolute rank (0.03) compared to a 130-class project (0.10). Do not compare ClassRank across projects of different sizes.

**Distance from main sequence** requires namespace configuration when analyzing vendor/third-party code. Without it, you may get zero results:

```bash
bin/qmx check vendor/doctrine/orm/src/ \
  --rule-opt='coupling.distance:include_namespaces=subtree:Doctrine\ORM'
```

### Circular Dependencies

For `HelperSet <-> HelperInterface`, inspect the reference in each direction. In a larger cycle, start with the edges that cross the boundary under review.

---

## Visualizing the Dependency Graph

<!-- llms:skip-begin -->
To see which dependencies cross a namespace boundary, export the graph and render it with Graphviz:
<!-- llms:skip-end -->

```bash
# DOT format, grouped by namespace (default)
bin/qmx snapshot:export --path=src --format=dot --output=graph.dot
dot -Tsvg graph.dot -o graph.svg

# JSON format for custom tooling (all occurrences and their source sites)
bin/qmx snapshot:export --path=src --format=json --output=graph.json

# Focus on one problem area
bin/qmx snapshot:export --path=src --format=dot --namespace='subtree:App\Domain' --exclude-namespace='subtree:App\Domain\Generated'
```

Use `--direction=TB` for a top-to-bottom layout on wide graphs, and
`--no-clusters` to drop namespace grouping when the clusters obscure more than
they reveal. See [CLI Options > snapshot:export](../usage/cli-options.md#snapshot-export) for
the full option reference.

For a single class rather than the whole graph, `snapshot:views:assignment`
answers a narrower question -- which layer won in each view (or just `--view=NAME`),
and which other declared layers could also have matched it. See
[Inspecting layer assignment for a single class](../rules/architecture/coverage.md#snapshot-assignment).

```bash
bin/qmx snapshot:graph:deps 'App\Domain\Order\OrderService' src/ --depth=2
bin/qmx snapshot:views:assignment 'App\Domain\Order\OrderService' src/ --format=json
```

---

## Analyzing Complexity

<!-- llms:skip-begin -->
Each complexity metric describes a different aspect of control flow.

### Which Metric to Use When

- **CCN** counts decisions above a base of one. Compare the contributions of `case` labels and `match` conditions with the decision count.
- **Cognitive Complexity** weights certain changes in control flow by nesting. Check which increments contribute to the score.
- **NPath** models combinations of branches. Conditions can rule out some combinations at runtime.
<!-- llms:skip-end -->

<!-- llms-only
Compare decisions (CCN), control-flow increments (Cognitive) and path growth (NPath) for the same callable.
-->

### Triage Strategy

```bash
bin/qmx check src/ --only-rule='complexity.*' --detail
```

<!-- llms:skip-begin -->
1. Locate the reported callable and check its effective limit.
2. Compare measured values for that callable. Class maxima can come from different methods.
3. Follow the reported locations in the source. Use tests and coverage data to assess what has been exercised.
<!-- llms:skip-end -->

<!-- llms-only
Check the effective limit. Class maxima can come from different methods. Use test evidence to assess coverage.
-->

### Reading the Divergence Between Metrics

A missing finding leaves the value unknown: the rule could be disabled or the finding filtered out. Compare measured values on the same declaration.

| Observation                                      | What to inspect                                                                           |
| ------------------------------------------------ | ----------------------------------------------------------------------------------------- |
| Most CCN decisions come from `match`             | Compare a lookup by key with `match (true)`, where predicate order can affect the result. |
| Several statements multiply NPath                | Trace whether an earlier condition constrains a later one.                                |
| Cognitive increments vary across `if` statements | Compare their nesting levels and logical operators.                                       |

A large `match` alone says nothing about which inputs the contract allows or how a fallback should behave.

---

## Analyzing Cohesion and Class Design

Compare the methods included in each measurement before drawing conclusions about a class.

### Start with God Class Detection

```bash
bin/qmx check src/ --only-rule=design.god-class
```

<!-- llms:skip-begin -->
Read the ratio as **matched / evaluable**. With the defaults, 3/3 is an error and 3/4 a warning. Check which criterion was unavailable or did not match. For example, TCC ≥ 0.5 removes LCOM from this evaluation.
<!-- llms:skip-end -->

### Using LCOM4 for Splitting Decisions

LCOM4 = 3 means three connected components in the measured method graph. Check shared fields and calls, especially if a trait was unreadable. If the groups enforce one invariant, separating them can add coordination between classes.

### When to Ignore TCC

TCC measures the fraction of eligible public method pairs sharing property access. With two methods, the only pair determines the entire score. It tells you little about private methods in other LCOM components.

!!! note
    Static utility classes (like `Str` or `Arr`) are skipped from TCC measurement (all methods are static, so there are no instance method pairs to compare). Their cohesion score uses LCOM4 alone; without either value there is no score.

### Data Class Detection

The rule combines low WOC with low WMC. Check what consumers do with the data. A record mirroring an external payload can serve its purpose as written. If several consumers duplicate a validation rule, check where that rule belongs.

WOC uses both accessor names and bodies. A `getTotal()` that calculates a sum counts as behavior; a simple read of `$this->total` counts as an accessor.

---

## Interpreting Code Smells

<!-- llms:skip-begin -->
Not all code smell findings are equally urgent. Here is a prioritization guide based on signal-to-noise ratio.

### Act Immediately (High Signal)

- **`eval`** -- always investigate. Even legitimate uses should be documented
- **`goto`** -- rare and usually refactorable
- **`count-in-loop`** -- easy fix, real performance impact
- **`constructor-overinjection`** — check which dependencies each operation uses
- **`sensitive-parameter`** -- easy, high-value security improvement

### Configure for Your Context

- **`long-parameter-list`** — inspect calls where arguments of the same type can be confused
- **`god-class`** — compare the matched criteria with the changes under review
- **`boolean-argument`** -- expect ~50% false positives in framework code; significantly lower in application code

### Suppress or Disable Selectively

- **`debug-code`** -- suppress in files that intentionally provide dump/debug API
- **`data-class`** — check whether consumers rely on mutability before considering `readonly`
- **`identical-subexpression`** -- exclude generated files via `--exclude` or baseline
- **`empty-catch`** -- a `foreach` that tries each candidate until one succeeds is already not flagged; for any other intentional ignore, suppress with `@qmx-ignore code-smell.empty-catch` and a reason -- a comment inside the `catch` does not clear the finding

### Monitor but Do Not Block CI

- **`superglobals`** -- informational in framework code, actionable in application code
- **`error-suppression`** -- often necessary for file operations; review case-by-case
- **`exit`** -- legitimate in CLI entry points; problematic in library code

### Security Rules

- Enable **`sensitive-parameter`** unconditionally -- high signal, low noise
- **`hardcoded-credentials`** needs manual triage -- expect false positives in translation and config files
- Injection rules (`sql-injection`, `xss`, `command-injection`) are supplementary -- do not rely on them as your primary security scanning tool

---
<!-- llms:skip-end -->

<!-- llms-only
Investigate executable input and security findings first. Check how a value reaches the reported operation before suppressing a warning.
-->

## Cross-Project Comparison

<!-- llms:skip-begin -->
When comparing health scores across multiple projects, keep these caveats in mind.

### What to Trust

- **Typing** — compare typed and eligible declarations for the same category.
- **Coupling** — check which consumers and dependencies each run includes.
- **Overall health** — compare the contributing dimensions and their availability.

### What to Be Skeptical Of

- **Complexity scores for small projects** (< 100 classes) may be dominated by a single namespace with a few god classes. A score of 0 does not necessarily mean "critically complex codebase"
- **Maintainability scores** have minimal range across projects and are better suited for within-project tracking over time
- **Violation counts** can be inflated by domain-specific false positives (e.g., 782 identical-subexpression violations in parser code). Always check the per-rule violation breakdown to identify outlier rules

<!-- llms:skip-end -->

<!-- llms-only
Compare projects under the same rules and scope. ClassRank depends on graph size.
-->

### Comparison Checklist

1. Compare **health scores** (numbers), not labels -- labels can cluster too much
2. For complexity, also check **per-method CCN average** alongside the health score
3. If a project has < 100 classes, treat complexity and coupling scores with extra caution
4. Check whether a single rule dominates the violation count
5. Check whether the typing score reflects parameters, returns or properties.

---

## Automated Analysis with JSON

For CI pipelines or AI-assisted architecture reviews, the JSON output provides structured data.

### Recommended Workflow

```bash
# Step 1: Overview scan
bin/qmx check src/ --format=json --workers=1

# Step 2: Deep dive into a specific namespace
bin/qmx check src/ --namespace='exact:App\Domain' --format=json --workers=1
bin/qmx check src/ --namespace='subtree:App\Domain' --format=json --workers=1

# Step 3: Raw metrics for custom analysis
bin/qmx check src/ --format=metrics --workers=1
```

### Most Useful JSON Fields

| Field                                                                                         | Purpose                                                               |
| --------------------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| `health.*`                                                                                    | Quick project health assessment across 5 dimensions                   |
| `worstNamespaces[].healthScores`                                                              | Identifies the worst dimension per namespace                          |
| `worstClasses[].metrics.{coupling.cbo, cohesion.tcc, complexity.wmc, maintainability.mi.avg}` | Class-level diagnosis                                                 |
| `violationsMeta.byRule`                                                                       | Violation distribution without needing all individual violations      |
| `health.overall.score`                                                                        | Compare the `exact:` and `subtree:` reports when scores are available |

!!! tip
    JSON includes all findings by default. Check `violationsMeta.truncated` before interpreting a limited list. Use `--namespace` to focus on one subtree.

### Stable Core vs. Volatile Periphery

Use instability and abstractness from the metrics JSON to map your architecture:

| Pattern        | Meaning                                                       |
| -------------- | ------------------------------------------------------------- |
| Low I, high A  | Identify consumers of the abstract types.                     |
| Low I, low A   | Check which concrete types consumers reference.               |
| High I, low A  | Trace outgoing references from concrete types.                |
| High I, high A | Check whether implementations lie outside the analysed scope. |

---

## Common Pitfalls

**Do not start with `--detail` on the whole project.** It is overwhelming. Start with the summary and drill down.

**Check what drives the ranking.** A health score and its input metric can reflect the same observation. Ranking alone does not establish that a rule fired: check the actual finding and the effective limit for that declaration.

**Do not compare ClassRank values across projects** of different sizes. PageRank dilutes as the graph grows.

**Do not rely solely on overall health.** Drill into the per-dimension scores. A project with "Fair" overall health might have "Critical" complexity hidden by "Excellent" typing.

**See also:**

- [Snapshots and queries](../usage/snapshots.md) — ask about dependencies without a new analysis
- [Modular monolith boundaries](modular-monolith-boundaries.md) — turn what you found into checked rules
