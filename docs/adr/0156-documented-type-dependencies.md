# 0156. Documented type dependencies

**Date:** 2026-12-20
**Status:** Accepted

## Context

A native `array` parameter hides the element type that a caller must
supply. In a corpus comparison, resolving those types exposed dependencies
across declared boundaries that native PHP alone could not show. Treating
every documented type as a native dependency would also change the
population and denominators of coupling metrics.

## Decision

Collect `docblock` occurrences during dependency traversal. Keep each
occurrence, including repeated mentions and native references to the same
target. Attribute it to the exact source declaration and the physical tag
line. No relation alias includes this kind. An unrestricted policy judges
it, and an explicit allow list must name it.

Freeze native spelling, inventory and coupling before adding documented
names. Architecture rules, class cycles, graph exports and their namespace
filters use the extended graph. Native metrics retain the earlier evidence,
including the original set of vertices for ClassRank.

DependencyModel chooses the supported tags, shadowing scope and owners.
Infrastructure adapts `phpstan/phpdoc-parser` and PHP's lexical import
rules to a small syntax contract. Replaying imports in traversal order
keeps a later alias from changing an earlier comment. Each traversal
participant owns a fresh adapter. Workers reconstruct it locally from the
same factory as the coordinator. The AST cache stores physical comments;
neither the cache nor the worker protocol needs a vendor type tree.

An invalid supported tag invalidates references in that block. Preserve
known binders and withhold ambiguous unqualified references when recovery
cannot establish the binder. This prevents a broken template declaration
from creating dependencies on fictitious classes. `@see` can describe
unrelated reading and `@mixin` would require a decision about delegated
members. Neither participates in this type-reference policy.

PHPDoc Parser 2.6 tries callable syntax before generic arguments. Nested
inline bounds can therefore be parsed twice at every level. Charge one
unit per rollback plus the number of tokens revisited, allowing 128
units plus 32 per input token per block. The largest observed ratio across
the benchmark projects was below 2.1 units per token. This leaves room for
unusual signatures while limiting repeated work independently of machine
speed. Forward-only parsing can also become expensive. Allow at most
384 opening delimiters, question marks and nested tags combined per
top-level tag. Count each structural token once during that tag's parse,
including speculative reads. PHPStan skips prose with `joinUntil()`. Only a tag consumed
outside a savepoint starts a new allowance: nested Doctrine arguments
and speculative parsing of adjacent tags can recurse before rollback.
This keeps wide lists of independent methods eligible. A single wide
signature can still exceed the limit. When checking whether `Foo<Bar>`
contains HTML, PHPStan can scan ahead to `</Bar>` across later tags.
Those reads count because speculative parsing can itself recurse before
the first rollback. Ignore comments carried only by
empty statements or the end of a body, which have no subject.
Neither limit guarantees a total running time or bounds lexer memory.
On exhaustion, discard the block's references. Preserve the outer scope
when no binder tag was present. A possible binder in a skipped class
comment makes unqualified references ambiguous throughout the class,
including its methods. The adapter emits no separate diagnostic.
Resolve pseudo-type collisions lexically: require an explicit class
import or qualified name even for a sibling class. Looking up declarations
elsewhere in the project would make extraction depend on discovery scope.
Revisit this adapter if upstream eliminates
speculative reparsing or changes its token iterator.

## Consequences

Worker settings and composition belong with the processor they reconstruct
in `Infrastructure\Parallel\Bootstrap`. Keeping settings in the parent
would make the bootstrap depend back on the task coordinator. The split
changes the `Analysis\Run\Contract\Collection` namespace CBO warning
ceiling from 17 to 18. All 64 directed native class pairs crossing that
region are unchanged after accounting for the move. Bootstrap is the sole
additional namespace. Run owns this warning until a full analysis of `src/`
without a baseline measures namespace CBO below 16.
The same split reduces the Parallel namespace's instability ceiling from
43/47 to 36/40. Parallel owns the remaining warning until its instability
falls below 0.90 on the same measurement.

Review new architecture findings on unchanged sources before adopting
them. A class-cycle filter can explicitly ignore `docblock` independently
of layer policy. Revert the executable, lock file, configuration, baseline
and inline directives together when rolling back: earlier installations
cannot interpret the new dependency kind or reproduce its findings.
An earlier reader may accept a newer baseline without reproducing
documented dependencies. A successful exit alone does not verify rollback.

## Migrating integrations

Supply a fresh syntax adapter to each traversal participant, including
historical analysis. Keep the existing class and namespace inventories
native in `DependencyGraphInterface` implementations. Exporters use
`getOrdinaryClasses()` and `getOrdinaryNamespaces()` so documented-only
targets have vertices. Cycle detection uses `getCycleDependencies()`;
feeding these edges back into coupling changes ClassRank denominators.

Several schema and configuration contracts previously described their
own implementation classes as type dependencies. Keep child schemas on
the node that owns them: replace `map->keys->fields()` with `fields`,
`collection->element` with `element`, and `map->entry` with `entry`.
Resolve lazy entries with `entryForName()` on the node. Use the node's
`bareFor()` to validate a shorthand against the field type.
Pass `array_map(strval(...), array_keys($levelOptionsClasses))` to `withLevelSlots()` on both
`RuleOptionKeySet` and `RuleOptionDeclarations`; only the names and
their order participate in key expansion.

The configuration caller owns refusal provenance. Pass a closure to
`HealthFormulaExclusionInterface::applyExcludeHealth()` that takes the
level and summary and throws the corresponding refusal. Implementations
invoke it directly; returning an exception would let processing continue.
