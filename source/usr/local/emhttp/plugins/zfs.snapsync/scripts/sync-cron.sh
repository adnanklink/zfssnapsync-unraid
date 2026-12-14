#!/bin/bash
# shellcheck source=/dev/null
source /usr/local/emhttp/plugins/zfs.snapsync/scripts/private-storage-lib.sh
set -euo pipefail

PLUGIN_NAME="zfs.snapsync"
CONFIG_DIR="/boot/config/plugins/${PLUGIN_NAME}"
CRON_FILE="/etc/cron.d/zfs_snapsync"
RUN_CMD="/usr/local/sbin/zfs_snapsync_coordinator watchdog"
QUEUE_KICKER_CMD="/usr/local/sbin/zfs_snapsync_queue_kicker"

if [[ "${ZFSAS_CONFIG_LOCK_HELD:-0}" != 1 ]]; then
  zfsas_private_dir /tmp/zfs-snapsync-config-locks
  config_lock_key="$(printf %s "$CONFIG_DIR" | sha256sum | cut -d ' ' -f1)"
  zfsas_safe_runtime_file "/tmp/zfs-snapsync-config-locks/$config_lock_key.lock"
  exec 8>>"/tmp/zfs-snapsync-config-locks/$config_lock_key.lock"
  chmod 0600 "/tmp/zfs-snapsync-config-locks/$config_lock_key.lock"
  flock 8
fi

case "${1:-apply}" in
  apply|install)
    if [[ "${1:-apply}" == install ]]; then
      # post-install runs under the exclusive manifest lock.
      [[ ! -L "$CONFIG_DIR/maintenance" && -f "$CONFIG_DIR/maintenance" ]] &&
        printf installation | cmp -s - "$CONFIG_DIR/maintenance" || {
          echo 'Missing installation barrier for cron activation.' >&2
          exit 1
        }
    else
      zfsas_require_stable_install
    fi
    # BusyBox cron uses five fields and no user column. The coordinator owns
    # all calendar calculations. Legacy queues only drain recorded work.
    tmp="$(mktemp "$CRON_FILE.tmp.XXXXXX")"
    trap 'rm -f "$tmp"' EXIT
    {
      echo "# Managed by $PLUGIN_NAME"
      echo "* * * * * $RUN_CMD >> /var/log/zfs_snapsync_coordinator.log 2>&1"
      echo "* * * * * $QUEUE_KICKER_CMD >> /var/log/zfs_snapsync_send.log 2>&1"
    } > "$tmp"
    chmod 0644 "$tmp"
    mv "$tmp" "$CRON_FILE"
    trap - EXIT
    ;;
  remove) rm -f "$CRON_FILE" ;;
  *) echo 'Unknown cron action.' >&2; exit 2 ;;
esac

# Keep the caller's locks until refresh returns. A service process forked by
# either command must not inherit them for the lifetime of the cron daemon.
detach=/usr/local/emhttp/plugins/zfs.snapsync/scripts/detach-worker.sh
refreshed=0
if command -v update_cron >/dev/null 2>&1; then
  "$detach" update_cron
  refreshed=1
fi
if [[ -x /etc/rc.d/rc.crond ]]; then
  "$detach" /etc/rc.d/rc.crond restart
  refreshed=1
fi
if (( ! refreshed )); then
  echo 'No cron refresh command available. Check update_cron and rc.crond.' >&2
  exit 1
fi
echo 'Cron runtime refreshed.'
