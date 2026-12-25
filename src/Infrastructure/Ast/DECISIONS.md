# Parser adapter decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

**Parsing of one doc comment is limited by counted work, not by time.** The library tries
several readings of nested types and may read the same tokens again at every level. A
time limit would make results depend on the machine. When the limit is reached, the
references of that comment are dropped without a separate message. The limit bounds
neither total time nor memory.
