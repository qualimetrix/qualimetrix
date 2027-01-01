# Remediation Time Reference
<!-- man: guide remediation-time -->

Every violation carries an estimated remediation time, shown in debt summaries and reports. Each rule declares its own base estimate — the average effort for a typical violation of that kind. When a violation also carries a metric value and a threshold, the base time is scaled by how far the metric overshoots the threshold: `base * max(1, ln(overshoot))`. Minor overshoots get close to the base time; extreme ones get much more.

This page lists every rule's base estimate side by side, so a reader can ask whether SQL injection really deserves twelve times the estimate of a debug statement. It is generated from the same constants the rules themselves declare — see `src/Analysis/Evidence/Prioritization/Debt/RemediationTimeRegistry.php`.

## Complexity Rules

| Rule                  | ID                     | Minutes |
| --------------------- | ---------------------- | ------- |
| Cyclomatic Complexity | `complexity.ccn`       | 30      |
| Cognitive Complexity  | `complexity.cognitive` | 30      |
| NPath Complexity      | `complexity.npath`     | 30      |
| WMC                   | `complexity.wmc`       | 30      |

## Coupling Rules

| Rule                          | ID                                       | Minutes |
| ----------------------------- | ---------------------------------------- | ------- |
| CBO                           | `coupling.cbo`                           | 45      |
| Ce                            | `coupling.ce`                            | 45      |
| ClassRank                     | `coupling.class-rank`                    | 30      |
| Instability                   | `coupling.instability`                   | 30      |
| Distance                      | `coupling.distance`                      | 30      |
| Unmatched framework namespace | `coupling.unmatched-framework-namespace` | 10      |

## Cohesion Rules

| Rule | ID              | Minutes |
| ---- | --------------- | ------- |
| LCOM | `cohesion.lcom` | 45      |

## Design Rules

| Rule                    | ID                              | Minutes |
| ----------------------- | ------------------------------- | ------- |
| DIT (Inheritance Depth) | `design.dit`                    | 30      |
| NOC                     | `design.noc`                    | 20      |
| Parameter Type Coverage | `design.type-coverage.param`    | 15      |
| Return Type Coverage    | `design.type-coverage.return`   | 15      |
| Property Type Coverage  | `design.type-coverage.property` | 15      |
| Data Class              | `design.data-class`             | 30      |
| God Class               | `design.god-class`              | 120     |

## Size Rules

| Rule           | ID                    | Minutes |
| -------------- | --------------------- | ------- |
| Class Count    | `size.class-count`    | 30      |
| Method Count   | `size.method-count`   | 20      |
| Property Count | `size.property-count` | 15      |

## Maintainability Rules

| Rule                  | ID                   | Minutes |
| --------------------- | -------------------- | ------- |
| Maintainability Index | `maintainability.mi` | 60      |

## Code Smell Rules

| Rule                       | ID                                     | Minutes |
| -------------------------- | -------------------------------------- | ------- |
| Constructor Over-injection | `code-smell.constructor-overinjection` | 60      |
| Boolean Argument           | `code-smell.boolean-argument`          | 10      |
| Debug Code                 | `code-smell.debug-code`                | 5       |
| Empty Catch                | `code-smell.empty-catch`               | 10      |
| eval()                     | `code-smell.eval`                      | 15      |
| exit()/die()               | `code-smell.exit`                      | 10      |
| goto                       | `code-smell.goto`                      | 15      |
| Superglobals               | `code-smell.superglobals`              | 15      |
| Error Suppression          | `code-smell.error-suppression`         | 10      |
| count() in Loop            | `code-smell.count-in-loop`             | 10      |
| Long Parameter List        | `code-smell.long-parameter-list`       | 20      |
| Unreachable Code           | `code-smell.unreachable-code`          | 10      |
| Unused Private             | `code-smell.unused-private`            | 15      |
| Identical Sub-expression   | `code-smell.identical-subexpression`   | 15      |

## Security Rules

| Rule                  | ID                               | Minutes |
| --------------------- | -------------------------------- | ------- |
| Hardcoded Credentials | `security.hardcoded-credentials` | 30      |
| SQL Injection         | `security.sql-injection`         | 60      |
| XSS                   | `security.xss`                   | 45      |
| Command Injection     | `security.command-injection`     | 60      |
| Sensitive Parameter   | `security.sensitive-parameter`   | 10      |

## Duplication Rules

| Rule             | ID                  | Minutes |
| ---------------- | ------------------- | ------- |
| Code Duplication | `duplication.clone` | 15      |

## Architecture Rules

| Rule                          | ID                                   | Minutes |
| ----------------------------- | ------------------------------------ | ------- |
| Circular Dependencies         | `architecture.circular-dependency`   | 120     |
| Class-cycle sites             | `architecture.cycle-edge`            | 0       |
| Layer Violations              | `architecture.layer-violation`       | 15      |
| Internal Access               | `architecture.internal-access`       | 15      |
| Contract leak                 | `architecture.contract-leak`         | 15      |
| Group cycles                  | `architecture.group-cycle`           | 15      |
| Forbidden routes              | `architecture.forbidden-reach`       | 30      |
| Unreached declarations        | `architecture.unreached-declaration` | 5       |
| Membership change             | `architecture.membership-change`     | 0       |
| New declaration               | `architecture.new-declaration`       | 0       |
| Layer Declaration Diagnostics | `architecture.layer-declaration`     | 15      |
| Direction use                 | `architecture.direction-use`         | 15      |
| Unassigned Classes            | `architecture.unassigned-class`      | 15      |

The component estimate covers all internal references. Each `architecture.cycle-edge` counts as a finding and can fail CI, but adds zero minutes and has zero impact score even when the summary is hidden.

`architecture.view-refinement`, `architecture.required-root` and `architecture.stale-root-exception` use the 15-minute estimate of `architecture.layer-declaration`.

## Discovery Rules

| Rule              | ID                            | Minutes |
| ----------------- | ----------------------------- | ------- |
| Unmatched exclude | `discovery.unmatched-exclude` | 10      |

## Suppression Rules

| Rule                      | ID                          | Minutes |
| ------------------------- | --------------------------- | ------- |
| Suppression configuration | `suppression.configuration` | 10      |

## Annotation Rules

| Rule      | ID                     | Minutes |
| --------- | ---------------------- | ------- |
| Directive | `annotation.directive` | 15      |

## Computed Metrics

Every producer of this family shares the same base estimate, because it is one
rule serving seven producers — see [Health Scores](health-scores.md) for why
the six built-in health dimensions are producers of their own while every
user-defined metric shares one, `computed`.

| Rule                    | ID                       | Minutes |
| ----------------------- | ------------------------ | ------- |
| Health: Complexity      | `health.complexity`      | 15      |
| Health: Cohesion        | `health.cohesion`        | 15      |
| Health: Coupling        | `health.coupling`        | 15      |
| Health: Typing          | `health.typing`          | 15      |
| Health: Maintainability | `health.maintainability` | 15      |
| Health: Overall         | `health.overall`         | 15      |
| Computed Metric         | `computed`               | 15      |

## Why These Values Differ From Default Thresholds

This page is calibration, not detection. [Default Thresholds](default-thresholds.md) says *when* a rule fires; this page says *how long fixing one instance is expected to take*. `coupling.class-rank` always costs its base time, without the overshoot scaling. Its limits are fixed at 5 and 10, but the value they judge is a multiple of the uniform rank and depends on the size of the analysed graph. The rule therefore reports an occurrence, not a magnitude to compare: see [ClassRank](../rules/coupling.md#classrank).

## Baseline Rules

| Rule         | ID                      | Minutes |
| ------------ | ----------------------- | ------- |
| Unused entry | `baseline.unused-entry` | 5       |
