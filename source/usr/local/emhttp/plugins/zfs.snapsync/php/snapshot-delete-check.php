<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/snapshot-manager-helpers.php';
[$script, $jobId, $snapshot, $guid] = $argv + ['', '', '', ''];
if (!preg_match('/^sm-([a-f0-9]{32})-/', $jobId, $match)) { exit(1); }
$taskId = getenv('ZFSAS_TASK_ID');
$path = getenv('ZFSAS_DELETE_APPROVAL');
$expectedPath = '/tmp/zfs-snapsync-coordinator/attempt-inputs/' . hash('sha256', (string) $taskId) . '.job.approval.json';
if (!$taskId || !$path || $path !== $expectedPath || is_link($path)) { echo 'Missing captured deletion approval'; exit(1); }
$approval = zfsas_sm_read_json_file($path);
if (!$approval || ($approval['version'] ?? null) !== 1 || ($approval['taskId'] ?? '') !== $taskId
    || ($approval['jobId'] ?? '') !== $jobId || ($approval['batch']['token'] ?? '') !== $match[1]
    || ($approval['batch']['action'] ?? '') !== 'delete') { echo 'Captured deletion approval does not match the grant'; exit(1); }
$batch = $approval['batch']; $batch['items'] = [$approval['item']];
try { $pair=zfsas_config_read_pair(zfsas_sm_plugin_config_dir()); }
catch (RuntimeException|JsonException $error) { echo 'Cannot verify cleanup settings'; exit(1); }
if (!$batch || empty($batch['approvedAt']) || $batch['configRevision'] !== $pair['revision']) { echo 'Batch approval or configuration changed'; exit(1); }
$found = false;
foreach ($batch['items'] as $item) { if ($item['snapshot'] === $snapshot && $item['guid'] === $guid && !empty($item['candidate'])) { $found = true; break; } }
if (!$found) { echo 'Snapshot was not approved'; exit(1); }
$rows = zfsas_sm_dataset_snapshots($batch['dataset'], $error, true, $pair);
if ($error) { echo $error; exit(1); }
if ($pair['revision'] !== zfsas_config_revision(zfsas_sm_plugin_config_dir())) { echo 'Configuration changed during inventory'; exit(1); }
foreach ($rows as &$row) {
    zfsas_sm_ignore_owned_pending($row, $batch);
    // Only the exact captured mutation may ignore its other registered owners.
    // Holds, clones, transfers, foreign pending work and policy checks still apply.
    if ($row['snapshot']===$snapshot && (string)$row['guid']===$guid && isset($approval['sharedPending'])) {
        if (in_array($row['pendingDeleteJobId'] ?? '',$approval['sharedPending']['jobs'],true)) { $row['pendingDelete']=false; }
        if (empty($row['pendingDelete']) && !array_diff($row['pendingBatchTokens'] ?? [],$approval['sharedPending']['tokens'])) { $row['pendingAction']=''; }
    }
} unset($row);
$eligible = false;
foreach ($rows as $row) {
    if ($row['snapshot'] !== $snapshot || (string) $row['guid'] !== $guid) { continue; }
    $row['activeTransfer'] = zfsas_sm_dataset_has_transfer($batch['dataset']);
    $reason = zfsas_sm_exclusion('delete', $row);
    if ($reason !== '') { echo $reason; exit(1); }
    $eligible = true; break;
}
if (!$eligible) { echo 'Snapshot metadata changed before deletion'; exit(1); }
if (!isset($batch['cleanupMode'])) { exit(0); }
try { $plan = zfsas_sm_cleanup_plan($rows, $batch['cleanupMode'], $pair['auto'], time(), $batch['managedOnly']); }
catch (InvalidArgumentException $error) { echo $error->getMessage(); exit(1); }
foreach ($plan as $item) { if ($item['snapshot'] === $snapshot && $item['guid'] === $guid && $item['candidate']) { exit(0); } }
echo 'Cleanup eligibility changed before deletion'; exit(1);
