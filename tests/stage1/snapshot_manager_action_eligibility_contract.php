<?php
$root = dirname(__DIR__, 2);
require_once $root . '/source/usr/local/emhttp/plugins/zfs.snapsync/php/snapshot-manager-helpers.php';

function fail_contract($message)
{
    fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
    exit(1);
}

$rows = [
    [
        'snapshot' => 'tank/appdata@already-held',
        'snapshotName' => 'already-held',
        'createdEpoch' => 100,
        'held' => true, 'pluginHeld' => true, 'metadataComplete' => true,
        'pendingDelete' => false,
    ],
    [
        'snapshot' => 'tank/appdata@unheld',
        'snapshotName' => 'unheld',
        'createdEpoch' => 200,
        'held' => false, 'pluginHeld' => false, 'metadataComplete' => true,
        'pendingDelete' => false,
    ],
    [
        'snapshot' => 'tank/appdata@delete-queued',
        'snapshotName' => 'delete-queued',
        'createdEpoch' => 300,
        'held' => false, 'pluginHeld' => false, 'metadataComplete' => true,
        'pendingDelete' => true,
    ],
];

foreach ($rows as $index => &$row) {
    $row['guid'] = (string) ($index + 1);
    $row['identity'] = $row['snapshot'] . '#' . $row['guid'];
}
unset($row);
foreach (['hold'=>'tank/appdata@unheld', 'release'=>'tank/appdata@already-held'] as $action => $eligible) {
    $batch = zfsas_sm_new_batch('tank/appdata', $action, 'fixture');
    foreach ($rows as $row) {
        $batch['items'][] = array_intersect_key($row, array_flip(['snapshot','guid','identity']));
    }
    zfsas_sm_batch_review($batch, $rows);
    $payload = zfsas_sm_batch_payload($batch);
    $candidates = array_filter($payload['items'], fn($item) => $item['candidate']);
    if ($payload['state'] !== 'review' || $payload['selected'] !== 3 || $payload['eligible'] !== 1
        || $payload['counts']['skipped'] !== 2 || $payload['counts']['queued'] !== 1
        || array_column($candidates, 'snapshot') !== [$eligible]) {
        fail_contract("Incorrect $action eligibility or skipped counts");
    }
    if ($payload['items'][2]['reason'] !== 'Action already pending') {
        fail_contract("Missing pending deletion explanation for $action");
    }
}
foreach (['delete','unknown'] as $action) {
    $item = $rows[0];
    try {
        zfsas_sm_execute_item_action(['action'=>$action,'dataset'=>'tank/appdata'], $item, []);
        fail_contract("Non-deletion worker accepted $action");
    } catch (InvalidArgumentException $expected) {}
}

$actionPhp = file_get_contents($root . '/source/usr/local/emhttp/plugins/zfs.snapsync/php/snapshot-manager-action.php');
if (strpos($actionPhp, 'zfsas_sm_batch_review($batch, $rows)') === false) {
    fail_contract('snapshot-manager-action.php must apply server-side eligibility before queueing operations');
}

echo "PASS: Snapshot Manager server-side action eligibility contract\n";
