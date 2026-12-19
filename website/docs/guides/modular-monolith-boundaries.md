# Modular monolith boundaries

In a modular monolith, Orders can use Billing while Billing stays independent of Orders.
To check that module/subject boundary, decide who owns each class and which direction
the dependency may take. A class count or a coupling score cannot make that decision.

Use the following `qmx.yaml` for C1 and again for C4, C6 and C7. For C2, C3 and C5,
replace the entire `architecture` section, keeping `paths`. Examples describe the
named rules in isolation. The **Not expressible yet** sections describe planned
stages, so you can keep their features out of today's configuration.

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
bin/qmx check src/ --only-rule=architecture.layer-violation --format=text
bin/qmx check src/ --only-rule=architecture.circular-dependency --format=text
```

With just those two constructor types, the first command reports one `architecture.layer-violation`:
`Layer "billing" must not depend on layer "orders"`. The second finds no class
cycle. The return edge starts at a different class. Group the classes by subject
and the subject cycle becomes visible: Orders → Billing → Orders.

### Not expressible yet

Stage 05 adds cycle checks on groups. Today a wildcard permission can let both
directions pass. A cycle in exact allow entries is a configuration error, even
before the code is analysed. Unassigned classes can hide a return path: check
`coverage-gap: error` when every edge end should have a layer.

## C2. Can I check both business ownership and technical roles?

For `App\Billing\Domain\Price` using `App\Orders\Api\Quote`, C1 rejects
Billing → Orders. Run a second configuration with these layers:

```yaml
architecture:
  layers:
    - {name: domain, patterns: ['App\*\Domain\**']}
    - {name: api, patterns: ['App\*\Api\**']}
  allow:
    api: [domain]
    domain: []
```

Save it as `roles.yaml` and run `bin/qmx check src/ --config=roles.yaml --only-rule=architecture.layer-violation`.
The same reference now yields `architecture.layer-violation` for domain → api.
Keep separate baselines: the same physical edge can match an acceptance from the other run.

### Not expressible yet

Stage 04 adds independent named views in one run. Concatenating the lists today
gives each class at most one winning layer.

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
bin/qmx debug:layer-assignment 'App\Orders\Refunds\Refund' --format=json
```

For an observed `Refund`, expect `assigned.layer` to be `returns`. A class in
`App\Orders\Lines` stays in `orders`. If `Refund` references `Codes\Reason`,
the C1 layer check reports returns → codes. Put narrower patterns first; inspect
other matches before moving a class. In wildcard patterns include the trailing
`\**` to match classes below the namespace.

### Not expressible yet

Stage 07 adds assignment queries across a saved snapshot. Today the debug command
analyses the configured paths for one class at a time.

## C4. Who uses a shared reader?

With C1's config, export the graph before extracting a shared service:

```bash
bin/qmx graph:export src/ --format=json -o graph.json
```

If `ListProductsController` and `ListFiltersController` both use
`FilterExpressionReader`, which uses `FilterToken`, follow the incoming edges
from the token through the reader to both controllers. With all four in Orders,
the layer check reports no violation. An export lists dependencies; it emits
no finding about unused code.

### Not expressible yet

Stage 08 adds static reachability from entry points. A class reference alone
cannot tell you which controller method ran, or whether a container loads a service.

## C5. How do I allow a public contract and catch internal access?

```yaml
architecture:
  layers:
    - {name: billing-contract, patterns: ['App\Billing\Contract\**']}
    - {name: billing, patterns: ['App\Billing\**']}
    - {name: orders, patterns: ['App\Orders\**']}
  allow:
    orders: [billing-contract]
    billing: [billing-contract]
```

`Orders\Checkout` may depend on `Billing\Contract\AmountQuery`. A second
dependency on `Billing\Internal\Calculator` produces `architecture.layer-violation`
for orders → billing. Reversing the first two layers would hide the contract
inside `billing` and reject both references.

### Not expressible yet

Stage 04 adds a public surface within a group. Today the contract has its own
layer, so two modules can use each other's contracts without a class cycle.
Stage 05 addresses cycles between the owning groups.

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

### Not expressible yet

Stage 06 adds attribution of new sites to Git changes and tracks individual
dependencies inside class cycles. Today a new edge within the same cycle
membership can leave the cycle accepted.

## C7. What if moving a class makes the check pass?

Keep C1's config. Move `TariffPolicy` into `App\Orders`, update its namespace
and run `bin/qmx debug:layer-assignment 'App\Orders\TariffPolicy'`. The class
now belongs to `orders`. Its dependency on `SurchargeRule` stays within that
layer, so the C1 violation disappears. A new class placed there gets the same
result. Ask who changes tariff policy and review that decision with the owners
of both modules before accepting the move.

### Not expressible yet

Stage 06 adds move and new-declaration signals for review. A passing dependency
check alone cannot establish business ownership.

See [Architecture rules](../rules/architecture.md) for the layer grammar and
[Investigating architecture](architecture-investigation.md) for graph and metric commands.
