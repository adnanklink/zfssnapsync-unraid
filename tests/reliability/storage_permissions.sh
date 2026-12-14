#!/bin/bash
set -euo pipefail
[[ -f /.dockerenv ]] || exit 77
plugin=/usr/local/emhttp/plugins/zfs.snapsync
ops=/tmp/zfs-snapsync-ops
dir=/boot/config/plugins/zfs.snapsync
locks=/var/run/zfs-snapsync-migrator
mkdir -p "$ops/dataset-locks" "$dir/send-control/paused" "$dir/dataset_migrator" "$locks"
: > "$locks/migrator.lock"
before_migrator=$(stat -c %i "$locks/migrator.lock")
printf old-pause > "$dir/send-control/paused/auto"
printf legacy > "$dir/dataset_migrator/recovery.env"
chown -R nobody:users "$dir" "$locks"
: > "$ops/auto-cleanup.lock"
: > "$ops/dataset-locks/old.lock"
printf 'unreviewed' > "$ops/delete-queue.inbox"
chown -R nobody:users "$ops"
before=$(stat -c %i "$ops/auto-cleanup.lock")
before_nested=$(stat -c %i "$ops/dataset-locks/old.lock")
"$plugin/scripts/repair-permissions.sh"
[[ "$(stat -c %i "$locks/migrator.lock")" == "$before_migrator" && -O "$locks/migrator.lock" ]]
[[ ! -O "$dir/dataset_migrator/recovery.env" && ! -O "$dir/dataset_migrator" ]]
[[ -O "$dir/send-control/paused/auto" && "$(cat "$dir/send-control/paused/auto")" == old-pause ]]
php -r '
    require $argv[1]."/php/send-queue-helpers.php";
    if (!zfsas_ops_resume_schedule("auto",$error)) throw new RuntimeException($error);
    if (!zfsas_ops_persist_control(zfsas_ops_control_path("paused","auto"),"new-pause")) exit(1);
' "$plugin"
[[ "$(cat "$dir/send-control/paused/auto")" == new-pause ]]
[[ "$(stat -c %i "$ops/auto-cleanup.lock")" == "$before" && "$(stat -c %i "$ops/dataset-locks/old.lock")" == "$before_nested" ]]
[[ ! -e "$ops/delete-queue.inbox" ]]
grep -q unreviewed /tmp/snapsync-review.*/legacy/delete-queue.inbox
source "$plugin/scripts/ops-queue-lib.sh"
ensure_runtime_layout
php -r 'require $argv[1]."/php/source-retention-policy.php"; zfsas_source_review_write(str_repeat("a",48),["authority"=>true]);' "$plugin"
php "$plugin/php/coordinator-daemon.php" >/tmp/daemon-output 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; cat /tmp/daemon-output' EXIT
sock=/var/run/zfs-snapsync-coordinator/control.sock
for _ in {1..100}; do [[ ! -S "$sock" ]] || break; sleep .05; done
[[ -S "$sock" && "$(stat -c %u:%a "$sock")" == 0:600 ]]
php "$plugin/php/coordinator-client.php" status >/dev/null
review=$(find /tmp/zfs-snapsync-source-reviews -name '*.json' -print -quit)
[[ -f "$review" ]]
setpriv --reuid=nobody --regid=users --clear-groups python3 - "$sock" "$review" "$ops" "$dir" <<'PYTEST'
import socket,sys,pathlib
sock,review,ops,cfg=sys.argv[1:]
s=socket.socket(socket.AF_UNIX)
try: s.connect(sock)
except PermissionError: pass
else: raise AssertionError('Unprivileged socket access')
for path in [review, ops+'/auto-cleanup.lock',ops+'/delete-queue.inbox',cfg+'/maintenance',cfg+'/.settings-transaction.json',cfg+'/send-control/paused/auto','/tmp/zfs-snapsync-coordinator/journal.ndjson']:
    try: open(path,'ab').close()
    except PermissionError: pass
    else: raise AssertionError('Unprivileged publication at '+path)
PYTEST
mkdir /tmp/untrusted-parent /tmp/protected-parent
chown nobody /tmp/untrusted-parent
ln -s /tmp/protected-parent /tmp/alias-parent
for parent in /tmp/untrusted-parent /tmp/alias-parent; do
  if zfsas_private_dir "$parent/child"; then exit 1; fi
  php -r 'require $argv[1]."/php/private-storage.php"; try { zfsas_private_directory($argv[2]); exit(1); } catch(RuntimeException $e) {}' "$plugin" "$parent/child"
  [[ ! -e "$parent/child" ]]
done
[[ "$(stat -c %a /tmp)" == 1777 ]]
echo 'PASS: real UID and socket refusal, review, settings and queue integrity, parent validation and retained legacy lock inodes'
