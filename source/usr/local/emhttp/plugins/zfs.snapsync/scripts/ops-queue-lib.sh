#!/bin/bash
# shellcheck source=/dev/null
source /usr/local/emhttp/plugins/zfs.snapsync/scripts/private-storage-lib.sh
# shellcheck source=/dev/null
source /usr/local/emhttp/plugins/zfs.snapsync/scripts/config-numbers.sh

ZFSAS_LOG_HELPER="/usr/local/emhttp/plugins/zfs.snapsync/scripts/log-maintenance-lib.sh"
if [[ -r "$ZFSAS_LOG_HELPER" ]]; then
  # shellcheck source=/dev/null
  source "$ZFSAS_LOG_HELPER"
else
  zfsas_log_sanitize_text() { printf '%s' "$1"; }
  zfsas_log_prepare_for_append() { return 0; }
fi

PLUGIN_NAME="zfs.snapsync"
CONFIG_DIR="/boot/config/plugins/${PLUGIN_NAME}"
SEND_CONFIG_FILE="${CONFIG_DIR}/zfs_send.conf"
OPS_ROOT="/tmp/zfs-snapsync-ops"
OPS_JOBS_DIR="${OPS_ROOT}/jobs"
OPS_STATUS_DIR="${OPS_ROOT}/status"
DELETE_QUEUE_STATE_FILE="${OPS_STATUS_DIR}/delete-queue.state"
DELETE_QUEUE_INBOX_FILE="${OPS_ROOT}/delete-queue.inbox"
DELETE_QUEUE_INBOX_LOCK_FILE="${OPS_ROOT}/delete-queue.inbox.lock"
PERSISTED_QUEUE_DIR="${OPS_ROOT}/runtime_queue"
PERSISTED_DELETE_QUEUE_FILE="${PERSISTED_QUEUE_DIR}/delete-queue.persist"
FAILED_SEND_LOGS_DIR="/var/log/zfs-snapsync-failed-sends"
RUNTIME_DIR="/var/run/zfs-snapsync-ops"
QUEUE_MANAGER_LOCK_DIR="${RUNTIME_DIR}/queue-manager.lockdir"
SEND_WORKER_RUNTIME_DIR="${RUNTIME_DIR}/send-workers"
SEND_WORKER_LAUNCH_LOCK_DIR="${RUNTIME_DIR}/send-workers.launch.lockdir"
DELETE_WORKER_RUNTIME_DIR="${RUNTIME_DIR}/delete-worker"
DELETE_QUEUE_PID_FILE="${DELETE_WORKER_RUNTIME_DIR}/daemon.pid"
DELETE_QUEUE_LOCK_DIR="${DELETE_WORKER_RUNTIME_DIR}/daemon.lockdir"
PREP_LOCKS_DIR="${RUNTIME_DIR}/prep-locks"
JOB_LOCKS_DIR="${RUNTIME_DIR}/job-locks"
ACTIVE_SEND_DATASETS_DIR="${RUNTIME_DIR}/active-send-datasets"
SEND_SPACE_RESERVATION_DIR="${RUNTIME_DIR}/send-space-reservations"
SEND_SPACE_RESERVATION_LOCK_FILE="${RUNTIME_DIR}/send-space-reservations.lock"
AUTOSNAPSHOT_RUNTIME_DIR="/var/run/zfs-snapsync"
AUTOSNAPSHOT_ACTIVE_FILE="${AUTOSNAPSHOT_RUNTIME_DIR}/zfs_snapsync.active"
LOG_FILE="/var/log/zfs_snapsync_send.log"
LOG_ARCHIVE_FILE="/var/log/zfs_snapsync_send.archive.log"
SEND_LOG_MAX_BYTES="${SEND_LOG_MAX_BYTES:-2097152}"
SEND_LOG_ARCHIVE_MAX_BYTES="${SEND_LOG_ARCHIVE_MAX_BYTES:-4194304}"

DEFAULT_SEND_SNAPSHOT_PREFIX="snapsync-send-"
DEFAULT_SEND_MAX_PARALLEL="1"
DEFAULT_SEND_RATE_LIMIT="0"
DEFAULT_SEND_PREP_EXTRA_WORKERS="16"
DEFAULT_SEND_KEEP_ALL_FOR_DAYS="14"
DEFAULT_SEND_KEEP_DAILY_UNTIL_DAYS="30"
DEFAULT_SEND_KEEP_WEEKLY_UNTIL_DAYS="183"
DEFAULT_SEND_SSH_PORT="22"
DEFAULT_SEND_SSH_USER="root"
DEFAULT_SEND_SPIPED_REMOTE_PORT="8023"
DEFAULT_RETRY_DELAYS=(60 300 900)
JOB_SUCCESS_TTL_SECONDS="${JOB_SUCCESS_TTL_SECONDS:-5}"
DELETE_QUEUE_IDLE_TIMEOUT_SECONDS="${DELETE_QUEUE_IDLE_TIMEOUT_SECONDS:-30}"

SEND_SNAPSHOT_PREFIX="$DEFAULT_SEND_SNAPSHOT_PREFIX"
SEND_MAX_PARALLEL="$DEFAULT_SEND_MAX_PARALLEL"
SEND_RATE_LIMIT="$DEFAULT_SEND_RATE_LIMIT"
SEND_PREP_EXTRA_WORKERS="$DEFAULT_SEND_PREP_EXTRA_WORKERS"
SEND_KEEP_ALL_FOR_DAYS="$DEFAULT_SEND_KEEP_ALL_FOR_DAYS"
SEND_KEEP_DAILY_UNTIL_DAYS="$DEFAULT_SEND_KEEP_DAILY_UNTIL_DAYS"
SEND_KEEP_WEEKLY_UNTIL_DAYS="$DEFAULT_SEND_KEEP_WEEKLY_UNTIL_DAYS"
SEND_SSH_HOST=""
SEND_SSH_PORT="$DEFAULT_SEND_SSH_PORT"
SEND_SSH_USER="$DEFAULT_SEND_SSH_USER"
SEND_SSH_KEY_PATH=""
SEND_SPIPED_REMOTE_HOST=""
SEND_SPIPED_REMOTE_PORT="$DEFAULT_SEND_SPIPED_REMOTE_PORT"
SEND_SPIPED_KEY_PATH=""
SEND_JOBS=""

SCHEDULE_JOB_IDS=()
declare -A SCHEDULE_SOURCE_ROOT=()
declare -A SCHEDULE_DEST_ROOT=()
declare -A SCHEDULE_THRESHOLD_BYTES=()
declare -A SCHEDULE_INCLUDE_CHILDREN=()
declare -A SCHEDULE_TRANSPORT=()
declare -A SCHEDULE_PREFIX=()
QUEUE_DELETE_LAST_ADDED=0
QUEUE_DELETE_LAST_ESTIMATED_RECLAIM=0
DELETE_QUEUE_INDEX_LOADED=0

declare -A SEND_DATASET_SNAPSHOT_LINES_ASC=()
declare -A SEND_DATASET_SNAPSHOT_LINES_DESC=()
declare -A SEND_DATASET_SNAPSHOT_CACHE_TRANSPORT=()
declare -A SEND_SNAPSHOT_CREATION_MAP=()
declare -A SEND_SNAPSHOT_WRITTEN_MAP=()
declare -A SEND_SNAPSHOT_USERREFS_MAP=()
declare -A SEND_SNAPSHOT_HAS_CLONES_MAP=()
declare -A SEND_SNAPSHOT_GUID_MAP=()
declare -A SEND_SNAPSHOT_CREATETXG_MAP=()
declare -A SEND_CHECKPOINT_RECLAIM_CACHE=()
declare -A SEND_PROTECTED_BASENAME_CACHE=()
declare -A SEND_DESTINATION_DATASETS_BY_SCHEDULE=()
declare -A DELETE_QUEUE_BY_SNAPSHOT=()
declare -A DELETE_QUEUE_BY_CHECKPOINT=()
declare -A DELETE_QUEUE_COUNTS_BY_POOL=()
declare -A DELETE_QUEUE_COUNTS_BY_DATASET=()
declare -A SEND_EPOCH_DAY_KEY_CACHE=()
declare -A SEND_EPOCH_WEEK_KEY_CACHE=()
SEND_PROTECTED_BASENAME_CACHE_LOADED=0

log() {
  printf '%s %s\n' "$(date +'%Y-%m-%d %H:%M:%S %Z')" "$(zfsas_log_sanitize_text "$*")"
}

find_mdcmd() {
  if command -v mdcmd >/dev/null 2>&1; then
    command -v mdcmd
    return 0
  fi
  [[ -x /root/mdcmd ]] || return 1
  printf '/root/mdcmd\n'
}

extract_status_value() {
  local key="$1"
  awk -F= -v key="$key" '$1 == key { print $2; exit }'
}

get_unraid_array_status() {
  local mdcmd_bin
  if mdcmd_bin="$(find_mdcmd 2>/dev/null)"; then
    "$mdcmd_bin" status
    return 0
  fi
  if [[ -r /proc/mdcmd ]]; then
    cat /proc/mdcmd
    return 0
  fi
  if [[ -r /var/local/emhttp/var.ini ]]; then
    cat /var/local/emhttp/var.ini
    return 0
  fi
  return 1
}

normalize_unraid_state_value() {
  local value="${1:-}"
  value="$(trim "$value")"
  value="${value%$'\r'}"
  if (( ${#value} >= 2 )); then
    case "$value" in
      \"*\") value="${value:1:${#value}-2}" ;;
      \'*\') value="${value:1:${#value}-2}" ;;
    esac
  fi
  value="$(trim "$value")"
  value="${value,,}"
  printf '%s' "$value"
}

unraid_state_is_actionable() {
  local value="$1"
  case "$value" in
    1|yes|true|started|started_mounted|mounted|array_started|array_started_mounted|running)
      return 0
      ;;
  esac
  return 1
}

unraid_state_is_not_actionable() {
  local value="$1"
  case "$value" in
    0|no|false|stopped|stopping|starting|shutdown|shutting_down|array_stopped|array_stopping|array_starting)
      return 0
      ;;
  esac
  return 1
}

unraid_actionable_state_value() {
  local status_text key="$1" value=""
  status_text="$(get_unraid_array_status 2>/dev/null || true)"
  [[ -n "$status_text" ]] || {
    printf ''
    return 1
  }
  value="$(printf '%s\n' "$status_text" | extract_status_value "$key" | head -n 1)"
  normalize_unraid_state_value "$value"
}

unraid_array_actionable() {
  local md_state fs_state sb_state started

  md_state="$(unraid_actionable_state_value "mdState" || true)"
  fs_state="$(unraid_actionable_state_value "fsState" || true)"
  sb_state="$(unraid_actionable_state_value "sbState" || true)"
  started="$(unraid_actionable_state_value "started" || true)"

  if [[ -n "$md_state" ]]; then
    unraid_state_is_actionable "$md_state" && return 0
    unraid_state_is_not_actionable "$md_state" && return 1
  fi

  if [[ -n "$fs_state" ]]; then
    unraid_state_is_actionable "$fs_state" && return 0
    unraid_state_is_not_actionable "$fs_state" && return 1
  fi

  if [[ -n "$sb_state" ]]; then
    unraid_state_is_actionable "$sb_state" && return 0
    unraid_state_is_not_actionable "$sb_state" && return 1
  fi

  if [[ -n "$started" ]]; then
    unraid_state_is_actionable "$started" && return 0
    unraid_state_is_not_actionable "$started" && return 1
  fi

  return 1
}

unraid_array_action_message() {
  local md_state fs_state sb_state started

  md_state="$(unraid_actionable_state_value "mdState" || true)"
  fs_state="$(unraid_actionable_state_value "fsState" || true)"
  sb_state="$(unraid_actionable_state_value "sbState" || true)"
  started="$(unraid_actionable_state_value "started" || true)"

  if [[ -n "$md_state" ]]; then
    printf 'Waiting for Unraid array to become actionable (mdState=%s)' "$md_state"
    return 0
  fi

  if [[ -n "$fs_state" ]]; then
    printf 'Waiting for Unraid array filesystem state to become actionable (fsState=%s)' "$fs_state"
    return 0
  fi

  if [[ -n "$sb_state" ]]; then
    printf 'Waiting for Unraid system state to become actionable (sbState=%s)' "$sb_state"
    return 0
  fi

  if [[ -n "$started" ]]; then
    printf 'Waiting for Unraid array start flag to become actionable (started=%s)' "$started"
    return 0
  fi

  printf 'Waiting for Unraid to report an actionable array state'
}

trim() {
  local s="$1"
  s="${s#"${s%%[![:space:]]*}"}"
  s="${s%"${s##*[![:space:]]}"}"
  printf '%s' "$s"
}

zfsas_detect_plugin_version() {
  local manifest_path version

  for manifest_path in "/var/log/plugins/${PLUGIN_NAME}.plg" "/boot/config/plugins/${PLUGIN_NAME}.plg"; do
    [[ -r "$manifest_path" ]] || continue
    version="$(sed -n 's/.*<PLUGIN[^>]*version="\([^"]\+\)".*/\1/p' "$manifest_path" | head -n 1)"
    version="$(trim "$version")"
    if [[ -n "$version" ]]; then
      printf '%s\n' "$version"
      return 0
    fi
  done

  printf 'unknown\n'
}

zfsas_detect_unraid_version() {
  local value

  if [[ -r /etc/unraid-version ]]; then
    value="$(awk -F= '
      /^[[:space:]]*version[[:space:]]*=/ {
        gsub(/"/, "", $2)
        gsub(/^[[:space:]]+|[[:space:]]+$/, "", $2)
        print $2
        exit
      }
    ' /etc/unraid-version 2>/dev/null || true)"
    value="$(trim "$value")"
    if [[ -n "$value" ]]; then
      printf '%s\n' "$value"
      return 0
    fi

    value="$(head -n 1 /etc/unraid-version 2>/dev/null || true)"
    value="$(trim "$value")"
    if [[ -n "$value" ]]; then
      printf '%s\n' "$value"
      return 0
    fi
  fi

  if [[ -r /etc/os-release ]]; then
    value="$(awk -F= '/^PRETTY_NAME=/{gsub(/^"|"$/, "", $2); print $2; exit}' /etc/os-release 2>/dev/null || true)"
    value="$(trim "$value")"
    if [[ -n "$value" ]]; then
      printf '%s\n' "$value"
      return 0
    fi
  fi

  printf 'unknown\n'
}

zfsas_detect_zfs_version() {
  local value
  value="$(zfs version 2>/dev/null || zfs --version 2>/dev/null || true)"
  value="$(printf '%s' "$value" | tr '\n' ';' | sed 's/;[[:space:]]*/; /g; s/[[:space:];]*$//')"
  value="$(trim "$value")"
  [[ -n "$value" ]] && printf '%s\n' "$value" || printf 'unknown\n'
}

zfsas_detect_zpool_version() {
  local value
  value="$(zpool version 2>/dev/null || zpool --version 2>/dev/null || true)"
  value="$(printf '%s' "$value" | tr '\n' ';' | sed 's/;[[:space:]]*/; /g; s/[[:space:];]*$//')"
  value="$(trim "$value")"
  [[ -n "$value" ]] && printf '%s\n' "$value" || printf 'unknown\n'
}

zfsas_log_send_runtime_stamp() {
  local component="${1:-send}"
  local plugin_version unraid_version zfs_version zpool_version kernel_info bash_info path_zfs path_zpool

  plugin_version="$(zfsas_detect_plugin_version)"
  unraid_version="$(zfsas_detect_unraid_version)"
  zfs_version="$(zfsas_detect_zfs_version)"
  zpool_version="$(zfsas_detect_zpool_version)"
  kernel_info="$(uname -srmo 2>/dev/null || uname -sr 2>/dev/null || echo unknown)"
  bash_info="${BASH_VERSION:-unknown}"
  path_zfs="$(command -v zfs 2>/dev/null || echo missing)"
  path_zpool="$(command -v zpool 2>/dev/null || echo missing)"

  log "Runtime stamp: component='${component}' pid='$$' plugin='${plugin_version}' unraid='${unraid_version}' zfs='${zfs_version}' zpool='${zpool_version}'"
  log "Runtime environment: component='${component}' kernel='${kernel_info}' bash='${bash_info}' zfs_cmd='${path_zfs}' zpool_cmd='${path_zpool}'"
}

ops_apply_owner() {
  zfsas_safe_runtime_file "$1" && chmod 0600 "$1"
}

ops_ensure_dir() {
  zfsas_private_dir "$1"
}

ensure_runtime_layout() {
  ops_ensure_dir "$OPS_ROOT" || return 1
  ops_ensure_dir "$OPS_JOBS_DIR" || return 1
  ops_ensure_dir "$OPS_STATUS_DIR" || return 1
  ops_ensure_dir "$PERSISTED_QUEUE_DIR" || return 1
  ops_ensure_dir "$FAILED_SEND_LOGS_DIR" || return 1
  zfsas_private_dir "$RUNTIME_DIR" || return 1
  mkdir -p "$SEND_WORKER_RUNTIME_DIR" "$DELETE_WORKER_RUNTIME_DIR" "$PREP_LOCKS_DIR" "$JOB_LOCKS_DIR" "$ACTIVE_SEND_DATASETS_DIR" "$SEND_SPACE_RESERVATION_DIR" "$(dirname "$LOG_FILE")" >/dev/null 2>&1 || true
  # Only reap clearly stale temp files. Removing every *.tmp.* file at worker startup can
  # delete another process's in-flight job write and corrupt queue items.
  find "$OPS_JOBS_DIR" -maxdepth 1 -type f -name '*.tmp.*' -mmin +60 -exec rm -f {} \; >/dev/null 2>&1 || true
  return 0
}

delete_queue_reset_index() {
  DELETE_QUEUE_BY_SNAPSHOT=()
  DELETE_QUEUE_BY_CHECKPOINT=()
  DELETE_QUEUE_COUNTS_BY_POOL=()
  DELETE_QUEUE_COUNTS_BY_DATASET=()
  DELETE_QUEUE_INDEX_LOADED=0
}

delete_queue_state_file_exists() {
  [[ -f "$DELETE_QUEUE_STATE_FILE" ]]
}

delete_queue_persisted_file_exists() {
  [[ -f "$PERSISTED_DELETE_QUEUE_FILE" ]]
}

delete_queue_status_value() {
  local key="$1"
  local value=""

  [[ -f "$DELETE_QUEUE_STATE_FILE" ]] || return 1
  value="$(grep -E "^${key}=" "$DELETE_QUEUE_STATE_FILE" 2>/dev/null | head -n 1 | cut -d= -f2-)"
  [[ -n "$value" ]] || return 1
  printf '%s' "$value"
}

delete_queue_sanitize_field() {
  local value="${1:-}"
  value="${value//$'\t'/ }"
  value="${value//$'\r'/ }"
  value="${value//$'\n'/ }"
  printf '%s' "$value"
}

delete_queue_emit_state_line() {
  local assoc_name="$1"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"

  printf 'JOB\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
    "$(delete_queue_sanitize_field "${job_ref[JOB_ID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[STATE]:-queued}")" \
    "$(delete_queue_sanitize_field "${job_ref[RETRY_AT]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[REQUESTED_EPOCH]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[QUEUE_SORT]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[DATASET]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_NAME]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_EPOCH]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_GUID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_CREATETXG]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[DELETE_POOL]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[ESTIMATED_RECLAIM_BYTES]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_PROTECTED]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[DELETE_SCOPE]:-snapshot}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_SCHEDULE_JOB_ID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[WORKER_PID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_CONFIG_HASH]:-}")"
}

delete_queue_parse_state_line() {
  local line="$1"
  local assoc_name="$2"
  local prefix job_id state retry_at requested_epoch queue_sort dataset snapshot snapshot_name snapshot_epoch
  local snapshot_guid snapshot_createtxg delete_pool estimated_reclaim send_protected delete_scope
  local send_schedule_job_id worker_pid
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"

  local config_hash
  job_ref=()
  IFS='|' read -r prefix job_id state retry_at requested_epoch queue_sort dataset snapshot snapshot_name snapshot_epoch \
    snapshot_guid snapshot_createtxg delete_pool estimated_reclaim send_protected delete_scope \
    send_schedule_job_id worker_pid config_hash <<< "${line//$'\t'/|}"
  [[ "$prefix" == "JOB" && -n "$job_id" && -n "$snapshot" ]] || return 1

  job_ref[JOB_ID]="$job_id"
  job_ref[STATE]="${state:-queued}"
  job_ref[RETRY_AT]="${retry_at:-0}"
  job_ref[REQUESTED_EPOCH]="${requested_epoch:-0}"
  job_ref[QUEUE_SORT]="${queue_sort:-0}"
  job_ref[DATASET]="$dataset"
  job_ref[SNAPSHOT]="$snapshot"
  job_ref[SNAPSHOT_NAME]="$snapshot_name"
  job_ref[SNAPSHOT_EPOCH]="${snapshot_epoch:-0}"
  job_ref[SNAPSHOT_GUID]="$snapshot_guid"
  job_ref[SNAPSHOT_CREATETXG]="$snapshot_createtxg"
  job_ref[DELETE_POOL]="$delete_pool"
  job_ref[ESTIMATED_RECLAIM_BYTES]="${estimated_reclaim:-0}"
  job_ref[SEND_PROTECTED]="${send_protected:-0}"
  job_ref[DELETE_SCOPE]="${delete_scope:-snapshot}"
  job_ref[SEND_SCHEDULE_JOB_ID]="$send_schedule_job_id"
  job_ref[WORKER_PID]="$worker_pid"
  job_ref[SEND_CONFIG_HASH]="$config_hash"
  return 0
}

delete_queue_emit_enqueue_line() {
  local assoc_name="$1"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"

  printf 'ENQUEUE3\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
    "$(delete_queue_sanitize_field "${job_ref[JOB_ID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[REQUESTED_EPOCH]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[QUEUE_SORT]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[DATASET]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_NAME]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_EPOCH]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_GUID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SNAPSHOT_CREATETXG]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[DELETE_POOL]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[ESTIMATED_RECLAIM_BYTES]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_PROTECTED]:-0}")" \
    "$(delete_queue_sanitize_field "${job_ref[DELETE_SCOPE]:-snapshot}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_SCHEDULE_JOB_ID]:-}")" \
    "$(delete_queue_sanitize_field "${job_ref[SEND_CONFIG_HASH]:-}")"
}

delete_queue_parse_enqueue_line() {
  local line="$1"
  local assoc_name="$2"
  local prefix job_id requested_epoch queue_sort dataset snapshot snapshot_name snapshot_epoch snapshot_guid
  local snapshot_createtxg delete_pool estimated_reclaim send_protected delete_scope send_schedule_job_id
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"

  local config_hash
  job_ref=()
  IFS='|' read -r prefix job_id requested_epoch queue_sort dataset snapshot snapshot_name snapshot_epoch snapshot_guid \
    snapshot_createtxg delete_pool estimated_reclaim send_protected delete_scope send_schedule_job_id config_hash <<< "${line//$'\t'/|}"
  [[ ( "$prefix" == "ENQUEUE" || "$prefix" == "ENQUEUE3" ) && -n "$job_id" && -n "$snapshot" ]] || return 1

  job_ref[JOB_ID]="$job_id"
  job_ref[STATE]="queued"
  job_ref[RETRY_AT]="0"
  job_ref[REQUESTED_EPOCH]="${requested_epoch:-0}"
  job_ref[QUEUE_SORT]="${queue_sort:-0}"
  job_ref[DATASET]="$dataset"
  job_ref[SNAPSHOT]="$snapshot"
  job_ref[SNAPSHOT_NAME]="$snapshot_name"
  job_ref[SNAPSHOT_EPOCH]="${snapshot_epoch:-0}"
  job_ref[SNAPSHOT_GUID]="$snapshot_guid"
  job_ref[SNAPSHOT_CREATETXG]="$snapshot_createtxg"
  job_ref[DELETE_POOL]="$delete_pool"
  job_ref[ESTIMATED_RECLAIM_BYTES]="${estimated_reclaim:-0}"
  job_ref[SEND_PROTECTED]="${send_protected:-0}"
  job_ref[DELETE_SCOPE]="${delete_scope:-snapshot}"
  job_ref[SEND_SCHEDULE_JOB_ID]="$send_schedule_job_id"
  job_ref[WORKER_PID]=""
  job_ref[SEND_CONFIG_HASH]="$config_hash"
  return 0
}

delete_queue_append_inbox_line() {
  local line="$1"
  local fd=9

  : > "$DELETE_QUEUE_INBOX_LOCK_FILE" 2>/dev/null || true
  exec {fd}>>"$DELETE_QUEUE_INBOX_LOCK_FILE" || return 1
  flock "$fd" || {
    eval "exec ${fd}>&-"
    return 1
  }
  printf '%s\n' "$line" >> "$DELETE_QUEUE_INBOX_FILE" || {
    flock -u "$fd" || true
    eval "exec ${fd}>&-"
    return 1
  }
  flock -u "$fd" || true
  eval "exec ${fd}>&-"
  chmod 0600 "$DELETE_QUEUE_INBOX_FILE" >/dev/null 2>&1 || true
  ops_apply_owner "$DELETE_QUEUE_INBOX_FILE"
  return 0
}

delete_queue_daemon_running() {
  local pid=""

  [[ -f "$DELETE_QUEUE_PID_FILE" ]] || return 1
  pid="$(sed -n '1p' "$DELETE_QUEUE_PID_FILE" 2>/dev/null || true)"
  if process_alive "$pid"; then
    return 0
  fi

  rm -f "$DELETE_QUEUE_PID_FILE" >/dev/null 2>&1 || true
  rm -rf "$DELETE_QUEUE_LOCK_DIR" >/dev/null 2>&1 || true
  return 1
}

start_delete_queue_daemon() {
  # Wake bounded coordinator admission. No producer launches a deletion worker.
  [[ -x /usr/local/sbin/zfs_snapsync_coordinator ]] || return 1
  /usr/local/sbin/zfs_snapsync_coordinator delete >/dev/null
}

ensure_delete_worker_for_backlog() {
  if delete_queue_has_backlog; then
    start_delete_queue_daemon >/dev/null 2>&1 || true
  fi
}

delete_queue_has_backlog() {
  local pending_count="0"
  local running_count="0"

  pending_count="$(delete_queue_status_value "PENDING_COUNT" 2>/dev/null || printf '0')"
  running_count="$(delete_queue_status_value "RUNNING_COUNT" 2>/dev/null || printf '0')"
  if [[ "$pending_count" =~ ^[0-9]+$ && "$running_count" =~ ^[0-9]+$ ]] && (( pending_count > 0 || running_count > 0 )); then
    return 0
  fi
  if delete_queue_state_file_exists && grep -q $'^JOB\t' "$DELETE_QUEUE_STATE_FILE" 2>/dev/null; then
    return 0
  fi
  if delete_queue_persisted_file_exists && grep -q $'^JOB\t' "$PERSISTED_DELETE_QUEUE_FILE" 2>/dev/null; then
    return 0
  fi
  [[ -s "$DELETE_QUEUE_INBOX_FILE" ]]
}

submit_delete_queue_job() {
  local assoc_name="$1"
  local line
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"

  line="$(delete_queue_emit_enqueue_line "$assoc_name")"
  delete_queue_append_inbox_line "$line" || return 1
  start_delete_queue_daemon >/dev/null 2>&1 || true
  return 0
}

sanitize_job_id_for_path() {
  local job_id="$1"
  local sanitized
  sanitized="$(printf '%s' "$job_id" | tr -c 'A-Za-z0-9._-' '_')"
  [[ -n "$sanitized" ]] || sanitized="unknown-job"
  printf '%s' "$sanitized"
}

failed_send_log_path() {
  local job_id="$1"
  printf '%s/%s.log' "$FAILED_SEND_LOGS_DIR" "$(sanitize_job_id_for_path "$job_id")"
}

delete_preserved_failed_send_log() {
  local job_id="$1"
  local path
  path="$(failed_send_log_path "$job_id")"
  [[ -e "$path" ]] || return 0
  [[ -f "$path" && ! -L "$path" ]] || return 1
  rm -f "$path"
}

preserve_failed_send_log_for_job() {
  local assoc_name="$1"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local job_type job_id path tmp now_utc phase mode action source destination

  job_type="${job_ref[JOB_TYPE]:-}"
  [[ "$job_type" == "send" ]] || return 0

  job_id="${job_ref[JOB_ID]:-}"
  [[ -n "$job_id" ]] || return 0

  ops_ensure_dir "$FAILED_SEND_LOGS_DIR" || return 1
  path="$(failed_send_log_path "$job_id")"
  tmp="${path}.tmp.$$"
  now_utc="$(date -u +'%Y-%m-%d %H:%M:%S UTC')"
  phase="${job_ref[PHASE]:-failed}"
  mode="${job_ref[JOB_MODE]:-}"
  action="${job_ref[JOB_ACTION]:-}"
  source="${job_ref[SOURCE_ROOT]:-${job_ref[DATASET]:-}}"
  destination="${job_ref[DESTINATION_ROOT]:-}"

  {
    if [[ -f "$path" ]]; then
      tail -c "$SEND_LOG_ARCHIVE_MAX_BYTES" "$path"
      printf '\n'
    else
      printf 'ZFS Send Failure Log Archive\n'
      printf 'Job ID: %s\n' "$job_id"
      printf 'This RAM-only file keeps bounded failure captures for this boot.\n\n'
    fi
    printf '===== Failure Capture %s =====\n' "$now_utc"
    printf 'State: %s\n' "${job_ref[STATE]:-failed}"
    printf 'Phase: %s\n' "$phase"
    [[ -n "$mode" ]] && printf 'Mode: %s\n' "$mode"
    [[ -n "$action" ]] && printf 'Action: %s\n' "$action"
    [[ -n "$source" ]] && printf 'Source: %s\n' "$source"
    [[ -n "$destination" ]] && printf 'Destination: %s\n' "$destination"
    [[ -n "${job_ref[LAST_ERROR]:-}" ]] && printf 'Last Error: %s\n' "${job_ref[LAST_ERROR]}"
    [[ -n "${job_ref[LAST_MESSAGE]:-}" ]] && printf 'Last Message: %s\n' "${job_ref[LAST_MESSAGE]}"
    printf 'Shared Log Source: %s\n\n' "$LOG_FILE"
    if [[ -f "$LOG_FILE" && ! -L "$LOG_FILE" && -r "$LOG_FILE" ]]; then
      tail -c "$SEND_LOG_MAX_BYTES" "$LOG_FILE"
      printf '\n'
    else
      printf 'Shared send log was unavailable or unreadable at preservation time.\n\n'
    fi
  } > "$tmp"

  tail -c "$SEND_LOG_ARCHIVE_MAX_BYTES" "$tmp" > "${tmp}.bounded" || return 1
  rm -f "$tmp"
  mv -f "${tmp}.bounded" "$path"
  chmod 0640 "$path" >/dev/null 2>&1 || true
  ops_apply_owner "$path"
}

parse_config_value() {
  local raw="$1"
  local value

  value="$(trim "$raw")"
  [[ -n "$value" ]] || {
    printf ''
    return 0
  }

  if [[ "$value" == \"*\" && "$value" == *\" && ${#value} -ge 2 ]]; then
    value="${value:1:${#value}-2}"
    value="${value//\\\\/\\}"
    value="${value//\\\"/\"}"
    printf '%s' "$value"
    return 0
  fi

  if [[ "$value" == \'*\' && "$value" == *\' && ${#value} -ge 2 ]]; then
    value="${value:1:${#value}-2}"
    printf '%s' "$value"
    return 0
  fi

  value="${value%%#*}"
  value="$(trim "$value")"
  printf '%s' "$value"
}

load_send_config() {
  local line key raw value

  SEND_SNAPSHOT_PREFIX="$DEFAULT_SEND_SNAPSHOT_PREFIX"
  SEND_MAX_PARALLEL="$DEFAULT_SEND_MAX_PARALLEL"
  SEND_RATE_LIMIT="$DEFAULT_SEND_RATE_LIMIT"
  SEND_PREP_EXTRA_WORKERS="$DEFAULT_SEND_PREP_EXTRA_WORKERS"
  SEND_KEEP_ALL_FOR_DAYS="$DEFAULT_SEND_KEEP_ALL_FOR_DAYS"
  SEND_KEEP_DAILY_UNTIL_DAYS="$DEFAULT_SEND_KEEP_DAILY_UNTIL_DAYS"
  SEND_KEEP_WEEKLY_UNTIL_DAYS="$DEFAULT_SEND_KEEP_WEEKLY_UNTIL_DAYS"
  SEND_SSH_HOST=""
  SEND_SSH_PORT="$DEFAULT_SEND_SSH_PORT"
  SEND_SSH_USER="$DEFAULT_SEND_SSH_USER"
  SEND_SSH_KEY_PATH=""
  SEND_SPIPED_REMOTE_HOST=""
  SEND_SPIPED_REMOTE_PORT="$DEFAULT_SEND_SPIPED_REMOTE_PORT"
  SEND_SPIPED_KEY_PATH=""
  SEND_JOBS=""

  LOADED_SEND_CONFIG_HASH="$(send_config_hash)"
  [[ -f "$SEND_CONFIG_FILE" ]] || return 0

  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^[[:space:]]*# ]] && continue
    [[ "$line" =~ ^[[:space:]]*$ ]] && continue

    if [[ "$line" =~ ^[[:space:]]*([A-Z0-9_]+)[[:space:]]*=(.*)$ ]]; then
      key="${BASH_REMATCH[1]}"
      raw="${BASH_REMATCH[2]}"
      value="$(parse_config_value "$raw")"
      case "$key" in
        SEND_SNAPSHOT_PREFIX|SEND_MAX_PARALLEL|SEND_RATE_LIMIT|SEND_PREP_EXTRA_WORKERS|SEND_KEEP_ALL_FOR_DAYS|SEND_KEEP_DAILY_UNTIL_DAYS|SEND_KEEP_WEEKLY_UNTIL_DAYS|SEND_SSH_HOST|SEND_SSH_PORT|SEND_SSH_USER|SEND_SSH_KEY_PATH|SEND_SPIPED_REMOTE_HOST|SEND_SPIPED_REMOTE_PORT|SEND_SPIPED_KEY_PATH|SEND_JOBS)
          printf -v "$key" '%s' "$value"
          ;;
      esac
    fi
  done < "$SEND_CONFIG_FILE"
}

send_config_hash() { { cat "$SEND_CONFIG_FILE" 2>/dev/null || true; } | sha256sum | cut -d' ' -f1; }

prefix_configuration_safe() {
  [[ ! -e "$CONFIG_DIR/maintenance" ]] || return 1
  local auto_prefix=snapsync-auto- line raw
  if [[ -f "$CONFIG_DIR/zfs_snapsync.conf" ]]; then
    while IFS= read -r line; do
      if [[ "$line" =~ ^[[:space:]]*PREFIX[[:space:]]*=(.*)$ ]]; then
        raw="${BASH_REMATCH[1]}"; auto_prefix="$(parse_config_value "$raw")"
      fi
    done < "$CONFIG_DIR/zfs_snapsync.conf"
  fi
  [[ -n "$auto_prefix" && -n "$SEND_SNAPSHOT_PREFIX" && "$auto_prefix" != "$SEND_SNAPSHOT_PREFIX"* && "$SEND_SNAPSHOT_PREFIX" != "$auto_prefix"* ]]
}

validate_send_retention() {
  zfsas_decimal_setting SEND_KEEP_ALL_FOR_DAYS 1 36500 &&
    zfsas_decimal_setting SEND_KEEP_DAILY_UNTIL_DAYS 2 36500 &&
    zfsas_decimal_setting SEND_KEEP_WEEKLY_UNTIL_DAYS 3 36500 &&
    (( SEND_KEEP_ALL_FOR_DAYS < SEND_KEEP_DAILY_UNTIL_DAYS && SEND_KEEP_DAILY_UNTIL_DAYS < SEND_KEEP_WEEKLY_UNTIL_DAYS ))
}

jobs_are_same_pool_overlap() {
  local source="$1"
  local dest="$2"

  [[ "${source%%/*}" == "${dest%%/*}" ]] || return 1
  [[ "$source" == "$dest" || "$source" == "$dest/"* || "$dest" == "$source/"* ]]
}

is_valid_dataset_name() {
  [[ "$1" =~ ^[A-Za-z0-9._/:+\-]+$ ]]
}

is_valid_snapshot_basename() {
  [[ "$1" =~ ^[A-Za-z0-9._:+\-]+$ ]]
}

is_valid_snapshot_name() {
  local snapshot="$1"
  [[ "$snapshot" == *@* ]] || return 1
  is_valid_dataset_name "${snapshot%@*}" || return 1
  is_valid_snapshot_basename "${snapshot#*@}"
}

# Mbuffer's rate syntax is deliberately narrow here: a positive byte rate with
# an optional supported suffix.  "0" disables throttling.
is_valid_send_rate_limit() {
  local value
  value="$(trim "${1:-0}")" || return 1
  [[ "$value" == "0" ]] && return 0
  [[ "$value" =~ ^[1-9][0-9]*[bBkKmMgG]?$ ]]
}

build_send_rate_limiter_command() {
  local result_var="$1"
  local rate_limit built_command
  rate_limit="$(trim "${SEND_RATE_LIMIT:-$DEFAULT_SEND_RATE_LIMIT}")" || return 1

  printf -v "$result_var" ''
  [[ -n "$rate_limit" ]] || rate_limit="$DEFAULT_SEND_RATE_LIMIT"
  is_valid_send_rate_limit "$rate_limit" || return 1
  [[ "$rate_limit" == "0" ]] && return 0
  command -v mbuffer >/dev/null 2>&1 || return 1
  built_command="mbuffer -q -R $(shell_quote_word "$rate_limit")"
  printf -v "$result_var" '%s' "$built_command"
}

parse_send_jobs_config() {
  local rows job_id source dest threshold_bytes children transport
  SCHEDULE_JOB_IDS=()
  SCHEDULE_SOURCE_ROOT=()
  SCHEDULE_DEST_ROOT=()
  SCHEDULE_THRESHOLD_BYTES=()
  SCHEDULE_INCLUDE_CHILDREN=()
  SCHEDULE_TRANSPORT=()
  SCHEDULE_PREFIX=()
  [[ -n "$SEND_JOBS" ]] || return 0

  # Use the same validated jobs and decimal byte counts as native admission.
  # Read only complete output. No validated field can contain a tab or newline.
  rows="$(php -r '
    require "/usr/local/emhttp/plugins/zfs.snapsync/php/send-helpers.php";
    $raw = stream_get_contents(STDIN);
    if ($raw === false) exit(1);
    foreach (zfsas_send_parse_jobs($raw) as $job) {
        echo implode("\t", [$job["id"], $job["source"], $job["destination"],
            zfsas_space_target($job["threshold"])["bytes"], $job["children"], $job["transport"]]), "\n";
    }
  ' <<< "$SEND_JOBS")" || return 1
  [[ -n "$rows" ]] || return 0

  while IFS=$'\t' read -r job_id source dest threshold_bytes children transport; do
    # Draining legacy jobs cannot establish separate remote pool identities.
    [[ "$dest" == */* ]] || continue
    jobs_are_same_pool_overlap "$source" "$dest" && continue
    SCHEDULE_JOB_IDS+=("$job_id")
    SCHEDULE_SOURCE_ROOT["$job_id"]="$source"
    SCHEDULE_DEST_ROOT["$job_id"]="$dest"
    SCHEDULE_THRESHOLD_BYTES["$job_id"]="$threshold_bytes"
    SCHEDULE_INCLUDE_CHILDREN["$job_id"]="$children"
    SCHEDULE_TRANSPORT["$job_id"]="$transport"
    SCHEDULE_PREFIX["$job_id"]="${SEND_SNAPSHOT_PREFIX}${job_id}-"
  done <<< "$rows"
}

job_load() {
  local path="$1"
  local assoc_name="$2"
  local line key raw value
  local -n job_ref="$assoc_name"

  job_ref=()
  [[ -f "$path" ]] || return 1

  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^[[:space:]]*# ]] && continue
    [[ "$line" =~ ^[[:space:]]*$ ]] && continue
    if [[ "$line" =~ ^[[:space:]]*([A-Z0-9_]+)[[:space:]]*=(.*)$ ]]; then
      key="${BASH_REMATCH[1]}"
      raw="${BASH_REMATCH[2]}"
      value="$(parse_config_value "$raw")"
      job_ref["$key"]="$value"
    fi
  done < "$path"

  job_ref["__PATH"]="$path"
  job_ref["__BASENAME"]="$(basename "$path")"
  return 0
}

# Jobs and reservations are keyed records. All readers parse by key, so
# serialization does not need sorting or a second child/finalizer format.
emit_job_record() {
  local -n fields="$1"
  local key value
  for key in "${!fields[@]}"; do
    [[ "$key" == __* ]] && continue
    [[ "$key" =~ ^[A-Z0-9_]+$ ]] || return 1
    value="${fields[$key]}"
    value="${value//$'\n'/ }"
    value="${value//$'\r'/ }"
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    printf '%s="%s"\n' "$key" "$value" || return 1
  done
}

job_write_unlocked() {
  local path="$1" tmp
  tmp="$(mktemp "${path}.tmp.XXXXXX")" || return 1
  if ! emit_job_record "$2" > "$tmp" || [[ ! -s "$tmp" ]] ||
     ! ops_apply_owner "$tmp" || ! mv -fT "$tmp" "$path"; then
    rm -f "$tmp"
    return 1
  fi
}

# Shared with PHP. Cancellation tombstones are persistent and checked while publishing.
send_job_cancelled() {
  local -n control_job="$1"
  local run_id="${control_job[PARENT_RUN_ID]:-${control_job[JOB_ID]:-}}"
  [[ "${control_job[CANCELLED_BY_USER]:-0}" == 1 || -f "$CONFIG_DIR/send-control/cancelled/$run_id" ]]
}

job_write() {
  local path="$1" assoc_name="$2" state_fd previous_revision rc=1
  local -n write_ref="$assoc_name"
  local -A disk_job=()
  if [[ "${write_ref[JOB_TYPE]:-}" == send && -z "${write_ref[SEND_CONFIG_HASH]:-}" ]]; then write_ref[SEND_CONFIG_HASH]="${LOADED_SEND_CONFIG_HASH:-$(send_config_hash)}"; fi
  mkdir -p "$OPS_ROOT" || return 1
  zfsas_safe_runtime_file "$OPS_ROOT/send-state.lock" || return 1
  exec {state_fd}>>"$OPS_ROOT/send-state.lock" || return 1
  chmod 0600 "$OPS_ROOT/send-state.lock"; ops_apply_owner "$OPS_ROOT/send-state.lock"
  flock "$state_fd" || { exec {state_fd}>&-; return 1; }
  if [[ "${write_ref[JOB_TYPE]:-}" != send ]] || ! send_job_cancelled "$assoc_name"; then
    job_load "$path" disk_job || true
    if [[ "${disk_job[REVISION]:-0}" == "${write_ref[REVISION]:-0}" &&
          ( ! -e "$path" || "${disk_job[JOB_ID]:-}" == "${write_ref[JOB_ID]:-}" ) ]]; then
      previous_revision="${write_ref[REVISION]:-0}"
      if [[ "$previous_revision" =~ ^[0-9]{1,18}$ ]]; then
        write_ref[REVISION]="$(( 10#$previous_revision + 1 ))"
        if job_write_unlocked "$path" "$assoc_name"; then
          rc=0
        else
          write_ref[REVISION]="$previous_revision"
        fi
      fi
    fi
  fi
  flock -u "$state_fd"
  exec {state_fd}>&-
  return "$rc"
}

# Workers are session leaders. A surviving old process group must be stopped before
# recovery releases reservations or launches a new attempt. Never signal a reused PID.
process_start_time() {
  local stat
  stat="$(cat "/proc/$1/stat" 2>/dev/null)" || return 1
  stat="${stat##*) }"
  awk '{print $20}' <<< "$stat"
}

send_group_members() {
  local group="$1" exclude="${2:-0}" listing
  # Inside the session leader's exit trap the inspection itself would
  # otherwise keep the group alive. Run ps outside it, then filter the
  # captured list, excluding this command substitution and the leader.
  listing="$(exec setsid ps -eo pid=,pgid=,stat=)" || return 1
  [[ -n "$listing" ]] || return 1
  awk -v g="$group" -v e="$exclude" -v observer="$BASHPID" \
    '$2 == g && $1 != e && $1 != observer && $3 !~ /^Z/ {print $1}' <<< "$listing"
}

stop_send_process_group() {
  local group="$1" expected_start="${2:-}" exclude="${3:-0}" pid round members stat current_group
  [[ "$group" =~ ^[0-9]+$ ]] && (( group > 1 )) || return 0
  if [[ -r "/proc/$group/stat" && -n "$expected_start" ]]; then
    [[ "$(process_start_time "$group")" == "$expected_start" ]] || return 1
  fi
  # Signal members, excluding the worker currently running its EXIT trap.
  for round in {1..30}; do
    members="$(send_group_members "$group" "$exclude")" || return 1
    [[ -n "$members" ]] || return 0
    while read -r pid; do
      # A child can exit between enumeration and signaling.
      stat="$(cat "/proc/$pid/stat" 2>/dev/null)" || continue
      read -r _ _ current_group _ <<< "${stat##*) }"
      [[ "$current_group" == "$group" ]] || continue
      if (( round < 20 )); then kill -TERM "$pid" 2>/dev/null || true
      else kill -KILL "$pid" 2>/dev/null || true; fi
    done <<< "$members"
    sleep 0.1
  done
  members="$(send_group_members "$group" "$exclude")" || return 1
  [[ -z "$members" ]]
}

job_get() {
  local assoc_name="$1"
  local key="$2"
  local default_value="${3:-}"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  if [[ -n "${job_ref[$key]+x}" ]]; then
    printf '%s' "${job_ref[$key]}"
  else
    printf '%s' "$default_value"
  fi
}

list_job_files() {
  find "$OPS_JOBS_DIR" -maxdepth 1 -type f -name '*.job' 2>/dev/null | sort
}

job_state_is_active() {
  case "$1" in
    queued|running|retry_wait) return 0 ;;
    *) return 1 ;;
  esac
}

source_snapshot_exists_for_basename() {
  local dataset="$1"
  local basename="$2"
  snapshot_exists "${dataset}@${basename}"
}

set_job_success_purge_after() {
  local assoc_name="$1"
  local ttl="${2:-$JOB_SUCCESS_TTL_SECONDS}"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local now_epoch

  now_epoch="$(date +%s)"
  job_ref[PURGE_AFTER_EPOCH]="$(( now_epoch + ttl ))"
}

job_is_retry_ready() {
  local state="$1"
  local retry_at="$2"
  local now_epoch="$3"

  if [[ "$state" == "queued" ]]; then
    return 0
  fi

  if [[ "$state" == "retry_wait" ]]; then
    [[ "$retry_at" =~ ^[0-9]+$ ]] || retry_at=0
    (( retry_at <= now_epoch ))
    return
  fi

  return 1
}

job_lock_dir_for_id() {
  local job_id="$1"
  printf '%s/job-%s.lockdir' "$JOB_LOCKS_DIR" "$job_id"
}

# Claim publication and stale-owner replacement share a permanent flock inode.
with_claim_lock() {
  local claim_fd claim_rc=0
  mkdir -p "$JOB_LOCKS_DIR" || return 1
  exec {claim_fd}>"$JOB_LOCKS_DIR/claims.lock" || return 1
  flock -x "$claim_fd" || { exec {claim_fd}>&-; return 1; }
  "$@" || claim_rc=$?
  exec {claim_fd}>&-
  return "$claim_rc"
}

publish_job_claim() {
  local lock_dir="$1"
  mkdir -p "$lock_dir" || return 1
  process_start_time "$$" > "$lock_dir/start"
  printf '%s\n' "$$" > "$lock_dir/pid"
}

acquire_job_claim_locked() {
  local lock_dir
  lock_dir="$(job_lock_dir_for_id "$1")"
  job_claim_active "$1" && return 1
  rm -rf "$lock_dir"
  publish_job_claim "$lock_dir"
}
acquire_job_claim() { with_claim_lock acquire_job_claim_locked "$@"; }

release_job_claim_locked() {
  local lock_dir pid start
  lock_dir="$(job_lock_dir_for_id "$1")"
  pid="$(cat "$lock_dir/pid" 2>/dev/null || true)"
  start="$(cat "$lock_dir/start" 2>/dev/null || true)"
  [[ "$pid" == "$$" && "$start" == "$(process_start_time "$$")" ]] || return 0
  rm -rf "$lock_dir"
}
release_job_claim() { with_claim_lock release_job_claim_locked "$@"; }

take_over_job_claim_locked() {
  local lock_dir pid start expected_pid="${2:-}"
  lock_dir="$(job_lock_dir_for_id "$1")"
  pid="$(cat "$lock_dir/pid" 2>/dev/null || true)"
  start="$(cat "$lock_dir/start" 2>/dev/null || true)"
  if [[ -n "$expected_pid" && "$pid" == "$expected_pid" && "$start" == "$(process_start_time "$expected_pid")" ]]; then
    publish_job_claim "$lock_dir"
  elif [[ "$pid" == "$$" && "$start" == "$(process_start_time "$$")" ]]; then
    return 0
  else
    acquire_job_claim_locked "$1"
  fi
}
take_over_job_claim() { with_claim_lock take_over_job_claim_locked "$@"; }

claim_send_job_path_for_launch() {
  local path="$1"
  local result_job_id_var="$2"
  local claimed_id
  local -A launch_job=()

  printf -v "$result_job_id_var" ''
  job_load "$path" launch_job || return 1
  legacy_local_send_job launch_job && return 1
  claimed_id="$(job_get launch_job JOB_ID)"
  [[ -n "$claimed_id" ]] || return 1
  acquire_job_claim "$claimed_id" || return 1
  printf -v "$result_job_id_var" '%s' "$claimed_id"
  return 0
}

job_claim_active() {
  local lock_dir pid start
  lock_dir="$(job_lock_dir_for_id "$1")"
  [[ -d "$lock_dir" ]] || return 1
  pid="$(cat "$lock_dir/pid" 2>/dev/null || true)"
  start="$(cat "$lock_dir/start" 2>/dev/null || true)"
  # Readers never remove ownership. An orphaned pipeline still owns resources
  # until crash recovery has stopped the complete process group.
  [[ -n "$pid" ]] || return 0
  if process_alive "$pid"; then
    [[ -z "$start" || "$start" == "$(process_start_time "$pid")" ]]
    return
  fi
  send_attempt_alive "$pid"
}

send_attempt_alive() {
  local members
  process_alive "$1" && return 0
  members="$(send_group_members "$1")" || return 0
  [[ -n "$members" ]]
}

process_alive() {
  local pid="$1"
  [[ "$pid" =~ ^[0-9]+$ ]] || return 1
  kill -0 "$pid" >/dev/null 2>&1 || return 1
  [[ "$(ps -o stat= -p "$pid" 2>/dev/null)" != Z* ]]
}

send_space_reservation_file_for_job() {
  local job_id="$1"
  local safe_job_id
  safe_job_id="$(printf '%s' "$job_id" | tr -c 'A-Za-z0-9._-' '_')"
  printf '%s/%s.reservation' "$SEND_SPACE_RESERVATION_DIR" "$safe_job_id"
}

cleanup_stale_send_space_reservations_locked() {
  local file pid
  local -A reservation=()

  for file in "$SEND_SPACE_RESERVATION_DIR"/*.reservation; do
    [[ -e "$file" ]] || continue
    reservation=()
    job_load "$file" reservation || {
      rm -f "$file" >/dev/null 2>&1 || true
      continue
    }
    pid="$(job_get reservation PID)"
    if ! send_attempt_alive "$pid"; then
      rm -f "$file" >/dev/null 2>&1 || true
    fi
  done
}

send_space_reserved_bytes_for_constraint_locked() {
  local constraint="$1"
  local exclude_job_id="${2:-}"
  local file job_id destination bytes total=0
  local -A reservation=()

  for file in "$SEND_SPACE_RESERVATION_DIR"/*.reservation; do
    [[ -e "$file" ]] || continue
    reservation=()
    job_load "$file" reservation || continue
    job_id="$(job_get reservation JOB_ID)"
    [[ -n "$exclude_job_id" && "$job_id" == "$exclude_job_id" ]] && continue
    destination="$(job_get reservation DESTINATION)"
    bytes="$(job_get reservation REQUIRED_BYTES 0)"
    [[ -n "$destination" && "$bytes" =~ ^[0-9]+$ ]] || continue
    send_space_reservation_affects_constraint "$destination" "$constraint" || continue
    total=$(( total + bytes ))
  done

  printf '%s' "$total"
}

send_space_effective_avail_after_reservations_locked_for_transport() {
  local capacity_dataset="$1"
  local exclude_job_id="$2"
  local result_var="$3"
  local transport="${4:-local}"
  local token base reserved adjusted constraints best_value=""

  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  constraints="$(emit_dataset_capacity_constraints_for_transport "$capacity_dataset" "$transport")" || return 1
  while IFS=$'\t' read -r token base; do
    [[ -n "$token" && "$base" =~ ^[0-9]+$ ]] || return 1
    reserved="$(send_space_reserved_bytes_for_constraint_locked "$token" "$exclude_job_id")"
    [[ "$reserved" =~ ^[0-9]+$ ]] || reserved=0
    adjusted=$(( base - reserved ))
    (( adjusted >= 0 )) || adjusted=0
    if [[ -z "$best_value" ]] || (( adjusted < best_value )); then
      best_value="$adjusted"
    fi
  done <<< "$constraints"

  printf -v "$result_var" '%s' "$best_value"
  [[ -n "$best_value" ]]
}

acquire_send_space_reservation_for_transport() {
  local job_id="$1"
  local pid="$2"
  local destination="$3"
  local capacity_dataset="$4"
  local required_bytes="$5"
  local buffer_bytes="$6"
  local available_var="$7"
  local needed_var="$8"
  local available="" needed reservation_file fd transport
  # shellcheck disable=SC2034
  local -A reservation=()

  transport="${9:-local}"
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  [[ -n "$job_id" && -n "$pid" && -n "$destination" && -n "$capacity_dataset" ]] || return 1
  [[ "$required_bytes" =~ ^[0-9]+$ ]] || required_bytes=0
  [[ "$buffer_bytes" =~ ^[0-9]+$ ]] || buffer_bytes=0
  needed=$(( required_bytes + buffer_bytes ))

  mkdir -p "$SEND_SPACE_RESERVATION_DIR" >/dev/null 2>&1 || return 1
  : > "$SEND_SPACE_RESERVATION_LOCK_FILE" 2>/dev/null || true
  exec {fd}>>"$SEND_SPACE_RESERVATION_LOCK_FILE" || return 1
  flock "$fd" || {
    eval "exec ${fd}>&-"
    return 1
  }

  cleanup_stale_send_space_reservations_locked
  if ! send_space_effective_avail_after_reservations_locked_for_transport "$capacity_dataset" "$job_id" available "$transport"; then
    exec {fd}>&-
    return 1
  fi
  if (( available >= needed )); then
    reservation_file="$(send_space_reservation_file_for_job "$job_id")"
    reservation[JOB_ID]="$job_id"
    reservation[PID]="$pid"
    reservation[DESTINATION]="$destination"
    reservation[CAPACITY_DATASET]="$capacity_dataset"
    reservation[REQUIRED_BYTES]="$required_bytes"
    reservation[BUFFER_BYTES]="$buffer_bytes"
    reservation[NEEDED_BYTES]="$needed"
    # shellcheck disable=SC2034
    reservation[RESERVED_AT]="$(date +%s)"
    job_write "$reservation_file" reservation || {
      flock -u "$fd" || true
      eval "exec ${fd}>&-"
      return 1
    }
    flock -u "$fd" || true
    eval "exec ${fd}>&-"
    printf -v "$available_var" '%s' "$available"
    printf -v "$needed_var" '%s' "$needed"
    return 0
  fi

  flock -u "$fd" || true
  eval "exec ${fd}>&-"
  printf -v "$available_var" '%s' "$available"
  printf -v "$needed_var" '%s' "$needed"
  return 1
}

release_send_space_reservation_for_job() {
  local job_id="$1"
  local reservation_file fd

  [[ -n "$job_id" ]] || return 0
  mkdir -p "$SEND_SPACE_RESERVATION_DIR" >/dev/null 2>&1 || true
  : > "$SEND_SPACE_RESERVATION_LOCK_FILE" 2>/dev/null || true
  exec {fd}>>"$SEND_SPACE_RESERVATION_LOCK_FILE" || return 0
  flock "$fd" || {
    eval "exec ${fd}>&-"
    return 0
  }
  reservation_file="$(send_space_reservation_file_for_job "$job_id")"
  rm -f "$reservation_file" >/dev/null 2>&1 || true
  flock -u "$fd" || true
  eval "exec ${fd}>&-"
}

send_space_reservation_exists_for_job() {
  local job_id="$1"
  local reservation_file fd exists=1

  [[ -n "$job_id" ]] || return 1
  mkdir -p "$SEND_SPACE_RESERVATION_DIR" >/dev/null 2>&1 || true
  : > "$SEND_SPACE_RESERVATION_LOCK_FILE" 2>/dev/null || true
  exec {fd}>>"$SEND_SPACE_RESERVATION_LOCK_FILE" || return 1
  flock "$fd" || {
    eval "exec ${fd}>&-"
    return 1
  }
  cleanup_stale_send_space_reservations_locked
  reservation_file="$(send_space_reservation_file_for_job "$job_id")"
  [[ -f "$reservation_file" ]] && exists=0
  flock -u "$fd" || true
  eval "exec ${fd}>&-"
  return "$exists"
}

adopt_send_space_reservation_for_job() {
  local job_id="$1"
  local pid="$2"
  local reservation_file fd
  local -A reservation=()

  [[ -n "$job_id" && "$pid" =~ ^[0-9]+$ ]] || return 1
  mkdir -p "$SEND_SPACE_RESERVATION_DIR" >/dev/null 2>&1 || return 1
  : > "$SEND_SPACE_RESERVATION_LOCK_FILE" 2>/dev/null || true
  exec {fd}>>"$SEND_SPACE_RESERVATION_LOCK_FILE" || return 1
  flock "$fd" || {
    eval "exec ${fd}>&-"
    return 1
  }
  cleanup_stale_send_space_reservations_locked
  reservation_file="$(send_space_reservation_file_for_job "$job_id")"
  if [[ ! -f "$reservation_file" ]] || ! job_load "$reservation_file" reservation; then
    flock -u "$fd" || true
    eval "exec ${fd}>&-"
    return 1
  fi
  reservation[PID]="$pid"
  reservation[ADOPTED_AT]="$(date +%s)"
  job_write "$reservation_file" reservation || {
    flock -u "$fd" || true
    eval "exec ${fd}>&-"
    return 1
  }
  flock -u "$fd" || true
  eval "exec ${fd}>&-"
  return 0
}

send_space_buffer_bytes() {
  local required_bytes="$1"
  local max_buffer=$((10 * 1024 * 1024 * 1024))
  local buffer

  [[ "$required_bytes" =~ ^[0-9]+$ ]] || required_bytes=0
  (( required_bytes > 0 )) || {
    printf '0'
    return 0
  }

  buffer=$(( required_bytes / 10 ))
  (( buffer <= max_buffer )) || buffer="$max_buffer"
  printf '%s' "$buffer"
}

send_worker_lock_count() {
  cleanup_stale_send_worker_locks worker
  find "$SEND_WORKER_RUNTIME_DIR" -maxdepth 1 -mindepth 1 -type d -name 'worker-*.lockdir' 2>/dev/null | wc -l | tr -d ' '
}

send_worker_role_slot_available() {
  local role="$1"
  local max_workers="$2"
  local count

  [[ "$max_workers" =~ ^[0-9]+$ ]] || max_workers="$DEFAULT_SEND_MAX_PARALLEL"
  (( max_workers >= 1 )) || max_workers=1
  count="$(send_worker_lock_count_for_role_locked "$role")"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  (( count < max_workers ))
}

pool_prep_worker_lock_count() {
  cleanup_stale_send_worker_locks pool_prep
  find "$SEND_WORKER_RUNTIME_DIR" -maxdepth 1 -mindepth 1 -type d -name 'pool-prep-*.lockdir' 2>/dev/null | wc -l | tr -d ' '
}

pool_prep_worker_slot_available() {
  local count
  count="$(pool_prep_worker_lock_count)"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  (( count < 8 ))
}

send_worker_lock_glob_for_role() {
  local role="$1"
  case "$role" in
    pool_prep) printf 'pool-prep-*.lockdir' ;;
    preflight) printf 'worker-preflight-*.lockdir' ;;
    transfer) printf 'worker-transfer-*.lockdir' ;;
    *) printf 'worker-*.lockdir' ;;
  esac
}

send_worker_lock_prefix_for_role() {
  local role="$1"
  case "$role" in
    pool_prep) printf 'pool-prep' ;;
    preflight) printf 'worker-preflight' ;;
    transfer) printf 'worker-transfer' ;;
    *) printf 'worker' ;;
  esac
}

cleanup_stale_send_worker_locks() {
  local role="$1"
  local glob lock_dir pid_file pid now_epoch mtime_epoch

  mkdir -p "$SEND_WORKER_RUNTIME_DIR" >/dev/null 2>&1 || true
  glob="$(send_worker_lock_glob_for_role "$role")"
  now_epoch="$(date +%s)"
  for lock_dir in "$SEND_WORKER_RUNTIME_DIR"/$glob; do
    [[ -d "$lock_dir" ]] || continue
    pid_file="${lock_dir}/pid"
    pid="$(sed -n '1p' "$pid_file" 2>/dev/null || true)"
    if [[ -n "$pid" ]]; then
      send_attempt_alive "$pid" || rm -rf "$lock_dir" >/dev/null 2>&1 || true
      continue
    fi
    mtime_epoch="$(stat -c %Y "$lock_dir" 2>/dev/null || stat -f %m "$lock_dir" 2>/dev/null || echo "$now_epoch")"
    [[ "$mtime_epoch" =~ ^[0-9]+$ ]] || mtime_epoch="$now_epoch"
    if (( now_epoch - mtime_epoch > 300 )); then
      rm -rf "$lock_dir" >/dev/null 2>&1 || true
    fi
  done
}

send_worker_lock_count_for_role_locked() {
  local role="$1"
  local glob

  cleanup_stale_send_worker_locks "$role"
  glob="$(send_worker_lock_glob_for_role "$role")"
  find "$SEND_WORKER_RUNTIME_DIR" -maxdepth 1 -mindepth 1 -type d -name "$glob" 2>/dev/null | wc -l | tr -d ' '
}

acquire_send_worker_launch_lock() {
  mkdir -p "$RUNTIME_DIR" || return 1
  exec {SEND_LAUNCH_FD}>"${SEND_WORKER_LAUNCH_LOCK_DIR}.flock" || return 1
  flock -x -w 3 "$SEND_LAUNCH_FD" || { exec {SEND_LAUNCH_FD}>&-; return 1; }
}
release_send_worker_launch_lock() { exec {SEND_LAUNCH_FD}>&-; }

acquire_send_worker_launch_slot() {
  local role="$1"
  local max_workers="$2"
  local result_var="$3"
  local count prefix lock_dir

  printf -v "$result_var" ''
  [[ "$max_workers" =~ ^[0-9]+$ ]] || return 1
  (( max_workers >= 1 )) || max_workers=1
  mkdir -p "$SEND_WORKER_RUNTIME_DIR" >/dev/null 2>&1 || return 1
  acquire_send_worker_launch_lock || return 1

  count="$(send_worker_lock_count_for_role_locked "$role")"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  if (( count >= max_workers )); then
    release_send_worker_launch_lock
    return 1
  fi

  prefix="$(send_worker_lock_prefix_for_role "$role")"
  lock_dir="${SEND_WORKER_RUNTIME_DIR}/${prefix}-launch-${$}-$(date +%s)-${RANDOM}.lockdir"
  if ! mkdir "$lock_dir" 2>/dev/null; then
    release_send_worker_launch_lock
    return 1
  fi
  : > "${lock_dir}/pid" 2>/dev/null || true
  printf -v "$result_var" '%s' "$lock_dir"

  release_send_worker_launch_lock
  return 0
}

release_send_worker_launch_slot() {
  local lock_dir="$1"

  [[ -n "$lock_dir" ]] || return 0
  case "$lock_dir" in
    "$SEND_WORKER_RUNTIME_DIR"/worker-*.lockdir|"$SEND_WORKER_RUNTIME_DIR"/pool-prep-*.lockdir)
      rm -rf "$lock_dir" >/dev/null 2>&1 || true
      ;;
  esac
}

delete_worker_running() {
  delete_queue_daemon_running
}

shared_send_log_safe_to_compact() {
  local count

  count="$(send_worker_lock_count)"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  count=$(( count + $(pool_prep_worker_lock_count) ))
  (( count == 0 )) || return 1
  ! delete_worker_running
}

compact_shared_send_log_if_safe() {
  shared_send_log_safe_to_compact || return 0
  zfsas_log_prepare_for_append "$LOG_FILE" "$LOG_ARCHIVE_FILE" "$SEND_LOG_MAX_BYTES" 800 20 "$SEND_LOG_ARCHIVE_MAX_BYTES"
}

acquire_queue_manager_lock() {
  mkdir -p "$RUNTIME_DIR" || return 1
  exec {QUEUE_MANAGER_FD}>"${QUEUE_MANAGER_LOCK_DIR}.flock" || return 1
  flock -n "$QUEUE_MANAGER_FD" || { exec {QUEUE_MANAGER_FD}>&-; return 1; }
  mkdir -p "$QUEUE_MANAGER_LOCK_DIR"
  printf '%s\n' "$$" > "$QUEUE_MANAGER_LOCK_DIR/pid"
}

queue_manager_running() {
  local pid
  pid="$(sed -n '1p' "${QUEUE_MANAGER_LOCK_DIR}/pid" 2>/dev/null || true)"
  [[ -n "$pid" ]] && process_alive "$pid"
}

release_queue_manager_lock() {
  local pid
  pid="$(sed -n '1p' "${QUEUE_MANAGER_LOCK_DIR}/pid" 2>/dev/null || true)"
  [[ "$pid" == "$$" ]] || return 0
  rm -f "$QUEUE_MANAGER_LOCK_DIR/pid"
  flock -u "$QUEUE_MANAGER_FD"
  exec {QUEUE_MANAGER_FD}>&-
}

send_queue_has_active_work() {
  local file state job_type
  local -A queued_job=()

  while IFS= read -r file; do
    queued_job=()
    job_load "$file" queued_job || continue
    job_type="$(job_get queued_job JOB_TYPE)"
    [[ "$job_type" == "send" ]] || continue
    state="$(job_get queued_job STATE)"
    case "$state" in
      queued|running|retry_wait)
        return 0
        ;;
    esac
  done < <(list_job_files)

  return 1
}

send_or_delete_queue_has_active_work() {
  send_queue_has_active_work && return 0
  delete_queue_has_backlog && return 0
  delete_worker_running && return 0
  (( $(send_worker_lock_count) > 0 )) && return 0
  (( $(pool_prep_worker_lock_count) > 0 )) && return 0
  return 1
}

prep_lock_dir_for_pool() {
  local pool="$1"
  printf '%s/pool-%s.lockdir' "$PREP_LOCKS_DIR" "$(printf '%s' "$pool" | tr -c 'A-Za-z0-9._-' '_')"
}

acquire_pool_prep_lock() {
  local pool="$1"
  local lock_dir pid_file pid

  lock_dir="$(prep_lock_dir_for_pool "$pool")"
  pid_file="${lock_dir}/pid"

  if mkdir "$lock_dir" 2>/dev/null; then
    printf '%s\n' "$$" > "$pid_file" 2>/dev/null || true
    return 0
  fi

  pid="$(sed -n '1p' "$pid_file" 2>/dev/null || true)"
  if ! process_alive "$pid"; then
    rm -rf "$lock_dir" >/dev/null 2>&1 || true
    if mkdir "$lock_dir" 2>/dev/null; then
      printf '%s\n' "$$" > "$pid_file" 2>/dev/null || true
      return 0
    fi
  fi

  return 1
}

release_pool_prep_lock() {
  local pool="$1"
  rm -rf "$(prep_lock_dir_for_pool "$pool")" >/dev/null 2>&1 || true
}

autosnapshot_run_active() {
  local pid=""

  [[ -f "$AUTOSNAPSHOT_ACTIVE_FILE" ]] || return 1
  pid="$(sed -n 's/^PID=//p' "$AUTOSNAPSHOT_ACTIVE_FILE" 2>/dev/null | head -n 1)"
  if [[ "$pid" =~ ^[0-9]+$ ]] && kill -0 "$pid" >/dev/null 2>&1; then
    return 0
  fi

  rm -f "$AUTOSNAPSHOT_ACTIVE_FILE" >/dev/null 2>&1 || true
  return 1
}

snapshot_userrefs_count() {
  local snapshot="$1"
  local value

  value="$(zfs get -H -p -o value userrefs "$snapshot" 2>/dev/null || true)"
  [[ "$value" =~ ^[0-9]+$ ]] || value=0
  printf '%s' "$value"
}

snapshot_has_clones() {
  local snapshot="$1"
  local clones

  clones="$(zfs get -H -o value clones "$snapshot" 2>/dev/null || true)"
  clones="$(trim "$clones")"
  [[ -n "$clones" && "$clones" != "-" ]]
}

snapshot_written_bytes() {
  local snapshot="$1"
  local value

  value="$(zfs get -H -p -o value written "$snapshot" 2>/dev/null || true)"
  [[ "$value" =~ ^[0-9]+$ ]] || value=0
  printf '%s' "$value"
}

snapshot_referenced_bytes() {
  local snapshot="$1"
  local value

  value="$(zfs get -H -p -o value referenced "$snapshot" 2>/dev/null || true)"
  [[ "$value" =~ ^[0-9]+$ ]] || value=0
  printf '%s' "$value"
}

estimate_incremental_snapshot_written_bytes() {
  local base_snapshot="$1"
  local snapshot="$2"
  local dataset base_epoch target_epoch snap_name snap_epoch total=0

  dataset="${snapshot%@*}"
  load_send_dataset_snapshot_cache "$dataset"
  base_epoch="${SEND_SNAPSHOT_CREATION_MAP[$base_snapshot]:-0}"
  target_epoch="${SEND_SNAPSHOT_CREATION_MAP[$snapshot]:-0}"
  [[ "$base_epoch" =~ ^[0-9]+$ && "$target_epoch" =~ ^[0-9]+$ ]] || {
    printf '0'
    return 1
  }

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" && "$snap_epoch" =~ ^[0-9]+$ ]] || continue
    (( snap_epoch > base_epoch && snap_epoch <= target_epoch )) || continue
    total=$(( total + $(send_snapshot_written_bytes_cached "$snap_name") ))
  done <<< "${SEND_DATASET_SNAPSHOT_LINES_ASC[$dataset]}"

  printf '%s' "$total"
}

estimate_zfs_send_stream_bytes() {
  local base_snapshot="$1"
  local snapshot="$2"
  local output value

  if [[ -n "$base_snapshot" ]]; then
    output="$(zfs send -nP -I "$base_snapshot" "$snapshot" 2>&1 || true)"
  else
    output="$(zfs send -nP "$snapshot" 2>&1 || true)"
  fi

  value="$(awk '
    $1 == "size" && $2 ~ /^[0-9]+$/ { size = $2 }
    END { if (size != "") print size }
  ' <<< "$output")"
  if [[ "$value" =~ ^[0-9]+$ ]]; then
    printf '%s' "$value"
    return 0
  fi

  if [[ -n "$base_snapshot" ]]; then
    value="$(estimate_incremental_snapshot_written_bytes "$base_snapshot" "$snapshot" 2>/dev/null || true)"
    if [[ "$value" =~ ^[0-9]+$ && "$value" != "0" ]]; then
      printf '%s' "$value"
      return 0
    fi
    value="$(send_snapshot_written_bytes_cached "$snapshot")"
  else
    value="$(snapshot_referenced_bytes "$snapshot")"
    if [[ ! "$value" =~ ^[0-9]+$ || "$value" == "0" ]]; then
      value="$(send_snapshot_written_bytes_cached "$snapshot")"
    fi
  fi

  [[ "$value" =~ ^[0-9]+$ ]] || value=0
  printf '%s' "$value"
}

clear_send_cleanup_caches() {
  SEND_DATASET_SNAPSHOT_LINES_ASC=()
  SEND_DATASET_SNAPSHOT_LINES_DESC=()
  SEND_DATASET_SNAPSHOT_CACHE_TRANSPORT=()
  SEND_SNAPSHOT_CREATION_MAP=()
  SEND_SNAPSHOT_WRITTEN_MAP=()
  SEND_SNAPSHOT_USERREFS_MAP=()
  SEND_SNAPSHOT_HAS_CLONES_MAP=()
  SEND_SNAPSHOT_GUID_MAP=()
  SEND_SNAPSHOT_CREATETXG_MAP=()
  SEND_CHECKPOINT_RECLAIM_CACHE=()
  SEND_DESTINATION_DATASETS_BY_SCHEDULE=()
  SEND_EPOCH_DAY_KEY_CACHE=()
  SEND_EPOCH_WEEK_KEY_CACHE=()
  reset_send_protected_basename_cache
  delete_queue_reset_index
}

load_send_dataset_snapshot_cache() {
  load_send_dataset_snapshot_cache_for_transport "$1" "local"
}

load_send_dataset_snapshot_cache_for_transport() {
  local dataset="$1"
  local transport="${2:-local}"
  local metadata snap property value asc_lines="" desc_lines="" listed_snap command
  local -A creation_map=()

  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  if [[ -n "${SEND_DATASET_SNAPSHOT_LINES_ASC[$dataset]+set}" && "${SEND_DATASET_SNAPSHOT_CACHE_TRANSPORT[$dataset]:-local}" == "$transport" ]]; then
    return 0
  fi
  if [[ "$transport" == "ssh" ]]; then
    if build_ssh_zfs_command "zfs get -H -p -d 1 -o name,property,value -t snapshot creation,written,userrefs,clones,guid,createtxg $(shell_quote_word "$dataset") 2>/dev/null" command; then
      metadata="$(eval "$command" 2>/dev/null || true)"
    else
      metadata=""
    fi
  else
    metadata="$(zfs get -H -p -d 1 -o name,property,value -t snapshot creation,written,userrefs,clones,guid,createtxg "$dataset" 2>/dev/null || true)"
  fi

  while IFS=$'\t' read -r snap property value; do
    [[ -n "$snap" && -n "$property" ]] || continue
    [[ "$snap" == *"@"* ]] || continue
    [[ "${snap%@*}" == "$dataset" ]] || continue

    case "$property" in
      creation)
        creation_map["$snap"]="$value"
        SEND_SNAPSHOT_CREATION_MAP["$snap"]="$value"
        ;;
      written)
        SEND_SNAPSHOT_WRITTEN_MAP["$snap"]="$value"
        ;;
      userrefs)
        SEND_SNAPSHOT_USERREFS_MAP["$snap"]="$value"
        ;;
      clones)
        value="$(trim "$value")"
        if [[ -n "$value" && "$value" != "-" ]]; then
          SEND_SNAPSHOT_HAS_CLONES_MAP["$snap"]="1"
        else
          SEND_SNAPSHOT_HAS_CLONES_MAP["$snap"]="0"
        fi
        ;;
      guid)
        SEND_SNAPSHOT_GUID_MAP["$snap"]="$value"
        ;;
      createtxg)
        SEND_SNAPSHOT_CREATETXG_MAP["$snap"]="$value"
        ;;
    esac
  done <<< "$metadata"

  if (( ${#creation_map[@]} > 0 )); then
    while IFS= read -r listed_snap; do
      [[ -n "$listed_snap" ]] || continue
      asc_lines+="${listed_snap}"$'\t'"${creation_map[$listed_snap]}"$'\n'
    done < <(printf '%s\n' "${!creation_map[@]}")
    asc_lines="$(printf '%s' "$asc_lines" | LC_ALL=C sort -t $'\t' -k2,2n || true)"
    desc_lines="$(printf '%s' "$asc_lines" | awk '{ lines[NR] = $0 } END { for (i = NR; i > 0; i--) print lines[i] }' || true)"
  fi

  SEND_DATASET_SNAPSHOT_LINES_ASC["$dataset"]="$asc_lines"
  SEND_DATASET_SNAPSHOT_LINES_DESC["$dataset"]="$desc_lines"
  SEND_DATASET_SNAPSHOT_CACHE_TRANSPORT["$dataset"]="$transport"
}

send_snapshot_written_bytes_cached() {
  local snapshot="$1"
  local transport="${2:-local}"
  local dataset value
  dataset="${snapshot%@*}"
  load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"
  value="${SEND_SNAPSHOT_WRITTEN_MAP[$snapshot]:-}"
  if [[ "$value" =~ ^[0-9]+$ ]]; then
    printf '%s' "$value"
    return 0
  fi
  snapshot_written_bytes "$snapshot"
}

send_snapshot_userrefs_count_cached() {
  local snapshot="$1"
  local transport="${2:-local}"
  local dataset value
  dataset="${snapshot%@*}"
  load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"
  value="${SEND_SNAPSHOT_USERREFS_MAP[$snapshot]:-}"
  if [[ "$value" =~ ^[0-9]+$ ]]; then
    printf '%s' "$value"
    return 0
  fi
  snapshot_userrefs_count "$snapshot"
}

send_snapshot_has_clones_cached() {
  local snapshot="$1"
  local transport="${2:-local}"
  local dataset value
  dataset="${snapshot%@*}"
  load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"
  value="${SEND_SNAPSHOT_HAS_CLONES_MAP[$snapshot]:-}"
  if [[ "$value" == "1" ]]; then
    return 0
  fi
  if [[ "$value" == "0" ]]; then
    return 1
  fi
  snapshot_has_clones "$snapshot"
}

zfs_get_snapshot_props_cached() {
  local snapshot="$1"
  local result_name="$2"
  local transport="${3:-local}"
  local dataset creation guid createtxg
  local -n result_ref="$result_name"

  dataset="${snapshot%@*}"
  load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"

  creation="${SEND_SNAPSHOT_CREATION_MAP[$snapshot]:-}"
  guid="${SEND_SNAPSHOT_GUID_MAP[$snapshot]:-}"
  createtxg="${SEND_SNAPSHOT_CREATETXG_MAP[$snapshot]:-}"

  if [[ -n "$guid" ]]; then
    result_ref=()
    [[ -n "$creation" ]] && result_ref[creation]="$creation"
    [[ -n "$guid" ]] && result_ref[guid]="$guid"
    [[ -n "$createtxg" ]] && result_ref[createtxg]="$createtxg"
    return 0
  fi

  zfs_get_snapshot_props "$snapshot" "$result_name"
}

send_day_key_for_epoch() {
  local epoch="$1"
  local key="${SEND_EPOCH_DAY_KEY_CACHE[$epoch]:-}"
  if [[ -n "$key" ]]; then
    printf '%s' "$key"
    return 0
  fi
  key="$(date -d @"$epoch" +%Y-%m-%d)"
  SEND_EPOCH_DAY_KEY_CACHE["$epoch"]="$key"
  printf '%s' "$key"
}

send_week_key_for_epoch() {
  local epoch="$1"
  local key="${SEND_EPOCH_WEEK_KEY_CACHE[$epoch]:-}"
  if [[ -n "$key" ]]; then
    printf '%s' "$key"
    return 0
  fi
  key="$(date -d @"$epoch" +%Y-%W)"
  SEND_EPOCH_WEEK_KEY_CACHE["$epoch"]="$key"
  printf '%s' "$key"
}

send_retention_keep_all_seconds() {
  printf '%s' $(( SEND_KEEP_ALL_FOR_DAYS * 86400 ))
}

send_retention_keep_daily_until_seconds() {
  printf '%s' $(( SEND_KEEP_DAILY_UNTIL_DAYS * 86400 ))
}

send_retention_keep_weekly_until_seconds() {
  printf '%s' $(( SEND_KEEP_WEEKLY_UNTIL_DAYS * 86400 ))
}

# These arguments are fixed by the callers below. Preserve the command status
# even when a failed local or remote read printed a plausible number.
read_capacity_property() {
  local dataset="$1" transport="$2" property="$3" command value
  local -a query
  case "$property" in
    freeing) query=(zpool get -H -p -o value freeing) ;;
    avail) query=(zfs list -H -p -o avail) ;;
    quota|used|refquota|referenced) query=(zfs get -H -p -o value "$property") ;;
    *) return 1 ;;
  esac
  case "$transport" in
    local) value="$("${query[@]}" "$dataset" 2>/dev/null)" || return 1 ;;
    ssh)
      build_ssh_zfs_command "${query[*]} $(shell_quote_word "$dataset") 2>/dev/null" command || return 1
      value="$(eval "$command" 2>/dev/null)" || return 1
      ;;
    *) return 1 ;;
  esac
  if [[ "$property" == quota || "$property" == refquota ]]; then
    [[ "$value" != - && "$value" != none ]] || value=0
  fi
  [[ "$value" =~ ^(0|[1-9][0-9]{0,17})$ ]] || return 1
  printf '%s' "$value"
}

get_pool_freeing_for_transport() {
  read_capacity_property "$1" "${2:-local}" freeing
}

emit_dataset_capacity_constraints_for_transport() {
  local dataset="$1" transport="${2:-local}" pool="${1%%/*}"
  local current avail freeing limit used constraints
  avail="$(read_capacity_property "$pool" "$transport" avail)" || return 1
  freeing="$(get_pool_freeing_for_transport "$pool" "$transport")" || return 1
  printf -v constraints 'pool:%s\t%s\n' "$pool" "$((avail + freeing))"
  current="$dataset"
  while :; do
    limit="$(read_capacity_property "$current" "$transport" quota)" || return 1
    if (( limit > 0 )); then
      # A quota includes descendants and snapshots. usedbydataset omits both.
      used="$(read_capacity_property "$current" "$transport" used)" || return 1
      printf -v constraints '%squota:%s\t%s\n' "$constraints" "$current" "$((limit > used ? limit - used : 0))"
    fi
    [[ "$current" == "$pool" ]] && break
    current="${current%/*}"
  done
  limit="$(read_capacity_property "$dataset" "$transport" refquota)" || return 1
  if (( limit > 0 )); then
    used="$(read_capacity_property "$dataset" "$transport" referenced)" || return 1
    printf -v constraints '%srefquota:%s\t%s\n' "$constraints" "$dataset" "$((limit > used ? limit - used : 0))"
  fi
  printf '%s' "$constraints"
}

get_dataset_active_constraints() {
  local dataset="$1"
  local delta_map_name="$2"
  local effective_var_name="$3"
  local active_constraints_var_name="$4"
  local token base adjusted constraints best_value="" transport="${5:-local}"
  local -n delta_ref="$delta_map_name"
  local -n active_constraints_ref="$active_constraints_var_name"

  active_constraints_ref=()
  constraints="$(emit_dataset_capacity_constraints_for_transport "$dataset" "$transport")" || return 1
  while IFS=$'\t' read -r token base; do
    [[ -n "$token" && "$base" =~ ^[0-9]+$ ]] || continue
    adjusted=$(( base + ${delta_ref[$token]:-0} ))
    (( adjusted >= 0 )) || adjusted=0

    if [[ -z "$best_value" ]] || (( adjusted < best_value )); then
      best_value="$adjusted"
      active_constraints_ref=("$token")
    elif (( adjusted == best_value )); then
      active_constraints_ref+=("$token")
    fi
  done <<< "$constraints"

  [[ -n "$best_value" ]] || {
    printf -v "$effective_var_name" ''
    return 1
  }

  printf -v "$effective_var_name" '%s' "$best_value"
  return 0
}

nearest_existing_dataset_ancestor_for_transport() {
  local dataset="$1"
  local transport="${2:-local}"
  local current="$dataset"

  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  while [[ -n "$current" ]]; do
    case "$transport" in
      local)
        zfs list -H -o name "$current" >/dev/null 2>&1 && {
          echo "$current"
          return 0
        }
        ;;
      ssh)
        ssh_dataset_exists "$current" && {
          echo "$current"
          return 0
        }
        ;;
      *)
        return 1
        ;;
    esac

    [[ "$current" == */* ]] || break
    current="${current%/*}"
  done

  return 1
}

dataset_is_within_scope() {
  local dataset="$1"
  local scope="$2"
  [[ "$dataset" == "$scope" || "$dataset" == "$scope/"* ]]
}

candidate_affects_constraint() {
  local dataset="$1"
  local constraint="$2"
  local scope

  case "$constraint" in
    pool:*) [[ "${dataset%%/*}" == "${constraint#pool:}" ]] ;;
    quota:*) scope="${constraint#quota:}"; dataset_is_within_scope "$dataset" "$scope" ;;
    refquota:*) return 1 ;;
    *) return 1 ;;
  esac
}

send_space_reservation_affects_constraint() {
  local dataset="$1"
  local constraint="$2"
  local scope

  case "$constraint" in
    pool:*) [[ "${dataset%%/*}" == "${constraint#pool:}" ]] ;;
    quota:*) scope="${constraint#quota:}"; dataset_is_within_scope "$dataset" "$scope" ;;
    refquota:*) scope="${constraint#refquota:}"; [[ "$dataset" == "$scope" ]] ;;
    *) return 1 ;;
  esac
}

candidate_affects_any_constraint() {
  local dataset="$1"
  local constraints_name="$2"
  local -n constraints_ref="$constraints_name"
  local constraint

  for constraint in "${constraints_ref[@]}"; do
    if candidate_affects_constraint "$dataset" "$constraint"; then
      return 0
    fi
  done
  return 1
}

dd_status_progress_supported() {
  local help
  command -v dd >/dev/null 2>&1 || return 1
  help="$(dd --help 2>&1 || true)"
  [[ "$help" == *"status="* && "$help" == *"progress"* ]]
}

report_zfs_send_progress_bytes() {
  local copied_bytes="$1"
  local total_bytes="$2"
  local start_percent="$3"
  local end_percent="$4"
  local span percent

  [[ "$copied_bytes" =~ ^[0-9]+$ ]] || return 0
  [[ "$total_bytes" =~ ^[0-9]+$ ]] || return 0
  (( total_bytes > 0 )) || return 0
  [[ "$start_percent" =~ ^[0-9]+$ ]] || start_percent=0
  [[ "$end_percent" =~ ^[0-9]+$ ]] || end_percent=99
  (( end_percent > start_percent )) || end_percent=$((start_percent + 1))

  span=$((end_percent - start_percent))
  percent=$((start_percent + (copied_bytes * span / total_bytes)))
  (( percent < start_percent )) && percent="$start_percent"
  (( percent > end_percent )) && percent="$end_percent"

  if declare -F set_job_progress >/dev/null 2>&1; then
    # Progress is advisory and must never publish a stale lifecycle record.
    local progress_tmp
    progress_tmp="$(mktemp "${CURRENT_JOB_PATH}.progress.XXXXXX")" || return 0
    printf '%s %s\n' "${job[ATTEMPT_TOKEN]:-}" "$percent" > "$progress_tmp"
    mv "$progress_tmp" "${CURRENT_JOB_PATH}.progress"
  fi
}

monitor_dd_zfs_send_progress() {
  local total_bytes="$1"
  local start_percent="$2"
  local end_percent="$3"
  local line copied_bytes percent last_percent=-1

  while IFS= read -r line; do
    [[ "$line" =~ ^[[:space:]]*([0-9]+)[[:space:]]+bytes ]] || continue
    copied_bytes="${BASH_REMATCH[1]}"
    [[ "$total_bytes" =~ ^[0-9]+$ && "$total_bytes" != "0" ]] || continue
    percent=$((start_percent + (copied_bytes * (end_percent - start_percent) / total_bytes)))
    (( percent < start_percent )) && percent="$start_percent"
    (( percent > end_percent )) && percent="$end_percent"
    (( percent == last_percent )) && continue
    last_percent="$percent"
    report_zfs_send_progress_bytes "$copied_bytes" "$total_bytes" "$start_percent" "$end_percent"
  done < <(tr '\r' '\n')
}

send_transport_for_current_job() {
  local transport
  transport="$(job_get job SEND_TRANSPORT local)"
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  case "$transport" in
    local|ssh|spiped)
      printf '%s' "$transport"
      return 0
      ;;
  esac
  printf '%s' "$transport"
  return 1
}

is_valid_transport_host() {
  [[ "$1" =~ ^[A-Za-z0-9._:-]+$ ]]
}

is_valid_ssh_user() {
  [[ "$1" =~ ^[A-Za-z0-9._-]+$ ]]
}

is_valid_transport_key_path() {
  local key_path="$1"
  [[ "$key_path" == /* ]] || return 1
  [[ "$key_path" != *$'\n'* && "$key_path" != *$'\r'* ]]
}

shell_quote_word() {
  printf '%q' "$1"
}

build_ssh_zfs_command() {
  local remote_zfs_command="$1"
  local result_var="$2"
  local ssh_host="$SEND_SSH_HOST"
  local ssh_port="${SEND_SSH_PORT:-$DEFAULT_SEND_SSH_PORT}"
  local ssh_user="${SEND_SSH_USER:-$DEFAULT_SEND_SSH_USER}"
  local ssh_key_path="$SEND_SSH_KEY_PATH"
  local remote_target built_command part
  local -a ssh_parts=(ssh -o BatchMode=yes -o PasswordAuthentication=no -o StrictHostKeyChecking=yes -o UpdateHostKeys=no)

  printf -v "$result_var" ''
  [[ -n "$remote_zfs_command" ]] || return 1
  is_valid_transport_host "$ssh_host" || return 1
  is_valid_ssh_user "$ssh_user" || return 1
  zfsas_decimal_setting ssh_port 1 65535 || return 1

  ssh_parts+=(-p "$ssh_port")
  if [[ -n "$ssh_key_path" ]]; then
    is_valid_transport_key_path "$ssh_key_path" || return 1
    ssh_parts+=(-i "$ssh_key_path")
  fi
  remote_target="${ssh_user}@${ssh_host}"

  built_command=""
  for part in "${ssh_parts[@]}"; do
    built_command+="$(shell_quote_word "$part") "
  done
  built_command+="$(shell_quote_word "$remote_target") $(shell_quote_word "$remote_zfs_command")"
  printf -v "$result_var" '%s' "$built_command"
  return 0
}

build_ssh_receive_command() {
  local destination="$1"
  local result_var="$2"
  local remote_receive

  printf -v "$result_var" ''
  is_valid_dataset_name "$destination" || return 1
  # -s preserves partial receive state and exposes receive_resume_token after
  # an interrupted stream, allowing zfs send -t to resume rather than resend.
  remote_receive="zfs receive -s -u -o readonly=on -- $(shell_quote_word "$destination")"
  build_ssh_zfs_command "$remote_receive" "$result_var"
}

spiped_sender_settings_ready() {
  local message_var="${1:-}"
  local remote_host="$SEND_SPIPED_REMOTE_HOST"
  local remote_port="${SEND_SPIPED_REMOTE_PORT:-$DEFAULT_SEND_SPIPED_REMOTE_PORT}"
  local key_path="$SEND_SPIPED_KEY_PATH"

  [[ -n "$message_var" ]] && printf -v "$message_var" ''
  if [[ -z "$remote_host" ]]; then
    [[ -n "$message_var" ]] && printf -v "$message_var" 'spiped remote host is required'
    return 1
  fi
  if ! is_valid_transport_host "$remote_host"; then
    [[ -n "$message_var" ]] && printf -v "$message_var" 'spiped remote host is invalid'
    return 1
  fi
  if ! zfsas_decimal_setting remote_port 1 65535; then
    [[ -n "$message_var" ]] && printf -v "$message_var" 'spiped remote port is invalid'
    return 1
  fi
  if [[ -z "$key_path" ]]; then
    [[ -n "$message_var" ]] && printf -v "$message_var" 'spiped key path is required'
    return 1
  fi
  if ! is_valid_transport_key_path "$key_path"; then
    [[ -n "$message_var" ]] && printf -v "$message_var" 'spiped key path is invalid'
    return 1
  fi
  return 0
}

ssh_dataset_exists() {
  local dataset="$1"
  local command
  is_valid_dataset_name "$dataset" || return 1
  build_ssh_zfs_command "zfs list -H -o name -- $(shell_quote_word "$dataset") >/dev/null" command || return 1
  eval "$command" >/dev/null 2>&1
}

# Return 0 with a saved token, 1 when no partial receive exists, and 2 when
# receiver state cannot be established safely.  A remote query error must not
# be mistaken for an empty resume token, or a new receive could replace state.
ssh_receive_resume_token() {
  local dataset="$1"
  local result_var="$2"
  local command output rc
  local absent_marker="__ZFSAS_RECEIVER_DATASET_ABSENT__"
  local remote_probe

  printf -v "$result_var" ''
  is_valid_dataset_name "$dataset" || return 2
  # Positively distinguish an absent receiver dataset from a failed probe.
  # zfs receive -F must never be allowed after an ambiguous SSH/ZFS failure.
  remote_probe="probe_error=\$(zfs list -H -o name -- $(shell_quote_word "$dataset") 2>&1); probe_rc=\$?; if [ \"\$probe_rc\" -eq 0 ]; then zfs get -H -o value receive_resume_token -- $(shell_quote_word "$dataset"); else case \"\$probe_error\" in *\"dataset does not exist\"*) printf '%s\\n' $(shell_quote_word "$absent_marker");; *) printf '%s\\n' \"\$probe_error\" >&2; exit \"\$probe_rc\";; esac; fi"
  build_ssh_zfs_command "$remote_probe" command || return 2
  output="$(eval "$command" 2>/dev/null)"
  rc=$?
  (( rc == 0 )) || return 2
  output="$(trim "$output")"
  [[ "$output" != "$absent_marker" ]] || return 1
  [[ -n "$output" && "$output" != "-" && "$output" != "none" ]] || return 1
  [[ "$output" != *$'\n'* && "$output" != *$'\r'* ]] || return 2
  printf -v "$result_var" '%s' "$output"
  return 0
}

# zfs send -nvt validates the token against local source snapshots and reports
# the source snapshot it will complete.  Do not resume a token for a different
# scheduled checkpoint; that situation needs operator resolution, not -F.
resume_token_target_snapshot() {
  local resume_token="$1"
  local result_var="$2"
  local inspection line candidate=""

  printf -v "$result_var" ''
  [[ -n "$resume_token" && "$resume_token" != *$'\n'* && "$resume_token" != *$'\r'* ]] || return 1
  inspection="$(zfs send -nvt "$resume_token" 2>&1)" || return 1
  while IFS= read -r line; do
    if [[ "$line" =~ ^[[:space:]]*toname[[:space:]]*=[[:space:]]*(.+)$ ]]; then
      candidate="$(trim "${BASH_REMATCH[1]}")"
      break
    fi
  done <<<"$inspection"
  is_valid_snapshot_name "$candidate" || return 1
  printf -v "$result_var" '%s' "$candidate"
  return 0
}

ssh_snapshot_exists() {
  local snapshot="$1"
  local command
  is_valid_snapshot_name "$snapshot" || return 1
  build_ssh_zfs_command "zfs list -H -o name -t snapshot -- $(shell_quote_word "$snapshot") >/dev/null" command || return 1
  eval "$command" >/dev/null 2>&1
}

ssh_dataset_has_any_snapshots() {
  local dataset="$1"
  local output command
  is_valid_dataset_name "$dataset" || return 1
  build_ssh_zfs_command "zfs list -H -t snapshot -o name -r -- $(shell_quote_word "$dataset") 2>/dev/null" command || return 1
  output="$(eval "$command" 2>/dev/null || true)"
  [[ -n "$output" ]]
}

ssh_snapshot_inventory() {
  local dataset="$1"
  local command
  is_valid_dataset_name "$dataset" || return 1
  build_ssh_zfs_command "zfs list -H -p -s creation -t snapshot -o name,creation -d 1 -- $(shell_quote_word "$dataset") 2>/dev/null" command || return 1
  eval "$command" 2>/dev/null || true
}

ssh_dataset_tree_inventory() {
  local dataset="$1"
  local include_children="${2:-0}"
  local command recursive_flag=""

  is_valid_dataset_name "$dataset" || return 1
  if [[ "$include_children" == "1" ]]; then
    recursive_flag="-r "
  fi
  build_ssh_zfs_command "zfs list -H -o name -t filesystem,volume ${recursive_flag}-- $(shell_quote_word "$dataset") 2>/dev/null" command || return 1
  eval "$command" 2>/dev/null || true
}

zfs_guid_for_transport() {
  local name="$1" transport="${2:-local}" command value
  if [[ "$transport" == ssh ]]; then
    build_ssh_zfs_command "zfs get -H -p -o value guid -- $(shell_quote_word "$name")" command || return 1
    value="$(eval "$command" 2>/dev/null)" || return 1
  else
    value="$(zfs get -H -p -o value guid -- "$name" 2>/dev/null)" || return 1
  fi
  [[ "$value" =~ ^[0-9]+$ && "$value" != 0 ]] || return 1
  printf '%s' "$value"
}

snapshots_have_same_guid() {
  local source="$1" destination="$2" transport="${3:-local}" source_guid dest_guid
  source_guid="$(zfs_guid_for_transport "$source" local)" || return 1
  dest_guid="$(zfs_guid_for_transport "$destination" "$transport")" || return 1
  [[ "$source_guid" == "$dest_guid" ]]
}

local_receive_resume_token() {
  local dataset="$1" result_var="$2" output
  printf -v "$result_var" ''
  if ! output="$(zfs list -H -o name -- "$dataset" 2>&1)"; then
    [[ "$output" == *"dataset does not exist"* ]] && return 1
    return 2
  fi
  output="$(zfs get -H -o value receive_resume_token -- "$dataset" 2>/dev/null)" || return 2
  [[ "$output" == '-' ]] && return 1
  [[ -n "$output" && "$output" != *$'\n'* ]] || return 2
  printf -v "$result_var" '%s' "$output"
}

validate_send_identities() {
  local base="$1" snapshot="$2" destination="$3" transport="$4" actual
  # Recheck the planned source and dataset identities immediately before execution.
  actual="$(zfs_guid_for_transport "$snapshot")" || return 1
  [[ -z "${job[SEND_PLAN_SOURCE_GUID]:-}" || "$actual" == "${job[SEND_PLAN_SOURCE_GUID]}" ]] || return 1
  if [[ -n "${job[SEND_PLAN_SOURCE_DATASET_GUID]:-}" ]]; then
    actual="$(zfs_guid_for_transport "${snapshot%@*}")" || return 1
    [[ "$actual" == "${job[SEND_PLAN_SOURCE_DATASET_GUID]}" ]] || return 1
  fi
  if [[ -n "$base" ]]; then
    if [[ -n "${job[SEND_PLAN_BASE_GUID]:-}" ]]; then
      actual="$(zfs_guid_for_transport "$base")" || return 1
      [[ "$actual" == "${job[SEND_PLAN_BASE_GUID]}" ]] || return 1
    fi
    snapshots_have_same_guid "$base" "${destination}@${base##*@}" "$transport" || {
      log "Refusing incremental receive: source and destination base GUIDs differ."
      return 1
    }
  fi
  if [[ -n "${job[SEND_RESUME_BASE_GUID]:-}" ]]; then
    actual="$(zfs_guid_for_transport "${job[SEND_RESUME_BASE_SNAPSHOT]}")" || return 1
    [[ "$actual" == "${job[SEND_RESUME_BASE_GUID]}" ]] || return 1
  fi
  if [[ -n "${job[SEND_PLAN_DEST_GUID]:-}" && "${job[SEND_PLAN_DEST_GUID]}" != absent ]]; then
    actual="$(zfs_guid_for_transport "$destination" "$transport")" || return 1
    [[ "$actual" == "${job[SEND_PLAN_DEST_GUID]}" ]] || return 1
  fi
}

run_pipeline_with_status() {
  local description="$1"
  local base_snapshot="$2"
  local snapshot="$3"
  local destination="$4"
  local progress_total_bytes="${5:-0}"
  local progress_start_percent="${6:-0}"
  local progress_end_percent="${7:-99}"
  local pipeline_rc=0
  local send_rc=0
  local meter_rc=0
  local receive_rc=0
  local rate_rc=0
  local progress_supported=0
  local send_transport
  local receive_command=""
  local rate_limiter_command=""
  local spiped_message=""
  local resume_token=""
  local resume_snapshot=""
  local resume_query_rc=0
  local -a pipeline_status=()

  is_valid_snapshot_name "$snapshot" || {
    log "Refusing pipeline for invalid snapshot name: $snapshot"
    return 1
  }
  is_valid_dataset_name "$destination" || {
    log "Refusing pipeline for invalid destination dataset: $destination"
    return 1
  }
  if [[ -n "$base_snapshot" ]]; then
    is_valid_snapshot_name "$base_snapshot" || {
      log "Refusing pipeline for invalid base snapshot: $base_snapshot"
      return 1
    }
  fi

  send_transport="$(send_transport_for_current_job)" || {
    log "Refusing send pipeline for invalid transport: $send_transport"
    return 1
  }
  if ! build_send_rate_limiter_command rate_limiter_command; then
    log "Refusing send pipeline for ${description}: SEND_RATE_LIMIT must be 0 or a positive mbuffer rate such as 20M, and mbuffer must be installed when enabled."
    return 1
  fi
  if [[ "$send_transport" != spiped ]]; then
    validate_send_identities "$base_snapshot" "$snapshot" "$destination" "$send_transport" || return 1
  fi
  if [[ "$send_transport" == "local" || "$send_transport" == "ssh" ]]; then
    if [[ "$send_transport" == local ]]; then
      receive_command="zfs receive -s -u -o readonly=on -- $(shell_quote_word "$destination")"
    elif ! build_ssh_receive_command "$destination" receive_command; then
      log "Unsupported ZFS send transport '$send_transport' requested for $description; SSH receiver settings are incomplete or invalid."
      return 1
    fi
    local token_reader=local_receive_resume_token
    [[ "$send_transport" == ssh ]] && token_reader=ssh_receive_resume_token
    if "$token_reader" "$destination" resume_token; then
      if ! resume_token_target_snapshot "$resume_token" resume_snapshot; then
        log "Refusing ${send_transport} send for ${destination}: receiver has an unreadable receive_resume_token; inspect or explicitly abort the interrupted receive on the receiver."
        return 1
      fi
      if [[ "$resume_snapshot" != "$snapshot" ]]; then
        log "Refusing ${send_transport} send for ${destination}: receiver resume token targets ${resume_snapshot}, but this job targets ${snapshot}. Resolve the saved receive before starting another stream."
        return 1
      fi
      log "Resuming interrupted ${send_transport} receive for ${snapshot} -> ${destination}."
      if [[ -n "$rate_limiter_command" ]]; then
        zfs send -t "$resume_token" | eval "$rate_limiter_command" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        rate_rc=${pipeline_status[1]:-0}
        receive_rc=${pipeline_status[2]:-0}
      else
        zfs send -t "$resume_token" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        receive_rc=${pipeline_status[1]:-0}
      fi
      pipeline_rc=0
      (( send_rc != 0 )) && pipeline_rc=$send_rc
      (( rate_rc != 0 )) && pipeline_rc=$rate_rc
      (( receive_rc != 0 )) && pipeline_rc=$receive_rc
      if (( pipeline_rc != 0 )); then
        log "Resumed ${send_transport} send pipeline failed: snapshot=${snapshot} destination=${destination} send_exit=${send_rc} rate_exit=${rate_rc} receive_exit=${receive_rc}"
        return 1
      fi
      return 0
    else
      resume_query_rc=$?
      if (( resume_query_rc != 1 )); then
        log "Unable to query ${send_transport} receiver resume state for ${destination}; refusing to start a new receive."
        return 1
      fi
    fi
  fi
  if [[ "$send_transport" == "spiped" ]]; then
    if ! spiped_sender_settings_ready spiped_message; then
      log "Unsupported ZFS send transport '$send_transport' requested for $description; ${spiped_message}."
      return 1
    fi
    log "Unsupported ZFS send transport '$send_transport' requested for $description; spiped receiver inventory and receive verification are not implemented yet."
    return 1
  fi
  if [[ "$send_transport" == "local" ]]; then
    receive_command="zfs receive -s -u -o readonly=on -- $(shell_quote_word "$destination")"
  fi

  if [[ -z "$base_snapshot" ]] && zfs_guid_for_transport "$destination" "$send_transport" >/dev/null; then
    log "Refusing full receive into existing dataset ${destination}; an explicit reseed is required."
    return 1
  fi
  log "$description (transport=$send_transport)"
  if [[ "$progress_total_bytes" =~ ^[0-9]+$ ]] && (( progress_total_bytes > 0 )) && dd_status_progress_supported; then
    progress_supported=1
  fi

  if [[ -n "$base_snapshot" ]]; then
    if (( progress_supported == 1 )); then
      if [[ -n "$rate_limiter_command" ]]; then
        zfs send -I "$base_snapshot" "$snapshot" | dd bs=4M status=progress 2> >(monitor_dd_zfs_send_progress "$progress_total_bytes" "$progress_start_percent" "$progress_end_percent") | eval "$rate_limiter_command" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        meter_rc=${pipeline_status[1]:-0}
        rate_rc=${pipeline_status[2]:-0}
        receive_rc=${pipeline_status[3]:-0}
      else
        zfs send -I "$base_snapshot" "$snapshot" | dd bs=4M status=progress 2> >(monitor_dd_zfs_send_progress "$progress_total_bytes" "$progress_start_percent" "$progress_end_percent") | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        meter_rc=${pipeline_status[1]:-0}
        receive_rc=${pipeline_status[2]:-0}
      fi
    else
      if [[ -n "$rate_limiter_command" ]]; then
        zfs send -I "$base_snapshot" "$snapshot" | eval "$rate_limiter_command" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        rate_rc=${pipeline_status[1]:-0}
        receive_rc=${pipeline_status[2]:-0}
      else
        zfs send -I "$base_snapshot" "$snapshot" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        receive_rc=${pipeline_status[1]:-0}
      fi
    fi
    pipeline_rc=0
    (( send_rc != 0 )) && pipeline_rc=$send_rc
    (( meter_rc != 0 )) && pipeline_rc=$meter_rc
    (( rate_rc != 0 )) && pipeline_rc=$rate_rc
    (( receive_rc != 0 )) && pipeline_rc=$receive_rc
    if (( pipeline_rc != 0 )); then
      log "Send pipeline failed: mode=incremental base=${base_snapshot} snapshot=${snapshot} destination=${destination} send_exit=${send_rc} meter_exit=${meter_rc} rate_exit=${rate_rc} receive_exit=${receive_rc}"
      return 1
    fi
  else
    if (( progress_supported == 1 )); then
      if [[ -n "$rate_limiter_command" ]]; then
        zfs send "$snapshot" | dd bs=4M status=progress 2> >(monitor_dd_zfs_send_progress "$progress_total_bytes" "$progress_start_percent" "$progress_end_percent") | eval "$rate_limiter_command" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        meter_rc=${pipeline_status[1]:-0}
        rate_rc=${pipeline_status[2]:-0}
        receive_rc=${pipeline_status[3]:-0}
      else
        zfs send "$snapshot" | dd bs=4M status=progress 2> >(monitor_dd_zfs_send_progress "$progress_total_bytes" "$progress_start_percent" "$progress_end_percent") | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        meter_rc=${pipeline_status[1]:-0}
        receive_rc=${pipeline_status[2]:-0}
      fi
    else
      if [[ -n "$rate_limiter_command" ]]; then
        zfs send "$snapshot" | eval "$rate_limiter_command" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        rate_rc=${pipeline_status[1]:-0}
        receive_rc=${pipeline_status[2]:-0}
      else
        zfs send "$snapshot" | eval "$receive_command"
        pipeline_status=("${PIPESTATUS[@]}")
        send_rc=${pipeline_status[0]:-0}
        receive_rc=${pipeline_status[1]:-0}
      fi
    fi
    pipeline_rc=0
    (( send_rc != 0 )) && pipeline_rc=$send_rc
    (( meter_rc != 0 )) && pipeline_rc=$meter_rc
    (( rate_rc != 0 )) && pipeline_rc=$rate_rc
    (( receive_rc != 0 )) && pipeline_rc=$receive_rc
    if (( pipeline_rc != 0 )); then
      log "Send pipeline failed: mode=full snapshot=${snapshot} destination=${destination} send_exit=${send_rc} meter_exit=${meter_rc} rate_exit=${rate_rc} receive_exit=${receive_rc}"
      return 1
    fi
  fi

  return 0
}

snapshot_exists() {
  zfs list -H -o name -t snapshot "$1" >/dev/null 2>&1
}

dataset_exists() {
  zfs list -H -o name "$1" >/dev/null 2>&1
}

dataset_type() {
  local value
  value="$(zfs list -H -o type "$1" 2>/dev/null || true)"
  value="$(trim "$value")"
  printf '%s' "$value"
}

dataset_has_any_snapshots() {
  local dataset="$1"
  local snapshot_name

  while IFS= read -r snapshot_name; do
    [[ "$snapshot_name" == "${dataset}@"* ]] || continue
    return 0
  done < <(zfs list -H -t snapshot -o name -r "$dataset" 2>/dev/null || true)

  return 1
}

zfs_get_snapshot_props() {
  local snapshot="$1"
  local result_name="$2"
  # shellcheck disable=SC2178  # nameref target is an associative array in callers
  local -n result_ref="$result_name"
  local line property value

  result_ref=()
  while IFS=$'\t' read -r _ property value _; do
    [[ -n "$property" ]] || continue
    result_ref["$property"]="$value"
  done < <(zfs get -H -p -o name,property,value,source creation,guid,createtxg "$snapshot" 2>/dev/null || true)

  [[ -n "${result_ref[guid]:-}" ]]
}

job_prefix_for_schedule() {
  local schedule_job_id="$1"
  printf '%s' "${SCHEDULE_PREFIX[$schedule_job_id]:-${SEND_SNAPSHOT_PREFIX}${schedule_job_id}-}"
}

send_basename_matches_schedule() {
  local basename="$1"
  local schedule_job_id="$2"
  local prefix
  prefix="$(job_prefix_for_schedule "$schedule_job_id")"
  [[ "$basename" == "$prefix"* ]]
}

parse_send_checkpoint_schedule_id() {
  local basename="$1"
  local remainder
  [[ "$basename" == ${SEND_SNAPSHOT_PREFIX}* ]] || return 1
  remainder="${basename#"${SEND_SNAPSHOT_PREFIX}"}"
  [[ "$remainder" =~ ^([a-f0-9]{12})- ]] || return 1
  printf '%s' "${BASH_REMATCH[1]}"
}

schedule_destination_pool() {
  local schedule_job_id="$1"
  local dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
  [[ -n "$dest_root" ]] || return 1
  printf '%s' "${dest_root%%/*}"
}

list_tree_datasets() {
  local root_dataset="$1"
  local include_children="$2"
  if [[ "$include_children" == "1" ]]; then
    zfs list -H -o name -t filesystem,volume -r "$root_dataset" 2>/dev/null || true
  else
    printf '%s\n' "$root_dataset"
  fi
}

function zfs_dataset_tree_actionable() {
  local root_dataset="$1"
  local include_children="${2:-0}"
  local message_var="${3:-}"
  local output

  if [[ -n "$message_var" ]]; then
    printf -v "$message_var" ''
  fi
  [[ -n "$root_dataset" ]] || {
    [[ -n "$message_var" ]] && printf -v "$message_var" 'source dataset is not configured'
    return 1
  }

  if [[ "$include_children" == "1" ]]; then
    output="$(zfs list -H -o name -t filesystem,volume -r "$root_dataset" 2>&1)" || {
      [[ -n "$message_var" ]] && printf -v "$message_var" "source dataset tree '${root_dataset}' is not listable yet: ${output}"
      return 1
    }
  else
    output="$(zfs list -H -o name -t filesystem,volume "$root_dataset" 2>&1)" || {
      [[ -n "$message_var" ]] && printf -v "$message_var" "source dataset '${root_dataset}' is not visible yet: ${output}"
      return 1
    }
  fi
  [[ -n "$output" ]] || {
    [[ -n "$message_var" ]] && printf -v "$message_var" "source dataset '${root_dataset}' did not produce a ZFS listing"
    return 1
  }
  return 0
}

function zfs_pool_actionable() {
  local pool="$1"
  local message_var="${2:-}"
  local output

  if [[ -n "$message_var" ]]; then
    printf -v "$message_var" ''
  fi
  [[ -n "$pool" ]] || {
    [[ -n "$message_var" ]] && printf -v "$message_var" 'destination pool is not configured'
    return 1
  }
  output="$(zfs list -H -o name -t filesystem,volume "$pool" 2>&1)" || {
    [[ -n "$message_var" ]] && printf -v "$message_var" "destination pool '${pool}' is not visible yet: ${output}"
    return 1
  }
  [[ -n "$output" ]] || {
    [[ -n "$message_var" ]] && printf -v "$message_var" "destination pool '${pool}' did not produce a ZFS listing"
    return 1
  }
  return 0
}

send_destination_pool_actionable_for_schedule_transport() {
  local pool="$1"
  local transport="${2:-local}"
  local message_var="${3:-}"
  local command

  [[ -n "$message_var" ]] && printf -v "$message_var" ''
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"

  case "$transport" in
    local)
      zfs_pool_actionable "$pool" "$message_var"
      ;;
    ssh)
      [[ -n "$pool" ]] || {
        [[ -n "$message_var" ]] && printf -v "$message_var" 'destination pool is not configured'
        return 1
      }
      if ! is_valid_dataset_name "$pool" || [[ "$pool" == */* ]]; then
        [[ -n "$message_var" ]] && printf -v "$message_var" "destination pool '${pool}' is invalid"
        return 1
      fi
      build_ssh_zfs_command "zfs list -H -o name -- $(shell_quote_word "$pool") >/dev/null" command || {
        [[ -n "$message_var" ]] && printf -v "$message_var" "SSH receiver settings are incomplete or invalid"
        return 1
      }
      eval "$command" >/dev/null 2>&1 || {
        [[ -n "$message_var" ]] && printf -v "$message_var" "remote destination pool '${pool}' is not ready over SSH"
        return 1
      }
      return 0
      ;;
    spiped)
      if ! spiped_sender_settings_ready "$message_var"; then
        return 1
      fi
      [[ -n "$message_var" ]] && printf -v "$message_var" "spiped receiver readiness is not implemented yet"
      return 1
      ;;
    *)
      [[ -n "$message_var" ]] && printf -v "$message_var" "unknown send transport '${transport}'"
      return 1
      ;;
  esac
}

send_destination_actionable() {
  local destination="$1"
  local message_var="${2:-}"
  local pool parent

  if [[ -n "$message_var" ]]; then
    printf -v "$message_var" ''
  fi
  [[ -n "$destination" ]] || {
    [[ -n "$message_var" ]] && printf -v "$message_var" 'destination dataset is not configured'
    return 1
  }
  pool="${destination%%/*}"
  zfs_pool_actionable "$pool" "$message_var" || return 1
  parent="${destination%/*}"
  if [[ "$parent" != "$pool" ]] && ! dataset_exists "$parent"; then
    [[ -n "$message_var" ]] && printf -v "$message_var" "destination parent dataset '${parent}' is not visible yet"
    return 1
  fi
  return 0
}

# A frozen preparation manifest prevents positional child IDs from acquiring new
# meaning after a crash or a recursive dataset-tree change. All evidence is RAM.
# The intent exists before snapshot creation. It records membership and dataset
# identities without treating a snapshot name as proof of a completed create.
send_snapshot_intent_digest() {
  local -n intent="$1"
  local count="${intent[MEMBER_COUNT]:-}" index key
  [[ "${intent[SNAPSHOT_INTENT_VERSION]:-}" == 1 && "$count" =~ ^[1-9][0-9]*$ && ${#count} -le 6 ]] || return 1
  {
    for key in JOB_ID SEND_CONFIG_HASH SEND_TRANSPORT SOURCE_ROOT DESTINATION_ROOT SNAPSHOT_INTENT_NAME MEMBER_COUNT; do
      printf '%s\0%s\0' "$key" "${intent[$key]:-}"
    done
    for ((index=0; index<count; index++)); do
      for key in SOURCE DESTINATION SNAPSHOT DATASET_GUID; do
        printf '%s\0' "${intent[MEMBER_${index}_${key}]:-}"
      done
    done
  } | sha256sum | cut -d ' ' -f1
}

send_member_manifest_digest() {
  local -n manifest="$1"
  local count="${manifest[MEMBER_COUNT]:-}" index key
  [[ "$count" =~ ^(0|[1-9][0-9]*)$ && ${#count} -le 6 ]] || return 1
  [[ "${manifest[MEMBER_MANIFEST_VERSION]:-}" == 1 ]] || return 1
  {
    for key in JOB_ID SEND_CONFIG_HASH SEND_TRANSPORT SOURCE_ROOT DESTINATION_ROOT SOURCE_SNAPSHOT_NAME RESUME_ONLY MEMBER_COUNT; do
      printf '%s\0%s\0' "$key" "${manifest[$key]:-}"
    done
    for ((index=0; index<count; index++)); do
      for key in SOURCE DESTINATION SNAPSHOT SNAPSHOT_GUID DATASET_GUID; do
        printf '%s\0' "${manifest[MEMBER_${index}_${key}]:-}"
      done
    done
  } | sha256sum | cut -d ' ' -f1
}

send_member_manifest_valid() {
  local -n manifest_check="$1"
  local digest
  [[ "${manifest_check[MEMBER_MANIFEST_HASH]:-}" =~ ^[a-f0-9]{64}$ ]] || return 1
  digest="$(send_member_manifest_digest "$1")" || return 1
  [[ "$digest" == "${manifest_check[MEMBER_MANIFEST_HASH]}" ]]
}

send_child_identity_digest() {
  local -n identity_job="$1"
  local key
  [[ "${identity_job[MEMBER_MANIFEST_HASH]:-}" =~ ^[a-f0-9]{64}$ ]] || return 1
  [[ "${identity_job[SOURCE_SNAPSHOT_GUID]:-}" =~ ^[0-9]+$ && "${identity_job[SOURCE_DATASET_GUID]:-}" =~ ^[0-9]+$ ]] || return 1
  {
    for key in JOB_ID JOB_TYPE JOB_MODE JOB_ACTION PARENT_RUN_ID MEMBER_INDEX MEMBER_MANIFEST_HASH SOURCE_ROOT DESTINATION_ROOT SOURCE_SNAPSHOT SOURCE_SNAPSHOT_GUID SOURCE_DATASET_GUID MEMBER_COUNT MEMBER_0_SOURCE MEMBER_0_DESTINATION MEMBER_0_SNAPSHOT SEND_TRANSPORT SEND_CONFIG_HASH; do
      printf '%s\0%s\0' "$key" "${identity_job[$key]:-}"
    done
  } | sha256sum | cut -d ' ' -f1
}

send_fanout_record_matches() {
  local expected_name="$1" actual_name="$2" expected_digest actual_digest index count key
  local -n expected_record="$expected_name" actual_record="$actual_name"
  for key in JOB_ID JOB_TYPE JOB_MODE JOB_ACTION PARENT_RUN_ID MEMBER_MANIFEST_HASH SEND_CONFIG_HASH SCHEDULE_JOB_ID WINDOW_KEY SOURCE_ROOT DESTINATION_ROOT SOURCE_SNAPSHOT_NAME SEND_TRANSPORT; do
    [[ "${expected_record[$key]:-}" == "${actual_record[$key]:-}" ]] || return 1
  done
  [[ "${expected_record[MEMBER_MANIFEST_HASH]:-}" =~ ^[a-f0-9]{64}$ ]] || return 1
  if [[ "${expected_record[JOB_ACTION]:-}" == send_member ]]; then
    expected_digest="$(send_child_identity_digest "$expected_name")" || return 1
    actual_digest="$(send_child_identity_digest "$actual_name")" || return 1
    [[ "$expected_digest" == "$actual_digest" ]]
  elif [[ "${expected_record[JOB_ACTION]:-}" == finalize ]]; then
    count="${expected_record[EXPECTED_CHILD_COUNT]:-}"
    [[ "$count" =~ ^(0|[1-9][0-9]*)$ && ${#count} -le 6 && "$count" == "${actual_record[EXPECTED_CHILD_COUNT]:-}" ]] || return 1
    for ((index=0; index<count; index++)); do
      key="EXPECTED_CHILD_${index}_IDENTITY"
      [[ "${expected_record[$key]:-}" =~ ^[a-f0-9]{64}$ && "${expected_record[$key]}" == "${actual_record[$key]:-}" ]] || return 1
    done
  else
    return 1
  fi
}

build_members_for_job() {
  local assoc_name="$1"
  local basename="$2"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local source_root dest_root include_children source_dataset relative dest_dataset index=0 key

  source_root="$(job_get "$assoc_name" SOURCE_ROOT)"
  dest_root="$(job_get "$assoc_name" DESTINATION_ROOT)"
  include_children="$(job_get "$assoc_name" INCLUDE_CHILDREN 0)"

  for key in "${!job_ref[@]}"; do
    [[ "$key" == MEMBER_* ]] && unset 'job_ref[$key]'
  done

  while IFS= read -r source_dataset; do
    [[ -n "$source_dataset" ]] || continue
    if [[ "$source_dataset" == "$source_root" ]]; then
      dest_dataset="$dest_root"
    else
      relative="${source_dataset#"${source_root}"/}"
      dest_dataset="${dest_root}/${relative}"
    fi

    job_ref["MEMBER_${index}_SOURCE"]="$source_dataset"
    job_ref["MEMBER_${index}_DESTINATION"]="$dest_dataset"
    job_ref["MEMBER_${index}_SNAPSHOT"]="${source_dataset}@${basename}"
    index=$((index + 1))
  done < <(list_tree_datasets "$source_root" "$include_children")

  job_ref["MEMBER_COUNT"]="$index"
}

ensure_destination_parent_exists() {
  local dest="$1"
  local parent="${dest%/*}"
  local pool="${dest%%/*}"

  dataset_exists "$pool" || return 1
  if [[ "$parent" != "$pool" ]] && ! dataset_exists "$parent"; then
    zfs create -p "$parent"
  fi
}

find_latest_common_basename_for_member_transport() {
  local source_dataset="$1"
  local dest_dataset="$2"
  local prefix="$3"
  local result_name_var="$4"
  local transport="${5:-local}"
  local source_inventory dest_inventory snap_name snap_epoch snap_base
  local -A dest_basenames=()

  printf -v "$result_name_var" ''
  if [[ "$transport" == "ssh" ]]; then
    ssh_dataset_exists "$dest_dataset" || return 0
    dest_inventory="$(ssh_snapshot_inventory "$dest_dataset" | grep -F "@${prefix}" || true)"
  else
    dataset_exists "$dest_dataset" || return 0
    dest_inventory="$(zfs list -H -p -t snapshot -o name,creation -d 1 "$dest_dataset" 2>/dev/null | grep -F "@${prefix}" | sort -t $'\t' -k2,2n || true)"
  fi
  source_inventory="$(zfs list -H -p -t snapshot -o name,creation -d 1 "$source_dataset" 2>/dev/null | grep -F "@${prefix}" | sort -t $'\t' -k2,2n || true)"

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
    dest_basenames["${snap_name##*@}"]="$snap_epoch"
  done <<< "$dest_inventory"

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
    snap_base="${snap_name##*@}"
    if [[ -n "${dest_basenames[$snap_base]:-}" ]] && snapshots_have_same_guid "$snap_name" "${dest_dataset}@${snap_base}" "${transport:-local}"; then
      printf -v "$result_name_var" '%s' "$snap_base"
    fi
  done <<< "$source_inventory"
}

find_latest_common_snapshot_for_target_transport() {
  local source_dataset="$1"
  local dest_dataset="$2"
  local target_basename="$3"
  local result_var="$4"
  local transport="${5:-local}"
  local snap_name snap_epoch snap_base latest_common=""
  local -A dest_map=()

  printf -v "$result_var" ''
  if [[ "$transport" == "ssh" ]]; then
    ssh_dataset_exists "$dest_dataset" || return 0
    while IFS=$'\t' read -r snap_name snap_epoch; do
      [[ -n "$snap_name" ]] || continue
      dest_map["${snap_name##*@}"]=1
    done < <(ssh_snapshot_inventory "$dest_dataset")
  else
    dataset_exists "$dest_dataset" || return 0
    while IFS=$'\t' read -r snap_name snap_epoch; do
      [[ -n "$snap_name" ]] || continue
      dest_map["${snap_name##*@}"]=1
    done < <(zfs list -H -p -s creation -t snapshot -o name,creation -d 1 "$dest_dataset" 2>/dev/null || true)
  fi

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" ]] || continue
    snap_base="${snap_name##*@}"
    if [[ -n "${dest_map[$snap_base]:-}" ]] && snapshots_have_same_guid "$snap_name" "${dest_dataset}@${snap_base}" "${transport:-local}"; then
      latest_common="$snap_base"
    fi
    if [[ "$snap_base" == "$target_basename" ]]; then
      break
    fi
  done < <(zfs list -H -p -s creation -t snapshot -o name,creation -d 1 "$source_dataset" 2>/dev/null || true)

  printf -v "$result_var" '%s' "$latest_common"
}

job_list_basenames_for_root() {
  local root_dataset="$1"
  local prefix="$2"
  zfs list -H -p -r -t snapshot -o name,creation "$root_dataset" 2>/dev/null | grep -F "@${prefix}" || true
}

scheduled_job_protected_basenames() {
  local schedule_job_id="$1"
  local result_name="$2"
  local -n result_ref="$result_name"
  local file
  local -A job=()
  local basename

  result_ref=()
  while IFS= read -r file; do
    job_load "$file" job || continue
    [[ "$(job_get job JOB_TYPE)" == "send" ]] || continue
    [[ "$(job_get job JOB_MODE)" == "scheduled" ]] || continue
    [[ "$(job_get job SCHEDULE_JOB_ID)" == "$schedule_job_id" ]] || continue
    job_state_is_active "$(job_get job STATE)" || continue

    basename="$(job_get job SOURCE_SNAPSHOT_NAME)"
    [[ -n "$basename" ]] && result_ref["$basename"]=1
    basename="$(job_get job PREVIOUS_SNAPSHOT_NAME)"
    [[ -n "$basename" ]] && result_ref["$basename"]=1
  done < <(list_job_files)
}

collect_latest_common_checkpoint_basenames_for_schedule() {
  local schedule_job_id="$1"
  local result_name="$2"
  # shellcheck disable=SC2178
  local -n result_ref="$result_name"
  local source_root dest_root include_children prefix transport
  local source_dataset dest_dataset relative latest_common

  source_root="${SCHEDULE_SOURCE_ROOT[$schedule_job_id]:-}"
  dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
  include_children="${SCHEDULE_INCLUDE_CHILDREN[$schedule_job_id]:-0}"
  transport="${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  prefix="$(job_prefix_for_schedule "$schedule_job_id")"

  [[ -n "$source_root" && -n "$dest_root" ]] || return 0
  dataset_exists "$source_root" || return 0

  while IFS= read -r source_dataset; do
    [[ -n "$source_dataset" ]] || continue
    if [[ "$source_dataset" == "$source_root" ]]; then
      dest_dataset="$dest_root"
    else
      relative="${source_dataset#"${source_root}"/}"
      dest_dataset="${dest_root}/${relative}"
    fi

    latest_common=""
    find_latest_common_basename_for_member_transport "$source_dataset" "$dest_dataset" "$prefix" latest_common "$transport" || true
    [[ -n "$latest_common" ]] && result_ref["$latest_common"]=1
  done < <(list_tree_datasets "$source_root" "$include_children")
}

checkpoint_basename_is_latest_common_for_schedule() {
  local schedule_job_id="$1"
  local basename="$2"
  local -A common=()

  [[ -n "$schedule_job_id" && -n "$basename" ]] || return 1
  collect_latest_common_checkpoint_basenames_for_schedule "$schedule_job_id" common
  [[ -n "${common[$basename]:-}" ]]
}

all_scheduled_job_protected_basenames() {
  local result_name="$1"
  # shellcheck disable=SC2178
  local -n result_ref="$result_name"
  local schedule_job_id basename
  local -A protected=()

  result_ref=()

  for schedule_job_id in "${SCHEDULE_JOB_IDS[@]}"; do
    protected=()
    scheduled_job_protected_basenames "$schedule_job_id" protected
    for basename in "${!protected[@]}"; do
      result_ref["$basename"]=1
    done

    protected=()
    collect_latest_common_checkpoint_basenames_for_schedule "$schedule_job_id" protected
    for basename in "${!protected[@]}"; do
      result_ref["$basename"]=1
    done
  done
}

reset_send_protected_basename_cache() {
  SEND_PROTECTED_BASENAME_CACHE=()
  SEND_PROTECTED_BASENAME_CACHE_LOADED=0
}

cached_all_scheduled_job_protected_basenames() {
  local result_name="$1"
  # shellcheck disable=SC2178
  local -n result_ref="$result_name"
  local basename

  if (( SEND_PROTECTED_BASENAME_CACHE_LOADED == 0 )); then
    SEND_PROTECTED_BASENAME_CACHE=()
    all_scheduled_job_protected_basenames SEND_PROTECTED_BASENAME_CACHE
    SEND_PROTECTED_BASENAME_CACHE_LOADED=1
  fi

  result_ref=()
  for basename in "${!SEND_PROTECTED_BASENAME_CACHE[@]}"; do
    result_ref["$basename"]=1
  done
}

find_oldest_deletable_destination_snapshot_for_schedule() {
  local schedule_job_id="$1"
  local constraints_name="$2"
  local result_snap_var="$3"
  local result_epoch_var="$4"
  local dest_root snap_name snap_epoch snap_dataset snap_base newest_base="" oldest_snap="" oldest_epoch=0
  local transport userrefs
  local -A protected=()

  printf -v "$result_snap_var" ''
  printf -v "$result_epoch_var" '0'

  dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
  transport="${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  [[ -n "$dest_root" ]] || return 1
  if [[ "$transport" == "ssh" ]]; then
    ssh_dataset_exists "$dest_root" || return 1
  else
    dataset_exists "$dest_root" || return 1
  fi

  cached_all_scheduled_job_protected_basenames protected

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
    snap_dataset="${snap_name%@*}"
    snap_base="${snap_name##*@}"

    candidate_affects_any_constraint "$snap_dataset" "$constraints_name" || continue
    [[ -z "${protected[$snap_base]:-}" ]] || continue
    if [[ "$transport" == "ssh" && -z "$(parse_send_checkpoint_schedule_id "$snap_base" 2>/dev/null || true)" ]]; then
      log "Skipping remote SSH destination snapshot ${snap_name}; only send-managed checkpoints are eligible for remote low-space cleanup."
      continue
    fi

    userrefs="$(send_snapshot_userrefs_count_cached "$snap_name" "$transport")"
    (( userrefs == 0 )) || continue
    send_snapshot_has_clones_cached "$snap_name" "$transport" && continue

    if [[ -z "$oldest_snap" ]] || (( snap_epoch < oldest_epoch )); then
      oldest_snap="$snap_name"
      oldest_epoch="$snap_epoch"
    fi
  done < <(
    while IFS= read -r snap_dataset; do
      [[ -n "$snap_dataset" ]] || continue
      load_send_dataset_snapshot_cache_for_transport "$snap_dataset" "$transport"
      printf '%s' "${SEND_DATASET_SNAPSHOT_LINES_ASC[$snap_dataset]}"
    done < <(list_existing_destination_datasets_for_schedule "$schedule_job_id")
  )

  printf -v "$result_snap_var" '%s' "$oldest_snap"
  printf -v "$result_epoch_var" '%s' "$oldest_epoch"
  [[ -n "$oldest_snap" ]]
}

prune_old_jobs() {
  local keep_completed=100
  local now_epoch purge_after state file_mtime action prep_job_id
  local file
  local -A job=()
  local complete_files=()
  local count=0

  now_epoch="$(date +%s)"

  while IFS= read -r file; do
    job_load "$file" job || continue
    state="$(job_get job STATE)"
    case "$state" in
      complete|skipped)
        # Child success is evidence required by its finalizer; retain it until that
        # finalizer is complete. A missing child can never imply success.
        if [[ "$(job_get job JOB_ACTION)" == send_member ]]; then
          local final_path="" parent_id
          parent_id="$(job_get job PARENT_RUN_ID)"
          local -A final_job=()
          if find_job_by_id "finalize-${parent_id}" final_path && job_load "$final_path" final_job; then
            [[ "$(job_get final_job STATE)" == complete ]] || continue
          else
            continue
          fi
        fi
        action="$(job_get job JOB_ACTION)"
        if [[ "$action" == "pool_prep" ]]; then
          prep_job_id="$(job_get job JOB_ID)"
          if send_pool_prep_has_unpurged_dependents "$prep_job_id"; then
            continue
          fi
          rm -f "$file" >/dev/null 2>&1 || true
          continue
        fi

        purge_after="$(job_get job PURGE_AFTER_EPOCH 0)"
        if [[ "$purge_after" =~ ^[0-9]+$ ]] && (( purge_after > 0 )) && (( purge_after <= now_epoch )); then
          rm -f "$file" >/dev/null 2>&1 || true
          continue
        fi
        if [[ ! "$purge_after" =~ ^[0-9]+$ || "$purge_after" == "0" ]]; then
          file_mtime="$(stat -c %Y "$file" 2>/dev/null || echo 0)"
          if [[ "$file_mtime" =~ ^[0-9]+$ ]] && (( file_mtime > 0 )) && (( now_epoch - file_mtime >= JOB_SUCCESS_TTL_SECONDS )); then
            rm -f "$file" >/dev/null 2>&1 || true
            continue
          fi
        fi
        complete_files+=("$file")
        ;;
    esac
  done < <(list_job_files)

  if (( ${#complete_files[@]} <= keep_completed )); then
    return 0
  fi

  count=$(( ${#complete_files[@]} - keep_completed ))
  for file in "${complete_files[@]:0:count}"; do
    rm -f "$file" >/dev/null 2>&1 || true
  done
}

send_pool_prep_has_unpurged_dependents() {
  local prep_job_id="$1"
  local file
  local -A dependent_job=()

  [[ -n "$prep_job_id" ]] || return 1
  while IFS= read -r file; do
    # shellcheck disable=SC2034
    dependent_job=()
    job_load "$file" dependent_job || continue
    [[ "$(job_get dependent_job JOB_TYPE)" == "send" ]] || continue
    [[ "$(job_get dependent_job PREP_JOB_ID)" == "$prep_job_id" ]] || continue
    return 0
  done < <(list_job_files)

  return 1
}

retry_delay_for_attempt() {
  local attempt="$1"
  if (( attempt <= 1 )); then
    echo "${DEFAULT_RETRY_DELAYS[0]}"
  elif (( attempt == 2 )); then
    echo "${DEFAULT_RETRY_DELAYS[1]}"
  else
    echo "${DEFAULT_RETRY_DELAYS[2]}"
  fi
}

mark_job_failed_or_retry() {
  local assoc_name="$1"
  local message="$2"
  local now_epoch="$3"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local attempts delay

  attempts="${job_ref[ATTEMPT_COUNT]:-0}"
  [[ "$attempts" =~ ^[0-9]+$ ]] || attempts=0
  attempts=$((attempts + 1))
  # shellcheck disable=SC2153
  job_ref[ATTEMPT_COUNT]="$attempts"
  # shellcheck disable=SC2153
  job_ref[LAST_ERROR]="$message"
  # shellcheck disable=SC2153
  job_ref[LAST_MESSAGE]="$message"
  # shellcheck disable=SC2153
  job_ref[WORKER_PID]=""

  if (( attempts < 3 )); then
    delay="$(retry_delay_for_attempt "$attempts")"
    # shellcheck disable=SC2153
    job_ref[STATE]="retry_wait"
    # shellcheck disable=SC2153
    job_ref[PHASE]="retry_wait"
    # shellcheck disable=SC2153
    job_ref[RETRY_AT]="$((now_epoch + delay))"
    # shellcheck disable=SC2153
    job_ref[PROGRESS_PERCENT]="10"
  else
    # shellcheck disable=SC2153
    job_ref[STATE]="failed"
    # shellcheck disable=SC2153
    job_ref[PHASE]="failed"
    # shellcheck disable=SC2153
    job_ref[RETRY_AT]="0"
    # shellcheck disable=SC2153
    job_ref[PROGRESS_PERCENT]="100"
    preserve_failed_send_log_for_job "$assoc_name" || true
  fi
}

send_job_needs_preflight() {
  local assoc_name="$1"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local mode action estimate_key required_bytes

  mode="${job_ref[JOB_MODE]:-}"
  action="${job_ref[JOB_ACTION]:-}"

  case "$mode:$action" in
    scheduled:pool_prep|scheduled:finalize)
      return 1
      ;;
    scheduled:prepare|scheduled:)
      return 0
      ;;
  esac

  case "$mode" in
    manual_snapshot|scheduled)
      estimate_key="${job_ref[SPACE_ESTIMATE_KEY]:-}"
      required_bytes="${job_ref[SPACE_REQUIRED_BYTES]:-}"
      [[ -z "$estimate_key" || ! "$required_bytes" =~ ^[0-9]+$ ]]
      return
      ;;
  esac

  return 1
}

# Local and SSH replication are admitted exclusively by the native coordinator.
retire_unstarted_local_send_jobs() {
  local path id
  local -A retired_job=()
  while IFS= read -r path; do
    job_load "$path" retired_job || continue
    legacy_local_send_job retired_job || continue
    case "${retired_job[STATE]:-}" in queued|retry_wait) ;; *) continue ;; esac
    id="${retired_job[JOB_ID]:-}"
    [[ -n "$id" ]] || continue
    job_claim_active "$id" && continue
    acquire_job_claim "$id" || continue
    if job_load "$path" retired_job && [[ "${retired_job[JOB_ID]:-}" == "$id" ]] && legacy_local_send_job retired_job; then
      case "${retired_job[STATE]:-}" in
        queued|retry_wait)
          retired_job[STATE]=failed
          retired_job[PHASE]=coordinator_cutover
          retired_job[LAST_ERROR]='This legacy send cannot be replayed. Check the receiver for interrupted transfers before starting a new run.'
          retired_job[LAST_MESSAGE]="${retired_job[LAST_ERROR]}"
          if [[ -n "${retired_job[ATTEMPT_TOKEN]:-}" || "${retired_job[JOB_MODE]:-}" == manual_snapshot ]]; then
            retired_job[RECOVERY_REQUIRED]=1
          fi
          job_write "$path" retired_job || { release_job_claim "$id"; return 1; }
          ;;
      esac
    fi
    release_job_claim "$id"
  done < <(list_job_files)
}

legacy_local_send_job() {
  local -n legacy_job_ref="$1"
  local transport="${legacy_job_ref[SEND_TRANSPORT]:-${legacy_job_ref[TRANSPORT]:-local}}"
  [[ "${legacy_job_ref[JOB_TYPE]:-}" == send && ( "${transport,,}" == local || "${transport,,}" == ssh ) ]]
}

send_job_matches_selector() {
  local assoc_name="$1"
  local selector="${2:-any}"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local action

  legacy_local_send_job "$assoc_name" && return 1
  action="${job_ref[JOB_ACTION]:-}"
  case "$selector" in
    pool_prep)
      [[ "$action" == "pool_prep" ]]
      ;;
    non_pool_prep)
      [[ "$action" != "pool_prep" ]]
      ;;
    non_pool_prep_preflight)
      [[ "$action" != "pool_prep" ]] && send_job_needs_preflight "$assoc_name"
      ;;
    non_pool_prep_ready)
      [[ "$action" != "pool_prep" ]] && ! send_job_needs_preflight "$assoc_name"
      ;;
    *)
      return 0
      ;;
  esac
}

send_job_ready_for_selector() {
  local assoc_name="$1"
  local selector="$2"
  local now_epoch="$3"
  # shellcheck disable=SC2178
  local -n job_ref="$assoc_name"
  local state retry_at job_id

  [[ "${job_ref[JOB_TYPE]:-}" == "send" ]] || return 1
  send_job_cancelled "$assoc_name" && return 1
  send_job_matches_selector "$assoc_name" "$selector" || return 1
  state="${job_ref[STATE]:-}"
  retry_at="${job_ref[RETRY_AT]:-0}"
  job_is_retry_ready "$state" "$retry_at" "$now_epoch" || return 1
  job_id="${job_ref[JOB_ID]:-}"
  [[ -n "$job_id" ]] || return 1
  job_claim_active "$job_id" && return 1
  return 0
}

list_ready_send_job_paths() {
  local now_epoch="$1"
  local selector="${2:-any}"
  local limit="${3:-0}"
  local file sort_key
  local -A job=()

  [[ "$limit" =~ ^[0-9]+$ ]] || limit=0

  while IFS= read -r file; do
    job_load "$file" job || continue
    send_job_ready_for_selector job "$selector" "$now_epoch" || continue
    sort_key="$(job_get job QUEUE_SORT 0)"
    [[ "$sort_key" =~ ^[0-9]+$ ]] || sort_key=0
    printf '%s\t%s\n' "$sort_key" "$file"
  done < <(list_job_files) \
    | sort -n -k1,1 \
    | {
        if (( limit > 0 )); then
          head -n "$limit"
        else
          cat
        fi
      } \
    | cut -f2-
}

claim_next_send_job() {
  local now_epoch="$1"
  local result_path_var="$2"
  local selector="${3:-any}"
  local best_path=""
  local best_sort=-1
  local file sort_key
  local -A job=()

  printf -v "$result_path_var" ''

  while IFS= read -r file; do
    job_load "$file" job || continue
    send_job_ready_for_selector job "$selector" "$now_epoch" || continue
    sort_key="$(job_get job QUEUE_SORT 0)"
    [[ "$sort_key" =~ ^[0-9]+$ ]] || sort_key=0
    if (( best_sort == -1 || sort_key < best_sort )); then
      best_sort="$sort_key"
      best_path="$file"
    fi
  done < <(list_job_files)

  [[ -n "$best_path" ]] || return 1
  printf -v "$result_path_var" '%s' "$best_path"
  return 0
}

reconcile_stale_jobs() {
  local file state worker_pid phase
  local -A job=()
  local now_epoch
  now_epoch="$(date +%s)"

  while IFS= read -r file; do
    job_load "$file" job || continue
    state="$(job_get job STATE)"
    if [[ "$state" == canceling ]]; then
      stop_send_process_group "$(job_get job WORKER_PGID)" "$(job_get job WORKER_START)" || continue
      # Shutdown can take several seconds. Only confirm the exact cancellation
      # that owned the process group we just checked.
      local cancel_fd
      local -A current=()
      zfsas_safe_runtime_file "$OPS_ROOT/send-state.lock" || return 1
      exec {cancel_fd}>>"$OPS_ROOT/send-state.lock" || return 1
      flock "$cancel_fd" || { exec {cancel_fd}>&-; return 1; }
      if ! job_load "$file" current || [[ "${current[STATE]:-}" != canceling ||
          "${current[JOB_ID]:-}" != "${job[JOB_ID]:-}" || "${current[REVISION]:-0}" != "${job[REVISION]:-0}" ||
          "${current[PARENT_RUN_ID]:-}" != "${job[PARENT_RUN_ID]:-}" ||
          "${current[WORKER_PGID]:-}" != "${job[WORKER_PGID]:-}" || "${current[WORKER_START]:-}" != "${job[WORKER_START]:-}" ]]; then
        exec {cancel_fd}>&-
        continue
      fi
      job[STATE]="failed"; job[PHASE]="canceled"; job[WORKER_PID]=""
      job[LAST_MESSAGE]="Canceled; schedule paused until Resume."
      job[LAST_ERROR]="Canceled by user."
      local revision="${current[REVISION]:-0}"
      [[ "$revision" =~ ^[0-9]{1,18}$ ]] || { exec {cancel_fd}>&-; return 1; }
      job[REVISION]="$(( 10#$revision + 1 ))"
      job_write_unlocked "$file" job || { exec {cancel_fd}>&-; return 1; }
      exec {cancel_fd}>&-
      continue
    fi
    [[ "$state" == "running" ]] || continue
    worker_pid="$(job_get job WORKER_PID)"
    if process_alive "$worker_pid" && [[ -z "${job[WORKER_START]:-}" || "$(process_start_time "$worker_pid")" == "${job[WORKER_START]}" ]]; then continue; fi
    stop_send_process_group "$(job_get job WORKER_PGID)" "$(job_get job WORKER_START)" || continue
    send_job_cancelled job && continue

    phase="$(job_get job PHASE)"
    case "$phase" in
      snapshot_created|sending|verifying|cleanup)
        job[STATE]="queued"
        job[PHASE]="snapshot_created"
        job[RETRY_AT]="0"
        job[WORKER_PID]=""
        job[LAST_MESSAGE]="Recovered; queued retry."
        ;;
      deleting)
        job[STATE]="queued"
        job[PHASE]="queued"
        job[RETRY_AT]="0"
        job[WORKER_PID]=""
        job[LAST_MESSAGE]="Recovered; queued delete."
        ;;
      *)
        mark_job_failed_or_retry job "Worker exited unexpectedly while processing this job." "$now_epoch"
        ;;
    esac
    job_write "$file" job || true
  done < <(list_job_files)
}

find_job_by_id() {
  local job_id="$1"
  local result_var="$2"
  local file
  # shellcheck disable=SC2034
  local -A job=()

  printf -v "$result_var" ''
  while IFS= read -r file; do
    job_load "$file" job || continue
    if [[ "$(job_get job JOB_ID)" == "$job_id" ]]; then
      printf -v "$result_var" '%s' "$file"
      return 0
    fi
  done < <(list_job_files)
  return 1
}

snapshot_delete_job_exists_for_snapshot() {
  local snapshot="$1"
  ensure_active_delete_queue_index
  [[ -n "${DELETE_QUEUE_BY_SNAPSHOT[$snapshot]:-}" ]]
}

snapshot_delete_checkpoint_job_exists() {
  local schedule_job_id="$1"
  local basename="$2"
  local key

  ensure_active_delete_queue_index
  key="${schedule_job_id}|${basename}"
  [[ -n "${DELETE_QUEUE_BY_CHECKPOINT[$key]:-}" ]]
}

ensure_active_delete_queue_index() {
  (( DELETE_QUEUE_INDEX_LOADED == 1 )) && return 0
  rebuild_active_delete_queue_index
}

rebuild_active_delete_queue_index() {
  local line state pool dataset path
  local -A job=()

  DELETE_QUEUE_BY_SNAPSHOT=()
  DELETE_QUEUE_BY_CHECKPOINT=()
  DELETE_QUEUE_COUNTS_BY_POOL=()
  DELETE_QUEUE_COUNTS_BY_DATASET=()

  for path in "$PERSISTED_DELETE_QUEUE_FILE" "$DELETE_QUEUE_STATE_FILE"; do
    [[ -f "$path" ]] || continue
    while IFS= read -r line; do
      delete_queue_parse_state_line "$line" job || continue
      state="$(job_get job STATE)"
      job_state_is_active "$state" || continue
      dataset="$(job_get job DATASET)"
      pool="$(job_get job DELETE_POOL)"
      [[ -n "$pool" ]] || pool="${dataset%%/*}"
      DELETE_QUEUE_BY_SNAPSHOT["$(job_get job SNAPSHOT)"]=1
      if [[ "$(job_get job DELETE_SCOPE)" == "checkpoint" ]]; then
        DELETE_QUEUE_BY_CHECKPOINT["$(job_get job SEND_SCHEDULE_JOB_ID)|$(job_get job SNAPSHOT_NAME)"]=1
      elif [[ "$(job_get job DELETE_SCOPE)" == "destination_checkpoint" ]]; then
        DELETE_QUEUE_BY_CHECKPOINT["$(job_get job SEND_SCHEDULE_JOB_ID)|$(job_get job DELETE_SCOPE)|$(job_get job SNAPSHOT)"]=1
      fi
      [[ -n "$pool" ]] && DELETE_QUEUE_COUNTS_BY_POOL["$pool"]=$(( ${DELETE_QUEUE_COUNTS_BY_POOL[$pool]:-0} + 1 ))
      [[ -n "$dataset" ]] && DELETE_QUEUE_COUNTS_BY_DATASET["$dataset"]=$(( ${DELETE_QUEUE_COUNTS_BY_DATASET[$dataset]:-0} + 1 ))
    done < "$path"
  done

  if [[ -f "$DELETE_QUEUE_INBOX_FILE" ]]; then
    while IFS= read -r line; do
      delete_queue_parse_enqueue_line "$line" job || continue
      dataset="$(job_get job DATASET)"
      pool="$(job_get job DELETE_POOL)"
      [[ -n "$pool" ]] || pool="${dataset%%/*}"
      DELETE_QUEUE_BY_SNAPSHOT["$(job_get job SNAPSHOT)"]=1
      if [[ "$(job_get job DELETE_SCOPE)" == "checkpoint" ]]; then
        DELETE_QUEUE_BY_CHECKPOINT["$(job_get job SEND_SCHEDULE_JOB_ID)|$(job_get job SNAPSHOT_NAME)"]=1
      elif [[ "$(job_get job DELETE_SCOPE)" == "destination_checkpoint" ]]; then
        DELETE_QUEUE_BY_CHECKPOINT["$(job_get job SEND_SCHEDULE_JOB_ID)|$(job_get job DELETE_SCOPE)|$(job_get job SNAPSHOT)"]=1
      fi
      [[ -n "$pool" ]] && DELETE_QUEUE_COUNTS_BY_POOL["$pool"]=$(( ${DELETE_QUEUE_COUNTS_BY_POOL[$pool]:-0} + 1 ))
      [[ -n "$dataset" ]] && DELETE_QUEUE_COUNTS_BY_DATASET["$dataset"]=$(( ${DELETE_QUEUE_COUNTS_BY_DATASET[$dataset]:-0} + 1 ))
    done < "$DELETE_QUEUE_INBOX_FILE"
  fi

  DELETE_QUEUE_INDEX_LOADED=1
}

estimate_destination_checkpoint_reclaim_bytes() {
  local schedule_job_id="$1"
  local basename="$2"
  local cache_key="${schedule_job_id}|${basename}"
  local loaded_key="${schedule_job_id}|__loaded__"
  local transport="${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
  local dataset snap_name snap_epoch snap_base

  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  if [[ -z "${SEND_CHECKPOINT_RECLAIM_CACHE[$loaded_key]:-}" ]]; then
    while IFS= read -r dataset; do
      [[ -n "$dataset" ]] || continue
      load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"
      while IFS=$'\t' read -r snap_name snap_epoch; do
        [[ -n "$snap_name" ]] || continue
        snap_base="${snap_name##*@}"
        send_basename_matches_schedule "$snap_base" "$schedule_job_id" || continue
        SEND_CHECKPOINT_RECLAIM_CACHE["${schedule_job_id}|${snap_base}"]=$(( ${SEND_CHECKPOINT_RECLAIM_CACHE["${schedule_job_id}|${snap_base}"]:-0} + $(send_snapshot_written_bytes_cached "$snap_name" "$transport") ))
      done <<< "${SEND_DATASET_SNAPSHOT_LINES_ASC[$dataset]}"
    done < <(list_existing_destination_datasets_for_schedule "$schedule_job_id")
    SEND_CHECKPOINT_RECLAIM_CACHE["$loaded_key"]=1
  fi

  printf '%s' "${SEND_CHECKPOINT_RECLAIM_CACHE[$cache_key]:-0}"
}

queue_snapshot_delete_job() {
  local dataset="$1"
  local snapshot="$2"
  local queue_sort_epoch="$3"
  local message="$4"
  local send_schedule_job_id="${5:-}"
  local delete_scope="${6:-snapshot}"
  local snapshot_name snapshot_epoch job_id requested_epoch
  local guid="" createtxg=""
  local estimated_reclaim=0 pool="" send_transport="local"
  local parsed_schedule_job_id=""
  local -A props=()
  local -A job=()

  QUEUE_DELETE_LAST_ADDED=0
  QUEUE_DELETE_LAST_ESTIMATED_RECLAIM=0

  snapshot_name="${snapshot##*@}"
  pool="${dataset%%/*}"
  requested_epoch="$(date +%s)"

  if [[ -z "$send_schedule_job_id" ]]; then
    parsed_schedule_job_id="$(parse_send_checkpoint_schedule_id "$snapshot_name" 2>/dev/null || true)"
    if [[ -n "$parsed_schedule_job_id" ]]; then
      if [[ -z "${SCHEDULE_SOURCE_ROOT[$parsed_schedule_job_id]:-}" || -z "${SCHEDULE_DEST_ROOT[$parsed_schedule_job_id]:-}" ]]; then
        log "Skipping snapshot delete queue for ${snapshot}; send checkpoint ${snapshot_name} belongs to schedule ${parsed_schedule_job_id}, but that schedule is not loaded."
        return 0
      fi
      send_schedule_job_id="$parsed_schedule_job_id"
      delete_scope="snapshot"
    fi
  fi

  if [[ "$delete_scope" == "checkpoint" && -n "$send_schedule_job_id" ]]; then
    if [[ -z "${SCHEDULE_SOURCE_ROOT[$send_schedule_job_id]:-}" || -z "${SCHEDULE_DEST_ROOT[$send_schedule_job_id]:-}" ]]; then
      log "Skipping snapshot delete queue for ${snapshot}; send checkpoint schedule ${send_schedule_job_id} is not loaded."
      return 0
    fi
  fi

  if [[ -n "$send_schedule_job_id" ]] && checkpoint_basename_is_latest_common_for_schedule "$send_schedule_job_id" "$snapshot_name"; then
    log "Skipping snapshot delete queue for ${snapshot}; ${snapshot_name} is still the latest common checkpoint for schedule ${send_schedule_job_id}."
    return 0
  fi

  if [[ -n "$send_schedule_job_id" ]]; then
    send_transport="${SCHEDULE_TRANSPORT[$send_schedule_job_id]:-local}"
    send_transport="${send_transport,,}"
    [[ -n "$send_transport" ]] || send_transport="local"
  fi

  if [[ "$delete_scope" == "checkpoint" && -n "$send_schedule_job_id" ]]; then
    snapshot_delete_checkpoint_job_exists "$send_schedule_job_id" "$snapshot_name" && return 0
  else
    snapshot_delete_job_exists_for_snapshot "$snapshot" && return 0
  fi

  if [[ "$delete_scope" == "destination_checkpoint" && "$send_transport" == "ssh" ]]; then
    snapshot_epoch="$queue_sort_epoch"
    guid="$(zfs_guid_for_transport "$snapshot" ssh)" || return 1
    createtxg=""
  else
    zfs_get_snapshot_props_cached "$snapshot" props || return 1
    snapshot_epoch="${props[creation]:-0}"
    guid="${props[guid]:-}"
    createtxg="${props[createtxg]:-}"
  fi
  [[ "$snapshot_epoch" =~ ^[0-9]+$ ]] || snapshot_epoch=0
  [[ "$queue_sort_epoch" =~ ^[0-9]+$ ]] || queue_sort_epoch="$snapshot_epoch"

  if [[ ( "$delete_scope" == "checkpoint" || "$delete_scope" == "destination_checkpoint" ) && -n "$send_schedule_job_id" ]]; then
    estimated_reclaim="$(estimate_destination_checkpoint_reclaim_bytes "$send_schedule_job_id" "$snapshot_name")"
  else
    estimated_reclaim="$(send_snapshot_written_bytes_cached "$snapshot")"
  fi
  [[ "$estimated_reclaim" =~ ^[0-9]+$ ]] || estimated_reclaim=0

  if command -v sha1sum >/dev/null 2>&1; then
    job_id="delete-$(printf '%s' "$snapshot" | sha1sum | awk '{print substr($1,1,16)}')-${requested_epoch}"
  else
    job_id="delete-$(printf '%s' "$snapshot" | shasum | awk '{print substr($1,1,16)}')-${requested_epoch}"
  fi

  job[JOB_ID]="$job_id"
  job[STATE]="queued"
  job[REQUESTED_EPOCH]="$requested_epoch"
  job[QUEUE_SORT]=$(( queue_sort_epoch * 1000 + (RANDOM % 1000) ))
  job[DATASET]="$dataset"
  job[SNAPSHOT]="$snapshot"
  job[SNAPSHOT_NAME]="$snapshot_name"
  job[SNAPSHOT_EPOCH]="$snapshot_epoch"
  job[SNAPSHOT_GUID]="$guid"
  job[SNAPSHOT_CREATETXG]="$createtxg"
  job[DELETE_POOL]="$pool"
  job[SEND_CONFIG_HASH]="${LOADED_SEND_CONFIG_HASH:-$(send_config_hash)}"
  job[ESTIMATED_RECLAIM_BYTES]="$estimated_reclaim"
  job[SEND_PROTECTED]="0"
  job[DELETE_SCOPE]="$delete_scope"
  [[ "$delete_scope" != checkpoint ]] || job[DELETE_SCOPE]=snapshot
  job[RETRY_AT]="0"

  if [[ ( "$delete_scope" == "checkpoint" || "$delete_scope" == "destination_checkpoint" ) && -n "$send_schedule_job_id" ]]; then
    job[SEND_PROTECTED]="1"
    job[SEND_SCHEDULE_JOB_ID]="$send_schedule_job_id"
  fi

  submit_delete_queue_job job || return 1
  QUEUE_DELETE_LAST_ADDED=1
  QUEUE_DELETE_LAST_ESTIMATED_RECLAIM="$estimated_reclaim"
  DELETE_QUEUE_BY_SNAPSHOT["$snapshot"]=1
  if [[ "$delete_scope" == "checkpoint" && -n "$send_schedule_job_id" ]]; then
    DELETE_QUEUE_BY_CHECKPOINT["${send_schedule_job_id}|${snapshot_name}"]=1
  fi
  DELETE_QUEUE_COUNTS_BY_POOL["$pool"]=$(( ${DELETE_QUEUE_COUNTS_BY_POOL[$pool]:-0} + 1 ))
  DELETE_QUEUE_COUNTS_BY_DATASET["$dataset"]=$(( ${DELETE_QUEUE_COUNTS_BY_DATASET[$dataset]:-0} + 1 ))
  DELETE_QUEUE_INDEX_LOADED=1
}

snapshot_delete_conflicts_with_send_jobs() {
  local snapshot="$1" dataset="${1%@*}" file state source destination key
  local -A pending_send=()
  while IFS= read -r file; do
    job_load "$file" pending_send || continue
    [[ "${pending_send[JOB_TYPE]:-}" == send ]] || continue
    state="${pending_send[STATE]:-}"
    case "$state" in queued|running|retry_wait|canceling) ;; failed) [[ "${pending_send[RECOVERY_REQUIRED]:-0}" == 1 ]] || continue ;; *) continue ;; esac
    # Selected source identities are protected from submission. Planning publishes
    # exact base and receiver references while holding the shared dataset gates.
    # Waiting jobs retain these records, but no mutation/transfer locks.
    for key in SOURCE_SNAPSHOT SEND_PLAN_SNAPSHOT SEND_PLAN_BASE_SNAPSHOT SEND_PLAN_DEST_BASE_SNAPSHOT SEND_PLAN_DEST_SNAPSHOT SEND_RESUME_BASE_SNAPSHOT SEND_RESUME_DEST_BASE_SNAPSHOT; do
      [[ -n "${pending_send[$key]:-}" && "$snapshot" == "${pending_send[$key]}" ]] && return 0
    done
    # A partially published fan-out still owns every selected source snapshot,
    # including members whose child job file does not exist yet.
    if [[ -n "${pending_send[MEMBER_MANIFEST_HASH]:-}${pending_send[SNAPSHOT_INTENT_HASH]:-}" ]]; then
      for key in "${!pending_send[@]}"; do
        [[ "$key" =~ ^MEMBER_[0-9]+_SNAPSHOT$ ]] || continue
        [[ "$snapshot" == "${pending_send[$key]}" ]] && return 0
      done
    fi
    # An unplanned queued job has no right to pin an entire dataset. Active
    # workers still exclude their whole trees until verified process shutdown.
    case "$state" in running|canceling) ;; *) continue ;; esac
    source="${pending_send[SOURCE_ROOT]:-${pending_send[DATASET]:-}}"
    destination="${pending_send[DESTINATION_ROOT]:-}"
    if [[ -n "$source" && ( "$dataset" == "$source" || "$dataset" == "$source/"* ) ]]; then return 0; fi
    if [[ -n "$destination" && ( "$dataset" == "$destination" || "$dataset" == "$destination/"* ) ]]; then return 0; fi
  done < <(list_job_files)
  return 1
}

# Identical lock naming is used by the PHP batch worker. Ancestor locks also
# serialize recursive sends with rollback and deletion of child snapshots.
acquire_dataset_gates() {
  local mode="$1"; shift
  local dataset key fd
  DATASET_GATE_FDS=()
  ops_ensure_dir "$OPS_ROOT" || return 1
  ops_ensure_dir "$OPS_ROOT/dataset-locks" || return 1
  zfsas_safe_runtime_file "$OPS_ROOT/auto-cleanup.lock" || return 1
  exec {fd}>>"$OPS_ROOT/auto-cleanup.lock" || return 1
  chmod 0600 "$OPS_ROOT/auto-cleanup.lock"; ops_apply_owner "$OPS_ROOT/auto-cleanup.lock"
  if ! flock -n -s "$fd"; then exec {fd}>&-; return 1; fi
  DATASET_GATE_FDS+=("$fd")
  while IFS= read -r dataset; do
    [[ -n "$dataset" ]] || continue
    key="$(printf '%s' "$dataset" | sha256sum | cut -d' ' -f1)"
    zfsas_safe_runtime_file "$OPS_ROOT/dataset-locks/$key.lock" || return 1
    exec {fd}>>"$OPS_ROOT/dataset-locks/$key.lock" || { release_dataset_gates; return 1; }
    chmod 0600 "$OPS_ROOT/dataset-locks/$key.lock"; ops_apply_owner "$OPS_ROOT/dataset-locks/$key.lock"
    if ! flock -n "$mode" "$fd"; then exec {fd}>&-; release_dataset_gates; return 1; fi
    DATASET_GATE_FDS+=("$fd")
  done < <(for dataset in "$@"; do
    [[ -n "$dataset" ]] || continue
    while [[ "$dataset" == */* ]]; do printf '%s\n' "$dataset"; dataset="${dataset%/*}"; done
    printf '%s\n' "$dataset"
  done | sort -u)
}

release_dataset_gates() {
  local fd
  for fd in "${DATASET_GATE_FDS[@]:-}"; do [[ -n "$fd" ]] && exec {fd}>&-; done
  DATASET_GATE_FDS=()
}

latest_checkpoint_basename_for_schedule() {
  local schedule_job_id="$1"
  local result_var="$2"
  local prefix source_root dest_root snap_name snap_epoch snap_base newest_base="" newest_epoch=0
  local -A common=()

  printf -v "$result_var" ''
  prefix="$(job_prefix_for_schedule "$schedule_job_id")"
  source_root="${SCHEDULE_SOURCE_ROOT[$schedule_job_id]:-}"
  dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
  collect_latest_common_checkpoint_basenames_for_schedule "$schedule_job_id" common

  ((${#common[@]} > 0)) || return 0

  if [[ -n "$source_root" ]] && dataset_exists "$source_root"; then
    while IFS=$'\t' read -r snap_name snap_epoch; do
      [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
      snap_base="${snap_name##*@}"
      [[ -n "${common[$snap_base]:-}" ]] || continue
      if (( snap_epoch >= newest_epoch )); then
        newest_epoch="$snap_epoch"
        newest_base="$snap_base"
      fi
    done < <(job_list_basenames_for_root "$source_root" "$prefix")
  fi

  if [[ -n "$dest_root" ]] && dataset_exists "$dest_root"; then
    while IFS=$'\t' read -r snap_name snap_epoch; do
      [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
      snap_base="${snap_name##*@}"
      [[ -n "${common[$snap_base]:-}" ]] || continue
      if (( snap_epoch >= newest_epoch )); then
        newest_epoch="$snap_epoch"
        newest_base="$snap_base"
      fi
    done < <(job_list_basenames_for_root "$dest_root" "$prefix")
  fi

  printf -v "$result_var" '%s' "$newest_base"
}

list_existing_destination_datasets_for_schedule() {
  local schedule_job_id="$1"
  local dest_root include_children transport dataset datasets=""

  if [[ -n "${SEND_DESTINATION_DATASETS_BY_SCHEDULE[$schedule_job_id]+set}" ]]; then
    printf '%s' "${SEND_DESTINATION_DATASETS_BY_SCHEDULE[$schedule_job_id]}"
    return 0
  fi

  dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
  include_children="${SCHEDULE_INCLUDE_CHILDREN[$schedule_job_id]:-0}"
  transport="${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
  transport="${transport,,}"
  [[ -n "$transport" ]] || transport="local"
  if [[ "$transport" == "ssh" ]]; then
    while IFS= read -r dataset; do
      [[ -n "$dataset" ]] || continue
      datasets+="${dataset}"$'\n'
    done < <(ssh_dataset_tree_inventory "$dest_root" "$include_children" || true)
    SEND_DESTINATION_DATASETS_BY_SCHEDULE["$schedule_job_id"]="$datasets"
    printf '%s' "$datasets"
    return 0
  fi
  if [[ "$transport" == "spiped" ]]; then
    SEND_DESTINATION_DATASETS_BY_SCHEDULE["$schedule_job_id"]=""
    return 0
  fi
  if [[ -z "$dest_root" ]] || ! dataset_exists "$dest_root"; then
    SEND_DESTINATION_DATASETS_BY_SCHEDULE["$schedule_job_id"]=""
    return 0
  fi

  if [[ "$include_children" == "1" ]]; then
    while IFS= read -r dataset; do
      [[ -n "$dataset" ]] || continue
      datasets+="${dataset}"$'\n'
    done < <(zfs list -H -o name -t filesystem,volume -r "$dest_root" 2>/dev/null || true)
  else
    datasets="${dest_root}"$'\n'
  fi

  SEND_DESTINATION_DATASETS_BY_SCHEDULE["$schedule_job_id"]="$datasets"
  printf '%s' "$datasets"
}

list_schedule_job_ids_for_destination_pool() {
  local pool="$1"
  local schedule_job_id dest_root

  for schedule_job_id in "${SCHEDULE_JOB_IDS[@]}"; do
    dest_root="${SCHEDULE_DEST_ROOT[$schedule_job_id]:-}"
    [[ -n "$dest_root" ]] || continue
    [[ "${dest_root%%/*}" == "$pool" ]] || continue
    printf '%s\n' "$schedule_job_id"
  done
}

add_planned_reclaim_for_capacity_dataset() {
  local reclaimed_dataset="$1"
  local reclaim_bytes="$2"
  local capacity_dataset="$3"
  local delta_map_name="$4"
  local token base constraints transport="${5:-local}"

  [[ -n "$capacity_dataset" && -n "$delta_map_name" ]] || return 0
  [[ "$reclaim_bytes" =~ ^[0-9]+$ ]] || return 0
  (( reclaim_bytes > 0 )) || return 0

  local -n delta_ref="$delta_map_name"
  constraints="$(emit_dataset_capacity_constraints_for_transport "$capacity_dataset" "$transport")" || return 1
  while IFS=$'\t' read -r token base; do
    [[ -n "$token" ]] || continue
    candidate_affects_constraint "$reclaimed_dataset" "$token" || continue
    delta_ref["$token"]=$(( ${delta_ref[$token]:-0} + reclaim_bytes ))
  done <<< "$constraints"
}

queue_destination_retention_for_dataset() {
  local dataset="$1"
  local schedule_job_id="$2"
  local newest_send_basename="$3"
  local mode="${4:-retention}"
  local capacity_dataset="${5:-}"
  local delta_map_name="${6:-}"
  local snap_name snap_epoch snap_base snap_age written_bytes userrefs snapshot_schedule_job_id
  local transport="local"
  local newest_snapshot=""
  local zero_change_anchor=""
  local keep_all_seconds keep_daily_seconds keep_weekly_seconds
  local week_key day_key
  local now_epoch
  local -A protected=()
  local -A kept_day=()
  local -A kept_week=()
  local -A queued_checkpoint_basenames=()

  if [[ -n "$schedule_job_id" ]]; then
    transport="${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
    transport="${transport,,}"
    [[ -n "$transport" ]] || transport="local"
  fi
  if [[ "$transport" == "ssh" ]]; then
    ssh_dataset_exists "$dataset" || return 0
  else
    dataset_exists "$dataset" || return 0
  fi
  load_send_dataset_snapshot_cache_for_transport "$dataset" "$transport"

  keep_all_seconds="$(send_retention_keep_all_seconds)"
  keep_daily_seconds="$(send_retention_keep_daily_until_seconds)"
  keep_weekly_seconds="$(send_retention_keep_weekly_until_seconds)"
  now_epoch="$(date +%s)"
  cached_all_scheduled_job_protected_basenames protected
  [[ -n "$newest_send_basename" ]] && protected["$newest_send_basename"]=1

  while IFS=$'\t' read -r snap_name snap_epoch; do
    [[ -n "$snap_name" && -n "$snap_epoch" ]] || continue
    snap_base="${snap_name##*@}"

    if [[ -z "$newest_snapshot" ]]; then
      newest_snapshot="$snap_name"
      if [[ "$mode" == "zero_change" ]]; then
        written_bytes="$(send_snapshot_written_bytes_cached "$snap_name" "$transport")"
        if (( written_bytes == 0 )); then
          zero_change_anchor="$snap_name"
        fi
      fi
      continue
    fi

    userrefs="$(send_snapshot_userrefs_count_cached "$snap_name" "$transport")"
    (( userrefs == 0 )) || continue
    send_snapshot_has_clones_cached "$snap_name" "$transport" && continue
    [[ -z "${protected[$snap_base]:-}" ]] || continue

    if [[ "$mode" == "zero_change" ]]; then
      written_bytes="$(send_snapshot_written_bytes_cached "$snap_name" "$transport")"
      if (( written_bytes == 0 )); then
        if [[ -n "$zero_change_anchor" ]]; then
          snapshot_schedule_job_id="$(parse_send_checkpoint_schedule_id "$snap_base" 2>/dev/null || true)"
          if [[ "$transport" == "ssh" && -z "$snapshot_schedule_job_id" ]]; then
            log "Skipping remote SSH destination snapshot ${snap_name}; only send-managed checkpoints are eligible for remote zero-change cleanup."
            continue
          fi
          if [[ -n "$snapshot_schedule_job_id" ]]; then
            log "Skipping post-send zero-change cleanup for send checkpoint ${snap_name}; checkpoint retention owns send checkpoint deletion."
            continue
          fi
          queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by post-send zero-change cleanup." || true
          if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
            add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
          fi
          continue
        fi
        zero_change_anchor="$snap_name"
      else
        zero_change_anchor=""
      fi
      continue
    fi

    snap_age=$(( now_epoch - snap_epoch ))
    if (( snap_age > keep_weekly_seconds )); then
      snapshot_schedule_job_id="$(parse_send_checkpoint_schedule_id "$snap_base" 2>/dev/null || true)"
      if [[ "$transport" == "ssh" && -z "$snapshot_schedule_job_id" ]]; then
        log "Skipping remote SSH destination snapshot ${snap_name}; only send-managed checkpoints are eligible for remote retention cleanup."
        continue
      fi
      if [[ -n "$snapshot_schedule_job_id" ]]; then
        [[ -z "${queued_checkpoint_basenames[$snap_base]:-}" ]] || continue
        queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send retention cleanup." "$snapshot_schedule_job_id" "destination_checkpoint" || true
        if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
          add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
        fi
        queued_checkpoint_basenames["$snap_base"]=1
      else
        queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send retention cleanup." || true
        if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
          add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
        fi
      fi
      continue
    fi

    if (( snap_age > keep_daily_seconds )); then
      week_key="$(send_week_key_for_epoch "$snap_epoch")"
      if [[ -z "${kept_week[$week_key]:-}" ]]; then
        kept_week["$week_key"]=1
      else
        snapshot_schedule_job_id="$(parse_send_checkpoint_schedule_id "$snap_base" 2>/dev/null || true)"
        if [[ "$transport" == "ssh" && -z "$snapshot_schedule_job_id" ]]; then
          log "Skipping remote SSH destination snapshot ${snap_name}; only send-managed checkpoints are eligible for remote retention cleanup."
          continue
        fi
        if [[ -n "$snapshot_schedule_job_id" ]]; then
          [[ -z "${queued_checkpoint_basenames[$snap_base]:-}" ]] || continue
          queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send weekly retention cleanup." "$snapshot_schedule_job_id" "destination_checkpoint" || true
          if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
            add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
          fi
          queued_checkpoint_basenames["$snap_base"]=1
        else
          queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send weekly retention cleanup." || true
          if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
            add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
          fi
        fi
      fi
      continue
    fi

    if (( snap_age > keep_all_seconds )); then
      day_key="$(send_day_key_for_epoch "$snap_epoch")"
      if [[ -z "${kept_day[$day_key]:-}" ]]; then
        kept_day["$day_key"]=1
      else
        snapshot_schedule_job_id="$(parse_send_checkpoint_schedule_id "$snap_base" 2>/dev/null || true)"
        if [[ "$transport" == "ssh" && -z "$snapshot_schedule_job_id" ]]; then
          log "Skipping remote SSH destination snapshot ${snap_name}; only send-managed checkpoints are eligible for remote retention cleanup."
          continue
        fi
        if [[ -n "$snapshot_schedule_job_id" ]]; then
          [[ -z "${queued_checkpoint_basenames[$snap_base]:-}" ]] || continue
          queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send daily retention cleanup." "$snapshot_schedule_job_id" "destination_checkpoint" || true
          if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
            add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
          fi
          queued_checkpoint_basenames["$snap_base"]=1
        else
          queue_snapshot_delete_job "$dataset" "$snap_name" "$snap_epoch" "Queued by scheduled-send daily retention cleanup." || true
          if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
            add_planned_reclaim_for_capacity_dataset "$dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
          fi
        fi
      fi
    fi
  done <<< "${SEND_DATASET_SNAPSHOT_LINES_DESC[$dataset]}"
}

active_delete_state_count_for_pool() {
  local pool="$1"
  ensure_active_delete_queue_index
  printf '%s' "${DELETE_QUEUE_COUNTS_BY_POOL[$pool]:-0}"
}

active_delete_inbox_count_for_pool() {
  local pool="$1"
  local count=0 line
  local fields=()
  local dataset delete_pool

  [[ -f "$DELETE_QUEUE_INBOX_FILE" ]] || {
    printf '0'
    return 0
  }

  while IFS= read -r line; do
    IFS=$'\t' read -r -a fields <<< "$line"
    [[ "${fields[0]:-}" == "ENQUEUE" || "${fields[0]:-}" == "ENQUEUE3" ]] || continue
    dataset="${fields[4]:-}"
    delete_pool="${fields[10]:-${dataset%%/*}}"
    [[ "$delete_pool" == "$pool" ]] || continue
    count=$((count + 1))
  done < "$DELETE_QUEUE_INBOX_FILE"

  printf '%s' "$count"
}

active_delete_queue_count_for_pool() {
  local pool="$1"
  local state_count inbox_count

  state_count="$(active_delete_state_count_for_pool "$pool")"
  inbox_count="$(active_delete_inbox_count_for_pool "$pool")"
  [[ "$state_count" =~ ^[0-9]+$ ]] || state_count=0
  [[ "$inbox_count" =~ ^[0-9]+$ ]] || inbox_count=0
  printf '%s' "$(( state_count + inbox_count ))"
}

pool_has_active_delete_jobs() {
  local count
  count="$(active_delete_queue_count_for_pool "$1")"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  (( count > 0 ))
}

queue_pool_retention_cleanup() {
  local pool="$1"
  local capacity_dataset="$2"
  local delta_map_name="$3"
  local schedule_job_id dataset newest_send_basename="" transport="${4:-local}"

  while IFS= read -r schedule_job_id; do
    [[ -n "$schedule_job_id" ]] || continue
    [[ "${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}" == "$transport" ]] || continue
    latest_checkpoint_basename_for_schedule "$schedule_job_id" newest_send_basename
    while IFS= read -r dataset; do
      [[ -n "$dataset" ]] || continue
      queue_destination_retention_for_dataset "$dataset" "$schedule_job_id" "$newest_send_basename" "retention" "$capacity_dataset" "$delta_map_name"
    done < <(list_existing_destination_datasets_for_schedule "$schedule_job_id")
  done < <(list_schedule_job_ids_for_destination_pool "$pool")
}

queue_pool_free_space_cleanup_for_target() {
  local pool="$1"
  local capacity_dataset="$2"
  local target_bytes="$3"
  local delta_map_name="$4"
  local effective candidate_snapshot candidate_epoch candidate_dataset transport="${5:-local}"
  local schedule_id best_id="" best_epoch=0 this_snapshot this_epoch snapshot_basename snapshot_schedule_id delete_scope
  # shellcheck disable=SC2034
  local -a active_constraints=()

  [[ -n "$pool" && -n "$capacity_dataset" ]] || return 1
  [[ "$target_bytes" =~ ^[0-9]+$ ]] || return 1

  while :; do
    get_dataset_active_constraints "$capacity_dataset" "$delta_map_name" effective active_constraints "$transport" || return 1
    (( effective >= target_bytes )) && return 0

    candidate_snapshot=""
    candidate_epoch=0
    best_id=""
    best_epoch=0
    for schedule_id in "${SCHEDULE_JOB_IDS[@]}"; do
      [[ -n "$schedule_id" ]] || continue
      [[ "${SCHEDULE_TRANSPORT[$schedule_id]:-local}" == "$transport" ]] || continue
      [[ "$(schedule_destination_pool "$schedule_id")" == "$pool" ]] || continue
      this_snapshot=""
      this_epoch=0
      if find_oldest_deletable_destination_snapshot_for_schedule "$schedule_id" active_constraints this_snapshot this_epoch; then
        if [[ -z "$best_id" ]] || (( this_epoch < best_epoch )); then
          best_id="$schedule_id"
          best_epoch="$this_epoch"
          candidate_snapshot="$this_snapshot"
          candidate_epoch="$this_epoch"
        fi
      fi
    done
    [[ -n "$best_id" && -n "$candidate_snapshot" ]] || return 1

    candidate_dataset="${candidate_snapshot%@*}"
    snapshot_basename="${candidate_snapshot##*@}"
    snapshot_schedule_id="$(parse_send_checkpoint_schedule_id "$snapshot_basename" 2>/dev/null || true)"
    delete_scope="snapshot"
    if [[ -n "$snapshot_schedule_id" ]]; then
      delete_scope="destination_checkpoint"
    fi
    queue_snapshot_delete_job "$candidate_dataset" "$candidate_snapshot" "$candidate_epoch" "Queued by scheduled-send low-space cleanup." "$snapshot_schedule_id" "$delete_scope" || true
    if (( QUEUE_DELETE_LAST_ADDED == 1 )); then
      add_planned_reclaim_for_capacity_dataset "$candidate_dataset" "$QUEUE_DELETE_LAST_ESTIMATED_RECLAIM" "$capacity_dataset" "$delta_map_name" "$transport" || return 1
      continue
    fi

    return 1
  done
}

queue_pool_free_space_cleanup_for_schedule() {
  local schedule_job_id="$1"
  local capacity_dataset="$2"
  local delta_map_name="$3"
  local threshold="${SCHEDULE_THRESHOLD_BYTES[$schedule_job_id]}"
  local pool

  pool="$(schedule_destination_pool "$schedule_job_id")"
  [[ "$threshold" =~ ^[0-9]+$ ]] || return 1
  queue_pool_free_space_cleanup_for_target "$pool" "$capacity_dataset" "$threshold" "$delta_map_name" "${SCHEDULE_TRANSPORT[$schedule_job_id]:-local}"
}

queue_schedule_zero_change_cleanup_for_dataset() {
  local schedule_job_id="$1"
  local dataset="$2"
  local newest_send_basename="$3"

  [[ -n "$schedule_job_id" && -n "$dataset" && -n "$newest_send_basename" ]] || return 1
  queue_destination_retention_for_dataset "$dataset" "$schedule_job_id" "$newest_send_basename" "zero_change"
}

defer_send_launch_approval() {
  local job_path="$1"
  local assoc_name="$2"
  local message="$3"
  local delay="${4:-3}"
  local now_epoch
  # shellcheck disable=SC2178
  local -n launch_job_ref="$assoc_name"

  [[ -n "$job_path" ]] || return 1
  [[ "$delay" =~ ^[0-9]+$ ]] || delay=3
  now_epoch="$(date +%s)"
  launch_job_ref[STATE]="retry_wait"
  launch_job_ref[PHASE]="retry_wait"
  launch_job_ref[RETRY_AT]="$((now_epoch + delay))"
  launch_job_ref[LAST_MESSAGE]="$message"
  job_write "$job_path" "$assoc_name" || true
  return 1
}

fail_send_launch_approval() {
  local -n failed_launch="$2"
  failed_launch[STATE]="failed"
  failed_launch[PHASE]="$3"
  failed_launch[RETRY_AT]="0"
  failed_launch[WORKER_PID]=""
  failed_launch[LAST_ERROR]="$4"
  failed_launch[LAST_MESSAGE]="$4"
  preserve_failed_send_log_for_job "$2" || true
  job_write "$1" "$2"
}

approve_send_job_space_for_launch() {
  local job_path="$1"
  local reservation_pid="$2"
  local job_id destination capacity_dataset dest_pool required_bytes buffer_bytes needed_bytes="" available_bytes=""
  local freeing_bytes shortfall threshold_bytes cleanup_target now_epoch last_cleanup_at prep_job_id prep_path prep_state send_transport
  local -A launch_job=()
  local -A prep_job=()
  local -A planned_reclaim=()

  [[ -n "$job_path" && "$reservation_pid" =~ ^[0-9]+$ ]] || return 1
  job_load "$job_path" launch_job || return 1
  # Capacity approval can initiate retention cleanup before a worker exists.
  if ! validate_send_retention; then
    fail_send_launch_approval "$job_path" launch_job invalid_config "Invalid destination retention settings. Review the retention windows before sending."
    return 1
  fi
  job_id="$(job_get launch_job JOB_ID)"
  destination="$(job_get launch_job SEND_PLAN_DESTINATION)"
  [[ -n "$destination" ]] || destination="$(job_get launch_job DESTINATION_ROOT)"
  required_bytes="$(job_get launch_job SPACE_REQUIRED_BYTES 0)"
  send_transport="${launch_job[SEND_TRANSPORT]:-${launch_job[TRANSPORT]:-local}}"
  send_transport="${send_transport,,}"
  if [[ "$send_transport" != local && "$send_transport" != ssh ]]; then
    fail_send_launch_approval "$job_path" launch_job unsupported_transport "This legacy transport cannot verify the receiver. Review the job and use local or SSH replication."
    return 1
  fi
  [[ -n "$job_id" && -n "$destination" && "$required_bytes" =~ ^[0-9]+$ ]] || return 1

  prep_job_id="$(job_get launch_job PREP_JOB_ID)"
  if [[ -n "$prep_job_id" ]]; then
    if ! find_job_by_id "$prep_job_id" prep_path || ! job_load "$prep_path" prep_job; then
      defer_send_launch_approval "$job_path" launch_job "Waiting for pool prep to reappear." 3
      return 1
    fi
    prep_state="$(job_get prep_job STATE)"
    case "$prep_state" in
      complete|skipped)
        ;;
      *)
        defer_send_launch_approval "$job_path" launch_job "Waiting for pool prep." 3
        return 1
        ;;
    esac
  fi

  if send_space_reservation_exists_for_job "$job_id"; then
    return 0
  fi

  if (( required_bytes == 0 )); then
    launch_job[LAST_MESSAGE]="Destination space approval not required."
    launch_job[SPACE_APPROVED_AT]="$(date +%s)"
    job_write "$job_path" launch_job
    return
  fi

  if ! capacity_dataset="$(nearest_existing_dataset_ancestor_for_transport "$destination" "$send_transport")" || [[ -z "$capacity_dataset" ]]; then
    defer_send_launch_approval "$job_path" launch_job "Unable to verify the destination pool. Check receiver availability." 30
    return 1
  fi
  dest_pool="${capacity_dataset%%/*}"
  [[ -n "$dest_pool" ]] || return 1

  buffer_bytes="$(send_space_buffer_bytes "$required_bytes")"
  if acquire_send_space_reservation_for_transport "$job_id" "$reservation_pid" "$destination" "$capacity_dataset" "$required_bytes" "$buffer_bytes" available_bytes needed_bytes "$send_transport"; then
    launch_job[LAST_MESSAGE]="Destination space approved."
    launch_job[SPACE_APPROVED_AT]="$(date +%s)"
    if ! job_write "$job_path" launch_job; then
      release_send_space_reservation_for_job "$job_id"
      return 1
    fi
    return 0
  fi

  # Reservation I/O failures do not establish a measured shortage.
  if [[ ! "$needed_bytes" =~ ^[0-9]+$ || ! "$available_bytes" =~ ^[0-9]+$ ]]; then
    defer_send_launch_approval "$job_path" launch_job "Unable to verify destination space or reserve capacity. Check the receiver and runtime storage." 30
    return 1
  fi
  shortfall=$(( needed_bytes > available_bytes ? needed_bytes - available_bytes : 0 ))
  if ! freeing_bytes="$(get_pool_freeing_for_transport "$dest_pool" "$send_transport")" || [[ ! "$freeing_bytes" =~ ^[0-9]+$ ]]; then
    defer_send_launch_approval "$job_path" launch_job "Unable to measure pending ZFS space reclamation." 30
    return 1
  fi

  if (( shortfall <= 0 || freeing_bytes >= shortfall )); then
    defer_send_launch_approval "$job_path" launch_job "Waiting for ZFS freeing to satisfy destination space." 3
    return 1
  fi

  if pool_has_active_delete_jobs "$dest_pool"; then
    defer_send_launch_approval "$job_path" launch_job "Waiting for queued destination cleanup to free space." 3
    return 1
  fi

  now_epoch="$(date +%s)"
  last_cleanup_at="$(job_get launch_job SPACE_CLEANUP_REQUESTED_AT 0)"
  [[ "$last_cleanup_at" =~ ^[0-9]+$ ]] || last_cleanup_at=0
  if (( now_epoch - last_cleanup_at < 30 )); then
    defer_send_launch_approval "$job_path" launch_job "Waiting for destination cleanup planning cooldown." 3
    return 1
  fi

  if ! acquire_pool_prep_lock "$dest_pool"; then
    defer_send_launch_approval "$job_path" launch_job "Waiting for destination cleanup planner lock." 3
    return 1
  fi
  launch_job[SPACE_CLEANUP_REQUESTED_AT]="$now_epoch"
  launch_job[LAST_MESSAGE]="Planning destination cleanup for send space."
  if ! job_write "$job_path" launch_job; then
    release_pool_prep_lock "$dest_pool"
    return 1
  fi
  cleanup_target="$needed_bytes"
  threshold_bytes="$(job_get launch_job THRESHOLD_BYTES 0)"
  if [[ "$threshold_bytes" =~ ^[0-9]+$ ]] && (( threshold_bytes > cleanup_target )); then
    cleanup_target="$threshold_bytes"
  fi
  log "Destination space approval is short on pool ${dest_pool}; queue manager is planning cleanup up to ${cleanup_target} bytes for ${job_id}."
  queue_pool_retention_cleanup "$dest_pool" "$capacity_dataset" planned_reclaim "$send_transport" || true
  queue_pool_free_space_cleanup_for_target "$dest_pool" "$capacity_dataset" "$cleanup_target" planned_reclaim "$send_transport" || true
  release_pool_prep_lock "$dest_pool"
  if pool_has_active_delete_jobs "$dest_pool"; then
    ensure_delete_worker_for_backlog
    defer_send_launch_approval "$job_path" launch_job "Waiting for queued destination cleanup to free space." 3
  elif compgen -G "$SEND_SPACE_RESERVATION_DIR/*.reservation" >/dev/null; then
    defer_send_launch_approval "$job_path" launch_job "Waiting for active transfer space reservations to be released." 3
  elif (( freeing_bytes > 0 )); then
    defer_send_launch_approval "$job_path" launch_job "Waiting for ZFS freeing before measuring destination space again." 3
  else
    fail_send_launch_approval "$job_path" launch_job insufficient_space "Insufficient destination space: need ${needed_bytes} bytes, measured ${available_bytes} available. No eligible cleanup remains. Check the receiver and free space or change the destination before starting a new run."
  fi
  return 1
}
