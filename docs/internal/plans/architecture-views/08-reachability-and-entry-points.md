# Stage 08 — Reachability and entry points

## Purpose

A direct-edge policy cannot express two needs:
- **Indirect access.** "Group A must not reach group B, even through an
  intermediary." A path through an allowed class or an unassigned class escapes the
  direct check (control case C1e).
- **Consumers.** "Who consumes this shared reader: which routes, controllers or
  groups?" And: "which classes does no entry point reach?"

Both are static reachability over the dependency graph, not runtime reachability. DI
wiring, reflection, events and string class names are invisible. Every output says so.

## Decisions

1. **Transitive bans per view.**
   - Syntax: `forbid_reach: [{ name: <rule name>, from: <layer selector>, to: <layer selector>, via: any|unassigned }]`; `name` is required and unique in the view.
   - `via: any` forbids every path.
   - `via: unassigned` forbids only paths through classes outside the view. This closes
     C1e without banning legitimate layered paths.
2. **Finding unit: the route signature (exit edge, entry edge).**
   - A forbidden route leaves the `from` group through an **exit edge** and enters the
     `to` group through an **entry edge**.
   - One `architecture.forbidden-reach` finding per distinct (exit edge, entry edge)
     pair connected by a forbidden route.
   - Identity: (view, rule name, exit edge, entry edge). Each edge is written as
     (source declaration, target, kind).
   - Each rule has a required `name`, so the identity does not depend on list
     position.
   - A new route to an already-accepted entry edge has a different exit edge, so it is
     a new finding.
   - Count bound: exits × entries actually connected. One new bridge class gives its
     own exits and entries, not |from| × |to| class pairs.
   - Evidence: the shortest route for the pair, with a site per step.
   - **No double reporting.** Routes of length 1 (a direct edge from `from` to `to`)
     are not reported: direct edges are the layer policy's question. `forbid_reach`
     reports routes of length 2 or more.
   - Runtime: one multi-source BFS per rule from all exit edges, recording the first
     exit edge per reached node, then a scan of entry edges. That is O(V + E) per rule,
     plus the pairs emitted.
3. **Entry points use today's membership criteria.**
   - `architecture.entry_points` uses the same criterion grammar as layers: attributes
     such as `#[Route]` and `#[AsCommand]`, member attributes, `implements`, `suffix`,
     patterns.
   - No framework adapter is built in; a Symfony example is documented.
   - Entry points form one project set, not one set per view.
4. **Consumers and unreached classes are queries, plus one optional channel.**
   - `snapshot:graph:consumers <X> --by=entry-point|class|view:<v> [--transitive]`.
   - `snapshot:graph:unreached [--view=<v>]` is labelled "statically unreached: may
     still be used through DI, reflection or string references".
   - Optional channel `architecture.unreached-declaration`: info, disabled by default.
5. **Granularity is the class, with sites.** Method-level consumption needs
   member-level evidence. The graph has no instance-method-call kind. This is recorded
   as a limit and listed under "Later" in the overview. The query prints site lines,
   which name the method in practice.
6. **Placement.**
   - Bans and entry points: `src/Analysis/Policy/Architecture/{Reach,EntryPoint}/`.
   - Traversal: `DependencyModel`, which owns traversal.
   - Queries: stage 07's family.

## Contracts

- Grammar: `forbid_reach` inside a view; `entry_points` at the `architecture` level.
- `DependencyModel` traversal:
  - `multiSourceReach(from-set, admit-node, admit-edge): ReachTree`, with predecessor
    and entering edges;
  - `shortestPath(from-set, to-set, filter): ?Path`;
  - both bounded by an explicit node budget, which refuses with a message instead of
    truncating silently.
- Channels:
  - `architecture.forbidden-reach`: warning, declaration subject;
  - `architecture.unreached-declaration`: info, disabled by default.

  Both go through every registration address in the overview, including
  `ArchitectureChannels::PRODUCERS` and the configurator lines for the new folders.

## Cases

- C1e with `forbid_reach: [{name: no-orders-via-unassigned, from: billing, to: orders, via: unassigned}]`: one finding
  on the edge entering `orders` from the unassigned bridge, with the path.
- A layered path `A → B → C`, allowed, where `A ↛ C` directly:
  - `via: unassigned`: no finding;
  - `via: any`: a finding on the `B → C` entering edge.
- A new bridge class with one edge in from `billing` and one edge out into `orders`,
  connecting 30 `billing` classes to 40 `orders` classes: one finding, not 1 200.
- A second route to an accepted entry edge, through a new exit edge: a new finding.
- A direct forbidden edge `billing → orders`: a layer violation only, no
  forbidden-reach.
- C4a: the consumers of `FilterExpressionReader` by entry point are the two
  controllers. `FilterToken` is reached only through the reader.
- C4b: two DTOs reached from one controller class; the site lines show the method.
- C4c:
  - the unused class appears in `unreached`;
  - a class used only from tests appears too, when tests are outside the scope, and the
    label says why.
- Budget overflow: a refusal naming the budget and how to raise it.

## Test plan

- Unit: traversal and budget; grammar; entering-edge identity.
- Integration: the cases above.
- Corpus, per application:
  - unreached counts with a Symfony entry-point config;
  - a manual sample of 20 unreached classes, classified as truly unused or used
    dynamically. The measured precision goes into the docs.
- Runtime: per rule, on the largest private application.

## Definition of done

- Decisions 1–6.
- Guide recipes for C1e and C4.
- ADR "Static reachability and entry points": the limits, the entering-edge unit, the
  opt-in channel, no framework adapter.
- CHANGELOG `Changed`.
- `composer check` and the gate are green.

## Packages

| Package                                  | Files                                                                                                                          | Depends on |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------ | ---------- |
| 08-A traversal                           | `src/Analysis/Evidence/DependencyModel/**` traversal, tests                                                                    | —          |
| 08-B grammar for bans and entry points   | `src/Analysis/Policy/Architecture/Configuration/**`, schema regeneration, tests                                                | 04         |
| 08-C transitive bans                     | `src/Analysis/Policy/Architecture/Reach/**`, `ArchitectureChannels`, `ArchitectureConfigurator`, registration addresses, tests | 08-A, 08-B |
| 08-D entry points and unreached          | `src/Analysis/Policy/Architecture/EntryPoint/**`, optional channel registration (after 08-C, shared fixtures), tests           | 08-C       |
| 08-E queries                             | `src/Infrastructure/Console/Snapshot/**` consumers and unreached commands, tests                                               | 07, 08-D   |
| 08-F docs, ADR, CHANGELOG, control cases | `website/docs/**`, `docs/adr/**`, stage 01 expectations                                                                        | 08-C..E    |
