# Allowed dependencies
<!-- man: guide allowed-dependencies -->
<!-- man: config architecture.allow -->

Between [layers](layers.md), `allow` permits the target layer, `relations` limits the kind of use and `exposes` selects the classes available to callers. Inside one layer, [encapsulation](#contract-leak) can keep internal types out of its contract.

## Layer Violations
<!-- man: rule architecture.layer-violation -->

**Rule ID:** `architecture.layer-violation`

### What it measures

Detects dependencies between **named layers** in your project that the architecture policy does not explicitly allow.

In each view Qualimetrix assigns each class to **at most one layer**. When several layers match, the first in declaration order wins. For each recorded dependency (such as `extends`, `implements`, a type hint or a static call) between different layers, the rule checks whether the source layer allows that target and relation.

By default, the rule skips dependencies with an unassigned endpoint. Check coverage before treating a clean report as evidence of isolation.

### Why it matters

Layered architecture is a contract: each layer is allowed to depend on a fixed set of others. When that contract erodes, problems compound:

- **Implementation leaks across boundaries.** Controllers reach into repositories, services skip the domain, repositories call back into infrastructure. Each shortcut makes the next one easier.
- **Refactoring becomes risky.** Moving a class breaks code in places nobody expected to look. The "blast radius" grows unbounded.
- **Tests stop being isolated.** A unit test for a service ends up needing the controller layer because of an accidental upward dependency.
- **Architecture documents lie.** The diagram says "Controller -> Service -> Repository", but the actual edges form a mesh. New developers learn the diagram, then learn that the codebase ignores it.

Declaring layers as YAML and enforcing them in CI turns the architecture diagram into something the build can verify.

### Options { #layer-violation-options }

| Option     | Default   | Description                                                                                                                  |
| ---------- | --------- | ---------------------------------------------------------------------------------------------------------------------------- |
| `enabled`  | `true`    | Enable or disable this rule. It has no work without a declared view. An explicitly empty effective `layers` list is invalid. |
| `severity` | `warning` | Severity used for every reported `architecture.layer-violation`. Allowed values: `info`, `warning`, `error`.                 |

```yaml
rules:
  architecture.layer-violation:
    enabled: true
    severity: error
```

Layer-violation findings belong to the source declaration. Git reports,
including `--report-strict`, retain them only when the source file changed.
Changing only the target does not retain an outgoing violation.

The seven configuration diagnostics of `architecture.layer-declaration` — `architecture.coverage-gap`,
`architecture.unreachable-layer`, `architecture.pending-layer-matched`,
`architecture.potential-shadow`,
`architecture.view-refinement`, `architecture.empty-template` and `architecture.required-root` — have no severity options of their own; they
gate the run unconditionally instead of going through `fail_on`. See the note
under [Coverage modes](coverage.md#coverage-modes).
[`architecture.unmatched-exclude`](layers.md#unmatched-exclude) has none either, for the
opposite reason: it is an ordinary finding at a fixed `warning`, and `fail_on`
is what decides whether it stops the run.
[`architecture.doubted-assignment`](coverage.md#doubted-assignment) has none because it is
information at a fixed `info`, which no `fail_on` threshold reaches.

The CLI aliases are `--layer-violation` for the `enabled` option and
`--layer-violation-severity` for the severity, matching the convention used by
other architecture rules. The unassigned-class gate moved to its own rule and
its own alias, `--unassigned-class-mode` — see
[Unassigned classes](coverage.md#unassigned-class).

<!-- llms:skip-begin -->

### Examples

**Forbidden — controller talks to a repository directly:**

```php
// src/Controller/UserController.php
namespace App\Controller;

use App\Repository\UserRepository;   // BAD: controller -> repository
use Symfony\Component\HttpFoundation\Response;

final class UserController
{
    public function __construct(private UserRepository $users) {}

    public function show(int $id): Response
    {
        return new Response($this->users->find($id)->getName());
    }
}
```

With `controller: [service]`, the `UserRepository` constructor type creates a forbidden dependency. Calling `find()` on the instance adds no separate edge.

**Allowed — go through the service layer:**

```php
// src/Controller/UserController.php
namespace App\Controller;

use App\Service\UserPresenter;       // OK: controller -> service
use Symfony\Component\HttpFoundation\Response;

final class UserController
{
    public function __construct(private UserPresenter $presenter) {}

    public function show(int $id): Response
    {
        return new Response($this->presenter->render($id));
    }
}

// src/Service/UserPresenter.php
namespace App\Service;

use App\Repository\UserRepository;   // OK: service -> repository

final class UserPresenter
{
    public function __construct(private UserRepository $users) {}

    public function render(int $id): string
    {
        return $this->users->find($id)->getName();
    }
}
```

<!-- llms:skip-end -->

**See also:**

- [`architecture:test-policy`](policy-tests.md) — check that the policy allows and forbids what you mean
- [`architecture.internal-access`](#internal-access) — an allowed layer whose internal class is used
- [Will a baseline hide a new dependency?](../../guides/modular-monolith-boundaries.md#c6-will-a-baseline-hide-a-new-dependency) — what an accepted violation covers

## Same-instance allows (capture-binding in the allow-list)
<!-- man: config architecture.allow.NAME.allow_cross_instance -->

A wildcard allow like `'app-*': ['domain-*']` lets `app-Order` depend on every `domain-X`, defeating bounded-context isolation. Bind the captured name on both sides instead:

```yaml
allow:
  'app-{m}':
    - 'domain-{m}'      # same-{m} only — app-Order may use domain-Order, NOT domain-Inventory
    - shared-kernel
```

`{m}` on the source side establishes a binding; `{m}` on the target side requires the **same** captured value. The variable name is local to the entry — `{m}` here is unrelated to any `{m}` elsewhere.

A wildcard-on-both-sides entry like `'domain-*': ['domain-*']` is still legal but surfaces a configuration-load **warning** through the user logger — you almost certainly meant `'domain-{m}': ['domain-{m}']`. To silence the warning when the all-to-all permission is intentional, switch to long-form and set `allow_cross_instance: true`:

```yaml
allow:
  'domain-*':
    - target: 'domain-*'
      allow_cross_instance: true   # acknowledge — any domain-* may depend on any domain-*
```

## A permission for one instance { #one-instance }

Name the instance when one context needs something the others do not:

```yaml
layers:
  - name: fields
    patterns: ['App\Fields\**']
  - name: '{bc}-admin'
    patterns: ['App\{bc}\Admin\**']
allow:
  '{bc}-admin': []
  Billing-admin: [fields]   # added to what '{bc}-admin' permits
```

An exact name is accepted as a source or target, and in [`forbid_reach`](reachability.md#forbidden-reach), if a template of the view could produce it. A captured value is one part of a namespace segment, so it contains no hyphen. Names are case-sensitive. An exact source declares no captures, so its targets cannot use `{bc}`: write `Billing-domain`.

Loading the configuration cannot tell whether the instance exists. If a complete run does not produce it, [`architecture.empty-template`](coverage.md#empty-template-diagnostic) fails the run and suggests the closest name. In a base configuration shared by projects that may lack the context, use a glob or a capture: a selector that matches no layer is not an error.

## Exact allow cycles (default policy)
<!-- man: config architecture.views.NAME.acyclic -->

The load-time check covers exact permissions only. During analysis [group cycles](cycles.md#group-cycle) also cover dependencies allowed by wildcard and captured selectors.

With `acyclic: true` (the default; only a [named view](views.md) can change it), Qualimetrix projects every exact-source to exact-target
allow entry into a declared layer graph. That graph must be a DAG. An exact
self-reference, a mutual pair, or a longer directed cycle fails immediately
with exit 3; analysis does not start. This validates the declared
module topology independently of `architecture.circular-dependency`, which
detects cycles actually present between classes.

```yaml
allow:
  application: [domain]
  domain: [application] # rejected: application -> domain -> application
```

Exact self-references were previously stripped silently, and mutual exact
permissions produced only a warning. Remove redundant self-edges. For a cycle,
remove or reorient at least one allow edge so the module dependency direction
is acyclic. Different `relations:` filters do not make opposing permissions
acyclic. The refusal names one cycle; another can appear once it is resolved.

### Intended return direction (`allow_cycle`) { #allow-cycle }
<!-- man: config architecture.allow.NAME.allow_cycle -->

To keep the check while one module deliberately calls back, mark that direction:

```yaml
allow:
  billing: [catalog]
  catalog:
    - target: billing
      relations: [type_reference]   # optional: only these uses are covered by the mark
      allow_cycle: true
```

The marked direction no longer counts as part of a cycle, neither at load time nor during analysis. The mark changes nothing else: `relations`, `exposes`, `forbid_reach` and class cycles apply as before.

- **The unmarked directions still form no cycle.** A new permission against that order is refused. A longer cycle that passes through a marked direction is accepted, so mark the direction you regard as the exception.
- **A mark covers what its own entry permits**, even if a wildcard permits the same use. With `relations: [type_reference]` above, a `new Invoice()` in `catalog` that only a wildcard allows still counts towards a [group cycle](cycles.md#group-cycle).
- **Both layers must be named exactly.** A wildcard or capture on either side is refused. In a view with templates, write the [name of the instance](#one-instance), and add the marked entry beside the wildcard that already permits the direction.
- **Contradictions are refused:** the same target with and without the mark, and a mark in a view with `acyclic: false`.
- **A mark that closes no cycle is refused** in a view without templates: remove it when the opposite permission goes. A view with templates is not checked for such marks, because its layers are unknown at load time. Review them there by hand.

Glob and captured selectors are not projected into this static graph. Their
concrete layer matches can be produced only after observation-driven template
expansion, so projecting the selector strings would invent edges. Wildcard
self-shaped entries remain legal and retain the warning described above.

## Restricting allowed dependencies by relation kind (`relations:`)
<!-- man: config architecture.allow.NAME.relations -->

A plain `allow` entry answers "may A depend on B?". The long form adds an optional `relations:` whitelist that restricts **how** the dependency may be expressed.

```yaml
allow:
  domain:
    - target: contracts
      relations: [implements, extends]    # inheritance only — no method calls or instantiation
    - target: vendor
      relations: [extends]                # may subclass vendor types only
```

Bare allow entries (`allow: { domain: [contracts] }`) keep "any relation kind" semantics.

Available relation tokens come from two sources. **Direct values** mirror `Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType`:

```
extends, implements, trait_use,
new,
static_call, static_property_fetch, class_const_fetch,
type_hint, property_type, constant_type,
catch, instanceof,
attribute, attribute_argument, docblock
```

**Aliases** are configuration-layer shorthand that expand to constituent direct values:

| Alias            | Expands to                                                  |
| ---------------- | ----------------------------------------------------------- |
| `inheritance`    | `extends`, `implements`, `trait_use`                        |
| `static_access`  | `static_call`, `static_property_fetch`, `class_const_fetch` |
| `type_reference` | `type_hint`, `property_type`, `constant_type`               |
| `runtime_check`  | `catch`, `instanceof`                                       |

`attribute`, `attribute_argument` and `docblock` have no aliases. You can mix aliases and direct values in `relations:`. Qualimetrix removes duplicates after expansion.

**PHPDoc dependencies.** With `use App\Domain\Order;`, a method annotated
`@param list<Order> $orders` adds a `docblock` dependency on `App\Domain\Order`
at the tag line. A native reference to the same class counts separately.
To allow both, include `docblock` alongside `type_reference` in `relations:`.
To omit documented references from class cycles only, use:

```yaml
rules:
  architecture.circular-dependency:
    ignore-relations: [docblock]
```

Layer checks, group cycles and graph exports still include them.

Qualimetrix reads `@param`, `@return`, `@var`, `@property`, `@property-read`,
`@property-write`, `@method`, `@throws`, template bounds, `@extends`,
`@implements` and `@use` inside named class-like declarations. Generic
arguments such as `class-string<Order>` count. Local aliases and template
parameters shadow class names. `@see` and `@mixin` add no dependencies.
An explicit class import such as `use Vendor\Resource;` takes precedence
over the pseudo-type `resource`. Without an import, `Resource` is treated
as a pseudo-type even if your namespace declares that class. Use a fully
qualified name such as `\App\Resource` to refer to it.

Comments on empty statements and trailing comments without a statement
contribute no references. A block contributes no references if a
supported tag cannot be parsed, parsing exceeds the repeated-read limit,
or a single top-level tag exceeds 384 opening delimiters (`(`, `[`, `{`, `<`),
question marks and nested tags combined. Quoted strings and prose skipped
by the parser do not count. When the parser looks ahead for a matching
HTML end tag, it can count later tags toward the current limit. If that block
could introduce aliases or templates, Qualimetrix also skips ambiguous
unqualified names in its scope. For a class comment this can affect
every method in that class. Neither limit produces a separate diagnostic.
The file remains eligible for analysis. Documented references keep their
kind even inside attribute arguments.

An anonymous class nested inside a named class contributes its `extends`,
`implements`, `trait_use`, and `attribute` edges to `relations:` filtering
exactly as a named class's own would, with the enclosing class as the edge's
source — `relations:` restricts *how* a dependency may be expressed, and that
question is unaffected by whether the target belongs to the enclosing class
or to an anonymous class nested inside it. This is the one place the two
cases stay symmetric: [membership](layers.md#membership-beyond-namespace-patterns) treats them differently, `relations:`
does not.

`relations: ~` is the same as leaving `relations:` out: the target allows any relation.

When multiple allow targets within one source resolve to the same target layer (for instance via overlapping glob selectors), their permissions **union**. If any matching entry uses the bare/short form (no `relations:`), the union is "all relations allowed" — short-form dominates.

> **Note.** There is currently no instance method-call relation kind in the collector — only `static_call`. Track instance calls via the broader `type_reference` alias if your policy needs to constrain them.

Type shape is not a relation token. Nullable, union, intersection and DNF
retain their position: parameter/return is `type_hint`, a property or promoted
parameter is `property_type`, and a typed constant is `constant_type`. Graph JSON always publishes `shape` as an object mapping each type position
to its sorted observed shape names (`single`, `nullable`, `union`,
`intersection`, `dnf`), for example `{"property_type": ["nullable"],
"type_hint": ["union"]}`. An edge with no type-shape facts has `shape: {}`. `union_type` and `intersection_type` are no longer accepted in `relations:`.

### Attribute arguments have their own relation kind

Everything referenced inside an attribute's **arguments** — `Repo::class`, `Foo::BAR`, an enum case, `new Foo()`, and the signature and body of a closure or arrow function there (PHP 8.5) — is recorded as `attribute_argument` ("uses in attribute argument") instead of `new`, `class_const_fetch` and the like. The attribute's own name keeps `attribute`; `extends`, `implements` and `trait_use` keep their kinds; type edges inside arguments carry no `shape`. Coupling values (CBO, Ce/Ca, instability, ClassRank, namespace coupling) are unchanged: they count distinct targets, not edges.

`attribute_argument` joins no alias. A `relations:` list that used to admit such a reference through `static_access`, `new` or another alias now reports `architecture.layer-violation`, for example `Layer "domain" must not depend on layer "infra" (App\Domain\E → App\Infra\Repo, uses in attribute argument)`. Add `attribute_argument` to `relations:` to allow it. The `edge.type` of the affected baseline entries changes, so each shows up as one stale entry and one new one; see [Baseline](../../usage/baseline.md).

## Does a permission still have a consumer? { #direction-use }
<!-- man: rule architecture.direction-use -->
<!-- man: config architecture.require_use -->

**Rule ID:** `architecture.direction-use`

**Severity:** Error (fixed)

Select an exact `allow` direction when you want to remove the permission
as soon as the last internal reference disappears. This project validator
is enabled by default and checks only the directions you list. It runs
independently of `architecture.layer-declaration` and `architecture.layer-violation`.
Its only rule setting is `enabled`. A project error survives baseline,
inline and path suppressions, and Git projection.

```yaml
paths: [src, tests]
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - {name: billing, patterns: ['App\Billing\**']}
  allow:
    orders:
      - {target: billing, relations: [type_reference, docblock]}
  required_roots:
    src/Orders: [orders]
  require_use:
    directions:
      - {from: orders, to: billing, roots: [src/Orders]}
```

```bash
bin/qmx check --strict-policy --format=json
```

Suppose `OrderService` accepts a Billing `Invoice` and its PHPDoc mentions
`list<Receipt>` from Billing. Removing the parameter leaves the `docblock`
reference. Remove that too, keeping both layers populated, and a complete
check reports `unused`. Remove the permission and its `directions` entry
together with any matching reserve. If the list becomes empty, remove `require_use`.

### What counts

One direct static reference of a permitted kind between project declarations
with certain layer assignments suffices. `from` is the consumer layer.
All its members count, including those outside the listed directories.
Placement errors remain separate. A forbidden kind cannot prove use.
Visibility, cycle marks, suppressions, baselines and Git report filters do
not change the evidence. A reference can also violate `exposes`.
The check makes no claim about runtime calls, container wiring, indirect
paths, individual class pairs or use of every exported type.

### Reading the result

| `status`          | Meaning and action                                                                                                                                                                           |
| ----------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `witnessed`       | Inspect the reported site. If the direction has a reserve, remove the stale reserve (error).                                                                                                 |
| `unused`          | No eligible reference remains (error). Remove the grant or document a planned use.                                                                                                           |
| `exempt`          | Absence is proven and a reserve explains it. Review the reason when the design changes.                                                                                                      |
| `stale-reference` | Complete template expansion shows the named instance is missing (error). Correct the target and its references, even if reserved. `architecture.empty-template` can report it independently. |
| `unknown`         | Inspect `reasons` and any known `breaches`. A reserve cannot resolve missing evidence.                                                                                                       |

For a planned integration, add this list **inside** `require_use`:

```yaml
reserves:
  - {category: directions, from: orders, to: billing, reason: 'Invoice imports start next release'}
```

Before concluding absence, QMX must establish project declarations on both
sides, stable ownership and coverage of all possible consumers. Check
Composer `autoload` and `autoload-dev`, including classmaps and individual
files. If `tests/` could contain the only consumer, scanning just `src/`
can give `unknown` even with a passing required root. Include the missing
paths in project configuration. A file exception does not prove absence.
An unresolved target, a vendor-only layer or an ambiguous assignment can
also prevent a decision. A site counts through a gap only if both owners
are certain. An unscanned directory or a parse failure can hide another
declaration with different capitalization. If that spelling could change
a case-sensitive layer match, the answer can be `unknown` even with a
visible reference. In that case a reserve cannot be declared stale.

Proving absence requires an applicable PSR-4 directory in the project's
autoload policy. With only PSR-0, `classmap` or `files`, QMX can still show
a verified use, but absence stays `unknown`. If QMX cannot read all mappings
or finish checking their targets, `omissions` reports that limitation.

**PSR-4 at the project root.** With `"psr-4": {"App\\": ""}` and
`paths: [.]`, even an empty `vendor/`, `.git/` or `node_modules/` directory
prevents QMX from proving absence. QMX skips these directories without
listing them. Without a verified use, the answer stays `unknown` even with a reserve.
Adding `exclude` leaves that gap in place. Setting `paths: [src]` leaves
the declared root unscanned. If the project code lives under `src/`, map
the prefix to `src/` in Composer and include that directory in the analysis.

The same limit applies to skipped directories inside a PSR or `classmap`
root. Composer can build optimized classmaps from PSR directories, including
sources QMX skips such as `.inc`, `.hh` and `.PHP`. Even when optimization
omits the configured `vendor/` directory, ordinary PSR lookup can still
reach it. Explicit classmaps and package mappings can also expose files
independently. QMX does not infer a directory's contents from the loader mode.

On a completed run, a known error gives exit 2 even with `--fail-on=none`.
If a proven site cannot fit in the report, the answer is `unknown` and
any stale reserve error remains visible. Under `--strict-policy` an
unresolved project obligation takes precedence (4). A retained site with
`partialRanking: true` still proves use. All views share the direction
check's limits per run: 4,000,000 work units, 128 MiB of accounted memory
and 8 MiB for site details after escaping. If a limit interrupts the search,
unchecked candidates prevent a conclusion of `unused` or `exempt`.

**See also:**

- [Architecture configuration](../../getting-started/configuration.md#architecture) — selection, grants and imports
- [Required roots](coverage.md#required-roots) — check the location of consumers
- [Policy evidence](../../usage/output-formats.md#direction-evidence) — read the witness and origins

## Public surfaces { #internal-access }
<!-- man: rule architecture.internal-access -->
<!-- man: config architecture.layers.exposes -->

**Rule ID:** `architecture.internal-access`

Let Orders use Billing, but only through its contract:

```yaml
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - name: billing
      patterns: ['App\Billing\**']
      exposes: ['App\Billing\Contract\**']   # the rest of Billing is internal
  allow:
    orders: [billing]
```

To expose just the invoice type, replace the list with `exposes: ['class(App\Billing\Invoice)']`. `App\Billing\Invoice\Internal` can still belong to Billing and stays private. The [bare name](layers.md#type-patterns) would expose both.

Omit `exposes` to open the whole layer; `exposes: []` closes it to every other layer. The patterns never assign classes to a layer. For a template that gives every module its own contract, see [C5](../../guides/modular-monolith-boundaries.md).

For each dependency with assigned endpoints in different groups, first check `allow`, including instance bindings and `relations`. A denial belongs only to `architecture.layer-violation`. If allowed, the target class must match a pattern in the target group's `exposes` list. Otherwise the source declaration gets an internal-access finding. Use a public contract or agree a wider surface with the owner.

Enabled by default, this rule accepts `enabled` and `severity` (`info`, `warning` by default, or `error`). For all boundary checks use `--only-rule='architecture.*'`; selecting only forbidden edges skips internal access. Set `--rule-opt=architecture.internal-access:severity=error` to escalate it. Source suppression and [baseline counts](../../usage/baseline.md) work as for forbidden edges.

**See also:**

- [`architecture.layer-violation`](#layer-violations) — the layer itself is not allowed
- [Allow a public contract](../../guides/modular-monolith-boundaries.md#c5-how-do-i-allow-a-public-contract-and-catch-internal-access) — an example of `exposes`

## Contract leaks { #contract-leak }
<!-- man: rule architecture.contract-leak -->
<!-- man: config architecture.layers.encapsulation -->

**Rule ID:** `architecture.contract-leak`

### What it measures

An exposed class or interface refers directly to a type outside `exposes` in the **same concrete layer**. The rule reports the reference at its source even if nobody calls the API yet. Each view and each template instance has its own boundary. These references do not participate in group cycles.

Scope the layer to the module namespace. A catch-all pattern such as `**` can also assign external names to the layer, so extending `RuntimeException` can count as a reference to an internal type. Both modes use the ordinary dependency graph, which retains only `extends` references to PHP built-in classes and interfaces.

| `encapsulation`      | References reported                                                                       |
| -------------------- | ----------------------------------------------------------------------------------------- |
| `default` or omitted | None                                                                                      |
| `signature`          | Direct `extends` and `implements`, plus native types in public and protected declarations |
| `strict`             | Every recorded direct dependency, including private members and method bodies             |

`signature` checks method parameters and returns, properties and typed class constants, including each named type in a union or intersection. Protected members count even in final classes. A promoted parameter counts if either the constructor or the property is public or protected. An explicit `set` hook parameter, including on a promoted property, follows setter visibility: `private(set)` excludes that parameter even when the property type is public.

Private-only types, closures, nested anonymous class declarations, trait uses, attributes, body expressions and PHPDoc fall outside `signature`. Neither mode infers types or follows indirect dependencies.

### Configuration

```yaml
# qmx.yaml
architecture:
  layers:
    - name: billing
      patterns: ['App\Billing\**']
      exposes: ['App\Billing\Contract\**']
      encapsulation: signature
rules:
  architecture.contract-leak: {enabled: true, severity: warning}
```

```bash
bin/qmx check src/ --only-rule=architecture.contract-leak --rule-opt=architecture.contract-leak:severity=error
```

The rule is enabled by default. `severity` accepts `info`, `warning` (default) or `error`. Both active modes require a nonempty `exposes` list. Unknown modes are refused.

!!! warning
    If a typo in `exposes` leaves no matching class, the rule has no exposed source to check. Widening `exposes` can also hide a leak by making the target public. Pin a known refusal with a [policy test](policy-tests.md#signature-probes). Check source suppressions and [baseline counts](../../usage/baseline.md) when a finding disappears.

<!-- llms:skip-begin -->
### Example

```php
namespace App\Billing\Contract;

use App\Billing\Internal\Payment;

interface Checkout
{
    public function pay(): Payment; // signature and strict
}

final class Receipt
{
    public function number(): string
    {
        return (new Payment())->number(); // strict only
    }
}
```

### How to fix

Return an exposed value object such as `PaymentReceipt` from `Checkout::pay()`. Under `strict`, move the construction of `Payment` into an internal implementation and pass the receipt number to `Receipt` as a string.
<!-- llms:skip-end -->

## Suppression

Text reports show the source line recorded for the dependency. For a multiline
`instanceof`, this is the start of the expression, which can precede the type
name. Use that line when placing a next-line suppression.

<!-- llms:skip-begin -->
Per-class or per-method `@qmx-ignore` works the same way as for any other rule:

```php
/**
 * Temporary shortcut while the new presenter is being introduced.
 *
 * @qmx-ignore architecture.layer-violation reason="legacy hotfix, see ticket #1234"
 */
final class LegacyAdminController
{
    public function __construct(private UserRepository $users) {}
    // ...
}
```
<!-- llms:skip-end -->

To suppress a layer violation, address the exact channel: `@qmx-ignore architecture.layer-violation` on the source declaration suppresses its outgoing projections. A target annotation does not suppress them and may be unused when its coverage can be judged. `architecture.layer-violation.*` matches nothing; `architecture.*` also matches `architecture.cycle-edge`. Project diagnostics have their separate [selection doors](coverage.md#layer-declaration).

!!! info "Deviation from original spec"
    Layer matching is logical; the finding subject is the exact source declaration.
    An unowned target produces one finding; an owned target produces one projection
    per exact target declaration. These count units share occurrence identity
    from view, exact source, logical target and dependency kind; selecting or renaming
    target files cannot change it. An unknown target's physical file and
    declaration cardinality cannot be inferred. A comparable source file can
    establish a present edge during `check`. Proving its absence or lowering
    its accepted count requires coverage of the whole recorded region.
    Symbol/namespace controls judge the source of each projection.
    Next-line/file controls use the physical dependency site. Repeated identical
    edges retain one count-bounded baseline identity without using its presentation line.

**Global and per-rule `suppress_namespaces` / `suppress_paths` apply to the violation's source.** Paths match the physical dependency site; namespaces match the source declaration. Excluding only the target does not suppress a violation. Declared project-scoped channels, including class-cycle summaries and diagnostics, remain exempt from global filters. The per-rule form limits suppression to the explicitly named producer:

```yaml
rules:
  architecture.layer-violation:
    suppress_namespaces:
      - subtree: App\Legacy
    suppress_paths:
      - subtree: src/Legacy
```

The framework (`RuleOptionsBuild`) extracts `suppress_namespaces` / `suppress_paths` for producers that report on code before building their Options. Some producers [refuse a non-empty list at load](../../getting-started/configuration.md#per-rule-project-scoped-producers) (exit 3). Among the architecture rules these are `architecture.direction-use`, `architecture.layer-declaration` and `architecture.unassigned-class`: their findings are about the project and cannot be addressed by path or namespace. For cycles, narrow what counts as an edge with [`ignore-relations`](cycles.md#ignoring-dependency-kinds); the rule's page says what else applies. Per-rule exclusions are counted and reported like those of other rules; see [Visibility](../../getting-started/configuration.md#rules).

## Implementation notes

- **Six membership criteria, default `match: any`.** Membership is decided by `patterns`, `suffix`, `attributes`, `member_attributes`, `implements`, `extends` — combined per-entry via `match: any` (default) or `match: all`. The default lets the rule meet legacy code where naming and namespace conventions are inconsistent.
- **Declaration order.** A more specific pattern has no automatic priority. Place it before a broader pattern if it should win.
- **Templates expand by observed binding tuples, after collection.** A template layer like `'domain-{module}'` is expanded by `LayerExpansionStage` (which runs between Collection and RuleExecution), producing one concrete `LayerDefinition` per binding tuple actually observed in the codebase — never the cartesian product of distinct values. Capture-binding in the allow-list (`'app-{m}': ['domain-{m}']`) ships in the same release as the templates themselves, not as a follow-up.
- **`relations:` is a whitelist; aliases expand reflectively.** Long-form allow targets accept a `relations:` list that constrains which `DependencyType` kinds are permitted. Direct values are validated against `DependencyType::cases()` reflectively, so adding a new dependency kind to the collector automatically becomes accepted in YAML. There is no `forbid_relations:` — whitelist-only avoids resolution ambiguity and the maintenance cost of a parallel enum.
- **Vendor namespaces are first-class layers.** Name patterns work on external edge ends. `extends` and `implements` follow exactly placed installed declarations as data; missing, conflicting or cut branches remain undecidable. Own attributes of an unanalysed external declaration are not inferred from its ancestry. Place a namespace-pattern fallback before an unresolved criterion when that is the intended policy.
- **`allow` applies between layers.** Within a layer, [encapsulation](#contract-leak) checks references from its public surface.
- **Exact source and logical target occurrences.** A forbidden dependency is attributed to its exact source declaration. Zero owned targets gives one count unit; owned targets give one unit per exact target declaration, all sharing the view/source/logical-target/dependency-kind occurrence. A narrowed population does not tighten the accepted count.
- **Out-of-layer ends are silently ignored** for layer-violation purposes. Their count is reported separately via the `coverage` mode, which splits it: classes every declared criterion answered "no" about, and classes some criterion could not be answered for at all. Assignments that stand on a layer the run could not fully answer are not part of the gap; [`architecture.doubted-assignment`](coverage.md#doubted-assignment) counts them.
- **Enabled by default.** With no declared layers, the rule reports no layer violations. Other rules can still require the dependency graph.
- **Safety nets, not ambiguity errors.** The previous specificity-based algorithm rejected ambiguous configurations at load time. Under declaration-order matching, ambiguity does not exist — the order disambiguates — but the user can still **misorder** layers. Two diagnostics catch this: `architecture.unreachable-layer` (a layer that captured nothing) and `architecture.potential-shadow` (an earlier layer that silently stole classes from a later one). Both are configuration diagnostics — they fail the run unconditionally and have no severity option (see the note under [Coverage modes](coverage.md#coverage-modes)).

## Limitations / Future work

- **No `forbid_relations:`.** `relations:` lists what is permitted; everything else is forbidden. A `forbid_relations:` key is refused.
- **Instance calls.** The collector records `static_call`. It does not infer a dependency from an instance method call alone. A declared type can supply a separate edge.
- **Severity.** The `severity` option applies to all violations of this rule. Individual allow entries cannot override it.
- **Submodules.** Use distinct layers to restrict the directions of dependencies between submodules.

## Reference

For users migrating from a dedicated architecture-testing tool:

- **Deptrac** can assign one class to multiple layers. For independent overlapping collectors, put each classification in a separate view. Within a view choose an order and inspect the winner with `snapshot:views:assignment`.
- **ArchUnit** checks Java classes against layer predicates and can check package slices for cycles. A captured name in a Qualimetrix allow entry selects permitted targets; `acyclic: true` checks the resulting dependencies for group cycles.
