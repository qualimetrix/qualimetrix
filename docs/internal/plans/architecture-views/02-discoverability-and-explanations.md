# Stage 02 — Discoverability and explanations

## Purpose

Part of what the consumer asked for already exists but was invisible:
- `llms-full.txt` strips the base architecture configuration and the whole
  architecture guide;
- the site never says "modular monolith" or "module cycle";
- CLI hints never point at architecture;
- two finding texts mislead an agent:
  - the layer-violation recommendation suggests the very detour the owner complained
    about;
  - text output hides the exact line of a layer violation.

This stage fixes what is visible to agents, against the capabilities that exist
today. It does not wait for views. Stages 04–08 each extend the page this stage
creates.

## Decisions

1. **`llms:skip` keeps only content with no reference value for an agent.**
   The criterion is the one the hook states for whole pages: tutorial narrative only.
   Configuration grammar, limitations, the reference table and fix guidance are
   reference. Un-skip in `website/docs/rules/architecture.md` (and `.ru.md`):
   - Configuration (EN 253–333);
   - "What it measures";
   - Limitations / Future work;
   - Reference.

   In `guides/architecture-investigation.md` the blanket skip (lines 7–352) is
   replaced by section-level skips: keep commands and interpretation rules, skip
   screenshots and walk-through prose. Where a long narrative section carries one
   rule, add an `<!-- llms-only -->` summary. The mechanism already exists, used in
   `rules/index.md:245`.
2. **New page `website/docs/guides/modular-monolith-boundaries.md` (+ `.ru.md`).**
   It is organised by the questions in the six control cases. Each recipe shows the
   config, the finding it produces and a section headed "not expressible yet"
   naming the stage that will add it. Vocabulary used verbatim: modular monolith,
   module/subject boundary, module cycle, subject cycle, public contract, internal
   access. Each later stage updates its recipe in the same change as its feature.
3. **Competitor comparisons are verified before they are kept.** The five mentions
   comparing first-match layers to deptrac and ArchUnit (`architecture.md` 236, 256,
   1245, 1272; RU equivalents) are re-checked against the current deptrac and
   ArchUnit documentation. A claim that does not hold is reworded to what each tool
   actually does. Sources are cited in the review material, not on the page.
4. **Precise location for layer violations.** `LayerViolationFinding` marks its
   `Location` precise on both paths:
   - the dependency already carries a `Location`;
   - the location is built from file and line.

   A dependency location is always the exact site. Text, detail and top-issues
   renderers then print the line with no change on their side.
5. **Recommendation text names the decision, not a detour.** The
   `LayerRoutingGuidance` sentence "Consider routing through one of them" is
   removed. The new text:
   - states the allowed targets as a fact;
   - offers the three architectural remedies: move the dependency to the owner of
     the target, depend on a port owned by the source's layer, or change the declared
     direction (an owner decision).

   Never suggest passing through an intermediate class. Pinned by
   `LayerViolationRuleTest` (prefix only); extend the pin to the whole sentence.
6. **Cycle recommendation mentions ownership.** "Break by introducing an interface"
   becomes: an interface breaks the class cycle only if it is owned by the side that
   uses it. `Cycle::toStructuredData()` has no production caller; delete it with its
   tests.
7. **Hints that lead to architecture.** `HintRenderer` adds one hint:
   - when the run has no declared architecture: "declare architecture layers to check
     module boundaries", with the docs URL of the new page. Stage 04 changes "layers"
     to "views";
   - when architecture findings exist: the command that explains a class's assignment.
     That is `debug:layer-assignment` today; stage 07 renames it.

   `rules` descriptions of `architecture.layer-violation` and
   `architecture.circular-dependency` say which level each judges (declared groups vs
   classes) and point to each other.

## Contracts

No new public contract. Changed strings are product output:
- recommendation text;
- hint lines;
- rule descriptions.

Each is pinned by a test of its owner.

## Cases and boundaries

- A violation whose dependency has no line is impossible today:
  `LayerViolationFinding` throws. Keep the throw. The precise flag does not weaken it.
- Hints must not appear in machine formats (`json`, `sarif`, `checkstyle`,
  `gitlab`). Today `HintRenderer` is used only by the summary formatter; keep it so.
- The llms index governance tests (`LlmsIndexRegisteredSurfaceTest`,
  `HelpDocumentationPointerTest`) stay green. The new page joins `mkdocs.yml` nav
  and the llms index.

## Test plan

- Unit:
  - `LayerViolationFinding` yields a precise location on both paths;
  - text formatter prints `file:line` for a layer violation;
  - full recommendation sentence pinned;
  - hint present/absent by run shape, and absent from machine formats.
- Docs:
  - `composer docs:check`;
  - a one-off check that `llms-full.txt` now contains the configuration example and
    the new page. Record the grep in the review material. Not a standing test: the
    harm is caught by reading, and no regression test can tell reference from
    narrative.
- Control cases: C6b now shows the line (stage 01 expectation updated).

## Definition of done

- Decisions 1–7 landed; EN and RU pages in sync.
- CHANGELOG `Changed`: layer violation lines in text output, new recommendation text,
  new hints. `Removed`: none user-facing.
- `composer check` green.

## Packages

| Package                  | Files                                                                                                                                                    | Notes                                                        |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------ |
| 02-A docs                | `website/docs/rules/architecture{,.ru}.md`, `website/docs/guides/*`, `website/mkdocs.yml`, llms index source                                             | Verify the competitor claims first                           |
| 02-B finding texts       | `src/Analysis/Policy/Architecture/LayerViolation/{LayerViolationFinding,LayerRoutingGuidance}.php` + their tests, Architecture README                    |                                                              |
| 02-C cycle text          | `src/Analysis/Evidence/CircularDependency/{CycleFinding,Cycle}.php` + tests, README                                                                      |                                                              |
| 02-D hints               | `src/Reporting/Formatter/Summary/HintRenderer.php`, `LayerViolationRule.php` and `CircularDependencyRule.php` (description constants only) + their tests | disjoint from 02-B/02-C, which do not touch the rule classes |
| 02-E control case update | stage 01 expectation for C6b                                                                                                                             | after 02-B                                                   |

All packages are independent except 02-E, which follows 02-B.
