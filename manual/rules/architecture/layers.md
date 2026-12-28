# Layers
<!-- man: guide layers -->
<!-- man: config architecture.layers -->
<!-- man: config architecture.layers.patterns -->

A layer is a named group of classes. This page covers how classes get into a layer: patterns, attributes, ancestry, templates, exclusions and reserved layers. For who may use whom, see [Allowed dependencies](dependencies.md).

## Configuration

`architecture.layers` is an **ordered list**. Give each layer a `name` and at least one membership criterion: `patterns`, `suffix`, `attributes`, `member_attributes`, `implements` or `extends`. Use `allow` to list permitted targets for each source layer.

`exposes` lists the classes of a layer that other layers may use. Without it the whole layer is open; `exposes: []` closes it. See [Public surfaces](dependencies.md#internal-access).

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
  coverage: ignore
```

<a id="type-patterns"></a>

**Type patterns.** Layers and `entry_points` share the same syntax for `patterns` and `exclude.patterns`. Layer `exposes` uses it too. For names under `App\Billing`, compare:

| Pattern                      | `Invoice` | `Invoice\Internal` | `Invoice2` |
| ---------------------------- | --------- | ------------------ | ---------- |
| `class(App\Billing\Invoice)` | yes       | no                 | no         |
| `App\Billing\Invoice`        | yes       | yes                | no         |
| `App\Billing\Invoice\**`     | no        | yes                | no         |

`class(...)` compares the entire observed name, including case, even for a dependency outside the analysed paths. It works for classes, interfaces, traits and enums. Write one or more PHP identifiers separated by `\` (`class(Invoice)` for a global type). Empty segments, leading or trailing `\`, whitespace, wildcards, captures, nested wrappers and extra text are invalid.

In other patterns, `*` and `?` stay inside one namespace segment, `**` may cross segments, and `{module}` / `{path:**}` capture values for template layers. Character classes and raw PCRE are rejected. Within a layer, [`encapsulation`](dependencies.md#contract-leak) restricts references from its contract to internal types.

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

The catch-all replaces the older `coverage: warn` recipe for "show me everything I haven't classified yet". The `architecture.coverage-gap` mechanism still works (see [Coverage modes](coverage.md#coverage-modes)), but with a catch-all layer it is usually unnecessary.

**YAML merge semantics.** When a preset and a project config both define `architecture.layers`, the **later source replaces the entire list** — order is the user's disambiguation tool, and merging two ordered lists would silently destroy intent. The `architecture.allow` map merges by source layer name, and the target list of one source layer is replaced whole by a later source that writes it — `[]` included, which allows that layer nothing. A higher source cannot delete a lower source's entry. Each source name under `allow` is checked against the layers `layers` declares once every source is merged, so a file may allow a layer its preset declares; a name written with `~` is still checked. Scalars such as `architecture.coverage` are overridden by the later source. The same rules for every configuration key are in [How layers combine](../../getting-started/configuration.md#how-layers-combine).

### Configuration example with vendor and shared layers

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
a capture tuple: a fixed pattern such as `class(App\Billing\Invoice)` supplies
no captures and is refused there. Under `match: all`, a
captureless pattern may add a condition. In `exclude.patterns` and `exposes`,
an exact name stays the same in every instance. Static layers have no such template
restriction.

## Membership beyond namespace patterns
<!-- man: config architecture.layers.suffix -->
<!-- man: config architecture.layers.attributes -->
<!-- man: config architecture.layers.member_attributes -->
<!-- man: config architecture.layers.implements -->
<!-- man: config architecture.layers.extends -->
<!-- man: config architecture.layers.match -->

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
[`architecture.doubted-assignment`](coverage.md#doubted-assignment). If no layer matches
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

## Layer templates

Listing `domain-Order`, `domain-Inventory`, `domain-Billing`, … in YAML stops scaling once a project has more than a handful of bounded contexts. A single layer entry can carry a **capture variable** in its name and patterns; after collection, the engine walks the discovered class set, observes which binding tuples actually appear, and produces one concrete layer per tuple — never the cartesian product.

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

Concrete layers from a template appear at the template's position in the declared list, in lexicographic order of the captured values. Allow-list selectors against expanded layers use the glob form (`'domain-*': [...]`), a capture (`'domain-{module}': [...]`) or the [exact name of one instance](dependencies.md#one-instance).

**Declaration order applies to instances too.** A set of values becomes a layer only if at least one of its classes is not already owned by a layer declared earlier. With `shared` over `App\Shared\**` first, the template `{bc}-domain` over `App\{bc}\Domain\**` creates no `Shared-domain`, so it needs no `exclude` for `App\Shared`. An earlier layer that could not answer about a class does not take it.

Nothing is reported while the template keeps at least one instance, even if a broad layer in front took all the others. Check `absorbedBindings` in [`snapshot:views:explain`](coverage.md#snapshot-assignment) to see which instances were not created and which layers own their classes. A template left without instances is an [`architecture.empty-template`](coverage.md#empty-template-diagnostic) error.

### Capture-variable grammar

- A reference is `{name}` where `name` matches `[A-Za-z_][A-Za-z0-9_]*` (PHP-identifier-like). Names are **case-sensitive**.
- A captured value matches a **single namespace segment** by default — `[^\\]+`, no backslashes. Case is preserved exactly as it appears in the class FQN.
- For multi-segment captures, use the explicit form `{name:**}` — matches one or more segments.
- A cross-segment capture (`{name:**}`) may be used in *patterns* and *relations*, but **not** embedded in a layer *name*: the expanded name must match `[A-Za-z][A-Za-z0-9_-]*`, and a multi-segment value contains `\`. Use `{name}` (single-segment) when a capture variable appears in the layer name.
- Variables in the name template MUST also appear in at least one capture-producing criterion. Reuse of the same variable across criteria binds to the same value (co-binding within a layer entry).
- Variables in different layer entries are independent — there is no global variable namespace.
- Layer names and patterns cannot contain literal `*`, `?`, `[`, `{`, `}` outside selector syntax — these characters are reserved.
- Unbalanced braces (`'domain-{module'`) are rejected at config load with a `ConfigLoadException` rather than silently treated as exact-match.

### Expansion limits
<!-- man: config architecture.max_expanded_layers -->

`architecture.max_expanded_layers` limits expansion across all templates in all views (default **500**). Expansion stops at the first instance over the limit. The error names the template, gives the limit and includes that instance in the counts. Later views appear as `unprocessed`. If the project needs more layers, raise the limit:

```yaml
architecture:
  max_expanded_layers: 2000
```

### Semantic notes — `match: any | all` and non-pattern criteria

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

Captureless **positive patterns** on a template require `match: all`. They filter observed bindings before expansion; `match: any` refuses them rather than expanding a pattern that supplies no tuple. Values in the expanded `patterns` kind still follow its OR semantics. Declare `match: all` when combining a capturing scope with non-pattern criteria:

```yaml
- name: 'aggregate-{module}'
  match: all
  patterns: ['App\Module\{module}\Domain\**']
  suffix: ['Aggregate']
  # Tuple is observed only for modules with a class matching BOTH the
  # capture pattern AND the `Aggregate` short-name suffix.
```

## Excluding subtrees within a layer (`exclude:`)
<!-- man: config architecture.layers.exclude -->

A layer can carry an `exclude:` block with the same shape as the membership criteria (`patterns`, `suffix`, `attributes`, `member_attributes`, `implements`, `extends`). Classes that match the exclude block are removed from the layer regardless of positive membership — `exclude:` is a hard filter that runs after the positive criteria.

```yaml
- name: service
  patterns: ['App\Service\**']
  exclude:
    patterns: ['App\Service\Legacy\**']
    suffix: ['LegacyService']
    match: any                 # default — class is excluded if ANY exclude criterion matches
```

An `exclude:` clause the run cannot answer — an `extends` / `implements` / `attributes` criterion on a class whose inheritance chain leaves `paths` — does not remove the class: it stays in the layer, and the doubt is reported as described under [Assignments in doubt](coverage.md#doubted-assignment). Removing it would leave its edges unjudged, which is the worse of the two errors. Such a clause is not reported as one that removed nothing either — see [When the clause removes nothing](#unmatched-exclude).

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

Two layers declaring the same pattern are otherwise refused at load time: the first takes every class the pattern names, so the second can never own one. Only the earlier layer's `exclude:` makes room — a later layer's own `exclude:` narrows what it takes, not what the earlier one already took — and so does an earlier `match: all` layer that narrows its pattern with another criterion. A third layer on the same pattern is refused behind the layer that received the carved-out classes. Whether the receiving layer gets any class is a fact about the code, reported at run time by [`architecture.unreachable-layer`](coverage.md#unreachable-layer-diagnostic). The layers that loading accepts on a repeated pattern are exactly the ones [`architecture.potential-shadow`](coverage.md#potential-shadow-diagnostic) does not report: losing the classes the earlier layer keeps is what the receiving layer was declared for.

### When the clause removes nothing { #unmatched-exclude }
<!-- man: rule architecture.unmatched-exclude -->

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
  [`architecture.unreachable-layer`](coverage.md#unreachable-layer-diagnostic). A layer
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
  a whole binding from becoming a layer counts as working, although it is no
  longer needed where an earlier layer already owns those classes.
- **It does not judge a clause the run could not answer.** An `extends`,
  `implements` or `attributes` exclusion cannot be answered about a class whose
  inheritance chain leaves `paths`. Such a clause has not been shown to remove
  nothing — the class it cannot answer about may be exactly the one it was
  written for — so while any class the layer caught leaves it unanswered, the
  clause is not reported, and nothing advises dropping it. The doubt it leaves
  is reported under [Assignments in doubt](coverage.md#doubted-assignment).
- **It is judged only with complete measured declaration evidence.** Together
  with `architecture.unreachable-layer` and `architecture.empty-template`, it
  asks declaration absence. Missing PHP, authored PHP removal, generated
  exclusions and an uncertain universe withhold that answer. A complete named
  PHP roster can cover paths while removed PHP still withholds this question.
  Without a usable Composer universe, the whole root may establish completeness;
  an arbitrary subset is not assumed to be the project. Reports name the causes
  under [Project scope](../../usage/output-formats.md#project-scope-in-every-format).

This is an ordinary project finding of `architecture.layer-declaration`: it follows `fail_on`, exact channel selection and the baseline. Inline directives cannot suppress a project aggregate with no declaration subject. Disabling `architecture.layer-violation` does not disable it.

**See also:**

- [Check membership](../../usage/snapshots.md#check-membership-and-compare-revisions) — which layer got a class, and by which criterion

## Reserving a layer for code not written yet (`pending:`) { #pending-layers }
<!-- man: config architecture.layers.pending -->

A layer that intentionally matches nothing — a module boundary declared before the module is written, or a layer temporarily emptied by a refactor in flight — would otherwise fire [`architecture.unreachable-layer`](coverage.md#unreachable-layer-diagnostic) on every run. Declare the intent instead of relaxing the diagnostic:

```yaml
- name: reporting
  patterns: ['App\Reporting\**']
  pending: true
```

`pending: true` suppresses `architecture.unreachable-layer` **for that layer only**. Nothing else changes: allow-list edges, coverage, the unassigned-class gate and every other diagnostic behave exactly as if the key were absent. The value must be a real boolean — anything else is a configuration error rather than a truthy string — and the key is rejected on a template layer, whose instances exist only because a tuple was observed in the analysed code and therefore always match something. A template that expanded to nothing is [`architecture.empty-template`](coverage.md#empty-template-diagnostic), which `pending` deliberately does not reach.

The flag is not a permanent opt-out. The moment the layer's criteria match anything, [`architecture.pending-layer-matched`](coverage.md#pending-layer-matched-diagnostic) says so.
