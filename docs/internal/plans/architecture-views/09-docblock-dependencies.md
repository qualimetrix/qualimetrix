# Stage 09 — Docblock and generic-type dependencies

## Purpose

Dependencies written only in phpdoc are invisible to every architecture check today:
- `@param list<Order>`, `@return Collection<int, Invoice>`, `@var array<string, Money>`;
- `@template T of Entity`;
- `@throws`, `@extends Repository<User>`, `@implements`.

The graph has no docblock kind, and `composer.json` has no phpdoc parser. In code
typed to PHPStan level 8 and written by agents, generic types carry real coupling.

## Gate before building (decide, then plan in detail)

After stage 04, measure on the corpus applications with their declared views, using a throwaway script outside the
repository:
- how many class references appear only in phpdoc, with no native type, attribute or
  code reference to the same target from the same source;
- how many of those cross a declared group boundary under the corpus views of
  stage 04.

Decision rule, recorded in the stage review:
- **Build** if docblock-only references create a group cycle or a boundary violation
  that native edges do not, on any application. One such case is a missed finding of
  exactly the kind this campaign exists to catch.
- Also build if they add a material share of cross-group edges. The executor proposes
  the share from the measured distribution, and the owner confirms it. It is a new
  threshold, not an execution detail.
- **Otherwise record the figure and close the stage.** The docs keep "docblock
  references are not dependencies" as a measured limit.

## Decisions (if built)

1. **One new dependency kind, `docblock`, with no alias membership.** The same
   precedent as `attribute_argument` (ADR 0134): `relations:` and `ignore-relations`
   can admit or drop it explicitly. Coupling metrics (CBO, Ce/Ca) are unchanged by
   default: the metrics policy requires faithful original algorithms. Counting
   docblock references in CBO would be a deviation, decided separately.
2. **Parser: `phpstan/phpdoc-parser`.** It is the de facto standard and already in
   every PHPStan user's tree. It becomes a runtime dependency. Name resolution reuses
   the file's `use` imports from the existing name resolution pass.
3. **Extraction lives in the dependency extraction visitor of `DependencyModel`.**
   It does not live in a new collector: one traversal, same records, same sites (line
   of the docblock tag).
4. **Which tags count:**
   - `@param`, `@return`, `@var`, `@property*`, `@method`;
   - `@throws`;
   - `@template … of`, `@extends`, `@implements`, `@use`;
   - `@mixin`, `@see`? Executor's call, with corpus evidence.

   Type arguments of generics count; `class-string<X>` counts.

## Contracts

- `DependencyType::Docblock` (`docblock` token).
- Dependency records gain no new field: the site is the tag's line.

## Cases

- `@param list<Order>` with a native `array` type: one `docblock` edge to `Order`.
- A native type and a docblock to the same target: both records exist. A relation
  filter admitting only native kinds still sees the edge.
- An unresolvable docblock type (`Foo` without import, not declared): treated like
  any unresolved name today. An unknown target is not an error.
- A malformed docblock: no edge and no crash. Pin with a fixture.
- The AST cache stores parsed trees, not extraction results, so no cache key changes.
  Its codec must keep doc comments on the nodes that carry tags. Verify this with a
  pinned test before building, and fix the codec if it drops them.

## Test plan

- Unit: tag-to-edge table.
- Integration: a fixture per tag; relation filtering; cycle detection with and without
  `ignore-relations: [docblock]`.
- Gate: new records declared as introductions.
- Corpus: run time and graph size before and after.

## Definition of done (if built)

- Decisions 1–4.
- Docs: relation tokens table, dependency model README, limits removed.
- ADR "Docblock dependencies".
- CHANGELOG `Changed` (new kind, new runtime dependency).
- `composer check`, gate green.

## Packages (if built)

| Package                   | Files                                                                                                                                    | Depends on    |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- | ------------- |
| 09-A measurement          | none in repo                                                                                                                             | —             |
| 09-B extraction           | `composer.json`/lock, `src/Analysis/Evidence/DependencyModel/**` extraction + `Contract/DependencyType.php`, AST cache codec test, tests | 09-A decision |
| 09-C docs, ADR, CHANGELOG | `website/docs/**`, `docs/adr/**`                                                                                                         | 09-B          |
