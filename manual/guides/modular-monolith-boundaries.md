# Modular monolith boundaries
<!-- man: guide modular-monolith-boundaries -->

In a modular monolith, Orders can use Billing while Billing stays independent of Orders.
To check that module/subject boundary, decide who owns each class and which direction
the dependency may take. A class count or a coupling score cannot make that decision.

Use the following `qmx.yaml` for C1 and again for C4, C6 and C7. For C2, C3 and C5,
replace the entire `architecture` section, keeping `paths`. Examples describe the
named rules in isolation.

## C1. Can a module cycle exist without a class cycle?

```yaml
paths: [src]
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - {name: billing, patterns: ['App\Billing\**']}
  allow:
    orders: [billing]
    billing: []
```

To reproduce the cycle, put these four classes in `src/Example.php` in an
otherwise empty example project:

```php
<?php
namespace App\Orders;

final class SurchargeRule {}
final class Checkout
{
    public function __construct(private \App\Billing\Amount $amount) {}
}

namespace App\Billing;

final class Amount {}
final class TariffPolicy
{
    public function __construct(private \App\Orders\SurchargeRule $rule) {}
}
```

```bash
bin/qmx check src/ --only-rule=architecture.layer-violation --format=text --detail
bin/qmx check src/ --only-rule=architecture.circular-dependency --format=text
```

With just those two constructor types, the first command reports one `architecture.layer-violation`:
`Layer "billing" must not depend on layer "orders"`. The second finds no class
cycle. The return edge starts at a different class. Group the classes by subject
and the subject cycle becomes visible: Orders → Billing → Orders.

The violation's recommendation shows the return path `orders → billing`, with one pair: `App\Orders\Checkout → App\Billing\Amount` and its source location. The forbidden direction cannot establish an allowed cycle.

### What if both directions pass `allow`?

Keep the PHP example and replace `architecture` with this view. Exact mutual permissions would fail at load time. Here the wildcard lets the code determine which directions actually occur.

```yaml
architecture:
  views:
    subjects:
      acyclic: true
      layers:
        - name: 'module-{ctx}'
          patterns: ['App\{ctx}\**']
      allow:
        'module-*':
          - target: 'module-*'
            allow_cross_instance: true
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text --detail=all
```

Expect two `architecture.group-cycle` findings under one heading, one per constructor reference. Remove either reference and both disappear. `allow_cross_instance` acknowledges broad permission; it leaves the cycle check active. If the return path goes through a class without a layer, it cannot complete a group cycle. Set `coverage: error` in `subjects` to catch the missing assignment. Restore C1's original configuration for C4, C6 and C7.

### C1e. What if Billing uses an unassigned bridge?

Restore C1. Replace the constructor type in `TariffPolicy` with `\App\Shared\Bridge`
and let that class reference `\App\Orders\SurchargeRule`. Add this under `architecture`:

```yaml
forbid_reach:
  - {name: no-orders-via-unassigned, from: billing, to: orders, via: unassigned}
```

Run `bin/qmx check src/ --only-rule=architecture.forbidden-reach`. The warning
points to the reference in `Bridge`. A new exit in a separate Billing file
adds a finding that strict Git filtering can hide if `Bridge` stays unchanged.
See [boundary pairs](../rules/architecture/reachability.md#forbidden-reach).

## C2. Can I check both business ownership and technical roles?

Declare these views in `qmx.yaml`:

```yaml
architecture:
  views:
    contexts:
      layers:
        - {name: orders, patterns: ['App\Orders\**']}
        - {name: billing, patterns: ['App\Billing\**']}
      allow: {orders: [billing]}
    roles:
      layers:
        - {name: domain, patterns: ['App\*\Domain\**']}
        - {name: api, patterns: ['App\*\Api\**']}
      allow: {api: [domain]}
    subjects:
      refines: contexts
      layers:
        - {name: 'subject-{ctx}-{part}', patterns: ['App\{ctx}\{part}\**']}
      allow: {'subject-*': [{target: 'subject-*', allow_cross_instance: true}]}
```

```bash
bin/qmx check src/ --only-rule=architecture.layer-violation --format=json
bin/qmx snapshot:views:assignment 'App\Billing\Domain\Price' --view=roles
```

`App\Billing\Domain\Price` using `App\Orders\Api\Quote` gives two `architecture.layer-violation` findings: Billing → Orders in `contexts`, Domain → API in `roles`. The third view permits cross-instance access and checks containment. Accepting one finding leaves the other visible. Two separate shorthand files both use `default` and can share an acceptance accidentally.

## C3. Which part of Orders owns a class?

```yaml
architecture:
  layers:
    - {name: returns, patterns: ['App\Orders\Returns\**', 'App\Orders\Refunds\**']}
    - {name: codes, patterns: ['App\Orders\Codes\**']}
    - {name: orders, patterns: ['App\Orders\**']}
  allow:
    orders: [returns, codes]
```

```bash
bin/qmx snapshot:views:assignment 'App\Orders\Refunds\Refund' --format=json
```

For an observed `Refund`, expect `assignments.items[0].assigned.layer` to be `returns`. A class in
`App\Orders\Lines` stays in `orders`. If `Refund` references `Codes\Reason`,
the C1 layer check reports returns → codes. Put narrower patterns first; inspect
other matches before moving a class. In wildcard patterns include the trailing
`\**` to match classes below the namespace.

Omit the class to list assignments across the [snapshot](../usage/snapshots.md).
To see why `returns` won, inspect the criteria for the shorthand view:

```bash
bin/qmx snapshot:views:assignment --view=default
bin/qmx snapshot:views:explain 'App\Orders\Refunds\Refund' --view=default
```

## C4. Who uses a shared reader?

Restore C1's config. Suppose `ListProductsController` and `ListFiltersController`
both use `FilterExpressionReader`, which uses `FilterToken`, all in `App\Orders`.
Before extracting a shared service, check incoming references:

```bash
bin/qmx snapshot:graph:dependents 'App\Orders\FilterExpressionReader'
bin/qmx snapshot:graph:dependents 'App\Orders\FilterToken'
```

At depth one the first answer lists both controllers with their reference sites.
The second lists only the reader. Add `--depth=2` to see the controllers from
the token. The C1 layer check allows these links within Orders. An empty list
of dependents alone cannot prove that a class is unused.

Add `entry_points: [{suffix: [Controller]}]` under `architecture`. Run
`bin/qmx snapshot:graph:consumers 'App\Orders\FilterToken' --transitive`
to see the shortest path from each controller. Use `bin/qmx snapshot:graph:unreached`
to investigate classes outside those paths. See [C4a–c](../usage/snapshots.md#static-reach)
for DTO sites, test scope and the limits of static evidence.

## C5. How do I allow a public contract and catch internal access?

```yaml
architecture:
  views:
    contexts:
      layers:
        - name: 'module-{ctx}'
          patterns: ['App\{ctx}\**']
          exposes: ['App\{ctx}\Contract\**']
      allow:
        'module-*':
          - target: 'module-*'
            allow_cross_instance: true
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text
```

`Orders\Checkout` may use `Billing\Contract\AmountQuery`. Calling `Billing\Internal\Calculator` through a recorded type produces `architecture.internal-access`. Each module exposes only its own contract. The wildcard permits all module pairs; `allow_cross_instance` acknowledges this breadth. For just two static layers, use `allow: {orders: [billing], billing: [{target: orders, allow_cycle: true}]}` to permit the [return direction](../rules/architecture/dependencies.md#allow-cycle) and keep the cycle check for the rest. With the wildcard above, a return dependency can still form a [group cycle](../rules/architecture/cycles.md#group-cycle). A private target keeps its internal-access finding with a cycle explanation. Class cycles remain independently reportable.

To check the contract itself, add `encapsulation: signature` next to `exposes` in the template. If `AmountQuery` returns `Billing\Internal\Amount`, [architecture.contract-leak](../rules/architecture/dependencies.md#contract-leak) reports the return type even if Orders never calls it. Choose `strict` if creating a `Calculator` inside the contract should also fail the check.

## C6. Will a baseline hide a new dependency?

With C1's config, capture the existing forbidden reference, then change the code
and run the second command with the same scope:

```bash
bin/qmx baseline:generate boundaries.json src/ --only-rule=architecture.layer-violation
bin/qmx check src/ --baseline=boundaries.json --only-rule=architecture.layer-violation --format=text
```

Adding `Billing\Discounts → Orders\Channel` produces a new violation even though
the layer pair is unchanged. Adding a second site of the original dependency
with the same source declaration, target and kind exceeds the accepted count.
Review the diff to locate the added site.

### What if the source moves but the dependency stays forbidden?

Add a `shipping` layer matching `App\Shipping\**` with no allowed targets.
Before capturing the baseline, commit `TariffPolicy` in its own file as
described in C7. Then move it from Billing to Shipping and stage the rename.
Keep the reference to `App\Orders\SurchargeRule`.

```bash
bin/qmx check src/ --baseline=boundaries.json --report=git:staged --only-rule='architecture.*' --format=text
```

With a confirmed pair and comparable coverage, the old Billing entry is
stale, the Shipping dependency is a new violation and the move is a separate
warning. Selecting only `architecture.layer-violation` omits that warning.

### What if two accepted class cycles merge?

Suppose the baseline accepts both summaries and all four references in `A ↔ B` and `C ↔ D`. Add `B → C` and `D → A`. A full run reports one new four-class summary and two new [cycle sites](../rules/architecture/cycles.md#cycle-edge). The four original references stay accepted. Both previous summaries are stale. The displayed loop may omit both joining references.

## C7. What if moving a class makes the check pass?

Moving a class can lower `coupling.cbo-own` even when every dependency stays in place.
Check its assignment in each declared view and review the dependencies that became
internal. Even warnings block CI with `--fail-on=warning`.

By default a full run checks class CBO and collects namespace metrics regardless
of the views configured. If the team also wants to limit how many other namespaces
each one touches, enable the [namespace CBO check](../rules/coupling.md):

```yaml
rules:
  coupling.cbo:
    namespace:
      enabled: true
```

Keep C1's config. Move `TariffPolicy` into `App\Orders`, update its namespace
and run `bin/qmx snapshot:views:assignment 'App\Orders\TariffPolicy'`. The class
now belongs to `orders`. Its dependency on `SurchargeRule` stays within that
layer, so the C1 violation disappears. A new class placed there gets the same
result. Ask who changes tariff policy and review that decision with the owners
of both modules before accepting the move.

### Review the move and a fresh addition

Before moving the class, split `TariffPolicy` out of C1's `Example.php`
into `src/BillingTariff.php` with its original namespace and commit that
state. Rename the file to `src/OrdersTariff.php`, change the namespace
and stage both paths. Check for an `R` record:

```bash
git diff --cached -M --name-status
bin/qmx check src/ --report=git:staged --only-rule='architecture.*' --format=text
```

With one class per renamed file, `architecture.membership-change` reports
`billing` → `orders` even though the violation disappeared. If Git reports
delete/add and the full name changed, check for an addition instead:

```bash
bin/qmx check src/ --report=git:staged --rule-opt=architecture.new-declaration:report-new=true --format=text
```

The same command reports a genuinely new Orders class once with its assignments.
By default additions are silent. Check the [comparison status](../usage/git-integration.md#movement)
before interpreting silence. Neither event decides business ownership.

Keep the boundary itself from loosening with [policy tests](../rules/architecture/policy-tests.md).
See [Architecture rules](../rules/architecture/index.md) for the layer grammar and
[Investigating architecture](architecture-investigation.md) for graph and metric commands.

**See also:**

- [`architecture:test-policy`](../rules/architecture/policy-tests.md) — keep examples of allowed and forbidden dependencies under test
- [`architecture.layers`](../rules/architecture/layers.md) — every criterion for a layer
