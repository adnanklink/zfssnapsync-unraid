<?php
require_once __DIR__.'/workspace-operation.php';
require_once __DIR__.'/operation-diagnostics.php';

/** Reduce one graph before encoding any response. Never return execution authority. */
function zfsas_run_summary(ZfsasCoordinatorState $journal,array $run): array
{
    $originParameters=$journal->state['tasks'][$run['id'].':prepare']['parameters'] ?? [];
    $run['recoveryReview']=($originParameters['phase'] ?? '')==='recovery_scan';
    $run['scheduleId']=$originParameters['job']['id'] ?? null;
    $run['canReviewRecovery']=!$run['recoveryReview'] && isset($originParameters['job']) && in_array($run['state'],['failed','canceled'],true);
    $run['canRetry'] = $run['manual'] && in_array($run['state'],['failed','canceled'],true) && !empty($journal->state['tasks'][$run['id'].':prepare']['parameters']['replication']);
    $run['nativeReplication']=isset($journal->state['tasks'][$run['id'].':prepare']['parameters']['replication']) || !empty($journal->state['tasks'][$run['id'].':prepare']['parameters']['nativeSchedule']);
    $run['sourceCleanup']=['deleted'=>0,'skipped'=>0,'protected'=>0,'deferred'=>0,'protectedReasons'=>[],'skippedReasons'=>[]];
    $run['cleanup'] = ['policy'=>'retention_only','deleted'=>0,'skipped'=>0,'phase'=>'','currentSnapshot'=>null,'requiredBytes'=>null,'availableBytes'=>null,'stopReason'=>''];
    $run['retirement']=false; $run['kinds'] = []; $run['taskStatus'] = []; $run['blockedReasons'] = []; $run['nextRetry'] = null; $run['recoveryRequired'] = false;
    $run['taskCount']=count($run['tasks']);
    $tasks=[]; $sample=[]; $active=[]; $failed=[];
    foreach ($run['tasks'] as $id) {
        $task = $journal->state['tasks'][$id];
        if (!empty($task['supersededBy'])) { continue; }
        if(str_starts_with($task['parameters']['phase'] ?? '', 'retirement_'))$run['retirement']=true;
        if (($task['parameters']['phase'] ?? '')==='source_retention_review') { $run['sourceReview']=true; }
        if (str_starts_with($task['parameters']['phase'] ?? '', 'source_retention_')) {
            foreach ($task['sourceResults'] ?? [] as $item) {
                $run['sourceCleanup'][$item['state']==='completed'?'deleted':'skipped']++;
                if ($item['state']==='skipped') { $run['sourceCleanup']['skippedReasons'][$item['message']]=($run['sourceCleanup']['skippedReasons'][$item['message']] ?? 0)+1; }
            }
            foreach ($task['result']['summary']['reasons'] ?? [] as $reason=>$count) { $run['sourceCleanup']['protectedReasons'][$reason]=($run['sourceCleanup']['protectedReasons'][$reason] ?? 0)+$count; }
            if (!empty($task['result']['referenceSkipped'])) { $run['sourceCleanup']['skippedReasons']['active or recovery reference']=($run['sourceCleanup']['skippedReasons']['active or recovery reference'] ?? 0)+$task['result']['referenceSkipped']; }
            $run['sourceCleanup']['skipped']+=(int)($task['result']['referenceSkipped'] ?? 0);
            $run['sourceCleanup']['protected']+=(int)($task['result']['summary']['protected'] ?? 0);
            $run['sourceCleanup']['deferred']+=(int)($task['result']['skippedDataset'] ?? 0);
        }
        if (isset($task['parameters']['cleanupPolicy']['mode'])) { $run['cleanup']['policy']=$task['parameters']['cleanupPolicy']['mode']; }
        if (isset($task['parameters']['pressure'])) {
            if ($task['state']==='complete') { $run['cleanup'][($task['result']['itemState'] ?? '')==='completed'?'deleted':'skipped']++; }
            else if (!ZfsasCoordinatorState::terminal($task['state'])) { $run['cleanup']['currentSnapshot']=$task['parameters']['deleteJob']['SNAPSHOT']; $run['cleanup']['phase']='anchor_deletion'; }
        }
        if (($task['parameters']['phase'] ?? '')==='replication_space') {
            foreach (['requiredBytes','availableBytes'] as $field) { if (isset($task['result'][$field])) { $run['cleanup'][$field]=$task['result'][$field]; } }
            if ($task['state']==='failed') { $run['cleanup']['stopReason']=$task['result']['message'] ?? ''; }
        }
        $tasks[]=$task;
        $run['kinds'][$task['kind']]=$task['kind'];
        if (isset($task['result']['coverage'])) $run['coverage']=$task['result']['coverage'];
        if (count($sample)<24) $sample[$id]=$task;
        if ($task['state']==='failed' && count($failed)<4) $failed[$id]=$task;
        if (in_array($task['state'],['running','stopping','launching','waiting','retry_wait'],true) && count($active)<16) $active[$id]=$task;
        if ($task['blocked'] !== '') $run['blockedReasons'][$task['blocked']]=$task['blocked'];
        if ($task['retryAt'] !== null) { $run['nextRetry'] = min($run['nextRetry'] ?? PHP_INT_MAX, $task['retryAt']); }
        $run['recoveryRequired'] = $run['recoveryRequired'] || $task['blocked'] === 'recovery_required' || !empty($task['result']['recoveryRequired']);
    }
    $run['recoveryRequired']=$journal->runRequiresReview($run['id']);
    if (isset($run['recoveryResolvedBy'])) { $run['canRetry']=false; }
    // Compatibility sample only. Exact stage pages come from operation_detail.
    if (count($tasks)>24) $sample=array_slice($active+$failed+$sample,0,24,true);
    $run['tasks']=[];
    $remaining=24576;
    foreach ($sample as $id=>$task) {
        $row=array_intersect_key($task,array_flip(['id','kind','dataset','state','attemptCount','retryAt','blocked','progress','progressAt']));
        $row['phase']=$task['parameters']['phase'] ?? $task['kind'];
        $row['dependencies']=array_slice($task['dependencies'],0,8);
        $row['result']=isset($task['result']) ? array_intersect_key($task['result'],array_flip([
            'outcome','reason','message','coverage','availableBytes','requiredBytes','itemState','recoveryRequired'])) : null;
        foreach (['progress','result'] as $key) {
            if (isset($row[$key]['message'])) $row[$key]['message']=zfsas_diagnostic_text($row[$key]['message'],512);
        }
        $remaining-=strlen(json_encode($row,JSON_THROW_ON_ERROR));
        if ($remaining<0) break;
        $run['tasks'][]=$id;
        $run['taskStatus'][]=$row;
    }
    $run['tasksTruncated']=count($tasks)>count($run['taskStatus']);
    foreach (['protectedReasons','skippedReasons'] as $field) {
        $run['sourceCleanup'][$field]=array_slice($run['sourceCleanup'][$field],0,8,true);
    }
    $run['cleanup']['stopReason']=zfsas_diagnostic_text($run['cleanup']['stopReason'],512);
    $run['failureResolved'] = zfsas_failure_resolved($run, $tasks);
    if ($run['failureResolved']) { $run['canRetry'] = $run['canReviewRecovery'] = false; }
    $run['problem']=zfsas_operation_problem($tasks);
    $run['kinds'] = array_values(array_unique($run['kinds']));
    $run['blockedReasons'] = array_values(array_unique($run['blockedReasons']));
    // Activity displays the redacted diagnostic returned by zfsas_operation_problem.
    // Its 4 KiB limit is included in the encoded page budget below.
    return $run;
}

function zfsas_status_page(ZfsasCoordinatorState $journal,array $request): array
{
    $failures=($request['failureReview'] ?? false)===true;
    $scope=$failures?'failures':($request['scope'] ?? 'recent');
    $before=$request['before'] ?? null;
    if (!in_array($scope,['recent','active','history','failures'],true)
        || ($before!==null && (!is_array($before) || !array_is_list($before) || count($before)!==2
        || !is_int($before[0]) || !is_string($before[1])))) throw new InvalidArgumentException('Invalid status cursor.');
    $groups=['active'=>[], 'history'=>[], 'failures'=>[]];
    foreach ($journal->state['runs'] as $run) {
        if (isset($request['runId']) && $request['runId']!==$run['id']) continue;
        $cursor=[$run['createdAt'],$run['id']];
        if ($before!==null && $cursor >= $before) continue;
        $group=ZfsasCoordinatorState::terminal($run['state'])?'history':'active';
        if ($failures) {
            if ($run['state']!=='failed' && !$journal->runRequiresReview($run['id'])) continue;
            $group='failures';
        }
        $groups[$group][]=$cursor;
    }
    $rows=[]; $bytes=0; $next=['active'=>null,'history'=>null,'failures'=>null];
    foreach ($scope==='recent'?['active','history']:[$scope] as $group) {
        rsort($groups[$group]);
        $last=null;
        foreach ($groups[$group] as $cursor) {
            if (count($rows)>=40 || $bytes>=393216) {
                $next[$group]=$last ?? [PHP_INT_MAX,''];
                break;
            }
            $row=zfsas_run_summary($journal,$journal->state['runs'][$cursor[1]]);
            $last=$cursor;
            if ($failures) $row=zfsas_workspace_operation($row);
            if ($row===null) continue;
            $bytes+=strlen(json_encode($row,JSON_THROW_ON_ERROR));
            $rows[]=$row;
        }
    }
    return $failures ? ['failureRows'=>$rows,'nextFailurePage'=>$next['failures']]
        : ['runs'=>$rows,'nextActivePage'=>$next['active'],'nextHistoryPage'=>$next['history']];
}
