# Candidate host acceptance

**Pending.** Use the exact new candidate package on dedicated test machines
with disposable datasets. The experimental build 2026.12.16.01 includes the
[audit fixes](../AUDIT_REMEDIATION.md). Main may publish explicitly labeled
experimental builds before qualification finishes. Production readiness
requires every gate below.

## Required environment record

Record SSH aliases/users (never credentials), Unraid 6.12.0 and the tested stable
7.x version, Linux receiver distribution, OpenZFS userland/kernel versions,
verified receiver host-key fingerprint, pool GUIDs and disposable dataset roots.
Confirm the client used for WebGUI testing is a different host. Record the package
SHA-256 and `verify-acceptance.py --digest` output before tests start.

The Linux receiver must have OpenZFS and key-based SSH access; do not install the
plugin on it. Use a compatible test image with ZFS userland for the `zfs` group.
The standard PHP/browser image intentionally does not contain ZFS userland.

## Execution and evidence

| Gate | Required evidence |
| --- | --- |
| Installation/lifecycle | Install through the plugin manifest on both Unraid versions. Verify activation, handshake and schedules. After cron restart, confirm a settings save and an idle package update can reacquire their locks. Try an update with active local and SSH work. Replacement must wait for verified shutdown. Kill the daemon with workers active, restart via watchdog, then reboot and verify fresh review and persistent pauses. |
| Removal and permissions | Attempt busy removal, failed package removal, idle removal and reinstall. Record effective flash mount options, directory and file modes and the real WebGUI PHP identity. Check as root, that identity and `nobody`. Verify authenticated reads, saves and cancellation work while an unprivileged user cannot replace directories, checkpoints, settings, reviews, locks or the socket, or submit directly. Record any unsupported mount behavior. |
| Dataset migration | Exercise parent binds and user-share aliases with real containers. Capture original file hashes, metadata, hardlinks, mounts, container IDs and restart policies. Interrupt a failed copy across reboot and verify the original remains available until verification succeeds. Verify maintenance defers the mount hook, a failed cron refresh outside maintenance still permits recovery, and the recovery delay blocks removal. Change a target identity during the delay. Exercise empty batches, failed starts, restored policies and a restore-only retry without repeating file work. |
| Local and SSH replication | Transfer and verify recursive members, incremental bases and received GUIDs. Interrupt a receive, review original work, retry only reviewed members and verify completed members are not retransmitted. Change receiver identity/host key and confirm fail-closed behavior. |
| Writable Restore | Restore a surviving backup to a new dataset. Compare contents and metadata, verify writability and confirm the backup stays read-only. Interrupt Restore and validate same-boot Retry. Repeat with reboot and confirm a fresh Restore uses a different new name and preserves the partial target. |
| Cleanup | Exercise source keep-3, paused receiver bases, holds, clones, active references, unavailable receivers and resume tokens. Exercise destination retention and opt-in pressure cleanup. Cancel selected/unselected shared owners and confirm one physical deletion has intact authority. Record exclusions and final GUID inventories. |
| Dataset retirement | Retire one dataset with local and SSH destinations; verify exact saved settings, destination-first deletion, holds/clones/other-job exclusions, explicit recovery abandonment, cancellation and changed identities. Disconnect the receiver and verify source history remains. Reboot and require a fresh review. |
| Replanning | Save settings after a verified Auto mutation, confirm completed identities remain and only eligible remaining work continues. Change a completed identity, schedule, manual authorization or uncertain outcome and confirm no automatic replay. |
| Faults/flash/scale | Exercise disconnects, daemon/worker loss, quota/freeing waits and stale reviews. Trace flash-write attempts during runtime work. Run 10,000-snapshot selection and real-pool work; record elapsed time, memory, polling latency and final inventories. |
| WebGUI | From another host, test authenticated routes, saves, status, menus, keyboard focus and narrow/light/dark layouts. Confirm stale/error responses preserve drafts and do not issue duplicate mutations. |
| Soak | Run configured Auto, local and SSH schedules for at least 172800 elapsed seconds. Include successful cleanup, idle periods and planned faults/recovery. Record start/end times, observed runs, failures, process/RAM/journal growth, flash tracing and final integrity checks. Waiting 48 hours without exercising and verifying work does not satisfy this gate. |

Run `python3 tests/run.py ci` and `python3 tests/run.py flash` for the final inputs.
On the dedicated ZFS host only, set `ZFSAS_DISPOSABLE_POOL_TEST=1`, select the
compatible image via `SNAPSYNC_TEST_IMAGE`, and set `ZFSAS_POOL_FIXTURE_ROOT` to
an existing absolute scratch directory before `python3 tests/run.py zfs`. Each
suite mounts its unique scratch directory at the same host/container path.
Retain failed fixture paths and pool GUIDs; inspect ownership before cleanup.
Never remove an unfamiliar pool merely because its name resembles a test pool.

Record failures and fixes rather than resetting evidence to hide them. A source,
test, packaging or version change invalidates the prior acceptance input digest;
repeat affected checks and establish acceptance for the final candidate.

## Evidence format

Use [the verifier](../scripts/verify-acceptance.py) against the exact candidate.
The versioned JSON report in `docs/releases/<VERSION>.json` needs the matching
`version`, `inputDigest`, `packageSha256`, `status` set to `passed` and the
following two maps.

- `platforms` has entries `unraidMinimum`, `unraidCurrent` and `linuxReceiver`.
  Each records `status` set to `passed` and the tested `version` string. Use
  `6.12.0`, the actual stable `7.x.y` version and the tested Linux receiver version.
- `checks` has one entry per gate in the table below. Each entry records
  `status` set to `passed`, a distinct repository-relative JSON `evidence` path
  and that file's `sha256`. The `soak` entry also needs measured `seconds`.
  Every evidence file carries the matching `inputDigest`.

| Gate | Required runner group or host scenario keys |
| --- | --- |
| `ci` | Runner group `ci` |
| `flash` | Runner group `flash` |
| `local-zfs` | Runner group `zfs` |
| `ssh-zfs` | `recursive`, `incremental`, `disconnect-resume`, `changed-receiver`, `restore-content`, `interrupted-restore` |
| `cleanup` | `source-retention`, `destination-retention`, `holds-clones`, `shared-cancel`, `retirement`, `offline-receiver` |
| `replanning` | `partial-auto`, `identity-change`, `uncertain-result`, `schedule-change` |
| `lifecycle` | `install`, `busy-upgrade`, `daemon-loss`, `reboot-pause`, `remove-reinstall`, `failed-copy-reboot`, `service-restore`, `account-permissions` |
| `scale` | `snapshot-selection`, `active-behind-history`, `cancellation`, `memory-latency` |
| `webgui` | `external-auth`, `settings`, `keyboard`, `responsive-themes`, `stale-retry` |
| `soak` | `idle`, `planned-fault`, `recovery`, `flash-trace`, `final-integrity` |

For runner groups retain unfiltered `results.json` and all original logs
together in their own directory. The verifier checks the immutable image ID,
ordered commands and profiles, positive durations, zero exit codes and unique
nonempty logs against their hashes. Each must include success output with
zero skips and zero unexpected PHP diagnostics.

For each host gate record `gate`, `packageSha256`, a named `reviewer` and
`platforms` mapping the same platform keys directly to the version strings
in the report. In `scenarios`, each key maps to an object with `status` set
to `passed` and a nonempty `observed` description of the actual result.
Record the supporting traces and inventories for review. The scale document
also needs an integer `snapshots` count of at least 10,000. Include cancellation
of a still-active job older than the recent history page.

### Soak measurements

Record ordered `samples` at the start, at least hourly and at the end.
All fields are nonnegative integers. Use positive Unix `epoch` timestamps in
seconds with gaps of 1 through 3,600 seconds. The final timestamp minus the
first must equal `checks.soak.seconds` and cover at least 172,800 seconds.

- Record positive `rssBytes` and `processes`, plus `journalBytes`. Describe the
  monitored process set and review memory growth and polling latency.
- Trace runtime writes to boot flash continuously. `flashWrites` must be zero
  at every sample. Exercise explicit persistent settings changes separately.
  Record `unresolvedFailures` at every sample and finish at zero.
- Count successful work cumulatively in `auto`, `local`, `ssh`, `cleanup`
  and `recoveries`. Every counter must advance over the run and never decrease.
- In `finalInventories`, record `source`, `local` and `ssh`. Each needs a
  positive integer `expected`, the same integer `verified` and a `guidDigest`
  containing the lowercase SHA-256 of the verified GUID inventory. Preserve
  the inventory and its ordering method for independent checking.

## Promotion

Keep test evidence in repository-relative files with SHA-256 hashes. Populate the
versioned acceptance record described in [production readiness](production-readiness.md)
only after every required gate passes. Verify the candidate package content and
acceptance record, require the repository's `tests` and `package` checks on main,
and promote the exact accepted package bytes. Keep generated release artifacts
in a separate commit from source/documentation. Do not rebuild after acceptance
and substitute different bytes under the same evidence.
