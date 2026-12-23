# 0172. Detached snapshot ledger inventory

**Date:** 2026-12-23
**Status:** Partially superseded by [ADR 0173](0173-publication-work.md)

## Context

The bootstrap image in ADR 0171 contains no history. A populated ledger
must preserve publication order even after removing a project's last
record. It must also distinguish a registered maximum charge from an
actual publication. The two can share a claim and physical file.

## Decision

Keep the provisional root on its original image. Exercise a separate
internal representation in `Infrastructure/Cache/Snapshot/Ledger`.
Its `Inventory` groups projects, publications and reservations because
the same uniqueness and capacity checks span all three. Keep policy
decisions in Analysis. A claim stores the physical category and pin
spelling; a payload identity stores length, content digest and snapshot
token. Identical bytes can have different publication tokens.

Use dense JSON arrays in canonical PHP JSON encoding, one per line with
a single LF. Exact re-encoding rejects alternative spellings. Stream
complete lines to bound parser memory. A fixed layout saved little time
on synthetic rows while complicating nullable fields and escaping.
The inventory and its uniqueness indexes still require linear memory.

The `qmx-ledger-v2` header holds generation, revision, transaction and
order high-water marks and counts of projects, committed records and
reservations. `P` rows are sorted by bytewise key, `C` by order and `R`
by transaction. A single attempting reservation can carry an adjacent
`I` row with the candidate's publication facts. `end` carries SHA-256
of all earlier bytes, including LF. Reject unknown forms. Verify row
facts while reading and recheck all aggregate constraints in the same
constructor used for direct input before accepting the trailer.

Use positive root-wide order numbers. Restricting that sequence to one
project preserves its order across deletions and gaps. Allocate at
publication; registration alone cannot predict completion order.
The transaction counter reserves the final twelve-hex-digit address
for bootstrap. Never reuse numbers or wrap either counter. Assigning
each transaction and each order takes a separate revision. Distinct
commits, pending registrations and otherwise empty directories each
require a transaction. Independently, every assigned order and every
pending registration without an order needs a transaction. A past order
can also explain an empty directory. These checks are necessary for
consistency and cannot reconstruct the full history.

The representation allows 1,024 projects, 10,000 committed records,
32 registrations, one intent and 2,048 bytes per line on 64-bit PHP.
Even at maximum row width 11,059 lines fit in 24 MiB. The per-record
bound of 1 TiB keeps all logical charge totals within signed integers.
These are parser limits. Operating quotas must leave turnover headroom.

## Consequences

The checksum detects corruption. It cannot authenticate the writer,
detect replay of an older valid generation image or establish that a
candidate was linked. Physical verification, cleanup, maintenance,
quarantine, recovery and freeze still require separate decisions before
using this representation in the root. Revisit IDs, pin grammar, timing,
format version and work limits with those consumers. No user data or
migration depends on this internal format.
