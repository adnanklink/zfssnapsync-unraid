#!/bin/bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
source "$ROOT/source/usr/local/emhttp/plugins/zfs.snapsync/scripts/ops-queue-lib.sh"
fixture="$(mktemp -d)"
trap 'rm -rf "$fixture"' EXIT
OPS_ROOT="$fixture/ops"; OPS_JOBS_DIR="$OPS_ROOT/jobs"; CONFIG_DIR="$fixture/config"
mkdir -p "$OPS_JOBS_DIR" "$CONFIG_DIR/send-control/cancelled" "$CONFIG_DIR/send-control/paused"
ops_apply_owner() { :; }
declare -A job=([JOB_ID]=run1 [JOB_TYPE]=send [STATE]=running [PHASE]=sending)
path="$OPS_JOBS_DIR/1.job"
job_write "$path" job
declare -A old=() disk=()
job_load "$path" old
job[STATE]=complete
job_write "$path" job
if job_write "$path" old; then echo 'stale publication accepted'; exit 1; fi
job_load "$path" disk
[[ "${disk[STATE]}" == complete ]]
touch "$CONFIG_DIR/send-control/cancelled/run1"
job[STATE]=running
if job_write "$path" job; then echo 'canceled worker publication accepted'; exit 1; fi
declare -A child=([JOB_ID]=child1 [PARENT_RUN_ID]=run1 [JOB_TYPE]=send [STATE]=queued)
if job_write "$OPS_JOBS_DIR/2.job" child; then echo 'late child publication accepted'; exit 1; fi
[[ ! -e "$OPS_JOBS_DIR/2.job" ]]
# Real isolated process group: descendants must stop even when the leader crashes.
setsid bash -c 'sleep 120 & wait' &
group=$!
sleep 0.1
start="$(process_start_time "$group")"
kill -KILL "$group"
wait "$group" 2>/dev/null || true
stop_send_process_group "$group" "$start"
[[ -z "$(send_group_members "$group")" ]]
echo 'PASS: stale workers, canceled fan-out, orphan pipeline shutdown'

# Writers previously published zero bytes when sort failed and advanced the
# in-memory revision even when the final rename failed.
(
  declare -A record=([JOB_TYPE]=send [JOB_ID]=write [STATE]=queued [SEND_CONFIG_HASH]=fixture)
  path="$OPS_JOBS_DIR/write.job"
  sort() { return 1; }
  record[LAST_ERROR]=$'line one\nSTATE="failed"\rquoted "path" \\dir'
  job_write "$path" record
  job_load "$path" disk
  [[ "${disk[STATE]}" == queued && "${disk[REVISION]}" == 1 &&
     "${disk[LAST_ERROR]}" == 'line one STATE="failed" quoted "path" \dir' ]]
  cp "$path" "$fixture/published"
  record[STATE]=running
  mv() { return 1; }
  if job_write "$path" record; then echo 'Failed rename reported success'; exit 1; fi
  unset -f mv
  cmp "$fixture/published" "$path"
  [[ "${record[REVISION]}" == 1 ]]
  # A real write failure, with a file size limit local to the child.
  (
    trap '' XFSZ
    ulimit -f 1
    printf -v 'record[LAST_MESSAGE]' '%04096d' 0
    if job_write "$path" record; then echo 'Short write reported success'; exit 1; fi
    [[ "${record[REVISION]}" == 1 ]]
  ) 2>"$fixture/short-write.log"
  grep -q 'File too large' "$fixture/short-write.log"
  cmp "$fixture/published" "$path"
  if compgen -G "$path.tmp.*"; then echo 'Unpublished file left behind'; exit 1; fi
  job_write "$path" record
  job_load "$path" disk
  [[ "${disk[STATE]}" == running && "${disk[REVISION]}" == 2 ]]
)
echo 'PASS: complete legacy records without sort, escaped fields, short write and rename failure, safe retry'
