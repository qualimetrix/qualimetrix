# 0177. Register a private file under one uninterrupted catalog interval

**Date:** 2026-12-23
**Status:** Accepted

## Context

Creating a payload requires a durable reservation. Replacing the ledger
to record that first reservation also needs a private file. Requiring a
new ledger entry for every such file would recurse. An empty file left
by an interrupted exclusive open cannot identify the intended transaction.

## Decision

The private marker `qmx-history-v1+ledger2+slots8` reserves eight control
addresses `.qmx-000000000000` through `.qmx-000000000007` in the elected
root. Keep the v2 ledger and the separate bootstrap leaf. Refuse earlier
markers without rewriting them. Reserve 192 MiB of scratch capacity
separately from payload charges (eight times 24 MiB). Only slot zero
can be opened. Check every slot independently of enumeration. Exclusive
creation at zero prevents bypassing an interrupted writer even if both
scans omit its file. There is no fallback, replay or adoption.

Take shared writers then exclusive catalog before admission and keep
both across calls. Only the session acquires the pair and mutates names.
A working lifetime alone cannot prove ownership of both locks. Checking
identities after reacquisition cannot establish uninterrupted possession.
Keep all stages private to that session, with no external lock input or
intermediate unlock. Journal and project descriptions only verify facts
and derive transitions. Require an active generation, bound empty projects
and no pending work. Check path lengths, revision headroom and the
creation mask before changing anything. Publish the claim before
exclusive directory creation and its binding before exclusive payload
creation. Publish the empty file's identity before returning. Reuse an
existing bound directory without another binding transition.

Each replacement checks the old ledger against the original identity
and canonical inventory, verifies the sealed proposal and reopens the
published file under the same locks. Allow the extra literal control
only while checking that proposal. A failed operation stops progress.
Explicit abort requires the original held empty file, verified single
link, successful removal and close, and fresh catalog checks before
retiring the reservation. Keep the empty project and transaction number.

## Consequences

Release alone closes descriptors. A verification failure can release
catalog immediately; abandon remaining stages and finish writers last.
Never resume after such a failure. No metadata writer is open during
that verification. Death before rename leaves the slot occupied; after
rename the writer was already closed. Death after payload removal may
leave a reservation without its file. Preserve these states without
assuming a shutdown handler runs or inferring removal from a missing name.

This internal operation has no application caller, payload producer,
recovery, admission policy or record publication. It assumes cooperative
local processes, native unfiltered streams and the limits of ADR 0096.
Using further slots would require proving a continuous occupied prefix
across cleanup and recovery. No such use is authorized here.

## Measured boundaries

Keep target judgement with `ControlAccess` and binding checks with
`ControlFile`. `RegistrationSession` creates the project directory.
`ReservedProject` checks the expected path, creation mask and observed inode.
These boundaries remove the extra dependency on Core resolution and
keep the replacement operation below the complexity thresholds.
`RootFailure` has 19 incoming dependencies and three outgoing ones.
Separate exceptions for the same refusal would duplicate translation
and complicate cleanup precedence. Cache retains a finite CBO limit of
23 and removes it below 20. `NativeCall` gains three consumers (40 total):
slot inspection, project inspection and session-owned directory creation.
`InvalidLedger` still has 16 and gains transitive
paths. Neither has outgoing project dependencies. Keep ADR 0174's
ownership and removal conditions with measured shares 6.139942058 and
7.445171687, bounded at 6.139943 and 7.445172 respectively.

Registration introduces real readers of the inventory, its transitions
and the canonical encoding. The concrete Ledger and Inventory namespaces
now have 15 incoming / 14 outgoing and 11 incoming / 8 outgoing classes.
Merging physical registration into the detached inventory would mix
filesystem authority with pure derivation. An abstract inventory would
have one implementation and still need the same concrete rows. Retain
two warning-only distance ceilings at 15/29 and 11/19. Cache owns both:
reassess when integrating the multi-interval writer, remove each below
0.5 and review any increase in the interim.
