# 0169. Reach follows demanded types

**Date:** 2026-12-24
**Status:** Accepted

## Context

Entry reach stopped at interfaces. With ports and dependency injection the
implementation side of an application was listed as unreached, although the
source declares which classes implement a referenced port.

## Decision

Continue from a type to its declared subtypes only when a reached class
**demands** it: refers to it where any subtype may arrive. Inheritance, trait
use, `new` and an applied attribute name one exact class. PHPDoc naming the
source's own parent does not demand it either: it is usually
`@extends Base<Item>`, and the graph does not record the tag. The demand
passes down the descent, so an abstract class between a port and its
implementation does not end it.

Descend only from types declared in the analysed scope. A mention of a
framework interface would otherwise reach every class filling that role;
projects name such roles as entry criteria.

Represent a demanded type as a second vertex in the same search instead of
a second search. Take the step for `unreached`, the rule and `consumers`.
Keep it out of `forbid_reach` and of the queries about recorded dependencies.

## Considered

*Descend from every reached type.* A controller reaches its abstract parent,
and through it every other controller. On two production applications (1516
and 770 files) all variants left the same declarations unreached, 73 of 238
and 17 of 154, so those counts do not support the distinction. It is
supported by `consumers`: a class had 7 and 5.5 consuming entry points in the
median with this variant, against 3 and 4 with demand.

*Descend from interfaces only.* It loses a requested abstract class and an
implementation behind one. The graph also does not record abstractness.

*Exempt `new` and attributes.* Neither application has a non-abstract parent,
so this follows from their meaning, not from measurement.

*Follow implementations in `forbid_reach`.* Injecting an implementation
behind a port is how a boundary is meant to be crossed. Indirect connections
between contexts would grow from 5 to 16 pairs and from 0 to 11. The entering
edge, which owns the finding, would also become the target's own declaration.

## Consequences

An implementation of a demanded type is never reported as unreached, wired or
not. In these applications 62 and 59 classes are reached by this step alone.

A subtype whose own code asks for its parent only in PHPDoc no longer leads
to its siblings. A path can name one class twice, first exactly and then as a
demanded type.

A proven root may only name a type that a possible root demands. The second
walk of ADR 0167 therefore excludes proven vertices, not names; otherwise the
implementations would count as certainly unreached.

Existing snapshots need no recapture: the step is derived from stored facts.

Moving adjacency out of `ReachIndex` removes the need for the cohesion ceiling
ADR 0167 gave it.
