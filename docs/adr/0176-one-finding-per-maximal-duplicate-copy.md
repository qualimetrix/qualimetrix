# 0176. One Finding per Maximal Duplicate Copy

**Date:** 2026-12-25
**Status:** Accepted

Amends [ADR 0085](0085-a-copy-of-a-duplicate-block-is-a-finding-of-its-own.md)
and [ADR 0097](0097-duplication-copy-evidence.md).

## Context

A block of code can be shared by four files while three of them go on sharing
the lines after it. The detector finds both groups: four copies of the short
core and three copies of the long extension. Both are true, and connected
coverage keeps the short group on purpose, because dropping it would lose the
link to the fourth file (ADR 0097). But every copy of every group was a
finding, so each of the three files reported one region twice, at the same
start line.

The surplus is in findings, not in lines: nothing sums the covered lines of
the findings, while debt is a flat 15 minutes per finding. A doubled finding
doubles debt, density and the place in the top issues. Copies nested in a
longer copy of the same file were 8% of the findings in this repository's
`src/`, 39% over eleven vendor packages and 46% over three applications.

## Decision

**A copy is a finding only when no copy of a longer block in the same file
holds it.** Holding is decided on token intervals: the copy's interval lies
inside the longer one. Groups are found as before; the rule applies when the
copies are published.

**The covering finding names the places the hidden copies stood for.** After
its own copies its message adds "part of it also at …": the copies of the
blocks nested in it that its own block does not hold. When several copies
cover one, the longest takes the note, then the first in the file. In 20–25%
of the affected groups every copy is covered, by different longer blocks;
without the note nothing would link those files, which is the link ADR 0097
keeps the group for.

- Partial places are named block by block, from the longest nested block down
  and equally long ones by their first copy, and by path and line within a
  block. A place inside a place already named, a full copy or a wider partial
  one, is left out.
- The limit of ten named places is shared: full copies first, then partial
  places. The message counts the full copies it leaves out. For partial places
  it only says that there are more, "and more", or "part of it also elsewhere"
  when the full copies take the whole limit. The related locations are exactly
  the places the message names.
- An uncovered copy of the shorter block keeps its whole occurrence count and
  names every other copy, covered ones included.

**No identity changes.** A copy's ordinal is counted over all copies of its
block in the file before any is hidden, so the keys of the remaining findings
are the ones they had. A covered copy is still admitted to the judged
population: a baseline entry that accepted it is a measured absence, reported
as stale and removed by `baseline:update --remove-stale`.

## Consequences

- An accepted baseline gets stale entries for the covered copies and no new
  finding. The covering copy's own value and severity stand; it covers at
  least as many code lines, so the severity of a region does not fall.
- Pasting a copy that agrees with only part of an accepted block used to add a
  finding on every untouched copy (ADR 0085). The untouched copies now hold
  that part inside the block they already report. Adding one file at a time to
  the measured corpora gave 132 findings that newly appear in untouched files
  instead of 214.
- The reverse got worse. When the longer block goes away, the core it hid
  appears as new in a file nobody touched: 24 cases instead of 9 over 114
  removals of a whole file.
- Staggered copies, where each has lines the other lacks, stay two findings.
  So does a copy covered only by two longer copies together. A long periodic
  run therefore still reports one finding per period length.
- In a periodic run a partial place can overlap the finding's own copy: it is
  inside no copy of the block, so it is named.
- Detection costs what it did. Processor time and peak memory of the detector
  before and after: 8 278 vendor files 28.7 s and 382 MB against 28.4 s and
  386 MB; 4 000 files where one core is nested in 2 000 longer blocks 3.5 s
  and 160 MB in both; 3 200 files where two cores and a block of four files
  are nested together 2.8 s and 200 MB against 202 MB. Nothing is kept per
  longer block or per set of nested blocks, so the note costs no more than the
  nestings and ten places a finding.

## Rejected alternatives

- **Hiding without the note.** The groups whose every copy is covered would
  disappear from the report together with the link between their files.
- **Keeping both findings and counting their lines once.** Nothing sums lines,
  so the debt and the finding count would stay doubled.
- **Dropping the shorter group in the matcher.** Its uncovered copies would
  lose their finding, and the connectivity ADR 0097 requires would be broken.
- **An exact number of the partial places left out.** It is the one part of
  the note that needs every place rather than the first ten. Listing a core
  for each longer block, or for each set of blocks nested together, grows with
  the square of the files: 1 600 files sharing two cores beside a third that
  differs per four files took 142 MB and ran out of a 128 MB limit, against
  81 MB before this decision. "And more" is enough to know that the ten
  places are not all of them.
- **Counting the ordinal over the published copies only.** Hiding one copy
  would re-key the next one in its file.
