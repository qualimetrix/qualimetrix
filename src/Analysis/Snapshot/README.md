# Snapshot

## Subject and boundary

`Analysis.Snapshot` owns the lifecycle of analysis observations under
`src/Analysis/Snapshot/` and `tests/Analysis/Snapshot/`. The current policy
selects records for removal within one project. Root quota decisions are
outside this policy. Infrastructure owns physical storage, locking and CLI
delivery.

Private leaf; no external contract. There are no project dependencies,
extension registrations or composition bindings. Each invocation uses
local counters and returns a decision without modifying its input.

## Retention

`Retention/HistoryRetention` validates a single project's list of `HistoryEntry`
values across builds and returns publication orders for removal in ascending order.
The caller supplies a nonnegative Unix time in seconds. Orders are unique
positive integers within the project. Scope identities are opaque strings.

`HistoryCategory` distinguishes automatic publications, explicit creations
and pins. Pins survive every `HistoryAction` and consume no count allowance.

| Action | Removal rule                                                         |
| ------ | -------------------------------------------------------------------- |
| Trim   | Automatic entries beyond the newest five automatic entries per scope |
| Prune  | Unpinned entries beyond the newest five unpinned entries per scope   |
| Clear  | Every unpinned entry                                                 |
| Age    | Unpinned entries older than 30 days, strictly                        |

Publication order determines which entries count as newest. Age uses each
publication's own timestamp. After clock rollback even the highest order can
expire first. Future timestamps survive the age sweep.

## Test ownership and definition of done

`tests/Analysis/Snapshot/Unit/Retention/` covers all four actions, invalid
inventories, scope isolation and clock rollback. Run
`vendor/bin/phpunit tests/Analysis/Snapshot/Unit` and `composer selfcheck`
to verify behavior, registered test discovery and ownership. Changes must
preserve pins, input-order independence and idempotence at a fixed time.
