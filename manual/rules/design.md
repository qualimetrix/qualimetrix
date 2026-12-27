# Design Rules
<!-- man: rule design -->

Design rules examine inheritance, declared types and combinations of class metrics. Check the members involved before changing a contract.

---

## NOC -- Number of Children
<!-- man: rule design.noc -->

**Rule ID:** `design.noc`

**Judged metric:** `design.noc`

### What it measures

NOC counts how many classes **directly extend** (inherit from) a given class.

For example, if 12 classes all write `extends BaseRepository`, then `BaseRepository` has NOC = 12.

A count of zero means no direct subclasses were observed within the analysed graph. Consumers outside the project may still extend the class.

### Why it matters

A change to an inherited method can reach several children. Check which children inherit the implementation, override it or call it through `parent::`.

### Thresholds

| Value  | Severity | Meaning                                     |
| ------ | -------- | ------------------------------------------- |
| 0--9   | OK       | Below the default warning limit             |
| 10--14 | Warning  | At least ten observed direct subclasses     |
| 15+    | Error    | At least fifteen observed direct subclasses |

<!-- llms:skip-begin -->
### Example

```php
abstract class BaseHandler
{
    abstract public function handle(Request $request): Response;
    protected function validate(Request $request): void { /* ... */ }
    protected function authorize(Request $request): void { /* ... */ }
}

// 15 handlers all extending BaseHandler -- NOC = 15 -> ERROR
class CreateUserHandler extends BaseHandler { /* ... */ }
class UpdateUserHandler extends BaseHandler { /* ... */ }
class DeleteUserHandler extends BaseHandler { /* ... */ }
class ListUsersHandler extends BaseHandler { /* ... */ }
class CreateOrderHandler extends BaseHandler { /* ... */ }
// ... 10 more handlers
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Before changing `BaseHandler`, compare the handlers that need the change with those relying on the current behavior. A change used by only one handler may belong in that handler.
<!-- llms:skip-end -->

### Implementation notes

NOC counts distinct logical child names from the analysed dependency graph,
not `extends` occurrences. A subclass declared twice counts once. Every named
class declaration, including an abstract class or a root with no edges,
receives a count, including 0. Interfaces, traits and enums receive no
`design.noc`; `interface B extends A` does not make `B` a child of `A`.
Anonymous classes do not contribute their own parent edges to their named
owner. Canonical self edges are absent from the graph NOC reads.

NOC's logical-name policy is independent of whether a class has a numeric DIT.
A class whose ancestry loops still receives NOC. Namespace and project samples
retain the existing exact-declaration aggregation: duplicate parent declarations
publish the same logical child count on each declaration.

!!! info "Deviation from original spec"
    Namespace and project NOC aggregates sample physical class declarations,
    repeating the logical child count for each declaration of a name. Their
    sums, counts and averages are declaration-weighted, rather than counts of
    logical graph nodes or inheritance edges.

### Configuration

```yaml
# qmx.yaml
rules:
  design.noc:
    warning: 12
    error: 20
```

```bash
bin/qmx check src/ --rule-opt="design.noc:warning=12"
bin/qmx check src/ --rule-opt="design.noc:error=20"
```

For a simple pass/fail threshold instead of separate warning/error levels
(`threshold` cannot be combined with `warning` or `error` — mixing them is a
configuration error and the run stops with exit code 3):

```yaml
rules:
  design.noc:
    threshold: 12   # warning=12, error=12 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="design.noc:threshold=12"
```

**See also:**

- [`design.dit`](#inheritance-depth) — the other direction: how deep the chain above the class is
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Inheritance Depth
<!-- man: rule design.dit -->

**Rule ID:** `design.dit`

**Judged metric:** `design.dit`

### What it measures

This rule counts how many levels of parent classes a class has. This metric is called the Depth of Inheritance Tree (DIT).

- `class A {}` -- DIT = 0 (no parent)
- `class B extends A {}` -- DIT = 1
- `class C extends B {}` -- DIT = 2
- `class D extends C {}` -- DIT = 3

Check whether the depth is exact or a lower bound. An unread parent can hide additional levels.

### Why it matters

A chain of six parents can contain several overrides of one method or none. Trace the implementation reached by the operation you are changing.

### Thresholds

| DIT  | Severity | Meaning                            |
| ---- | -------- | ---------------------------------- |
| 0--3 | OK       | Below the default warning limit    |
| 4--5 | Warning  | Four or five observed parent links |
| 6+   | Error    | At least six observed parent links |

<!-- llms:skip-begin -->
### Example

```php
class BaseEntity {}                                      // DIT = 0
class TimestampedEntity extends BaseEntity {}             // DIT = 1
class SoftDeletableEntity extends TimestampedEntity {}    // DIT = 2
class AuditableEntity extends SoftDeletableEntity {}      // DIT = 3
class VersionedEntity extends AuditableEntity {}          // DIT = 4  -> Warning
class TenantEntity extends VersionedEntity {}             // DIT = 5  -> Warning
class UserEntity extends TenantEntity {}                  // DIT = 6  -> Error!
```

`UserEntity` has six parent links, even though the example declares no methods.
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

If a change to timestamps also affects auditing, trace calls between the two implementations and check their ordering. A framework parent can add depth even when it plays no part in that operation.
<!-- llms:skip-end -->

### Implementation notes

DIT is resolved once from the named-class declaration facts and declaration
`extends` edges, including abstract classes and roots with depth 0. Each exact
declaration keeps its own parent, even when the same name is declared more than
once in a file. Interfaces, traits, enums and anonymous classes receive no DIT.
An anonymous class's own parent never becomes its enclosing class's parent.

Registered PHP builtin parents are followed transitively through a static
hierarchy, even without a Composer install: a class extending
`\RuntimeException` has DIT 2, and one extending `\ArgumentCountError` has DIT
3. Names such as `App\Exception` and `App\Error` are project names, not PHP
builtin classes. Unregistered extension classes need readable source evidence;
the analysing machine's loaded extensions do not change the measurement.

Other parents outside the analysed path are followed by reading their files
through **your** project's Composer source map. Analysed code is never loaded.
The 64-visit limit applies to each consecutive external segment. If its last
allowed parent link reaches an already analysed name, graph facts continue the
chain without an extra external read; an external name still beyond the limit
leaves a floor.
The result separates three outcomes:

- **Exact:** the chain reaches a root; `design.dit-unresolved` is 0.
- **Floor:** a source cannot be placed or read, no install supplies it, or the
  external walk reaches its 64-step cap. `design.dit` retains the known lower
  bound and `design.dit-unresolved` is 1. A finding reports the lower bound when it reaches the configured limit.
- **Loop:** the chain reaches a canonical inheritance cycle, including a
  class extending itself. No numeric `design.dit` is published, and
  `design.dit-unresolved` is 1. The class and its descendants have no numeric
  DIT finding. A loop length is not an inheritance depth.

A parent name can have several declarations, including a root alongside one
with a parent. All alternatives participate: finite depths merge by maximum,
any floor makes the answer a floor, and any loop removes numeric depth. This
policy is independent of encounter order. Each class record and finding retains
its exact declaration identity. This also applies when a chain leaves the
analysed path and returns: all known declarations of the reached name participate,
rather than only the source body selected by Composer. The known external prefix
is counted once, and a mixed cycle still removes numeric depth.

DIT aggregates use the published numeric values, including roots and floors; loop declarations contribute no numeric
sample.

The enabled `design.dit` rule writes at most one warning per execution,
distinguishing floors, loops, or both.
It names `design.dit-unresolved` and up to five distinct cause/class pairs,
including the actual unread boundary or cycle, then counts any remaining pairs.
A missing Composer installation is distinguished from a class missing in an
existing installation. Disabling the rule silences the warning while metrics
remain collected. Warnings go to the error stream; `-q` and
`--log-level=error` silence them, and machine-format payloads remain parseable.

### Configuration

```yaml
# qmx.yaml
rules:
  design.dit:
    warning: 5
    error: 7
```

```bash
bin/qmx check src/ --rule-opt="design.dit:warning=5"
bin/qmx check src/ --rule-opt="design.dit:error=7"
```

For a simple pass/fail threshold instead of separate warning/error levels
(`threshold` cannot be combined with `warning` or `error` — mixing them is a
configuration error and the run stops with exit code 3):

```yaml
rules:
  design.dit:
    threshold: 5   # warning=5, error=5 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="design.dit:threshold=5"
```

**See also:**

- [`design.noc`](#noc----number-of-children) — the other direction: how many classes inherit directly
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Parameter Type Coverage
<!-- man: rule design.type-coverage.param -->

**Rule ID:** `design.type-coverage.param`

**Judged metric:** `design.type-coverage.param`

### What it measures

The percentage of typed parameters among declared method parameters (including private methods) and explicit property hook parameters. Promoted parameters also count as properties.

The raw parameter, return and property typed/total counters retain measured 0.
If the combined typeable total is zero, percentage metrics are absent rather
than 100%; a positive total with zero typed declarations publishes 0%. Builtin
[typing health](../reference/health-scores.md) uses the actual summed denominator.

All three coverage rules use **inverted thresholds**: a percentage strictly below the warning or error limit reaches that level. Compare the typed count with the eligible count for the same category. For example, one typed parameter out of three gives 33.33% after rounding. No eligible parameters means no parameter percentage. Counts alone cannot tell you which values callers pass.

!!! info "Three rules, not one"
    Parameters, return types and properties used to be three channels of a single `design.type-coverage` rule, tuned by one set of options. They are now three rules with a threshold, a suppression and a baseline entry each, because a codebase usually types them at different speeds — see the [migration note](../changelog.md).

### Thresholds

| Warning (below) | Error (below) |
| --------------- | ------------- |
| 80%             | 50%           |

<!-- llms:skip-begin -->
### Example

```php
class LegacyService
{
    // $data has no type -> reduces parameter coverage
    public function process($data)
    {
        // ...
    }

    public function reset(int $attempts): void
    {
        // typed -- good
    }
}
// Parameter coverage: 50% (1 of 2 typed) -> Warning
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

If `process` accepts only arrays, check callers and inherited signatures before declaring that contract:

```php
public function process(array $data)
{
    // ...
}
```

!!! tip
    Start by typing new code and add types to existing code during refactoring. PHP 8.0+ supports union types (`string|int`) and PHP 8.1+ intersection types (`Countable&Iterator`) for the awkward cases.
<!-- llms:skip-end -->

### Configuration

```yaml
# qmx.yaml
rules:
  design.type-coverage.param:
    warning: 80
    error: 50
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.param:warning=90"
bin/qmx check src/ --param-type-coverage-error=60
```

For a simple pass/fail threshold instead of separate warning/error levels
(`threshold` cannot be combined with `warning` or `error` — mixing them is a
configuration error and the run stops with exit code 3):

```yaml
rules:
  design.type-coverage.param:
    threshold: 80   # warning=80, error=80 → all violations below 80% are errors
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.param:threshold=80"
```

**See also:**

- [`health.typing`](../reference/health-scores.md#typing) — one score for all types of a class, namespace or project
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Return Type Coverage
<!-- man: rule design.type-coverage.return -->

**Rule ID:** `design.type-coverage.return`

**Judged metric:** `design.type-coverage.return`

### What it measures

The percentage of eligible methods with a return type, including private methods. `__construct`, `__destruct`, `__clone` and property hooks do not contribute. As with [parameter type coverage](#parameter-type-coverage), the rule checks for values below the configured limits.

### Thresholds

| Warning (below) | Error (below) |
| --------------- | ------------- |
| 80%             | 50%           |

<!-- llms:skip-begin -->
### Example

```php
class LegacyService
{
    // No return type -> reduces return coverage
    public function process(array $data)
    {
        // ...
    }

    public function reset(): void
    {
        // has a return type -- good
    }
}
// Return coverage: 50% (1 of 2 typed) -> Warning
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Check all return paths and inherited signatures before choosing a type. For example, distinguish a method that returns without a value (`void`) from one that always throws or exits (`never`).
<!-- llms:skip-end -->

### Configuration

```yaml
# qmx.yaml
rules:
  design.type-coverage.return:
    warning: 80
    error: 50
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.return:warning=90"
bin/qmx check src/ --return-type-coverage-error=60
```

For a simple pass/fail threshold instead of separate warning/error levels
(`threshold` cannot be combined with `warning` or `error` — mixing them is a
configuration error and the run stops with exit code 3):

```yaml
rules:
  design.type-coverage.return:
    threshold: 80   # warning=80, error=80 → all violations below 80% are errors
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.return:threshold=80"
```

**See also:**

- [`health.typing`](../reference/health-scores.md#typing) — one score for all types of a class, namespace or project
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Property Type Coverage
<!-- man: rule design.type-coverage.property -->

**Rule ID:** `design.type-coverage.property`

**Judged metric:** `design.type-coverage.property`

### What it measures

The percentage of typed properties among declared properties, including promoted ones. As with [parameter type coverage](#parameter-type-coverage), the rule checks for values below the configured limits.

### Thresholds

| Warning (below) | Error (below) |
| --------------- | ------------- |
| 80%             | 50%           |

<!-- llms:skip-begin -->
### Example

```php
class LegacyService
{
    private $cache;                 // no type -> reduces property coverage
    public bool $debug = true;      // typed -- good
}
// Property coverage: 50% (1 of 2 typed) -> Warning
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Check initial values and later writes to `$cache`, including resets to `null`, before choosing a compatible type.
<!-- llms:skip-end -->

### Configuration

```yaml
# qmx.yaml
rules:
  design.type-coverage.property:
    warning: 80
    error: 50
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.property:warning=90"
bin/qmx check src/ --property-type-coverage-error=60
```

For a simple pass/fail threshold instead of separate warning/error levels
(`threshold` cannot be combined with `warning` or `error` — mixing them is a
configuration error and the run stops with exit code 3):

```yaml
rules:
  design.type-coverage.property:
    threshold: 80   # warning=80, error=80 → all violations below 80% are errors
```

```bash
bin/qmx check src/ --rule-opt="design.type-coverage.property:threshold=80"
```

**See also:**

- [`health.typing`](../reference/health-scores.md#typing) — one score for all types of a class, namespace or project
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## Data Class
<!-- man: rule design.data-class -->

**Rule ID:** `design.data-class`

**Judged metric:** `design.woc`
**Severity:** Warning

### What it measures

The rule checks two upper bounds: WOC (Weight of Class, Lanza & Marinescu) and WMC (Weighted Methods per Class). WOC is the share of functional public methods among public methods and public properties.

Default exclusions include readonly classes, classes with only promoted properties, interfaces, abstract classes, exceptions and classes without properties. Traits can be evaluated. A record intended for data transfer can meet both limits.

!!! info "How a method is classified"
    Accessor classification requires both a `get*`/`is*`/`has*`/`set*` name (including the bare prefix) and a simple property-read or property-write body. A forwarding or computed `get*` method is behavior; a prefix alone does not remove it from WOC's functional numerator. WOC describes the shape of the public interface, not the weight of the work behind it. The constructor counts on neither side, whatever the letter case of its name (`__CONSTRUCT`), and a getter reading `$this?->p` is still an accessor: Lanza & Marinescu define a functional method as neither accessor nor constructor. A class with no public members at all scores 100 and is never flagged. Only members declared by the class itself are counted — inherited and trait-imported ones are invisible.

### Thresholds

| Metric          | Condition   | Default |
| --------------- | ----------- | ------- |
| WOC             | ≤ threshold | 33%     |
| WMC             | ≤ threshold | 10      |
| Minimum members | ≥           | 3       |

The bound is inclusive: exactly 33% is a finding. Both metric axes are upper bounds, so `@qmx-threshold design.data-class W E`
takes a WOC bound below the WMC bound without that being an ordering error.
Minimum members counts every declared method (accessors included) plus every declared property: a struct of public fields declares no methods at all and must still fall within the rule's reach.

<!-- llms:skip-begin -->
### Example

```php
// Flagged: the whole public interface is data access, not readonly
class UserProfile
{
    private string $name;
    private string $email;
    private string $phone;

    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): void { $this->email = $email; }
    public function getPhone(): string { return $this->phone; }
    public function setPhone(string $phone): void { $this->phone = $phone; }
}

// Not flagged: intentional DTO (readonly)
readonly class UserDTO
{
    public function __construct(
        public string $name,
        public string $email,
    ) {}
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Check how consumers use the record. If it mirrors a payload and consumers update its fields, `readonly` would change the contract. If several consumers enforce the same invariant, consider where to maintain that check.
<!-- llms:skip-end -->

Exception exclusion follows resolved ancestry to PHP's `Throwable`, including
project descendants and readable external parents; it does not match a parent's
short name. `design.is-exception` is 1 for proven exceptions, 0 for proven
non-exceptions, and absent for unknown ancestry. Duplicate parent alternatives
must agree; a known depth can still have unknown exception status. Interfaces
publish no exception classification: their interface-extends graph is not the
class ancestry chain. Traits and enums publish 0.
With `exclude_exceptions: true` (the default), both proven exceptions and
unknown status are skipped. With `false`, the rule judges the remaining WOC,
WMC and member criteria without consulting exception classification.

### Configuration

```yaml
# qmx.yaml
rules:
  design.data-class:
    woc_threshold: 33
    wmc_threshold: 10
    min_members: 3
    exclude_readonly: true
    exclude_promoted_only: true
    exclude_exceptions: true   # skip proven exceptions and unknown ancestry
```

```bash
bin/qmx check src/ --rule-opt="design.data-class:exclude_exceptions=false"
```

**See also:**

- [Data classes in practice](../guides/architecture-investigation.md#data-class-detection) — when such a class is fine
- [`design.god-class`](#god-class) — size, complexity and cohesion judged together

---

## God Class
<!-- man: rule design.god-class -->

**Rule ID:** `design.god-class`
**Severity:** Warning (3+ criteria) / Error (all evaluable criteria)

### What it measures

The rule counts matched criteria among those it can evaluate. It checks class declarations that pass the `exclude_readonly` and `min_methods` filters.

Criteria (4 total):

| Criterion | Condition   | Default | Source                          |
| --------- | ----------- | ------- | ------------------------------- |
| WMC       | ≥ threshold | 47      | Weighted Methods per Class      |
| LCOM4     | ≥ threshold | 3       | Lack of Cohesion                |
| TCC       | < threshold | 0.33    | Tight Class Cohesion (inverted) |
| Class LOC | ≥ threshold | 300     | Physical lines of code          |

Missing metrics reduce the denominator. TCC ≥ 0.5 also removes LCOM4 from this evaluation, even when measured. Below `min_criteria` evaluable criteria there is no finding. With the defaults, 3/3 is an error (all evaluable criteria matched), while 3/4 is a warning. Check which criteria matched before interpreting the count.

<!-- llms:skip-begin -->
### Example

```php
// Flagged: high WMC, high LCOM, low TCC, large size
class ApplicationManager
{
    // 400+ LOC, 25 methods, handles:
    // - user authentication
    // - session management
    // - request routing
    // - response formatting
    // - error handling
    // - logging
    // - caching
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Compare the methods contributing most to WMC with the groups sharing state. For instance, check whether session management and response formatting change together and which data would need to cross a new boundary.
<!-- llms:skip-end -->

### Configuration

```yaml
# qmx.yaml
rules:
  design.god-class:
    wmc_threshold: 47
    lcom_threshold: 3
    tcc_threshold: 0.33
    class_loc_threshold: 300
    min_criteria: 3
    min_methods: 3   # default: classes with fewer methods are never flagged
    exclude_readonly: true
```

```bash
bin/qmx check src/ --rule-opt="design.god-class:min_methods=5"
```

**See also:**

- [`cohesion.lcom`](cohesion.md#lcom----lack-of-cohesion-of-methods) — how many separate groups of methods the class has
- [Where to start with a god class](../guides/architecture-investigation.md#start-with-god-class-detection) — the order in which to look at the metrics
