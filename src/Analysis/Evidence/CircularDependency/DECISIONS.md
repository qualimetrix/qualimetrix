# Circular dependency decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**A cycle is reported twice, as a component and as its dependency sites.** The
component alone misses a new dependency between classes that already form the cycle:
members and size stay the same. The sites alone lose the total. The two channels are
accepted separately, so accepting a component does not accept its sites.

**A site's identity does not name the component.** When two accepted cycles merge,
only the dependencies that joined them are new. With the component in the identity,
every old site would be reported again and hide them. A moved line changes nothing.

**Sites carry no repair time; the component carries it all.** Otherwise one repair
would be counted many times. A site can therefore fail a build with zero minutes.

**`report-edges: false` switches the level off, it does not hide findings.**
Baseline entries for the sites then count as not measured. Skipping only the output
would make them look repaired.

**`ignore-relations` lists kinds to leave out, not kinds to keep.** Usually one kind
is unwanted, and an inclusion list would have to name all the others. Size and
severity are judged after the filter, so a longer cycle may shrink to a direct one,
which is an error by default.

**The same edge filter governs traversal, witnesses and reported sites.** A pair
can survive through one admitted record while another record is ignored. Counting
all sites between surviving members would bring the ignored record back.
