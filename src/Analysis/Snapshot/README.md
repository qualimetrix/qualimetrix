# Snapshot

`Analysis.Snapshot` owns the lifecycle of analysis observations. Its current
surface is internal. It has no filesystem access or cross-owner consumers.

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
