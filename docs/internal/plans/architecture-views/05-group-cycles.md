# Stage 05 — Group cycles and acyclicity

## Purpose

A cycle between declared groups can exist while no single edge is forbidden. This happens
in two ways:
- through glob or captured allows: `'domain-*': ['contract-*']` in both directions;
- through mutual exact allows in a view the owner still wants acyclic.

Measured on a private application, two contexts depend on each other through their
public contracts (49 and 2 class pairs), and nothing reports it. When a cycle does
contain a forbidden edge, the violation names one edge but never the cycle that edge
closes.

## Decisions

1. **Group cycles are judged only on views with `acyclic: true`.**
   - A view with `acyclic: false` has declared mutual dependencies legal; there, group
     cycles are a query (stage 07).
   - Undeclared groupings are never judged.
2. **The allowed group graph is what acyclicity judges, for every selector form.**
   - The allowed group graph has an edge between two concrete layers when at least one
     class dependency between them is permitted by `allow`, including relation
     filters. Exact, glob and captured selectors count alike.
   - This closes the inconsistency where only the exact subset was checked: load-time
     refusal (stage 04) remains for the exact subset only.
3. **One debt, one finding; the unit is the physical edge.**
   - A strongly connected component of the allowed group graph is a contradiction:
     every **allowed** class dependency on an ordered group pair inside the component
     becomes an `architecture.group-cycle` finding.
   - Identity: (view, source declaration, target, kind). The count is its sites.
   - Forbidden edges are not reported again: they are layer violations already
     (decision 4).
   - Effects:
     - a new class pair in an already-accepted direction is a new finding (control
       case C1b at group level);
     - C6a holds at group level;
     - nothing is keyed on a count per group pair.
4. **Layer violations say which cycle they close.**
   - When a violating edge's group pair lies in a component of the **observed** group
     graph (all edges), its recommendation names the component and the reverse path
     actually present: groups, class-pair counts per direction, and one witness pair
     with its site.
   - This is a fact, computed per finding. It replaces the earlier idea of saying
     "the reverse direction is allowed", which could be false.
   - Identity unchanged.
5. **No culprit selection.**
   - Both directions' allowed edges are reported, each with the component's member
     list and its direction's class-pair count in the text.
   - The text tells the owner the choice: forbid one direction (change `allow`), move
     the dependency behind a port owned by the consumer, or set `acyclic: false` and
     accept mutual ports.
6. **A newly formed component is a deliberate avalanche, made readable.**
   - When one new edge creates a component out of previously acyclic groups, every
     allowed edge in it becomes a new finding at once. This is accepted: the
     contradiction is real for all of them.
   - Mitigations:
     - findings of one component are grouped together in text output;
     - in Git scope, stage 06c marks the edge actually added in the change as
       `[new]`;
     - the CHANGELOG and the rule page explain the shape.
   - Measured premise: on the corpus, components at namespace depth 4 hold at most a
     few tens of minority class pairs. Re-measure on declared views before release; if
     one component yields more than a few hundred findings, re-plan.
7. **The cycle algorithm is shared, in Core.**
   - Strongly connected components plus a shortest cycle through a node, over opaque
     string ids, move to `src/Core/Graph/`. This is a neutral primitive with no natural
     subject owner.
   - Consumers: `CircularDependency` (classes), `Architecture` (groups) and stage 07
     queries. `AGENTS.md` notes that many imports do not make a type neutral. Here the
     semantics are neutral: the algorithm is identical for any node identity.
   - Keep the explicit-stack implementation: deep chains overflowed Xdebug before.
   - Rejected alternative: placing it in `DependencyModel` traversal. Group graphs are
     not dependency graphs, so `Architecture` would depend on a model it does not use.

## Contracts

- `Core\Graph\StronglyConnectedComponents::of(iterable $nodes, callable $successors): list<list<string>>`:
  members sorted; components sorted by first member.
- `Core\Graph\ShortestCycle::through(string $node, callable $successors): list<string>`.
- `architecture.group-cycle`:
  - declaration subject, occurrence shape;
  - default severity warning;
  - goes through every registration address in the overview, including
    `ArchitectureChannels::PRODUCERS`;
  - the configurator's exact `registerClasses` line for the new `GroupCycle/` folder.
- The layer-violation recommendation gains the cycle clause.

## Cases

- C1a with `acyclic: true` (exact DAG): one violation. Its recommendation names
  `billing ⇄ orders` and the reverse pair `Orders\Checkout → Billing\Amount` with its
  site. No group-cycle finding: the cycle contains a forbidden edge.
- C1f, glob allows with cross-instance: group-cycle findings for every allowed edge in
  both directions, grouped by component.
- C1c, triangle allowed by globs: findings on the three ordered pairs' edges; one
  component in the text.
- C1d, two cycles sharing a vertex: one component; findings on all its allowed edges.
- C5b:
  - `acyclic: true` with glob allows: group-cycle findings;
  - `acyclic: false`: none.
- C6d: a new edge closing a cycle over many old allowed edges.
  - Exact DAG: one violation with the cycle clause.
  - Glob allows: all edges become group-cycle findings (decision 6). Once stage 06c
    lands, only the new edge is marked `[new]` in Git scope. This stage asserts the
    findings; 06-D adds the marking assertion.
- C6g (new case, added by 05-D): an allowed group cycle with an accepted baseline.
  One class edge disappears and another appears in the same direction: 1 stale, 1 new.
  The count per group pair stays equal and does not hide the swap.
- C1e, a cycle through an unassigned class, is not a group cycle: the class has no
  group. The answers are `coverage: error` in that view, or stage 08's `forbid_reach`.
  The guide recipe says so.

## Test plan

- Unit:
  - Core SCC and shortest cycle, including a 10 000-node chain for stack depth;
  - construction of the allowed and observed group graphs;
  - identity of group-cycle findings.
- `CircularDependency` re-pointed to the Core primitive with no output change:
  existing tests green, and the gate shows no difference.
- Integration: the cases above; workers agreement.
- Corpus, per view:
  - components, their findings, and the time added to an architecture-only run.

## Definition of done

- Decisions 1–7; the new channel at every registration address.
- The guide recipe for subject cycles is rewritten.
- ADR "Group cycles judged on declared views". It records:
  - allowed vs observed graph;
  - edge-level identity;
  - the accepted avalanche on newly formed components;
  - no culprit selection;
  - the Core placement.
- CHANGELOG `Changed`: new channel, violation recommendation clause.
- `composer check` and the gate are green.

## Packages

| Package                                  | Files                                                                                                                                         | Depends on          |
| ---------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | ------------------- |
| 05-A Core primitive                      | `src/Core/Graph/**`, Core README, tests; re-point `src/Analysis/Evidence/CircularDependency/CircularDependencyDetector.php`; manifest entries | 01 (any time after) |
| 05-B group cycle evidence and channel    | `src/Analysis/Policy/Architecture/GroupCycle/**`, `ArchitectureChannels`, `ArchitectureConfigurator`, every registration address, tests       | 04, 05-A            |
| 05-C violation cycle clause              | `src/Analysis/Policy/Architecture/LayerViolation/**` recommendation, tests                                                                    | 05-B                |
| 05-D docs, ADR, CHANGELOG, control cases | `website/docs/**`, `docs/adr/**`, stage 01 expectations                                                                                       | 05-B, 05-C          |
