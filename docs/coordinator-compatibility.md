# Coordinator compatibility and Details

> The changes below are included in experimental release `2026.12.14.01`. See the [operator warning](../README.md) and [remediation record](../AUDIT_REMEDIATION.md). Dated test results below apply to their original milestones.

The source reader supports RAM checkpoints through version 9. Older readers reject newer authorization formats. Watchdog restart after daemon loss may recover intact recorded workers. Package replacement still requires verified shutdown. Keep the service and installed files together and avoid downgrading a running installation.

The service handshake captures a content fingerprint at startup, protocol revision 1, and supported action names. PHP readers compare it with the installed source. Missing handshake fields are treated as an older service. Status includes compatibility and the RAM refresh blocker; job-history and recovery endpoints return structured capability errors instead of forwarding unknown commands.

`php/coordinator-lifecycle.php` serializes lifecycle operations on a permanent RAM lock. For supported services, a RAM admission barrier stops new attempts while granted workers finish. A small `barrier` acknowledgment fences admission already in progress. Older services use a handshake if available and a status request only as a legacy fallback. Replacement requires committed attempt completion and empty recorded process groups, using PID start times to reject reused identities. It also checks legacy sends and worker entry points. Only the idle daemon receives TERM. Trusted queues, journal history, receipts, configuration, pauses and permanent locks survive a normal refresh.

The manifest serializes package changes across preflight, package manager and completion. Removal uses a persistent `removal` marker and clears it only after successful shutdown, cron refresh and package removal. An explicit install can reconcile that marker or a legacy empty file after confirming idle ownership. Activation requires an `installation` marker. Unrecognized owners block the change. Investigate the installer output before retrying.

The disks-mounted hook and migrator take a shared lock on the manifest's `install.lock` before checking maintenance. The worker retains the lock through recovery, including the boot delay. Ordinary cron application uses the same guard. The post-install hook uses a separate activation mode that requires the installation marker. The cron refresh commands close inherited descriptors before starting a service, so a long-lived daemon cannot keep the package or settings lock. A failed refresh returns its exit status from the mount hook even when a pending recovery can start independently.

The socket, reviews and worker state require root-owned protected directories. At idle upgrade, inspect any `snapsync-review.*/legacy` directory reported by the installer. Safe empty lock inodes are retained. Formerly writable commands and reviews cannot authorize new work. Old flash queue and cursor records move to `/tmp/zfs-snapsync-ops/legacy-review-required/`. Inspect these RAM records before reboot and review pending operations again. Keep legacy migration checkpoints and companion files for manual recovery.

Status returns bounded summaries with active work first, separate active and history cursors and paged failure review. Retirement is visible even when all tasks are deletions. Use Details for the full stage inventory. The journal publishes changes to identified entities for frequent progress and item updates. Graph changes still compare all entities. Replay checks hashes and ordering for both cases.

Snapshot Manager reads batch results from an atomic copy of committed journal state. If a submission holds the file lock, the daemon retries publication. After a same-boot restart it reconstructs retained batch results, including holds and snapshot creation. A cancellation stays in progress until outstanding item results have settled. Rebuilding the display cannot authorize or repeat a mutation.

For each snapshot creation, hold, release or rollback, the worker waits for the coordinator to record the intent and return authorization for that exact item. Creation requires an available name. The other actions check the live snapshot GUID and hold metadata. If the worker stops after authorization and before recording an outcome, inspect the snapshot and review the failed item before retrying. Deletion uses its own coordinator executor.

The coordinator owns local and SSH sends. The journal records each accepted schedule occurrence and retains that receipt through history pruning and same-boot restarts. The Bash queue adapter no longer advances a separate schedule cursor. It can forward manual requests to the coordinator and drain supported existing work. After a host reboot only the persistent settings and explicit pause decisions remain available to scheduling.

Old send records can be inspected, but they lack the coordinator receipt needed to retry them. Old clients that submit Retry receive HTTP 409 with guidance. Check the source and receiver, use reviewed recovery when available and resolve any outstanding interruption before submitting fresh work. Resume only removes the schedule pause. The legacy reader accepts SSH ports as decimal values from 1 to 65535. It can still decode spiped records for inspection. The plugin cannot use spiped to plan cleanup or start a transfer.

Legacy PHP and Bash writers share the send-state lock with Clear. Cancellation records the stop request under this lock, releases the lock for process shutdown, then checks that the job and its revision still match before recording the result. A failed write leaves the previous record in place. Legacy capacity checks require successful measurements from the intended destination and a saved job decision before scheduling any cleanup.

The settings readers interpret retention days and free-space targets in decimal. New retention windows must be positive and strictly increasing. Invalid shared settings suspend affected admission while status and cancellation remain available. Cleanup that depends on snapshot order requires a unique, positive, unsigned 64-bit creation transaction number for each snapshot in a dataset.

Pre-handshake services only recognize the persistent maintenance flag. Automatic watchdog handling reports that an explicit installation is required, because it cannot safely establish that older barrier without writing a persistent control decision. The plugin manifest extracts incoming lifecycle code into RAM and performs the explicit preflight before `upgradepkg`. A busy preflight leaves installed files intact. The installation hook and final handshake are separately checked, including package managers that ignore `doinst.sh` failures. Direct package-manager invocation cannot offer a before-replacement guarantee; use the plugin manifest.

Details shows up to seven replication stages or three Auto stages from recorded task phases and dependencies. Missing work is not success. Frozen membership supplies per-stage dataset counts, and each expanded stage returns at most 50 dataset rows with short explanations and attempt counts. Verification of the overall run remains part of the Verify stage. Source retention stays linked as a separate run. Older unsupported records retain their recorded metadata and history without fabricated stages.

Activity groups retirement inspection and deletion under Dataset retirement. An Auto run includes its policy decision and any recorded cleanup and creation. Details shows the recorded diagnostic when available. Use the returned log cursors in both directions. The byte limit can end a page before the row limit, so subtracting a fixed number of rows would skip entries.

Log and recovery panels render loading, ready, empty, unavailable, and error states. Unsupported actions stop retrying; transient failures offer an explicit retry. Existing content remains visible with a stale label. Request generations reject superseded responses, terminal job logs stop polling, and visibility/dialog state gates further polling. Stage nodes are retained to preserve expansion and focus.

## Historical validation

Run production-path fixtures only in disposable containers. The added tests are:

- `coordinator_compatibility.php`: missing handshake fields, actual older-service endpoints, active attempt draining, idle refresh, preserved RAM receipts and locks, serialized lifecycle, restart and hook failures.
- `lifecycle_ownership.php`: surviving pipeline children, reused start-time rejection, no worker signals, and unchanged queued history.
- `installation_compatibility.sh`: manifest preflight before replacement, ignored/failed/skipped hooks, and verified activation.
- `operation_stages.php`: successful, failed, canceled, waiting, retrying, manual/recovery, unsupported history, and 10,000-dataset pagination.
- `compatibility_browser.cjs`: 390-pixel layout, failed-stage expansion, dataset pages, unsupported/transient/stale log panels, explicit retry, terminal and closed-dialog polling.
- `coordinator_refresh_zfs.sh`: two unique file-backed disposable pools, a throttled real stream, a pending refresh, queued work, unchanged stream count and receiver GUID, stable receipts, and read-only `/boot`.

The real-pool run passed with syscall tracing: no flash-writing file calls after the read-only marker across 79,988 trace lines. Both test pools were removed and a subsequent pool listing was empty. Existing reliability, stage-one, workspace endpoint, recovery/workspace/layout/attention browser suites, PHP/Bash syntax, ShellCheck error checks, and temporary package-content verification also passed. Generated release artifacts were not updated.

## Installation retry fix (2026.09.23.02)

An explicit retry reuses an existing maintenance file only when its contents are exactly `installation`. It leaves that barrier in place throughout the repeated idle and ownership checks; active workers still prevent package replacement. Other maintenance owners remain blocked. Hook failures are recorded in RAM and watchdog checks during installation preserve their original reason. The manifest and hook merge stderr into stdout because Unraid forwards stdout to its installer display. Stage-specific failure messages identify the failing preflight or activation step.

The installation fixture separately captures stdout and stderr, exercises busy retries, skipped and failed hooks, real permission/migration/cron helpers, and successful retry without manually removing maintenance.

## Explicit activation (2026.09.23.03)

Plugin-managed updates pass `ZFSAS_DEFER_ACTIVATION=1` to `upgradepkg`, then invoke `post-install.sh` explicitly after package registration. A package manager that skips `doinst.sh` therefore still receives full activation. If it invokes the hook, the hook defers activation until replacement finishes. Direct package installs continue to invoke activation through `doinst.sh`. Final readiness and coordinator handshake verification remain mandatory. Fixtures cover both skipped and executed package hooks, exactly one activation, and failures in the explicit activation path.
