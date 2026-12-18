# Stage 06 — Debt identity and drift events

## Purpose

Three ways new debt hides today:
1. **A new edge inside an accepted class cycle is invisible.** A cycle's identity is its
   member list, so a new edge between existing members changes nothing.
2. **Moving a class to another group leaves no trace.** In the incident behind this
   campaign, a class was put in the neighbouring subject so its edges became allowed.
   The baseline sees a stale key plus a new one, or nothing at all.
3. **A breached count ceiling promotes every site of the group to error.** Nothing says
   which site is new in this change.

## Principle: one debt per question

One physical edge can answer two different questions:
- whether it crosses a declared boundary (layer violation, internal access, group
  cycle — Architecture);
- whether it holds a class cycle together (CircularDependency).

These are different debts with different fixes, so each question reports the edge once.
Within one question an edge is never reported twice. Stage 05 applies this between
violations and group cycles; this stage applies it between components and their edges.

## 06a — Edges inside class cycles

Decisions:
1. **A second channel, `architecture.cycle-edge`.**
   - `architecture.circular-dependency` publishes it: one finding per class dependency
     (source, target, kind) internal to a reported component, counting only edges that
     `ignore-relations` admits.
   - Identity: (source declaration, target, kind); the count is its sites.
   - A new edge inside a known component is a new finding with its site.
2. **The component finding becomes the summary.**
   - It keeps its identity (member list) and magnitude (size).
   - Its text names the number of internal edges and points to the edge findings.
   - The component answers which classes are entangled; the edges answer what holds
     them together. Each question is reported once.
3. **The rule option `report-edges`** (default `true`) turns the edge channel off.
4. **Severity** follows the component: error for a direct pair when `direct-as-error`,
   otherwise a warning.
5. **This is a baseline break.** On upgrade, every edge inside an already-accepted
   cycle is a new finding. CHANGELOG `Breaking`. Migration: regenerate the baseline and
   review the diff.
6. **One edge can make a long chain cyclic.** When one new edge turns a long acyclic
   class chain into a component, all its internal edges become new findings at once.
   This is accepted, as in stage 05 decision 6: every one of them now holds the cycle
   together. In Git scope, 06c marks the edge actually added as `[new]`, and text output
   groups edges under their component.

Runtime: O(edges inside components). Measure the finding counts on the corpus. If one
application yields more than a few thousand edge findings, reconsider the default
before release.

Contracts: channel `architecture.cycle-edge` (declaration subject, occurrence shape) at
every registration address in the overview: the `CircularDependencyConfigurator` line,
the manifest, channel fixtures, freeze guards. No baseline format change.

Cases:
- **C6e flips:** a new internal edge gives 1 new finding.
- **C6f:** the merge keeps old edges accepted, and the joining edges are new findings,
  so the cause of the merge is visible.

## 06b — Membership change events in Git scope

Decisions:
1. **Scope: every declaration in a changed file.**
   - In `--report=git:<range>` and `git:staged`, the run parses the **base** version of
     every changed PHP file. It pairs base and head declarations by FQN, or by Git
     rename pairing (`-M`) when the FQN changed with the file.
   - For each pair, it resolves membership in every view, under the current config,
     for both versions: base membership from base declaration facts (FQN, attributes,
     member attributes, `implements`, `extends`).
   - A class whose group changed gives `architecture.membership-change` on the head
     declaration, for example: `Moved App\Billing\X from layer "billing" to layer
     "orders" in view "subjects"`.
   - **Indirect changes.** A class in an unchanged file can change group because
     something it depends on changed in the range:
     - a supertype (`implements`, `extends`, transitively);
     - an attribute class it carries.

     The run includes every declaration whose supertype or attribute declaration lies
     in a changed file. It finds them through the declaration evidence. Those
     declarations are judged too.
   - **Approximation.** Supertypes declared outside the analysed tree (vendor) are taken
     from the currently installed version. This is documented as a limit.
2. **New declarations.**
   - A declaration with no base counterpart cannot be judged as a move.
   - Optional channel `architecture.new-declaration` (info, disabled by default) lists,
     in Git scope, each new class with its group in every view. It is meant for
     reviewing agent-written changes, where the reviewer confirms ownership.
   - It is the only automatic signal for control case C7b. C7b is otherwise caught
     only if the new class's edges violate `allow` or `exposes`, or create a group
     cycle (stage 05). The docs say so.
3. **Both channels are events about a change, not states of the code.**
   - They are reported only in Git scope and cannot be baselined.
   - `membership-change` is a warning: an agent cannot move a class across a declared
     boundary silently. The guide recipe says when a move is the right fix.
4. **Ownership.**
   - Architecture owns the judgement.
   - Architecture declares the consumer-owned port `BaseDeclarationSourceInterface`:
     base declaration facts for a set of changed paths.
   - `src/Infrastructure/Git/` implements it, reusing `GitClient`,
     `ChangeListing/NameStatusListing` (check whether it already parses `R` rename
     records) and the existing declaration extraction. There is no second parser path.
5. **Runtime.** Zero outside Git scope. In Git scope: one `git diff -M --name-status`
   plus one parse per changed file at base.

Cases:
- **C7a flips:** the move is reported.
- **C6c:** a rename across groups reports the move, besides the stale/new pair.
- **Group change by attribute:** a class gains an attribute that moves it to another
  group without a rename. Reported.
- **No event:**
  - a rename inside one group;
  - a new class (unless `new-declaration` is enabled: C7b).
- **Limit:** a file split into two, where Git pairs only one of them, is documented.

## 06c — New sites in a breached group

Decisions:
1. **Marking.**
   - In Git scope, a finding whose site line lies in a changed hunk of the range is
     marked `new in this change`: text ` [new]`, JSON `"changed": true`.
   - The hunks come from one `git diff -U0` over the selected files.
   - Reporting owns the marking (`src/Reporting/FindingProjection/`). Infrastructure
     Git supplies the hunks through a port that Reporting declares.
2. **Outside Git scope nothing changes.** The count ceiling cannot tell which site is
   new without positions, and positions stay out of identity on purpose.

Cases:
- **C6b in Git scope:** the second site is `[new]`; the first is not.
- **Limit:** a line moved without a semantic change is still marked; documented.

## Test plan

- **06a:** unit extraction of the edges inside components; integration on C6e and C6f;
  gate with the new channel declared.
- **06b:** Git tests on temporary repositories (maintenance disabled):
  - a rename across groups;
  - a rename inside a group;
  - a group change by attribute;
  - an FQN change with a rename;
  - a new class with the optional channel on and off;
  - staged mode.
- **06c:** hunk parsing; line marking; integration on C6b.
- **Corpus:** edge-finding counts (06a); Git-scope run time on a real merge range of
  each application (06b, 06c).

## Definition of done

- 06a–06c land, with every registration address.
- **Docs:**
  - rule page sections;
  - the baseline page: what is and is not baselinable;
  - the guide recipe "moving a class between groups".
- **ADR** "Cycle edges and membership events". It records:
  - the one-debt-per-question principle;
  - why moves are events and not baseline state;
  - why positions stay out of identity.
- **CHANGELOG:** `Breaking` for 06a; `Changed` for 06b and 06c.
- `composer check` and the gate are green.

## Packages

| Package                                   | Files                                                                                                                                                                                                     | Depends on                        |
| ----------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------- |
| 06-A cycle edges                          | `src/Analysis/Evidence/CircularDependency/**`, `CircularDependencyConfigurator`, registration addresses, tests                                                                                            | 05                                |
| 06-B base declarations and move judgement | `src/Analysis/Policy/Architecture/Movement/**` (port and judgement), `src/Infrastructure/Git/BaseDeclaration*` adapter, `ArchitectureChannels`, `ArchitectureConfigurator`, registration addresses, tests | 06-A (shared governance fixtures) |
| 06-C changed-site marking                 | `src/Reporting/FindingProjection/**`, JSON and text formatters' field, `src/Infrastructure/Git/ChangedHunk*` reader, tests                                                                                | — (no shared files with 06-A/B)   |
| 06-D docs, ADR, CHANGELOG, control cases  | `website/docs/**`, `docs/adr/**`, stage 01 expectations                                                                                                                                                   | 06-A..C                           |

06-A and 06-B both edit the governance channel fixtures and freeze guards, so they run
in sequence. 06-C runs in parallel with both. If 06-B and 06-C need a shared Git
helper, 06-C creates it first and owns it.
