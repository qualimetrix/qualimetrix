# Architecture Rules

Declare [views](#architecture-views) to check module ownership, technical roles and public contracts on the same dependencies. Check class cycles separately: two modules can depend on each other through different classes without a class cycle.

---

## Circular Dependencies

**Rule ID:** `architecture.circular-dependency`

### What it measures

The rule finds cycles between classes using recorded dependencies such as constructor parameter types, inheritance and static calls. Two modules can depend on each other through different classes without forming a class cycle. See [Modular monolith boundaries](../guides/modular-monolith-boundaries.md).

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

<!-- llms:skip-begin -->
### Thresholds

| Cycle type           | Severity | Meaning                                   |
| -------------------- | -------- | ----------------------------------------- |
| Direct (size 2)      | Error    | Two classes directly depend on each other |
| Transitive (size 3+) | Warning  | A longer chain of classes forms a loop    |

!!! note
    Direct cycles (A depends on B, B depends on A) are reported as **Error** by default because they represent the tightest coupling. Transitive cycles are reported as **Warning** because they are often easier to break.
<!-- llms:skip-end -->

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

`architecture.cycle-edge` points to each recorded reference between different members, including dependencies outside the displayed loop. Two uses of the same kind from the same declaration to the same target count as one edge and two sites, even on one line. Multiple declarations of the target do not multiply sites.

Adding `A → C` to `A → B → C → A` leaves the summary unchanged in size and identity, but adds one site. Closing an acyclic chain can make every link reportable at once. A site can also violate a layer policy independently. See [baseline migration](../usage/baseline.md#class-cycle-sites).

Both channels use the same filtered component. A positive `max_cycle_size` excludes larger components from both. A two-class component gives Error when `direct_as_error` is true. In all other cases the summary and sites give Warning, even for mutual references inside a larger component. The component estimate covers all its sites; see [remediation time](../reference/remediation-time.md).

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

---

## Architecture views { #architecture-views }

A view answers one question about a class. `contexts` can place `Price` in Billing while `roles` places it in Domain. Each view has its own ordered layers, permissions and coverage. One run checks the same graph against all views. A reference can violate both policies, even if the layers have identical names. See the [combined example](../guides/modular-monolith-boundaries.md) and [configuration](../getting-started/configuration.md).

Within one view a group is a **concrete layer**. A template creates a distinct group per observed binding tuple. `domain-Billing` and `domain-Orders` therefore need permission to communicate. Overlapping matches in one view compete by order; matches in different views coexist. To limit calls inside a layer, declare a finer view. Same-layer access is always allowed.

### Public surfaces { #internal-access }

**Rule ID:** `architecture.internal-access`

For a working `exposes` example, see [C5](../guides/modular-monolith-boundaries.md).

For each dependency with assigned endpoints in different groups, first check `allow`, including instance bindings and `relations`. A denial belongs only to `architecture.layer-violation`. If allowed, the target class must match a pattern in the target group's `exposes` list. Otherwise the source declaration gets an internal-access finding. Use a public contract or agree a wider surface with the owner. This checks direct class references; signatures on exposed classes are not checked for leaks of their own internals.

Enabled by default, this rule accepts `enabled` and `severity` (`info`, `warning` by default, or `error`). For all boundary checks use `--only-rule='architecture.*'`; selecting only forbidden edges skips internal access. Set `--rule-opt=architecture.internal-access:severity=error` to escalate it. Source suppression and [baseline counts](../usage/baseline.md) work as for forbidden edges.

### Containment { #view-refinement }

`architecture.view-refinement` is a project error from `architecture.layer-declaration`. With `subjects.refines: contexts`, all analysed members of each concrete subject must fall in one context. Permissions are independent. If certain members span contexts, each gets a witness from a different context. No majority wins. A missing parent assignment fails individually. An uncertain child assignment or undecidable parent (including an unanswered exclusion) fails only for that member and cannot implicate others. Inspect both assignments before changing criteria.

Each logical class counts once, including duplicate declarations. An unassigned child belongs to child coverage; an empty group satisfies containment. Edge-only targets do not establish containment. A narrow run can miss a conflict or introduce uncertainty: verify the full tree. This diagnostic cannot be baselined or suppressed inline.

## Membership change { #membership-change }

**Rule ID:** `architecture.membership-change`

In a [Git report](../usage/git-integration.md#movement), each paired named
class, interface, trait or enum gets one warning per view where its first
matching layer changes. Entering or leaving a certainly unassigned state
counts. A different file with the same assignment does not. The message
names both declarations, paths and owners, the pairing method and whether
the current file changed. Check the winning criteria and the dependencies
that became internal before approving a [move](../guides/modular-monolith-boundaries.md).

### How declarations are paired

1. Match unique fully qualified names case-insensitively across all files
   (`folded-fqn`), even across splits, case edits or changes of kind.
   Layer criteria still see each side's spelling.
2. For remaining names, infer a pair only from a Git rename within scope
   where each entire file has one named declaration of the same kind and
   both are free (`single-declaration-rename`). Copies never prove a rename.
3. An ambiguous rename or an unmatched import from outside scope leaves a
   gap for either rule. A deletion alone has no current site.

Each view expands independently on each side. Changes to ancestry, traits or
template instances can move untouched declarations. An uncertain earlier
match or exclusion can prevent a verdict. A template instance supported
only by uncertain matches makes that view uncertain for comparison. Other
views can still yield moves. `allow`, `exposes`, `coverage`, `refines` and
`acyclic` do not decide membership.

## New declaration { #new-declaration }

**Rule ID:** `architecture.new-declaration`

Opt in to one Info finding per unmatched new named declaration in a changed
file. Its message lists each view in configuration order: a layer,
`unassigned` or `unknown`. An unknown assignment makes the comparison
partial while preserving the addition. A copy with a distinct name, an
in-place namespace rewrite or a rename Git sees as delete/add can all
count as new. Review the intended owner even if no dependency is forbidden.

### Configuration

```yaml
rules:
  architecture.membership-change: { enabled: true }
  architecture.new-declaration: { report_new: true }
```

```bash
bin/qmx check src/ --report=git:staged --rule-opt=architecture.new-declaration:report-new=true
```

Both rules have fixed severity and no numeric thresholds. See
[selection](../getting-started/configuration.md#git-events) and
[baseline and inline controls](../usage/baseline.md#git-events).

## Forbidden routes { #forbidden-reach }

**Rule ID:** `architecture.forbidden-reach`

**Severity:** Warning (enabled by default)

### Close a gap between layers (C1e)

Suppose `Billing\Invoice` uses `Shared\Bridge`, which refers to `Orders\Order`.
The bridge has no layer. To catch this detour while permitting paths through
an assigned service, put the ban beside `layers`:

```yaml
architecture:
  layers:
    - {name: billing, patterns: ['App\Billing\**']}
    - {name: orders, patterns: ['App\Orders\**']}
  forbid_reach:
    - {name: no-orders-via-unassigned, from: billing, to: orders, via: unassigned}
```

```bash
bin/qmx check src/ --only-rule=architecture.forbidden-reach --format=text --detail
```

Expect one warning at the reference in `Bridge` entering `orders`. Move the
operation behind an approved service and remove the bypass. With named views,
move both lists under `architecture.views.business` for the same check.

- `unassigned` requires **every** intermediate class to have no possible layer.
  `any` also catches paths through assigned services, even along allowed edges.
  No intermediate class may belong to either boundary group. Equal groups
  mean leaving and re-entering. Direct links stay under layer policy.
- Both boundary assignments must be certain. The key combines view, ban name
  and both edges (source declaration with ordinal, logical target and kind).
  A second exit into the same bridge gives a second finding. Repeated sites,
  line moves and changes inside the path preserve the key.
- Each connected pair shows one shortest path with a site per step. Ties use
  forward class names, then sites. [Strict Git reports](../usage/git-integration.md)
  can miss an exit-only change because the entry file owns the finding.

## Unreached declarations { #unreached-declaration }

**Rule ID:** `architecture.unreached-declaration`

**Severity:** Info (disabled by default)

Start with the [consumer queries](../usage/snapshots.md#static-reach).
For Symfony, match routes on classes and methods separately and include
console commands. Enable the rule to report each physical declaration:

```yaml
architecture:
  entry_points:
    - attributes: ['Symfony\Component\Routing\Attribute\Route', 'Symfony\Component\Console\Attribute\AsCommand']
    - member_attributes: ['Symfony\Component\Routing\Attribute\Route']
rules:
  architecture.unreached-declaration:
    enabled: true
```

```bash
bin/qmx check src/ --only-rule=architecture.unreached-declaration
```

The rule excludes proven and possible entry points and all classes reachable
from either. A class reached only from possible roots represents a gap.
Incomplete collection or no proven roots withholds all findings. Missing
criteria with the rule enabled exits 3.

Both rules follow static class dependencies, including PHPDoc. Check DI
registrations, reflection, events, string references and excluded tests
before acting. Add missing roots or widen the scope and rerun; a finding
alone cannot establish that deletion is safe.

With the Symfony criteria above, we manually checked a random sample of 20
findings from each of four applications. Of 80 declarations, 35 had code
references outside the paths reached from those roots, 24 showed framework
or configuration evidence (including migrations), and 6 had only test
references in our search. The other 15 remained unresolved. We confirmed
**0 of 80** as unused. This measures the yield of a deletion review;
references alone cannot establish runtime use or the precision of a dead-code detector.

## Group cycles { #group-cycle }

**Rule ID:** `architecture.group-cycle`

In each declared view with `acyclic: true` (the default), a group is a concrete layer. A dependency connects two different groups only if both assignments are certain. Unassigned classes cannot bridge groups. A doubtful assignment can still yield a layer or access finding, but cannot prove a cycle.

If every permission names both layers exactly, the configuration check already proves that allowed dependencies cannot form a group cycle. The runtime check skips that view. Forbidden dependencies can still close observed cycles.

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
    Adding a return reference makes every participating public site reportable at once. The direction with fewer pairs need not be the one to change. See [the Orders and Billing example](../guides/modular-monolith-boundaries.md) and [baseline counts](../usage/baseline.md).

### How to fix

Choose the intended direction, remove the reverse permission and update callers. Alternatively, define a port in the consuming module and implement it in the provider. For intentional mutual ports set `acyclic: false` in that named view. This skips the exact permission cycle check and all group cycle explanations and findings there. Access, routing and class-cycle rules still apply.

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

## Layer Violations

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

### Configuration

`architecture.layers` is an **ordered list**. Give each layer a `name` and at least one membership criterion: `patterns`, `suffix`, `attributes`, `member_attributes`, `implements` or `extends`. Use `allow` to list permitted targets for each source layer.

```yaml
# qmx.yaml
architecture:
  layers:
    - name: controller
      patterns: ['App\Controller\**']
    - name: service
      patterns: ['App\Service\**']
    - name: repository
      patterns: ['App\Repository\**']
    - name: domain
      patterns: ['App\Domain\**']
    - name: doctrine
      patterns: ['Doctrine\**']        # vendor as a first-class layer

  allow:
    controller: [service]                 # controllers may only call services
    service:    [domain, repository]      # services may use repositories and the domain
    repository: [domain, doctrine]        # repositories may use the domain and Doctrine
    domain:     []                        # the domain is self-contained

  # Optional. What to do with edges whose source or target is not in any layer.
  # See "Coverage modes" below.
  coverage: ignore
```

Architecture patterns use their own closed binding DSL, not the public `exact | subtree | regex` selector language. A wildcard-free FQN selects an inclusive namespace subtree; `*` and `?` stay inside one namespace segment, `**` may cross segments, and `{module}` / `{path:**}` capture values for template layers. Character classes and raw PCRE are rejected. Same-layer dependencies are always allowed.

**Ordering and the catch-all idiom.** Declaration order is meaningful. Put **narrow** layers first and **broad** layers after — `App\Service\Internal\**` before `App\Service\**`. To capture everything left, declare a final layer with the pattern `**`:

```yaml
architecture:
  layers:
    - name: service
      patterns: ['App\Service\**']
    - name: catchall
      patterns: ['**']                # captures every remaining class
  allow:
    service:  [catchall]
    catchall: []
```

The catch-all replaces the older `coverage: warn` recipe for "show me everything I haven't classified yet". The `architecture.coverage-gap` mechanism still works (see "Coverage modes" below), but with a catch-all layer it is usually unnecessary.

**YAML merge semantics.** When a preset and a project config both define `architecture.layers`, the **later source replaces the entire list** — order is the user's disambiguation tool, and merging two ordered lists would silently destroy intent. The `architecture.allow` map merges by source layer name, and the target list of one source layer is replaced whole by a later source that writes it — `[]` included, which allows that layer nothing. A higher source cannot delete a lower source's entry. Each source name under `allow` is checked against the layers `layers` declares once every source is merged, so a file may allow a layer its preset declares; a name written with `~` is still checked. Scalars such as `architecture.coverage` are overridden by the later source. The same rules for every configuration key are in [How layers combine](../getting-started/configuration.md#how-layers-combine).

#### Configuration example with vendor and shared layers

```yaml
architecture:
  layers:
    - name: domain
      patterns: ['App\Domain\**']
    - name: app
      patterns: ['App\Application\**']
    - name: infra
      patterns: ['App\Infrastructure\**']
    - name: web
      patterns: ['App\UserInterface\Web\**']
    - name: cli
      patterns: ['App\UserInterface\Cli\**']
    - name: symfony
      patterns: ['Symfony\**']
    - name: doctrine
      patterns: ['Doctrine\**']

  allow:
    domain:   []
    app:      [domain]
    infra:    [domain, app, doctrine]
    web:      [app, symfony]
    cli:      [app, symfony]
    # symfony and doctrine omitted -- they are "leaf" vendor layers nobody is allowed to bypass
```

Architecture membership `patterns` and public selectors mutually reject
the other's form. Write `patterns: ['App\Domain']` here and an explicit
`subtree:App\Domain` for graph/discovery/suppression selection. A mapping
`{subtree: ...}` is not a membership pattern; an Architecture DSL string is
not a public `exact | subtree | regex` selector. Allow selectors are a separate
language of layer names with their own captures and bindings.

For a template with `match: any`, every positive `patterns` value must produce
a capture tuple: a captureless pattern is refused. Under `match: all`, a
captureless pattern may add a condition. Static layers have no such template
restriction.

### Membership beyond namespace patterns

Layer membership has six criterion kinds. Values within one kind are OR'd;
`match: any` (default) accepts a hit in any kind, while `match: all` requires
all written kinds. An omitted kind adds no condition.

| Criterion           | Matches when…                                                                                                                            |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `patterns`          | The observed class FQN matches the Architecture capture-pattern DSL.                                                                     |
| `suffix`            | The short class name ends with a listed literal suffix.                                                                                  |
| `attributes`        | The class's own declaration header carries a listed attribute FQN.                                                                       |
| `member_attributes` | An own method, property, parameter, class constant, enum case or property hook (including its parameter) carries a listed attribute FQN. |
| `implements`        | A listed interface occurs in the class or interface's supertype closure.                                                                 |
| `extends`           | A listed class occurs in the parent chain; for interfaces, a listed interface occurs in its interface-parent closure.                    |

`attributes` and `member_attributes` are separate: a method carrying
`#[\Override]` does not satisfy class `attributes`. Promoted parameters can
carry both parameter and property sites; nested callable and anonymous-class
sites do not become declaration facts of the enclosing named class.

An ancestry link outside the analysed paths is followed through an exactly
placed source file from the analysed project's Composer install, without
loading or executing that file. Unmapped, unreadable, conditional or unresolved
declarations remain cuts. Each parent/interface branch follows at most 256
links; a further relation is retained as a cut. A hit before the cut still
matches, but a missing criterion that the cut could hide remains undecidable.
External ancestry facts do not prove an external class's own attributes.

An unanswered layer does not withdraw a later match, and an unanswered
`exclude:` does not withdraw its layer's match. The assignment stands with
[`architecture.doubted-assignment`](#doubted-assignment). If no layer matches
and one could not answer, coverage and assignment queries report *undecided*, not
unclassified. `patterns` and `suffix` use the class name and are always decided.

PHP built-in ancestry comes from a shipped table, independent of the runner's
extensions. Enums include `UnitEnum` and backed enums include `BackedEnum`.
Implicit `Stringable` is derived from declaration facts, parents, interfaces
and nested trait uses: a class inheriting `__toString()` from a trait matches,
while the trait itself is not Stringable. Interfaces expose Stringable in both
interface closures; classes expose it through `implements`. An unresolved
trait adaptation aliasing a method to `__toString` leaves that question in doubt.
For repeated declarations of the same kind, a method in any body takes
precedence over an unresolved alias. Conflicting declaration kinds leave
implicit `Stringable` uncertain.
These inferred facts do not invent dependency edges or increase coupling.

All six kinds accept one string or a list. Attribute and ancestry kinds require
an FQN; use a leading backslash for a global name, such as `extends: '\Exception'`.
Leading backslashes are removed. PHP built-ins have their PHP name regardless
of case; your own and vendor criterion FQNs are compared exactly against the
observed canonical declaration spelling. Wrong case can receive a did-you-mean
suggestion; it is not silently accepted.

```yaml
# Migration-friendly default (match: any)
- name: repository
  patterns: ['App\Repository\**']
  suffix: ['Repository']
  implements: ['Doctrine\Persistence\ObjectRepository']
  # Member if the class lives in App\Repository, OR ends in Repository,
  # OR implements ObjectRepository.
```

```yaml
# Strict convention (match: all)
- name: command-handler
  match: all
  attributes: ['App\Messenger\AsCommandHandler']
  suffix: ['Handler']
  patterns: ['App\Handler\**']
  # Member only if all three hold simultaneously.
```

```yaml
# Combined extends + implements
- name: domain-aggregate
  match: all
  extends: ['App\Domain\AggregateRoot']
  implements: ['App\Domain\HasIdentity']
```

A criterion that is omitted is **trivially satisfied** under `match: all` — there is no need to write empty `patterns: []` to opt out. Attribute names must be **fully-qualified** (the parser refuses bare `Entity`); `implements` and `extends` traverse the supertype chain, so declaring a base interface or class catches every descendant without listing them.

!!! note
    Declaration facts belong to the declaration that owns their site. A nested
    anonymous class's header or members do not assign the enclosing class;
    ordinary dependency edges remain in the graph.

### Layer templates

Listing `domain-Order`, `domain-Inventory`, `domain-Billing`, … in YAML stops scaling once a project has more than a handful of bounded contexts. Phase 2 lets a single layer entry carry a **capture variable** in its name and patterns; after collection, the engine walks the discovered class set, observes which binding tuples actually appear, and produces one concrete layer per tuple — never the cartesian product.

```yaml
architecture:
  layers:
    - name: 'domain-{module}'
      patterns: ['App\Module\{module}\Domain\**']
    - name: 'app-{module}'
      patterns: ['App\Module\{module}\Application\**']
    - name: shared-kernel
      patterns: ['App\Shared\**']

  allow:
    'domain-*': [shared-kernel]
    'app-*':
      - 'domain-*'      # PERMISSIVE — any app-* may depend on any domain-*
      - shared-kernel
```

Concrete layers from a template appear at the template's position in the declared list, in lexicographic order of the captured values. Allow-list selectors against expanded layers use the existing glob form (`'domain-*': [...]`).

#### Capture-variable grammar

- A reference is `{name}` where `name` matches `[A-Za-z_][A-Za-z0-9_]*` (PHP-identifier-like). Names are **case-sensitive**.
- A captured value matches a **single namespace segment** by default — `[^\\]+`, no backslashes. Case is preserved exactly as it appears in the class FQN.
- For multi-segment captures, use the explicit form `{name:**}` — matches one or more segments.
- A cross-segment capture (`{name:**}`) may be used in *patterns* and *relations*, but **not** embedded in a layer *name*: the expanded name must match `[A-Za-z][A-Za-z0-9_-]*`, and a multi-segment value contains `\`. Use `{name}` (single-segment) when a capture variable appears in the layer name.
- Variables in the name template MUST also appear in at least one capture-producing criterion. Reuse of the same variable across criteria binds to the same value (co-binding within a layer entry).
- Variables in different layer entries are independent — there is no global variable namespace.
- Layer names and patterns cannot contain literal `*`, `?`, `[`, `{`, `}` outside selector syntax — these characters are reserved.
- Unbalanced braces (`'domain-{module'`) are rejected at config load with a `ConfigLoadException` rather than silently treated as exact-match.

#### Same-instance allows (capture-binding in the allow-list)

A wildcard allow like `'app-*': ['domain-*']` lets `app-Order` depend on every `domain-X`, defeating bounded-context isolation. Phase 2 ships **capture-binding** for this case:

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

#### Exact allow cycles (default policy)

The load-time check covers exact permissions only. During analysis [group cycles](#group-cycle) also cover dependencies allowed by wildcard and captured selectors.

With `acyclic: true` (the default), Qualimetrix projects every exact-source to exact-target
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
acyclic.

Glob and captured selectors are not projected into this static graph. Their
concrete layer matches can be produced only after observation-driven template
expansion, so projecting the selector strings would invent edges. Wildcard
self-shaped entries remain legal and retain the warning described above.

#### Expansion limits

`architecture.max_expanded_layers` limits expansion across all templates in all views (default **500**). Expansion stops at the first instance over the limit. The error names the template, gives the limit and includes that instance in the counts. Later views appear as `unprocessed`. If the project needs more layers, raise the limit:

```yaml
architecture:
  max_expanded_layers: 2000
```

#### Semantic notes — `match: any | all` and non-pattern criteria

**A template layer may not combine a non-pattern criterion with `match: any`.** Only `patterns` carry the capture variables, so `suffix`, `attributes`, `member_attributes`, `implements` and `extends` are copied into every expanded layer verbatim. Under `match: all` that is exactly what you want — the criterion narrows each instance inside the scope its own substituted pattern already fixes. Under `match: any` it is OR-ed with that pattern instead, so every instance carries the same project-wide net and the first instance in expansion order — binding-value alphabetical, not anything you wrote — claims every class the net catches. The configuration is therefore refused at load time:

```
Configuration error: architecture.layers[0] ("aggregate-{module}"): "suffix" cannot be
combined with "match: any" on a template layer. Only "patterns" carry the capture
variables, so it would be copied into every expanded layer unchanged and, OR-ed with
the substituted pattern, would make every instance claim the same classes project-wide
— the instance that wins one is then decided by binding-value order rather than by the
declaration. Add "match: all" so the criterion narrows each instance, or declare a
static layer if the criterion really is meant to apply project-wide.
```

The refusal is deliberate rather than a silent narrowing: scoping the criterion to the instance's own pattern would make it a subset of that pattern and therefore inert — a clause that looks like it does something and does nothing. Add `match: all` if you meant to narrow each instance, or declare a static (non-template) layer if the criterion really is meant to apply project-wide.

| Mode            | Capture-producing patterns                                               | Non-pattern criteria (`suffix` / `attributes` / `member_attributes` / `implements` / `extends`) |
| --------------- | ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------- |
| `any` (default) | At least one must match to bind                                          | Refused — the configuration does not load                                                       |
| `all`           | Every capture-producing pattern must match (bindings union consistently) | Every declared non-pattern criterion must also match — AND filter on top of the bindings        |

Captureless **patterns** on a template require `match: all`. They filter observed bindings before expansion; `match: any` refuses them rather than expanding a pattern that supplies no tuple. Values in the expanded `patterns` kind still follow its OR semantics. Declare `match: all` when combining a capturing scope with non-pattern criteria:

```yaml
- name: 'aggregate-{module}'
  match: all
  patterns: ['App\Module\{module}\Domain\**']
  suffix: ['Aggregate']
  # Tuple is observed only for modules with a class matching BOTH the
  # capture pattern AND the `Aggregate` short-name suffix.
```

### Excluding subtrees within a layer (`exclude:`)

A layer can carry an `exclude:` block with the same shape as the membership criteria (`patterns`, `suffix`, `attributes`, `member_attributes`, `implements`, `extends`). Classes that match the exclude block are removed from the layer regardless of positive membership — `exclude:` is a hard filter that runs after the positive criteria.

```yaml
- name: service
  patterns: ['App\Service\**']
  exclude:
    patterns: ['App\Service\Legacy\**']
    suffix: ['LegacyService']
    match: any                 # default — class is excluded if ANY exclude criterion matches
```

An `exclude:` clause the run cannot answer — an `extends` / `implements` / `attributes` criterion on a class whose inheritance chain leaves `paths` — does not remove the class: it stays in the layer, and the doubt is reported as described under [Assignments in doubt](#doubted-assignment). Removing it would leave its edges unjudged, which is the worse of the two errors. Such a clause is not reported as one that removed nothing either — see [When the clause removes nothing](#unmatched-exclude).

`exclude.match: all` is also supported, useful for narrow "exclude suffix X only inside namespace Y" cases. A block that writes nothing — `exclude: {}`, `exclude: []`, or criteria written only as `~` — excludes nothing, like any other empty map in the configuration; a block that writes only `match`, or a criterion written as an empty list (`patterns: []`), is a configuration error. For template layers, exclude criteria may reference the **same** capture variables as the layer name (`exclude: { patterns: ['App\Module\{module}\Generated\**'] }`) — they filter within the same-binding instance. Exclude cannot introduce new capture variables that don't appear in the layer name.

Under declaration-order matching, the same effect is often achievable by declaring a narrower layer earlier. `exclude:` is the right tool when the excluded subtree should remain **genuinely unclassified** (so it falls through to a catch-all or to coverage diagnostics) or when the positive criteria mix `patterns` with `suffix`/`implements`/`extends` and a single early layer cannot cleanly express the carve-out.

The classes a clause removes go to the next layer that matches them, and that layer may declare the **same pattern**. This is the plain form of a carve-out:

```yaml
- name: repo-plain
  patterns: ['App\Repository\**']
  exclude:
    extends: ['Doctrine\ORM\EntityRepository']
- name: repo-doctrine
  patterns: ['App\Repository\**']   # receives exactly what repo-plain excludes
```

Two layers declaring the same pattern are otherwise refused at load time: the first takes every class the pattern names, so the second can never own one. Only the earlier layer's `exclude:` makes room — a later layer's own `exclude:` narrows what it takes, not what the earlier one already took — and so does an earlier `match: all` layer that narrows its pattern with another criterion. A third layer on the same pattern is refused behind the layer that received the carved-out classes. Whether the receiving layer gets any class is a fact about the code, reported at run time by [`architecture.unreachable-layer`](#unreachable-layer-diagnostic). The layers that loading accepts on a repeated pattern are exactly the ones [`architecture.potential-shadow`](#potential-shadow-diagnostic) does not report: losing the classes the earlier layer keeps is what the receiving layer was declared for.

#### When the clause removes nothing { #unmatched-exclude }

An `exclude:` clause that matches no class is silent damage: the layer holds
everything its positive criteria caught, which is more than the declaration
asks for, and every verdict about that layer — the forbidden edges it is
allowed, the coverage it accounts for — is drawn from the wider set.
`architecture.unmatched-exclude` reports it, at **warning** severity, once per
declaration:

```
The "exclude" clause of layer "service" (patterns: "App\Service\Legacy\**")
removed no class from it, while the layer's own criteria (patterns:
"App\Service\**") matched 12 symbol(s).
```

The usual causes are a renamed namespace the clause was never updated for, a
typo in the pattern, and a carve-out whose classes were deleted in a refactor.

What the channel deliberately does not do:

- **It says nothing about a layer whose own criteria matched nothing.** The
  clause is only evaluated after the positive criteria succeed, so there the
  count is zero for an unrelated reason — and that layer is already reported by
  [`architecture.unreachable-layer`](#unreachable-layer-diagnostic). A layer
  declared [`pending: true`](#pending-layers) is skipped for the same reason
  that diagnostic skips it.
- **It reports the clause, not the individual criterion.** Under the default
  `match: any`, a clause whose `suffix` fires while its `patterns` never do has
  removed classes, and this channel stays silent about the pattern.
- **It judges a template's clause once, across every layer it expanded to.**
  One `exclude:` under [`domain-{module}`](#layer-templates) becomes one layer
  per module, and a clause that carves classes out of one module is doing its
  job even where another module has nothing to carve. Dropping it, as a
  per-module finding would advise, would break the module where it works. So
  the counts are summed: the clause is reported only when it removed nothing
  anywhere while the template matched something somewhere. A clause that keeps
  a whole binding from becoming a layer counts as working.
- **It does not judge a clause the run could not answer.** An `extends`,
  `implements` or `attributes` exclusion cannot be answered about a class whose
  inheritance chain leaves `paths`. Such a clause has not been shown to remove
  nothing — the class it cannot answer about may be exactly the one it was
  written for — so while any class the layer caught leaves it unanswered, the
  clause is not reported, and nothing advises dropping it. The doubt it leaves
  is reported under [Assignments in doubt](#doubted-assignment).
- **It is judged only with complete measured declaration evidence.** Together
  with `architecture.unreachable-layer` and `architecture.empty-template`, it
  asks declaration absence. Missing PHP, authored PHP removal, generated
  exclusions and an uncertain universe withhold that answer. A complete named
  PHP roster can cover paths while removed PHP still withholds this question.
  Without a usable Composer universe, the whole root may establish completeness;
  an arbitrary subset is not assumed to be the project. Reports name the causes
  under [Project scope](../usage/output-formats.md#project-scope-in-every-format).

This is an ordinary project finding of `architecture.layer-declaration`: it follows `fail_on`, exact channel selection and the baseline. Inline directives cannot suppress a project aggregate with no declaration subject. Disabling `architecture.layer-violation` does not disable it.

### Reserving a layer for code not written yet (`pending:`) { #pending-layers }

A layer that intentionally matches nothing — a module boundary declared before the module is written, or a layer temporarily emptied by a refactor in flight — would otherwise fire [`architecture.unreachable-layer`](#unreachable-layer-diagnostic) on every run. Declare the intent instead of relaxing the diagnostic:

```yaml
- name: reporting
  patterns: ['App\Reporting\**']
  pending: true
```

`pending: true` suppresses `architecture.unreachable-layer` **for that layer only**. Nothing else changes: allow-list edges, coverage, the unassigned-class gate and every other diagnostic behave exactly as if the key were absent. The value must be a real boolean — anything else is a configuration error rather than a truthy string — and the key is rejected on a template layer, whose instances exist only because a tuple was observed in the analysed code and therefore always match something. A template that expanded to nothing is [`architecture.empty-template`](#empty-template-diagnostic), which `pending` deliberately does not reach.

The flag is not a permanent opt-out. The moment the layer's criteria match anything, [`architecture.pending-layer-matched`](#pending-layer-matched-diagnostic) says so.

### Restricting allowed dependencies by relation kind (`relations:`)

Phase 1's allow-list answers "may A depend on B?" with yes/no. Phase 2's long-form allow target adds an optional `relations:` whitelist that restricts **how** the dependency may be expressed.

```yaml
allow:
  domain:
    - target: contracts
      relations: [implements, extends]    # inheritance only — no method calls or instantiation
    - target: vendor
      relations: [extends]                # may subclass vendor types only
```

Bare allow entries (`allow: { domain: [contracts] }`) keep "any relation kind" semantics — fully back-compatible.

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
cases stay symmetric: membership (above) treats them differently, `relations:`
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

#### Attribute arguments have their own relation kind

Everything referenced inside an attribute's **arguments** — `Repo::class`, `Foo::BAR`, an enum case, `new Foo()`, and the signature and body of a closure or arrow function there (PHP 8.5) — is recorded as `attribute_argument` ("uses in attribute argument") instead of `new`, `class_const_fetch` and the like. The attribute's own name keeps `attribute`; `extends`, `implements` and `trait_use` keep their kinds; type edges inside arguments carry no `shape`. Coupling values (CBO, Ce/Ca, instability, ClassRank, namespace coupling) are unchanged: they count distinct targets, not edges.

`attribute_argument` joins no alias. A `relations:` list that used to admit such a reference through `static_access`, `new` or another alias now reports `architecture.layer-violation`, for example `Layer "domain" must not depend on layer "infra" (App\Domain\E → App\Infra\Repo, uses in attribute argument)`. Add `attribute_argument` to `relations:` to allow it. The `edge.type` of the affected baseline entries changes, so each shows up as one stale entry and one new one; see [Baseline](../usage/baseline.md).

### Coverage modes

`coverage` controls what happens when an analysed logical class
does not belong to any declared layer, or when a dependency edge has an
unclassified source or target. Isolated analysed classes are covered even when
they have no dependency edges.

!!! warning "Configuration diagnostic, not code debt"
    `architecture.coverage-gap` is one of six architecture diagnostics that flag a
    mistake in the architecture *configuration* rather than debt in the
    analysed code — the others are `architecture.unreachable-layer`,
    `architecture.pending-layer-matched`, `architecture.potential-shadow`,
    `architecture.view-refinement` and `architecture.empty-template`. All
    six fail the run unconditionally whenever they fire: `fail_on` is not
    consulted, not even `fail_on: none`, and none of the six can be accepted
    into a baseline or silenced with `@qmx-ignore`. A severity option on any of
    them would look like a behaviour switch while changing nothing, so none
    exposes one. What remains to decline them: `coverage: ignore` for this
    diagnostic specifically, and the `exclude:` block inside a layer.
    `architecture.layer-violation` itself is unaffected by any of this — it
    reports real code debt and stays suppressible and baselineable as usual.

| Mode               | Behaviour                                                                                                                                                     |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ignore` (default) | Out-of-layer classes and edge endpoints are silently skipped. Adopt the rule incrementally without noise.                                                     |
| `warn`             | One summary `architecture.coverage-gap` violation per view with `Warning` severity, listing example unclassified classes. Fails the run whenever it fires.    |
| `error`            | Same diagnostic but with `Error` severity. Fails the run whenever it fires, same as `warn` — pick it to signal fail-closed CI ownership in the config itself. |

<!-- llms:skip-begin -->
The diagnostic message looks like:

```
Architecture coverage-gap: 12 edge(s) with unmatched source layer, 5 edge(s) with unmatched target layer,
3 class(es) outside all declared layers.
Examples of unclassified classes: App\Legacy\Foo, App\Legacy\Bar, App\Legacy\Baz. ...
```

When part of the gap was never decided, a second sentence says so and names examples:

```
Architecture coverage-gap: 2 edge(s) with unmatched source layer, 2 edge(s) with unmatched target layer,
3 class(es) outside all declared layers. 2 of them could not be decided: a declared
"extends"/"implements"/"attributes" criterion reads facts this run did not collect, because the symbol
or a link in its inheritance chain is outside the analysed paths — for example App\Web\OrderController,
Vendor\Lib\Middle.
```

When the gap is reported and some assignments also stand on a layer the run could not fully answer — an earlier layer that went unanswered, or the assigned layer's own `exclude:` — a further sentence counts them:

```
2 assigned class(es) rest on a layer the run could not fully decide — for example App\Domain\LegacyGateway,
App\Web\OrderController.
```

They are not part of the gap. Alone they never raise the diagnostic, and the recommendation sends the reader to [`architecture.doubted-assignment`](#doubted-assignment), which reports them on their own.

The recommendation then says what each edit does to the undecided share, with one sentence for analysed classes and one for symbols outside the analysed paths — each only when such a symbol is among them:

```
For the undecided ones, a layer declared after the one that could not answer (a catch-all included)
covers them, but as a guess: each may belong to the unanswered layer. For an analysed class, widening
paths to include the declaration where its chain stops decides it — "qmx snapshot:views:assignment <class>"
names that declaration. A symbol outside the analysed paths is decided by analysing it when it is your
own code — widening paths to include it — and otherwise by a patterns layer for its namespace declared
before the layer that could not answer.
```

To suppress the diagnostic for a known set of unclassified classes, declare a catch-all layer covering them (or accept the gap by leaving `coverage: ignore`). A catch-all silences the undecided part too — an undecidable layer does not stop a later layer from matching — but it silences it by *assigning* those classes to the catch-all, which is a guess, not an answer. The class is then judged against the catch-all's allow-list while it may really belong to the layer that went unanswered. To make the assignment right instead, analyse the declaration where the chain stops: widen `paths` to include it when it is your own code. A vendor type that is itself undecided (the far end of a dependency edge) is settled by a `patterns` layer for its namespace declared *before* the layer that could not answer it. `snapshot:views:assignment` names where the chain stops and keeps naming the unanswered layer beside the assignment either way.
<!-- llms:skip-end -->

#### Assignments in doubt { #doubted-assignment }

An unanswered layer never withdraws a match, so a symbol can stand assigned while a layer that bears on the assignment went unanswered: a layer declared *before* the assigned one whose `extends` / `implements` / `attributes` criterion could not be answered, or the assigned layer's own `exclude:`. The assignment stands and its edges are judged; what the run cannot say is whether the unanswered layer would have changed it. A layer declared *after* the assigned one is not a doubt — first match wins, so it could not have owned the symbol — unless the assigned layer's own `exclude:` is the one that went unanswered: the clause may remove the symbol, and then a later layer owns it.

`architecture.doubted-assignment` counts these symbols, and beside them the symbols that are in no layer only because a layer could not answer about them — those are judged against no allow-list and may belong to that layer. It is information, not a gap: the finding is reported at **info** severity, so it never fails the run, whatever `fail_on` says, and it is published whatever the `coverage` mode — it says whether membership is right, not how much of the code the layers cover. One finding per affected view splits each count into analysed classes and symbols outside the analysed paths, names every layer that could not answer with how many symbols it left in doubt, and gives examples of each kind — at most 10 of each, by name:

```
3 assigned symbol(s) rest on a layer the run could not fully decide (1 analysed class(es), 2 outside the
analysed paths). Layers that could not answer: "models" (3 assigned in doubt). Examples, at most 10 of
each kind by name — analysed: App\Web\OrderController; outside the analysed paths:
Symfony\Component\HttpFoundation\Request, Symfony\Component\HttpFoundation\Response. Each assignment
stands and its edges are judged against its layer's allow-list; whether a layer the run could not answer
— an earlier one, or the assigned layer's own "exclude" — would change it is unknown.
```

When an unanswered `exclude:` holds a symbol that a later layer would own once the clause removed it, that layer is named as well, in a list of its own — `Layers that would own some of them if an unanswered "exclude" removed them: "repos" (1 assigned in doubt).` Together the two lists name every layer that [`architecture.unreachable-layer`](#unreachable-layer-diagnostic) leaves out because of a doubt.

The recommendation names only what applies to the kinds present:

- For an analysed class, `snapshot:views:assignment` names the unanswered layer and where the chain stops; widening `paths` to include that declaration settles it.
- For a symbol outside the analysed paths, it depends on whose code it is. "Outside the analysed paths" is a fact about the run: a run over one directory leaves the project's own classes outside too, and those are settled by analysing them — widening `paths`, or running over the whole project. A dependency's class — typically a vendor class at the far end of a dependency edge — is settled by a `patterns` layer for its namespace declared *before* the layer that could not answer. Use `snapshot:views:explain` with the affected view to inspect an observed dependency endpoint. A name absent from both declarations and edges is unknown.

A run over part of the project therefore reports different doubts from a run over all of it, not fewer: a class of your own that the whole-project run decides can be in doubt when the run did not read it.

The layout that produces the most doubt is the common one: an `extends:` layer over a vendor base class declared first, `patterns` layers for your own and vendor namespaces after it. Every vendor class at the end of an edge is then in doubt, because the `extends:` layer cannot be answered about a class the run never read. Declaring the vendor `patterns` layers first removes those. A layout with no doubt at all declares the `extends:` layer last and carves its population out of the earlier layers with an `exclude:` the run can always answer (`patterns` or `suffix`).

The channel is published by `architecture.layer-declaration`, so disabling that rule silences it too. To decline the channel alone, list `architecture.doubted-assignment` under `disabled_rules` (or pass `--disable-rule=architecture.doubted-assignment`).

### Unassigned classes { #unassigned-class }

**Rule ID:** `architecture.unassigned-class`

This rule answers the one question `architecture.coverage-gap`
cannot: *is every declaration I analysed assigned to a layer?* Coverage also
counts the ends of dependency edges, and those include classes outside `paths:`
— `Symfony\...`, `PHPUnit\...` — which no layer can classify, so the number it
prints is dominated by code the project does not own. This gate counts only
**analysed class-like declarations**: classes, interfaces, traits and enums that
the run itself analysed. Each logical name counts once per view, even with
duplicate declarations or when numeric measurement is skipped.

It is a rule of its own, inactive by default because its mode is `ignore`.
The owner declares `mode`; framework `enabled` controls producer admission:

```yaml
rules:
  architecture.unassigned-class:
    mode: warn   # ignore (default) | warn | error
```

It reads the same single walk over classes and dependency edges that
`architecture.layer-violation` does, so turning it on costs no extra traversal.
Framework `enabled` and owner `mode` answer different questions: selection and
reportability. A muted mode stays inactive; explicit enable with mode:ignore
refuses. enabled:false with mode:warn is lawful and off.

| Mode               | Behaviour                                                                                        |
| ------------------ | ------------------------------------------------------------------------------------------------ |
| `ignore` (default) | The set is not even collected. No diagnostic.                                                    |
| `warn`             | One summary violation per view with `Warning` severity, listing example unassigned declarations. |
| `error`            | The same diagnostic with `Error` severity.                                                       |

Unlike the six architecture *configuration* diagnostics, this one reports
ordinary debt: it goes through `fail_on` as usual and it
**can be accepted into a baseline**. It is still out of reach of `@qmx-ignore`,
for a different reason than they are: it is a per-view summary reported
against the project, not against any file or declaration, so no inline directive
is ever placed where it could address it. A `@qmx-ignore
architecture.unassigned-class` written in a source file leaves the diagnostic
standing and is itself reported as `annotation.unused-directive`. To decline the
gate, set `mode: ignore`, or cover the declarations with a layer.
Its reported metric value is the absolute
count of unassigned declarations, which is what makes the baseline useful — the
percentage the message also prints would stay flat while the count grew with the
project, so only the count can be ratcheted down. The CLI alias is
`--unassigned-class-mode`.

<!-- llms:skip-begin -->
The diagnostic message looks like:

```
3 of 240 analysed class-like declaration(s) (1.3%) are not assigned to any declared layer.
Unassigned declarations: App\Legacy\Bar, App\Legacy\Baz, App\Legacy\Foo. ...
```
<!-- llms:skip-end -->

An enabled `architecture.unassigned-class` in `warn` or `error` mode requires a declared view. An explicit final `layers: []` is invalid regardless of rule settings.

### Unreachable-layer diagnostic

`architecture.unreachable-layer` reports a layer that owns no analysed class and
cannot own one from an unresolved assignment. It names complete precedence loss,
its own exclusions, external-only matches, and unmet named types as applicable.
When several earlier layers took the matching classes, the message lists
those layers in declaration order.
`pending: true` exempts that layer. Named types are judged individually; a known
neighbour does not hide a misspelled name. `member_attributes` is a distinct
criterion here too.

Vendor inheritance and traits are followed through exactly placed declarations
read as data. An available chain can establish a match; missing, conflicting or
cut facts remain undecidable and can keep an analysed class's layer in doubt.
External existence alone does not establish attributes on the analysed class.
Unresolved assignments are explained by [`architecture.doubted-assignment`](#doubted-assignment).
The diagnostic requires complete measured declaration evidence, like
[`architecture.unmatched-exclude`](#unmatched-exclude). Missing PHP, authored PHP
removal, generated exclusions and an uncertain universe withhold absence claims.
A whole-root fallback may establish completeness without a usable Composer
universe; an arbitrary subset cannot. Reports name measured causes rather than
using report state alone as permission.
It is a configuration diagnostic (see the note under [Coverage modes](#coverage-modes)): it fails the run unconditionally whenever it fires, and it is not configurable, baselineable, or suppressible with `@qmx-ignore`. Three possible causes:

1. **Shadowed by a broader layer earlier in the order.** A pattern like `'**'` or `'App\**'` declared before a narrower one captures every class first.
2. **Pattern matches no class in the analysed codebase and is never seen as a dependency-edge end either.** The layer is declared for a namespace that doesn't exist yet — or the namespace was renamed.
3. **DTO-only layer with no outgoing dependencies that happens not to have any classes registered yet.** Hit counting covers both classes in the analysed set and dependency-graph edge ends (the source and target layer of every recorded dependency), so a layer that matches no analysed class but is still observed as one end of a dependency edge — e.g. a vendor namespace outside `paths:` such as `ClickHouseDB\**`, which is only ever seen as a dependency *target* — counts as reached and does not fire this diagnostic. This case only arises when the layer truly matches neither a class nor an edge end.

For template-expanded layers, the per-instance variant means a specific binding tuple was created but every candidate class for that instance is shadowed by an earlier layer or removed by an `exclude:` block.

Run [`qmx snapshot:views:assignment <class>`](#snapshot-assignment) to inspect specific classes when triaging.

A layer that is empty **on purpose** — declared ahead of the module it describes — is not one of these cases: declare it [`pending: true`](#pending-layers) and this diagnostic skips it.

### Pending-layer-matched diagnostic

`architecture.pending-layer-matched` fires once per layer declared [`pending: true`](#pending-layers) whose criteria matched at least one class or dependency-edge end. It is a configuration diagnostic (see the note under [Coverage modes](#coverage-modes)): it fails the run unconditionally whenever it fires, and it is not configurable, baselineable, or suppressible with `@qmx-ignore`.

It exists because `pending: true` switches a safety net off, and a switched-off safety net has to be temporary. Without this diagnostic the flag would keep suppressing `architecture.unreachable-layer` after the code finally arrived, and the layer would silently stop being checked for typos and shadowing for the rest of the project's life.

**A match counts even when the layer did not win it.** A pending layer whose classes are all captured by a broader layer declared earlier is assigned nothing, so counting assignments would report zero — exactly in the case where the declaration lies loudest: the code exists, and the layer meant to own it is being shadowed. The diagnostic therefore counts every match, winning or not. The fix is then two edits: remove `pending: true`, and move the layer above the broader one.

### Empty-template diagnostic

`architecture.empty-template` fires once per template layer that expanded to **zero** concrete instances when measured scope permits declaration absence. Typical causes are a typo in the pattern or a single-segment `{var}` where the binding spans multiple namespace segments (use `{var:**}`).

Like `architecture.unreachable-layer`, the diagnostic requires complete measured declaration evidence; missing PHP, authored/generated removal and uncertain universe withhold it.

A template with no instances leaves its policy inactive. The diagnostic fails the run regardless of `fail_on`; see [Coverage modes](#coverage-modes). Three common causes:

1. **Typo in the template pattern.** `App\Modul\{module}\Domain\**` instead of `App\Module\{module}\Domain\**` — no class matches and no instance is created.
2. **No candidate binding tuple exists in the measured universe.** Authored/generated PHP removal or incomplete paths withhold this diagnostic rather than proving the module absent. `suppress_paths` limits publication, not class analysis.
3. **Single-segment capture spanning namespace separators.** `App\{path}\Domain\**` where `path` is meant to capture `Module\Order` (two segments). Switch to `{path:**}` to allow cross-segment captures.

### Potential-shadow diagnostic

`architecture.potential-shadow` is a configuration error for a comparable
namespace subtree declared after a broader layer that takes its classes.
Pairs are drawn only between established matches; an unanswered `exclude:`
does not establish a shadow. One occurrence names each `(assigned, shadowed)`
pair with a deterministic sample of up to five classes.

Three first-match exemptions have explicit names:

| Exemption                 | Meaning                                                                                                                                    |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `narrower-declared-first` | A narrower namespace subtree, or a wildcard pattern below it (`App\Api\*Tariff*\**`), precedes a broader one, including a final catch-all. |
| `receives-what-it-leaves` | An equal pattern receives the classes an earlier `exclude:` or `match: all` layer leaves.                                                  |
| `non-pattern-precedence`  | Suffix, attribute, ancestry or otherwise incomparable criteria resolve by declared order.                                                  |

The third is ordinary precedence, not a configuration error. When a reachable
non-pattern layer loses some classes to an earlier layer,
`architecture.layer-overlap` reports that partial loss at fixed **info**,
once per pair. It does not duplicate an unreachable-layer finding for a layer
that received nothing. Reorder or refine the criteria if that precedence was
unintended; [`snapshot:views:assignment`](#snapshot-assignment) shows the exact exemption for a class.

### Unmatched criterion types { #unmatched-type }

`architecture.unmatched-type` is an ordinary project-level **warning** from
`architecture.layer-declaration`. Each authored type in `attributes`,
`member_attributes`, `implements`, `extends`, or their `exclude:` counterparts
is judged independently. A known name beside a typo does not hide the typo.
Different authored positions have distinct occurrences; expansion of one
template value does not multiply it, even when the template creates no instance.
The message names the configuration source, path and available line, with a
case-only did-you-mean when observed or exactly placed spelling is available.
The occurrence is identified by the type and its path alone: the file that
wrote it, its importer and its line do not identify it, so moving the criterion
into an imported file or adding a preset keeps a baseline entry valid.

Absence requires complete measured declaration scope and a read Composer
install. With narrowed scope or an unread install there is no finding; when
this exact project channel is selected, stderr instead carries one warning
naming the reason or both reasons. Foreign `--only-rule`, disabling this channel,
its project level, its producer or `architecture.*` also withholds that line.
If every authored type was met, an unread install alone produces no warning.
Unreachable-layer and unmatched-exclude retain their own predicates and add
spelling suggestions; pattern suggestions are limited to plain namespace
subtrees and trailing `\**`, preserving that suffix.

### Declaration diagnostics { #layer-declaration }

**Rule ID:** `architecture.layer-declaration`

This producer has its own `enabled` switch and no severity or numeric threshold
option. It owns six configuration-error channels (`architecture.coverage-gap`,
`architecture.unreachable-layer`, `architecture.pending-layer-matched`, `architecture.potential-shadow`,
`architecture.view-refinement`, `architecture.empty-template`) and four ordinary channels (`architecture.unmatched-exclude`,
`architecture.doubted-assignment`, `architecture.layer-overlap`, `architecture.unmatched-type`). Configuration errors always fail when published; baseline and
inline suppression cannot accept them.
Together with `architecture.layer-violation`, `architecture.internal-access`, `architecture.group-cycle`, `architecture.forbidden-reach`, `architecture.unreached-declaration` and `architecture.unassigned-class`,
the layer policy has 16 channels available outside Git.
Git reports add two independent event channels: `architecture.membership-change` and `architecture.new-declaration`.

`architecture.unmatched-exclude`, `architecture.unreachable-layer` and
`architecture.empty-template` end their message by naming the configuration that
wrote `architecture.layers` (`Written by configuration file "…" (imported by
configuration file "qmx.yaml").`); `architecture.unmatched-type` names its writer
and path in its own words. Layers from a shared base, installed or not, are judged:
writing `architecture.layers` in your own file replaces the base's list whole.

| Selection door                                                   | Six configuration-error channels             | Four ordinary channels                |
| ---------------------------------------------------------------- | -------------------------------------------- | ------------------------------------- |
| Disable `architecture.layer-violation`                           | Still enabled by declaration producer        | Still enabled by declaration producer |
| Select only a foreign rule                                       | FilterExempt: still published                | Not published                         |
| Disable a diagnostic channel or its project level                | FilterExempt: still published                | Not published                         |
| Disable `architecture.*`                                         | Declaration producer disabled: not published | Not published                         |
| Disable `architecture.layer-declaration` or its `enabled` option | Not published                                | Not published                         |

`architecture.layer-violation` owns only forbidden edges; the independent
`architecture.unassigned-class` owns the assignment count. Layer policy is
prepared for any active layer-policy rule, and the evidence walk is
shared. Selection does not override a channel's measured-scope predicate.
Ordinary project diagnostics can be disabled or accepted in a baseline; an
inline directive has no declaration subject to reach for these project findings.

### Inspecting layer assignment for a single class { #snapshot-assignment }

Use the [snapshot](../usage/snapshots.md) to check which layer won and why.
For a `service` layer (`App\Service\**`) before `rest` (`App\**`), try:

```bash
bin/qmx snapshot:views:assignment 'App\Service\UserService' --view=default --format=json
bin/qmx snapshot:views:explain 'App\Service\UserService' --view=default --format=json
```

After `meta` and snapshot status, the first answer includes the following
assignment data. Omit `--view` to inspect all views in declaration order;
omit the class to list all observed names. Each row represents one class in
one view. Check `omitted` on each list before concluding a match is absent.

<!-- llms:skip-begin -->
```json
{
  "hasViews": true,
  "assignments": {
    "items": [{
      "fqn": "App\\Service\\UserService",
      "view": "default",
      "edgeEndOnly": false,
      "hasLayers": true,
      "provisional": false,
      "assigned": {
        "layer": "service",
        "position": 0,
        "criteria": {"items": [{"kind": "pattern", "value": "App\\Service\\**"}], "omitted": 0}
      },
      "firstEstablished": "service",
      "contendingMatches": {"items": [], "omitted": 0},
      "shadowed": {
        "items": [{
          "layer": "rest",
          "position": 1,
          "criteria": {"items": [{"kind": "pattern", "value": "App\\**"}], "omitted": 0},
          "exemption": "narrower-declared-first"
        }],
        "omitted": 0
      },
      "shadowedBy": "service",
      "undecided": {"items": [], "omitted": 0},
      "contenders": {"items": [], "omitted": 0},
      "chainStopsAt": {"items": [], "omitted": 0},
      "unansweredExcludes": {"items": [], "omitted": 0},
      "excluded": {"items": [], "omitted": 0}
    }],
    "omitted": 0
  }
}
```
<!-- llms:skip-end -->

Read `assignments.items` by `fqn` and `view`.
`fqn` gives the observed spelling. `edgeEndOnly` identifies a name seen only
on a graph edge. It can have matches but cannot trigger `architecture.potential-shadow`.
Installed classes alone do not add names. Unknown names or views exit 3.
Without views the answer has `hasViews: false` and an empty list; asking
explicitly for `default` then exits 3. Missing evidence is an error.
Assignments remain available even with architecture rules disabled.

`assigned: null` with entries in `undecided` leaves ownership open. Inspect
`contenders` for possible owners and `chainStopsAt` for missing links. An
unanswered exclusion can make `assigned` differ from `firstEstablished`.
`shadowed` records established later matches with their exact `exemption`
when applicable; `shadowedBy` identifies the earlier layer. Other matches
appear in `contendingMatches`. Use `check` to see actual findings.

`explain` returns `assignment`, `emptyTemplates` and `layers`. Look at each
layer's `alternatives` for matched, failed or undecidable criteria, then
`exclusionApplied` and `exposures` to check exclusions and public API matches.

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

The six architecture configuration diagnostics — `architecture.coverage-gap`,
`architecture.unreachable-layer`, `architecture.pending-layer-matched`,
`architecture.potential-shadow`,
`architecture.view-refinement` and `architecture.empty-template` — have no severity options of their own; they
gate the run unconditionally instead of going through `fail_on`. See the note
under [Coverage modes](#coverage-modes).
[`architecture.unmatched-exclude`](#unmatched-exclude) has none either, for the
opposite reason: it is an ordinary finding at a fixed `warning`, and `fail_on`
is what decides whether it stops the run.
[`architecture.doubted-assignment`](#doubted-assignment) has none because it is
information at a fixed `info`, which no `fail_on` threshold reaches.

The CLI aliases are `--layer-violation` for the `enabled` option and
`--layer-violation-severity` for the severity, matching the convention used by
other architecture rules. The unassigned-class gate moved to its own rule and
its own alias, `--unassigned-class-mode` — see
[Unassigned classes](#unassigned-class).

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

### Suppression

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

To suppress a layer violation, address the exact channel: `@qmx-ignore architecture.layer-violation` on the source declaration suppresses its outgoing projections. A target annotation does not suppress them and may be unused when its coverage can be judged. `architecture.layer-violation.*` matches nothing; `architecture.*` also matches `architecture.cycle-edge`. Project diagnostics have their separate [selection doors](#layer-declaration).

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

The framework (`RuleOptionsBuild`) extracts `suppress_namespaces` / `suppress_paths` for producers that report on code before building their Options. The exception is a producer whose every channel is project-scoped, such as `architecture.layer-declaration` and `architecture.unassigned-class`: a non-empty list on it is refused at load (exit 3), because its findings are about the project and cannot be addressed by path or namespace. For cycles, narrow what counts as an edge with `ignore-relations` (see above); the rule's page says what else applies. Per-rule exclusions are counted and reported like those of other rules; see [Visibility](../getting-started/configuration.md#rules).

### Implementation notes

- **Six membership criteria, default `match: any`.** Membership is decided by `patterns`, `suffix`, `attributes`, `member_attributes`, `implements`, `extends` — combined per-entry via `match: any` (default) or `match: all`. The default lets the rule meet legacy code where naming and namespace conventions are inconsistent. See [ADR 0059](https://github.com/qualimetrix/qualimetrix/blob/main/docs/adr/0059-declared-layer-policy-and-architecture-governance.md) for the rationale.
- **Declaration order.** A more specific pattern has no automatic priority. Place it before a broader pattern if it should win.
- **Templates expand by observed binding tuples, after collection.** A template layer like `'domain-{module}'` is expanded by `LayerExpansionStage` (which runs between Collection and RuleExecution), producing one concrete `LayerDefinition` per binding tuple actually observed in the codebase — never the cartesian product of distinct values. Capture-binding in the allow-list (`'app-{m}': ['domain-{m}']`) ships in the same release as the templates themselves, not as a follow-up. See [ADR 0059](https://github.com/qualimetrix/qualimetrix/blob/main/docs/adr/0059-declared-layer-policy-and-architecture-governance.md).
- **`relations:` is a whitelist; aliases expand reflectively.** Long-form allow targets accept a `relations:` list that constrains which `DependencyType` kinds are permitted. Direct values are validated against `DependencyType::cases()` reflectively, so adding a new dependency kind to the collector automatically becomes accepted in YAML. There is no `forbid_relations:` — whitelist-only avoids resolution ambiguity and the maintenance cost of a parallel enum.
- **Vendor namespaces are first-class layers.** Name patterns work on external edge ends. `extends` and `implements` follow exactly placed installed declarations as data; missing, conflicting or cut branches remain undecidable. Own attributes of an unanalysed external declaration are not inferred from its ancestry. Place a namespace-pattern fallback before an unresolved criterion when that is the intended policy.
- **Same-layer dependencies are always allowed.** Use separate layers to enforce a boundary between submodules.
- **Exact source and logical target occurrences.** A forbidden dependency is attributed to its exact source declaration. Zero owned targets gives one count unit; owned targets give one unit per exact target declaration, all sharing the view/source/logical-target/dependency-kind occurrence. A narrowed population does not tighten the accepted count.
- **Out-of-layer ends are silently ignored** for layer-violation purposes. Their count is reported separately via the `coverage` mode, which splits it: classes every declared criterion answered "no" about, and classes some criterion could not be answered for at all. Assignments that stand on a layer the run could not fully answer are not part of the gap; [`architecture.doubted-assignment`](#doubted-assignment) counts them.
- **Enabled by default.** With no declared layers, the rule reports no layer violations. Other rules can still require the dependency graph.
- **Safety nets, not ambiguity errors.** The previous specificity-based algorithm rejected ambiguous configurations at load time. Under declaration-order matching, ambiguity does not exist — the order disambiguates — but the user can still **misorder** layers. Two diagnostics catch this: `architecture.unreachable-layer` (a layer that captured nothing) and `architecture.potential-shadow` (an earlier layer that silently stole classes from a later one). Both are configuration diagnostics — they fail the run unconditionally and have no severity option (see the note under [Coverage modes](#coverage-modes)). See the dedicated sections above.

### Limitations / Future work

- **No `forbid_relations:`.** Phase 2 ships whitelist-only — `relations:` lists what is permitted, and everything else is implicitly forbidden. A `forbid_relations:` keyword is rejected as redundant; if a real use case appears it can be added later without breaking whitelist users.
- **Instance calls.** The collector records `static_call`. It does not infer a dependency from an instance method call alone. A declared type can supply a separate edge.
- **Severity.** The `severity` option applies to all violations of this rule. Individual allow entries cannot override it.
- **Within a layer.** Dependencies inside one layer are allowed. Use distinct layers for submodules whose dependencies you need to restrict.

### Reference

For users migrating from a dedicated architecture-testing tool:

- **Deptrac** can assign one class to multiple layers. For independent overlapping collectors, put each classification in a separate view. Within a view choose an order and inspect the winner with `snapshot:views:assignment`.
- **ArchUnit** checks Java classes against layer predicates and can check package slices for cycles. A captured name in a Qualimetrix allow entry selects permitted targets; `acyclic: true` checks the resulting dependencies for group cycles.

For the design rationale behind the current layer policy — including why templates expand by observed binding tuples, why capture-binding is mandatory, and why `relations:` is whitelist-only — see [ADR 0059: Declared-Layer Policy and Architecture Governance](https://github.com/qualimetrix/qualimetrix/blob/main/docs/adr/0059-declared-layer-policy-and-architecture-governance.md).

## Enablement and reportable mode

Unassigned-class accepts the framework enabled switch in addition to mode. enabled:false with mode:warn is lawful and off; an explicit enabled:true with mode:ignore refuses. Use warn/error to report, or remove the exact enable. Shared layer evidence preparation runs when any enabled producer needs it; disabling a sibling does not disable this producer. Layer-violation keeps its own default-enabled/no-layers short circuit. [Configuration forms](../getting-started/configuration.md#declared-rule-forms-and-prepared-execution) apply before discovery.
