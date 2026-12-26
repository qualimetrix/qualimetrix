# Metric Keys
<!-- man: guide metric-keys -->

Every key a measurement can have in `--format=metrics`. A key is also what a [computed metric](health-scores.md#available-variables) reads: `m["size.lloc"]`. Which metrics a rule judges, and against which limits, is on the page of the rule.

**Levels** says where the key stands on its own: `callable` is a method, function, closure or property hook; `class` also covers interfaces, traits and enums. The levels above carry aggregates of it, named by a suffix:

| Suffix                         | Meaning                                   |
| ------------------------------ | ----------------------------------------- |
| `.sum`, `.avg`, `.min`, `.max` | Sum, average, smallest and largest value  |
| `.p95`, `.p5`                  | 95th and 5th percentile                   |
| `.count`                       | How many values the average is taken over |

Not every key has every aggregate, and a key without a value is left out rather than written as 0. A run with `--format=metrics` shows the keys of your project.

Percentiles exist for namespaces and the project only.

What a namespace key covers depends on the key. `coupling.*`, `size.symbol-*` and every aggregate include the namespaces inside it. `coupling.*-own` and the other `size.*` keys without a suffix count only what the namespace itself declares; for the whole subtree use `.sum`, as in `size.class-count.sum`. For `coupling.*-own` a child namespace is outside like any other, so the value can be higher than without `-own`.

The scores `health.*` are described in [Health Scores](health-scores.md).

## Size
<!-- man: metric size.loc -->
<!-- man: metric size.lloc -->
<!-- man: metric size.cloc -->
<!-- man: metric size.class-loc -->
<!-- man: metric size.method-statement-count -->
<!-- man: metric size.abstract-class-count -->
<!-- man: metric size.interface-count -->
<!-- man: metric size.trait-count -->
<!-- man: metric size.enum-count -->
<!-- man: metric size.implementing-enum-count -->
<!-- man: metric size.function-count -->
<!-- man: metric size.method-count.total -->
<!-- man: metric size.method-count.public -->
<!-- man: metric size.method-count.protected -->
<!-- man: metric size.method-count.private -->
<!-- man: metric size.getter-count -->
<!-- man: metric size.setter-count -->
<!-- man: metric size.property-count.public -->
<!-- man: metric size.property-count.protected -->
<!-- man: metric size.property-count.private -->
<!-- man: metric size.promoted-property-count -->
<!-- man: metric size.symbol-method-count -->
<!-- man: metric size.symbol-class-count -->
<!-- man: metric size.symbol-declaring-namespace-count -->

| Key                                     | Meaning                                                                                                              | Levels                    |
| --------------------------------------- | -------------------------------------------------------------------------------------------------------------------- | ------------------------- |
| `size.loc`                              | Physical lines                                                                                                       | file, namespace           |
| `size.lloc`                             | Lines with at least one code token                                                                                   | file, namespace           |
| `size.cloc`                             | Lines with nothing but a comment                                                                                     | file, namespace           |
| `size.class-loc`                        | Physical lines of one class, interface, trait or enum                                                                | class                     |
| `size.method-statement-count`           | Executable statements and control-flow clauses; independent of formatting                                            | callable                  |
| `size.class-count`                      | Classes, abstract ones included                                                                                      | file, namespace           |
| `size.abstract-class-count`             | Abstract classes                                                                                                     | file, namespace           |
| `size.interface-count`                  | Interfaces                                                                                                           | file, namespace           |
| `size.trait-count`                      | Traits                                                                                                               | file, namespace           |
| `size.enum-count`                       | Enums                                                                                                                | file, namespace           |
| `size.implementing-enum-count`          | Enums that implement an interface                                                                                    | file, namespace           |
| `size.function-count`                   | Functions outside classes                                                                                            | file, namespace           |
| `size.method-count`                     | Methods without simple getters and setters                                                                           | class                     |
| `size.method-count.total`               | All methods                                                                                                          | class                     |
| `size.method-count.public`              | Public methods without simple getters and setters                                                                    | class                     |
| `size.method-count.protected`           | The same for protected methods                                                                                       | class                     |
| `size.method-count.private`             | The same for private methods                                                                                         | class                     |
| `size.getter-count`                     | Simple getters: named `get*`, `is*` or `has*` and only return a property                                             | class                     |
| `size.setter-count`                     | Simple setters: named `set*` and only assign their parameter to a property                                           | class                     |
| `size.property-count`                   | Properties, promoted ones included                                                                                   | class                     |
| `size.property-count.public`            | Public properties                                                                                                    | class                     |
| `size.property-count.protected`         | Protected properties                                                                                                 | class                     |
| `size.property-count.private`           | Private properties                                                                                                   | class                     |
| `size.promoted-property-count`          | Properties promoted in the constructor                                                                               | class                     |
| `size.symbol-method-count`              | Callables the level contains; on a class, its methods and property hooks. The divisor of averages in health formulas | class, namespace, project |
| `size.symbol-class-count`               | Classes, interfaces, traits and enums the level contains                                                             | namespace, project        |
| `size.symbol-declaring-namespace-count` | Namespaces that declare at least one type                                                                            | project                   |

Rules: [Size](../rules/size.md).

## Complexity

| Key                    | Meaning                                            | Levels   |
| ---------------------- | -------------------------------------------------- | -------- |
| `complexity.ccn`       | Cyclomatic complexity: independent paths           | callable |
| `complexity.cognitive` | Cognitive complexity: how hard the code is to read | callable |
| `complexity.npath`     | Possible execution paths                           | callable |
| `complexity.wmc`       | Sum of the cyclomatic complexity of the methods    | class    |

Rules: [Complexity](../rules/complexity.md).

## Coupling
<!-- man: metric coupling.ca -->
<!-- man: metric coupling.abstractness -->
<!-- man: metric coupling.ca-own -->
<!-- man: metric coupling.ce-own -->
<!-- man: metric coupling.cbo-own -->
<!-- man: metric coupling.instability-own -->
<!-- man: metric coupling.abstractness-own -->
<!-- man: metric coupling.distance-own -->
<!-- man: metric coupling.ce-packages -->
<!-- man: metric coupling.ce-framework -->
<!-- man: metric coupling.cbo-app -->
<!-- man: metric coupling.class-rank-share -->
<!-- man: metric coupling.rfc -->
<!-- man: metric coupling.rfc-own -->
<!-- man: metric coupling.rfc-external -->

| Key                         | Meaning                                                                                                                                            | Levels           |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------- |
| `coupling.ca`               | Classes outside that depend on this one (afferent)                                                                                                 | class, namespace |
| `coupling.ce`               | Classes outside that this one depends on (efferent); PHP built-in classes are not counted                                                          | class, namespace |
| `coupling.cbo`              | On a class, distinct coupled classes in either direction; on a namespace, distinct coupled namespaces                                              | class, namespace |
| `coupling.instability`      | `Ce / (Ca + Ce)`: 0 stable, 1 unstable                                                                                                             | class, namespace |
| `coupling.abstractness`     | Share of abstract classes and interfaces among the types, 0–1; an enum counts only if it implements an interface                                   | namespace        |
| `coupling.distance`         | Distance from the main sequence, `abs(A + I - 1)`                                                                                                  | namespace        |
| `coupling.ca-own`           | `coupling.ca` of the namespace without its children                                                                                                | namespace        |
| `coupling.ce-own`           | `coupling.ce` of the namespace without its children                                                                                                | namespace        |
| `coupling.cbo-own`          | `coupling.cbo` of the namespace without its children                                                                                               | namespace        |
| `coupling.instability-own`  | `coupling.instability` of the namespace without its children                                                                                       | namespace        |
| `coupling.abstractness-own` | `coupling.abstractness` of the namespace without its children                                                                                      | namespace        |
| `coupling.distance-own`     | `coupling.distance` of the namespace without its children; the project has its `.avg`, weighted by the number of types, and `.count` of namespaces | namespace        |
| `coupling.ce-packages`      | Foreign top-level namespaces this class depends on                                                                                                 | class            |
| `coupling.ce-framework`     | Dependencies on classes of `framework-namespaces`                                                                                                  | class            |
| `coupling.cbo-app`          | `coupling.cbo` without the classes of `framework-namespaces`                                                                                       | class            |
| `coupling.class-rank`       | PageRank of the class in the dependency graph                                                                                                      | class            |
| `coupling.class-rank-share` | The rank relative to the average class                                                                                                             | class            |
| `coupling.rfc`              | Methods of the class plus the methods and functions they call                                                                                      | class            |
| `coupling.rfc-own`          | The own methods in `coupling.rfc`                                                                                                                  | class            |
| `coupling.rfc-external`     | The called methods outside the class and functions in `coupling.rfc`                                                                               | class            |

Rules: [Coupling](../rules/coupling.md).

## Cohesion
<!-- man: metric cohesion.lcom-method-count -->
<!-- man: metric cohesion.tcc -->
<!-- man: metric cohesion.lcc -->
<!-- man: metric cohesion.tcc-method-count -->
<!-- man: metric cohesion.pure-method-count -->
<!-- man: metric cohesion.unread-trait-count -->

| Key                           | Meaning                                                                                  | Levels |
| ----------------------------- | ---------------------------------------------------------------------------------------- | ------ |
| `cohesion.lcom`               | LCOM4: groups of methods that share nothing; 1 is cohesive                               | class  |
| `cohesion.lcom-method-count`  | Methods `cohesion.lcom` was computed over                                                | class  |
| `cohesion.tcc`                | Share of public method pairs directly connected by a property, 0–1                       | class  |
| `cohesion.lcc`                | The same with indirect connections, 0–1                                                  | class  |
| `cohesion.tcc-method-count`   | Public instance methods `cohesion.tcc` was computed over                                 | class  |
| `cohesion.pure-method-count`  | Those of them that touch no property                                                     | class  |
| `cohesion.unread-trait-count` | Used traits that were not read; above 0, LCOM and TCC are computed without their methods | class  |

Rules: [Cohesion](../rules/cohesion.md).

## Design
<!-- man: metric design.dit-unresolved -->
<!-- man: metric design.woc -->
<!-- man: metric design.type-coverage.param.typed -->
<!-- man: metric design.type-coverage.param.total -->
<!-- man: metric design.type-coverage.return.typed -->
<!-- man: metric design.type-coverage.return.total -->
<!-- man: metric design.type-coverage.property.typed -->
<!-- man: metric design.type-coverage.property.total -->
<!-- man: metric design.type-coverage.all -->
<!-- man: metric design.is-abstract -->
<!-- man: metric design.is-interface -->
<!-- man: metric design.is-trait -->
<!-- man: metric design.is-enum -->
<!-- man: metric design.is-exception -->
<!-- man: metric design.is-readonly -->
<!-- man: metric design.is-promoted-properties-only -->
<!-- man: metric design.is-data-class -->

| Key                                   | Meaning                                                                                                                   | Levels |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- | ------ |
| `design.dit`                          | Depth of the inheritance chain; a lower bound when `design.dit-unresolved` is 1                                           | class  |
| `design.dit-unresolved`               | 1 when the chain could not be followed to its root                                                                        | class  |
| `design.noc`                          | Direct child classes                                                                                                      | class  |
| `design.woc`                          | Share of the public interface that is behavior rather than data access, 0–100                                             | class  |
| `design.type-coverage.param`          | Parameters with a type, %                                                                                                 | class  |
| `design.type-coverage.param.typed`    | Parameters with a type                                                                                                    | class  |
| `design.type-coverage.param.total`    | All parameters                                                                                                            | class  |
| `design.type-coverage.return`         | Methods with a return type, %; constructors, destructors and `__clone` are left out                                       | class  |
| `design.type-coverage.return.typed`   | Methods with a return type                                                                                                | class  |
| `design.type-coverage.return.total`   | Methods that could have one                                                                                               | class  |
| `design.type-coverage.property`       | Properties with a type, %                                                                                                 | class  |
| `design.type-coverage.property.typed` | Properties with a type                                                                                                    | class  |
| `design.type-coverage.property.total` | All properties                                                                                                            | class  |
| `design.type-coverage.all`            | Parameters, return types and properties together, %                                                                       | class  |
| `design.is-abstract`                  | 1 for an abstract class                                                                                                   | class  |
| `design.is-interface`                 | 1 for an interface                                                                                                        | class  |
| `design.is-trait`                     | 1 for a trait                                                                                                             | class  |
| `design.is-enum`                      | 1 for an enum                                                                                                             | class  |
| `design.is-exception`                 | 1 when the class reaches `Throwable`; absent when that is unknown                                                         | class  |
| `design.is-readonly`                  | 1 for a `readonly` class                                                                                                  | class  |
| `design.is-promoted-properties-only`  | 1 when the class has properties and all are promoted in the constructor                                                   | class  |
| `design.is-data-class`                | 1 when the class declares nothing but simple accessors and a constructor; not the verdict of the rule `design.data-class` | class  |

Rules: [Design](../rules/design.md).

## Maintainability
<!-- man: metric maintainability.halstead.volume -->
<!-- man: metric maintainability.halstead.difficulty -->
<!-- man: metric maintainability.halstead.effort -->
<!-- man: metric maintainability.halstead.time -->
<!-- man: metric maintainability.halstead.bugs -->

| Key                                   | Meaning                                                      | Levels   |
| ------------------------------------- | ------------------------------------------------------------ | -------- |
| `maintainability.mi`                  | Maintainability Index, 0–100; higher is better               | callable |
| `maintainability.halstead.volume`     | Halstead volume: amount of information in the code           | callable |
| `maintainability.halstead.difficulty` | Halstead difficulty: how hard the code is to write or follow | callable |
| `maintainability.halstead.effort`     | Volume × difficulty                                          | callable |
| `maintainability.halstead.time`       | Estimated writing time in seconds, effort / 18               | callable |
| `maintainability.halstead.bugs`       | Estimated bugs, volume / 3000                                | callable |

Rules: [Maintainability](../rules/maintainability.md).

## Code smells
<!-- man: metric code-smell.parameter-count -->
<!-- man: metric code-smell.is-vo-constructor -->
<!-- man: metric code-smell.is-injection-constructor -->
<!-- man: metric code-smell.unreachable-code.first-line -->
<!-- man: metric code-smell.unused-private.total -->

| Key                                      | Meaning                                                   | Levels   |
| ---------------------------------------- | --------------------------------------------------------- | -------- |
| `code-smell.parameter-count`             | Parameters of a method or function                        | callable |
| `code-smell.is-vo-constructor`           | 1 for the constructor of a value object; absent otherwise | callable |
| `code-smell.is-injection-constructor`    | 1 for any other constructor; absent otherwise             | callable |
| `code-smell.unreachable-code`            | Statements that can never run                             | callable |
| `code-smell.unreachable-code.first-line` | Line of the first of them                                 | callable |
| `code-smell.unused-private.total`        | Unused private methods, properties and constants          | class    |

Rules: [Code smells](../rules/code-smell.md).

**See also:**

- [`--format=metrics`](../usage/output-formats.md#metrics) — the report these keys are in
- [Custom computed metrics](health-scores.md#custom-computed-metrics) — combine keys into a metric with its own limits
