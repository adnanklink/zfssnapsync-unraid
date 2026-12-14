<?php
require_once __DIR__."/operation-stages.php";
/** Bounded, read-only projections of coordinator evidence. */
function zfsas_diagnostic_text(string $text, int $limit=4096): string
{
    $text=preg_replace('/(Authorization:\s*Bearer\s+)\S+/i','$1[redacted]',$text);
    $text=preg_replace('/((?:receive_resume_token|token|password|secret|credential|passphrase)\s*[:=]\s*)(?:"[^"\n]*"|\S+)/i','$1[redacted]',$text);
    $text=preg_replace('/(zfs\s+send\s+(?:-\S+\s+)*-t\s+)\S+/i','$1[redacted]',$text);
    $text=preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/','',$text);
    return json_decode(json_encode(substr($text,-$limit),JSON_INVALID_UTF8_SUBSTITUTE),true);
}
/** Display-only. Use the existing journal evidence, including records from before this UI. */
function zfsas_failure_resolved(array $run, array $tasks): bool
{
    if ($run['state'] !== 'failed' || $run['recoveryRequired'] || isset($run['retirementAbandonedAt'])) { return false; }
    if (str_starts_with($run['recoveryResolvedBy'] ?? '', 'run-')) { return true; }
    $hasResolvedFailure = false;
    foreach ($tasks as $task) {
        if ($task['state'] !== 'failed' || !empty($task['supersededBy'])) { continue; }
        if (empty($task['recoveryResolvedBy'])) { return false; }
        $hasResolvedFailure = true;
    }
    return $hasResolvedFailure;
}

function zfsas_operation_problem(array $tasks): ?array
{
    $failures=array_values(array_filter($tasks,static fn($t)=>$t['state']==='failed' && empty($t['supersededBy'])));
    if (!$failures) return null;
    // A dependency that never ran is not the cause. Prefer the actual failed result.
    $unresolved = array_filter($failures, static fn($task)=>empty($task['recoveryResolvedBy']));
    $task = $unresolved ? reset($unresolved) : $failures[0];
    $r=$task['result'] ?? [];$p=$task['parameters'] ?? [];
    $code=$r['failureCode'] ?? (($r['inspection']['resumeRequired'] ?? false)?'interrupted_receive':($r['reason'] ?? 'unknown'));
    $message=$r['message'] ?? 'This step stopped without recording an error.';
    if(str_contains($message,'Receiver has an interrupted transfer'))$code='interrupted_receive';
    if ($code === 'unknown' && ($p['inspection']['mode'] ?? '') === 'resume'
        && $message === 'Unable to measure the incremental stream size.') {
        $code = 'resume_estimate';
        $message = 'The previous run stopped before transfer because SnapSync could not use the ZFS estimate for the remaining stream.';
    }
    if($code==='unknown'){
        if(preg_match('/(snapshot.*(?:absent|missing|not exist)|cannot open.*snapshot)/i',$message))$code='missing_snapshot';
        elseif(preg_match('/(base.*(?:absent|differ|changed)|no.*common|no.*base)/i',$message))$code='incompatible_base';
        elseif(preg_match('/(?:identity|identities|GUID).*(?:changed|differ)/i',$message))$code='identity_changed';
        elseif(str_contains($message,'Configuration changed'))$code='configuration';
        elseif(preg_match('/timeout|timed out/i',$message))$code='timeout';
    }
    if($code==='transfer_failed' && preg_match('/out of space|quota exceeded|no space left/i',$r['diagnostic'] ?? ''))$code='space';
    if($code==='space'){
        $message=isset($r['requiredBytes'],$r['availableBytes'])?sprintf('Not enough destination space: %.1f GiB required, %.1f GiB available.',$r['requiredBytes']/1073741824,$r['availableBytes']/1073741824):'The destination ran out of space or reached its quota during transfer.';
    }
    $diagnostic=zfsas_diagnostic_text(($r['diagnostic'] ?? '') ?: ($task['lastDiagnostic']['text'] ?? ''));
    $next=match($code){
        'interrupted_receive'=>'Review the interrupted transfer before sending another snapshot.',
        'resume_estimate'=>'Review the interrupted transfer again. SnapSync can now measure the remaining stream directly when ZFS returns an unusable size.',
        'resume_measurement'=>'Keep the partial backup and source snapshot. Check the job log for a source read error before reviewing recovery again.',
        'space'=>'Free destination space or review the configured cleanup policy, then review Retry.',
        'missing_snapshot'=>'The original source snapshot is unavailable. Review the source; a fresh run cannot resume a missing snapshot.',
        'incompatible_base'=>'The source and receiver do not have the required matching base. Review both snapshot histories; no forced rollback will be attempted.',
        'identity_changed'=>'A source or receiver identity changed. Review the selected datasets before starting a new transfer.',
        'timeout'=>'Check that the source and destination pools are available, then start a fresh recovery review.',
        'configuration'=>'Review the current configuration before submitting new work.',
        default=>'Read this job’s diagnostic details and review recovery before retrying an interrupted transfer.'};
    if (!empty($p['individualMutations']) || !empty($p['autoMutation'])) {
        $next='Review the current snapshot settings and recorded results before starting another run. Completed mutations are retained.';
    }
    if(str_starts_with($p['phase'] ?? '', 'retirement_'))$next='Automation remains stopped. Inspect the remaining source and destination snapshots in Stop automation and clean up before submitting another deletion review.';
    return ['code'=>$code,'summary'=>$code==='interrupted_receive'?'An earlier transfer is unfinished at the destination.':zfsas_diagnostic_text($message),
        'nextAction'=>$next,'source'=>$r['blockedReceivers'][0]['source'] ?? $p['source'] ?? explode('@',$p['replication']['sourceSnapshot'] ?? $task['dataset'] ?? '')[0],
        'destination'=>$r['blockedReceivers'][0]['destination'] ?? $p['destination'] ?? $p['replication']['destination'] ?? $p['job']['destination'] ?? '',
        'phase'=>$p['phase'] ?? $task['phase'] ?? $task['kind'],'failedCount'=>count($failures),
        'diagnostic'=>$diagnostic, 'diagnosticAvailable'=>$diagnostic!==''];
}
function zfsas_operation_detail(ZfsasCoordinatorState $journal,string $id,int|string $offset=0,string $stage="",int $stageOffset=0): array
{
    $backward=false;
    if (is_string($offset) && str_starts_with($offset,'before-')) {
        $backward=true;
        $offset=substr($offset,7);
    }
    if (!$backward && ($offset===-1 || $offset==='-1' || $offset==='latest')) {
        $backward=true;
        $offset=PHP_INT_MAX;
    } elseif (!preg_match('/^[0-9]{1,8}$/D',(string)$offset)) {
        throw new InvalidArgumentException('Invalid job history cursor.');
    }
    $run=$journal->state['runs'][$id] ?? null;
    if(!$run)throw new InvalidArgumentException('Job history is unavailable for this boot.');
    $tasks=[];foreach($run['tasks'] as $taskId)$tasks[]=$journal->state['tasks'][$taskId];
    $events=[];$memberIds=array_fill_keys($run['tasks'],true);
    foreach($journal->state['attempts'] as $token=>$attempt){
        if(!isset($memberIds[$attempt['taskId']]))continue;
        $task=$journal->state['tasks'][$attempt['taskId']];$p=$task['parameters'];$r=$attempt['result'] ?? $attempt['reportedResult'] ?? [];
        $events[]=['taskId'=>$task['id'],'attemptId'=>$token,'at'=>$attempt['finishedAt'] ?? $attempt['createdAt'],
            'phase'=>$p['phase'] ?? $task['kind'],'source'=>$p['source'] ?? $p['replication']['sourceSnapshot'] ?? $task['dataset'],
            'destination'=>$p['destination'] ?? $p['replication']['destination'] ?? $p['job']['destination'] ?? '',
            'state'=>$r['outcome'] ?? $attempt['state'],'message'=>zfsas_diagnostic_text($r['message'] ?? 'No result recorded for this attempt.'),
            'diagnostic'=>zfsas_diagnostic_text($r['diagnostic'] ?? ''),'exitCode'=>$r['exitCode'] ?? null];
    }
    $attempted=array_fill_keys(array_column($events,'taskId'),true);
    foreach($tasks as $task){
        if(isset($attempted[$task['id']]))continue;
        $events[]=['taskId'=>$task['id'],'at'=>$run['finishedAt'] ?? $run['createdAt'],'phase'=>$task['parameters']['phase'] ?? $task['kind'],
            'source'=>$task['dataset'],'destination'=>'','state'=>$task['state'],
            'message'=>zfsas_diagnostic_text($task['result']['message'] ?? ($task['state']==='canceled'?'Did not run: prerequisite work failed or the run was canceled.':'Waiting for prerequisites.')),'diagnostic'=>''];
    }
    usort($events,static fn($a,$b)=>$a['at']<=>$b['at'] ?: strcmp($a['taskId'],$b['taskId']));
    // A byte-limited page may contain far fewer than 200 rows. Walk back
    // from the first entry shown instead of guessing the preceding page size.
    $total=count($events);
    $boundary=min($total,(int)$offset);
    $index=$backward ? $boundary-1 : $boundary;
    $page=[]; $bytes=0;
    while (isset($events[$index]) && count($page)<200) {
        $event=$events[$index];
        if (isset($event['attemptId'])) $event['output']=zfsas_diagnostic_text($journal->attemptOutput($event['attemptId']),66000);
        $size=strlen(json_encode($event,JSON_THROW_ON_ERROR));
        if ($bytes+$size>120000) {
            if (!$page) throw new InvalidArgumentException('The log entry exceeds the display limit.');
            break;
        }
        $page[]=$event;
        $bytes+=$size;
        $index+=$backward ? -1 : 1;
    }
    if ($backward) $page=array_reverse($page);
    $start=$backward ? $boundary-count($page) : $boundary;
    $next=$start+count($page);
    return ['checklist'=>zfsas_operation_stages($tasks,$run['state'],$stage,$stageOffset),'runId'=>$id,'state'=>$run['state'],'problem'=>zfsas_operation_problem($tasks),'entries'=>$page,
        'previousOffset'=>$start>0?'before-'.$start:null,'nextOffset'=>$next<$total?$next:null,'total'=>$total,'scope'=>'job','historyNotice'=>'Runtime history is lost after reboot. Older attempts may not have recorded worker output or ZFS diagnostics.'];
}

function zfsas_replication_error_result(Throwable $error,string $outcome='validation_failure'): array
{
    return ['outcome'=>$outcome,'message'=>zfsas_diagnostic_text($error->getMessage()),
        'diagnostic'=>zfsas_diagnostic_text($error->diagnostic ?? ''),'exitCode'=>$error->getCode() ?: null];
}
