# Views
<!-- man: guide views -->
<!-- man: config architecture.views -->

Use views when one class must answer several questions: which module owns it, which technical role it has, which part of the module it belongs to.

```yaml
architecture:
  views:
    contexts:                       # who owns the class
      layers:
        - {name: orders, patterns: ['App\Orders\**']}
        - name: billing
          patterns: ['App\Billing\**']
          exposes: ['App\Billing\Contract\**']
      allow:
        orders: [billing]
    roles:                          # what the class does
      layers:
        - {name: controller, patterns: ['App\*\Controller\**']}
        - {name: domain, patterns: ['App\*\Domain\**']}
      allow:
        controller: [domain]
    subjects:                       # a finer split of contexts
      refines: contexts
      layers:
        - {name: 'subject-{ctx}-{part}', patterns: ['App\{ctx}\{part}\**']}
      allow:
        'subject-*': [{target: 'subject-*', allow_cross_instance: true}]
```

With this configuration `App\Orders\Domain\Order` belongs to `orders`, `domain` and `subject-Orders-Domain` at once. If it uses `App\Billing\Internal\Calculator`, `contexts` reports [`architecture.internal-access`](dependencies.md#internal-access): Orders may use Billing, but only its contract. The other views do not object.

Settings of one view:

| Key                        | Meaning                                                                                   |
| -------------------------- | ----------------------------------------------------------------------------------------- |
| `layers`                   | Ordered [layers](layers.md); the first match owns the class                               |
| `allow`                    | [Permitted dependencies](dependencies.md) between layers; nothing is permitted by default |
| `coverage`                 | What to do with [classes outside all layers](coverage.md#coverage-modes)                  |
| `acyclic`                  | `true` by default: judge [cycles between layers](cycles.md#group-cycle)                   |
| `refines`                  | The view whose layers must [contain](#view-refinement) this view's layers                 |
| `forbid_reach`             | Banned [indirect routes](reachability.md#forbidden-reach)                                 |
| `required_roots`           | [Required directories and permitted layers](coverage.md#required-roots)                   |
| `require_use`              | [Internal references for selected permissions](dependencies.md#direction-use)             |
| `required_root_exceptions` | [Reasons to omit individual files](coverage.md#root-exceptions)                           |

With a single policy, write `layers`, `allow`, `coverage`, `forbid_reach`, `require_use`, `required_roots` and `required_root_exceptions` directly under `architecture`: this is a view named `default`. The two forms cannot be mixed.

## Architecture views { #architecture-views }

A view answers one question about a class. `contexts` can place `Price` in Billing while `roles` places it in Domain. Each view has its own ordered layers, permissions and coverage. One run checks the same graph against all views. A reference can violate both policies, even if the layers have identical names. See the [combined example](../../guides/modular-monolith-boundaries.md) and [configuration](../../getting-started/configuration.md).

Within one view a group is a **concrete layer**. A template creates a distinct group per observed binding tuple. `domain-Billing` and `domain-Orders` therefore need permission to communicate. Overlapping matches in one view compete by order; matches in different views coexist. Use [`encapsulation`](dependencies.md#contract-leak) to check the contract inside a layer. For boundaries between submodules, declare a finer view.

## Containment { #view-refinement }
<!-- man: rule architecture.view-refinement -->
<!-- man: config architecture.views.NAME.refines -->

`architecture.view-refinement` is a project error from `architecture.layer-declaration`. With `subjects.refines: contexts`, all analysed members of each concrete subject must fall in one context. Permissions are independent. If certain members span contexts, each gets a witness from a different context. No majority wins. A missing parent assignment fails individually. An uncertain child assignment or undecidable parent (including an unanswered exclusion) fails only for that member and cannot implicate others. Inspect both assignments before changing criteria.

Each logical class counts once, including duplicate declarations. An unassigned child belongs to child coverage; an empty group satisfies containment. Edge-only targets do not establish containment. A narrow run can miss a conflict or introduce uncertainty: verify the full tree. This diagnostic cannot be baselined or suppressed inline.

**See also:**

- [Which part owns a class?](../../guides/modular-monolith-boundaries.md#c3-which-part-of-orders-owns-a-class) — an example of two views
