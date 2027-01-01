# Coverage and diagnostics
<!-- man: guide coverage -->

A clean report means little if half of the classes belong to no layer. This page covers unassigned classes, uncertain assignments, mistakes in the layer declaration and the command that explains one assignment.

## Coverage modes
<!-- man: config architecture.coverage -->
<!-- man: rule architecture.coverage-gap -->

`coverage` controls what happens when an analysed logical class
does not belong to any declared layer, or when a dependency edge has an
unclassified source or target. Isolated analysed classes are covered even when
they have no dependency edges.

!!! warning "Policy validation error"
    `architecture.coverage-gap` always fails the run, even with `fail_on: none`.
    Set `coverage: ignore` to turn it off. This leaves [required roots](#required-roots)
    active. See [all seven declaration validator channels](#layer-declaration) and the independent [direction check](dependencies.md#direction-use).
    `architecture.layer-violation` still accepts suppressions and a baseline.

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
<!-- llms:skip-end -->

To suppress the diagnostic for a known set of unclassified classes, declare a catch-all layer covering them (or accept the gap by leaving `coverage: ignore`). A catch-all silences the undecided part too — an undecidable layer does not stop a later layer from matching — but it silences it by *assigning* those classes to the catch-all, which is a guess, not an answer. The class is then judged against the catch-all's allow-list while it may really belong to the layer that went unanswered. To make the assignment right instead, analyse the declaration where the chain stops: widen `paths` to include it when it is your own code. A vendor type that is itself undecided (the far end of a dependency edge) is settled by a `patterns` layer for its namespace declared *before* the layer that could not answer it. `snapshot:views:assignment` names where the chain stops and keeps naming the unanswered layer beside the assignment either way.

### Assignments in doubt { #doubted-assignment }
<!-- man: rule architecture.doubted-assignment -->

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

## Unassigned classes { #unassigned-class }
<!-- man: rule architecture.unassigned-class -->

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

Unlike the eight architecture *configuration* diagnostics, this one reports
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

### Enablement and reportable mode

Unassigned-class accepts the framework enabled switch in addition to mode. enabled:false with mode:warn is lawful and off; an explicit enabled:true with mode:ignore refuses. Use warn/error to report, or remove the exact enable. Shared layer evidence preparation runs when any enabled producer needs it; disabling a sibling does not disable this producer. Layer-violation keeps its own default-enabled/no-layers short circuit. [Configuration forms](../../getting-started/configuration.md#declared-rule-forms-and-prepared-execution) apply before discovery.

**See also:**

- [`architecture.coverage-gap`](#coverage-modes) — unassigned ends of dependencies, not classes
- [Check membership](../../usage/snapshots.md#check-membership-and-compare-revisions) — which layer got a class, and by which criterion

## Declaration diagnostics { #layer-declaration }
<!-- man: rule architecture.layer-declaration -->

**Rule ID:** `architecture.layer-declaration`

This producer has its own `enabled` switch and no severity or numeric threshold
option. It owns seven configuration-error channels (`architecture.coverage-gap`,
`architecture.unreachable-layer`, `architecture.pending-layer-matched`, `architecture.potential-shadow`,
`architecture.view-refinement`, `architecture.empty-template`, `architecture.required-root`) and five ordinary channels (`architecture.unmatched-exclude`,
`architecture.doubted-assignment`, `architecture.layer-overlap`, `architecture.unmatched-type`, `architecture.stale-root-exception`). Configuration errors always fail when published; baseline and
inline suppression cannot accept them.
Together with `architecture.direction-use`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak`, `architecture.group-cycle`, `architecture.forbidden-reach`, `architecture.unreached-declaration` and `architecture.unassigned-class`,
the layer policy has 20 channels available outside Git.
Git reports add two independent event channels: `architecture.membership-change` and `architecture.new-declaration`.

`architecture.unmatched-exclude`, `architecture.unreachable-layer` and
`architecture.empty-template` end their message by naming the configuration that
wrote `architecture.layers` (`Written by configuration file "…" (imported by
configuration file "qmx.yaml").`); `architecture.unmatched-type` names its writer
and path in its own words. Layers from a shared base, installed or not, are judged:
writing `architecture.layers` in your own file replaces the base's list whole.

| Selection door                                                   | Seven configuration-error channels           | Five ordinary channels                |
| ---------------------------------------------------------------- | -------------------------------------------- | ------------------------------------- |
| Disable `architecture.layer-violation`                           | Still enabled by declaration producer        | Still enabled by declaration producer |
| Select only a foreign rule                                       | FilterExempt: still published                | Not published                         |
| Disable a diagnostic channel or its project level                | Not published                                | Not published                         |
| Disable `architecture.*`                                         | Declaration producer disabled: not published | Not published                         |
| Disable `architecture.layer-declaration` or its `enabled` option | Not published                                | Not published                         |

`architecture.layer-violation` owns only forbidden edges; the independent
`architecture.unassigned-class` owns the assignment count. Layer policy is
prepared for any active layer-policy rule, and the evidence walk is
shared. Selection does not override a channel's measured-scope predicate.
Ordinary project diagnostics can be disabled or accepted in a baseline; an
inline directive has no declaration subject to reach for these project findings.

### Required source directories { #required-roots }
<!-- man: rule architecture.required-root -->
<!-- man: config architecture.required_roots -->

`architecture.required-root` is a project error from the `architecture.layer-declaration`
validator. Use it when the directory matters even if the namespace stays the same.
Set [the root map and any exceptions](../../getting-started/configuration.md#architecture) under
`architecture` for the default view or under `architecture.views.NAME` for a named view.

```yaml
paths: [src]
architecture:
  layers:
    - {name: billing, patterns: ['App\Billing\**']}
    - {name: orders, patterns: ['App\Orders\**']}
  required_roots:
    src/Billing: [billing]
    src/Orders: [orders]
```

```bash
bin/qmx check --strict-policy --format=json
```

Move `App\Billing\Invoice` from `src/Billing` to `src/Orders` without editing
the class. Its layer is still `billing`, so even `coverage: error` can pass.
The new location permits only `orders`. Move the file back. If you also
deleted `src/Billing`, the missing directory is a separate error. An empty
directory satisfies presence; this check cannot tell which files used to exist.

Within each view the deepest containing root determines the allowed layers.
Every nested directory declared as a root must exist independently. Each
named class, interface, trait and enum in a file must belong to an allowed
layer. An unassigned type also fails. A catch-all such as `external` gets no special
treatment: allowing it can hide misplaced code. If all possible assignments
agree on admission, that decides the result. Conflicting declarations or
uncertain matches that could change the result leave the check unjudged.

The check looks for regular PHP files even outside Composer and the configured
paths, before project exclusions and generated-file filtering. It skips
`.git`, `vendor` and `node_modules` and does not follow directory links.
Declaring a root does not add files to the analysis. A confirmed omission
without an exception is an error. Include the files in the project inputs
or [explain individual omissions](#root-exceptions).
Even a file containing only functions must be analysed or excused.

An ancestor, duplicate declaration or template witness in another file can
change the layer of a required class. Placement therefore checks the inputs
of ordinary discovery and can reread selected files outside the required
directories. Those files acquire no placement obligation of their own.
If their evidence is incomplete, the report keeps any independent directory,
omission and placement errors.

An unreadable directory, an uncertain link, changed input or failed inspection
can leave a root unjudged. The extra traversal, file verification and reporting
have separate limits on work, bytes and available memory. A policy too large
to report even the mandatory answers is refused at configuration time. If a
limit stops the check, unfinished roots remain unjudged and proven errors
remain visible. Snapshot limits are independent. File checks sample the
working tree at several points; they cannot guarantee an atomic snapshot.

Each directory survey, required candidate list, required header list, final
reconciliation and each pass over supporting inputs has its own allowance
of 100,000 entries and 16 MiB of paths. Surveys include non-PHP names.
Keep unrelated trees outside required directories; analysis exclusions do
not shorten the survey.

Supporting checks count the walk, target selection, publication, retained
routes, delivery and final confirmation separately. Additional file samples,
headers, the list of eligible inputs and parser requests also have separate
allowances. Retries share the request allowance. Only supporting checks omit
the verified project directory prefix when counting path bytes. Long relative
names, outside paths, retries or shared memory limits can still stop a check
below 100,000 files. Memory estimates include full paths.
For short paths, allow roughly 20 KiB per additional analysed file with
header checks. This conservative reservation accumulates across passes
and can exceed the measured heap increase. If the diagnostic names the
memory reservation, try `--memory-limit=1G` on a machine with enough RAM.

Final rereads allow 256 MiB each for required and
supporting files, including one end-of-file probe per read. The inventory
reserves 16 MiB of process memory for subsequent work.

Placement shares 4,000,000 work units and 128 MiB of byte accounting across
views. Each declaration costs at least one unit per layer in its view.
For example, 8,000 declarations checked against 520 layers already exceed
the work limit. Reduce the number of layers in that view or restrict the
obligation to the directories that need it. Repeated uncertain conditions
on one class can be resolved together (up to eight facts, 256 combinations).
If refinement runs out of resources, the check retains all previously
possible owners. A separate `architecture.max_expanded_layers` diagnostic
means that replaying a disputed template needs more instances. Check the
template and raise that setting if the additional instances are intended.
Replay has its own cumulative count across views. It starts only for roots
with named declarations. If expansion fails, the check still evaluates
static criteria against verified facts and retains independent breaches.
The extra pass over template witnesses can examine classes outside the
roots. When it can reuse ordinary class facts, it has a separate allowance of
4,000,000 work units and 128 MiB. Exhausting it leaves direct assignments
available. Rebuilding class facts for placement consumes
the shared placement budget. When several views share a limit, their order
can affect which answers finish. A fallback scan of static criteria has
4,096 units per declaration. An unfinished scan leaves that decision open.

Placement rebuilds facts when declarations conflict, a project type shares
a PHP built-in name, or a reference in an installed package needs the
canonical spelling of a built-in or project type. This affects only the live
root check. If a trait might supply `__toString()`, a project declaration of
`Stringable` can also make its parent interfaces possible. Independently
proven relationships still count.

If a single project declaration shares a PHP name, placement keeps the
ordinary choice of interface list. An explicit list takes precedence over
the PHP table. Placement then recomputes implicit `Stringable` from project
facts without switching lists. For example, adding `__toString()` to a
project `DOMNodeList` preserves its fallback `Traversable`. Removing the
method from a project `SimpleXMLElement` cannot introduce `Traversable`
when ordinary matching had already skipped the fallback. Parent classes
and attributes keep their independent evidence. Ordinary assignments and
saved answers retain their original semantics.

Rechecking headers also accounts for previously observed ancestors,
interfaces and traits, including those outside the roots. Deep hierarchies
and long names can exhaust the byte allowance before the work-unit limit.
Even a reference outside a required root can trigger a project-wide search
for affected classes. A template can also require rebuilding all witnesses.
If the shared allowance runs out, unfinished placements remain unjudged,
including those in other views. File order within a view matters too:
a class that needs the rebuilt graph can exhaust the allowance before a
later class can reuse an existing answer. Use `--strict-policy` in CI to fail when
proof is incomplete. An ordinary run can exit successfully if no breach
was established before the limit.

The check uses only package facts already read during ordinary analysis.
For example, finding `__toString()` in one trait can stop an earlier search
before it reaches a second installed trait. If the first trait is disputed,
the second trait's method cannot serve as proof until it has been observed.
Strict mode rejects an unresolved assignment in this case.

Placement also respects the order in which ordinary analysis observed
external types. For example, an unresolved trait alias on a parent already
examined when a child was classified can leave the child's assignment open.
An alias first observed later does not retroactively change that answer.

The report reserves up to 4 MiB for mandatory answers and exceptions and
8 MiB for additional reasons and breaches. These estimates include escaping
and repeated output. Shorten long labels or reasons if the report exceeds
its budget. Increasing PHP memory alone does not raise fixed limits.

Each project root in each view is one [strict policy obligation](../../usage/cli-options.md#strict-policy).
A narrowed run or hook cannot certify the project. A Git report still judges
the working tree, even when the diff is empty or the staged file differs.
Neither Git filtering, `fail_on: none`, suppressions nor a baseline can hide
a proven validator error. If a separate Git movement comparison is incomplete,
the report retains the placement error and exits with code 4.

### File exceptions and stale entries { #root-exceptions }
<!-- man: rule architecture.stale-root-exception -->
<!-- man: config architecture.required_root_exceptions -->

For a generated file omitted by project policy, add this map beside
`required_roots` in the same view:

```yaml
required_root_exceptions:
  src/Billing/Schema.php: Generated from the payment provider schema
```

The reason excuses only the known omission of that exact regular PHP file
in this view. The [path rules](../../getting-started/configuration.md#architecture)
apply to both maps.
It cannot excuse a missing directory, an unknown file identity, a failed
read or a wrong layer. Analysed files still undergo placement checks.
Review active exceptions in the policy evidence even on a clean run.
An exception leaves a gap in what you know about consumers of a layer.

`architecture.stale-root-exception` is an ordinary project warning from
`architecture.layer-declaration`. Remove the entry when a complete project
check shows that the file is gone, renamed or already analysed. Running
locally with `--include-generated` alone cannot establish that. A gap in
the file survey of the owning root withholds the warning. A gap assigned
to a separate nested root in this view affects only that nested root.
Incomplete collection or an interrupted final comparison affects every
exception. Doubt about layer membership alone does not affect file status.
If status
is unknown, the check withholds the warning and baseline cleanup cannot
assume an old warning has expired. This channel follows `fail_on`, selection
and baseline rules and adds no strict obligation.

### Unreachable-layer diagnostic
<!-- man: rule architecture.unreachable-layer -->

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
[`architecture.unmatched-exclude`](layers.md#unmatched-exclude). Missing PHP, authored PHP
removal, generated exclusions and an uncertain universe withhold absence claims.
A whole-root fallback may establish completeness without a usable Composer
universe; an arbitrary subset cannot. Reports name measured causes rather than
using report state alone as permission.
It is a configuration diagnostic (see the note under [Coverage modes](#coverage-modes)): it fails the run unconditionally whenever it fires, and it is not configurable, baselineable, or suppressible with `@qmx-ignore`. Three possible causes:

1. **Shadowed by a broader layer earlier in the order.** A pattern like `'**'` or `'App\**'` declared before a narrower one captures every class first.
2. **Pattern matches no class in the analysed codebase and is never seen as a dependency-edge end either.** The layer is declared for a namespace that doesn't exist yet — or the namespace was renamed.
3. **DTO-only layer with no outgoing dependencies that happens not to have any classes registered yet.** Hit counting covers both classes in the analysed set and dependency-graph edge ends (the source and target layer of every recorded dependency), so a layer that matches no analysed class but is still observed as one end of a dependency edge — e.g. a vendor namespace outside `paths:` such as `ClickHouseDB\**`, which is only ever seen as a dependency *target* — counts as reached and does not fire this diagnostic. This case only arises when the layer truly matches neither a class nor an edge end.

A template creates no instance whose classes all belong to [earlier layers](layers.md#layer-templates), so an instance is reported here in two cases: another instance of the same template takes its classes, or a criterion under `match: all`, such as `implements`, went unanswered for every class of the instance because it names a type the run never met.

Run [`qmx snapshot:views:assignment <class>`](#snapshot-assignment) to inspect specific classes when triaging.

A layer that is empty **on purpose** — declared ahead of the module it describes — is not one of these cases: declare it [`pending: true`](layers.md#pending-layers) and this diagnostic skips it.

### Pending-layer-matched diagnostic
<!-- man: rule architecture.pending-layer-matched -->

`architecture.pending-layer-matched` fires once per layer declared [`pending: true`](layers.md#pending-layers) whose criteria matched at least one class or dependency-edge end. It is a configuration diagnostic (see the note under [Coverage modes](#coverage-modes)): it fails the run unconditionally whenever it fires, and it is not configurable, baselineable, or suppressible with `@qmx-ignore`.

It exists because `pending: true` switches a safety net off, and a switched-off safety net has to be temporary. Without this diagnostic the flag would keep suppressing `architecture.unreachable-layer` after the code finally arrived, and the layer would silently stop being checked for typos and shadowing for the rest of the project's life.

**A match counts even when the layer did not win it.** A pending layer whose classes are all captured by a broader layer declared earlier is assigned nothing, so counting assignments would report zero — exactly in the case where the declaration lies loudest: the code exists, and the layer meant to own it is being shadowed. The diagnostic therefore counts every match, winning or not. The fix is then two edits: remove `pending: true`, and move the layer above the broader one.

### Empty-template diagnostic
<!-- man: rule architecture.empty-template -->

`architecture.empty-template` fires once per template layer that expanded to **zero** concrete instances when measured scope permits declaration absence. It also fires once per instance that `allow` or `forbid_reach` [names exactly](dependencies.md#one-instance) and the run did not produce. Typical causes are a typo in the pattern or a single-segment `{var}` where the binding spans multiple namespace segments (use `{var:**}`).

Like `architecture.unreachable-layer`, this diagnostic requires complete declaration evidence. Qualimetrix skips the check if it cannot establish that all declarations are accounted for, for example when a top-level `exclude` removes PHP files within the measured project scope. `suppress_paths` and `suppress_namespaces` filter findings after analysis, so matching classes still contribute to template expansion.

A template with no instances leaves its policy inactive. The diagnostic fails the run regardless of `fail_on`; see [Coverage modes](#coverage-modes). When earlier layers own every class the template matches, or its own `exclude` removes them, the message says so and names the layers with example classes. Otherwise there are three common causes:

1. **Typo in the template pattern.** `App\Modul\{module}\Domain\**` instead of `App\Module\{module}\Domain\**` — no class matches and no instance is created.
2. **A refactor renamed or removed the module.** Check whether any class still matches the pattern.
3. **Single-segment capture spanning namespace separators.** `App\{path}\Domain\**` where `path` is meant to capture `Module\Order` (two segments). Switch to `{path:**}` to allow cross-segment captures.

### Potential-shadow diagnostic
<!-- man: rule architecture.potential-shadow -->
<!-- man: rule architecture.layer-overlap -->

`architecture.potential-shadow` is a configuration error for a comparable
pattern declared after a broader layer that takes its classes.
Pairs are drawn only between established matches; an unanswered `exclude:`
does not establish a shadow. One occurrence names each `(assigned, shadowed)`
pair with a deterministic sample of up to five classes.

Put `class(App\Invoice)` before `App\Invoice`, `App\**`, a matching glob
such as `App\*`, or `**`. When both patterns match `App\Invoice`, this order
qualifies for `narrower-declared-first`. Reversing them loses that exemption.
Two identical exact names are equal in scope.

Three first-match exemptions have explicit names:

| Exemption                 | Meaning                                                                                                          |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| `narrower-declared-first` | An exact name, narrower subtree or wildcard pattern below it (`App\Api\*Tariff*\**`) precedes a broader pattern. |
| `receives-what-it-leaves` | An equal pattern receives the classes an earlier `exclude:` or `match: all` layer leaves.                        |
| `non-pattern-precedence`  | Suffix, attribute, ancestry or otherwise incomparable criteria resolve by declared order.                        |

The third is ordinary precedence, not a configuration error. When a reachable
non-pattern layer loses some classes to an earlier layer,
`architecture.layer-overlap` reports that partial loss at fixed **info**,
once per pair. It does not duplicate an unreachable-layer finding for a layer
that received nothing. Reorder or refine the criteria if that precedence was
unintended; [`snapshot:views:assignment`](#snapshot-assignment) shows the exact exemption for a class.

### Unmatched criterion types { #unmatched-type }
<!-- man: rule architecture.unmatched-type -->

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
spelling suggestions. A subtree suggestion preserves a trailing `\**`.
An exact name is never replaced with a subtree.

## Inspecting layer assignment for a single class { #snapshot-assignment }

Use the [snapshot](../../usage/snapshots.md) to check which layer won and why.
For a `service` layer (`App\Service\**`) before `rest` (`App\**`), try:

```bash
bin/qmx snapshot:views:assignment 'App\Service\UserService' --view=default
bin/qmx snapshot:views:explain 'App\Service\UserService' --view=default
```

The first command answers in text:

```text
App\Service\UserService
  default  service  pattern App\Service\**
    also matches rest  pattern App\**  shadowed by service  exempt: narrower-declared-first
```

`explain` adds a line per layer with the criteria that match, fail or stay
undecided. A layer with `exposes` also states whether it exposes the class.
A template instance left out because earlier layers own all its classes has
its own line:

```text
Layer not created: Shared-domain  from {bc}-domain  classes taken by shared
```

With `--format=json`, after `meta` and snapshot status, the first answer
includes the assignment data described below. Omit `--view` to inspect all views in declaration order;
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

`explain` returns `assignment`, `emptyTemplates`, `absorbedBindings` and `layers`.
`absorbedBindings` lists template instances that were not created because the
layers in `takenBy` own all their classes. Look at each
layer's `alternatives` for matched, failed or undecidable criteria, then
`exclusionApplied` and `exposures` to check exclusions and public API matches.
