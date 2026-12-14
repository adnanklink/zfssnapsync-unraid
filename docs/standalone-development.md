# Standalone development status

The published `main` package **2026.12.14.01** is experimental. It includes
the [audit remediation](../AUDIT_REMEDIATION.md). See the [operator warning](../README.md)
before using the install URL.

## Implemented and published

ZFS SnapSync is published as the standalone `zfs.snapsync` plugin through the `main` manifest. It has independent configuration, runtime, service, cron, interface and update identities. It does not automatically import the original ZFS Auto Snapshot plugin's configuration or execution authority. The two plugins must not independently manage the same work; naming isolation is not shared resource coordination.

Native local replication supports manual sends, automatic schedules and Run all jobs now. Its phases capture membership, inspect destinations, register references, perform authorized cleanup, check measured space, transfer and verify every required child. Local reviewed recovery reuses original snapshots and validates receive/resume state. Per-job older-anchor cleanup is opt-in; source checkpoint retention follows verified local runs and requires review where applicable.

Deletion batches use coordinator-owned item execution. Non-delete batches use bounded workers with coordinator item authorization/results. Installation checks ownership before package replacement, blocks busy updates, and verifies explicit activation. The production workspace includes task navigation, guided setup, direct scoped job saves and reviewed snapshot actions.

Native SSH execution and recovery, shared cleanup, individual Auto operations,
conservative partial continuation and dataset retirement also shipped in
experimental builds. See the [changelog](../CHANGELOG.md) for version history.

## Audit fixes and remaining acceptance

This release changes destructive migration and cleanup decisions, binds
reviews to settings and identities, isolates broken jobs, limits status and
journal costs and restricts privileged storage. Review the migration checkpoint,
legacy queue handling and effective root permissions during an idle upgrade.
Use the [isolated test runner](../tests/README.md) for local verification.

Remaining gates are dedicated Unraid 6.12.0 and stable 7.x installation/reboot,
a separate Linux OpenZFS receiver, real-pool fault/scale testing, cross-host WebGUI
access and a 48-hour soak. Final publication must promote the exact accepted package
bytes for production. See the [host checklist](host-acceptance.md) and
[per-task readiness record](production-readiness.md).

Runtime histories and reviews remain in RAM. After reboot, manual work requires explicit recovery/review; exactly-once execution and reconstructed manual authority are not promised. Persistent pauses and migration recovery checkpoints remain separate.

Use the [README](../README.md) for installation and operation, the [implementation record](job-coordination-progress.md) for historical milestones, and the [reliability audit](reliability-audit.md) for recorded verification.
