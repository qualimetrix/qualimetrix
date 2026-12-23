# 0180. First publication

**Date:** 2026-12-23
**Status:** Accepted; input and admission timing superseded by [ADR 0181](0181-history-admission.md)

## Context

The kernel can create a committed name even when PHP reports failure.
Removing the stage or retrying after an ambiguous return can lose the
last copy or publish twice. The first writer needs to exercise the full
ordering before allowing any competing transaction or recovery.

## Decision

Keep all mutations with `RegistrationSession`. Only trusted test composition
can supply the policy; purity is a caller obligation. Accept one bounded
string on a disposable root with empty projects and no other work.
Retain the original writer barrier throughout. Require a clean catalog
unlock and close before the first byte. Seal and independently read back
the file outside the catalog lock. Rejoin using the original controls
and verify the exact ledger and stage before deciding admission.
Refuse any removals, including an empty peer directory.

Derive the private locator in `Publication::candidate()` from the
generation, claim, global order, publication second, observation stamp,
length and digest. The versioned LF framing excludes LF from every
field and reserves an empty pin for absence. Order distinguishes equal
bytes published in the same second. Keep the locator outside those bytes.
Physical identity remains a separate check. This defines no public ID.

Persist and verify the intent before attempting the exclusive link once.
The link commits the name. Require normal return, the original inode at
both names and fresh digest verification before removing the stage.
Only successful removal, close and a verified single committed link
permit the confirming ledger replacement. Require clean release and
the original process before returning the confirmed publication.

## Consequences

Any failure consumes the session. Preserve the proposed record and
native state independently of cleanup errors. Even a pending state
cannot disprove a commit. Never remove the committed name. A surviving
metadata stage during either replacement prevents both ordinary and
interrupted inspection. Preserve the root in that case. Before linking,
an installed intent alone also blocks both inspections. After linking,
ADR 0179 applies until confirmation. Ordinary observation resumes after
the confirming replacement.

Even an input error after registration can strand an empty stage and
block the disposable root. Before product use, validate caller inputs
before reserving and provide a verified abort for controlled failures.
The session trusts the admission adapter to derive the successor from
the current inventory. The journal checks transaction and candidate
identity; it does not independently reconstruct the entire decision.
Decoding checks the locator's representation and uniqueness. Any future
fixed reader must also verify its binding to the publication facts.

Cache owns the temporary overlap between this single transfer and
`PublicationLease`. They share the original barrier and catalog
reacquisition checks. Consolidate the full interval and cleanup protocol
before admitting concurrent publishers or ordinary retries.

The second digest holds the catalog lock, hence the 1 MiB ceiling.
The protocol requires the same ledger on reentry. A production writer
will need fresh admission against peer changes, explicit cleanup rights
and bounded recovery before relaxing either restriction.

The inventory owns the private locator because both the intent and
the committed record use the same validated fields. Cache keeps the
policy adapter at the session boundary and the ledger transitions in
the journal. The two namespace distance bounds from ADR 0179 still
hold. Both paths reuse the same integer, inode and hexadecimal checks
and the same private invalid-content outcome. Duplicating those checks
at publication would allow the writer and decoder to disagree. The
new transitive paths raise ClassRank shares to 5.031161911 for
`LedgerFields` (11 direct users) and 8.000474472 for `InvalidLedger`
(17 direct users). Cache keeps finite ceilings of 5.031162 and 8.000475,
reviews increases and removes each ceiling below five.
