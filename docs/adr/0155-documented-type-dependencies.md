# 0155. Documented type dependencies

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

## Consequences

Review new architecture findings on unchanged sources before adopting
them. A class-cycle filter can explicitly ignore `docblock` independently
of layer policy. Revert the executable, lock file, configuration, baseline
and inline directives together when rolling back: earlier installations
cannot interpret the new dependency kind or reproduce its findings.
