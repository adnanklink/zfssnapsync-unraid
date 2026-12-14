#!/bin/bash
# Run inside a disposable container with /boot mounted read-only. Trace the
# entire process tree externally to catch attempted metadata writes as well.
set -euo pipefail
source "$(dirname "$0")/assertions.sh"
[[ -f /.dockerenv ]] || exit 1
root="$(cd "$(dirname "$0")/../.." && pwd)"
plugin="$root/source/usr/local/emhttp/plugins/zfs.snapsync"
source "$plugin/scripts/ops-queue-lib.sh"
ensure_runtime_layout
load_send_config
php -r '
  require $argv[1];
  $root = "/tmp/flash-schedule-" . bin2hex(random_bytes(6));
  $journal = new ZfsasCoordinatorState($root);
  $spec = ["schedule"=>"fixture", "occurrence"=>123, "tasks"=>["prepare"=>["kind"=>"prepare"]]];
  $receipt = $journal->submit("flash-occurrence", $spec, time());
  unset($journal);
  $reopened = new ZfsasCoordinatorState($root);
  if (($reopened->state["schedules"]["fixture"]["accepted"] ?? null) !== 123 ||
      $reopened->submit("flash-occurrence", $spec, time()) !== $receipt ||
      count($reopened->state["runs"]) !== 1) {
      throw new RuntimeException("Lost schedule acceptance or duplicate receipt on read-only flash");
  }
' "$plugin/php/coordinator-state.php"
printf 'failure evidence\n' > "$LOG_FILE"
declare -A failure=([JOB_ID]=ram-fixture [JOB_TYPE]=send [STATE]=failed [LAST_ERROR]='fixture failure')
preserve_failed_send_log_for_job failure
[[ "$(failed_send_log_path ram-fixture)" == /var/log/* ]]
php -r 'require $argv[1]; zfsas_config_read_pair("/boot/config/plugins/zfs.snapsync");' "$plugin/php/send-helpers.php"
php -r '
  require $argv[1];
  $batch = zfsas_sm_new_batch("tank/ram", "hold");
  $batch["items"][] = ["identity"=>"tank/ram@test#42", "state"=>"queued"];
  zfsas_sm_batch_store($batch);
  $path = zfsas_sm_batch_path($batch["token"]);
  if (!str_starts_with($path, "/tmp/") || zfsas_sm_read_json_file($path) !== $batch) {
      throw new RuntimeException("RAM batch round trip failed");
  }
' "$plugin/php/snapshot-manager-helpers.php"
php "$plugin/php/send-queue-status.php" > /tmp/ram-status.json
php "$plugin/php/send-queue-stream.php" > /tmp/ram-stream.txt
# Exercise real migrator status/folder/container publication functions, without
# launching migration or any safety-critical operation.
(
  source <(sed '/^for cmd in zfs /,$d' "$root/source/usr/local/sbin/zfs_snapsync_migrate_datasets")
  ensure_dir "$PLUGIN_ROOT"
  ACTIVE_DATASET=tank/data
  CURRENT_FOLDER_INDEX=0
  TOTAL_FOLDERS=2
  FOLDER_NAMES=(app db)
  FOLDER_SOURCE_PATHS=(/mnt/tank/data/app /mnt/tank/data/db)
  FOLDER_TARGET_DATASETS=(tank/data/app tank/data/db)
  FOLDER_SIZE_BYTES=(4096 0)
  FOLDER_PROGRESS=(0 0)
  FOLDER_STATES=(queued queued)
  FOLDER_MESSAGES=(queued queued)
  set_status stopping_containers stopping_containers "Stopping containers."
  exec 7<"$FOLDERS_FILE"
  folder_set 0 copying 42 $'Copying\tfiles\nnow'
  [[ "$STATUS_FILE" == /tmp/* && -s "$STATUS_FILE" ]]
  [[ "$STATE" == migrating && "$CURRENT_STEP" == copying && "$OVERALL_PERCENT" == 21 ]]
  IFS= read -r previous_row <&7
  [[ "$previous_row" == *$'\tqueued\t0\tqueued' ]] # existing readers keep the previous file
  exec 7<&-
  php -r '
    require $argv[1];
    $status = zfsas_migrate_current_status();
    if (!$status["isActive"] || $status["CURRENT_FOLDER_PERCENT"] !== "42" || $status["OVERALL_PERCENT"] !== "21" ||
        $status["MESSAGE"] !== "Copying\tfiles now" || count($status["folders"]) !== 2 ||
        $status["folders"][0]["message"] !== "Copying\tfiles\nnow") {
        throw new RuntimeException("Worker progress and folder rows disagree");
    }
  ' "$plugin/php/migrate-datasets-helpers.php"
  COMPLETED_FOLDERS=1
  folder_set 0 complete 100 "First folder complete."
  [[ "$OVERALL_PERCENT" == 50 ]]
  CURRENT_FOLDER_INDEX=1
  COMPLETED_FOLDERS=2
  folder_set 1 complete 100 "Second folder complete."
  set_status restarting_containers restarting_containers "Restoring services."
  (( OVERALL_PERCENT < 100 ))
  set_status complete complete "Migration complete."
  [[ "$OVERALL_PERCENT" == 100 ]]
)
# Removed shutdown persistence must never be called or reintroduced silently.
expect_rejection grep -q 'load_boot_persisted_state\|write_boot_persisted_snapshot\|PERSIST_QUEUE_ON_EXIT' "$root/source/usr/local/sbin/zfs_snapsync_delete_worker"
echo 'PASS: RAM cursors and batch publication, bounded failure capture, settings reads, status polling, migrator progress with read-only /boot'
