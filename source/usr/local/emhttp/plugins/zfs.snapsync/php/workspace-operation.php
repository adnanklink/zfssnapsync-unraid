<?php
require_once __DIR__.'/transfer-progress.php';

/** Project the same Activity row for recent history and paged failure review. */
function zfsas_workspace_operation(array $run): ?array
{
    $terminal = ['complete', 'completed', 'failed', 'canceled', 'skipped', 'recorded'];
    if (!empty($run['sourceReview']) || !empty($run['recoveryReview'])) { return null; }
    $sourceCleanup=!empty($run['sourceCleanupOf']);
    $kinds = $run['kinds'] ?? [];
    $replication = in_array('send',$kinds,true) || in_array('prepare',$kinds,true) || in_array('finalize',$kinds,true);
    if (!in_array('auto', $kinds, true) && !in_array('batch', $kinds, true) && !$replication && empty($run['retirement'])) { return null; }
    $auto = in_array('auto', $kinds, true) && empty($run['nativeReplication']);
    // Auto creation uses finalize and retirement inspection uses prepare.
    // Route the whole operation by its owner, regardless of the sampled steps.
    $type = match (true) {
        !empty($run['retirement']) => 'retirement',
        $auto => 'auto',
        $replication => 'replication',
        default => 'batch',
    };
    [$title, $section, $logType] = match ($type) {
        'retirement' => ['Dataset retirement', 'snapshots', 'coordinator'],
        'auto' => ['Automatic snapshots', 'automation', 'auto'],
        'replication' => [$sourceCleanup ? 'Source cleanup' : 'Replication', 'replication', 'replication'],
        'batch' => ['Snapshot batch', 'snapshots', 'batch'],
    };
    $display = zfsas_run_progress($run, time());
    $details = $display['messages']; $datasets = []; $resultMessages = [];
    $progress = $display['percent']; $phase = $display['phase'];
    foreach ($run['taskStatus'] ?? [] as $task) {
        if (!empty($task['dataset'])) { $datasets[] = $task['dataset']; }
        if (!empty($task['result']['message'])) { $resultMessages[] = $task['result']['message']; }
    }
    if (!$details) { $details = $run['state']==='failed' ? [$run['problem']['summary'] ?? 'A required step failed. Open job details for the cause.'] : $resultMessages; }
    $coverage=$run['coverage'] ?? null;
    if ($coverage && $run['state']==='failed' && $coverage['created']+$coverage['already']>0) {
        $display['stateLabel']='Partial coverage';
    }
    if ($sourceCleanup) { $c=$run['sourceCleanup'];array_unshift($details,sprintf('Source cleanup: %d deleted, %d skipped, %d protected, %d datasets deferred.',$c['deleted'],$c['skipped'],$c['protected'],$c['deferred'])); }
    return ['id' => 'coordinator:' . $run['id'], 'nativeId' => $run['id'], 'coordinator'=>true,'manual'=>$run['manual'] ?? false,'type' => $type,
        'title' => $title, 'source' => implode(', ', array_unique($datasets)),
        'coverage'=>$coverage, 'failureResolved'=>!empty($run['failureResolved']), 'problem'=>$run['problem'] ?? null, 'destination' => $run['problem']['destination'] ?? '', 'state' => $run['state'], 'stateLabel'=>$display['stateLabel'] ?? null, 'message' => implode(' ', array_unique($details)),
        'sourceCleanup'=>$run['sourceCleanup'] ?? null,'sourceCleanupRunId'=>$run['sourceCleanupRunId'] ?? null,'sourceCleanupOf'=>$run['sourceCleanupOf'] ?? null,
        'cleanup'=>$run['cleanup'] ?? null, 'createdAt' => $run['createdAt'], 'finishedAt' => $run['finishedAt'], 'progress' => in_array($run['state'], $terminal, true) ? null : $progress,
        'phase' => in_array($run['state'], $terminal, true) ? '' : ($phase ?: (implode(', ', $run['blockedReasons'] ?? []) ?: 'Queued')),
        'blocked' => $run['blockedReasons'] ?? [], 'retryAt' => $run['nextRetry'] ?? null,
        'recoveryRequired' => $run['recoveryRequired'] ?? false,
        'attentionVersion'=>hash('sha256',json_encode(array_map(static fn($task)=>[$task['id'],$task['attemptCount'] ?? 0,$task['state'],$task['result'] ?? null],$run['taskStatus'] ?? []),JSON_THROW_ON_ERROR)),
        'scheduleId'=>$run['scheduleId'] ?? null, 'actions' => !in_array($run['state'], array_merge($terminal, ['canceling']), true) ? ['cancel'] : (!empty($run['canReviewRecovery']) ? ['review_recovery'] : (!empty($run['canRetry']) ? ['retry'] : [])),
        'url' => '/Settings/ZFSSnapSync?section=' . $section, 'logType' => $logType];
}
