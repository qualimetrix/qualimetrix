# Architecture views, group cycles and snapshots — campaign overview

Status: planned 2026-12-18 on `main` 3709a82, plan-reviewed once (two independent reviewers,
findings applied). Nothing implemented yet. Stages run in later sessions. Each stage file
is self-contained; this overview holds only what is shared by stages.

## Goal

Make Qualimetrix the best static architecture analyser for PHP, with a codebase written
mostly by AI agents as the reference user. Such a codebase reproduces its existing
layout, including bad layout, and green per-class checks do not show whether subjects
can change independently.

The measured failure that started this campaign:
1. An agent placed a class in a neighbouring subject to stay under a namespace coupling
   threshold.
2. A cycle between two subjects then went unnoticed, because the class graph was
   acyclic and only the subject graph was cyclic.

The tool must explain a forbidden link with a concrete chain of classes and stop it from
coming back, without rewarding moves made for the numbers.

## Product direction (owner decisions, 2026-12-18)

- **Compatibility.** Qualimetrix is in beta. Configuration, baseline keys and format,
  JSON reports and the CLI may break freely; consumers re-adopt after a break. No
  converters, no aliases. The `AGENTS.md` history rule still holds: every break gets a
  `Breaking` CHANGELOG entry naming old and new surface, plus an ADR for non-obvious
  rationale.
- **Cost.** Development cost (agent tokens, calendar time) is not a constraint. Runtime
  cost is: every stage states its runtime cost class and measures it on the corpus.
- **Declined requests.** When a request is declined, find out why it was made: missing
  expressiveness, missing or unclear docs, or CLI help and hints that hide an existing
  capability. Stage 02 exists for this reason.
- **Design forks.** Forks inside a stage are decided by the executor on the
  architecture principles of `AGENTS.md` and reported. Irreversible steps outside a
  stage are asked.

## Measured premises (2026-12-18, a private corpus application)

| Premise                                                         | Measurement                                                                                      |
| --------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| `graph:export` cost                                             | 1.55 s, ~100 MB RSS                                                                              |
| `check --only-rule=architecture.layer-violation`, `--workers=0` | 13.2 s, 238 MB RSS; out of memory at the default `memory_limit=128M`                             |
| Same, default workers                                           | 4.9 s wall, 17 s CPU, 347 MB RSS                                                                 |
| Freshness probe                                                 | `stat` of every PHP file 26 ms; SHA-256 of every file 260 ms                                     |
| Group cycles at namespace depth 4                               | 4 strongly connected groups; minority directions total 14 class pairs                            |
| Group cycles at namespace depth 2                               | 1 group; minority directions total 18 class pairs                                                |
| Mutual cross-context use through public contracts               | 49 and 2 class pairs, allowed silently by glob allows                                            |
| `llms-full.txt`                                                 | omits the base architecture configuration example and the whole architecture investigation guide |

Each stage re-measures its own premise on the corpus before its packages start.

## Architectural decisions shared by all stages

1. **Views are the centre of the architecture model.**
   - A view is a named partition of the classes: today's `layers` + `allow` block with
     a name.
   - Several views are checked in one run.
   - The single-view form keeps today's spelling and is the view named `default`.
   - Stage 04.
2. **Findings are judged only on declared views.**
   - A grouping by namespace depth is a query (stage 07), never a rule. A threshold on
     an automatic grouping rewards moving classes for the numbers.
   - The existing namespace-level coupling thresholds are exactly such a threshold.
     Stage 04 decides their fate when views exist.
3. **The machine never chooses an owner by edge counts.**
   - Direction comes from `allow`.
   - Where a view requires acyclicity and the allowed group graph still has a cycle,
     the tool reports the cycle's physical edges in both directions, with witnesses.
     It does not pick the side to blame.
   - Stage 05.
4. **Access, surface and acyclicity are separate claims.**
   - `allow` says who may depend on whom.
   - `exposes` says which classes of a group are its public surface.
   - `acyclic: true` says the allowed group graph must be acyclic.
   - Stages 04–05.
5. **Debt identity stays per physical dependency: (view, source declaration, target,
   kind).**
   - This holds for every edge-level channel: layer violations, internal access, group
     cycle edges, class cycle edges.
   - A count per group pair is never an identity: it lets one edge silently replace
     another.
   - One debt gets one finding: where two channels would report the same edge, one
     channel owns it and the other references it in its text (stages 05, 06).
6. **The snapshot is persisted run evidence, not a second pipeline.**
   - It is immutable once written.
   - Each owner serialises its own part.
   - "Current" is resolved by freshness on every query; a refresh writes a new snapshot
     rather than mutating an old one.
   - Stage 07.
7. **Every feature is accepted against the control cases of stage 01**, plus a manual
   run on the private application corpus.

## Stage map and order

| #   | Stage                                                                      | Starts after            | Runtime cost class                                                    |
| --- | -------------------------------------------------------------------------- | ----------------------- | --------------------------------------------------------------------- |
| 01  | [Acceptance corpus and refuting experiment](01-acceptance-corpus.md)       | —                       | test-only                                                             |
| 02  | [Discoverability and explanations](02-discoverability-and-explanations.md) | —                       | none                                                                  |
| 03  | [Architecture-only run](03-architecture-only-run.md)                       | —                       | lowers cost                                                           |
| 04  | [Views](04-views.md)                                                       | 01                      | O(classes × criteria) per view + O(E × views)                         |
| 05  | [Group cycles and acyclicity](05-group-cycles.md)                          | 04                      | O(groups + group edges) per view, O(E) per cyclic view                |
| 06  | [Debt identity and drift events](06-debt-identity-and-drift.md)            | 05                      | O(edges inside components); Git scope: parse of changed files at base |
| 07  | [Snapshot and query CLI](07-snapshot-and-queries.md)                       | 06                      | write O(E) per full-scope run; query O(stat) + query cost             |
| 08  | [Reachability and entry points](08-reachability-and-entry-points.md)       | 07                      | one multi-source BFS per rule                                         |
| 09  | [Docblock dependencies](09-docblock-dependencies.md)                       | gate and build after 04 | measured at the gate                                                  |

Parallelism:
- **Parallel.** 01, 02 and 03 run in parallel. Their code and test files are disjoint,
  but three shared files serialise their merges:
  - CHANGELOG (02, 03);
  - the stage 01 expectation files (02-E edits C6b after 01-A lands);
  - the modular manifest (03; 05-A).

  Land each stage's merge in turn and rebase the next one.
- **09.** 09's measurement gate needs declared views, so it runs after 04.
- **Sequential.** Stages 04 → 05 → 06 → 07 → 08 run in order. Each adds channels and
  therefore edits the same shared registration files: see "Registration addresses".
  Inside a stage, packages may run in parallel as the stage file says.
- **Exception.** Package 05-A (the Core graph primitive) may start any time after 01.
  It shares only the manifest, so merge it on its own.

## Registration addresses for a new channel or class

The enumerations listed part of this; plan review found the rest. Every package that
adds a producer, channel or production class names these in its file set. They turn
red one at a time, so plan one run per address.

- `ArchitectureChannels::PRODUCERS`: gates policy preparation in
  `RuleProducerPreparation`. A missing entry reaches an unprepared policy; this
  happened before.
- `ArchitectureChannels::PROJECT_SCOPED_CHANNELS` for project-level channels, and
  `DeclaredChannelFileScope`.
- The exact per-folder `registerClasses` line in the owning configurator
  (`ArchitectureConfigurator`, `CircularDependencyConfigurator`, ...). There are no
  wildcards over sibling folders.
- `docs/internal/modular-architecture-manifest.json` (per declaration), its generated
  artifacts, and `governance/ModularOwnership/ArchitectureInternalTopologyTest`.
- Channel declarations on the rule, the governance channel fixtures (`declared.txt`,
  `observed-levels.tsv`), the emission, level and judged-metric drift tests, and
  `JudgedMetricDeclarationGuard` for magnitude channels.
- The frozen occurrence kind (`OccurrenceKindFreezeGuardTest`,
  `OccurrenceLeafFreezeGuardTest`).
- Channel presentation (SARIF descriptors derive from it) and the remediation time
  constant.
- Docs: rule page EN+RU, `rules/index` and its llms-only catalog, default thresholds,
  remediation time reference, `qmx.schema.json` when the grammar changes.

## Acceptance corpus outside the repository

Private applications are never named, sized or described in tracked files. Their ids and
paths live only in the existing git-ignored `benchmarks/local-projects.json`; the
`.example` file is committed. Corpus runs copy each application with `git archive` into a
temporary directory and never write to the application repository. Results, sizes and
timings go into the stage review material, never into tracked files.

## Declined, with the reason each was asked for

| Request                                            | Decision   | Why it was asked → what we do instead                                                   |
| -------------------------------------------------- | ---------- | --------------------------------------------------------------------------------------- |
| Baseline converter from old format versions        | Declined   | Beta policy. Re-adoption is cheaper than a converter                                    |
| Automatic owner/direction from edge counts         | Declined   | Owners are a human decision; stage 05 reports both directions with witnesses            |
| Full runtime reachability (DI, reflection, events) | Declined   | Static reachability only, labelled as such; stage 08 takes entry points from attributes |
| Findings on namespace-depth groupings              | Declined   | They reward moves for the numbers; available as a query (stage 07)                      |
| "Subject cycles" as a separate rule without views  | Superseded | The need was invisible (docs, `llms-full.txt`), not missing; stage 02 + stage 05        |

## Later (not planned in detail; keep visible)

- `snapshot:what-if`: a virtual move of a class or removal of an edge, re-judged
  without code changes.
- DSM output per view (`--format=dsm`) and group-level Ce/Ca/instability per view.
- An explicit `forbid` list on top of the `allow` whitelist, and severity per allow
  entry.
- **Public surface leakage.** A class inside `exposes` whose public signature names a
  non-exposed class of its own group. This needs member visibility on dependency
  records, which the graph does not carry today. Revisit after stage 04.
- **Named consumers of a contract.** `exposes` restricted to a list of consumer
  groups. Revisit after stage 04, with corpus demand.
- Member-level (method) consumption graph (stage 08 limit).

## Enumerations

These were taken on `main` 3709a82 by reading source. Each stage re-takes the relevant
one before its packages start, compares, and stops on an undeclared difference. Plan
review found addresses missing from the pipeline table (see "Registration addresses"):
re-take with that list as a checklist.

- [enumeration-architecture-policy.md](enumeration-architecture-policy.md)
- [enumeration-pipeline-graph-cache.md](enumeration-pipeline-graph-cache.md)
- [enumeration-cli-docs-surface.md](enumeration-cli-docs-surface.md)

## Cross-cutting definition of done

Every stage closes with:
- `composer check` green, with timings reported;
- CHANGELOG entry, `Breaking` where any existing finding, key or surface changes;
- EN and RU website pages;
- README of every touched `src/` directory;
- an ADR for non-obvious decisions;
- the stage's control cases flipped as planned;
- a corpus run summary in the review material;
- plan review before packages and code review after.

When the campaign ends this directory is deleted, as completed plans are. ADRs keep the
decisions.
