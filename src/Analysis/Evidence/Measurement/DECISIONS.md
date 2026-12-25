# Measurement decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## Whose value it is

**Project totals of lines and type counts come from whole files, namespace totals
from the source of each namespace.** A file can hold several namespaces and code before the
first one. Summing namespaces into the project was rejected: it can lose that code
or count a file twice. For this reason project lines of code need not equal the sum
over namespaces. Do not "fix" the difference.

**Each class declaration has its own record, even when names repeat.** Two files may
declare the same class name. Reading its metrics by name alone is refused, also
when only one declaration is known. Returning the first declaration was
rejected: the answer would depend on the order of files and hide a missing
identity.

**Dependency graph values belong to the name, not to a declaration.** The graph has
one node per name. Every declaration of that name shows the value, and class
averages of a namespace count it once per declaration. This keeps one population
for all class metrics; the graph algorithms themselves still count names.

## What a metric declares

**A producer states whether its metrics depend on the whole run.** The baseline uses
this to decide if a narrowed run can be compared. Deriving it from the phase in
which a collector runs was rejected: moving a calculation to a later phase would
then stop comparisons although its evidence did not change. Deriving it from the
level was rejected too, because a class metric can depend on the whole graph. A
list of metric names here would repeat what producers know. A global collector
gives one answer for all its metrics, so outputs with different answers need
separate collectors.

**A metric and the rule that judges it may have the same name.** One thing keeps one
name, for example `cohesion.lcom`. The price is that a text search cannot tell a
metric key from a rule name, so code should name metrics through `MetricName`.

## Names of closures

**A closure is named after the nearest callable or class it is written in, and
counted only there.** A count over the whole file was rejected: the name did not say
where the code is, and a closure added in one class renamed those in later classes.
Showing the parent only in reports was rejected because the stored identity would
still move. The price: renaming the parent renames its closures.

**A class contributes only its own name, not the function or class around it.** The
class's own identity does not mention them either, and a longer name would change
whenever the class moves.

**The name says where a closure is, not who owns it.** Its path stays that of a
function, so its metrics go to the namespace. A method path was rejected: ranking,
the HTML report and class totals would count the closure as a method of the class.
