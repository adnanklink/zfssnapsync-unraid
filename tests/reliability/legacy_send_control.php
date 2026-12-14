<?php
if (!is_file('/.dockerenv')) { throw new RuntimeException('Requires disposable container.'); }
require __DIR__ . '/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/send-queue-helpers.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
if (($argv[1] ?? '') === 'clear') {
    echo "ready\n";
    check(fgets(STDIN) === "go\n", 'Missing writer handshake');
    $cleared = zfsas_ops_clear_send_job('legacy-clear', $error);
    check(!$cleared && $error === 'Only failed send jobs can be cleared.', 'Clear used stale state');
    exit;
}
zfsas_ops_ensure_storage_dirs();
$root = zfsas_ops_jobs_dir();
$job = ['JOB_TYPE'=>'send', 'STATE'=>'queued', 'PARENT_RUN_ID'=>'', 'REVISION'=>'1'];
foreach (['legacy-clear', 'legacy-other'] as $id) {
    check(zfsas_ops_write_job_file_unlocked("$root/$id.job", $job + ['JOB_ID'=>$id]), 'Fixture write failed');
}
$path = "$root/legacy-clear.job";
$other = "$root/legacy-other.job";
$before = file_get_contents($other);
check(zfsas_ops_cancel_send_job('legacy-clear', $error), 'Cancel failed ' . $error);
$stopped = zfsas_ops_parse_job_file($path);
$fence = zfsas_ops_control_path('cancelled', 'legacy-clear');
check(is_file($fence) && $stopped['STATE'] === 'failed' && $stopped['PHASE'] === 'canceled'
    && $stopped['REVISION'] === '3', 'Missing cancellation fence or confirmation');
check(file_get_contents($other) === $before, 'An empty parent ID grouped unrelated runs');

$log = zfsas_ops_failed_send_log_path('legacy-clear');
file_put_contents($log, 'preserved failure');
$clear = proc_open([PHP_BINARY, __FILE__, 'clear'], [0=>['pipe','r'], 1=>['pipe','w']], $pipes);
check(fgets($pipes[1]) === "ready\n", 'Clear did not start');
$lock = zfsas_ops_state_lock();
try {
    fwrite($pipes[0], "go\n"); fclose($pipes[0]);
    // The child must open the same lock before reading the job. Inspect its
    // descriptors because kernel wait-channel names vary between CI hosts.
    $deadline = microtime(true) + 3;
    do {
        $status = proc_get_status($clear);
        check($status['running'], 'Clear ran while the send-state lock was held');
        $blocked = false;
        foreach (glob('/proc/' . $status['pid'] . '/fd/*') as $fd) {
            if (@readlink($fd) === zfsas_ops_root_dir() . '/send-state.lock') { $blocked = true; break; }
        }
        if (!$blocked) { usleep(10000); }
    } while (!$blocked && microtime(true) < $deadline);
    check($blocked && file_get_contents($log) === 'preserved failure', 'Clear bypassed shared writer lock');
    $changed = array_replace($stopped, ['STATE'=>'running', 'REVISION'=>'4']);
    check(zfsas_ops_write_job_file_unlocked($path, $changed), 'Replacement failed');
    check(!zfsas_ops_publish_cancellation_locked($stopped, true), 'Stale cancellation overwrote replacement');
} finally { flock($lock, LOCK_UN); fclose($lock); fclose($pipes[1]); }
check(proc_close($clear) === 0 && zfsas_ops_parse_job_file($path)['STATE'] === 'running'
    && is_file($log), 'Concurrent Clear removed newer state or log');
check(zfsas_ops_write_job_file_unlocked($path, $stopped), 'Failed to restore fixture');
check(zfsas_ops_clear_send_job('legacy-clear', $error) && !file_exists($path) && !file_exists($log)
    && is_file($fence), 'Clear did not remove just the failure and its log');
unlink($fence); unlink($other);
echo "PASS: independent legacy run IDs, cancellation fence and revision, serialized Clear and preserved newer work\n";
