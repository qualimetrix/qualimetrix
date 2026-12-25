# CodeSmell — Code Pattern Detectors

## Overview

The CodeSmell collector detects common anti-patterns and code smells in a single AST pass.

## Detected Patterns

| Type                | Description                                                                               | Example                                |
| ------------------- | ----------------------------------------------------------------------------------------- | -------------------------------------- |
| `goto`              | Usage of `goto`                                                                           | `goto label;`                          |
| `eval`              | Usage of `eval()`                                                                         | `eval($code);`                         |
| `exit`              | Usage of `exit()`/`die()`, including the PHP 8.4 call form `\exit()`                      | `exit(1);`                             |
| `empty_catch`       | Empty catch blocks, a comment-only body included; a foreach chain of attempts is exempt   | `catch (Exception $e) {}`              |
| `debug_code`        | Debug code                                                                                | `var_dump($x);`                        |
| `error_suppression` | The `@` operator                                                                          | `@file_get_contents()`                 |
| `count_in_loop`     | `count()` in loop condition                                                               | `for ($i = 0; $i < count($arr); $i++)` |
| `superglobals`      | Direct superglobal access                                                                 | `$_GET['id']`                          |
| `boolean_argument`  | `bool` parameter in a method/function/closure signature, not a property-hook setter value | `function save(bool $overwrite)`       |

## Metrics

Each type is collected as a `codeSmell.{type}` entry list (`MetricBag::entries()`), one
entry per occurrence, with `line` and an optional `extra` (type-specific auxiliary data,
e.g. the parameter name for `boolean_argument`).

`boolean_argument` entries additionally carry a `promoted` boolean: whether the flagged
parameter is a promoted constructor property (`public bool $x`, has parser visibility/
readonly flags) rather than a plain method/function argument. `BooleanArgumentRule`
excludes promoted entries by default (`flag_promoted_properties: false`) since a promoted
parameter declares a field, not a behavior switch — see
[`BooleanArgumentRule.php`](BooleanArgument/BooleanArgumentRule.php).

## Debug Functions

The following functions are detected:
- `var_dump`, `print_r`, `var_export`
- `dd`, `dump` (Laravel/Symfony)
- `debug_print_backtrace`, `debug_zval_dump`

`debug_backtrace` is not detected: it returns data and belongs to ordinary error handling.
A positional `true` second argument or named `return: true` is return mode only
for `print_r` and `var_export`. Calls inside methods named `dump`, `dd`, or
`debug` are still detected; an intentional call needs a reasoned `@qmx-ignore`.
Names are matched as written — `use function` aliases are not resolved.

## Superglobals

The following are detected as plain variables, literal variable-variable names
such as `${'_GET'}` or `${'_'.'GET'}`, and literal `$GLOBALS['_GET']` reads.
An unknown dynamic name such as `$$name` cannot be identified:
- `$_GET`, `$_POST`, `$_REQUEST`
- `$_COOKIE`, `$_SESSION`
- `$_SERVER`, `$_FILES`, `$_ENV`
- `$GLOBALS`

## Empty Catch: chain of attempts

An empty catch is exempt only when its `try` is a direct statement of a `foreach` body and can
end the search on success after work: it holds a `return` or `break`, or a
`continue` that skips statements after the try, at its top level or inside its `if` branches
(`ControlFlow/ChainOfAttempts.php`). A try nested deeper, one inside a closure, and one whose
`continue` skips nothing are reported.
`ControlFlow/AttemptWork` recognizes eager function, method, nullsafe method and
static calls, object construction, include, throw, shell execution and eval.
Deferred function-like bodies, first-class callable creation and PHP 8.6
partial application kept for later do not count as executed work; a pipe, and a
capture the pipe or an immediate call runs at once (`Core\Ast\CaptureInvocation`),
do. Eager receiver or argument evaluation still does.
A direct, top-level `if` in the `try` is treated as an early guard only when
its then-branch contains exactly one bare `continue` and later executed work
follows in the same `try`. Other branches keep their ordinary attempt semantics.
A `break`, `return`, extra then-branch statement, or guard placed in an
`else`/`elseif` or nested `if` retains the exemption because the same shape can
express a successful attempt.

## Usage

The collector and its co-located rules are registered automatically. Rules use the collected metrics to generate findings.

---

## Identical Sub-Expression Collector

A separate collector that detects identical sub-expressions indicating copy-paste errors or logic bugs.

### Detected Patterns

| Type                    | Description                                   | Example                                |
| ----------------------- | --------------------------------------------- | -------------------------------------- |
| `identical_operands`    | Same operand on both sides                    | `$a === $a`, `$x - $x`                 |
| `duplicate_condition`   | Repeated if/elseif/`else if` chain conditions | `if ($a) {} elseif ($a) {}`            |
| `identical_ternary`     | Same expression in both branches              | `$cond ? $value : $value`              |
| `duplicate_match_arm`   | Repeated match arm conditions                 | `match($x) { 1 => 'a', 1 => 'b' }`     |
| `duplicate_switch_case` | Repeated switch case values                   | `switch ($x) { case 1: ...; case 1: }` |

Side-effect expressions (function calls, method calls, etc.) are excluded from operands and
ternary branches. Conditions (`duplicate_condition`, `duplicate_match_arm`,
`duplicate_switch_case`) are compared with their calls, because a repeated call in a condition
chain is the typical copy-paste bug. An `else` holding nothing but an `if` continues the chain;
the visitor evaluates the chain once, at its head.

### Metrics

- `identicalSubExpression.{type}.count` — number of findings per type
- `identicalSubExpression.{type}.line.{i}` — line number of each finding

### Files

- `BooleanArgument/BooleanArgumentOptions.php` and `BooleanArgument/BooleanArgumentRule.php` — boolean-argument policy and options
- `ControlFlow/EmptyCatchRule.php` — empty-catch finding interpretation
- `RepeatedExpression/IdenticalSubExpressionOptions.php` and `RepeatedExpression/IdenticalSubExpressionRule.php` — repeated-expression policy and options
- `RepeatedExpression/IdenticalSubExpressionCollector.php` — repeated-expression collector implementation
- `RepeatedExpression/IdenticalSubExpressionVisitor.php` — repeated-expression AST traversal and delegation
- `RepeatedExpression/IdenticalSubExpressionFinding.php` — repeated-expression finding value object
- `RepeatedExpression/RepeatedExpressions.php` — binary/ternary structural equality and side-effect policy
- `RepeatedExpression/EquivalentSpellings.php` — spellings PHP reads as the same value (`TRUE`/`true`, `$a->x`/`$a->{'x'}`); array keys keep their written type
- `RepeatedExpression/ClassSpelling.php` — class names as PHP reads them: looked up case-insensitively, while `::class` yields the written spelling
- `RepeatedExpression/RepeatedConditions.php` — if, match, and switch repeated-condition policy; its companion dependencies are `RepeatedExpressions` and `IfChain`
- `RepeatedExpression/IfChain.php` — if-chain shape: an `else` holding only an `if` continues the chain
- `ControlFlow/ControlFlowSmells.php` — empty catches, goto, exit/die, and count/sizeof loop conditions
- `ControlFlow/ChainOfAttempts.php` — the foreach chain-of-attempts shape that exempts an empty catch
- `ControlFlow/AttemptWork.php` — recognizes work before a chain-of-attempts exit
- `Debug/DebugCodeSmells.php` — debug-call recognition
- `BooleanArgument/BooleanArgumentSmells.php` — boolean-argument and promoted-property policy
- `UnusedPrivate/UsageTrackingTrait.php` — records private member references while visiting a class or trait
- `UnusedPrivate/MemberReference/OwnClassReference.php` — reads the class position and the member name of a reference
- `UnusedPrivate/ForeignAttribute.php` — recognises a member marked with an attribute that is not PHP's own
- `UnusedPrivate/UnusedPrivateFacts.php` — the rows one file publishes about a class or a trait
- `UnusedPrivate/UnusedPrivateCompositionCollector.php` — joins class and trait facts of the whole run and publishes the metrics
- `UnusedPrivate/ReadTraits.php` — resolves the traits of a class among the read ones and removes the members they use
- `UnusedPrivate/MemberReference/LiteralCallableUse.php` — reads literal callables targeting that class through Core's `OwnCallable`; a callable text only as an argument
- `UnusedPrivate/MemberReference/OwnMemberText.php` — reads an own member named by text (`'self::m'`, `constant('self::C')`)
- `UnusedPrivate/` — declaration facts, collector, visitor, rule, options, trait usage resolver, and usage tracking
- `UnreachableCode/AlwaysEvaluatedOperands.php` — the operands PHP evaluates every time it evaluates an expression, through which a nested `exit`/`throw` ends the run
- `UnreachableCode/` — collector, visitor, rule, and options for unreachable statements
- `ParameterCount/` — parameter collector and visitor, value-object constructor classification, long parameter list rule, constructor overinjection rule, and their options

`ParameterCountVisitor` publishes `code-smell.is-vo-constructor` as decided by `ValueObjectClassification`: for a readonly class whose constructor promotes every parameter, has an empty body, and whose class exposes at least one promoted property (publicly readable, or returned as exactly `return $this->name;` directly by a method of the class itself). The decision is taken when the class closes, because the exposing getter may follow the constructor; a nested class-like keeps its own frame. `LongParameterListRule` reads the flag to choose VO thresholds, and `ConstructorOverinjectionRule` abstains from flagged constructors through its `value-object-constructor` gate, so a VO constructor is judged by one rule only.

`ParameterCountVisitor` also publishes `code-smell.is-injection-constructor` (value 1, key absent otherwise) for every `__construct` of a class-like (case-insensitive; classes, abstract classes, interfaces, traits and anonymous classes) that is not a value-object constructor. It is the same population `ConstructorOverinjectionRule` admits through its `constructor-name`, `class-context` and `value-object-constructor` gates, which are unchanged; `LongParameterListRule` abstains on the flag through its `injection-constructor` gate, so every constructor has one owner: a value-object constructor belongs to `long-parameter-list` (VO thresholds), any other constructor to `constructor-overinjection`. A global function named `__construct` has no class context and stays with `long-parameter-list`. When `constructor-overinjection` is disabled or filtered out by `--only-rule`, the constructors it owns are judged by no rule. `ConstructorOwnershipEquivalenceTest` runs both rules over every constructor kind and fails when the two conditions diverge.

> **Note:** a getter returning a derived value (`$this->name->value`, an array built from properties) is not exposure, nor is a return inside a closure or arrow function (services pass `fn() => $this->dependency` to lazy factories), and a getter in a used trait is not seen: the trait's body is its own class-like frame, separate from the classes that use it. Widening the reading to any property inside a returned expression was measured to re-admit services returning `new Result($this->dependency)`.

`CodeSmellVisitor` owns AST traversal/delegation and only three residual one-node projections: `eval`, error suppression (including its direct function-name payload), and direct superglobal access. `ControlFlowSmells` owns only empty catches (including the foreach chain-of-attempts exception), `goto`, `exit`/`die`, and `count`/`sizeof` calls in `for`, `while`, and `do` conditions. Debug and boolean-argument policy stay in their named child subjects.

The complete repeated-expression stack is collector → visitor → `RepeatedExpressions` / `RepeatedConditions` / `IfChain` → finding VO. `RepeatedConditions` calls `RepeatedExpressions` only for structural equality and `IfChain` to flatten an `else if` chain; the visitor asks `IfChain` for the continuations of a chain head so that a continued `if` is not evaluated twice. `CodeSmellVisitor` asks `ChainOfAttempts` for the exempt tries of each `foreach` and passes the verdict to `ControlFlowSmells`. Direct companion tests own semantic matrices (`ControlFlowSmellsTest`, `ChainOfAttemptsTest`, `DebugCodeSmellsTest`, `BooleanArgumentSmellsTest`, `RepeatedExpressionsTest`, `RepeatedConditionsTest`, `IfChainTest`); visitor tests own traversal/delegation and residual projection. `CredentialLiteralsTest` owns the seven credential-literal shapes and exclusions; the credential visitor test owns delegation.

The only internal dogfood control is `CredentialLiterals` `@qmx-ignore health.cohesion -- Stateless credential-literal shapes share one classification policy and location boundary.` It is a structural explanation, not a metric behavior change or baseline debt. `HardcodedCredentialsVisitor` carried a matching `design.data-class` control until that rule was corrected to gate on a low share of functional public methods; a delegating traversal adapter is no longer read as a data surface.


## Private-member declaration evidence

`UnusedPrivateVisitor` and `UnusedPrivateCollector` retain one exact record per
named declaration. Conditional declarations sharing a name keep independent
member definitions and references; nested anonymous classes do not contribute
to an enclosing class's unused-member evidence.

The verdict needs the used traits, which other files may declare, so it is run-wide.
`UnusedPrivateCollector` publishes per declaration the members its own file leaves
unused (a class) or the members its code uses (a trait), and
`UnusedPrivateCompositionCollector` joins them and publishes
`code-smell.unused-private.total` and its entries. A class with a leftover member and
an unread trait publishes neither, and the rule's `published-value` gate counts it as
not judged.

A member counts as used when the class names it on any receiver, not only on one proven
to be its own object: advice to delete a used member is a fatal error, and the forms that
make a value the own type (`instanceof self`, documented types, results of calls) are open.
Measured on two applications and three vendor corpora, the name rule removed seven findings,
all false, and no true one. A pair `[$value, 'method']` still needs a proven own object,
because a two-item array is usually data. Cohesion keeps the proven receivers of Core's
`OwnObjectVariables`: there an extra reference changes a metric.

A member marked with an attribute that is not PHP's own is not a candidate, because
a library uses it by reflection ([decisions](DECISIONS.md)). `ForeignAttribute` compares the resolved
name with Core's `PhpBuiltinClassRegistry`. What the marked member uses is still
recorded, and a marked magic method still opens the class. The price is that a dead
member with such an attribute is not reported.

## Rule option key declarations

`BooleanArgumentOptions`, `CodeSmellOptions`, `ConstructorOverinjectionOptions`,
`ErrorSuppressionOptions`, `IdenticalSubExpressionOptions`,
`LongParameterListOptions`, `UnreachableCodeOptions` and `UnusedPrivateOptions`
declare their accepted option keys through
`RuleOptionsInterface::acceptedOptionKeys()`. Each declaration transcribes the
class's own constructor parameters plus its shorthand keys —
`threshold`/`vo-threshold` for `LongParameterListOptions`, `threshold` for
`ConstructorOverinjectionOptions` and `UnreachableCodeOptions`. Those
declarations are what `RuleOptionKeyRecognition` compares an incoming key against: a
key none of them knows is refused with exit 3, at the rule's own level and
inside a level slot alike.

## Locality

This README is part of the subject boundary: keep its production code, tests, fixtures, support, and documentation with the named owner. External consumers use declared contracts only; mutable runtime state has one owner, reset point, and typed readers. Composition-only access to a private declaration requires a reviewed exact binding, not a generic qmx permission.

Code-smell occurrence rules decode native entry subjects and account occurrences before finding construction. Allowed-name filtering and promoted-property filtering use the same ordered declaration as direct eligibility; malformed extras bypass only the native name predicate, while an empty string reaches it. Metric-backed rules account published zero before severity selection and retain their configured kind, constructor, class-context and value-object exclusions.

Gate construction and lazy declaration-metric admission use Finding-owned
`AbstractRule` operations. Each rule retains its raw metric keys, coordinate,
ordered predicates and failure reasons; a refused coordinate never reads its
metric bag.
