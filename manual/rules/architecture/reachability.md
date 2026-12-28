# Reachability
<!-- man: guide reachability -->

Layer rules judge direct dependencies. These rules follow whole paths: one bans indirect routes between layers, the other lists declarations no entry point reaches.

## Forbidden routes { #forbidden-reach }
<!-- man: rule architecture.forbidden-reach -->
<!-- man: config architecture.forbid_reach -->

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
  forward class names, then sites. [Strict Git reports](../../usage/git-integration.md)
  can miss an exit-only change because the entry file owns the finding.

**See also:**

- [`architecture.layer-violation`](dependencies.md#layer-violations) — direct dependencies only
- [Trace consumers](../../usage/snapshots.md#static-reach) — who reaches the class, and through which path

## Unreached declarations { #unreached-declaration }
<!-- man: rule architecture.unreached-declaration -->
<!-- man: config architecture.entry_points -->

**Rule ID:** `architecture.unreached-declaration`

**Severity:** Info (disabled by default)

Start with the [consumer queries](../../usage/snapshots.md#static-reach).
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

To add a worker by [exact name](layers.md#type-patterns), append
`- patterns: ['class(App\Queue\Worker)']` to `entry_points`. This entry alone
does not make `App\Queue\Worker\Helper` a root. To remove just the worker
from a broader entry criterion, add `exclude: {patterns: ['class(App\Queue\Worker)']}`
to that criterion.

The rule excludes proven and possible entry points and all classes reachable
from either. A class reached only from possible roots represents a gap.
Incomplete collection or no proven roots withholds all findings. Missing
criteria with the rule enabled exits 3.

This rule continues from a referenced interface or parent class to its
[implementations](../../usage/snapshots.md#implementations). It counts every
declared implementation as reached, so an adapter no container wires stays
off the list. Framework interfaces lead nowhere: add validators, voters,
normalizers and similar roles to `entry_points`, for example
`- implements: ['Symfony\Component\Serializer\Normalizer\NormalizerInterface']`.

Both rules follow static class dependencies, including PHPDoc. Check DI
registrations, reflection, events, string references and excluded tests
before acting. Add missing roots or widen the scope and rerun; a finding
alone cannot establish that deletion is safe.

Before the rule followed implementations, with the Symfony criteria above, we manually checked a random sample of 20
findings from each of four applications. Of 80 declarations, 35 had code
references outside the paths reached from those roots, 24 showed framework
or configuration evidence (including migrations), and 6 had only test
references in our search. The other 15 remained unresolved. We confirmed
**0 of 80** as unused. This measures the yield of a deletion review;
references alone cannot establish runtime use or the precision of a dead-code detector.

**See also:**

- [Trace consumers](../../usage/snapshots.md#static-reach) — who reaches the class, and through which path
- [`code-smell.unused-private`](../code-smell.md#unused-private-members) — dead members inside a class
