<?php
require_once __DIR__ . '/response-helpers.php';
require_once __DIR__ . '/coordinator-socket.php';
require_once __DIR__.'/coordinator-service.php';
require_once __DIR__ . '/send-queue-helpers.php';
require_once __DIR__ . '/migrate-datasets-helpers.php';
require_once __DIR__ . '/config-service.php';
require_once __DIR__ . '/send-schedule.php';
require_once __DIR__ . '/workspace-operation.php';
require_once __DIR__ . '/attention-state.php';

function zfsas_workspace_summary(bool $reviewFailures=false): array
{
    $result = ['ok' => true, 'generatedAt' => time(), 'timezone' => ZfsasSchedule::hostTimezone()->getName(),
        'sources' => [], 'operations' => [], 'schedules' => [], 'pausedSchedules' => [], 'limited' => true];
    $terminal = ['complete', 'completed', 'failed', 'canceled', 'skipped', 'recorded'];
    try {
        $before = $history = null;
        $scope = 'recent';
        do {
            $response = zfsas_coordinator_request(['action'=>'status','scope'=>$scope,'failureReview'=>$reviewFailures,'before'=>$before],
                '/var/run/zfs-snapsync-coordinator/control.sock', $reviewFailures ? 2 : .5);
            if (!$response['ok']) { throw new RuntimeException('Coordinator status unavailable.'); }
            $page = $response['result'];
            foreach ($page['scheduleErrors'] ?? [] as $id=>$message) {
                $result['sources']['schedule-'.$id]=['available'=>false,'message'=>"Schedule $id — $message"];
            }
            $result['service'] ??= zfsas_service_compatibility($page['service'] ?? null);
            $result['sources']['coordinator'] = $reviewFailures && !array_key_exists('nextFailurePage', $page)
                ? ['available'=>false,'message'=>'The running coordinator only provides recent failures.'] : ['available'=>true];
            foreach ($page['failureRows'] ?? [] as $row) { $result['operations'][] = $row; }
            foreach ($page['runs'] ?? [] as $run) {
                $operation = zfsas_workspace_operation($run);
                if ($operation !== null) { $result['operations'][] = $operation; }
            }
            if ($reviewFailures) {
                $before = $page['nextFailurePage'] ?? null;
            } else {
                // Preserve the first history cursor while draining active work.
                if ($scope !== 'active') $history = $page['nextHistoryPage'] ?? null;
                $before = $page['nextActivePage'] ?? null;
                $scope = 'active';
                if ($before === null && count($result['operations']) < 120) {
                    $scope = 'history';
                    $before = $history;
                }
            }
        } while ($before !== null);
    } catch (Throwable $error) { $result['sources']['coordinator'] = ['available' => false, 'message' => 'Coordinator unavailable. Its runtime status cannot currently be verified.']; }
    try {
        $jobs = zfsas_ops_send_queue_status_payload($reviewFailures ? PHP_INT_MAX : 120, true, $reviewFailures);
        $result['sources']['replication'] = ['available' => true];
        foreach ($jobs['jobs'] as $job) {
            $actions = [];
            foreach (['canCancel' => 'cancel', 'canClear' => 'clear_failed'] as $key => $action) { if (!empty($job[$key])) { $actions[] = $action; } }
            $result['operations'][] = ['id' => 'replication:' . $job['id'], 'nativeId' => $job['id'], 'type' => 'replication',
                'attentionVersion'=>$job['attentionVersion'] ?? '',
                'parentId' => $job['parentRunId'], 'scheduleId' => $job['scheduleId'],
                'title' => $job['typeLabel'], 'source' => $job['source'], 'destination' => $job['destination'],
                'state' => $job['stateLabel'] === 'Canceled' ? 'canceled' : $job['state'], 'stateLabel' => $job['stateLabel'], 'phase'=>$job['phase'],
                'message' => $job['rawMessage'], 'createdAt' => strtotime($job['requestedAt']) ?: null,
                'progress' => $job['progressVisible'] ? $job['progress'] : null, 'blocked' => [],
                'retryAt' => (int) $job['retryAt'] ?: null, 'actions' => $actions, 'recoveryRequired' => $job['recoveryRequired'],
                'url' => '/Settings/ZFSSnapSync?section=replication', 'logType' => 'replication', 'logDownloadUrl' => $job['logDownloadUrl']];
        }
    } catch (Throwable $error) { $result['sources']['replication'] = ['available' => false, 'message' => 'Replication runtime records are unavailable.']; }
    try {
        // The checkpoint's presence survives RAM loss. Never read its contents here.
        $status = zfsas_migrate_summary();
        $state = $status['STATE'] ?? '';
        $result['sources']['migration'] = ['available' => true];
        if ($state !== '' && $state !== 'idle') {
            $needsRecovery = !$status['isActive'] && ($status['isStale'] || $status['recoveryPending']);
            $result['operations'][] = ['id' => 'migration:current', 'nativeId' => 'current', 'type' => 'migration',
                'attentionVersion'=>hash('sha256',json_encode($status,JSON_THROW_ON_ERROR)),
                'title' => 'Dataset migration', 'source' => $status['DATASET'] ?? '', 'destination' => '',
                'state' => $status['isActive'] ? 'running' : $state, 'stateLabel' => $needsRecovery ? 'Recovery required' : str_replace('_', ' ', $state),
                'message' => $status['MESSAGE'] ?? '',
                'createdAt' => null, 'progress' => isset($status['OVERALL_PERCENT']) ? (int) $status['OVERALL_PERCENT'] : null,
                'blocked' => $state === 'waiting_for_space' ? ['space'] : [], 'retryAt' => null, 'recoveryRequired' => $needsRecovery,
                'actions' => [], 'url' => '/Settings/ZFSSnapSync?section=tools&tab=migrator', 'logType' => 'migration'];
        }
    } catch (Throwable $error) { $result['sources']['migration'] = ['available' => false, 'message' => 'Migration runtime status is unavailable.']; }
    $configDir = zfsas_ops_plugin_config_dir();
    try {
        $pair = zfsas_config_read_pair($configDir, true);
        if ($pair === null) { throw new RuntimeException('Configuration is being saved.'); }
        $zone = ZfsasSchedule::hostTimezone();
        $rows=[];
        try { $rows[]=['id'=>'auto','label'=>'Automatic snapshots','type'=>'auto','spec'=>ZfsasSchedule::autoConfig($pair['auto'])]; }
        catch (InvalidArgumentException|JsonException $error) { $result['sources']['schedule-auto']=['available'=>false,'message'=>'Auto schedule requires repair.']; }
        $errors = []; $warnings = [];
        $jobs=zfsas_send_parse_jobs($pair['send']['SEND_JOBS'] ?? '', $errors, $warnings);
        $problems=[];
        $specs=zfsas_send_display_schedules($pair['send'],$jobs,$problems);
        foreach ($problems as $id=>$message) {
            $result['sources']['schedule-'.$id]=['available'=>false,'message'=>$id.' — '.$message];
        }
        foreach ($jobs as $job) {
            if (!isset($specs[$job['id']])) continue;
            $rows[]=['id'=>$job['id'],'label'=>$job['source'].' → '.$job['destination'],'type'=>'replication','spec'=>$specs[$job['id']]];
        }
        if ($errors || array_filter($warnings,static fn($warning)=>!str_starts_with($warning,'Upgrading'))) {
            $result['sources']['schedule-replication']=['available'=>false,'message'=>'Invalid replication configuration.'];
        }
        foreach ($rows as $row) {
            $paused = is_file(zfsas_ops_control_path('paused', $row['id']));
            $preview = ZfsasSchedule::preview($row['spec'], time(), $zone);
            $result['schedules'][] = ['id' => $row['id'], 'label' => $row['label'], 'type' => $row['type'], 'paused' => $paused, 'preview' => $preview];
        }
        foreach (glob($configDir . '/send-control/paused/*') ?: [] as $path) { $result['pausedSchedules'][] = basename($path); }
        $result['sources']['configuration'] = ['available' => true];
    } catch (Throwable $error) { $result['sources']['configuration'] = ['available' => false, 'message' => 'Schedule configuration is unavailable or being saved.']; }
    usort($result['operations'], static function ($a, $b) use ($terminal) {
        return (int) in_array($a['state'], $terminal, true) <=> (int) in_array($b['state'], $terminal, true)
            ?: ($b['createdAt'] ?? 0) <=> ($a['createdAt'] ?? 0);
    });
    if (!$reviewFailures) {
        $active=count(array_filter($result['operations'],static fn($op)=>!in_array($op['state'],$terminal,true)));
        $result['operations']=array_slice($result['operations'],0,max(120,$active));
    }
    $result['limited'] = !$reviewFailures;
    try { $dismissals=zfsas_attention_read(); }
    catch (Throwable $error) { $dismissals=[];$result['sources']['attention']=['available'=>false,'message'=>'Attention acknowledgements are unavailable; all current alerts are shown.']; }
    $result['operations']=zfsas_attention_project($result['operations'],$dismissals);
    return $result;
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { zfsas_emit_marked_json(zfsas_workspace_summary(($_GET['review'] ?? '') === 'failures')); }
