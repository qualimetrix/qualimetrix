# Size decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**An accessor needs both the name and the body.** A `get`, `is`, `has` or `set` name
must come with a plain read or write of an own property. By name alone, a computed
`isValid()` or a forwarding `getUser()` would count as data access, and classes full
of behaviour would be reported as data classes.

**Weight of class describes the shape of the public interface, not the work behind
it.** A public method that only forwards to a collaborator is behaviour. Rejected:
the share of public methods among all methods, which measures visibility and gives
the highest score to a class of getters.

**Weight of class sees only members the class itself declares.** A subclass of a
base full of accessors is judged as if the base did not exist. The collector reads
one file at a time; counting inherited and imported members would need the whole
graph.

**`size.class-count` judges a namespace by its own classes, parents included.** The
subtree sum stays published but is not judged: it would report a parent for classes
that are already split into sub-namespaces. Judging only namespaces without children
was rejected because a crowded parent then escaped.

**Method size counts statements, not lines.** The maintainability index reads it,
and a line count would let formatting change that index.
