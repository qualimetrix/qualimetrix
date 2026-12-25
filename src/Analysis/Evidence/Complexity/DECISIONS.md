# Complexity decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**In NPath, `??` and `??=` add two paths, like a ternary.** Both choose a value, and
the original paper predates them. Counting them like `&&` was rejected: a plain
statement has one path anyway, so a single `??` in it would add nothing.

**A chain of `??` has no rule of its own.** `$x ?? $y ?? 5` gives 4, although it has
three outcomes, because the equivalent nested ternary gives 4 as well. Correcting
only the chain would make two spellings of one choice disagree.
