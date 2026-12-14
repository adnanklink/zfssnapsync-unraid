<?php
// All send lifecycle publications (PHP and Bash) use this lock and durable fences.
function zfsas_ops_state_lock()
{
    if (!zfsas_ops_ensure_storage_dirs()) { return false; }
    $lock = zfsas_lock_file(zfsas_ops_root_dir() . '/send-state.lock');
    if (!$lock || !flock($lock, LOCK_EX)) { return false; }
    return $lock;
}

function zfsas_ops_control_path($kind, $id)
{
    return zfsas_ops_plugin_config_dir() . '/send-control/' . $kind . '/' . zfsas_ops_sanitize_job_id_for_path($id);
}

// Explicit control decisions are the only send runtime writes allowed on flash.
function zfsas_ops_persist_control($path, $value)
{
    try {
        // Boot media may impose its own modes. Require integrity, including
        // on retries where the prior rename succeeded but sync failed.
        zfsas_storage_path(dirname($path), true);
        if (file_exists($path) || is_link($path)) zfsas_trusted_file($path);
        if (zfsas_send_write_config_atomically($path, $value) === false) return false;
        zfsas_trusted_file($path);
    } catch (RuntimeException $error) {
        return false;
    }
    $output = []; $code = 1;
    exec('sync -f ' . escapeshellarg(dirname($path)) . ' 2>&1', $output, $code);
    return $code === 0;
}

function zfsas_ops_run_id($job)
{
    $parent = (string) ($job['PARENT_RUN_ID'] ?? '');
    return $parent !== '' ? $parent : (string) ($job['JOB_ID'] ?? '');
}

function zfsas_ops_run_canceled($job)
{
    return ($job['CANCELLED_BY_USER'] ?? '') === '1'
        || is_file(zfsas_ops_control_path('cancelled', zfsas_ops_run_id($job)));
}

// Both callers hold send-state.lock. Shutdown happens outside that lock, so
// its confirmation must still match the record that supplied the process group.
function zfsas_ops_publish_cancellation_locked(array &$job, bool $stopped): bool
{
    $path = $job['__path'];
    $disk = zfsas_ops_parse_job_file($path);
    // Legacy record fields are strings. Key order can change on serialization.
    if (!$disk || count($disk) !== count($job) || array_diff_assoc($job, $disk)) {
        // The queue manager may already have confirmed this same cancellation.
        return $stopped && ($disk['JOB_ID'] ?? null) === $job['JOB_ID']
            && ($disk['JOB_TYPE'] ?? '') === 'send' && zfsas_ops_run_id($disk) === zfsas_ops_run_id($job)
            && ($disk['STATE'] ?? '') === 'failed' && ($disk['PHASE'] ?? '') === 'canceled'
            && ($disk['CANCELLED_BY_USER'] ?? '') === '1';
    }
    if ($stopped) {
        if ($job['STATE'] !== 'canceling') { return false; }
        $job['STATE'] = 'failed';
        $job['PHASE'] = 'canceled';
        $job['WORKER_PID'] = '';
        $job['LAST_MESSAGE'] = 'Canceled; schedule paused until Resume.';
        $job['LAST_ERROR'] = 'Canceled by user.';
    } else {
        $job['STATE'] = 'canceling';
        $job['PHASE'] = 'canceling';
        $job['CANCELLED_BY_USER'] = '1';
        $job['RETRY_AT'] = '0';
        $job['LAST_MESSAGE'] = 'Cancellation saved; stopping the run.';
    }
    $job['REVISION'] = (string) ((int) ($job['REVISION'] ?? 0) + 1);
    return zfsas_ops_write_job_file_unlocked($path, $job);
}

function zfsas_ops_group_members($group, $start)
{
    if ($group < 2) { return []; }
    $stat = @file_get_contents('/proc/' . $group . '/stat');
    if ($stat !== false) {
        $parts = preg_split('/\s+/', substr($stat, strrpos($stat, ')') + 2));
        if ((string) ($parts[19] ?? '') !== (string) $start || (int) ($parts[2] ?? 0) !== $group) { return null; }
    }
    $members = [];
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
        $stat = @file_get_contents($path);
        if ($stat === false) { continue; }
        $parts = preg_split('/\s+/', substr($stat, strrpos($stat, ')') + 2));
        if (($parts[0] ?? '') !== 'Z' && (int) ($parts[2] ?? 0) === $group) {
            $members[] = (int) basename(dirname($path));
        }
    }
    return $members;
}

function zfsas_ops_cancel_send_job($jobId, &$error = null)
{
    $error = null;
    $lock = zfsas_ops_state_lock();
    if (!$lock) { $error = 'Unable to lock send state.'; return false; }
    $groups = []; $pending = [];
    try {
        $jobs = zfsas_ops_list_jobs(['send']);
        $selected = null;
        foreach ($jobs as $job) { if (($job['JOB_ID'] ?? '') === $jobId) { $selected = $job; break; } }
        if (!$selected || !in_array($selected['STATE'] ?? '', ['queued', 'running', 'retry_wait', 'canceling'], true)) {
            $error = 'This run is no longer active.'; return false;
        }
        $run = zfsas_ops_run_id($selected);
        $fence = zfsas_ops_control_path('cancelled', $run);
        if (!is_file($fence) && !zfsas_ops_persist_control($fence, $run)) {
            $error = 'Unable to persist cancellation.'; return false;
        }
        if (!empty($selected['SCHEDULE_JOB_ID'])) {
            $pause = zfsas_ops_control_path('paused', $selected['SCHEDULE_JOB_ID']);
            if (!zfsas_ops_persist_control($pause, $run)) {
                $error = 'Cancellation saved, but unable to persist the schedule pause.'; return false;
            }
        }
        foreach ($jobs as $job) {
            if (zfsas_ops_run_id($job) !== $run) { continue; }
            if (!in_array($job['STATE'] ?? '', ['queued', 'running', 'retry_wait', 'canceling'], true)) { continue; }
            if (!empty($job['WORKER_PGID'])) { $groups[(int) $job['WORKER_PGID']] = $job['WORKER_START'] ?? ''; }
            if (!zfsas_ops_publish_cancellation_locked($job, false)) {
                $error = 'Cancellation saved; unable to update all job records.'; return false;
            }
            $pending[] = $job;
        }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    // State and schedule pause are committed before any signal is sent.
    for ($round = 0; $round < 30; $round++) {
        $remaining = false;
        foreach ($groups as $group => $start) {
            $members = zfsas_ops_group_members($group, $start);
            if ($members === null) { $error = 'Cancellation saved; worker ownership changed. Shutdown was not confirmed.'; return false; }
            foreach ($members as $pid) { $remaining = true; zfsas_ops_signal_process($pid, $round < 20 ? 15 : 9); }
        }
        if (!$remaining) { break; }
        usleep(100000);
    }
    foreach ($groups as $group => $start) {
        if (zfsas_ops_group_members($group, $start) !== []) {
            $error = 'Cancellation saved; processes are still stopping. The schedule remains paused.'; return false;
        }
    }
    $lock = zfsas_ops_state_lock();
    if (!$lock) { $error = 'Cancellation saved; status is awaiting reconciliation.'; return false; }
    try {
        foreach ($pending as $job) {
            if (!zfsas_ops_publish_cancellation_locked($job, true)) {
                $error = 'The job changed or shutdown confirmation could not be saved. Refresh Activity.';
                return false;
            }
        }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    return true;
}

function zfsas_ops_resume_schedule($scheduleId, &$error = null)
{
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $scheduleId)) { $error = 'Invalid schedule.'; return false; }
    try { $lock = zfsas_ops_state_lock(); }
    catch (RuntimeException $failure) { $error = $failure->getMessage(); return false; }
    if (!$lock) { $error = 'Unable to lock send state.'; return false; }
    try {
        foreach (zfsas_ops_list_jobs(['send']) as $job) {
            if (($job['SCHEDULE_JOB_ID'] ?? '') === $scheduleId && ($job['STATE'] ?? '') === 'canceling') {
                $error = 'Wait for cancellation to finish before resuming.'; return false;
            }
        }
        $path = zfsas_ops_control_path('paused', $scheduleId);
        if (!file_exists(dirname($path)) && !is_link(dirname($path))) return true;
        zfsas_storage_path(dirname($path));
        if (file_exists($path) || is_link($path)) {
            zfsas_trusted_file($path);
            if (!unlink($path)) { $error = 'Unable to persist Resume.'; return false; }
        }
        $output = []; $code = 1;
        exec('sync -f ' . escapeshellarg(dirname($path)) . ' 2>&1', $output, $code);
        if ($code !== 0) { $error = 'Resume could not be synchronized to flash.'; return false; }
        return true;
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
        return false;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function zfsas_ops_dataset_gates($dataset, string $endpoint = 'local')
{
    return zfsas_ops_resource_gates([['endpoint'=>$endpoint,'dataset'=>$dataset]]);
}

/** All gates are acquired nonblocking in one stable order, or none are retained. */
function zfsas_ops_resource_gates(array $resources)
{
    require_once __DIR__.'/endpoint-identity.php';
    if (!$resources || count($resources)>1000) { throw new InvalidArgumentException('Invalid dataset resource list.'); }
    $names=[]; $local=false;
    foreach ($resources as $resource) {
        $endpoint=ZfsasEndpointIdentity::validate($resource['endpoint'] ?? '');
        $dataset=$resource['dataset'] ?? '';
        $local=$local || $endpoint==='local';
        do {
            $names[ZfsasEndpointIdentity::resource($endpoint,$dataset)]=true;
            $position=strrpos($dataset,'/');$dataset=$position===false?'':substr($dataset,0,$position);
        } while ($dataset!=='');
    }
    ksort($names,SORT_STRING);$locks=[];
    $dir=zfsas_ops_root_dir().'/dataset-locks';zfsas_ops_ensure_dir($dir);
    $paths=$local?[zfsas_ops_root_dir().'/auto-cleanup.lock'=>LOCK_SH]:[];
    foreach ($names as $name=>$_) { $paths[$dir.'/'.hash('sha256',$name).'.lock']=LOCK_EX; }
    foreach ($paths as $path=>$mode) {
        $lock=zfsas_lock_file($path);
        if (!$lock || !flock($lock,$mode|LOCK_NB)) {
            if ($lock) { fclose($lock); }
            foreach ($locks as $held) { fclose($held); }
            return false;
        }
        $locks[]=$lock;
    }
    return $locks;
}


function zfsas_ops_pause_schedule($scheduleId, &$error = null)
{
    $error = null;
    if (!is_string($scheduleId) || !preg_match('/^[a-f0-9]{12}$/D', $scheduleId)) { $error='Invalid schedule ID.'; return false; }
    $lock = zfsas_ops_state_lock();
    if (!$lock) { $error='Unable to lock schedule controls.'; return false; }
    try {
        $config = zfsas_config_read_pair(zfsas_ops_plugin_config_dir())['send'];
        $jobs = zfsas_send_parse_jobs($config['SEND_JOBS'] ?? '', $errors, $warnings);
        if (!in_array($scheduleId, array_column($jobs,'id'), true)) { $error='Schedule no longer exists. Reload replication settings.'; return false; }
        $path = zfsas_ops_control_path('paused',$scheduleId);
        if (is_file($path)) { return true; }
        if (!zfsas_ops_persist_control($path,'explicit_pause')) { $error='Unable to persist schedule pause.'; return false; }
        return true;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
