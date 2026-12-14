#!/bin/bash
# The manifest holds install.lock until removepkg and barrier cleanup finish.
set -euo pipefail
plugin=/usr/local/emhttp/plugins/zfs.snapsync
php "$plugin/php/coordinator-lifecycle.php" remove
"$plugin/scripts/sync-cron.sh" remove
