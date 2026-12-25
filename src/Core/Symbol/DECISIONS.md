# Symbol identity decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**A declaration and a class name are two identities.** One name can be declared
several times, in different files or in branches of one file. Exact metrics and
findings about a class or callable belong to one declaration. The dependency graph
knows only names, so a value computed on it, such as ClassRank, is computed once per
name and shown on every declaration. Using the name for both would merge different
declarations; using the declaration for both would give the graph targets that the
source does not state.

**A rank can pass to another declaration without a message, and this is accepted.**
Some declarations in one file differ only by their number. When an earlier one is
added, removed or moved, another one can take its number, and a baseline entry then
applies to that neighbour. This concerns three cases: repeated declarations of one
name; closures within one parent, or within one namespace of the file when they have
no parent; and anonymous classes within one file, whose number reaches the names of
their methods and of the closures inside them. A byte position would avoid most silent swaps, but was rejected: any edit
above a declaration would change its identity and drop its accepted entry.

**The project path carries a namespace text, not `null`.** The text `(project)`
cannot be a PHP namespace. Many readers treat a missing namespace as the global one,
so `null` would silently put project findings there. The type never depends on this
text: a private flag decides it.

**The level of a symbol belongs to Core, not to Measurement or Finding.** It is a
property of the symbol: Measurement walks the levels and a finding computes its
own from its subject, so neither writes it. The number of importers was not the
reason and is never one for moving a type here.

**Trait method composition is here because both Coupling and Cohesion need it.** It
knows PHP's rules for aliases, visibility and precedence, and no metric arithmetic. If
only one of them keeps using it, move it to that owner.
