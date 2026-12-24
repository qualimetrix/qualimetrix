# 0170. Stale Entries May Be Removed Together on Request

**Date:** 2026-12-24
**Status:** Accepted
**Related:** [0017](0017-baseline-ceiling.md) (baseline ceiling), [0098](0098-baseline-entry-comparability.md) (entry comparability)

## Context

ADR 0017 allowed removal of stale entries one selector at a time and rejected a
flag that removes all of them. Its reason: a loosened threshold, a changed formula
or an edited layer silences a finding exactly as a repair does, so removing by
absence can delete accepted debt nobody repaid.

A project can now make `baseline.unused-entry` fail the run through a `fail_on`
map. The only way out of that failure is to remove every stale entry. Two adopting
projects had already scripted that removal: they parsed the selectors out of
`baseline:cleanup` and passed them all back, reviewing the diff of the file. The
selectors added a third analysis and a dependency on command text, not a decision.

## What an early removal costs

- **Lost:** the record of which level was accepted. If the threshold is tightened
  back, the debt has to be accepted again.
- **Not lost:** any finding. An entry only ever hides or bounds a finding; without
  it a returning finding is reported as new. The gate becomes stricter, not weaker.
- **Recovery:** the baseline is a versioned file, so the entry is in its history.

The harm is real but bounded, visible in the diff and reversible. The loosened
setting itself is what weakens the gate, and it does so with or without the entry.

## Decision

`baseline:update --remove-stale` tightens as usual and drops every entry that the
same judgement `check` uses calls stale. It stays the user's assertion:

- the flag is explicit; neither plain `update` nor `check` ever removes an entry;
- entries that were not measured, not compared or cannot be applied stay. An
  inert entry may record debt under a renamed channel, which
  `baseline:rename-channels` can still carry;
- each removed entry is printed, then a total per channel out of what the channel
  had. A repair removes a few; a loosened threshold empties a channel;
- the advice on a stale finding asks first whether code or settings changed, then
  names removal by selector, and this flag last.

`baseline:cleanup` keeps listing candidates and removing named selectors.

## Rejected alternatives

- **Removing stale entries in plain `update`.** Removal would become a default
  consequence of absence, which ADR 0017 rightly forbids.
- **A bulk flag on `baseline:cleanup`.** Its candidates include entries that were
  never compared, and settling a file would still take two commands.
- **A new command.** `update` already owns bringing the file down to the code.
- **Refusing to remove more than some share of a channel.** No share separates a
  large cleanup from a loosened threshold; the printed total leaves that to the
  reviewer.
