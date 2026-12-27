# Complexity Rules
<!-- man: rule complexity -->

Complexity rules measure decisions, changes in control flow and path growth. Test coverage requires separate evidence.

Think of it like directions to someone's house: "go straight, then turn left" is easy. "Go straight, but if there is construction turn right, unless it is a Tuesday, in which case..." -- that is complex.

---

## Cyclomatic Complexity
<!-- man: rule complexity.ccn -->

**Rule ID:** `complexity.ccn`

**Judged metrics:** `complexity.ccn`, `complexity.ccn.max`

### What it measures

Cyclomatic Complexity (often abbreviated CCN) counts the number of **decision points** in a method. Every `if`, `elseif`, `while`, `for`, `foreach`, `case`, `catch`, `&&`, `||`, `??`, and `?:` adds 1 to the count. A method with no branches at all has a complexity of 1.

Subtract the base of 1 to read the decision count. For example, with CCN 12 and eight `match` conditions, those conditions account for eight of eleven decisions. Check the other three in the same callable. A condition in `match (true)` can itself contain more decisions. Neither the number of tests needed nor the purpose of the branches follows from CCN.

### Thresholds

**Callable level** (enabled by default):

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 10     | Warning  |
| Error   | >= 20     | Error    |

**Class level** (enabled by default) -- checks the maximum CCN among methods and property hooks in the class:

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 30     | Warning  |
| Error   | >= 50     | Error    |

<!-- llms:skip-begin -->
### Example

This method has a cyclomatic complexity of 5 (1 base + 4 decision points):

```php
function processOrder(Order $order): void
{
    if ($order->isPaid()) {               // +1
        if ($order->hasDiscount()) {      // +1
            $this->applyDiscount($order);
        }
        foreach ($order->getItems() as $item) {  // +1
            $this->ship($item);
        }
    } elseif ($order->isPending()) {      // +1
        $this->notify($order);
    }
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

In `processOrder`, check whether applying a discount can affect item processing. If these steps share state, keep their order visible when moving either step.
<!-- llms:skip-end -->

### Implementation notes

Qualimetrix uses an extended variant of Cyclomatic Complexity, sometimes called **CCN2+**: the standard decision points (if, elseif, while, for, foreach, case, catch, &&, ||, ?:) plus the PHP operators listed in the deviation below.

!!! info "Deviation from original spec"
    McCabe's metric has no counterpart for these PHP operators. Qualimetrix counts each as a decision point:

    - `??` (null coalescing operator) and `??=` (null-coalescing assignment) — +1
    - `?->` (nullsafe method call) — +1
    - `?->` (nullsafe property fetch) — +1
    - `xor` (logical XOR operator) — +1, like the other logical operators, although it does not short-circuit

    `??`, `??=` and `?->` hide a branch: `$a ?? $b` is equivalent to `$a !== null ? $a : $b` — a decision point that is easy to overlook.

**`match` arms:** Each condition in a multi-value match arm is counted separately. For example, `1, 2, 3 => ...` counts as 3 decision points, analogous to switch case fall-through.

**Closures and arrow functions:** Closures and arrow functions are measured as **separate units** — they do not add to the enclosing method's CCN. This matches how they are used in practice: as self-contained callable objects.

!!! note "Comparing with other tools"
    Because of these additional decision points, Qualimetrix will report **higher CCN values** than phpmd or pdepend for code that uses null coalescing or nullsafe operators. This is not a bug — it reflects a stricter definition of complexity. The difference is most noticeable in code with chained `??` expressions.

### Configuration

```yaml
# qmx.yaml
rules:
  complexity.ccn:
    callable:
      warning: 15
      error: 25
    class:
      max_warning: 40
      enabled: true   # set to false to disable class-level check
```

For a simple pass/fail threshold (all violations become errors):

```yaml
rules:
  complexity.ccn:
    callable:
      threshold: 15   # equivalent to warning: 15, error: 15
```

```bash
# CLI overrides
bin/qmx check src/ --rule-opt="complexity.ccn:callable.warning=15"
bin/qmx check src/ --rule-opt="complexity.ccn:callable.error=25"
bin/qmx check src/ --rule-opt="complexity.ccn:class.max_warning=40"
bin/qmx check src/ --rule-opt="complexity.ccn:class.enabled=false"
```

!!! warning "`warning:` / `error:` are level options, not rule options"
    Written directly under `complexity.ccn:` -- outside `callable:` and
    `class:` -- they configure nothing, and the run now stops with exit 3.
    Nest them under the level they apply to. The `class:` level spells its
    bounds `max_warning` / `max_error`, so the two levels do not take the
    same keys; the refusal lists what the position you wrote actually takes.

**See also:**

- [`complexity.cognitive`](#cognitive-complexity) — increments for control flow and nesting
- [What a gap between the metrics means](../guides/architecture-investigation.md#reading-the-divergence-between-metrics) — what to inspect in the same callable
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code
- [Baseline](../usage/baseline.md) — accept what is there now and fail only on new or worse findings

---

## Cognitive Complexity
<!-- man: rule complexity.cognitive -->

**Rule ID:** `complexity.cognitive`

**Judged metrics:** `complexity.cognitive`, `complexity.cognitive.max`

### What it measures

Cognitive Complexity scores breaks in linear control flow and adds a nesting penalty for certain constructs. Ten consecutive top-level `if` statements with simple conditions add ten points without any nesting. A top-level `switch` adds one for the structure; statements inside its cases can add more.

Use the reported increments and locations to distinguish repeated decisions from nested ones. The score alone cannot establish how hard a particular reader will find the code.

### Thresholds

**Callable level** (enabled by default):

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 15     | Warning  |
| Error   | >= 30     | Error    |

**Class level** (enabled by default) -- checks the maximum cognitive complexity among methods and property hooks:

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 30     | Warning  |
| Error   | >= 50     | Error    |

<!-- llms:skip-begin -->
### Example

```php
function calculate(array $items): float  // cognitive complexity: 7
{
    $total = 0;
    foreach ($items as $item) {                  // +1 (nesting 0)
        if ($item->isActive()) {                 // +2 (1 + nesting 1)
            if ($item->hasDiscount()) {          // +3 (1 + nesting 2)
                $total += $item->discountedPrice();
            } else {                             // +1
                $total += $item->price();
            }
        }
    }
    return $total;
}
```

Notice how nesting makes the penalty grow. The deeply nested `if ($item->hasDiscount())` costs 3 points, not just 1, because it sits inside two other structures.
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

In the example, inactive items do no work. A `continue` for those items could make the two pricing branches easier to compare. Check for any work at the end of the loop that `continue` would skip.
<!-- llms:skip-end -->

### Implementation notes

Qualimetrix implements the SonarSource whitepaper
([Cognitive Complexity, version 1.7](https://www.sonarsource.com/docs/CognitiveComplexity.pdf), Appendix B):

- **Increments (+1):** `if`, `elseif`, `else`, ternary `?:`, `switch`, `for`, `foreach`, `while`, `do-while`, `catch`, `goto`, `break`/`continue` with a level number, each sequence of like logical operators, and a method that calls itself (+1 once per method, however many recursive calls it makes).
- **Sequences of logical operators** are read in source order, as the whitepaper writes them: every operator that differs from the one before it starts a new sequence. `$a && $b && $c` is one, `$a && $b || $c` two, `$a && ($b || $c) && $d` three. `&&` and `and` are one operator, as are `||` and `or`. Anything else between two operators — `!`, a call, an assignment — ends the expression, so `$a && !($b && $c)` is two sequences.
- **`else if`** written as two words is the whitepaper's `else if`: +1 without a nesting increment, exactly like `elseif`. An `if` inside a braced `else { ... }` block is a nested `if`.
- **Nesting increment:** `if`, ternary, `switch`, loops and `catch` also add the current nesting level. `elseif`, `else if`, `else`, `goto` and numbered jumps do not.
- **Nesting level:** rises inside the bodies of `if`, `elseif`, `else`, ternary branches, `switch` cases, loops, `catch` and lambdas. The whitepaper does not say where a condition sits; Qualimetrix reads a condition or subject as not nested inside the structure it controls, so a ternary inside an `if (...)` condition adds +1, while one inside the `if` body adds +2.
- **`match`** is PHP's switch expression and is scored as `switch` (+1 plus the nesting level, arms nested one level): the whitepaper counts a language's own spelling of a listed keyword.
- **Closures and arrow functions** add nothing to the enclosing method and raise the nesting level of their body by one. Like every other callable metric, Qualimetrix measures each closure as its own unit (see the deviation below).
- **Named functions and anonymous-class methods** declared inside a method are measured as separate units starting at nesting level 0 (see the deviation below).
- **Null-coalescing operators add nothing:** `??`, `??=` and `?->` score 0, as the whitepaper prescribes ("Ignore shorthand", page 6): they shorten a null check into one expression rather than break the linear flow. Cyclomatic complexity counts each operator as +1; NPath treats `??` and `??=` as ternary value selections (+2 each).

```php
public function activeNames(array $users): array  // cognitive complexity: 0
{
    return array_map(                         // +0 (the arrow function itself)
        fn (User $u) => $u->isActive()        // the arrow function: +2 (ternary, nesting=1)
            ? $u->name()
            : 'inactive',
        $users,
    );
}
```

!!! info "Deviation from original spec"
    - **Closures and arrow functions inside a method:** the whitepaper adds a lambda's
      body to the enclosing method. Qualimetrix keeps the lambda a separate unit, as its
      cyclomatic, NPath and maintainability metrics do, but continues the nesting level
      from where the lambda is written. The whitepaper's score for a method is therefore
      the method's value plus the values of the lambdas inside it; in the example above,
      0 + 2 = 2. A finding for a complex closure is reported on the closure.
    - **Named functions and anonymous-class methods inside a method:** the whitepaper
      nests them one level inside the enclosing structure and adds their body to the
      method. Qualimetrix measures each as its own unit starting at nesting level 0.
    - **Recursion:** only a direct self-call is detected: `$this->method()` or
      `$this?->method()`, `self::`, `static::` or a class name resolved to the owning class,
      including imported aliases, imported namespace prefixes, fully qualified and
      `namespace\`-relative names, in any letter case. `parent::` is not a self-call.
      `$this::m()`, `$this->{'m'}()` with a literal name, a function called through an alias of its own name and a string-literal callee (`'f'($x)`) are self-calls too.
      A function can call itself by its short, fully qualified or `namespace\`-relative name.
      The whitepaper also counts every method in an indirect cycle (A calls B, B calls A);
      Qualimetrix does not, and it does not follow a call through a variable or a callable.
      A first-class callable or partial application of the unit itself is a self-call
      only when the pipe operator or an immediate call runs it at once
      (`$x |> $this->method(...)`), also in a branch of a conditional it calls.

<!-- llms-only
Cognitive recursion is a direct self-call, counted once per callable. Static
class names use shared class-name resolution (imports, namespace prefixes,
fully qualified and namespace-relative names), compared case-insensitively to
the owning class. self/static retain their self-call treatment; parent does
not. Indirect cycles and calls through variables or callables are not followed;
an own first-class callable or partial application is a self-call only when
the pipe operator or an immediate call runs it at once, also in a branch of a
conditional it calls.
-->

### Configuration

```yaml
# qmx.yaml
rules:
  complexity.cognitive:
    callable:
      warning: 20
      error: 40
    class:
      max_warning: 40
```

For a simple pass/fail threshold:

```yaml
rules:
  complexity.cognitive:
    callable:
      threshold: 20   # warning=20, error=20 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="complexity.cognitive:callable.warning=20"
bin/qmx check src/ --rule-opt="complexity.cognitive:callable.error=40"
```

!!! warning "`warning:` / `error:` are level options, not rule options"
    Written directly under `complexity.cognitive:` -- outside `callable:` and
    `class:` -- they configure nothing, and the run now stops with exit 3.
    Nest them under the level they apply to. The `class:` level spells its
    bounds `max_warning` / `max_error`, so the two levels do not take the
    same keys; the refusal lists what the position you wrote actually takes.

**See also:**

- [`complexity.ccn`](#cyclomatic-complexity) — decision points in a callable
- [What a gap between the metrics means](../guides/architecture-investigation.md#reading-the-divergence-between-metrics) — what to inspect in the same callable
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## NPath Complexity
<!-- man: rule complexity.npath -->

**Rule ID:** `complexity.npath`

**Judged metrics:** `complexity.npath`, `complexity.npath.max`

### What it measures

NPath models acyclic paths through a callable. Three successive simple `if` statements give 2 × 2 × 2 = 8, even if they all test the same unchanged flag. CCN is 4. Some combinations can be unreachable, and neither score measures test coverage.

A reported factor locates a statement. Inspect its expressions and branches to see what contributes. The list can be partial, especially when arithmetic reaches the cap and collection stops early.

### Thresholds

**Callable level** (enabled by default):

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 200    | Warning  |
| Error   | >= 1000   | Error    |

**Class level** (disabled by default) -- checks the maximum NPath among methods and property hooks. The limits once you enable it:

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 500    | Warning  |
| Error   | >= 1000   | Error    |

<!-- llms:skip-begin -->
### Example

```php
function validate(Request $request): bool
{
    if ($request->hasName()) { /* ... */ }       // 2 paths
    if ($request->hasEmail()) { /* ... */ }      // x 2 = 4 paths
    if ($request->hasPhone()) { /* ... */ }      // x 2 = 8 paths
    if ($request->hasAddress()) { /* ... */ }    // x 2 = 16 paths
    if ($request->hasCity()) { /* ... */ }       // x 2 = 32 paths
    if ($request->hasCountry()) { /* ... */ }    // x 2 = 64 paths
    if ($request->hasZip()) { /* ... */ }        // x 2 = 128 paths
    if ($request->hasState()) { /* ... */ }      // x 2 = 256 paths -> WARNING
    return true;
}
```

Just 8 independent `if` statements already produce 256 paths.
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Check whether address fields can be provided independently. If the request contract links them, compare those constraints with the combinations the code accepts. Moving checks to helpers can lower the local NPath while leaving the combinations unchanged.
<!-- llms:skip-end -->

### Implementation notes

Qualimetrix follows Nejmeh (1988) with PHP-specific extensions:

- **Boolean operators in conditions:** Each `&&`/`||` in a condition adds 1 to that condition's path count. For example, `if ($a && $b || $c)` contributes 4 paths (base 2 + 2 operators).
- **Ternary:** Contributes 2 base paths plus any complexity in sub-expressions.
- **`??` and `??=`:** Contribute 2 ordinary expression paths each, like ternary value selection. `return $x ?? 5` and `$x ??= []` have NPath 2; two chained coalesces have NPath 4.
- **`?->`:** Each nullsafe hop adds 1 separately from ordinary expression paths. At a callable statement boundary, `max(1, ordinary) + nullsafe` retains exactly one statement base.
- **PHP-specific extensions:** `match`, `foreach`, `??`, and `?->` are all handled as path-generating constructs. Expression-bearing `for`, `foreach`, `switch`, and `echo` slots are traversed through transparent AST wrappers.
- **`switch` without `default`:** Contributes one path for "no case matched",
  just as an `if` without `else` has a skip path. Checkstyle uses the same
  interpretation; pdepend/PHPMD does not.

Bare `{ ... }` blocks and `declare(...) { ... }` retain the product of their
child statements. Expressions in `unset`, dynamic `global`, and `static`
initializers contribute paths too. Arithmetic saturates at **1,000,000,000**;
a published value at that cap is a lower bound. The report shows the recorded number and marks the cap. Counting can stop before later factors are recorded.

**`match` expressions:** Qualimetrix uses an **additive** approach, consistent with Nejmeh's original formula for `switch`:

```
NPath(match) = NPath(subject) + sum(NPath(arm conditions) + max(1, NPath(arm body)))
```

Every arm contributes at least one path, so a simple `match` agrees with the
equivalent `switch` when that switch has a `default`. A `match` without a
default adds no no-match path because an unmatched `match` throws. Nullsafe
method/property access contributes its conditional
short-circuit path, and nested ternaries or boolean operators are retained even
inside wrapper expressions. Some other tools (notably pdepend) use a
multiplicative approach for `match`, which can produce extreme values (millions)
for methods with large `match` expressions. Qualimetrix's additive approach
yields practical, actionable values. Values for these constructs change from
earlier Qualimetrix releases and may require threshold/baseline recalibration.

!!! info "Deviation from original spec"
    Nejmeh (1988) predates `??`, `??=` and `?->`. Qualimetrix models `??` and
    `??=` as ternary value selections (+2 ordinary paths), while `?->` adds
    one separate nullsafe path per hop. `$x ?? $y ?? 5` therefore reports 4,
    like the nested ternary `$x ? 1 : ($y ? 2 : 3)`, although each has three
    distinguishable outcomes. This preserves the existing ternary recurrence;
    it is not a special count of distinct runtime outcomes.

    NPath `try/catch` handling is a deliberate qmx extension. Qualimetrix computes
    `(NPath(try) + Σ NPath(catch) + 1) × NPath(finally)`: the `+1` is a PMD-style
    additive term for the no-exception path. A bare `try{}catch{}` therefore reports
    NPath 3, whereas the original Nejmeh (1988) scheme — which predates exceptions —
    would imply 2. This differs from phpmd/pdepend and is intentional.

### Configuration

```yaml
# qmx.yaml
rules:
  complexity.npath:
    callable:
      warning: 300
      error: 2000
    class:
      enabled: false   # disabled by default
```

For a simple pass/fail threshold:

```yaml
rules:
  complexity.npath:
    callable:
      threshold: 300   # warning=300, error=300 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="complexity.npath:callable.warning=300"
bin/qmx check src/ --rule-opt="complexity.npath:class.enabled=true"
```

!!! warning "`warning:` / `error:` are level options, not rule options"
    Written directly under `complexity.npath:` -- outside `callable:` and
    `class:` -- they configure nothing, and the run now stops with exit 3.
    Nest them under the level they apply to. The `class:` level spells its
    bounds `max_warning` / `max_error`, so the two levels do not take the
    same keys; the refusal lists what the position you wrote actually takes.

**See also:**

- [`complexity.ccn`](#cyclomatic-complexity) — decision count above a base of one
- [What a gap between the metrics means](../guides/architecture-investigation.md#reading-the-divergence-between-metrics) — what to inspect in the same callable
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

---

## WMC -- Weighted Methods per Class
<!-- man: rule complexity.wmc -->

**Rule ID:** `complexity.wmc`

**Judged metric:** `complexity.wmc`

### What it measures

WMC (Weighted Methods per Class) sums the CCN of contributing methods. A total of 50 could come from 50 methods at 1 each or five at 10 each. Compare the contributor count and largest contribution, allowing for ties. Accessors contribute even when a separate method-count metric excludes them.

### Thresholds

| Level   | Threshold | Severity |
| ------- | --------- | -------- |
| Warning | >= 50     | Warning  |
| Error   | >= 80     | Error    |

<!-- llms:skip-begin -->
### Example

```php
class OrderProcessor
{
    public function process(): void { /* CCN = 8 */ }
    public function validate(): void { /* CCN = 12 */ }
    public function calculateTax(): void { /* CCN = 6 */ }
    public function applyDiscounts(): void { /* CCN = 10 */ }
    public function generateInvoice(): void { /* CCN = 7 */ }
    public function sendNotification(): void { /* CCN = 5 */ }
    public function logResult(): void { /* CCN = 3 */ }
    // WMC = 8 + 12 + 6 + 10 + 7 + 5 + 3 = 51 -> WARNING
}
```
<!-- llms:skip-end -->

<!-- llms:skip-begin -->
### How to fix

Check the largest contributors for repeated decisions. If many small methods account for the total, inspect how callers use them together before considering a split.
<!-- llms:skip-end -->

### Implementation notes

WMC is calculated as the sum of [Cyclomatic Complexity](#cyclomatic-complexity) of all methods in a class. The Complexity collector produces it on each exact class declaration, including `0` for a class without methods. Property hooks and anonymous-class methods do not contribute; the Complexity rule evaluates it and can exclude data classes. Since Qualimetrix uses the CCN2+ variant (which counts `??` and `?->` as decision points), WMC values will be correspondingly higher than those reported by other tools.

### Configuration

```yaml
# qmx.yaml
rules:
  complexity.wmc:
    warning: 60
    error: 100
    exclude_data_classes: true
```

For a simple pass/fail threshold:

```yaml
rules:
  complexity.wmc:
    threshold: 60     # warning=60, error=60 → all violations are errors
```

```bash
bin/qmx check src/ --rule-opt="complexity.wmc:warning=60"
bin/qmx check src/ --rule-opt="complexity.wmc:error=100"
```

**See also:**

- [`size.method-count`](size.md#method-count) — a separate method population; use the WMC contributor count for WMC
- [`design.god-class`](design.md#god-class) — size, complexity and cohesion judged together
- [`@qmx-threshold`](../usage/baseline.md#per-symbol-threshold-overrides-with-qmx-threshold) — a different limit for one class or method, with a reason in the code

## Per-layer shorthand and class activation

A top shorthand for CCN, cognitive complexity or NPath changes callable and preserves the class band. It conflicts with explicit writes to the same expanded leaves in one layer; independent settings such as callable.enabled are preserved. Separate layers merge their expanded leaves. NPath written class bands activate without a redundant true; class.enabled:false still turns them off. Integer bands refuse fractional values; effective ordering includes default halves. Existing academic algorithms and default numbers are unchanged. See [Configuration forms](../getting-started/configuration.md#declared-rule-forms-and-prepared-execution).
