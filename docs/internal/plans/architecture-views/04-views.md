# Stage 04 — Views

## Purpose

Today a class belongs to at most one layer: first match wins, one partition, one
allow-list. "Domain must not know Api" and "Billing must not know Orders" cannot both be
checked without a cross product of layers. Two configs with one shared baseline accept
each other's violations silently, because the identity carries no partition. Views make
several independent partitions first-class, in one config and one run.

## Grammar (contract)

```yaml
architecture:
  views:
    contexts:                 # view name: [a-z][a-z0-9-]*
      acyclic: true           # default true
      coverage: ignore        # ignore | warn | error
      layers:   [ ...today's layer entries, plus optional `exposes:` ... ]
      allow:    { ...today's allow map... }
    roles:
      layers:   [ ... ]
      allow:    { ... }
    subjects:
      refines: contexts       # every subject group lies inside one context group
      layers:   [ ... ]
      allow:    { ... }
  max_expanded_layers: 500    # total across views
```

### Single-view form

- Top-level `architecture.layers`, `architecture.allow` and `architecture.coverage` are
  the view named `default`.
- `coverage-gap` is renamed to `coverage` everywhere. It is one spelling, a `Breaking`
  change.
- Writing both `layers` and `views` is refused at load (exit 3), naming both keys.

### Inside a view

- Today's semantics are unchanged: ordered first match, templates and captures,
  `exclude`, `pending`, `relations`, `allow_cross_instance`, diagnostics.
- `coverage: error` gives "every class has exactly one group" in that view: first
  match already gives "at most one". There is no separate cardinality option.

### `exposes`

- `exposes: [patterns]` on a layer declares its public surface.
- An edge allowed by `allow` whose target lies outside the target layer's `exposes` is
  an `architecture.internal-access` finding.
- A layer without `exposes` exposes everything.
- Same-layer edges are never judged by `exposes`.

### `acyclic`

- `acyclic: true` keeps today's load-time refusal of a cyclic exact allow graph for
  that view.
- Glob and captured selectors cannot be judged at load. Stage 05 judges every
  selector form the same way at run time, on the allowed group graph. Load-time
  refusal stays an early answer for the exact subset; it is not the only check.
- With `acyclic: false`, mutual exact allows are legal (declared mutual ports).

### `refines`

- `refines: <view>` requires every concrete layer of this view to sit inside exactly
  one concrete layer of the refined view, judged on assigned classes.
- A breaking class gives `architecture.view-refinement`. It is a configuration
  diagnostic and cannot be baselined.
- Refinement chains must be acyclic; this is checked at load.

### Merging config sources

- `views` is a named map merged by view name.
- Inside one view: `layers` is replaced whole by a later source; `allow` is merged by
  source layer name.

### Dropped: `allow_same_layer`

`allow_same_layer` is listed as future work today. It is dropped: a finer view expresses
the same intent and is checkable on its own.

## Decisions

1. **The view name is part of every architecture identity.**
   - The occurrence evidence of `layer-violation`, `internal-access` and every per-view
     diagnostic gains `view`. That includes channels without an occurrence key today:
     `coverage-gap`, `unreachable-layer`, `potential-shadow`, `unassigned-class`.
   - All existing `architecture.*` baseline entries change identity: CHANGELOG
     `Breaking`, and the occurrence freeze guards are updated in the same change.
   - Limit: two separate single-view configs are both `default` and still share
     identities. The docs say "use one config with named views"; control case C2b
     asserts the one-config form, and the two-config form stays a documented limit.
   - Channel names do not change: `architecture.coverage-gap` still reports a gap. Only
     the config key becomes `coverage`.
2. **Message shape.**
   - With more than one view, messages start with `View "subjects": `. With only
     `default`, they are unchanged.
   - Machine formats always carry `view`.
3. **One membership engine per view; one edge walk shared.**
   - Membership is resolved per view with today's `LayerRegistry` semantics.
   - Edges are walked once and judged against every view.
   - Runtime: membership O(classes × criteria) per view; judgement O(E × views).
4. **Placement.**
   - Views live in `src/Analysis/Policy/Architecture/` (same owner as layers), with a
     new subfolder `View/`.
   - `ArchitecturePolicy` changes from holding one configuration to holding a
     `ViewSet`.
   - Before creating folders, run the subject-cohesion check on this capability's
     folders, with counts by tool, and record the table in the stage review.
   - "Layer" also names a config-file layer in `Analysis/Configuration/Document`. New
     code says "view" and "layer" only in the architecture sense.
5. **Self-analysis stays on the single-view form.**
   - The generator `scripts/generate-modular-architecture-production-inventory.php`
     keeps emitting `layers`/`allow`. It must emit `coverage` instead of `coverage-gap`.
   - Identities change: targeted ratchet entries are regenerated with a reviewed diff.
6. **Finding-gate learns the new paths.**
   - `scripts/finding-gate/YamlInputMap.php` hard-codes `architecture.layers[i]`
     (225–230); teach it `architecture.views.<name>.layers[i]`.
   - Identity changes are declared in the gate maps; run the gate with `--reference`.
7. **`debug:layer-assignment` answers per view** (all views, or `--view`). Stage 07
   renames it.
8. **Namespace-level coupling thresholds.**
   - `coupling.cbo` at namespace level (`NamespaceCboOptions`) is a threshold on an
     automatic grouping: the incentive behind the incident.
   - Decision: when at least one view is declared, the guide recommends judging
     coupling on views (stage 07 queries) and lowering namespace thresholds to
     warnings.
   - The rule itself is not changed in this stage. A view-level coupling rule is
     listed under "Later" in the overview.
   - If the corpus run shows namespace CBO findings that disappear by moving a class
     across a declared view boundary, raise it to the owner as a decision before
     stage 05.

## Contracts (internal unless marked)

- `ArchitectureSection` declares `views` beside the single-view keys.
  `qmx.schema.json` is regenerated.
- `ViewDefinition`: `name(): string`, `acyclic(): bool`, `coverage(): CoverageMode`,
  `refines(): ?string`, `layers(): list<LayerDefinition>`, `allow(): AllowList`.
- `ViewSet`: `all(): list<ViewDefinition>`, `get(string $name): ViewDefinition`, in
  declaration order.
- `LayerDefinition` gains `exposes(): ?MembershipCriteria`.
- The public layer-assignment inspector contract (`Contract/`) answers per view.
- New channels:
  - `architecture.internal-access`: warning, declaration subject, identity (view,
    source, target, kind);
  - `architecture.view-refinement`: configuration diagnostic.

  Both go through every address in the overview's "Registration addresses", including
  `ArchitectureChannels::PRODUCERS`.

## Cases

- C2a: `roles` and `subjects` in one config. Both rules fire on the same edge, as two
  findings with different `view`.
- C2b (one config, two views): a baseline from one view does not accept the other's
  finding. The two-config form stays a documented limit.
- C5a: `exposes` replaces the duplicate `contract-{ctx}` layers. Internal access is
  `internal-access`; contract access is clean.
- C5b: with `acyclic: false` and mutual exact allows, the config loads, with no
  findings. Stage 05 adds the cycle signal for `acyclic: true`.
- Refused at load:
  - a view with zero layers;
  - an unknown `refines` target;
  - a refinement cycle;
  - both `layers` and `views`;
  - `coverage-gap`, with a message naming `coverage`.
- A class unassigned in one view and assigned in another: each view judges coverage
  on its own.
- Templates over `max_expanded_layers` in total: refused, with per-view counts.

## Test plan

- Unit:
  - grammar and refusals;
  - two-source merge;
  - `ViewSet` order;
  - refinement;
  - `exposes`;
  - identity contains `view`.
- Integration:
  - three views over one tree, each channel firing once;
  - workers 0 vs N;
  - baseline round trip per view.
- Governance: channel fixtures and occurrence freeze guards updated deliberately;
  schema freshness.
- Gate: `composer gate -- --reference=<stage base>` with declared identity changes.
- Control cases: C2a, C2b and C5a flip; C5b now loads.
- Corpus: context, role and subject views on the applications that already have a
  config. Record config line count, run time and RSS for 1, 2 and 3 views.

## Definition of done

- Grammar, decisions 1–8 and the new channels at every registration address.
- Docs:
  - website `rules/architecture` reworked around views;
  - the modular-monolith page's recipes updated;
  - the stage 02 hint changes from "declare layers" to "declare views";
  - `getting-started/configuration` and `qmx.schema.json` updated.
- ADR "Architecture views": supersedes the single-partition part of ADR 0006; records
  the drop of `allow_same_layer` and the namespace-threshold decision.
- CHANGELOG `Breaking`: identity change, `coverage-gap` → `coverage`,
  `allow_same_layer` dropped. Migration steps are written from the consumer's side.
- Runtime: three views cost at most 1.5× one view in an architecture-only run.
- `composer check` and `composer check:gate` are green.

## Packages

| Package                    | Files                                                                                                                                                                                                                                                                                                                                                  | Depends on |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------- |
| 04-A grammar               | `src/Analysis/Policy/Architecture/Configuration/**`, `src/Analysis/Configuration/ConfigSchema.php` entries, editor schema generation, `qmx.schema.json`, test support `ArchitectureDocument`, tests                                                                                                                                                    | —          |
| 04-B model and judgement   | `src/Analysis/Policy/Architecture/{View,Layer,Observation,Allow,UnassignedClass,LayerAssignment}/**`, `ArchitecturePolicy.php`, `Contract/**`, `src/Analysis/Run/RuleProducerPreparation.php`, `src/Infrastructure/Console/RunSetup/CapabilityState/**`, DI `ArchitectureConfigurator`, manifest entries and `ArchitectureInternalTopologyTest`, tests | 04-A       |
| 04-C findings and channels | `src/Analysis/Policy/Architecture/{LayerViolation,LayerDeclaration}/**` and every `*Diagnostic*` class, `ArchitectureChannels`, new channel classes, `governance/Channel/**`, `governance/Occurrence/**`, presentation and remediation registration, tests                                                                                             | 04-B       |
| 04-D tooling               | `scripts/finding-gate/**`, `finding-gate/**` cases and maps, `debug:layer-assignment` output, the self-analysis generator's `coverage` key, ratchet entries                                                                                                                                                                                            | 04-C       |
| 04-E docs                  | `website/docs/**` (EN+RU), Architecture README, ADR, CHANGELOG                                                                                                                                                                                                                                                                                         | 04-C       |
| 04-F control cases         | every stage 01 expectation: the `view` field in all tuples, and `coverage-gap` → `coverage` in configs (C1e and others); outcome flips for C2a, C2b, C5a, C5b                                                                                                                                                                                          | 04-C       |

Before 04-B starts, re-take `enumeration-architecture-policy.md` with `ls` of every
Architecture subfolder. Assign every file whose behaviour depends on a single partition
to 04-B or 04-C. A file assigned to neither is a stop.

04-D, 04-E and 04-F run in parallel after 04-C.
