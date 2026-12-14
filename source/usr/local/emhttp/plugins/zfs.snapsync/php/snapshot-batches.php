<?php
require_once __DIR__ . '/snapshot-cleanup.php';

function zfsas_sm_batches_dir() { return '/tmp/zfs-snapsync-coordinator/snapshot-batches'; }
function zfsas_sm_batch_path($token)
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) { throw new RuntimeException('Invalid batch token.'); }
    return zfsas_sm_batches_dir() . '/' . $token . '.json';
}
function zfsas_sm_batch_store(array $batch)
{
    if (!zfsas_sm_write_json_file(zfsas_sm_batch_path($batch['token']), $batch)) { throw new RuntimeException('Unable to publish batch manifest.'); }
}
function zfsas_sm_batch_lock($token)
{
    zfsas_sm_ensure_dir(zfsas_sm_batches_dir());
    $lock = fopen(zfsas_sm_batch_path($token) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Unable to lock batch.'); }
    @chmod(zfsas_sm_batch_path($token) . '.lock', 0600);
    return $lock;
}
function zfsas_sm_new_batch($dataset, $action, ?string $revision = null)
{
    if (!zfsas_sm_is_valid_dataset_name($dataset) || !in_array($action, ['delete', 'hold', 'release', 'rollback', 'take_snapshot'], true)) { throw new RuntimeException('Invalid dataset or action.'); }
    return ['token' => bin2hex(random_bytes(16)), 'dataset' => $dataset, 'action' => $action,
        'state' => 'draft', 'created' => time(), 'expires' => time() + 300, 'items' => [],
        'configRevision' => $revision ?? zfsas_config_read_pair(zfsas_sm_plugin_config_dir())['revision']];
}
function zfsas_sm_pending_snapshot_actions($dataset)
{
    $pending = [];
    foreach (glob(zfsas_sm_batches_dir() . '/*.json') ?: [] as $path) {
        $batch = zfsas_sm_read_json_file($path);
        if (!$batch || $batch['dataset'] !== $dataset || !in_array($batch['state'], ['queued', 'running', 'canceling'], true)) { continue; }
        zfsas_sm_batch_reconcile($batch);
        foreach ($batch['items'] as $item) {
            if (in_array($item['state'], ['queued', 'running', 'deleting'], true)) { $pending[$item['snapshot']]['action'] = $batch['action']; $pending[$item['snapshot']]['tokens'][] = $batch['token']; }
        }
    }
    return $pending;
}
// Creation authorizes an absent name. Other actions authorize an existing GUID.
function zfsas_sm_creation_error(string $dataset, array $item, array $rows): string
{
    $snapshot = $item['snapshot'] ?? '';
    if (!is_string($snapshot) || !str_starts_with($snapshot, $dataset . '@')
        || !zfsas_sm_is_valid_snapshot_name(substr($snapshot, strlen($dataset) + 1))
        || ($item['guid'] ?? null) !== '' || ($item['identity'] ?? null) !== $snapshot . '#') {
        return 'Choose a valid snapshot name for this dataset.';
    }
    foreach ($rows as $row) {
        if ($row['snapshot'] === $snapshot) { return 'Snapshot already exists. Choose a new name.'; }
    }
    return '';
}

function zfsas_sm_batch_review(array &$batch, array $rows)
{
    if ($batch['action'] === 'take_snapshot') {
        if (count($batch['items']) !== 1) { throw new RuntimeException('Choose one snapshot name to create.'); }
        $error = zfsas_sm_creation_error($batch['dataset'], $batch['items'][0], $rows);
        if ($error !== '') { throw new RuntimeException($error); }
        $batch['items'][0] = array_replace($batch['items'][0], [
            'state' => 'queued', 'candidate' => true, 'reason' => 'Create this snapshot',
        ]);
        $batch['state'] = 'review';
        return;
    }
    $map = array_column($rows, null, 'identity');
    foreach ($batch['items'] as &$item) {
        $row = $map[$item['identity']] ?? null;
        $reason = $row ? zfsas_sm_exclusion($batch['action'], $row) : 'Snapshot missing or GUID changed';
        $item['candidate'] = $reason === '';
        $item['state'] = $reason === '' ? 'queued' : 'skipped';
        $item['reason'] = $reason === '' ? 'Selected snapshot' : $reason;
    }
    unset($item);
    $batch['state'] = 'review';
}
function zfsas_sm_batch_reconcile(array &$batch)
{
    // Journal projections already contain committed outcomes. Compatibility
    // result files are only recovery evidence for old manifest-owned batches.
    if (($batch['executionAuthority'] ?? '') === 'coordinator-items-v1') { return; }
    foreach ($batch['items'] as &$item) {
        if ($item['state'] !== 'deleting' || empty($item['deleteJobId'])) { continue; }
        $file = zfsas_ops_status_dir() . '/delete-results/' . $item['deleteJobId'] . '.result';
        $result = @file_get_contents($file);
        if ($result === false) { continue; }
        $parts = explode("\t", trim($result), 2);
        if (in_array($parts[0], ['completed', 'skipped', 'failed'], true)) {
            $item['state'] = $parts[0]; $item['error'] = $parts[0] === 'completed' ? '' : ($parts[1] ?? 'Delete failed');
        }
    }
    unset($item);
    if (in_array($batch['state'], ['queued', 'running'], true)) {
        $active = array_filter($batch['items'], function ($item) { return in_array($item['state'], ['queued', 'running', 'deleting'], true); });
        if (!$active) { $batch['state'] = 'complete'; }
    }
}
function zfsas_sm_batch_payload(array $batch, $page = 1)
{
    $counts = ['queued' => 0, 'completed' => 0, 'skipped' => 0, 'failed' => 0];
    $eligible = 0; $recoveryRequired = false;
    foreach ($batch['items'] as $item) {
        if (!empty($item['candidate'])) { $eligible++; }
        $recoveryRequired = $recoveryRequired || !empty($item['recoveryRequired']);
        $key = in_array($item['state'], ['running', 'deleting'], true) ? 'queued' : $item['state'];
        if (isset($counts[$key])) { $counts[$key]++; }
    }
    $pages = max(1, (int) ceil(count($batch['items']) / 100));
    $page = max(1, min($pages, (int) $page));
    return ['ok' => true, 'token' => $batch['token'], 'dataset' => $batch['dataset'], 'action' => $batch['action'],
        'runId' => $batch['runId'] ?? null, 'commandId' => 'batch-' . $batch['token'],
        'state' => $batch['state'], 'selected' => count($batch['items']), 'eligible' => $eligible,
        'counts' => $counts, 'recoveryRequired' => $recoveryRequired, 'expires' => $batch['expires'], 'page' => $page, 'pages' => $pages,
        'items' => array_slice(array_values($batch['items']), ($page - 1) * 100, 100)];
}
function zfsas_sm_start_batch_worker($dataset, $token)
{
    require_once __DIR__ . '/coordinator-client.php';
    zfsas_coordinator_ensure();
    $response = zfsas_coordinator_request(['action' => 'batch', 'token' => $token, 'dataset' => $dataset]);
    if (!$response['ok']) { throw new RuntimeException($response['error']); }
    return $response['result'];
}
function zfsas_sm_dataset_gates($dataset) { return zfsas_ops_dataset_gates($dataset); }
// The coordinator commits item_start before this call and item_result after it.
// Deletion has a separate executor and authorization protocol.
function zfsas_sm_execute_item_action(array $batch, array &$item, array $map)
{
    $dataset = $batch['dataset']; $action = $batch['action'];
    if (!in_array($action, ['take_snapshot', 'hold', 'release', 'rollback'], true)) {
        throw new InvalidArgumentException('Unsupported snapshot worker action.');
    }
    if ($action === 'take_snapshot') {
        $error = zfsas_sm_creation_error($dataset, $item, $map);
        if ($error !== '') { $item['state'] = 'skipped'; $item['error'] = $error; return; }
        $command = 'zfs snapshot ' . escapeshellarg($item['snapshot']);
    } else {
        $row = $map[$item['identity']] ?? null;
        if (!$row || $row['snapshot'] !== $item['snapshot'] || $row['guid'] !== $item['guid']) {
            $item['state'] = 'skipped'; $item['error'] = 'Snapshot missing or GUID changed'; return;
        }
        // A failed hold query is not evidence that a release already succeeded.
        $live = zfsas_sm_read_snapshot_metadata($dataset, $item['snapshot'], $error);
        if ($error || count($live) !== 1 || !$live[0]['metadataComplete']) {
            $item['state'] = 'failed';
            $item['error'] = $error ?: 'Cannot verify snapshot metadata and holds. Refresh and review before retrying.';
            return;
        }
        if ($live[0]['identity'] !== $item['identity']) {
            $item['state'] = 'skipped'; $item['error'] = 'Snapshot name or GUID changed'; return;
        }
        $row = array_replace($row, $live[0]);
        zfsas_sm_ignore_owned_pending($row, $batch);
        $row['activeTransfer'] = zfsas_sm_dataset_has_transfer($dataset);
        if (($action === 'hold' && $row['pluginHeld']) || ($action === 'release' && !$row['pluginHeld'])) {
            $item['state'] = 'completed'; $item['error'] = ''; return;
        }
        $reason = zfsas_sm_exclusion($action, $row);
        if ($reason !== '') { $item['state'] = 'skipped'; $item['error'] = $reason; return; }
        if ($action === 'rollback') {
            foreach ($map as $other) {
                if ($other['createdEpoch'] > $row['createdEpoch']) { $item['state'] = 'skipped'; $item['error'] = 'Newer snapshots exist; rollback would remove unselected snapshots'; return; }
            }
            $command = 'zfs rollback ' . escapeshellarg($item['snapshot']);
        } else {
            $command = 'zfs ' . ($action === 'hold' ? 'hold' : 'release') . ' ' . escapeshellarg(ZFSAS_PLUGIN_HOLD) . ' ' . escapeshellarg($item['snapshot']);
        }
    }
    $output = []; $exit = 0;
    exec($command . ' 2>&1', $output, $exit);
    $item['state'] = $exit === 0 ? 'completed' : 'failed';
    $item['error'] = $exit === 0 ? '' : substr(implode(' ', $output), 0, 2000);
    zfsas_sm_invalidate_inventory($dataset);
}

function zfsas_sm_ignore_owned_pending(array &$row, array $batch)
{
    $id = 'sm-' . $batch['token'] . '-' . substr(hash('sha256', $row['identity']), 0, 16);
    if (($row['pendingDeleteJobId'] ?? '') === $id) { $row['pendingDelete'] = false; }
    if (empty($row['pendingDelete']) && !array_diff($row['pendingBatchTokens'] ?? [], [$batch['token']])) { $row['pendingAction'] = ''; }
}
