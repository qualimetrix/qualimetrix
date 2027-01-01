# Policy tests
<!-- man: guide policy-tests -->
<!-- man: command architecture:test-policy -->

`check` proves that today's code satisfies the configuration. It does not show that a rule would refuse what you wrote it for: a widened `allow`, a bare target beside a restricted one or a layer moved up the list all stay green. `architecture:test-policy` states what the policy has to allow and refuse, for classes that need not exist.

## Write a test in five minutes

```yaml
# qmx.yaml
paths: [src]
fail_on: warning
architecture:
  layers:
    - {name: '{ctx}-contract', patterns: ['App\{ctx}\Contract\**']}
    - {name: '{ctx}-domain', patterns: ['App\{ctx}\Domain\**']}
    - {name: '{ctx}-api', patterns: ['App\{ctx}\Api\**']}
  allow:
    '{ctx}-domain': ['*-contract']
    '{ctx}-api': ['{ctx}-domain', '*-contract']
rules:
  architecture.unassigned-class: {mode: error}
```

```yaml
# policy-tests.yaml: a list of expectations
- edge: 'App\{ctx}\Api\Probe -> App\{ctx}\Domain\Target'
  with: {ctx: [Billing, Orders]}
  expect: allowed

- edge: 'App\Billing\{from}\Probe -> App\Orders\{to}\Target'
  with: {from: [Domain, Api], to: [Domain, Api]}
  expect: architecture.layer-violation

- class: 'App\Billing\Reports\Probe'     # a role nobody declared
  expect: architecture.unassigned-class
```

```bash
bin/qmx architecture:test-policy policy-tests.yaml
```

```text
91 case(s) of 3 expectation(s) judged: the policy answers as expected.
```

Now let the domain reach another context through static calls only, as a hurried change might:

```yaml
    '{ctx}-domain': ['*-contract', {target: '*-domain', relations: [static_call]}]
```

```text
policy-tests.yaml [1] with from=Domain, to=Domain
  App\Billing\Domain\Probe -> App\Orders\Domain\Target
  view default, kind static_call: expected architecture.layer-violation, got allowed
  layers: App\Billing\Domain\Probe: Billing-domain; App\Orders\Domain\Target: Orders-domain
```

## What an entry says

| Key         | Meaning                                                                                                                                                                                                                                         |
| ----------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `edge`      | `'A -> B'` asks about one dependency, `'A -> B -> C'` about a route. Write either `edge` or `class`                                                                                                                                             |
| `class`     | asks which layer a class belongs to                                                                                                                                                                                                             |
| `expect`    | the answer, or a map of [views](views.md) to answers                                                                                                                                                                                            |
| `kind`      | one or several dependency kinds in the words of [`relations`](dependencies.md). Left out, every kind is judged, one at a time                                                                                                                   |
| `signature` | [signature status](#signature-probes) for a pair of classes with an explicit native type kind                                                                                                                                                   |
| `given`     | all the facts about classes: `{'App\X': {implements: 'App\Y', attributes: ['App\Z']}}`, also `extends`, `member_attributes` and `interface: true`. What a stated class does not list, it does not have; `{'App\X': {}}` states that it has none |
| `with`      | values for `{name}` placeholders. Lists inside one map multiply; a list of maps adds rows                                                                                                                                                       |

| Asked about    | Answers                                                                                                               |
| -------------- | --------------------------------------------------------------------------------------------------------------------- |
| two classes    | `allowed`, `unassigned`, `architecture.layer-violation`, `architecture.internal-access`, `architecture.contract-leak` |
| a longer route | `allowed`, `architecture.group-cycle`, `architecture.forbidden-reach`                                                 |
| a class        | a layer name, `unassigned`, `architecture.unassigned-class`                                                           |

- An expected refusal names its rule. A test for "refused" would also pass when another rule refuses for another reason.
- A refusal counts only when it would fail `check`: the finding survives `suppress_namespaces` and reaches [`fail_on`](../../usage/cli-options.md#fail-on). An objection that leaves `check` green meets neither the rule name nor `allowed`. By default `architecture.layer-violation` is a warning and `fail_on` is `error`, so set one of them.
- `expect: allowed` means that no view objects and that some view has a layer for each end, so a misspelled class does not pass.
- With several views, name the one that answers: `expect: {roles: architecture.layer-violation}`. The views you leave out must not object.
- `unassigned` says that a class has no layer. `architecture.unassigned-class` also says that `check` fails because of it.
- A route's own steps have to be allowed. Test a direct refusal in an entry about the two classes.

## Testing a contract signature { #signature-probes }

With the [Billing layer](dependencies.md#contract-leak) and `fail_on: warning`, test the same type as a public return type and a private helper parameter:

```yaml
- edge: 'App\Billing\Contract\Checkout -> App\Billing\Internal\Payment'
  kind: type_hint
  signature: true
  expect: architecture.contract-leak
- edge: 'App\Billing\Contract\Checkout -> App\Billing\Internal\Payment'
  kind: type_hint
  signature: false
  expect: allowed
```

`signature` accepts a boolean only on a two-class `edge` with an explicit `kind` naming only `type_hint`, `property_type` or `constant_type`. Omit it for inheritance, other kinds, routes and class tests. If the facts leave signature status unknown, the result is `undecided` whenever the answer depends on that status. For a route, test the uncertain step separately as a pair. In `strict` mode both examples produce a leak.

## Hypothetical classes

Every entry, row and kind is judged as a project of its own. Classes of your project are known by name alone, even when a file with that name exists. A layer chosen by `patterns` or `suffix` needs nothing else. When a layer depends on attributes, interfaces or parents, the answer is `undecided` until `given` states them. That holds for the project classes a stated fact names too, because the link to them is judged like any other:

```yaml
- class: 'App\Orders\Order'
  given: {'App\Orders\Order': {attributes: 'Doctrine\ORM\Mapping\Entity'}}
  expect: entity
```

A package class is known exactly as `check` knows it: its kind, parents, interfaces and traits come from the installed package, its attributes stay unknown, and it can only end an edge. Where `check` cannot tell the layer of such a class, as on a route, the test keeps silent with it. `given` speaks of project classes alone, so install a missing package instead of describing it.

A stated class is a class unless you write `interface: true`: `{'App\Port': {interface: true, extends: 'Psr\Log\LoggerInterface'}}`. Stated parents and interfaces have to fit what PHP, a package or `given` says about them. The links you ask about are not checked that way, since the question is whether the policy would allow them.

For `kind: trait_use`, if a project trait supplies `__toString`, state `given: {'App\Printer': {implements: Stringable}}` on the class that uses it. Leave the trait itself unstated: `{}` describes a class, and the trait itself does not implement `Stringable`. If its layer depends on facts beyond its name, the answer can be `undecided`. Use `check` when you need the trait's declaration, for example when a package class also uses it.

A class belongs to the project when its file lies in the configured `paths`, and to a package when it lies in one. Without a file the longest matching PSR-4 prefix decides, and a name nobody claims is judged as a class of the project. Packages are read below `vendor` only: a linked one counts as not installed.

## Many cases

```yaml
- edge: 'App\{ctx}\{from}\Probe -> App\{other}\Domain\Target'
  with:
    - {ctx: Billing, other: Orders, from: [Domain, Api]}
    - {ctx: Orders, other: Billing, from: [Domain, Api]}
  expect: architecture.layer-violation
```

A case takes up to a millisecond, and leaving `kind` out makes fifteen of each. For a large matrix, judge every kind in one context and `kind: [type_hint, new]` in the others.

## What a test does not say

With [required roots](coverage.md#required-roots), `architecture:test-policy`
validates configuration references and prints a notice that it skips the
directory checks. Hypothetical classes have no source tree. Even a missing
directory can pass here. Run `bin/qmx check --strict-policy` on the project
to check actual files and their placement.

With [`require_use`](dependencies.md#direction-use), the command also
reports that it skips the check for real references. An expectation that
Orders may use Billing can pass after the last such reference disappears.
Run `check` on the merged tree to see whether the permission is still used.

- It does not judge your code. Run `check` as well: mistakes in the layer declaration, such as an empty template, show up only there.
- Another class of the real project can change an owner when instances of one template overlap. Add it as a witness: `given: {'App\Other\Thing': {}}`.
- `exclude`, `suppress_paths`, baselines and inline tags do not apply. `paths` select no classes either, but they have to exist, because the Composer install is found from them.
- An expected `architecture.forbidden-reach` does not name the entry of `forbid_reach` it means. A mismatch prints what the rule said, that name included.

Notes above the result point out a rule that is switched off, `suppress_paths` in the configuration, a class nobody claims, and two classes that no single view has layers for.

Exit codes: 0 when every expectation is met, 2 when some are not, 3 for an unreadable file or configuration, 4 when `max_reach_work` or `max_reach_output_bytes` was exhausted. `--config`, `--preset`, `--fail-on` and `--format=json` work as in `check`.

**See also:**

- [`architecture.layer-violation`](dependencies.md#layer-violations) — the finding that the policy produces
- [Check membership](../../usage/snapshots.md#check-membership-and-compare-revisions) — which layer got a class, and by which criterion
