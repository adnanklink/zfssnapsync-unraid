#!/bin/bash
set -euo pipefail

PLUGIN_NAME="${PLUGIN_NAME:-zfs.snapsync}"
PLUGIN_DIR="${PLUGIN_DIR:-/usr/local/emhttp/plugins/${PLUGIN_NAME}}"
BOOT_PLUGINS_ROOT="${BOOT_PLUGINS_ROOT:-/boot/config/plugins}"
BOOT_PLUGIN_DIR="${BOOT_PLUGIN_DIR:-${BOOT_PLUGINS_ROOT}/${PLUGIN_NAME}}"
DEFAULT_CFG="${DEFAULT_CFG:-${PLUGIN_DIR}/config/zfs_snapsync.conf.example}"
TARGET_CFG="${TARGET_CFG:-${BOOT_PLUGIN_DIR}/zfs_snapsync.conf}"
DEFAULT_SEND_CFG="${DEFAULT_SEND_CFG:-${PLUGIN_DIR}/config/zfs_send.conf.example}"
TARGET_SEND_CFG="${TARGET_SEND_CFG:-${BOOT_PLUGIN_DIR}/zfs_send.conf}"
SNAPSHOT_MANAGER_ROOT="${SNAPSHOT_MANAGER_ROOT:-/tmp/zfs-snapsync-snapshot-manager}"
SNAPSHOT_MANAGER_QUEUE_DIR="${SNAPSHOT_MANAGER_QUEUE_DIR:-${SNAPSHOT_MANAGER_ROOT}/queues}"
SNAPSHOT_MANAGER_STATUS_DIR="${SNAPSHOT_MANAGER_STATUS_DIR:-${SNAPSHOT_MANAGER_ROOT}/status}"
FAILED_SEND_LOGS_DIR="${FAILED_SEND_LOGS_DIR:-/var/log/zfs-snapsync-failed-sends}"
PERSISTED_QUEUE_DIR="${PERSISTED_QUEUE_DIR:-/tmp/zfs-snapsync-ops/runtime_queue}"
RECOVERY_ROOT="${RECOVERY_ROOT:-${BOOT_PLUGIN_DIR}/recovery_tools}"
RECOVERY_SCANS_DIR="${RECOVERY_SCANS_DIR:-${RECOVERY_ROOT}/scans}"
MIGRATOR_ROOT="${MIGRATOR_ROOT:-/tmp/zfs-snapsync-migrator}"
MIGRATOR_LOGS_DIR="${MIGRATOR_LOGS_DIR:-${MIGRATOR_ROOT}/logs}"
# shellcheck source=/dev/null
source /usr/local/emhttp/plugins/zfs.snapsync/scripts/private-storage-lib.sh
umask 077

# An old WebGUI-owned tree is not proof of authorization. Preserve its
# contents under a private parent for inspection. Only empty lock inodes
# carry over, never pending commands or approvals from a writable tree.
secure_runtime() {
  local dir=$1 archive lock rel target
  [[ ! -L "$dir" ]] || { echo "Unsafe runtime alias $dir" >&2; exit 1; }
  if [[ -d "$dir" && ! -O "$dir" ]]; then
    [[ "$(stat -c %u "$dir")" == "$(id -u nobody)" ]] || { echo "Unexpected runtime owner at $dir. Review before installation." >&2; exit 1; }
    archive="$(mktemp -d "$(dirname "$dir")/snapsync-review.XXXXXXXX")"
    mv -T -- "$dir" "$archive/legacy"
    [[ ! -L "$archive/legacy" && -d "$archive/legacy" ]] || exit 1
    chown -h root:root "$archive/legacy"
    chmod 0700 "$archive/legacy"
    zfsas_private_dir "$dir"
    for lock in "$archive/legacy/"*.lock "$archive/legacy/dataset-locks/"*.lock; do
      [[ -e "$lock" || -L "$lock" ]] || continue
      [[ ! -L "$(dirname "$lock")" && ! -L "$lock" && -f "$lock" && ! -s "$lock" && "$(stat -c %h "$lock")" == 1 ]] || { echo "Review unsafe legacy lock under $archive" >&2; exit 1; }
      rel="${lock#"$archive/legacy/"}"
      target="$dir/$rel"
      zfsas_private_dir "$(dirname "$target")"
      chown -h root:root "$lock"
      chmod 0600 "$lock"
      mv -T -- "$lock" "$target"
    done
    echo "Review previous runtime records in $archive/legacy before reboot. Pending approvals require a new review."
  fi
  zfsas_private_dir "$dir"
}

# Some flash mounts enforce modes through mount options. A failed chmod is
# tolerable only when the resulting path is still protected against writes.
secure_boot_mode() {
  local path=$1 desired=$2 mode
  if ! chmod "$desired" "$path" 2>/dev/null; then
    echo "Checking effective flash permissions for $path" >&2
  fi
  mode="$(stat -c %a -- "$path")"
  [[ -O "$path" ]] && (( (8#$mode & 0022) == 0 )) || {
    echo "Unsafe flash permissions on $path. Require root ownership and no group or public writes." >&2
    exit 1
  }
}

ensure_dir() {
  local dir_path="$1"
  [[ ! -L "$dir_path" ]] || exit 1
  mkdir -p "$dir_path"
  [[ -O "$dir_path" ]] || chown -h root:root "$dir_path"
  secure_boot_mode "$dir_path" 0755
}

ensure_file() {
  local file_path="$1"
  [[ ! -L "$file_path" ]] || exit 1
  [[ -e "$file_path" ]] || return 0
  [[ -f "$file_path" && "$(stat -c %h "$file_path")" == 1 ]] || exit 1
  [[ -O "$file_path" ]] || chown -h root:root "$file_path"
  secure_boot_mode "$file_path" 0600
}

ensure_executable() {
  local file_path="$1"

  [[ -e "$file_path" ]] || return 0

  chmod 0755 "$file_path" >/dev/null 2>&1 || true
}

php -r 'require $argv[1]; zfsas_storage_path($argv[2],true);' "$PLUGIN_DIR/php/private-storage.php" "$(dirname "$BOOT_PLUGIN_DIR")"
ensure_dir "$BOOT_PLUGIN_DIR"
# Retain existing explicit stop decisions. They can only reduce authority.
control="$BOOT_PLUGIN_DIR/send-control"
if [[ -e "$control" || -L "$control" ]]; then
  ensure_dir "$control"
  for dir in "$control/paused" "$control/cancelled"; do
    [[ -e "$dir" || -L "$dir" ]] || continue
    ensure_dir "$dir"
    for decision in "$dir"/*; do ensure_file "$decision"; done
  done
fi
ensure_file "$BOOT_PLUGIN_DIR/send-prefix-history"
# Never confer trust on a checkpoint by changing its ownership or its
# directory's ownership. An idle legacy directory can be reused safely.
recovery="$BOOT_PLUGIN_DIR/dataset_migrator"
if [[ -d "$recovery" && ! -e "$recovery/recovery.env" && ! -L "$recovery/recovery.env" ]]; then
  ensure_dir "$recovery"
fi
for dir in /tmp/zfs-snapsync-config-locks /tmp/zfs-snapsync-source-reviews /tmp/zfs-snapsync-attention \
  "$SNAPSHOT_MANAGER_ROOT" "$SNAPSHOT_MANAGER_QUEUE_DIR" "$SNAPSHOT_MANAGER_STATUS_DIR" \
  "$FAILED_SEND_LOGS_DIR" "$(dirname "$PERSISTED_QUEUE_DIR")" "$PERSISTED_QUEUE_DIR" \
  "$MIGRATOR_ROOT" "$MIGRATOR_LOGS_DIR" /var/run/zfs-snapsync-migrator; do
  secure_runtime "$dir"
done
ensure_dir "$RECOVERY_ROOT"
ensure_dir "$RECOVERY_SCANS_DIR"

[[ ! -L "$TARGET_CFG" && ! -L "$TARGET_SEND_CFG" ]]
if [[ ! -f "$TARGET_CFG" && -f "$DEFAULT_CFG" ]]; then
  cp -f "$DEFAULT_CFG" "$TARGET_CFG"
  echo "Installed default config: $TARGET_CFG"
fi

ensure_file "$TARGET_CFG"

if [[ ! -f "$TARGET_SEND_CFG" && -f "$DEFAULT_SEND_CFG" ]]; then
  cp -f "$DEFAULT_SEND_CFG" "$TARGET_SEND_CFG"
  echo "Installed default config: $TARGET_SEND_CFG"
fi

ensure_file "$TARGET_SEND_CFG"

ensure_executable "/usr/local/sbin/zfs_snapsync_coordinator"
ensure_executable "/usr/local/sbin/zfs_snapsync"
ensure_executable "/usr/local/sbin/zfs_snapsync_send"
ensure_executable "/usr/local/sbin/zfs_snapsync_queue_kicker"
ensure_executable "/usr/local/sbin/zfs_snapsync_queue_handler"
ensure_executable "/usr/local/sbin/zfs_snapsync_send_worker"
ensure_executable "/usr/local/sbin/zfs_snapsync_delete_worker"
ensure_executable "/usr/local/sbin/zfs_snapsync_snapshot_manager_worker"
ensure_executable "/usr/local/sbin/zfs_snapsync_migrate_datasets"


echo "Normalized plugin config ownership and permissions under $BOOT_PLUGIN_DIR"
