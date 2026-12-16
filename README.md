# ZFS SnapSync for Unraid

![ZFS SnapSync — Snapshots. In sync.](source/usr/local/emhttp/plugins/zfs.snapsync/images/zfs-snapsync-wordmark.png)

Manage snapshots, replicate datasets, and follow storage operations from one Unraid WebGUI. ZFS SnapSync brings scheduled snapshots, retention cleanup, local replication, snapshot browsing, and dataset migration into a shared workspace.

**Published experimental release `2026.12.16.01` · Requires Unraid 6.12.0 or newer**

> **Risk of data loss in older builds, including 2026.11.20.04.** Migration recovery can remove the original after a failed copy. Auto cleanup can delete history on unselected child datasets, and retirement can delete more snapshots than displayed. Avoid Dataset Migrator and automatic recovery, live Auto runs and retirement deletion on valuable pools. Auto runs combine creation with cleanup. Keep an independent backup and test restoring it.
>
> **If a migration is pending**, preserve the original folder (including any `.__migration_tmp__.*` copy), the destination and the entire `/boot/config/plugins/zfs.snapsync/dataset_migrator/` directory independently before rebooting, updating or retrying. The boot hook can start recovery automatically. Leave the checkpoint intact. Either copy may be incomplete.
>
> You use SnapSync at your own risk. It is provided “as is,” without warranty. To the extent permitted by applicable law, the authors and contributors are not liable for data loss or corruption arising from its use. See the [MIT License](LICENSE).

This experimental release includes safeguards for migration, cleanup and retirement. See the [remediation record](AUDIT_REMEDIATION.md) for the changes. Use disposable data for testing. [Dedicated-host testing](docs/host-acceptance.md) and the 48-hour soak are still pending.

## Install and update

In **Plugins → Install Plugin**, paste this URL:

```text
https://raw.githubusercontent.com/adnanklink/zfssnapsync-unraid/main/dist/zfs.snapsync.plg
```

Open **Settings → ZFS SnapSync** after installation. Future builds appear through **Plugins → Check for Updates**. The install and update manifest now tracks `main`; this remains a development release with the limitations listed below. Existing SnapSync testing-channel clients receive an update that switches them to `main`. This manifest installs the standalone `zfs.snapsync` plugin.

Stop snapshot, replication, and migration work before installing or updating. If you have ZFS Auto Snapshot installed, disable its schedules and stop its workers before using SnapSync on the same datasets. The plugins have separate configuration and do not coordinate their operations. SnapSync does not import the other plugin's settings, queues, or approvals, and installing it does not remove the other plugin.

## Get started

1. Open **Automatic snapshots → Set up automatic snapshots**.
2. In **Choose data**, select a test dataset and review its pool free-space target.
3. In **Schedule & history**, choose when to run and how much history to retain. Expand **Advanced: naming and Dry Run** if you want to inspect planned actions before making changes.
4. Review the settings and choose **Save automation**. Use **Run now** or wait for the first scheduled occurrence.
5. Follow the run in **Activity**, then browse its snapshots under **Snapshots**.
6. To test backup copies, open **Backup copies → Add job**. Choose a source and disposable destination, review the schedule and history settings, and choose **Create job**. **Run all jobs now** requests the eligible saved jobs.

After setup, Automatic snapshots shows four summaries: **Data**, **Schedule**, **History to keep**, and **Advanced**. Choose **Edit** beside a section to see its fields directly, then **Save automation** or **Cancel**. There is no extra dropdown inside these section editors.

New installations start with no Auto Snapshot datasets selected and its schedule disabled. Save or discard pending settings before Run Now. Dry Run applies to Auto Snapshot; it is not a global simulation mode for replication or migration.

## The workspace

| Section | What you can do |
| --- | --- |
| **Overview** | See snapshot and backup configuration, upcoming schedules, current work, and reported failures. |
| **Automatic snapshots** | Set up scheduled snapshots, then edit data selection, timing, history, or advanced settings. |
| **Snapshots** | Browse and filter snapshots, take a snapshot, restore an earlier version, or review protection and cleanup actions. |
| **Backup copies** | Create and edit jobs, manage shared backup settings, pause/resume schedules, and run saved jobs. |
| **Activity** | Follow running work, dependency waits, failures, cancellation, and available recovery actions. |
| **Settings** | Change the optional Unraid navigation tab, preview dataset migrations, and download diagnostics. |
| **Help** | Find guidance and support links. |

Activity shows native replication phases and, for new transfers, estimated stream progress, bytes sent, and sampled send speed. Percentages are estimates for the reported transfer, not an overall recursive-job completion guarantee; receiver verification still determines success. Older workers and network paths may provide fewer metrics.

In **Activity**, filter by **Automatic snapshots** or **Dataset retirement** to follow those operations. For an Auto run, open **Details → Stages → Evaluate snapshot policy** to see what ran. SnapSync allows 60 seconds to list snapshots and retries once on timeout. If both attempts time out during the initial scan, it skips that dataset and continues with the others. The stage lists the affected datasets and reasons for up to 100 inventory failures. Check the job log for additional details. On a failure, check the recorded diagnostic in **Details**. Use **Older entries** and **Newer entries** in the job log to move through long output. The number of entries on a page depends on their size.

The interface adapts to light and dark Unraid themes and smaller screens. Runtime views describe the current boot, not a permanent historical ledger.

## Screenshots

Captured from the **2026.09.26.02 production interface** using demo datasets and operation records, without the surrounding Unraid navigation. These illustrate the UI, not a live server’s status. [Capture details and refresh instructions](docs/screenshots/README.md).

**Overview** — snapshot and backup tasks, schedules, and recent work.

![SnapSync Overview with automatic snapshot and backup copy summaries](docs/screenshots/overview.png)

<details>
<summary>Automatic snapshots: saved settings and direct section editing</summary>

The configured view groups settings into four sections. Select **Edit** to work on one section at a time.

![Automatic snapshots with Data, Schedule, History to keep, and Advanced summaries](docs/screenshots/automation.png)

**History to keep** displays its age-window fields immediately.

![History to keep editor with all three retention fields visible](docs/screenshots/automation-history.png)

**Advanced** displays the snapshot prefix and Dry Run setting immediately.

![Advanced editor with snapshot prefix and Dry Run controls visible](docs/screenshots/automation-advanced.png)

</details>

<details>
<summary>Snapshot browsing and selection</summary>

Dataset selection, snapshot search, and origin sit together. **Take snapshot** and **Preview cleanup** open their options below the action buttons. The list and pagination remain together.

![Snapshot viewer with aligned dataset actions and pagination](docs/screenshots/snapshots.png)

Selecting snapshots reveals the contextual action bar. **Select all matching** captures the current matching set across pages.

![Snapshot viewer with selected snapshots and contextual protection and deletion controls](docs/screenshots/snapshots-selected.png)

</details>

<details>
<summary>Backup copies: guided setup in the dark theme</summary>

Create a job through **Source & destination → Schedule & history → Review**. Choose **Create job** to save it directly.

![Dark-theme backup job setup with source and destination fields](docs/screenshots/replication-dark.png)

</details>

Select **Overview → Needs attention → Review failures** to see failures across retained history for this boot. Open **Details** on a row and use **Next failure** to continue through the list. When the coordinator records that recovery resolved every failed step and no recovery remains outstanding, Activity labels the historical row **Failed · recovered** and removes its alert automatically. Partial recoveries and unrelated failures stay in the list. Select **Recovered or dismissed** in Activity to revisit reviewed alerts. Recovery still requires a separate review and approval.

In **Needs attention**, open an alert and choose **Dismiss from Needs attention** to acknowledge it. Its failed/recovery record and snapshot protections remain intact in Activity, where **Restore to Needs attention** reverses dismissal. Changed failures appear again. Dismissals stay in RAM for the current boot.

## Snapshots and retention

Select each dataset explicitly, including each child you want to protect. Auto Snapshot creates and cleans up snapshots on those exact datasets. It evaluates each dataset's managed snapshots in ZFS creation transaction order and protects its newest point. Zero Written alone never overrides normal retention. The default windows are shown below.

| Snapshot age | Normal retention |
| --- | --- |
| Up to 14 days | Keep every snapshot. |
| After 14 days, through 30 days | Keep one per day. |
| After 30 days, through 183 days | Keep one per week. |
| Older than 183 days | Eligible for cleanup, subject to protection checks. |

Enter the three windows as increasing whole numbers from 1 to 36,500 days. Days are decimal, so `010` means ten days. This also applies when editing backup retention. Existing backup settings with zero-day windows can still be read.

Automatic cleanup uses managed snapshot prefixes and excludes protected snapshots. Holds, clones, replication references and incomplete metadata can prevent deletion. If ZFS reports missing, repeated or invalid creation transaction numbers within one dataset, SnapSync stops planning cleanup for that history. Refresh the inventory and investigate the metadata before retrying.

Enter Auto and backup free-space targets as whole decimal numbers with a binary unit (`K`, `M`, `G` or `T`). For example, `010G` and `10G` both mean 10 GiB.

**Free-space cleanup can delete snapshots inside the normal retention windows.** A positive Auto target allows older eligible managed points to be removed, including on another selected dataset with a positive target when it can relieve the same pool or quota constraint. Set a dataset's target to `0G` to exclude it from this cleanup. Age-based retention still applies. Backup jobs have their own space policy.

Check Activity for coverage. If only some selected datasets get verified snapshots, the run reports **Partial coverage**. A live run with no verified coverage fails. Review missing datasets, inventory errors and space constraints before relying on a run. Dry Run is a preview.

Resolve conflicts with local backup destinations explicitly. A conflicting saved selection stays visible until you change it or the job. An independent SSH receiver can use the same name. Workers check the actual receiver identity, including SSH connections back to the local pool.

### Browse and review actions

Snapshot Manager works on one dataset at a time, with search, filters, and pagination. It supports large inventories and selections across pages. **Select all matching** captures a fixed set of snapshot identities; snapshots created afterward do not join that selection.

- Bulk Delete, Add plugin hold, and Release plugin hold require review of the selected snapshots. External holds cannot be released by SnapSync.
- The per-row **Actions** menu contains **Send**, **Restore**, and **Rollback**. Send makes a read-only backup; Restore creates a new writable dataset. Rollback refuses to remove newer, unselected snapshots.
- Cleanup previews make no changes, expire after five minutes, and bind approval to exact names and GUIDs. Changed configuration or identities require review or cause items to be skipped.
- Explicit requests contain at most 500 identities, and batches execute in chunks of at most 50. Failed-only retry opens a fresh review.

If **Take snapshot** fails, refresh the inventory before retrying. Retry checks that the original name is still available and asks you to approve it again. If the name now exists, inspect that snapshot first. Choose a different name for a new snapshot.

If SnapSync cannot verify a snapshot's identity or read all its holds, it stops that item. Refresh the inventory and check the hold tags before retrying. A failed inspection leaves the hold state unconfirmed.

**Used** and **Written** are different ZFS measurements. Zero does not mean a snapshot is empty, and Written totals do not predict how much space deletion will reclaim.

## Stop managing a dataset and remove its history

In **Snapshots**, choose the dataset, then **Stop automation and clean up…**.
Review the Auto Snapshot selection and backup jobs to remove. **Stop automation**
removes those selections and the retired jobs' schedules, cleanup policies and
source retention approvals. This step leaves snapshots intact. Runs belonging
entirely to that scope are canceled and shutdown is verified. Mixed-scope work must
finish or be canceled separately in Activity. Resolve recursive jobs separately.

Review the source and destinations, then choose **Delete N snapshots**. SnapSync
history starts selected by its known naming prefixes where eligible. Review legacy
names carefully. Other snapshots start unselected. The review fixes exclusions across
all pages and binds your changes to the displayed count. An expiring protection
cannot add an item. Refresh the review if eligibility changes. Approval expires
after five minutes. Dataset contents and child
datasets remain intact. Destination snapshots are deleted first; a destination
failure prevents source deletion and leaves automation stopped.

Holds, clones, other jobs and interrupted receives remain protected. The review
explains SnapSync versus external holds when their tags are available. Release a
SnapSync hold separately through **Protection → Release plugin hold** on that host;
external holds belong to their owning tool. Explicitly abandoning recovery is offered
only for fully stopped operations belonging solely to the reviewed retired jobs.
It does not discard a receiver's unresolved receive token or another job's protection.

If a job was already removed, expand **Job already removed? Add its destination**
and explicitly select local or SSH transport and the destination dataset. After a
reboot, inspect again and reselect destinations: retirement reviews and deletion
authority live in RAM. Closing the dialog never restores stopped automation.

![Dataset cleanup review (demo)](docs/screenshots/retirement-review-light-1440.png)

## Backup copies and replication

A backup job specifies a source, destination, schedule, whether to include child datasets, and a destination free-space target. In **Backup copies**, choose **Add job**, complete the three setup steps, and choose **Create job**. For an existing job, choose **Edit**, select a section, then **Save job**. There is no second page-level save. **Cancel** preserves the saved job and asks before discarding changes.

**Shared backup settings** has **History**, **Connection**, and **Performance** tabs with its own **Save shared settings** action. These settings apply to all jobs. SSH connection setup opened from a job returns to the preserved job draft after saving; it does not create or save that job. A job save does not apply unrelated shared-setting drafts.

**Run all jobs now** reports accepted, already active and blocked jobs. If none can run, check the message for pauses, configuration errors or required recovery. Each row’s **Actions** menu contains schedule pause/resume, applicable recovery review, and removal. Monitor execution in **Activity**.

Local and SSH scheduled jobs and configured-job Run Now use coordinator-owned preparation, cleanup, space checks, transfer, and verification. Recursive membership is captured for the run, and every expected child must report verified success before the run completes. Snapshot Manager also supports explicit local sends and validated Retry of interrupted receives.

Open a job’s **Details** for its outcome, source and destination, and available actions. **Stages** shows the recorded checklist for automatic snapshots and replication. Expand a stage for dataset results and attempt counts, in pages of up to 50 datasets. Failed stages open first. **Log** opens the selected run’s entries when available. Choose the shared log to see other jobs in that category. Older attempts may lack recorded ZFS diagnostics. Linked source-retention cleanup has its own operation.

For an unfinished local or SSH receive, choose **Review recovery** in Details or in its saved Backup copies row’s Actions menu. Review the original snapshots and unavailable members, then choose **Retry reviewed datasets** within five minutes. Recovery validates dataset/snapshot identities, bases and resume state again before sending. It finishes eligible original work without creating fresh snapshots or granting cleanup authority; completed snapshots are verified without retransmission. The normal schedule and any persistent pause remain unchanged. Run Now starts new work and cannot substitute for this review.

Reviews are stored in RAM. After reboot, a fresh explicit review can inspect current interrupted receives, but missing history does not authorize retrying other snapshots. Configuration or identity changes require another review. SnapSync never automatically discards an interrupted receive or forces receiver rollback.

Older queue records lack the evidence required for **Retry**. Keep the failure details and check the source snapshots and receiver for interrupted work. Use **Review recovery** when available. If no recovery is pending, start a new operation in **Backup copies** or **Snapshots**. Resuming a schedule leaves the old run canceled.

Replication checkpoints use a separate prefix from Auto Snapshot. The defaults are `snapsync-auto-` and `snapsync-send-`. Prefixes must differ and neither may begin with the other. Changing a prefix does not rename or delete existing snapshots.

SnapSync verifies destination identity, snapshot GUIDs, incremental bases, and resume targets. It does not automatically destroy a destination or force receive rollback to make a transfer succeed. An existing receiver without a suitable base requires explicit resolution.

SSH receivers require ordinary Linux OpenZFS and working key-based SSH access with a trusted host key. The receiver helper runs temporarily. Each operation binds the verified host key, pool identity and boot identity. Changed or unavailable receiver identity blocks mutation. Cancel remains pending until remote shutdown is verified. The incomplete spiped transport remains hidden from the WebGUI and cannot be activated. Review any legacy spiped configuration before switching to a supported transport.

### Backup protection and writable restores

Backup sends set the destination dataset to `readonly=on`. Native local sends also protect existing receivers before transfer and verify the property at completion, including already-received retries. Scheduled recovery retries remain backup operations. Network backup receive commands request the same read-only property. This applies when work runs, not as an installation-time sweep of existing datasets. It does not undo existing receiver divergence.

In Snapshot Manager, **Send** creates a protected backup. **Restore** sends the selected snapshot to a **new writable dataset** below an existing parent. Choose the snapshot on the surviving backup. The original source need not exist. Restore does not replace an existing dataset, change the backup's properties, or recursively restore child datasets. Retry preserves the original backup/restore purpose. Receives remain unmounted (`-u`). Mount a restored dataset at the intended path when ready to activate it. Restore handles one snapshot at a time.

### Source snapshot retention

New local and SSH jobs default to **Keep latest 3** source checkpoints per job and dataset. Choose **Keep all** or a count from 1–1,000 in **Edit → History → Edit**, under **Source snapshots**. Existing jobs remain on Keep all until explicitly enabled. A new job with no existing owned checkpoints can be saved directly; an existing checkpoint backlog requires **Review source snapshots → Use this retention policy**, followed by **Create job** or **Save job** within five minutes. Reducing the count or expanding an existing authorization also requires review.

Source cleanup runs only after the entire replication run succeeds, including every recursive member. Activity shows a separate **Source cleanup** operation linked to the completed replication, with deleted/skipped counts and protection reasons. Cleanup failure does not repeat or undo a successful transfer. Saving a policy does not immediately delete snapshots.

Cleanup uses SnapSync creation properties and dataset/snapshot GUIDs, never a prefix alone. It preserves the newest requested count, the verified checkpoint, incremental bases for all configured receivers (including paused jobs), active/recovery references, ZFS holds, and clones. These protections may retain more than the configured count. Unknown metadata, unavailable or unverified receivers, and unresolved resume tokens defer affected cleanup. New recursive members require review before source cleanup gains authority over them.

Older checkpoints from unsuccessful transfers may be removed once a newer checkpoint is fully verified, unless recovery or another protection still needs them. Untagged snapshots and snapshots made by other tools remain unmanaged. If an external script needs a SnapSync-created checkpoint, place a ZFS hold on it; SnapSync cannot discover an arbitrary script's future intentions.

Source cleanup currently applies to native local and SSH configured jobs, including Run Now. Snapshot Manager manual sends do not grant source cleanup authority. Review manifests, deletion results and pending cleanup live in RAM. Reboot discards them; cleanup requires a new successful replication and fresh inspection. The saved retention policy survives reboot.

### Optional low-space anchor cleanup

Local and SSH jobs default to **Preserve retained snapshots**. You can enable **Delete older retained snapshots when space is needed** for an individual job. Saving that choice authorizes future automatic removal of older daily/weekly restore points when ordinary retention cannot provide enough space.

This policy:

- Preserves every snapshot in the keep-all window, the newest checkpoint, required replication references, held snapshots, and clones.
- Considers only that job's snapshots on the exact receiving dataset. Recursive children are evaluated individually.
- Deletes eligible anchors oldest first, one at a time, and checks measured space after each deletion.
- Stops when space is sufficient or fails with a space reason when protected history or quotas prevent progress.

Space approval requires the stream estimate plus the greater of the configured free-space target, 16 MiB, or 5% of the estimate. Estimated reclaimable bytes never substitute for measuring available space. When ZFS returns an unusable resume estimate, SnapSync reads the remaining source stream and counts its bytes. This can add source I/O. Activity shows the measurement, and the job log records the count. The receiver's saved progress stays in place during the check.

The opt-in applies to local and SSH scheduled jobs and configured-job Run Now. It grants no cleanup authority to Snapshot Manager manual sends.

## Scheduling and cancellation

Auto Details shows recorded policy evaluation, cleanup and snapshot creation. Each live mutation has its own coordinator task. A saved configuration change can continue eligible automatic work only after shutdown is verified and completed snapshot identities remain valid; completed mutations are retained. Changed schedules, manual work and uncertain mutation outcomes require a fresh decision.

Auto Snapshot offers interval, daily, weekly, and custom five-field cron schedules. Replication offers its configured intervals and daily/weekly start-time controls, using the host timezone.

New elapsed intervals start one interval after Save. New, converted or changed calendars first run at the next matching time strictly after Save. Unrelated edits, Run Now and completion times preserve the cadence. Existing schedule formats preserve their timing until explicitly converted. Missed scheduled occurrences coalesce into one latest catch-up. A job cannot overlap its own active run. Exhausted retries leave the occurrence accepted so it is not immediately recreated.

Canceling an automatic or configured replication run persistently pauses its schedule until **Resume**. The cancellation decision is saved before workers are signaled. Activity distinguishes that committed decision from verified worker shutdown. A snapshot already deleted before cancellation cannot be restored by canceling the run.

Settings saves check the revision you reviewed. If another page changed it, reload before saving. An interrupted two-file retirement save must finish or be repaired before dependent work can proceed. A malformed job blocks that job. Invalid shared retention or worker limits suspend new work that depends on them. You can still inspect and cancel active runs. Correct the reported settings and check the next planned occurrence. The UI reports configuration-save success separately from scheduler-application success. Check cron errors even after a successful save.

## Coordinator updates

Installation checks for active work before replacing package files. If a transfer, pipeline child, or unverified owner remains, the installed release stays intact and the update reports that it must be retried after work finishes. Updates do not cancel transfers to load newer code.

The coordinator reports its running build, protocol and supported actions. One root watchdog blocks new attempts when a supported service needs refresh, lets existing attempts finish, verifies complete process groups, then restarts it. Queued work retains its identity and goes through normal admission checks. Normal restarts preserve history, command receipts, pauses, configuration and permanent lock files.

Automatic refresh uses RAM. Explicit installation and removal use a persistent `maintenance` file containing `installation` or `removal`. Removal stops if shutdown, cron refresh or package removal fails. Retry through the plugin installer once idle. It recognizes interrupted removal and older empty markers after ownership checks. Leave unfamiliar markers in place for investigation.

Finish interrupted package changes before starting a migration. While maintenance is active, the disks-mounted hook leaves schedules and pending migration recovery alone. A running migration, including the boot delay, blocks package replacement and removal. Outside maintenance, a scheduler refresh failure is reported separately and pending recovery can still start. Check migration status before retrying.

Authoritative files and the control socket require protected root-owned storage. Installation checks effective flash permissions. Inspect any reported `snapsync-review.*/legacy` directories and `/tmp/zfs-snapsync-ops/legacy-review-required/` **before reboot**. Older writable runtime records and legacy queue files are retained in RAM for inspection. Obtain fresh approval for pending actions. Keep any legacy migration checkpoint and companion files together.

Older coordinators without the handshake require an explicit installation retry when idle. Details and recovery explain unavailable capabilities immediately. Transient loading failures offer **Retry loading**, and previously loaded content is labeled stale. Status and log GET requests never start or refresh the service. Completed job logs, closed dialogs, and hidden pages stop polling.

Installation separately verifies the hook and the new service handshake. An installed package with failed runtime activation is reported as a failure, with the coordinator log explaining the blocker. Direct `upgradepkg` bypasses the manifest's before-replacement check; use the plugin installer for guarded updates.

## Runtime state and recovery

Recurring queues, progress, reviews, batch manifests and coordinator history live in RAM. History normally retains up to 1,000 settled runs within 30 days. Active work and evidence needed for recovery or unfinished cleanup can stay longer. Compact command receipts survive for the boot. Boot flash stores configuration, explicit decisions such as Cancel/Resume, and essential migration recovery checkpoints.

| Event | What to expect |
| --- | --- |
| Coordinator restart in the same boot | RAM records can be recovered after old worker shutdown is verified. |
| Host reboot or power loss | Runtime history is lost. Automatic work plans again from current configuration and ZFS metadata. |
| Interrupted manual send | Explicit recovery review and validated Retry are required; it is not automatically resumed after reboot. |
| Interrupted writable Restore | In the same boot, use Retry if offered with the original history and unchanged settings. After reboot, preserve the partial target and start a fresh Restore to a different new dataset. |
| Interrupted snapshot batch | During the same boot, the coordinator rebuilds the displayed item results from its journal. Check any item flagged for review. After reboot, inspect current snapshots and review a new selection. |
| Saved schedule pause | Remains paused across reboot until Resume. |

Exactly-once scheduling across reboot is not guaranteed. Discovered snapshots or resume tokens do not recreate manual execution approval.

Automatic snapshot Job logs include stdout and stderr captured per attempt in RAM (up to 64 KiB retained, with Details showing the latest 12 KiB per attempt). The shared Auto log shows the latest category summary. Captured output follows attempt-history retention and disappears on reboot. Jobs run before this capture was introduced cannot recover their discarded worker output.

## Dataset Migrator

**Settings → Dataset Migrator** turns top-level folders into child datasets. For example, separate application folders in an `appdata` dataset can become datasets with independent snapshot histories.

Use only disposable data during qualification. A working Docker service and rsync are required, even if no containers use the folders. Stop external writers, mover activity and watchdogs that could restart containers. Keep them stopped through recovery. Allow room for both copies.

1. Follow **Select data → Review → Run**. Check the parent, eligible folders, container mounts and restart policies. If a size is **Unavailable**, check folder access and preview again. Start is disabled until all eligible folders can be measured and the container inspection succeeds. Changes to the reviewed plan require another preview.
2. The worker records the restart policy and stops only the reviewed container IDs for the batch. It renames the original folder with a `.__migration_tmp__.*` suffix, checks the new child dataset and mount, copies data and verifies checksums, metadata and file manifests before removing the preserved source. It can wait for space. It never recursively destroys a dataset to undo a failed creation.
3. Completion also requires restoration of the affected services and restart policies. A failed restart can leave a service-only checkpoint. Recovery retries restoration without copying the data again. Preview any remaining folders after recovery.

**Monitor migration** shows the current step and recent worker log. Overall progress weights each folder equally and stays below 100% until service restoration succeeds. If startup cannot be confirmed, check this view before trying again. After completion, choose **Back to selection** to review another dataset.

**On interruption**, preserve both copies and the checkpoint before any reboot or retry. Inspect `/var/log/zfs_snapsync_migrate_datasets.log` and the migration status. A pending checkpoint blocks new migrations and appears in Activity and Dataset Migrator even after the in-memory status is lost. The file `/boot/config/plugins/zfs.snapsync/dataset_migrator/recovery.env` contains version 3 JSON despite its name. Never source it as shell code. Legacy, untrusted or ambiguous state requires manual review.

The disks-mounted hook starts pending recovery with a default 900-second delay. The worker rechecks the parent and relevant folder, mount, target and container identities after waiting. A resumed copy fills missing files and verifies both trees. Conflicting files, uncertain ownership or interrupted source removal require inspection. Do not assume that the temporary source or destination alone is complete.

## Testing and known limitations

Earlier testing builds passed reliability and stage-one suites, actual PHP endpoint checks, browser tests, PHP/Bash checks, ShellCheck, and package-content verification. Disposable ZFS pools have exercised transfers, cancellation and resume, low-space prerequisite cleanup, and retained-anchor deletion. Pressure fault tests cover interrupted journals, stale workers, chunk boundaries, configuration changes, cancellation between deletions, and space recovery.

The traced native anchor-cleanup fixture ran with `/boot` read-only and recorded no file-write opens or path-metadata mutation attempts on boot flash. This is scoped evidence, not verification of every plugin path.

The test suite includes isolated fixtures for migration faults, SSH ownership, shared cleanup, Auto coverage, partial continuation, daemon loss and 30,000-task status and journal behavior. Remaining gates include dedicated Unraid 6.12.0 and stable 7.x installation and reboot tests, a separate Linux OpenZFS receiver, real-pool fault and scale checks, external WebGUI access and a 48-hour soak. See [production readiness](docs/production-readiness.md).

For initial host testing, use disposable source and destination datasets. Exercise a snapshot run, a local transfer, Cancel/Resume, and recovery behavior before enabling recurring work. Keep low-space anchor cleanup off until you have reviewed its retention tradeoff.

Saved replication jobs have **Pause schedule / Resume schedule** controls. Pausing persists across reboot and prevents future runs; already accepted work may finish. Use Activity → Details → Cancel run to stop a run.

## Unraid navigation

Enable **Settings → Interface → Show SnapSync in the Unraid navigation**, save, then select **Reload navigation**. The optional top-level tab is off by default. Its preference survives updates and reboots; the Settings entry remains available.

## Diagnostics and support

Download diagnostics from **Settings → Diagnostics** and report SnapSync problems in [this repository's issue tracker](https://github.com/adnanklink/zfssnapsync-unraid/issues).

Include the SnapSync and Unraid versions, operation, expected and actual behavior and reproduction steps. The source build exports a ZIP containing only `summary.json`, with version information, availability and aggregate counts. It excludes configuration, logs, names, paths and tokens. **Older releases can expose dataset names in diagnostics.** Review every archive before sharing. Inspect detailed logs locally and redact any excerpts separately.

## Development

The repository is `zfssnapsync-unraid`. The standalone plugin ID is `zfs.snapsync`; its configuration is under `/boot/config/plugins/zfs.snapsync/` and WebGUI files under `/usr/local/emhttp/plugins/zfs.snapsync/`.

```bash
git clone --branch main --single-branch \
  https://github.com/adnanklink/zfssnapsync-unraid.git
cd zfssnapsync-unraid

./scripts/build-release.sh <new-version> \
  https://raw.githubusercontent.com/adnanklink/zfssnapsync-unraid/main/dist
```

Update `VERSION`, [CHANGELOG.md](CHANGELOG.md), and `zfs.snapsync.plg.in` for each release. The build verifies package contents and generates the manifest, package, and icon. Commit generated artifacts separately from source changes. Building or pushing source alone does not publish an installable update.

Verification runs on pushes and pull requests. Dispatch the candidate workflow manually. Production promotion requires [recorded host acceptance](docs/host-acceptance.md). Experimental releases must declare pending acceptance and use a new version. Run production-path fixtures only in the [documented disposable environment](tests/README.md).

## Support development

ZFS SnapSync is developed by **Adnan Nashawaty**. If you find it useful, [support ongoing development on PayPal](https://www.paypal.com/paypalme/adnanklink).

## Credits

ZFS SnapSync began from **ZFS Auto Snapshot for Unraid**, created by **Brandon Stone ([bstone108](https://github.com/bstone108))**. Thank you to Brandon and the original contributors for the snapshot-management foundation this project builds on.

- [Original ZFS Auto Snapshot repository](https://github.com/bstone108/zfsautosnapshot-unraid)
- [Original Unraid community thread](https://forums.unraid.net/topic/197348-plugin-zfs-auto-snapshot/)

SnapSync is developed independently. Please report SnapSync-specific issues in this repository rather than to the original project's maintainers.

## License

[MIT License](LICENSE). Original copyright and license notices are retained.
