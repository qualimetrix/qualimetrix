# Baseline decisions

**Keep the reciprocal Contract and Entry references.** A ceiling outcome
identifies entries and the document records their scope. Separate copies
would let capture and comparison disagree.

## Document lifecycle

**Keep file access, reading and writing together in `Document`.** Validation,
entry order and preservation of inert payloads must agree on every rewrite.
Separate folders required reciprocal imports for the same file format. The
ceiling and maintenance decisions remain independent of file access.
Baseline owns the combined limits of 19 types and 22 coupled namespaces.
Retire each warning below 15 types or 16 neighbours respectively.

## What an entry accepts

**An entry is a ceiling, not a mute.** It accepts a group only while the group
is no worse than recorded; a worse group is reported whole, as Error. A plain
mute would hide any later growth. Changing rule thresholds instead was rejected:
rules differ in option shape and direction, and some have no threshold.

**Members are counted at every severity level, never paired.** Pairing old and
new members has to assume which one disappeared, and either reports a repair as
a breach or misses growth. Update uses the same test as check, so "not more
permissive" has one meaning.

**Accepted limits of counting:** swapping one member for another of equal
magnitude passes; a survivor may grow into a repaired member's slot; a breach
cannot name the member that got worse. Do not "fix" these by tracking members:
that needs an identity findings do not have.

**The ceiling sees only the magnitude a finding reports.** A rule that combines
several criteria can get worse on one of them while its number stays the same.
Judging each criterion here was rejected: it would repeat the inside of the rule.
An entry also does not know the formula behind its number, so after a formula
change the old ceiling may accept too much.

**An entry that cannot be applied suppresses nothing and does not fail the
load.** One bad line must not punish the whole run, and a guess would hide
findings. An unknown key is different: it refuses the file, because a misspelled
key would otherwise look accepted.

**Configuration errors, change events and the baseline's own audit cannot be
accepted.** They describe the setup or one comparison, not debt in the code.

**A ceiling can break without an edit to its subject.** Coupling and other values
that depend on several files move when another file changes. This is accepted: the
value did get worse.

## When absence means something

**Only complete, comparable absence establishes staleness.** Rules, paths,
exclusions and unreadable files can hide findings. Full configuration fingerprints
invalidate unrelated entries; partial ones mislead. Ask publication about stored
namespaces, even vanished ones. Outside selection, absence cannot prove repair
and filtering cannot justify cleanup.

**Keep unjudged settings by channel and occurrence.** Moving to an installed
package cannot establish staleness. Withholding the producer hides unrelated
repairs and suggests cleanup.

**A present group can be impossible to compare.** It is then reported at its own
severity as not compared, neither accepted nor breached. Refusing narrow runs
altogether was rejected because hooks need them; comparing the visible part was
rejected because the whole group could breach.

**Unknown stays unknown.** Missing file metadata, a non-finite magnitude or an
undeclared level never becomes zero, absence or staleness. Dropping the
unreadable member would compare a group that does not exist.

**An unrecognised identity says nothing about the age of the code.** A damaged
line can lose its identity. Report `no-entry` in that case, and `not-compared`
when the identity survives. For repeated identities use the first reason in
vocabulary order: file order should not change the answer. Count each line once.

## Removing and adding entries

**Nothing is removed by default.** Remove by selector or use
`update --remove-stale` for comparable absences. Removal loses the accepted
level but preserves findings. Cleanup also lists entries
never compared, so it has no bulk removal. A percentage limit cannot
distinguish a large repair from a loosened threshold.

**Update only tightens; other intents have their own option.** `--accept-new`
adds identities of named channels. `--record-exclusions` re-records groups after
an exclusion change and drops an entry only when the new exclusion provably
removed its own file. Options do not combine. One command doing several would
hide which acceptance the user made. `generate --force` is not a substitute: it
discards tightened ceilings and suppress modes.

## What is measured

**Baseline commands measure the same set as check.** Options that define the run
(preset, rule options and selection, `--include-*`) exist on both sides. Options
that only filter a report do not exist on baseline commands: the capture would
miss findings that check later calls a breach.

**The ceiling runs after suppressions and exclusions, before Git scope.**
Suppression works per line and an entry spans a file or class, so an earlier
ceiling would count findings the capture never saw. After Git scope it would
judge a fragment. For the same reason a Git filter cannot hide the unused-entry
audit.

## The file

**No automatic conversion of old formats.** Old keys do not hold enough to find
the declaration they meant, and regenerating accepts today's findings unseen.
Older files are refused with instructions.

**Version 14 loads, with its closure entries inert.** Its closure numbers counted
the whole file and would silently attach to another closure now. Writing the
current version refuses until those entries are removed by selector; dropping
them silently would be a removal nobody asked for. Changing the number by hand
brings the wrong attachments back.

**Identity leaves out line, message, severity and parameters,** which change
without the debt changing. It includes the dependency target: otherwise swapping
one forbidden dependency for another keeps the count and passes.

**Read once and replace under lock if unchanged.** Judge the original bytes
and compare their hash before publication to preserve concurrent edits.

**Equal analysis writes equal bytes, except `generated`.** Usability depends
on configuration, so it cannot determine entry order. Skip unchanged writes
to avoid scheduled timestamp churn.
