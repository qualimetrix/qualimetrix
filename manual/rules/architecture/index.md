# Architecture Rules
<!-- man: rule architecture -->

Describe the parts of your project as layers, say who may use whom, and Qualimetrix checks every recorded dependency against that description. Class cycles are checked without any configuration.

## Start with two modules

```yaml
# qmx.yaml
paths: [src]
architecture:
  layers:
    - {name: orders, patterns: ['App\Orders\**']}
    - {name: billing, patterns: ['App\Billing\**']}
  allow:
    orders: [billing]          # billing gets no permission to use orders
rules:
  architecture.unassigned-class:
    mode: warn                 # report classes outside both layers
```

```bash
bin/qmx check src/ --only-rule='architecture.*' --format=text --detail
```

Now a class in `App\Billing` that uses `App\Orders` gives an `architecture.layer-violation`. A clean report proves isolation only for classes that belong to a layer, which is why the example counts the others.

## Which check answers my question?

| Question                                                                                                | Configure                                          | Rule or command                                                                |
| ------------------------------------------------------------------------------------------------------- | -------------------------------------------------- | ------------------------------------------------------------------------------ |
| [Do classes depend on each other in a loop?](cycles.md#circular-dependencies){ #circular-dependencies } | nothing                                            | `architecture.circular-dependency`                                             |
| [Which references form that loop?](cycles.md#cycle-edge){ #cycle-edge }                                 | nothing                                            | `architecture.cycle-edge`                                                      |
| [Does a layer use one it must not use?](dependencies.md#layer-violations){ #layer-violations }          | `layers`, `allow`                                  | `architecture.layer-violation`                                                 |
| [Does a module reach into another's internals?](dependencies.md#internal-access){ #internal-access }    | `exposes` on a layer                               | `architecture.internal-access`                                                 |
| [Does a contract leak internal types?](dependencies.md#contract-leak){ #contract-leak }                 | `encapsulation`, `exposes`                         | `architecture.contract-leak`                                                   |
| [Do modules depend on each other both ways?](cycles.md#group-cycle){ #group-cycle }                     | nothing; `allow_cycle: true` exempts one direction | `architecture.group-cycle`                                                     |
| [Is a ban bypassed through another class?](reachability.md#forbidden-reach){ #forbidden-reach }         | `forbid_reach`                                     | `architecture.forbidden-reach`                                                 |
| [What do entry points never reach?](reachability.md#unreached-declaration){ #unreached-declaration }    | `entry_points`, enable the rule                    | `architecture.unreached-declaration`                                           |
| [Which classes belong to no layer?](coverage.md#unassigned-class){ #unassigned-class }                  | `mode: warn` or `coverage: warn`                   | `architecture.unassigned-class`, `architecture.coverage-gap`                   |
| [Did a move change a class's layer?](git-changes.md#membership-change){ #membership-change }            | `--report=git:…`                                   | `architecture.membership-change`                                               |
| [Where did a new class land?](git-changes.md#new-declaration){ #new-declaration }                       | `--report=git:…`, `report_new: true`               | `architecture.new-declaration`                                                 |
| [Would the policy refuse what it was written for?](policy-tests.md)                                     | a file of expectations                             | `architecture:test-policy`                                                     |
| [Do subjects stay inside one module?](views.md#view-refinement){ #view-refinement }                     | `refines` on a view                                | `architecture.view-refinement`                                                 |
| [Is the layer declaration itself wrong?](coverage.md#layer-declaration){ #layer-declaration }           | nothing                                            | `architecture.layer-declaration`                                               |
| [Are the sources in the right directories?](coverage.md#required-roots)                                 | `required_roots`, `required_root_exceptions`       | `architecture.required-root`, `architecture.stale-root-exception`              |
| [Does a permission still have a consumer?](dependencies.md#direction-use)                               | `require_use`, `required_roots`                    | `architecture.direction-use`                                                   |
| [Why does this class belong to that layer?](coverage.md#snapshot-assignment){ #snapshot-assignment }    | `layers`                                           | `snapshot:views:assignment`, `snapshot:views:explain`                          |
| [Who uses this class, and through what path?](../../usage/snapshots.md#static-reach)                    | `entry_points` for entry-point answers             | `snapshot:graph:dependents`, `snapshot:graph:consumers`, `snapshot:graph:path` |

## In this section

- [Layers](layers.md): how classes get into a layer. Name patterns, attributes and ancestry, [templates](layers.md#layer-templates){ #layer-templates } for a layer per module, [exclusions](layers.md#unmatched-exclude){ #unmatched-exclude }, [layers reserved](layers.md#pending-layers){ #pending-layers } for future code.
- [Views](views.md): [several independent policies](views.md#architecture-views){ #architecture-views } over the same code, such as modules and technical roles.
- [Allowed dependencies](dependencies.md): `allow`, `relations`, public contracts, [severity](dependencies.md#layer-violation-options){ #layer-violation-options } and [suppression](dependencies.md#suppression){ #suppression }.
- [Cycles](cycles.md): between classes and between layers.
- [Reachability](reachability.md): indirect routes and declarations outside all entry paths.
- [Coverage and diagnostics](coverage.md): [coverage modes](coverage.md#coverage-modes){ #coverage-modes }, [uncertain assignments](coverage.md#doubted-assignment){ #doubted-assignment }, [unreachable layers](coverage.md#unreachable-layer-diagnostic){ #unreachable-layer-diagnostic }, [misspelled types](coverage.md#unmatched-type){ #unmatched-type }.
- [Changes in Git](git-changes.md): moved and new declarations in a Git report.
- [Policy tests](policy-tests.md): what the configuration allows and refuses, stated for classes that need not exist.

Every configuration key is listed under [Configuration](../../getting-started/configuration.md#architecture). For complete worked examples see [Modular monolith boundaries](../../guides/modular-monolith-boundaries.md); for saved analyses and graph queries see [Snapshots and queries](../../usage/snapshots.md).
