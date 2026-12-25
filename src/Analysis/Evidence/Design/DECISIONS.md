# Design decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Inheritance depth

**A depth that could not be followed to a root is published as a floor.** The walk
has read real declarations, so "at least this deep" is information.
`design.dit-unresolved` marks it and the finding says "at least". Withholding the
number was rejected because it replaces a labelled answer with nothing.

**A loop has no depth.** Any number would be the length of the loop, or depend on
which class was visited first. If one possible parent of a class reaches a loop, the
class gets no number either.

**A depth belongs to a declaration, a parent is only a name.** `extends Foo` does
not say which of two files declared `Foo`, so all its declarations are followed and
the deepest wins. Taking the last one read was rejected: renaming a file changed the
result. Refusing an answer was rejected: it takes the metric from a child whose own
declaration is clear. Accepted cost: the deepest one may be a polyfill branch that
never loads.

**The number of children counts names, but each declaration gets its finding.** A
subclass declared in two files is one child. A parent declared twice is reported
twice with the same count. Moving the finding to the name would change the identity
of every finding on this channel.

**Unknown exception status is not "no".** `design.is-exception` is absent when an
unread parent leaves the question open, or when the possible parents disagree, even
if the depth is exact. While exceptions are excluded, the data-class rule then does
not judge the class. Deciding by the short name `Exception` was rejected: a project
may own such a class, and a grandchild of a real exception was missed.

## Data classes

**A class of nothing but accessors is the target, not an exemption.** Intent is
stated in the code instead: readonly classes and classes with only promoted
properties are excluded by default. Traits stay in, because they carry the state
themselves.

**The size floor counts methods and properties together.** Counting methods alone
skips a class of public fields, the purest data class there is.

**The threshold is inclusive, so exactly one third is reported.** The original
strategy says "below one third". The limits for depth and children are inclusive
too, and the rounded percentage could not carry the difference.
