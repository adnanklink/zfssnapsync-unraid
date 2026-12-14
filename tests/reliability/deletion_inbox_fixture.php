<?php
// Exercise the remaining inbox producer with the same lock and paths as a legacy worker.
function submitLegacyDeletion(string $line): void
{
    if (!is_file('/.dockerenv')) { throw new RuntimeException('Requires disposable container.'); }
    $producer = '/usr/local/emhttp/plugins/zfs.snapsync/scripts/ops-queue-lib.sh';
    $process = proc_open(['bash', '-ec', 'source "$1"; delete_queue_append_inbox_line "$2"', 'producer', $producer, $line],
        [0=>['file','/dev/null','r']], $pipes);
    if (proc_close($process) !== 0) { throw new RuntimeException('Failed to append the legacy deletion command'); }
}
