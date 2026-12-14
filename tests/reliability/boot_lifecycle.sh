#!/bin/bash
# Isolated installed paths only. No real Docker or ZFS work is needed.
set -euo pipefail
[[ -f /.dockerenv ]] || exit 77
source "$(dirname "$0")/assertions.sh"
plugin=/usr/local/emhttp/plugins/zfs.snapsync
config=/boot/config/plugins/zfs.snapsync
checkpoint="$config/dataset_migrator/recovery.env"
worker=/usr/local/sbin/zfs_snapsync_migrate_datasets
runtime=/var/run/zfs-snapsync-coordinator
lock="$runtime/install.lock"
cron=/etc/cron.d/zfs_snapsync
event="$plugin/event/disks_mounted"
mkdir -p /tmp/boot-bin /etc/cron.d /etc/rc.d "$runtime" "$(dirname "$checkpoint")"
export PATH="/tmp/boot-bin:$PATH"
for name in docker zfs; do
  printf '#!/bin/bash\ntouch /tmp/unexpected-call\nexit 91\n' > "/tmp/boot-bin/$name"
done
cat > /tmp/boot-bin/update_cron <<'SH'
#!/bin/bash
echo refresh >> /tmp/cron-events
if [[ -f /tmp/cron-failure ]]; then exit 23; fi
SH
cat > /etc/rc.d/rc.crond <<'SH'
#!/bin/bash
[[ "$1" == restart ]] || exit 33
/bin/sleep 60 </dev/null >/dev/null 2>&1 &
echo "$!" >> /tmp/cron-children
SH
chmod +x /tmp/boot-bin/* /etc/rc.d/rc.crond
cleanup() {
  local pid
  if [[ -f /tmp/cron-children ]]; then
    while read -r pid; do kill "$pid" 2>/dev/null || true; done < /tmp/cron-children
  fi
}
trap cleanup EXIT

# Model a cron service that forks and retains every inherited descriptor.
# Check an ordinary boot and an explicit install under the manifest lock.
"$event"
[[ -s "$cron" && "$(cat /tmp/cron-events)" == refresh ]]
key="$(printf %s "$config" | sha256sum | cut -d ' ' -f1)"
for mode in boot installation; do
  if [[ "$mode" == installation ]]; then
    printf installation > "$config/maintenance"
    (
      exec 9>>"$lock"
      flock -n 9
      "$plugin/scripts/sync-cron.sh" install
    )
    rm "$config/maintenance"
  fi
  kill -0 "$(tail -1 /tmp/cron-children)"
  flock -n "$lock" true
  flock -n "/tmp/zfs-snapsync-config-locks/$key.lock" true
done
[[ "$(wc -l </tmp/cron-children)" == 2 ]]
rm "$cron" /tmp/cron-events

cat > "$checkpoint" <<'JSON'
{"version":3,"dataset":"tank/data","datasetGuid":"11","mount":"/mnt/tank/data","phase":"containers","index":"-1","source":"","temporary":"","inode":"","target":"","targetGuid":"","started":"123","batch":"","containers":[]}
JSON
before="$(sha256sum "$checkpoint")"
for barrier in removal installation unknown lock; do
  if [[ "$barrier" == lock ]]; then
    exec 9>>"$lock"
    flock -n 9
  else
    printf '%s' "$barrier" > "$config/maintenance"
  fi
  expect_rejection "$event" 2>/tmp/event-output
  expect_rejection "$plugin/scripts/sync-cron.sh" 2>/tmp/apply-output
  expect_rejection "$worker" --recover-pending 2>/tmp/recovery-output
  expect_rejection "$worker" --dataset tank/data 2>/tmp/start-output
  for out in event apply recovery start; do
    grep -q 'SnapSync maintenance is active' "/tmp/$out-output"
  done
  [[ ! -e "$cron" && ! -e /tmp/cron-events && ! -e /tmp/zfs-snapsync-migrator/status.env ]]
  if [[ "$barrier" == lock ]]; then
    exec 9>&-
  else
    [[ "$(cat "$config/maintenance")" == "$barrier" ]]
    rm "$config/maintenance"
  fi
done

# A failed scheduler still leaves the real recovery worker able to reach
# its boot delay. End that delay with a controlled failure before any I/O.
touch /tmp/cron-failure
cat > /tmp/boot-bin/sleep <<'SH'
#!/bin/bash
[[ "$1" == 900 ]] || exit 92
touch /tmp/recovery-waiting
for _ in {1..300}; do
  [[ ! -e /tmp/end-delay ]] || exit 93
  /bin/sleep .05
done
exit 94
SH
chmod +x /tmp/boot-bin/sleep
result=0
"$event" >/tmp/mount-output 2>&1 || result=$?
[[ "$result" == 23 ]]
grep -q 'schedule refresh failed during disk mount (exit 23)' /tmp/mount-output
for _ in {1..100}; do [[ ! -e /tmp/recovery-waiting ]] || break; /bin/sleep .05; done
[[ -f /tmp/recovery-waiting ]]
status=/tmp/zfs-snapsync-migrator/status.env
grep -Fxq 'CURRENT_STEP="boot_delay"' "$status"
expect_rejection flock -n "$lock" true
touch /tmp/end-delay
flock -w 5 "$lock" true
grep -Fxq 'STATE="failed"' "$status"
[[ "$(sha256sum "$checkpoint")" == "$before" && ! -e /tmp/unexpected-call ]]
echo 'PASS: boot and migration obey package barriers, preserve independent recovery, report cron failure and release inherited locks'
