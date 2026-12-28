# Self-analysis

## Investigate with QMX

**Who uses a declaration?** For a single known caller, read the code. For a
change with unknown reach, capture `src` explicitly; a baseline check does
not save a snapshot. Run from the repository root.

```bash
bin/qmx snapshot:create src --format=json
# Use the returned ID after checking complete, failures, files and views.
id='<snapshot ID>'
target='Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy'
bin/qmx snapshot:graph:dependents "$target" --snapshot="$id"
bin/qmx snapshot:graph:consumers "$target" --by=view:default --snapshot="$id"
bin/qmx snapshot:graph:path 'Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition' "$target" --snapshot="$id"
```

Use `dependents` for reference sites, `consumers` for the owning groups
(add `--transitive` for indirect callers), and `path` for one suspected
route. Check omitted counts and uncertainty. For many questions export once
with `bin/qmx snapshot:export "$id" --format=json`. Confirm dynamic wiring,
strings, scripts and tests separately before deleting anything.

For `snapshot:graph:unreached`, use a temporary config in the repository
root. If you put it elsewhere, adjust the import relative to that file.

```yaml
imports: [qmx.yaml]
architecture:
  entry_points:
    - attributes: ['Symfony\Component\Console\Attribute\AsCommand']
    - patterns:
        - 'Qualimetrix\Infrastructure\Console\Application\Application'
        - 'Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics'
        - 'Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint'
        - 'Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory'
```

```bash
bin/qmx snapshot:create src --config=reach.yaml --format=json
bin/qmx snapshot:graph:unreached --snapshot='<new snapshot ID>' --format=json
```

Check `provenRoots`, `gap` and omissions. These roots cover attributed commands
and the imports in `bin/qmx`. An editor schema
type can be unreachable from those roots and still serve the schema generator.

**What changed?** Use `bin/qmx snapshot:diff "$before" "$after" --format=json`
with fixed IDs from the same canonical project root and private cache, the
same QMX and parser builds, PHP, PCRE and `short_open_tag`. Unknown IDs and
incompatible builds exit 3. Across worktrees, export independently with the
same tool. Check coverage, scope, configuration, policy and truncation before
attributing a difference to code.

For PR feedback on demand, use the actual base and inspect `coverage` and
`movementComparison`:

```bash
bin/qmx check src --report=git:origin/main..HEAD --baseline=qmx-baseline.json --fail-on=warning --format=json
```

Git filters publication after full analysis and baseline comparison. A change
to a target alone can hide a finding in an unchanged caller. Use the full
selfcheck for the repository verdict.

**Why is the check green?** For a measured subject, use its report key:

```bash
bin/qmx baseline:explain 'ns:Qualimetrix\Analysis\Policy\Architecture\Layer' src --baseline=qmx-baseline.json
```

Check the current value against the threshold and accepted level. For hidden
findings inspect `bin/qmx check src --baseline=qmx-baseline.json --format=suppressed`
and `notRun`. For a proposed edge, run `bin/qmx architecture:test-policy policy.yaml`
with a temporary file containing expectations such as:

```yaml
- edge: 'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy -> Qualimetrix\Core\Symbol\SymbolPath'
  expect: allowed
- edge: 'Qualimetrix\Core\Symbol\SymbolPath -> Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy'
  expect: {default: architecture.layer-violation, api: architecture.internal-access}
- edge: 'Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy -> Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory'
  expect: {default: architecture.layer-violation}
```

Name the rejecting view and rule. Invert one expectation to verify the probe
fails. Check all objections: `default` controls the direction and `api` the
ordinary reader's access to the target. For a DI reader, check `wiring` and
any local restrictions as well. A failure in a different view can hide a gap.

Before granting access in `qmx.architecture.yaml`:

- For a new peer, declare a `default` layer and the permitted directions.
  Share its patterns with `api` unless it is the DI owner. Keep `exposes: []`
  on private modules; omitting it opens the layer. Check `membership` on
  deeper splits and `namespaces` in `qmx.yaml` on new namespace depths.
- To expose one type use `class(FQN)`. A bare name includes descendants.
  Use a single `*` segment only when future direct members should be public.
  Test an allowed public reference and a private one on the same direction.
- For container access list the service in `wiring`. Check an ordinary reader,
  a listed DI target and an unlisted one. Inspect string registrations, aliases
  and service lifetimes separately.
- For internal zones, test a reverse edge and an omitted class. Keep
  `outside` from absorbing the protected roots. When adding a development
  namespace, add it to `dev-imports` and verify a production reference fails.

Run the complete `src/` scope. Compare the ratchet with
`bin/qmx check src --only-rule='architecture.*' --fail-on=warning --no-suppression-annotations`
and inspect configuration exclusions. An observation can still be absent
because a file was skipped or a dependency is outside the graph.

## Interpreting results

- **Invariant test failure** (e.g., parent.sum ≠ Σ children): **Bug** — fix immediately, add regression test
  - Not an instance: for `size.loc`/`size.lloc`/`size.cloc` the project level counts whole files and the
    namespace level counts lines inside the `namespace` statement, so project `size.loc.sum` ≠ Σ namespaces
    is two quantities, not a broken invariant. Within the namespace tree it holds: a namespace's
    `size.loc.sum` = its own `size.loc` + its children's `size.loc.sum`.
- **Golden file test failure after intentional algorithm change**: Update expected values in `tests/Analysis/Evidence/Measurement/Integration/Aggregation/GoldenFileAggregationTest.php` after verifying new values are correct
- **Coupling findings** (high CBO, circular dependencies): **Architecture issue** — evaluate refactoring vs. threshold adjustment
- **Complexity findings** (CCN > threshold): **Code quality signal** — normal for complex algorithms, investigate only if unexpected
- **Health score regression** vs `composer benchmark:check`: May indicate **formula bug** if changes touched computed metrics

## Finding management

We analyze `src/` with `qmx.yaml` and the versioned root
`qmx-baseline.json`. The ratchet snapshot is for residual, currently accepted warnings only;
error entries still in it are [open debt](../DECISIONS.md#self-analysis).
Class and method model limitations use finite `@qmx-threshold` ceilings;
intentional contract popularity uses exact signal exceptions, never ratchet entries.
`composer selfcheck` runs `bin/qmx check src/ --baseline=qmx-baseline.json --fail-on=warning --memory-limit=512M`.
Run `composer check` for test discovery, packaging and documentation controls.

Resolve each new finding in this order:

1. Refactor a real quality problem, including high outgoing CBO, complexity,
   poor cohesion, duplication or excessive size. Shared code in two rules or
   commands deserves a shared subject-owned helper.
2. Use an exact exception for intentional inbound contract popularity or a
   structurally inapplicable metric. Every currently hidden finding must fit
   the stated reason, and a category selector must also fit every member it
   would enroll by construction. An exception that hides no finding is inert.
3. Where the metric mis-models a specific design but still measures a quality
   signal, keep a finite ceiling: `@qmx-threshold` for a class or method, or a
   precise warning-only ratchet entry for a namespace or project finding.
   Error-level quality findings require refactoring. Accepted quality debt needs
   a named owner and a measurable closure condition.
4. If an intended change increases an accepted magnitude, recalibrate only its
   specific ratchet entry with a reviewed reason.

Keep the `duplication.clone` exception limited to the exact Options paths
in `qmx.yaml` with declaration and metadata clones only. Refactor executable
clones; never suppress the entire Options category.

A quality signal must remain bounded. Never move it into an indefinite
`suppress_paths`, `suppress_namespaces`, or `suppress_namespace_channels`
exception. Before adding any suppression, evaluate a refactor and record why
the exception is warranted. Inline tags need a reason. Prefer a category
selector only when its reason holds for the entire category and it currently
suppresses at least one finding; otherwise use an exact selector or a finite
ceiling. A selector whose activity changes only because unrelated subjects
change needs a different model or a precise ceiling.

`composer suppression-snapshot:check` refuses every `neverMatched` suppressor
in the current self-analysis and checks the suppression composition snapshot.
An inert suppression or directive is removed in the same change that makes it
inert; judge any returned finding afresh by the order above. Run
`bin/qmx directives` for inline-directive usage. Never regenerate the full
baseline as a routine response to self-analysis drift; review a targeted
snapshot diff when an accepted residual magnitude intentionally changes.
Never use suppress-mode or legacy baselines for dogfooding.
