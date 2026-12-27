# Complexity

## Subject and boundary

`Analysis\\Evidence\\Complexity` owns the cyclomatic, cognitive and NPath
evidence collectors, their visitors and expression calculator, and the four
rules that interpret that evidence: `complexity.ccn`,
`complexity.cognitive`, `complexity.npath`, and `complexity.wmc`.

The leaf does not publish a `Contract/` surface. It consumes Measurement's
collector, metric and aggregation contracts and Finding's rule and finding
contracts. Complexity also owns the `complexity.wmc` definition and its
declaration-scoped collection: the sum of the CCN values of owned methods.

## Structure

```text
Complexity/
├── Cognitive/
│   ├── ClassCognitiveComplexityOptions.php
│   ├── CognitiveComplexityCollector.php
│   ├── CognitiveComplexityOptions.php
│   ├── CognitiveComplexityRule.php
│   ├── CognitiveComplexityVisitor.php
│   └── MethodCognitiveComplexityOptions.php
├── Cyclomatic/
│   ├── ClassComplexityOptions.php
│   ├── ComplexityOptions.php
│   ├── ComplexityRule.php
│   ├── CyclomaticComplexityCollector.php
│   ├── CyclomaticComplexityVisitor.php
│   └── MethodComplexityOptions.php
├── Npath/
│   ├── ClassNpathComplexityOptions.php
│   ├── MethodNpathComplexityOptions.php
│   ├── NpathArithmetic.php
│   ├── NpathComplexityCollector.php
│   ├── NpathComplexityOptions.php
│   ├── NpathComplexityRule.php
│   ├── NpathComplexityVisitor.php
│   └── NpathExpressionCalculator.php
└── Wmc/
    ├── WmcOptions.php
    └── WmcRule.php
```

`Cyclomatic/`, `Cognitive/` and `Npath/` each keep one callable algorithm, its
collector, visitor, options and rule together. `Wmc/` owns class-level interpretation
of the weighted-method sum published by the cyclomatic collector. The capability
root is navigation only; adding another algorithm follows the same rule.

The three callable collectors retain their names, requirements and metric
definitions. Callable CCN, cognitive and NPath rule coordinates declare
required metric publication through their full channel declarations. Exact
callable subjects with measured zero complete healthy judgement; absent values
belong to the `callable-value` absence group. Selected accounting includes both
healthy and finding sides without changing threshold comparisons or collector
algorithms. Direct and unselected calls use the same pure eligibility gate.

Rule metadata retains the exact option-class mappings:
`ComplexityRule` -> `ComplexityOptions`, `CognitiveComplexityRule` ->
`CognitiveComplexityOptions`, `NpathComplexityRule` ->
`NpathComplexityOptions`, and `WmcRule` -> `WmcOptions`.

## Complexity metrics

Complexity metrics measure the number of execution paths and cognitive load of code.

---

## Cyclomatic Complexity (CCN)

**Collector:** `CyclomaticComplexityCollector`
**Provides:** `complexity.ccn`
**Level:** Callable

### Formula

```
CCN = 1 + number of branching points
```

### Branching Points

| Construct                       | Contribution |
| ------------------------------- | ------------ |
| `if`                            | +1           |
| `elseif`                        | +1           |
| `while`, `do`, `for`, `foreach` | +1           |
| `case` label in `switch`        | +1           |
| `match` condition value         | +1           |
| `catch`                         | +1           |
| `&&`, `\|\|`, `and`, `or`       | +1           |
| `xor`                           | +1           |
| `?:` (ternary)                  | +1           |
| `??` (null coalescing)          | +1           |
| `??=` (coalescing assign)       | +1           |
| `?->` (nullsafe)                | +1           |

> **Note:** `match`, `??`, `??=`, `?->` and `xor` deviate from McCabe's original, which
> has no counterpart for them (the CCN2+ reading). The visitor docblock and the
> website rule page document the deviation.

### Interpretation

The visitor records two contributions in `cyclomatic-complexity.decisions`
for each callable. Each non-default `switch` label and each `match` condition
counts once, even in grouped arms. Operators such as `&&` inside a condition
contribute separately. The counts show how much these constructs add above the
base of one. Missing entries leave both counts unknown.

Callable findings include measured Cognitive and NPath values for the same
declaration when available, marking the NPath cap at 1,000,000,000. The
class maximum covers methods and property hooks. Maxima of different metrics
can come from different callables, so the class finding reports only CCN.

---

## Cognitive Complexity

**Collector:** `CognitiveComplexityCollector`
**Provides:** `complexity.cognitive`
**Level:** Callable

### Differences from CCN

| Aspect        | CCN             | Cognitive                   |
| ------------- | --------------- | --------------------------- |
| Goal          | Number of paths | Difficulty of understanding |
| `a && b && c` | +3              | +1 (single chain)           |
| Nesting       | Not considered  | +1 per level                |
| `switch`      | +N cases        | +1                          |
| `??`, `??=`   | +1 each         | 0 (shorthand)               |

### Algorithm

Implements the SonarSource whitepaper (version 1.7, Appendix B) with the
deviations listed in the visitor docblock and on the website rule page.

> **Note:** Cognitive complexity differs from the whitepaper by measuring
> closures and arrow functions separately while continuing their nesting level;
> nested named functions and anonymous-class methods restart at level zero.
> Recursion counts direct self-calls only, not indirect cycles or dynamic calls.

**Base increments (+1):**
- `if`, `elseif` (also `else if` in two words), `else`, `switch`, `match`, ternary `?:`
- `for`, `foreach`, `while`, `do-while`
- `catch`, `goto`, `break N`, `continue N`
- A method that calls itself (once per method)
- Each sequence of like logical operators (`&&`/`and`, `\|\|`/`or`), read
  in source order: `$a && ($b || $c) && $d` is three sequences

> **Note:** Direct static self-calls use the shared class-name resolver: imported
> aliases, namespace-relative names and fully qualified names are compared
> case-insensitively to the owning class. `self::` and `static::` retain their
> direct self-call treatment; `parent::` is not a self-call.

**No increment:** `??`, `??=` and `?->` — the whitepaper ignores
null-coalescing operators as shorthand ("Ignore shorthand", p. 6).

**Nesting bonus** (`if`, ternary, `switch`, `match`, loops, `catch`): the
nesting level rises inside their bodies and branches, not in their conditions.
Closures and arrow functions add nothing to the enclosing callable; each is
measured as its own unit with the nesting level continued one deeper
(deviation: the whitepaper adds the lambda body to the enclosing method).

```php
if ($a) {                    // +1 (nesting=0)
    if ($b) {                // +2 (1 + nesting=1)
        foreach ($c as $d) { // +3 (1 + nesting=2)
            // ...
        }
    }
}
```

### Example

```php
// CCN = 4, Cognitive = 7
function processItems(array $data): void {
    if ($data) {                      // +1
        foreach ($data as $item) {    // +2 (1 + nesting=1)
            if ($item->isValid()) {   // +3 (1 + nesting=2)
                $this->process($item);
            }
        }
    }
}
```

### Interpretation

Inspect the recorded increments and locations. Several shallow decisions
and a nested block can produce the same score.

---

## NPath Complexity

**Collector:** `NpathComplexityCollector`
**Provides:** `complexity.npath`
**Level:** Callable

The switch recurrence is
`NPath(condition) + NPath(default range) + Σ NPath(case range)`. When a
`switch` has no `default`, the empty default range contributes one path for
"no case matched", like the empty `else` range of an `if` without `else`.

### Differences from CCN

| Aspect         | CCN                        | NPath                          |
| -------------- | -------------------------- | ------------------------------ |
| What it counts | Independent paths (linear) | All combinations (exponential) |
| Sequence       | Adds                       | Multiplies                     |
| `if + if`      | +2                         | x2 (2 x 2 = 4 paths)           |

### Formulas

**Sequence:** `NPath = NPath(A) x NPath(B)`

**Branching:**
```
if (cond) { then } else { else }
NPath = NPath(cond) + NPath(then) + NPath(else)

if (cond) { then }                 // no else: one skip path
NPath = NPath(cond) + NPath(then) + 1
```

**Loops:**
```
while (cond) { body }
NPath = NPath(cond) + NPath(body) + 1   // the +1 is the exit path
```

**Switch:**
```
NPath = NPath(cond)
      + NPath(default_range)
      + Σ (NPath(case_cond_i) + max(1, NPath(case_body_i)))

NPath(absent default_range) = 1   // no case matched
```

> **Note:** Nejmeh (1988) predates PHP's `??`, `??=` and `?->`. Coalescing
> operators use the ternary value-selection contribution (+2 ordinary paths);
> nullsafe accesses add one separate path per hop. At statement boundaries,
> `max(1, ordinary) + nullsafe` preserves the statement base. Two chained
> coalesces have NPath 4, like a nested ternary with three distinct outcomes;
> this retains the existing recurrence rather than counting runtime outcomes.

Bare blocks and `declare` bodies retain their statement-sequence products.
Expression slots in `unset`, dynamic `global`, and `static` initializers are
counted like other expression-bearing statements.

> **Note:** `NpathArithmetic` bounds sums and products at 1,000,000,000.
> The rule marks that bound as capped. Later statements may be absent from
> the reported top factors because sequence evaluation stops at the cap.
> The internal `npath-complexity.cap` entry carries the same observation
> to the CCN finding without coupling its rule to the NPath evaluator.

### Examples

```php
// NPath = 1
function simple(int $x): int {
    return $x + 1;
}

// NPath = 3, CCN = 3
function nested(int $x, int $y): int {
    if ($x > 0) {           // outer if: NPath(then) + 1 skip path
        if ($y > 0) {       // inner if: 1 + 1 skip path = 2 paths
            return $x + $y;
        }
        return $x;
    }                       // outer if: 2 + 1 = 3 paths
    return 0;
}

// NPath = 16, CCN = 5
function manyIfs(bool $a, bool $b, bool $c, bool $d): int {
    $result = 0;
    if ($a) $result += 1;
    if ($b) $result += 2;
    if ($c) $result += 4;
    if ($d) $result += 8;
    return $result;  // 2^4 = 16 combinations
}
```

### Interpretation

The model combines statement factors. Check whether the conditions permit
each combination before drawing conclusions about test coverage.

---

## Aggregation

All metrics are collected at the **Callable** hierarchy level and aggregated upward.
Concrete PHP methods and global functions are both represented as callables.

| Metric                 | Class               | Namespace and project      |
| ---------------------- | ------------------- | -------------------------- |
| `complexity.ccn`       | `sum`, `avg`, `max` | `sum`, `avg`, `max`, `p95` |
| `complexity.cognitive` | `sum`, `avg`, `max` | `sum`, `avg`, `max`, `p95` |
| `complexity.npath`     | `max`, `avg`        | `max`, `avg`, `p95`        |

NPath is never summed: the sum of path counts across callables is not a path
count of anything.

**Aggregated names:** `complexity.ccn.sum`, `complexity.ccn.avg`, `complexity.ccn.max`, `complexity.ccn.p95`, `complexity.cognitive.sum`, `complexity.npath.max`, `complexity.npath.avg`, etc.

## WMC (Weighted Methods per Class)

`CyclomaticComplexityCollector` publishes `MetricName::COMPLEXITY_WMC` for each
named class-like declaration. Its existing shared visitor records namespace,
name, physical position and line; the registrar index supplies the exact
declaration ordinal. Every named class, interface, trait and enum starts with
WMC zero, including those with no callables. Only methods owned by that exact
declaration contribute CCN; hooks and anonymous-class methods do not. The
roster and namespace state reset between files without another AST traversal.
The same sum records `wmc.methods` for nonempty populations: contributor
count, maximum method CCN, number sharing it and first such method's line
when known. This shows how much one method contributes and where to look.
Accessors contribute even when omitted from `size.method-count`. Neither
that count nor the class CCN maximum can recover the WMC breakdown.
`WmcRule` retains its thresholds and `excludeDataClasses` option.

Threshold messages compare the raw metric with the selected effective boundary:
equality "reaches" it, while a greater value "exceeds" it. A rounded display
value can look equal to the boundary even when the raw value exceeds it.

## Test ownership and Definition of Done

Owned tests live under `tests/Analysis/Evidence/Complexity/`: the unit test
classes cover the three collector/visitor families and four rules; the
integration test verifies WMC aggregation and reporting. The package is done
when every owned test class is discovered, collector `requires()`/`provides()`
sets and all rule IDs/channels/options are unchanged, and no old Complexity
production or test FQCN remains in this leaf.


## Declared forms and activation

Each options/level class declares its `RuleOptionKeySet` including value forms
and bands; `RuleOptionSurface` and `RulesSection` read it before construction.
Framework `enabled` belongs to the common root form, while a level declares its
own enabled slot. Owners build with `fromResolved`, never `fromArray` or constructor
reflection as a schema.

Top-level CCN/cognitive/NPath shorthand changes the callable band and preserves
the class band. A shorthand and an explicit write to the same expanded leaf
refuse in one layer; independent leaves such as callable.enabled are preserved.
Different layers merge the expanded leaves. A written NPath class band activates
without an extra true switch. An explicit class.enabled:false still turns it off.
DoD retains independent callable/class defaults, effective-band ordering and
pre-discovery refusal of every malformed authored layer. Metric algorithms and
all default band numbers are unchanged.

## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.

Callable and class-maximum populations are recorded before severity selection. Class coordinates are checked before reading their metric bags; a measured zero contributes one healthy judgement while an absent publication contributes one unjudged declaration. WMC retains its configured data-class exclusion.

Gate construction and lazy declaration-metric admission use Finding-owned
`AbstractRule` operations. Each rule retains its raw metric keys, coordinate,
ordered predicates and failure reasons; a refused coordinate never reads its
metric bag.
