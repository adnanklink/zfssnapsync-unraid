<?php
require_once __DIR__ . '/response-helpers.php';
require_once __DIR__ . '/migrate-datasets-helpers.php';

$selectedDataset = zfsas_migrate_trim($_GET['dataset'] ?? '');
if (($_GET['mode'] ?? '') === 'runtime') {
    zfsas_emit_marked_json(['ok' => true, 'selectedDataset' => $selectedDataset,
        'status' => zfsas_migrate_current_status(), 'logTail' => zfsas_migrate_status_log_tail(40)]);
    exit;
}
$datasetError = null;
$previewError = null;

$datasets = zfsas_migrate_list_datasets($datasetError);
$status = zfsas_migrate_current_status();
$statusIsLive = (bool) (($status['isActive'] ?? false) || ($status['isStale'] ?? false));
$preview = null;
$docker = null;
require_once __DIR__.'/migration-plan.php';
if ($selectedDataset !== '' && (!$statusIsLive || zfsas_migrate_trim($status['DATASET'] ?? '') !== $selectedDataset)) {
    $preview = zfsas_migrate_preview_dataset($selectedDataset, $previewError);
    if (!$previewError && $preview['eligibleBytes'] === null) {
        $previewError = 'Could not measure all eligible folders. Check access, then preview again.';
    }
    if (!$previewError && !$datasetError && $preview['eligibleCount'] > 0) {
        try {
            $plan = zfsas_migration_plan($preview);
            $preview['review'] = $plan['digest'];
            $docker = ['daemonRunning'=>true,'runningContainers'=>$plan['containers'],'error'=>null];
        } catch (Throwable $e) { $previewError = $e->getMessage(); }
    }
}

zfsas_emit_marked_json([
    'ok' => true,
    'selectedDataset' => $selectedDataset,
    'datasetError' => $datasetError,
    'previewError' => $previewError,
    'datasets' => $datasets,
    'preview' => $preview,
    'status' => $status,
    'docker' => $docker,
    'logTail' => zfsas_migrate_status_log_tail(40),
]);
