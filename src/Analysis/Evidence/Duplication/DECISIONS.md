# Duplication decisions

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## One finding per copy

**Each copy of a block has its own identity:** its file, the content of the block
and its place among the copies in that file. A baseline, a Git scope
and report consumers that match fingerprints then all see a new copy, and only that
one. Rejected:

- one finding per block, or one identity shared by all copies: a new copy is hidden,
  or the whole block is reported without saying which copy is new;
- a separate fingerprint only in the reports: one finding would have two identities;
- the line in the identity: every edit above the copy would make it new;
- the place among all copies of the block: a copy in an earlier file would rename
  all the later ones;
- the number of copies as the value: the baseline would again bound the block, not
  the copy.

**A copy's value is the code lines it covers itself.** With the longest copy's
length as a shared value, an edit in one file would worsen accepted copies in files
nobody touched. Comments and blank lines do not count.

**The longest copy admits the block, and then no copy is dropped for its size,** even
one below `min_lines`. This is not a bug. If each copy had to qualify by itself, a
densely written new copy would not be reported. If the shortest decided, that copy
would drop the whole accepted block.

**A copy inside a copy of a longer block in the same file has no finding.** One
region was reported once for every block that covers it, and debt counted each. The
longer copy's finding names where else its part occurs, because a block whose copies
are all covered would otherwise leave its files unlinked. The hidden copy still counts
in the place number and in the judged population, so no other identity moves and its
baseline entry becomes stale. Rejected:

- dropping the shorter block: its uncovered copies would lose their finding;
- keeping both findings and counting shared lines once: nothing sums lines, so
  findings and debt would stay doubled;
- the exact number of partial places: it needs all places of every set of nested
  blocks, which grows with the square of the files. The message says "and more".

## Accepted limits

**A change can create findings in untouched files.** The block is the longest run
all copies share. An edit inside one copy or code inserted beside it can change that
run and with it the identity of the other copies. When a longer block goes away, the
shorter one it covered appears as new.

**Overlapping copies stay separate when each has lines of its own.** So does a copy
that only two longer copies cover together.

**A moved copy, or a copy in a renamed file, is new.** When a copy is pasted above
others in the same file, the last one there is reported as new; the number of new
copies is right.

**`suppress_paths` silences only the copies in its paths.** Silencing a block takes
every file that holds a copy.

## Detection

**A shorter match is dropped only when longer ones connect all its copies.** Being
covered is not enough: two longer matches may cover A with B and C with D, and
nothing would say that A and C share code.

**A file that changed or could not be read again makes the run incomplete.** Partial
results are not published, because "no copies found" would look like a repair.
