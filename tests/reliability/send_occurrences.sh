#!/bin/bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
source "$ROOT/source/usr/local/emhttp/plugins/zfs.snapsync/scripts/ops-queue-lib.sh"
# No legacy transport can create a second occurrence, even with an old config.
if declare -F enqueue_scheduled_send_jobs_due || declare -F enqueue_scheduled_prepare_job; then
  echo 'Obsolete scheduler is still available.' >&2
  exit 1
fi
echo 'PASS: no Bash scheduled send admission'

# Draining the old queue must use the same job grammar and decimal sizes as
# the coordinator, including old five-field records and a legacy frequency.
SEND_JOBS='aaaaaaaaaaaa|tank/a|backup/a|15m|010GB;bbbbbbbbbbbb|tank/b|backup/b|12h|08G|1|SSH;cccccccccccc|tank/c|backup/c|7d|0T|0|local'
SEND_JOBS+=';dddddddddddd|tank/d|backup/d|6h|16777216T;aaaaaaaaaaaa|tank/new|backup/new|1d|1G;malformed'
SEND_JOBS+=';eeeeeeeeeeee|tank/e|backup//e|1d|20G;ffffffffffff|tank/f|backup/f|1d|10G|invalid|local'
SEND_JOBS+=';123456789abc|tank/g|backup|1d|1G;123456789abd|tank/h|tank/h/sub|6h|1G|0|ssh'
SEND_JOBS+=';123456789abe|tank/i|backup/i|6h|64M|0|spiped'
parse_send_jobs_config
[[ ${#SCHEDULE_JOB_IDS[@]} == 4 ]]
[[ ${SCHEDULE_SOURCE_ROOT[aaaaaaaaaaaa]} == tank/a && ${SCHEDULE_THRESHOLD_BYTES[aaaaaaaaaaaa]} == 10737418240 ]]
[[ ${SCHEDULE_TRANSPORT[aaaaaaaaaaaa]} == local && ${SCHEDULE_INCLUDE_CHILDREN[aaaaaaaaaaaa]} == 0 ]]
[[ ${SCHEDULE_DEST_ROOT[bbbbbbbbbbbb]} == backup/b && ${SCHEDULE_THRESHOLD_BYTES[bbbbbbbbbbbb]} == 8589934592 ]]
[[ ${SCHEDULE_TRANSPORT[bbbbbbbbbbbb]} == ssh && ${SCHEDULE_INCLUDE_CHILDREN[bbbbbbbbbbbb]} == 1 ]]
[[ ${SCHEDULE_THRESHOLD_BYTES[cccccccccccc]} == 0 && ${SCHEDULE_TRANSPORT[123456789abe]} == spiped ]]
[[ ${SCHEDULE_PREFIX[aaaaaaaaaaaa]} == snapsync-send-aaaaaaaaaaaa- ]]
php() { printf '111111111111\ttank/fake\tbackup/fake\t1\t0\tlocal\n'; return 1; }
if parse_send_jobs_config; then echo 'Failed reader accepted.' >&2; exit 1; fi
unset -f php
[[ ${#SCHEDULE_JOB_IDS[@]} == 0 && ${#SCHEDULE_THRESHOLD_BYTES[@]} == 0 ]]
SEND_JOBS='aaaaaaaaaaaa|tank/a|backup/a|1d|16777216T'
parse_send_jobs_config
[[ ${#SCHEDULE_JOB_IDS[@]} == 0 ]]
echo 'PASS: legacy job decoding preserves valid siblings and decimal bytes, rejects overflow and discards partial output'
SEND_KEEP_ALL_FOR_DAYS=010
SEND_KEEP_DAILY_UNTIL_DAYS=030
SEND_KEEP_WEEKLY_UNTIL_DAYS=0183
validate_send_retention
[[ $(send_retention_keep_all_seconds) == 864000 && $(send_retention_keep_daily_until_seconds) == 2592000 ]]
[[ $(send_retention_keep_weekly_until_seconds) == 15811200 ]]
for SEND_KEEP_ALL_FOR_DAYS in 08x 18446744073709551617 0 030 31; do
  if validate_send_retention; then echo 'Invalid retention accepted.' >&2; exit 1; fi
done
SEND_PREP_EXTRA_WORKERS=000
zfsas_decimal_setting SEND_PREP_EXTRA_WORKERS 0 64
[[ $SEND_PREP_EXTRA_WORKERS == 0 ]]
echo 'PASS: canonical decimal retention and worker limits, range and order guards'
