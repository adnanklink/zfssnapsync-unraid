<?php
require_once __DIR__.'/private-storage.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/coordinator-socket.php';
require_once __DIR__ . '/coordinator-service.php';
require_once __DIR__.'/coordinator-summary.php';
$service = zfsas_service_handshake();
require_once __DIR__ . '/coordinator-executor.php';
require_once __DIR__ . '/coordinator-remote-shutdown.php';
require_once __DIR__ . '/coordinator-retention.php';
require_once __DIR__.'/coordinator-retirement.php';
require_once __DIR__ . '/operation-diagnostics.php';
require_once __DIR__.'/workspace-operation.php';
require_once __DIR__ . '/coordinator-source-retention.php';
require_once __DIR__ . '/coordinator-auto-admission.php';
require_once __DIR__ . '/coordinator-deletion.php';
require_once __DIR__ . '/coordinator-replication-inspect.php';
require_once __DIR__ . '/coordinator-replication.php';
require_once __DIR__ . '/coordinator-recovery.php';
require_once __DIR__ . '/coordinator-scheduled-replication.php';
require_once __DIR__ . '/coordinator-send-scheduling.php';
require_once __DIR__ . '/coordinator-batch.php';
require_once __DIR__ . '/schedule-spec.php';
require_once __DIR__ . '/snapshot-manager-helpers.php';

$root = '/tmp/zfs-snapsync-coordinator';
$runtime = '/var/run/zfs-snapsync-coordinator';
$configDir = '/boot/config/plugins/zfs.snapsync';
if (is_file($configDir . '/maintenance')) { exit(0); }
zfsas_private_directory($runtime);
$owner = zfsas_lock_file($runtime . '/owner.lock');
if (!$owner || !flock($owner, LOCK_EX | LOCK_NB)) { exit(0); }
file_put_contents($runtime.'/owner.json', json_encode(ZfsasCoordinatorExecutor::identity(getmypid()), JSON_THROW_ON_ERROR));
$journal = new ZfsasCoordinatorState($root);
$deletion = new ZfsasCoordinatorDeletion($journal, $root);
$config = null; $nextConfigCheck = 0; $nextPrune = 0;
$loadConfig = static function () use ($configDir, &$config) {
    try {
        $pair=zfsas_config_read_pair($configDir,true);
    } catch (RuntimeException|JsonException $error) {
        // Only the settings read is recoverable. Keep journal publication fatal.
        $pair=null;
        $reason='Settings require repair. '.$error->getMessage();
    }
    if ($pair===null) {
        $config=['revision'=>'unavailable','auto'=>zfsas_auto_defaults(),'send'=>zfsas_send_defaults(),
            'timezone'=>ZfsasSchedule::hostTimezone(),'schedule'=>['version'=>1,'kind'=>'disabled'],
            'autoError'=>$reason ?? 'Configuration is busy. Admission is suspended until the next successful read.'];
        return false;
    }
    try {
        zfsas_retention_days($pair['auto']);
        $pair['schedule']=ZfsasSchedule::autoConfig($pair['auto']);
    }
    catch (InvalidArgumentException|JsonException $error) {
        $pair['schedule']=['version'=>1,'kind'=>'disabled'];
        $pair['autoError']='Auto settings require repair. '.$error->getMessage();
    }
    // Invalid tuning blocks new replication work in send_tick and manual
    // admission. Keep control requests and already-owned work responsive.
    try { $pair['limits']=zfsas_send_worker_limits($pair['send']); }
    catch (InvalidArgumentException $error) { $pair['limits']=['send'=>1,'prepare'=>1]; }
    $pair['timezone'] = ZfsasSchedule::hostTimezone();
    $config = $pair; return true;
};
$loadConfig();
$submitAuto = static function (string $commandId, bool $manual, ?int $occurrence = null) use ($journal, $configDir, &$config): array {
    if (isset($journal->state['commands'][$commandId])) { return $journal->state['commands'][$commandId]; }
    if (is_file(zfsas_ops_control_path('paused', 'auto'))) { throw new InvalidArgumentException('Auto Snapshot is paused until Resume.'); }
    if (isset($config['autoError'])) throw new InvalidArgumentException($config['autoError']);
    if (trim($config['auto']['DATASETS'] ?? '') === '') { throw new InvalidArgumentException('No Auto Snapshot datasets are configured.'); }
    foreach ($journal->state['runs'] as $run) {
        if (ZfsasCoordinatorState::terminal($run['state'])) { continue; }
        foreach ($run['tasks'] as $id) {
            if ($journal->state['tasks'][$id]['kind'] === 'auto' && empty($journal->state['tasks'][$id]['parameters']['nativeSchedule'])) { return ['runId' => $run['id'], 'blocked' => 'schedule_active']; }
        }
    }
    return $journal->submit($commandId, ['manual' => $manual, 'schedule' => $manual ? '' : 'auto',
        'occurrence' => $occurrence, 'revision' => $config['revision'], 'tasks' => ['snapshot' => ['kind' => 'auto',
            'parameters' => ['revision' => $config['revision'],
                'autoConfig' => $config['rawAuto'], 'sendConfig' => $config['rawSend'],
                'prefixHistory' => $config['prefixHistory'], 'scheduleSpec' => $config['schedule']]]]], time());
};
$command = static function (array $task) use ($root, $configDir, $journal, $deletion, &$config): ?array {
    if ($config['revision']==='unavailable') return null;
    clearstatcache();
    // A draining policy driver must finish its already-owned child handoff.
    // No unrelated work gains admission through the lifecycle barrier.
    $autoChild=isset($task['parameters']['autoMutation']) && $journal->autoMutationParentLive($task);
    if (!$autoChild && (is_file($configDir . '/maintenance') || is_file('/var/run/zfs-snapsync-coordinator/refresh.json'))) { return null; }
    if(str_starts_with($task['parameters']['phase'] ?? '', 'retirement_'))return zfsas_retirement_command($task,$root,zfsas_config_revision($configDir));
    if(isset($task['parameters']['autoMutation']) && $task['kind']!=='delete') {return zfsas_coordinator_auto_mutation_command($task,$journal,$root,zfsas_config_revision($configDir));}
    if (str_starts_with($task['parameters']['phase'] ?? '', 'recovery_')) { return zfsas_recovery_command($task,$journal,$root,zfsas_config_revision($configDir)); }
    if (in_array($task['parameters']['phase'] ?? '',['replication_schedule','replication_snapshot','replication_member','replication_run_verify'],true)) { return zfsas_coordinator_schedule_command($task,$journal,$root,zfsas_config_revision($configDir)); }
    if (str_starts_with($task['parameters']['phase'] ?? '', 'source_retention_')) { return zfsas_coordinator_source_command($task,$journal,$root,zfsas_config_revision($configDir)); }
    if ($task['kind'] === 'delete') { return $deletion->command($task); }
    if ($task['kind'] === 'prepare' && ($task['parameters']['phase'] ?? '') === 'replication_inspect') {
        return zfsas_coordinator_replication_inspection_command($task, $root);
    }
    if (in_array($task['parameters']['phase'] ?? '', ['replication_space','replication_transfer','replication_verify'],true)) {
        return zfsas_coordinator_replication_command($task,$root,zfsas_config_revision($configDir),$journal);
    }
    if ($task['kind'] === 'batch') {
        if (isset($task['items']) && ($task['parameters']['batch']['action'] ?? '') === 'delete') {
            $deletion->dispatchBatch($task);
            $deletion->projectBatch($task['id']);
            return null;
        }
        if (isset($task['items'])) {
            $deletion->projectBatch($task['id']);
            return [PHP_BINARY, __DIR__ . '/coordinator-batch-worker.php'];
        }
        return ['outcome'=>'validation_failure', 'reason'=>'recovery_required', 'recoveryRequired'=>true,
            'message'=>'Batch execution ownership changed. Review and approve the unfinished selection again.'];
    }
    if ($task['kind'] !== 'auto') { throw new RuntimeException('No execution adapter for task kind.'); }
    // Read both files under the shared nonblocking lock. A settings save must
    // neither launch work with mixed settings nor block cancellation requests.
    try { $pair=zfsas_config_read_pair($configDir,true); }
    catch (RuntimeException|JsonException $error) { return null; }
    if ($pair === null) { return null; }
    try {
        zfsas_retention_days($pair['auto']);
        $pair['schedule']=ZfsasSchedule::autoConfig($pair['auto']);
    }
    catch (InvalidArgumentException|JsonException $error) {
        return ['outcome'=>'validation_failure','message'=>'Auto settings require repair.'];
    }
    return zfsas_coordinator_auto_command($journal, $task, $pair, $root);
};
$outcome = static function ($task, $code) use ($configDir, $journal): array {
    if(str_starts_with($task['parameters']['phase'] ?? '', 'retirement_'))return ['outcome'=>'validation_failure','recoveryRequired'=>true,'message'=>'Retirement work stopped without verified completion. Inspect remaining snapshots again.'];
    if(isset($task['parameters']['autoMutation'])) {return ['outcome'=>'validation_failure','recoveryRequired'=>true,'message'=>'Automatic mutation stopped without a verified result. Review before another run.'];}
    if(!empty($task['parameters']['individualMutations'])) {
        $changed=$task['parameters']['revision']!==zfsas_config_revision($configDir);
        return ['outcome'=>'validation_failure','reason'=>$changed?'configuration':'interruption','recoveryRequired'=>!$changed,
            'message'=>$changed?'Settings changed; checking whether unfinished automatic work can be replanned.':'Automatic policy run stopped. Completed mutations are preserved; review the remaining work.'];
    }
    if (!empty($task['parameters']['nativeSchedule'])) { return ['outcome'=>'transient_failure','message'=>'Scheduled task stopped without an explicit outcome.']; }
    if (in_array($task['kind'], ['send','finalize'],true)) { return ['outcome'=>'transient_failure','recoveryRequired'=>true,'message'=>'Native replication stopped without an explicit result.']; }
    if ($task['kind'] === 'prepare') { return ['outcome'=>'transient_failure','message'=>'Inspection stopped without an explicit result.']; }
    if ($task['kind'] === 'delete') { return ['outcome'=>'transient_failure', 'message'=>'Deletion attempt stopped without an explicit result.', 'exitCode'=>$code]; }
    if ($task['kind'] === 'batch') {
        if (isset($task['items'])) { return in_array($code, [0, 75], true) ? $journal->itemTaskOutcome($task['id']) : ['outcome'=>'transient_failure', 'exitCode'=>$code]; }
        return ['outcome'=>'validation_failure', 'recoveryRequired'=>true,
            'message'=>'Legacy batch execution authority requires a fresh review.'];
    }
    if ($task['parameters']['revision'] !== zfsas_config_revision($configDir)) {
        return ['outcome' => 'validation_failure', 'reason' => 'configuration', 'message' => 'Configuration changed; review and submit a new run.'];
    }
    return ['outcome' => $code === 0 ? 'success' : 'transient_failure', 'exitCode' => $code];
};
$remoteShutdown = new ZfsasRemoteShutdown();
$executor = new ZfsasCoordinatorExecutor($journal, $root, $runtime, $command, $outcome, [],
    static function($taskId) use ($journal, $deletion, $configDir) {
        $runId=$journal->state['tasks'][$taskId]['runId'];
        $journal->resolveReplicationRecovery($runId);
        $deletion->changed($taskId);
        zfsas_coordinator_source_followup($journal,$runId);
        zfsas_coordinator_replan_partial_auto($journal,$runId,$configDir);
    },
    [$remoteShutdown,'poll']);
foreach (array_keys($journal->state['runs']) as $runId) { zfsas_coordinator_source_followup($journal,$runId); }
// Replay persistent decisions before allowing recovery to admit another attempt.
foreach ($journal->state['runs'] as $run) {
    if (is_file(zfsas_ops_control_path('cancelled', $run['id'])) && !ZfsasCoordinatorState::terminal($run['state'])) { $executor->cancel($run['id']); }
}
$handler = static function (array $request) use ($journal, $executor, $submitAuto, $loadConfig, $deletion, $service, &$config, &$sendCalendars): array {
    $action = $request['action'] ?? '';
    if(str_starts_with($action,'retirement_')){if(!$loadConfig())throw new InvalidArgumentException('Configuration is busy. Retry.');$result=zfsas_retirement_request($journal,$request,$config,$executor);if($action==='retirement_stop')$loadConfig();return $result;}
    if ($action === 'handshake') { return $service; }
    if ($action === 'auto_mutation_status') {return $executor->autoMutationStatus($request);}
    if ($action==='recovery_status') return zfsas_recovery_status($journal,(string)($request['reviewId'] ?? ''),(int)($request['offset'] ?? 0));
    if (in_array($action,['review_recovery','retry_reviewed'],true)) {
        if(!$loadConfig())throw new InvalidArgumentException('Configuration save is in progress. Retry the same request.');
        return $action==='review_recovery'?zfsas_recovery_begin($journal,$request,$config):zfsas_recovery_execute($journal,(string)($request['reviewId'] ?? ''),$config);
    }
    if ($action === 'operation_detail') {
        $offset=$request['offset'] ?? 0;
        if (!is_int($offset) && !is_string($offset)) throw new InvalidArgumentException('Invalid job history cursor.');
        return zfsas_operation_detail($journal,(string)($request['runId'] ?? ''),$offset,(string)($request['stage'] ?? ''),(int)($request['stageOffset'] ?? 0));
    }
    if ($action === 'worker_report') {
        $response = $executor->workerReport($request);
        if (($request['type'] ?? '')==='item_chunk') { $deletion->projectBatch($request['taskId']); }
        return $response;
    }
    if ($action === 'barrier') {
        if (!is_file('/var/run/zfs-snapsync-coordinator/refresh.json')) throw new InvalidArgumentException('Missing admission barrier.');
        return ['barrier'=>true,'sequence'=>$journal->state['sequence']];
    }
    if ($action === 'watchdog') return $service;
    if ($action === 'status') {
        return zfsas_status_page($journal,$request)+['service'=>$service,'sequence'=>$journal->state['sequence'],
            'configRevision'=>$config['revision'],
            'scheduleErrors'=>array_slice(($sendCalendars['errors'] ?? [])+(isset($config['autoError'])?['auto'=>$config['autoError']]:[]),0,40,true),
            'autoPaused'=>is_file(zfsas_ops_control_path('paused','auto')),
            'schedule'=>ZfsasSchedule::preview($config['schedule'],time(),$config['timezone'])];
    }
    if ($action === 'source_retention_review') {
        if (!$loadConfig() || $config['revision']!==($request['revision'] ?? '')) { throw new InvalidArgumentException('Configuration changed. Reload before reviewing source retention.'); }
        $job=$request['job'];
        ZfsasReplicationInspection::validate(['sourceSnapshot'=>$job['source'].'@probe','sourceGuid'=>'0','destination'=>$job['destination'],'transport'=>$job['transport'] ?? 'local']);
        zfsas_source_review_path($request['token']);
        if (!in_array($job['transport'] ?? '',['local','ssh'],true) || !is_int($request['keep']) || $request['keep']<1 || $request['keep']>1000) { throw new InvalidArgumentException('Invalid source retention review.'); }
        $receiverConfig=($job['transport'] ?? '')==='ssh'?zfsas_receiver_connection_capture($config['send']):[];
        return $journal->submit('source-review-'.$request['token'],['manual'=>true,'revision'=>$config['revision'],'tasks'=>['review'=>[
            'kind'=>'prepare','dataset'=>$job['source'],'parameters'=>['phase'=>'source_retention_review','job'=>$job,'keep'=>$request['keep'],
                'reviewToken'=>$request['token'],'revision'=>$config['revision'],'receiverConfig'=>$receiverConfig]]]],time());
    }
    if ($action === 'reload') { if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress. Retry.'); } return ['revision' => $config['revision']]; }
    if ($action === 'auto') {
        $id = $request['commandId'] ?? '';
        if (!is_string($id) || $id === '') { throw new InvalidArgumentException('Stable commandId is required.'); }
        if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress. Retry with the same command ID.'); }
        return $submitAuto($id, true);
    }
    if ($action === 'retry') {
        if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress. Retry the same command.'); }
        return zfsas_coordinator_retry_replication($journal,(string)($request['runId'] ?? ''),$config['revision'],$config['send']);
    }
    if ($action === 'replication_now') {
        if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress. Retry the same command.'); }
        $command=$request['commandId'] ?? '';
        if (!is_string($command) || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$command)) { throw new InvalidArgumentException('Stable command ID required.'); }
        $receipts=[];
        $config['policies']=['cleanup'=>zfsas_send_cleanup_policies($config['send']),'source'=>zfsas_source_policies($config['send'])];
        $jobs=zfsas_send_parse_jobs($config['send']['SEND_JOBS'] ?? '',$errors,$warnings);
        $invalid=count($errors)+count(array_filter($warnings,static fn($w)=>!str_starts_with($w,'Upgrading')));
        foreach ($jobs as $job) {
            $key=$command.':'.$job['id'];
            if (!isset($journal->state['commands'][$key]) && is_file(zfsas_ops_control_path('paused',$job['id']))) {
                $receipts[$job['id']]=['blocked'=>'paused']; continue;
            }
            try { $receipts[$job['id']]=zfsas_coordinator_submit_schedule($journal,$job,$config,time(),true,$key); }
            catch (InvalidArgumentException $error) { $receipts[$job['id']]=['blocked'=>'configuration','message'=>$error->getMessage()]; }
        }
        return ['commandId'=>$command,'runs'=>$receipts,'invalidJobs'=>$invalid];
    }
    if ($action === 'scheduled_replication') {
        if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress.'); }
        $id=$request['scheduleId'] ?? '';
        if (!is_string($id) || is_file(zfsas_ops_control_path('paused',$id))) { throw new InvalidArgumentException('Schedule is paused or invalid.'); }
        foreach (zfsas_send_parse_jobs($config['send']['SEND_JOBS']) as $job) {
            if ($job['id']!==$id) { continue; }
            $command=$request['commandId'] ?? ''; $occurrence=$request['occurrence'] ?? null;
            if (!is_string($command)||$command===''||!is_int($occurrence)) { throw new InvalidArgumentException('Stable command and occurrence required.'); }
            return zfsas_coordinator_submit_schedule($journal,$job,$config,$occurrence,true,$command);
        }
        throw new InvalidArgumentException('Schedule no longer exists.');
    }
    if ($action === 'replication_receipt') { return zfsas_coordinator_replication_receipt($journal,$request); }
    if ($action === 'replication') {
        if (!$loadConfig()) { throw new InvalidArgumentException('Configuration save is in progress. Retry the same command.'); }
        return zfsas_coordinator_submit_replication($journal,$request,$config['revision'],$config['send']);
    }
    if ($action === 'delete') { return $deletion->request(); }
    if ($action === 'batch') {
        $token = $request['token'] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) { throw new InvalidArgumentException('Invalid batch token.'); }
        $id = 'batch-' . $token;
        // Receipts survive service restarts. Never reconstruct manual authority
        // from ZFS metadata or tokens after RAM loss.
        if (isset($journal->state['commands'][$id])) { return $journal->state['commands'][$id]; }
        $batch = zfsas_sm_read_json_file(zfsas_sm_batch_path($token));
        if (!$batch || empty($batch['approvedAt']) || !in_array($batch['state'], ['queued', 'running', 'complete'], true)
            || $batch['dataset'] !== ($request['dataset'] ?? '')) { throw new InvalidArgumentException('Review this selection before submitting.'); }
        if ($batch['configRevision'] !== zfsas_config_revision(zfsas_sm_plugin_config_dir())) { throw new InvalidArgumentException('Configuration changed. Review a new selection.'); }
        $items = $batch['items']; unset($batch['items']);
        return $journal->submit($id, ['manual'=>true, 'revision'=>$batch['configRevision'], 'tasks'=>[
            'items'=>['kind'=>'batch', 'dataset'=>$batch['dataset'], 'items'=>$items,
                'parameters'=>['token'=>$token, 'revision'=>$batch['configRevision'], 'batch'=>$batch]]]], time());
    }
    if ($action === 'cancel') {
        $runId = $request['runId'] ?? '';
        $run = is_string($runId) ? ($journal->state['runs'][$runId] ?? null) : null;
        if (!$run) { throw new InvalidArgumentException('Unknown run.'); }
        $pauseAuto = false;
        foreach ($run['tasks'] as $taskId) {
            $task = $journal->state['tasks'][$taskId];
            $parameters = $task['parameters'];
            $phase = $parameters['phase'] ?? '';
            // Individual creations are finalize tasks owned by the Auto driver.
            // A shared physical cleanup can belong to another run.
            $parent = $journal->state['tasks'][$parameters['autoMutation']['parentTask'] ?? ''] ?? null;
            $autoChild = $parent && $parent['kind'] === 'auto' && $parent['runId'] === $runId;
            if (!in_array($task['kind'], ['auto', 'batch'], true) && !$autoChild
                && !isset($parameters['replication']) && empty($parameters['nativeSchedule'])
                && !str_starts_with($phase, 'source_retention_') && !str_starts_with($phase, 'recovery_')
                && !str_starts_with($phase, 'retirement_')) {
                throw new InvalidArgumentException('Cancel this task through its owning run.');
            }
            $pauseAuto = $pauseAuto || ($task['kind'] === 'auto' && empty($parameters['nativeSchedule']));
        }
        $scheduleId=$pauseAuto ? 'auto' : ($journal->state['tasks'][$runId.':prepare']['parameters']['job']['id'] ?? '');
        // Persist pause first: a crash or failed second publication must never
        // leave a committed cancellation that permits future scheduled mutation.
        if ($scheduleId!=='' && !zfsas_ops_persist_control(zfsas_ops_control_path('paused',$scheduleId),$runId)) {
            throw new InvalidArgumentException('Cannot persist schedule pause. Retry cancellation.');
        }
        if (!zfsas_ops_persist_control(zfsas_ops_control_path('cancelled',$runId),$runId)) {
            throw new InvalidArgumentException('Cancellation could not be synchronized to flash. The schedule may already be paused; retry cancellation.');
        }
        $executor->cancel($runId);
        return ['runId' => $runId, 'cancellationCommitted' => true, 'shutdownComplete' => ZfsasCoordinatorState::terminal($journal->state['runs'][$runId]['state'])];
    }
    if ($action === 'resume') {
        foreach ($journal->state['runs'] as $run) { if ($run['state'] === 'canceling') { throw new InvalidArgumentException('Wait for verified shutdown before Resume.'); } }
        $scheduleId=$request['scheduleId'] ?? 'auto';
        if (!is_string($scheduleId) || ($scheduleId!=='auto' && !preg_match('/^[a-f0-9]{12}$/D',$scheduleId))) { throw new InvalidArgumentException('Invalid schedule identity.'); }
        $error = null;
        if (!zfsas_ops_resume_schedule($scheduleId, $error)) { throw new InvalidArgumentException($error ?: 'Unable to persist Resume.'); }
        return ['resumed' => true,'scheduleId'=>$scheduleId];
    }
    throw new InvalidArgumentException('Unknown coordinator action.');
};
$calendar = [];
$sendCalendars=[];
$tick = static function (float $now) use ($journal, $executor, $root, $loadConfig, $submitAuto, $deletion, &$config, &$nextConfigCheck, &$nextPrune, &$calendar, &$sendCalendars): float {
    if ($now >= $nextConfigCheck) { $nextConfigCheck = $now + ($loadConfig()?30:2); }
    $limits=$config['limits'] ?? ['send'=>1,'prepare'=>1];
    $executor->setLimits(['send'=>$limits['send'],'prepare'=>max(1,$limits['prepare'])]);
    $schedule = $config['schedule']; $zone = $config['timezone']; $wall = time();
    $key = $config['revision'] . $zone->getName();
    if (($calendar['key'] ?? '') !== $key || $wall < ($calendar['lastWall'] ?? 0) || $wall >= ($calendar['next'] ?? PHP_INT_MAX)) {
        $calendar = ['key' => $key, 'due' => ZfsasSchedule::occurrence($schedule, $wall, $zone, false),
            'next' => ZfsasSchedule::occurrence($schedule, $wall, $zone, true)];
    }
    $calendar['lastWall'] = $wall; $due = $calendar['due'];
    if ($due !== null && !is_file(zfsas_ops_control_path('paused', 'auto')) && trim($config['auto']['DATASETS'] ?? '') !== '') {
        $submitAuto('auto-occurrence-' . $due, false, $due);
    }
    if ($now >= $nextPrune) { $journal->prune($wall); zfsas_coordinator_prune_artifacts($journal, $root, zfsas_sm_batches_dir(), $wall); $nextPrune = $now + 3600; }
    $next = $calendar['next'];
    $sendNext=zfsas_coordinator_send_tick($journal,$config,$wall,$sendCalendars);
    if ($sendNext!==null) $next=min($next ?? PHP_INT_MAX,$sendNext);
    // Include projection retries requested by this pass, even when the last
    // worker has stopped and no further requests are expected.
    $nextWorker=$executor->tick($now);
    return min($nextWorker, $deletion->tick($now), $nextConfigCheck, $next === null ? $now + 30 : $now + max(.1, $next - $wall));
};
$server = new ZfsasCoordinatorSocket($runtime . '/control.sock', $handler, $tick);
$server->serve();
