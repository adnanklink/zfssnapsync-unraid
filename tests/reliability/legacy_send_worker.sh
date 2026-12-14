#!/bin/bash
set -euo pipefail
[[ -f /.dockerenv ]] || exit 77
source /usr/local/emhttp/plugins/zfs.snapsync/scripts/ops-queue-lib.sh
ensure_runtime_layout
mkdir -p "$CONFIG_DIR" /var/local/emhttp
echo mdState=STARTED > /var/local/emhttp/var.ini
echo SEND_KEEP_ALL_FOR_DAYS=08x > "$SEND_CONFIG_FILE"
load_send_config
printf '#!/bin/bash\n[[ "$1" == version ]] && exit 0\ntouch /tmp/zfs-called\nexit 1\n' > /usr/local/bin/zfs
chmod +x /usr/local/bin/zfs

declare -A record=([JOB_TYPE]=send [JOB_MODE]=scheduled [JOB_ACTION]=prepare [STATE]=queued
  [SEND_TRANSPORT]=spiped [SOURCE_ROOT]=tank/data [DESTINATION_ROOT]=backup/data)
path="$OPS_JOBS_DIR/test.job"
launch() {
  local job_id='' slot=''
  acquire_send_worker_launch_slot preflight 1 slot
  claim_send_job_path_for_launch "$path" job_id
  [[ "$job_id" == "${record[JOB_ID]}" ]] || { echo 'Launcher lost the claimed job ID.' >&2; exit 1; }
  if [[ $1 == replaced ]]; then
    sed -i 's/^JOB_ID=.*/JOB_ID="replacement"/' "$path"
  fi
  ZFSAS_LAUNCHER_PID=$$ ZFSAS_JOB_ID="$job_id" ZFSAS_JOB_PATH="$path" \
    ZFSAS_CLAIM_SELECTOR=non_pool_prep_preflight ZFSAS_WORKER_LOCK_DIR="$slot" \
    timeout 15 setsid -w /usr/local/sbin/zfs_snapsync_send_worker
  [[ ! -e "$slot" && ! -e "$(job_lock_dir_for_id "$job_id")" ]]
  job_load "$path" record
}
record[JOB_ID]=legacy
job_write "$path" record
launch invalid
[[ ${record[STATE]} == failed && ${record[LAST_ERROR]} == *retention* && ${record[RETRY_AT]} == 0 ]]
record[STATE]=queued
job_write "$path" record
declare -A stale=()
job_load "$path" stale
launch replaced
[[ ${record[JOB_ID]} == replacement && ${record[STATE]} == queued ]]
if job_write "$path" stale; then echo 'Stale job replaced a different identity.' >&2; exit 1; fi

# The handler can also plan cleanup before starting a transfer worker.
record[SPACE_REQUIRED_BYTES]=100
job_write "$path" record
if approve_send_job_space_for_launch "$path" "$$"; then echo 'Invalid retention accepted.' >&2; exit 1; fi
job_load "$path" record
[[ ${record[STATE]} == failed && ${record[PHASE]} == invalid_config && ${record[LAST_ERROR]} == *retention* ]]
echo SEND_KEEP_ALL_FOR_DAYS=010 > "$SEND_CONFIG_FILE"
load_send_config
record[STATE]=queued
record[SEND_CONFIG_HASH]="$LOADED_SEND_CONFIG_HASH"
job_write "$path" record
launch unsupported
[[ ${record[STATE]} == failed && ${record[LAST_ERROR]} == *'cannot verify'* ]]
record[STATE]=queued
job_write "$path" record
if approve_send_job_space_for_launch "$path" "$$"; then echo 'Unsupported transport accepted.' >&2; exit 1; fi
job_load "$path" record
[[ ${record[STATE]} == failed && ${record[PHASE]} == unsupported_transport ]]
[[ ! -e /tmp/zfs-called && ! -s "$DELETE_QUEUE_INBOX_FILE" ]]

# A job can change while the reconciler is checking the old process group.
(
  original="$OPS_JOBS_DIR/canceling.job"
  declare -A canceled=([JOB_ID]=original [JOB_TYPE]=send [STATE]=canceling [REVISION]=4 [CANCELLED_BY_USER]=1)
  declare -A replacement=([JOB_ID]=different [JOB_TYPE]=send [STATE]=queued [REVISION]=4)
  stop_send_process_group() { job_write_unlocked "$original" replacement; }
  for field in identity revision worker; do
    job_write_unlocked "$original" canceled
    case "$field" in
      revision) replacement=([JOB_ID]=original [JOB_TYPE]=send [STATE]=canceling [REVISION]=5) ;;
      worker) replacement=([JOB_ID]=original [JOB_TYPE]=send [STATE]=canceling [REVISION]=4 [WORKER_START]=123) ;;
    esac
    job_write_unlocked /tmp/expected replacement
    reconcile_stale_jobs
    cmp /tmp/expected "$original"
  done
  stop_send_process_group() { return 0; }
  job_write_unlocked "$original" canceled
  reconcile_stale_jobs
  job_load "$original" canceled
  [[ ${canceled[STATE]} == failed && ${canceled[PHASE]} == canceled && ${canceled[REVISION]} == 5 ]]
)

# Checking from the leader must stop real children and exclude the inspector.
timeout 10 setsid -w bash -ec '
  source /usr/local/emhttp/plugins/zfs.snapsync/scripts/ops-queue-lib.sh
  sleep 60 & child=$!
  stop_send_process_group "$$" "$(process_start_time "$$")" "$$"
  if kill -0 "$child" 2>/dev/null; then exit 1; fi
'
send_group_members() { return 1; }
if stop_send_process_group 99999999; then echo 'Unverified shutdown accepted.' >&2; exit 1; fi
send_attempt_alive 99999999
echo 'PASS: legacy worker claim handoff, job replacement, invalid retention, launch cleanup and pre-dispatch refusal'
