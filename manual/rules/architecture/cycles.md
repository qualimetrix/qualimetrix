# Cycles
<!-- man: guide cycles -->

Class cycles and group cycles are different questions. A class cycle needs the same classes on the way back. A group cycle closes when Orders uses Billing and Billing uses Orders through any classes.

## Circular Dependencies
<!-- man: rule architecture.circular-dependency -->

**Rule ID:** `architecture.circular-dependency`

### What it measures

The rule finds cycles between classes using recorded dependencies such as constructor parameter types, inheritance and static calls. Two modules can depend on each other through different classes without forming a class cycle. See [Modular monolith boundaries](../../guides/modular-monolith-boundaries.md).

**Direct cycle (size 2):**

```
OrderService --> PaymentService --> OrderService
```

Each service directly references the other.

**Transitive cycle (size 3+):**

```
A --> B --> C --> A
```

A depends on B, B depends on C, and C depends back on A. The loop is longer but the problem is the same.

### Why it matters

Circular dependencies cause real problems:

- **Cannot test in isolation.** To test class A, you need class B, which needs class C, which needs A again.
- **Cannot deploy independently.** If packages A, B, and C form a cycle, they must always be deployed together.
- **Tight coupling.** Changes to any class in the cycle can break all other classes in the cycle.
- **Harder to understand.** There is no clear "top" or "bottom" -- you cannot read the code in a linear order.


### Thresholds

| Cycle type           | Severity | Meaning                                   |
| -------------------- | -------- | ----------------------------------------- |
| Direct (size 2)      | Error    | Two classes directly depend on each other |
| Transitive (size 3+) | Warning  | A longer chain of classes forms a loop    |

!!! note
    Direct cycles (A depends on B, B depends on A) are reported as **Error** by default because they represent the tightest coupling. Transitive cycles are reported as **Warning** because they are often easier to break.

### How a cycle is identified

A cycle has no natural starting point, so one member is picked as its representative: the first fully qualified class name of the cycle in byte order (`Beta` before `alpha`, since uppercase sorts first). The displayed path starts and ends there.

The project summary `architecture.circular-dependency` has no file location. Its baseline key is the sorted list of all members of the strongly connected component. Its size is the number of classes. The summary also counts distinct internal edges (`identities`) and their uses (`sites`), even with `report_edges: false`.

The representative is not "the cause" of the cycle: every class in a cycle participates equally. Note also that the displayed path is the **shortest** loop through the representative, not a tour of every member -- a class that only lies on a longer route back does not appear in it. The `(N classes)` counter in the message is the authoritative size of the cycle.

### How the cycle is reported

The violation message and the `Cycle path:` line in the recommendation render the path with a short label per class: `Circular dependency (N classes): A → B → A`. A member keeps its bare class name when no other member of the cycle ends with that name. Otherwise it grows by whole namespace segments until it does tell them apart, and when even its fully qualified name is a suffix of another member's -- `App\Log\Writer` against `Acme\App\Log\Writer`, or a class in the global namespace against a namespaced namesake -- it is anchored at the root instead: `\App\Log\Writer`, the way PHP itself writes it.

For example, a cycle between `App\Billing\Service` and `App\Orders\Service` renders as:

```
Billing\Service → Orders\Service → Billing\Service
```

rather than the useless `Service → Service → Service`. Disambiguation is computed over the cycle's whole membership, not just the displayed loop, so a namesake that the displayed path skips still counts and a member is labelled the same way in every rendering.

For cycles in the `large` category (21+ classes), the message truncates the displayed path to the first 5 members plus `... (N more)`, and the recommendation truncates further, to 3, when pointing at entry-point classes to focus on. A loop short enough to fit is printed whole -- the displayed loop can be much shorter than the cycle it belongs to.

### Dependencies inside a class cycle { #cycle-edge }
<!-- man: rule architecture.cycle-edge -->

`architecture.cycle-edge` points to each recorded reference between different members, including dependencies outside the displayed loop. Two uses of the same kind from the same declaration to the same target count as one edge and two sites, even on one line. Multiple declarations of the target do not multiply sites.

Adding `A → C` to `A → B → C → A` leaves the summary unchanged in size and identity, but adds one site. Closing an acyclic chain can make every link reportable at once. A site can also violate a layer policy independently. See [baseline migration](../../usage/baseline.md#class-cycle-sites).

Both channels use the same filtered component. A positive `max_cycle_size` excludes larger components from both. A two-class component gives Error when `direct_as_error` is true. In all other cases the summary and sites give Warning, even for mutual references inside a larger component. The component estimate covers all its sites; see [remediation time](../../reference/remediation-time.md).

### Options

| Option             | Default | Description                                                            |
| ------------------ | ------- | ---------------------------------------------------------------------- |
| `enabled`          | `true`  | Enable or disable this rule                                            |
| `max_cycle_size`   | `0`     | Maximum cycle size to report (0 = report all sizes)                    |
| `direct_as_error`  | `true`  | Treat direct cycles (size 2) as errors                                 |
| `ignore_relations` | `[]`    | Dependency kinds or aliases whose edges do not form cycles (see below) |
| `report_edges`     | `true`  | Report individual dependency sites inside class cycles                 |

### Configuration example

```yaml
# qmx.yaml
rules:
  architecture.circular-dependency:
    max_cycle_size: 5        # ignore very large cycles
    direct_as_error: true    # direct cycles are errors
    ignore_relations: [attribute_argument]   # references inside attribute arguments do not form cycles
    report_edges: false   # keep summaries only
```

### Ignoring dependency kinds

`ignoreRelations` takes the same tokens as layer `relations:` — a dependency kind (`attribute_argument`, `new`, ...) or an alias (`inheritance`, `static_access`, `type_reference`, `runtime_check`). Edges of the listed kinds are left out when cycles are searched. The YAML keys `ignore_relations` and `ignore-relations` are accepted as well; on the command line:

```bash
vendor/bin/qmx check src/ --rule-opt='architecture.circular-dependency:ignore-relations=[attribute_argument]'
```

The typical use is an entity that names its repository in an attribute (`#[ORM\Entity(repositoryClass: UserRepository::class)]`) while the repository depends on the entity: that loop is a mapping, not runtime coupling, and `attribute_argument` removes it from the cycle report.

- The default `[]` is no filter; output is unchanged.
- The value must be a list — a scalar is refused ("must be a list"). An unknown token is refused by name (exit code 3).
- A pair of classes stays a cycle edge if **any** of its recorded dependencies is admitted. An entity that references the repository both in an attribute and in its code keeps the cycle.
- The filter decides which cycles exist, not how a remaining cycle is identified: its representative and baseline key still depend on its members only. The displayed path uses admitted dependencies only.
- `maxCycleSize` and `directAsError` judge the filtered cycles. A three-class component can become a direct cycle once an edge is ignored, and then defaults to Error.

Ignored kinds contribute no sites. Git reports retain project summaries even with `--report-strict`; sites follow their source file. `@qmx-ignore architecture.cycle-edge` on the source class and path or namespace filters can hide sites while preserving the summary.

Select the rule for both channels, `:project` for summaries alone or the exact site channel for references alone. Selecting only sites while `report_edges` is false leaves an empty selection (exit 3).

```bash
bin/qmx check src/ --only-rule=architecture.circular-dependency:project
bin/qmx check src/ --only-rule=architecture.cycle-edge --format=text --detail
bin/qmx check src/ --rule-opt=architecture.circular-dependency:report-edges=false
```

<!-- llms:skip-begin -->

### Example

```php
// OrderService.php
class OrderService
{
    public function __construct(
        private PaymentService $paymentService,  // depends on PaymentService
    ) {}

    public function createOrder(Cart $cart): Order
    {
        $order = new Order($cart);
        $this->paymentService->charge($order);
        return $order;
    }

    public function getOrderTotal(int $orderId): float
    {
        // ...
        return $total;
    }
}

// PaymentService.php
class PaymentService
{
    public function __construct(
        private OrderService $orderService,  // depends on OrderService -- CYCLE!
    ) {}

    public function charge(Order $order): void
    {
        $total = $this->orderService->getOrderTotal($order->id);
        // process payment...
    }
}
```

`OrderService` depends on `PaymentService`, and `PaymentService` depends on `OrderService`. This is a direct cycle of size 2.

<!-- llms:skip-end -->

### How to fix

1. **Introduce a port owned by the consumer.** Here `PaymentService` needs an order total. Define `OrderTotalProviderInterface` on its side of the boundary and let `OrderService` implement it. Check the graph again for other return paths:

    ```php
    interface OrderTotalProviderInterface
    {
        public function getOrderTotal(int $orderId): float;
    }

    class OrderService implements OrderTotalProviderInterface
    {
        public function __construct(
            private PaymentService $paymentService,
        ) {}

        public function getOrderTotal(int $orderId): float { /* ... */ }
    }

    class PaymentService
    {
        public function __construct(
            private OrderTotalProviderInterface $totalProvider,  // no cycle!
        ) {}
    }
    ```

2. **Move shared logic to a third class.** If both classes need the same data, extract it:

    ```php
    class OrderRepository
    {
        public function getTotal(int $orderId): float { /* ... */ }
    }

    // Both services depend on OrderRepository, not on each other
    ```

3. **Use events.** Instead of direct calls, emit an event that the other service listens to:

    ```php
    class OrderService
    {
        public function createOrder(Cart $cart): Order
        {
            $order = new Order($cart);
            $this->eventDispatcher->dispatch(new OrderCreated($order));
            return $order;
        }
    }

    // PaymentService listens for OrderCreated -- no direct dependency
    ```

!!! tip
    Use the `maxCycleSize` option to focus on the most critical cycles first. Direct cycles (size 2) are the easiest to fix and the most harmful. Start there, then work on larger cycles.

**See also:**

- [`architecture.group-cycle`](#group-cycle) — cycles between modules, which exist without a class cycle too
- [Dependency matrix of groups](../../usage/snapshots.md#group-matrix) — shows the rarest direction, usually the cheapest one to cut
- [Accept a class cycle](../../usage/baseline.md#class-cycle-sites) — keep an old cycle in the baseline without hiding new links in it

## Group cycles { #group-cycle }
<!-- man: rule architecture.group-cycle -->

**Rule ID:** `architecture.group-cycle`

To explore a component, add `--propose-cut=GROUP` to `snapshot:graph:cycles --level=view:NAME`.
The [proposal](../../usage/snapshots.md#cycle-cut) excludes the same marked references as the rule and also considers forbidden unmarked links.

In each declared view with `acyclic: true` (the default), a group is a concrete layer. A dependency connects two different groups only if both assignments are certain. Unassigned classes cannot bridge groups. A doubtful assignment can still yield a layer or access finding, but cannot prove a cycle.

If every permission names both layers exactly, the configuration check already proves that the unmarked ones cannot form a group cycle. The runtime check skips that view. Forbidden dependencies can still close observed cycles.

Uses admitted by a target marked [`allow_cycle: true`](dependencies.md#allow-cycle) stay out of both graphs below. They get no group-cycle finding, and an internal-access finding on them carries no cycle explanation.

Qualimetrix checks two graphs:

- **Allowed dependencies.** Each recorded use must pass `allow` for its actual dependency kind, including `relations`, globs and capture bindings. A set of groups that can all reach one another forms a strongly connected component. Every allowed use between different members participates, in every direction. `exposes` decides which rule reports the site.
- **All observed dependencies.** A forbidden use belongs only to `architecture.layer-violation`. If there is a path back, its recommendation names the component and shows the return route, with a distinct class-pair count and an example pair and location per hop. Successive hops can involve different classes in the same group. The route can include forbidden uses.

| Allowed use inside a cycle                   | Finding at the source                                                       |
| -------------------------------------------- | --------------------------------------------------------------------------- |
| Target exposed (including omitted `exposes`) | `architecture.group-cycle` per recorded site                                |
| Target outside `exposes`                     | `architecture.internal-access` with the cycle explanation and access advice |

Select both rules to see all participating uses. Selecting only `architecture.group-cycle` misses an entirely private cycle; selecting only `architecture.internal-access` shows only private uses. Disabling or suppressing a rule never transfers its findings. An already accepted internal access can hide a newly formed cycle because its identity stays the same.

The directional count describes distinct source and target class pairs. Several sites or dependency kinds between the same classes contribute one pair. Filters, suppressions, baseline acceptance and Git reporting can hide sites without removing them from the graph.

!!! warning "One new reference can expose many existing dependencies"
    Adding a return reference makes every participating public site reportable at once. The direction with fewer pairs need not be the one to change. See [the Orders and Billing example](../../guides/modular-monolith-boundaries.md) and [baseline counts](../../usage/baseline.md).

### How to fix

Compare the directions first: `bin/qmx snapshot:graph:cycles --level=view:NAME` lists them [from the rarest](../../usage/snapshots.md#group-matrix) with class pairs and an example. Choose the intended direction, remove the reverse permission and update callers. Alternatively, define a port in the consuming module and implement it in the provider. If the return direction is intended, mark it with [`allow_cycle: true`](dependencies.md#allow-cycle): every other direction stays checked. If the layers of a view have no intended order at all, set `acyclic: false` in that named view. This skips the exact permission cycle check and all group cycle explanations and findings there. Access, routing and class-cycle rules still apply.

### Configuration

Enabled by default. Choose `info`, `warning` (default) or `error`. Disabling this rule alone leaves exact permission validation and cycle advice on other findings active.

```yaml
rules:
  architecture.group-cycle:
    enabled: true
    severity: error
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --rule-opt=architecture.group-cycle:severity=error --format=text --detail
```

**See also:**

- [`architecture.circular-dependency`](#circular-dependencies) — cycles between classes
- [Dependency matrix of groups](../../usage/snapshots.md#group-matrix) — shows the rarest direction, usually the cheapest one to cut
- [A module cycle without a class cycle](../../guides/modular-monolith-boundaries.md#c1-can-a-module-cycle-exist-without-a-class-cycle) — an example with the configuration
