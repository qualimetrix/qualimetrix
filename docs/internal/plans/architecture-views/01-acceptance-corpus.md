# Stage 01 — Acceptance corpus and refuting experiment

## Purpose

Turn the owner's six control examples, and the incident that started the campaign, into
executable fixtures. Each fixture pins **today's** outcome, including today's gaps, as an
explicit expectation. Later stages change an expectation in the same change that
implements the behaviour; that edit is the stage's acceptance evidence. There are no
skipped or "pending" tests: a gap is asserted as the current outcome ("0 findings"), so
closing it forces a visible edit.

The stage also runs the refuting experiment agreed in the reviews, before stage 04
commits to the views design.

## Naming rule

Every name in fixtures, tests and this plan is synthetic: `App\Billing`, `App\Orders`,
`App\Shipping`, `App\Commerce`, `ListProductsController`, `FilterExpressionReader`. No
class, namespace segment or route from any private application may appear. Before
committing, grep the stage's files for every identifier taken from private material
used in the discussion (the reviewer keeps that list outside the repository). The
private-term scanner does not cover such identifiers.

## Placement

- **Fixtures.** `tests/Analysis/Policy/Architecture/Fixtures/ControlCases/<Case>/`, one
  PHP tree plus one `qmx.yaml` per variant. Cycle-only cases (C6e, C6f) live under
  `tests/Analysis/Evidence/CircularDependency/Fixtures/ControlCases/`, because that
  capability owns class cycles.
- **Tests.** `Integration/ControlCases/` under the same two capabilities.
- **Git-scope cases** (C6c, C7a, C7b) build temporary repositories. They follow the
  existing Git-test convention: `QMX_TEST_PROCESS_ROOT`, with Git maintenance disabled
  in the environment.
- **Ignore files.** New fixture directories may need the `.gitignore` fixture negation
  and the `phpstan.neon` `excludePaths` entry. Check with `git check-ignore` on a new
  file before committing.

## Cases

| Id  | Variant                                                                                                                            | Today's asserted outcome                                                                                                |
| --- | ---------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| C1a | `Billing\TariffPolicy → Orders\SurchargeRule`, `Orders\Checkout → Billing\Amount`; layers `billing`, `orders`; `orders: [billing]` | 1 layer violation on the first edge; class cycle rule 0                                                                 |
| C1b | C1a + an independent pair `Billing\Discounts → Orders\Channel` in the same forbidden direction, baseline from C1a                  | the new pair is new; the old one is accepted                                                                            |
| C1c | triangle of three subjects, no mutual pairs; exact allow DAG                                                                       | violations only on the edge against the DAG                                                                             |
| C1d | two subject cycles sharing a vertex                                                                                                | a violation on each back edge; nothing names the cycles                                                                 |
| C1e | subject cycle through a class outside every layer (`coverage-gap: ignore`)                                                         | 0 findings, exit 0 (gap)                                                                                                |
| C1f | subject cycle via glob allows `'subject-*': ['subject-*']`, `allow_cross_instance: true`                                           | 0 findings (gap)                                                                                                        |
| C2a | one class is context `Commerce`, role `Domain`, subject `Billing`; rules "Domain ↛ Api" and "Billing ↛ Orders"                     | expressible only as a cross product of layers; that config is pinned with its findings                                  |
| C2b | same rules as two configs, one shared baseline                                                                                     | the baseline from config A accepts the violation under config B (gap)                                                   |
| C3a | `Orders\Returns` + `Orders\Refunds` as one layer, `Orders\Codes` separate, `Orders\Lines` with the parent                          | assignments as declared; a class directly in `Orders` belongs to the parent                                             |
| C3b | pattern `App\*\Domain` without `\**`                                                                                               | never matches; diagnostic pinned                                                                                        |
| C3c | 0 matches, 2 matches, external target, empty `pending:` layer, isolated enum                                                       | pinned: unassigned/coverage, potential-shadow, none for external under `ignore`, none for pending, no edge for the enum |
| C4a | `ListProductsController` and `ListFiltersController` share `FilterExpressionReader`; `FilterToken` is used only by the reader      | no consumer view exists; graph edges pinned                                                                             |
| C4b | two DTOs used by one method of a controller with three `#[Route]` methods                                                          | same as C4a                                                                                                             |
| C4c | an unused class, and a class referenced only from a test                                                                           | same as C4a                                                                                                             |
| C5a | `Orders` uses `Billing\Contract\AmountQuery` and `Billing\Internal\Calculator`                                                     | with layers `contract-{ctx}` before `{ctx}`: internal access is a violation, contract access is not                     |
| C5b | `Orders → Billing\Contract`, `Billing → Orders\Contract` (mutual ports)                                                            | 0 findings (gap)                                                                                                        |
| C5c | relation kinds: implements, extends, attribute, attribute argument, property type, return type                                     | each kind's relation token is pinned in the finding text                                                                |
| C6a | old debt A→B, C→D; new state C→D, E→F; one baseline                                                                                | E→F new, A→B stale                                                                                                      |
| C6b | a second site of an accepted edge                                                                                                  | the group breaches and becomes an error; the text has no line (gap)                                                     |
| C6c | a class renamed across groups (Git scope)                                                                                          | stale + new; no move event (gap)                                                                                        |
| C6d | a new edge closes a subject cycle over 50 old allowed edges                                                                        | exactly 1 new violation; old edges unchanged                                                                            |
| C6e | a new edge between two members of an accepted class cycle                                                                          | 0 new findings (gap)                                                                                                    |
| C6f | two accepted class cycles merge                                                                                                    | 1 new + 2 stale; the displayed path may skip the joining edge                                                           |
| C7a | incident, move: a class moved into the neighbouring subject so its edges become allowed                                            | 0 findings (gap)                                                                                                        |
| C7b | incident, new class: a new class created in the neighbouring subject instead of its owner                                          | 0 findings (gap; see stage 06 for what catches it)                                                                      |

## Refuting experiment (run in this stage, before stage 04)

The question: can declared layers, with closed coverage, find every subject cycle the
observed graph contains, without duplicated membership and without forbidding legal
ports?

Steps on each private application:
1. Group classes by namespace at depth 2 and depth 4.
2. Declare those groups as layers. Direct each pair by edge majority, breaking ties
   alphabetically. Then make the result a DAG: per pair majority can still form a
   cycle over three or more groups, and today an exact allow cycle is refused at load.
   So drop the lightest edge of each remaining cycle until none is left. Use
   `coverage-gap: error` or a catch-all layer inside the DAG. The experiment runs
   before stage 04, so the key is still `coverage-gap`.
3. Run the layer rule.
4. Compute the strongly connected components of the same grouping from the exported
   graph.
5. Compare the set of violating class edges with the set of minority-direction class
   edges inside those components.

Outcomes:
- **Equal sets.** The layers core holds under closed coverage; group cycles (stage 05)
  are needed only for glob/template allows.
- **Layers miss component edges** (through unassigned classes, glob allows, docblocks),
  **or report hundreds of edges outside components.** The single-partition core is
  refuted as the only centre; stage 04/05 decisions are re-checked before packages.

The edge-majority direction is used only inside this experiment, never in the product.
Results go into the stage review material.

## Private application protocol (manual, not CI)

- Targets come only from the git-ignored `benchmarks/local-projects.json`.
- A runner under `scripts/architecture-corpus/`:
  - takes a target id and a config path;
  - copies the target via `git archive` into a temporary directory;
  - runs a fixed command set: `graph:export` (then `snapshot:create` after stage 07)
    and `check --only-rule=architecture.*`;
  - records wall time, peak RSS, exit code and finding counts per channel into a
    git-ignored results directory, labelled by id.
- The runner never writes to the target and never prints target names or paths.
- Its tests live at `scripts/architecture-corpus/tests/` and are registered at every
  address of the `AGENTS.md` table for a new tool test root (the costliest part of this
  stage). A shell-only runner without tests is the alternative; if chosen, record why.

## Contracts

`ControlCaseRun` (test support, `tests/Analysis/Policy/Architecture/Support/`):
- `run(string $case, string $config, ?string $baseline = null): ControlCaseOutcome`.
- `ControlCaseOutcome` holds the exit code, findings as `(channel, view, source,
  target, kind, line)` tuples (`view` empty until stage 04), diagnostics and stale
  entries.
- It drives the console application in-process, as existing integration tests do.

## Definition of done

- Every case in the table exists and asserts the outcome in its row.
- One expected tuple is flipped on purpose, and the test goes red (recorded once in the
  review material).
- The refuting experiment has run on all private targets, and its verdict is recorded.
- The corpus runner works on all targets; timings and RSS are recorded.
- `composer check` is green. No CHANGELOG entry: this is a test-only stage.

## Packages

| Package                                        | Files                                                                             | Depends on                   |
| ---------------------------------------------- | --------------------------------------------------------------------------------- | ---------------------------- |
| 01-A support + cases C1–C3, C5, C6a/b/d        | `tests/Analysis/Policy/Architecture/{Fixtures,Integration,Support}/ControlCases*` | —                            |
| 01-B cycle cases C6e/f                         | `tests/Analysis/Evidence/CircularDependency/{Fixtures,Integration}/ControlCases*` | 01-A (uses `ControlCaseRun`) |
| 01-C Git cases C6c, C7a, C7b and C4 graph pins | `tests/Analysis/Policy/Architecture/Integration/ControlCases/Git*`, C4 fixtures   | 01-A                         |
| 01-D corpus runner                             | `scripts/architecture-corpus/**` + its tool-root registration addresses           | —                            |
| 01-E refuting experiment                       | no repository files (throwaway configs and scripts)                               | 01-D                         |

01-B and 01-C run in parallel after 01-A.
