# Snapshot

## Subject and boundary

`Analysis.Snapshot` owns the lifecycle of analysis observations under
`src/Analysis/Snapshot/` and `tests/Analysis/Snapshot/`. Retention acts on
one project's history. Admission applies project and root quotas together.
Infrastructure owns physical storage, locking and CLI delivery.

`Contract/Retention` exposes publication admission to Cache. History actions,
pressure selection and the common `Retention/Charge` base remain private.
`Contract/Capture` exposes the
observation assembler to Console and defines the installation evidence
required from Composer. No command or persistence format is registered.

## Detached observation

`Capture/ObservationAssembler` consumes Run's live evidence synchronously.
Before collection, `InstallSessionInterface::matchesProject()` checks the
identity of ProjectManifest's measured facts against the issuing reader.
The namespace source must have received that same object, even for an
absent manifest. A locator probe cannot establish this identity.
It checks the measured judgement, policy generation and installation binding,
then asks Architecture for an independent assignment against the recorded
installation. Sealing keeps only the answers required by graph spelling and
that independent pass. `ClosedInstall` supplies them to DependencyModel and
Architecture during replay. It requires exact spelling, question order
including configuration probes, and complete consumption of answers.

`InstallLimits` supplies **per-pass** allowances. With `E = maxEntries`
and `B = maxBytes`, installation evidence (including declaration events),
the spelling journal, roster, measured scope, graph replay, reference binding
and closed binding each get at most E charged entries and B charged bytes.
Seven further passes each have E/B: resolved document fingerprinting, CLI
suppressions, the resulting digest and displayed path exclusions, discovery,
collection, and the two scope reconstructions.
The schedule allows E paths. Distinct installation metadata and cumulative
cold parser input each have B bytes. Only cold parser input also has a
per-file cap. `InstallationLimit` distinguishes exhausted installation
allowances from a missing binding or unavailable evidence.

Together those counters allow up to 15E entries and 16B bytes of charged
work for an accepted attempt. They bound the recorded work, not PHP heap
or ordinary analysis. Retries can repeat attempt-local work. Installation,
CLI spelling and discovery counters span attempts. Architecture separately
limits its process cache to 1,024 slots of 4,096 string bytes each.
Physical path reservations scale with `PHP_MAXPATHLEN` (1,024 on the
development macOS build and 4,096 on Linux). Activation must measure the
combined cost on both platforms before choosing defaults. Include projects
under crowded parent directories: even with no declaration requests, a
cold vendor check charges the names listed in each ancestor directory.

`AnalysisObservation` holds the scope, physical roster and declaration sites,
original graph inputs, detached assignments and private replay evidence.
`hasReuseProof()` reports availability of evidence, without checking the
current filesystem. Do not expose paths from installation or selection
evidence in reports. `CaptureRefusal` leaves an already completed analysis
available to its caller. See [ADR 0165](../../../docs/adr/0165-detached-observation.md).

## Retention

`Retention/HistoryRetention` validates a single project's list of `HistoryEntry`
values across builds and returns publication orders for removal in ascending order.
The caller supplies a nonnegative Unix time in seconds. Orders are unique
positive integers within the project. Scope identities are opaque strings.

`HistoryCategory` distinguishes automatic publications, explicit creations
and pins. Pins survive every `HistoryAction` and do not count toward the
five-entry retention windows. They still consume admission capacity.

| Action | Removal rule                                                         |
| ------ | -------------------------------------------------------------------- |
| Trim   | Automatic entries beyond the newest five automatic entries per scope |
| Prune  | Unpinned entries beyond the newest five unpinned entries per scope   |
| Clear  | Every unpinned entry                                                 |
| Age    | Unpinned entries older than 30 days, strictly                        |

Publication order determines which entries count as newest. Age uses each
publication's own timestamp. After clock rollback even the highest order can
expire first. Future timestamps survive the age sweep.

## Admission under pressure

`Contract/Retention/AdmissionInterface::admit()` judges a sealed `Proposal`
against the `ProjectUsage` list and `Capacity/Limits`. The `History`
values carry publication order, scope, category and time across builds.
`Decision` copies each project key and order by value, preserving selection
order. Cache checks victim eligibility against the supplied ledger.
Before publication the writer must verify the live catalog and stage
under both locks.
The decision contains either a `Refusal`
with no removals or an ordered sequence of project keys and publication
orders plus the directories to reclaim. Execute removals only after a
confirmed publication under the same catalog lock. Recheck physical identities
before deletion. This policy performs no I/O.

`Retention/Admission/Admission` validates the entire inventory, proposal
order and combined byte totals before returning any refusal. `admit()` then
checks committed records alone against the maximum record size and all
project and root budgets. Only projects with records count as occupied;
each with explicit records or pins counts once toward protected directories.
Prior excess returns `Unreconciled` without selecting victims. The internal
`decide()` calculation skips this check. Both use the same queues and
selection rules, including empty directories and pending charges.

Each `Charge` consumes one entry and a positive byte count at both levels.
A `Record` contributes its length. Each other pending `Reservation`
contributes its maximum length until committed. Exclude the proposal's own
reservation. A committed record awaiting cleanup counts once; mark its
directory unreclaimable until cleanup finishes. Reconcile interrupted
maintenance before admission. Physical staging and turnover need separate
space beyond the steady `Budget` for each project and the root.

Explicit records and pins share protected limits for entries, bytes and
occupied projects. They are never pressure victims. `Pressure/Usage` checks
integer totals, `ProjectQueue` tracks automatic records by publication order,
and `Selection` credits each removal once in the following sequence:

1. Apply automatic trim to the publishing project on automatic publication.
2. Resolve remaining project pressure in increasing publication order.
3. Reclaim whole eligible foreign directories, empty first, then by the
   timestamp of their highest publication order, breaking ties by project key.
4. Resolve root pressure by comparing only the oldest remaining order of each
   project, by timestamp then bytewise key. A clock rollback cannot move a
   later record ahead of its own queue head.

Phase order takes precedence over publication order across phases. A trim in
one scope can precede removal of a lower order from another scope.

## Test ownership and definition of done

`tests/Analysis/Snapshot/Unit/Retention/` covers all four actions, invalid
inventories, scope isolation and clock rollback. Admission tests compare
the selection against an independent model that recounts surviving charges.
Refusals must leave both removal lists empty. `tests/Analysis/Snapshot/Integration/` exercises
capture, worker fallback and release of the accepted generation. Run
`vendor/bin/phpunit tests/Analysis/Snapshot` and `composer selfcheck`
to verify behavior, registered test discovery and ownership. Changes must
preserve pins, input-order independence and idempotence at a fixed time.
