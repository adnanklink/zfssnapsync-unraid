<?php

require_once __DIR__ . '/response-helpers.php';
require_once __DIR__ . '/send-queue-helpers.php';
require_once __DIR__ . '/snapshot-inventory.php';
require_once __DIR__ . '/snapshot-batches.php';

function zfsas_sm_trim($value)
{
    return trim((string) $value);
}

function zfsas_sm_is_valid_dataset_name($dataset)
{
    return zfsas_is_valid_dataset_name($dataset);
}

function zfsas_sm_is_valid_snapshot_name($snapshotName)
{
    return preg_match('/^[A-Za-z0-9._:+\-]+$/D', (string) $snapshotName) === 1;
}

function zfsas_sm_dataset_key($dataset)
{
    return substr(sha1(zfsas_sm_trim($dataset)), 0, 16);
}

function zfsas_sm_plugin_config_dir()
{
    return '/boot/config/plugins/zfs.snapsync';
}

function zfsas_sm_root_dir()
{
    return '/tmp/zfs-snapsync-snapshot-manager';
}

function zfsas_sm_queue_root_dir()
{
    return zfsas_sm_root_dir() . '/queues';
}

function zfsas_sm_status_root_dir()
{
    return zfsas_sm_root_dir() . '/status';
}

function zfsas_sm_runtime_dir()
{
    return '/var/run/zfs-snapsync-manager';
}

function zfsas_sm_dataset_queue_dir($dataset)
{
    return zfsas_sm_queue_root_dir() . '/' . zfsas_sm_dataset_key($dataset);
}

function zfsas_sm_dataset_status_file($dataset)
{
    return zfsas_sm_status_root_dir() . '/' . zfsas_sm_dataset_key($dataset) . '.json';
}

function zfsas_sm_dataset_runtime_lock_dir($dataset)
{
    return zfsas_sm_runtime_dir() . '/locks/' . zfsas_sm_dataset_key($dataset) . '.lockdir';
}

function zfsas_sm_ensure_dir($path)
{
    require_once __DIR__.'/private-storage.php';
    if ($path === zfsas_sm_batches_dir()) zfsas_private_directory(dirname($path));
    zfsas_private_directory($path);
    return true;
}

function zfsas_sm_read_json_file($path)
{
    if (!is_file($path)) {
        return null;
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function zfsas_sm_write_json_file($path, $payload)
{
    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        return false;
    }

    $dir = dirname($path);
    if (!zfsas_sm_ensure_dir($dir)) {
        return false;
    }

    $tmp = tempnam($dir, ".publish-");
    $written = $tmp === false ? false : @file_put_contents($tmp, $encoded . "\n");
    if ($written !== strlen($encoded) + 1 || !@rename($tmp, $path)) {
        if ($tmp) { @unlink($tmp); }
        return false;
    }

    return true;
}

function zfsas_sm_format_utc($epoch)
{
    $epoch = (int) $epoch;
    if ($epoch <= 0) {
        return '';
    }

    return gmdate('Y-m-d H:i:s', $epoch) . ' UTC';
}

function zfsas_sm_queue_operation_files($dataset)
{
    $queueDir = zfsas_sm_dataset_queue_dir($dataset);
    if (!is_dir($queueDir)) {
        return [];
    }

    $files = glob($queueDir . '/*.op');
    if (!is_array($files)) {
        return [];
    }

    sort($files, SORT_STRING);
    return $files;
}

function zfsas_sm_queue_pending_count($dataset)
{
    return count(zfsas_sm_queue_operation_files($dataset));
}

function zfsas_sm_dataset_busy($dataset)
{
    $status = zfsas_sm_read_json_file(zfsas_sm_dataset_status_file($dataset));
    if (is_array($status) && !empty($status['busy'])) {
        return true;
    }

    return is_dir(zfsas_sm_dataset_runtime_lock_dir($dataset));
}

function zfsas_sm_human_bytes($bytes)
{
    $bytes = (float) $bytes;
    $units = ['B', 'K', 'M', 'G', 'T', 'P'];
    $index = 0;

    while ($bytes >= 1024 && $index < count($units) - 1) {
        $bytes /= 1024;
        $index++;
    }

    if ($index === 0) {
        return (string) ((int) $bytes) . $units[$index];
    }

    return rtrim(rtrim(number_format($bytes, 1, '.', ''), '0'), '.') . $units[$index];
}

function zfsas_sm_exec_lines($command, &$exitCode = null)
{
    $output = [];
    $exit = 0;
    @exec($command . ' 2>/dev/null', $output, $exit);
    $exitCode = $exit;
    return $output;
}

function zfsas_sm_list_datasets(&$error = null)
{
    $error = null;
    $command = 'timeout -k 2 15 zfs list -H -o name -t filesystem,volume';
    $lines = zfsas_sm_exec_lines($command, $exitCode);
    if ($exitCode !== 0) {
        $error = in_array($exitCode, [124, 137], true) ? 'ZFS dataset discovery timed out. Check pool availability and retry.' : 'Unable to list ZFS datasets.';
        return [];
    }

    $datasets = [];
    foreach ($lines as $line) {
        $dataset = trim((string) $line);
        if ($dataset === '' || !zfsas_sm_is_valid_dataset_name($dataset)) {
            continue;
        }
        $datasets[] = $dataset;
    }

    natcasesort($datasets);
    return array_values($datasets);
}

function zfsas_sm_snapshot_summary_map()
{
    $summary = [];
    $command = 'zfs list -H -p -o name,creation -t snapshot';
    $lines = zfsas_sm_exec_lines($command, $exitCode);
    if ($exitCode !== 0) {
        return $summary;
    }

    foreach ($lines as $line) {
        $parts = preg_split('/\t+/', trim((string) $line));
        if (!is_array($parts) || count($parts) < 2) {
            continue;
        }
        $snapshot = (string) $parts[0];
        $createdEpoch = (int) $parts[1];
        if ($snapshot === '' || strpos($snapshot, '@') === false) {
            continue;
        }

        list($dataset) = explode('@', $snapshot, 2);
        if (!isset($summary[$dataset])) {
            $summary[$dataset] = [
                'count' => 0,
                'lastSnapshotEpoch' => 0,
            ];
        }
        $summary[$dataset]['count']++;
        if ($createdEpoch > $summary[$dataset]['lastSnapshotEpoch']) {
            $summary[$dataset]['lastSnapshotEpoch'] = $createdEpoch;
        }
    }

    return $summary;
}

function zfsas_sm_dataset_summary_rows(&$error = null)
{
    $datasets = zfsas_sm_list_datasets($error);
    $summary = zfsas_sm_snapshot_summary_map();
    $opsPending = zfsas_ops_queue_pending_counts_by_dataset();
    $sendActivity = zfsas_ops_dataset_send_activity_map();
    $rows = [];

    foreach ($datasets as $dataset) {
        $status = zfsas_sm_read_json_file(zfsas_sm_dataset_status_file($dataset));
        $localPending = zfsas_sm_queue_pending_count($dataset);
        $queuePending = (int) ($opsPending[$dataset] ?? 0);
        $pending = $localPending + $queuePending;
        $busy = zfsas_sm_dataset_busy($dataset) || !empty($sendActivity[$dataset]);
        $currentAction = is_array($status) ? (string) ($status['current_action_label'] ?? '') : '';
        $lastError = is_array($status) ? (string) ($status['last_error'] ?? '') : '';
        $lastMessage = is_array($status) ? (string) ($status['last_message'] ?? '') : '';
        $lastSnapshotEpoch = (int) ($summary[$dataset]['lastSnapshotEpoch'] ?? 0);
        $activeSend = !empty($sendActivity[$dataset]) ? $sendActivity[$dataset][0] : null;

        $rows[] = [
            'dataset' => $dataset,
            'pool' => strtok($dataset, '/'),
            'snapshotCount' => (int) ($summary[$dataset]['count'] ?? 0),
            'pendingCount' => $pending,
            'busy' => $busy,
            'currentAction' => $currentAction,
            'lastError' => $lastError,
            'lastMessage' => $lastMessage,
            'lastSnapshotEpoch' => $lastSnapshotEpoch,
            'lastSnapshotText' => zfsas_sm_format_utc($lastSnapshotEpoch),
            'sendActivity' => $activeSend,
        ];
    }

    return $rows;
}
