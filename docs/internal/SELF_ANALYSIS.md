# Self-analysis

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
intentional contract popularity uses exact signal exceptions, never ratchet entries. `composer selfcheck` first checks the exact manifest and generated
architecture projection, then runs the ratchet with `--fail-on=warning`. A direct
`bin/qmx check` omits repository governance.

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
