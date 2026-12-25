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

- Only the widest places are named. A partial place inside a place already
  named, a full copy or a wider partial one, is dropped and not counted.
- The limit of ten named places is shared: full copies first, then partial
  places from the longest down. The message counts the rest of each kind, and
  the related locations are exactly the places the message names.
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
- Detection cost, before and after, as processor time and peak memory of the
  detector: 8 278 vendor files 30.3 s and 382 MB against 29.7 s and 386 MB;
  a run of 2 000 array elements 0.42 s and 30 MB, unchanged; 60 files of
  repeated statements 49.8 s and 100 MB against 49.9 s and 100 MB.

## Rejected alternatives

- **Hiding without the note.** The groups whose every copy is covered would
  disappear from the report together with the link between their files.
- **Keeping both findings and counting their lines once.** Nothing sums lines,
  so the debt and the finding count would stay doubled.
- **Dropping the shorter group in the matcher.** Its uncovered copies would
  lose their finding, and the connectivity ADR 0097 requires would be broken.
- **Counting the ordinal over the published copies only.** Hiding one copy
  would re-key the next one in its file.
