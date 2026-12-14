<?php
require_once __DIR__ . '/response-helpers.php';
require_once __DIR__ . '/coordinator-client.php';

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    zfsas_emit_marked_json([
        'ok' => false,
        'error' => 'Use POST for manual ZFS send requests.',
    ], 405);
}

$csrfError = null;
if (!zfsas_validate_csrf_token($csrfError)) {
    zfsas_emit_marked_json([
        'ok' => false,
        'error' => $csrfError,
    ], 403);
}

$commandId=$_POST['command_id'] ?? 'manual-send-'.bin2hex(random_bytes(16));
try {
    if (!is_string($commandId) || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$commandId)) { throw new InvalidArgumentException('Invalid command ID.'); }
    zfsas_coordinator_ensure();
    $response=zfsas_coordinator_request(['action'=>'replication_now','commandId'=>$commandId]);
    if (!$response['ok']) { throw new RuntimeException($response['error'] ?? 'Coordinator rejected submission.'); }
    $runs=$response['result']['runs'];
    $invalid=$response['result']['invalidJobs'] ?? 0;
    $active=$accepted=$paused=0;
    $recovery=[];
    foreach ($runs as $receipt) {
        $reason=$receipt['blocked'] ?? '';
        if ($reason==='recovery_required') $recovery[]=$receipt;
        elseif ($reason==='paused') $paused++;
        elseif (!empty($receipt['runId']) && $reason==='schedule_active') $active++;
        elseif (!empty($receipt['runId']) && $reason==='') $accepted++;
        else $invalid++;
    }
    $ok=$accepted+$active>0;
    $message=$runs || $invalid ? "$accepted accepted, $active already active." : 'No replication jobs are configured.';
    if ($paused) $message.=" $paused paused. Resume them in Activity.";
    if ($invalid) $message.=" $invalid blocked by configuration. Review replication settings.";
    if ($recovery) $message.=' '.count($recovery).' interrupted. Use Review recovery on the affected configuration.';
    if ($ok) $message.=' Follow progress in Activity.';
    $result=['ok'=>$ok,'commandId'=>$commandId,'runs'=>$runs,'recoveryRequired'=>$recovery,
        'jobCount'=>count($runs)+($response['result']['invalidJobs'] ?? 0),'networkQueued'=>$accepted>0,
        'accepted'=>$accepted,'active'=>$active,'blocked'=>$paused+$invalid+count($recovery),'message'=>$message];
    if (!$ok) $result['error']=$message;
    zfsas_emit_marked_json($result,$ok?200:409);
} catch (Throwable $error) {
    zfsas_emit_marked_json(['ok'=>false,'commandId'=>$commandId,'error'=>$error->getMessage()],503);
}
