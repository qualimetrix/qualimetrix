# 0174. One Refusal Names Every Independent Mistake

**Date:** 2026-12-24
**Status:** Accepted
**Related:** [0050 — Configuration Refusal Carrier](0050-configuration-refusal-carrier.md),
[0086 — One Configuration Document](0086-one-configuration-document-merged-by-declared-policy.md)

## Context

A configuration refusal is an exception, so a run ended at its first mistake.
Updating a file written for v0.24 took one run per mistake: a synthetic file
with seventeen of them needed eighteen runs, and its author learned the size of
the migration only at the end. Refusals are raised at some three hundred
places, and most of them depend on nothing but the value they judge.

## Decision

**Collect around the judgements, not inside them.** No judgement changes. The
places that visit siblings — keys, named entries, list items, shorthands,
layers, rule selectors, rules — do so through one operation that goes on after a
refusal and throws what it collected itself. A separate "raise" step could be
forgotten, and the refused value would silently become the default.

**A node with a refusal below it has no value.** Neither its owner's judgement
nor a later phase sees the remainder. This is what keeps out false secondary
messages: a list that lost an item is not judged as shorter, a layer name is not
unknown because the layers were refused. The price is that some mistakes appear
one run later.

**Batches in a fixed order.** The document as written, across all layers; then
the names drawn from another merged node, such as the layers keyed in `allow`;
then the patterns of the root `exclude`, and those of the root `suppress_*`
keys, which Run and Reporting compile from the merged sets; then the names of
rules and channels, whose universe needs a resolved document; then the options
of each rule, which need the selection; then the selectors of a `fail_on` map,
which only `check` reads, against the same universe. An owner's judgement of one value as a
whole (the texts of `paths`, the criteria of a layer, the options of a rule)
names its first mistake. Everything else stops at its first refusal as before:
loading, imports, `--rule-opt`, and owners after the merge, which depend on one
another. The same synthetic file now takes five runs.

**One exception carries the rest.** `ConfigurationRefusal::further()` is a flat
list; every other accessor answers for the first refusal, so commands and their
`catch` clauses did not change. In JSON the first stays in `error` and the
others are `further_errors`, always present. An empty list is no proof of a
sound file, and the documentation says so.

**The document root retires its own keys.** `exclude_paths` and
`exclude_namespaces` were refused by the YAML loader, which ended the reading of
the file. `DocumentSchema` now declares them, as sections already did.

## Rejected

- **A collector passed into every judgement:** hundreds of changed sites, each
  having to return something for a refused value.
- **A separate exception for several refusals:** every `catch` would name two
  types.
- **A limit on printed mistakes:** the number would be right and the list
  incomplete, which is the defect being cured.
- **Judging the body of an unknown rule by the most similar one:** a guess that
  turns into false messages when wrong.
