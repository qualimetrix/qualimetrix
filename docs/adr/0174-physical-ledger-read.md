# 0174. Read the bounded ledger under the catalog lock

**Date:** 2026-12-23
**Status:** Accepted; marker superseded by [ADR 0177](0177-physical-registration.md)

## Context

ADR 0171 used a provisional four-line ledger and a 512-byte read.
The inventory from ADRs 0172–0173 can exceed that size. The codec
can verify the supplied rows but cannot tell whether a source stopped
just after a valid trailer with more bytes still on disk.

## Decision

Keep the directory name `qmx-history-v1`. Use state magic
`qmx-history-v1+ledger2` and the canonical `qmx-ledger-v2` format.
Retire the private `LedgerImage` encoder. Bootstrap uses
`LedgerCodec::initial()` and verifies the ledger before and after
publishing state. Preserve incompatible roots without migration.
Every active check opens the current ledger under both locks.
Admission requires the expected generation and revision zero. The
revision bound forces zero transactions and orders, hence no projects,
records, registrations or maintenance. A populated inventory still
requires independent reconciliation before it can support operations.

`LedgerInput` borrows the descriptor. Read at most 2049 bytes per
request, including one overflow byte beyond the 2048-byte row limit.
Require an explicit terminal read, clean EOF and the entire inspected
extent (at most 24 MiB). A warning, failed read without EOF, incorrect
extent or short fragment without EOF is an availability failure.
A complete but malformed document, oversized row or missing final LF
at the exact end is invalid. No draining follows a decisive format error.

`ControlFile` checks the descriptor and name after either successful
decoding or a format refusal. Identity loss takes precedence over
invalid content. Preserve a primary I/O error and the first failure
across close. Check the name again after a successful close. State
keeps its separate 512-byte bound.

## Consequences

`InventoryRows` owns paired field positions for projects, committed
records, registrations and candidates. It sits beside `WorkRows`.
Values and aggregate checks remain independent of the reader and codec.
`LedgerInput` supplies complete lines. Only `ControlFile` passes that
source to the codec, within the lifetime of the borrowed descriptor.

With one codec handling all rows, it had 15 outgoing dependencies.
Separating the inventory rows leaves seven. Placing both row adapters
beside the codec left inventory distance at 0.545; moving scalar
validation out as well shifted the warning to Ledger (0.571).
Moving the row adapter inside Inventory introduced a dependency on
the reader and raised Ledger distance to 0.650. Separating the physical
source from decoding still put Inventory at the warning boundary (0.500).

`Ledger/Bounds` owns scalar constraints and collection limits shared
by the codec, inventory and maintenance. These rules describe valid
representations independently of storage quotas. This concentrates
incoming dependencies in two types. The distance rule requires three
types, so reassess the group before adding a third. The common
`InvalidLedger` refusal remains in Ledger; namespace references run
in both directions without a cycle of types.

Measured distance is 0.462 for Ledger and 0.400 for Inventory.
Bounds has 15 incoming consumers and one outgoing dependency
(distance 0.938 before the population gate).

`LedgerInput` adds one consumer of `NativeCall` for warning capture.
Its 36 incoming and zero outgoing project dependencies yield a
ClassRank share of 5.880575855. The separate row adapter, physical
source and first root catch bring `InvalidLedger` to 15 incoming
and zero outgoing dependencies, share 6.499532594. A separate
framing exception would split the same invalid-content outcome.
Local warning handlers would duplicate the process-wide restoration
protocol. Keep finite ceilings of 5.880576 and 6.499533 respectively.
FileTarget and Cache must review increases and remove each ceiling
when its share falls below five.
