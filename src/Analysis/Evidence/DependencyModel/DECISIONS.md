# Dependency model decisions

**Keep graph construction coupled to Contract/Observation and Projection.**
Both require the same binding and canonical input. Extraction and Handler
likewise share one mutable traversal context; duplicating its state would
make ownership depend on handler order.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Graph replay

**Check table growth where the graph allocates it.** A logical class can
have many physical declarations. A node count cannot predict the cost of
their escaped keys. Build the class declaration index only for a possible
named self-`extends`; its source must match the exact file and ordinal.

## Anonymous classes

**What an anonymous class extends, implements, uses as a trait or carries as an
attribute is recorded on the enclosing class and flagged.** Readers that ask what
the enclosing class declares (depth, children, layer membership) skip flagged edges.
Coupling, cycles and layer permission checks read them.

- Dropping the edge was rejected: it is the only evidence of that dependency.
- Recording it as `new` was rejected: "instantiates" is false for an interface, and
  a permission or cycle filter written for inheritance would no longer apply to it.

## Kinds of edges

**A class that code in attribute arguments names has its own kind,
`attribute_argument`.** A mapping such as `repositoryClass: Foo::class` is not a
call at run time, and a policy or a cycle filter must be able to tell them apart. It
covers `new`, constants and types there, not only `::class`, and replaces the
ordinary kind: a second edge beside it would count one use twice.

**A kind a policy must name explicitly belongs to no alias.** This holds for
`new`, `attribute`, `attribute_argument` and `docblock`. A list that does not
admit the kind then reports a violation. Adding a kind to an alias would widen
existing permissions without a word.

## Documented types

**Entering a node resolves documented sites immediately.** A deferred walk could
skip an import outside a class or read bindings after leaving the node. The
visitor records the sites before native dispatch sets the attribute argument flag.

**Types in PHPDoc are dependencies, but not coupling.** A native `array` hides the
element type, so layer rules, cycles and exports read documented types. Class and
namespace coupling, and the set of classes it covers, use native code only;
otherwise adding a comment would change coupling values.

**`@see` and `@mixin` create no edge.** The first may only point to further reading.
The second would need a decision about delegated members.

**One broken tag of those read here withholds all references of its comment.**
After a damaged template declaration, a type variable looks like a class, and
guessing would create dependencies on classes that do not exist. If the damaged
tag may declare a template or a type alias, unqualified names are withheld in
its whole scope: for a class comment, in all its methods too.

**A name that is also a pseudo-type needs an import or a qualified name.**
`resource` means the pseudo-type even if a sibling class has that name. Looking for
such a class in the project was rejected: the result would depend on which files
were selected.

## Group cycle proposals

**Select the component before excluding marked references.** Filtering first
can strand the selected group and hide cycles among its former neighbours.
Subtracting distinct pair counts loses a pair with both kinds of reference.

**The original group count decides whether to prove the minimum.** This bounds
total subset search even when the exclusions split the graph. A time limit
would change answers across machines. Restoring a redundant link requires
a completed search: an unfinished search could miss the path back.

## Reach

**Reach continues from a type to its declared subtypes only when a reached class
asks for the type, not when it merely inherits from it.** `new`, trait use, an
applied attribute and PHPDoc naming the own parent mean one exact class, so they
do not ask either. Descending from every reached type was rejected: a class
would lead through its own parent to every sibling. Descending from interfaces
only was rejected: it loses a requested abstract class and the implementations
behind it. This applies where a caller chooses `throughImplementations()`;
policy bans follow recorded dependencies.
