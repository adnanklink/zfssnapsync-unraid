<?php
require_once __DIR__.'/interruption-identity.php';
require_once __DIR__.'/private-storage.php';
require_once __DIR__ . "/coordinator-worker-state.php";
require_once __DIR__ . "/coordinator-pressure.php";
require_once __DIR__ . "/coordinator-journal.php";
require_once __DIR__ . "/coordinator-indexes.php";
require_once __DIR__ . "/coordinator-items.php";
require_once __DIR__ . "/coordinator-references.php";
require_once __DIR__ . "/coordinator-delete-authority.php";
require_once __DIR__ . "/coordinator-shared-cleanup.php";
require_once __DIR__ . "/coordinator-auto-mutations.php";
/** Single-writer, boot-local coordinator state. Never place this under /boot. */
final class ZfsasCoordinatorState
{
    use ZfsasCoordinatorPressure, ZfsasCoordinatorWorkerState, ZfsasCoordinatorJournal, ZfsasCoordinatorIndexes, ZfsasCoordinatorItems, ZfsasCoordinatorReferences, ZfsasCoordinatorDeleteAuthority, ZfsasCoordinatorSharedCleanup, ZfsasCoordinatorAutoMutations;
    private string $root;
    private $lock;
    public array $state;

    public function __construct(string $root)
    {
        if (!str_starts_with($root, '/tmp/') || is_link($root)) {
            throw new RuntimeException('Coordinator state must use a regular RAM directory under /tmp.');
        }
        zfsas_private_directory($root);
        $this->root = $root;
        $this->lock = zfsas_lock_file($root . '/owner.lock');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Coordinator already owns this journal.'); }
        $this->loadJournal();
        $this->rebuildIndexes();
    }

    /** Read only this journal's bounded attempt output; never use caller paths. */
    public function attemptOutput(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D',$token) || !isset($this->state['attempts'][$token])) { return ''; }
        $dir=$this->root.'/attempts/'.$token;$path=$dir.'/output.log';
        if (is_link($dir) || is_link($path) || !is_file($path)) { return ''; }
        $file=@fopen($path,'rb');if (!$file) { return ''; }
        $size=fstat($file)['size'];fseek($file,max(0,$size-12288));
        $text=stream_get_contents($file,12288);fclose($file);
        return ($size>12288 ? "[Latest 12 KiB of attempt output]\n" : '').($text===false?'':$text);
    }

    private static function identifier(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,160}$/D', $id)) { throw new InvalidArgumentException('Invalid operation identifier.'); }
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) { ksort($value, SORT_STRING); }
        foreach ($value as &$item) { if (is_array($item)) { $item = self::canonical($item); } }
        unset($item);
        return $value;
    }

    public function submit(string $command, array $spec, int $now): array
    {
        self::identifier($command);
        $fingerprint = hash('sha256', json_encode(self::canonical($spec), JSON_THROW_ON_ERROR));
        if (isset($this->state['commands'][$command])) {
            $existing = $this->state['commands'][$command];
            if (!hash_equals($existing['fingerprint'], $fingerprint)) { throw new InvalidArgumentException('Command ID already has different parameters.'); }
            return $existing;
        }
        $coordinationKey=$spec['coordinationKey'] ?? '';
        if ($coordinationKey!=='') {
            self::identifier($coordinationKey);
            foreach ($this->state['runs'] as $run) {
                if (($run['coordinationKey'] ?? $run['schedule'])===$coordinationKey && !self::terminal($run['state'])) {
                    $receipt=['runId'=>$run['id'],'blocked'=>'schedule_active'];
                    if (!empty($spec['manual'])) {
                        $receipt+=['commandId'=>$command,'fingerprint'=>$fingerprint,'context'=>$spec['receiptData'] ?? []];
                        $this->state['commands'][$command]=$receipt;
                        $this->commit();
                    }
                    return $receipt;
                }
            }
        }
        $schedule = $spec['schedule'] ?? '';
        if ($schedule !== '') {
            self::identifier($schedule);
            foreach ($this->state['runs'] as $run) {
                if ($run['schedule'] === $schedule && !self::terminal($run['state'])) {
                    return ['runId' => $run['id'], 'blocked' => 'schedule_active'];
                }
            }
            $occurrence = $spec['occurrence'] ?? null;
            if (!is_int($occurrence)) { throw new InvalidArgumentException('Scheduled runs require an occurrence.'); }
            if (($this->state['schedules'][$schedule]['accepted'] ?? PHP_INT_MIN) >= $occurrence) {
                return ['runId' => $this->state['schedules'][$schedule]['runId'] ?? null, 'blocked' => 'occurrence_accepted'];
            }
        }
        if (empty($spec['tasks']) || !is_array($spec['tasks'])) { throw new InvalidArgumentException('A run requires tasks.'); }
        if (isset($spec['receiptData']) && (!is_array($spec['receiptData']) || strlen(json_encode($spec['receiptData'],JSON_THROW_ON_ERROR)) > 4096)) { throw new InvalidArgumentException('Invalid receipt context.'); }
        $runId = 'run-' . bin2hex(random_bytes(12));
        $tasks = [];
        foreach ($spec['tasks'] as $name => $task) {
            self::identifier((string) $name);
            if (!is_array($task) || !in_array($task['kind'] ?? '', ['auto', 'send', 'prepare', 'delete', 'batch', 'finalize'], true)) {
                throw new InvalidArgumentException('Unsupported task kind.');
            }
            self::checkedItems($task);
            self::checkedReferences($task['references'] ?? []);
            $this->checkReferenceAdmission($task['references'] ?? []);
            $tasks[$name] = $task;
        }
        self::checkPlanReferenceConflicts($tasks);
        // Reject missing edges and cycles before accepting any execution authority.
        $visiting = []; $visited = [];
        $visit = static function ($name) use (&$visit, &$visiting, &$visited, $tasks) {
            if (isset($visited[$name])) { return; }
            if (isset($visiting[$name]) || !isset($tasks[$name])) { throw new InvalidArgumentException('Invalid task dependency graph.'); }
            $visiting[$name] = true;
            foreach ($tasks[$name]['dependencies'] ?? [] as $dependency) { $visit($dependency); }
            unset($visiting[$name]); $visited[$name] = true;
        };
        foreach (array_keys($tasks) as $name) { $visit($name); }
        $ids = array_map(fn($name) => $runId . ':' . $name, array_keys($tasks));
        foreach ($tasks as $name => $task) {
            $id = $runId . ':' . $name;
            $this->state['tasks'][$id] = ['id' => $id, 'runId' => $runId, 'kind' => $task['kind'],
                'parameters' => $task['parameters'] ?? [], 'dataset' => $task['dataset'] ?? '',
                'dependencies' => array_map(fn($dep) => $runId . ':' . $dep, $task['dependencies'] ?? []),
                'references' => $task['references'] ?? [], 'state' => 'queued', 'attemptCount' => 0,
                'attempt' => null, 'retryAt' => null, 'retryMonotonic' => null, 'blocked' => '', 'result' => null];
            if (isset($task['items'])) { $this->registerItems($id, $task['items']); }
            $this->registerReferences($id, $task['references'] ?? []);
        }
        $this->state['runs'][$runId] = ['id' => $runId, 'commandId' => $command, 'schedule' => $schedule, 'coordinationKey'=>$coordinationKey,
            'occurrence' => $spec['occurrence'] ?? null, 'revision' => $spec['revision'] ?? '',
            'manual' => (bool) ($spec['manual'] ?? false), 'createdAt' => $now, 'finishedAt' => null,
            'state' => 'queued', 'tasks' => $ids];
        $receipt = ['runId' => $runId, 'commandId' => $command, 'fingerprint' => $fingerprint];
        if (isset($spec['receiptData'])) { $receipt['context']=$spec['receiptData']; }
        $this->state['commands'][$command] = $receipt;
        if ($schedule !== '') { $this->state['schedules'][$schedule] = ['accepted' => $spec['occurrence'], 'runId' => $runId]; }
        $this->commit();
        return $receipt;
    }

    public static function terminal(string $state): bool { return in_array($state, ['complete', 'failed', 'canceled'], true); }

    /** Upgrade invalidates manual authority, but active ownership survives until stopped. */
    public function requireUpgradeReview(int $now): void
    {
        foreach ($this->state['runs'] as $run) {
            if (empty($run['upgradeReviewRequired']) || self::terminal($run['state'])) { continue; }
            foreach ($run['tasks'] as $id) {
                $task =& $this->state['tasks'][$id];
                if (self::terminal($task['state']) || in_array($task['state'], ['launching', 'running', 'stopping'], true)) { continue; }
                $task['state'] = 'failed'; $task['blocked'] = 'recovery_required';
                $task['result'] = ['outcome' => 'validation_failure', 'recoveryRequired' => true,
                    'message' => 'Coordinator ownership upgraded. Review and approve the remaining manual work again.'];
            }
            unset($task);
            $this->settle($run['id'], $now);
        }
    }

    /** Only untouched automatic work may adopt new settings without approval. */
    public function replanAuto(string $taskId, string $revision, array $parameters, int $now): bool
    {
        $task = $this->state['tasks'][$taskId] ?? null;
        if (!$task) { return false; }
        $run = $this->state['runs'][$task['runId']];
        if ($task['kind'] !== 'auto' || $run['manual'] || $run['schedule'] !== 'auto'
            || count($run['tasks']) !== 1 || $run['state'] !== 'queued'
            || $task['state'] !== 'queued' || $task['attempt'] !== null) { return false; }
        // Recovering an attempt is not evidence that its mutations never began.
        // This also protects journals written before replanning was introduced.
        foreach ($this->state['attempts'] as $attempt) {
            if ($attempt['taskId'] === $taskId) { return false; }
        }
        if ($revision === $run['revision']) { return true; }
        $this->state['runs'][$run['id']]['replannedFrom'] ??= $run['revision'];
        $this->state['runs'][$run['id']]['replannedAt'] = $now;
        $this->state['runs'][$run['id']]['revision'] = $revision;
        $this->state['tasks'][$taskId]['parameters'] = $parameters;
        // Command identity and occurrence acceptance do not change on replanning.
        $this->commit();
        return true;
    }

    public function deferAdmission(string $taskId, array $result, float $monotonic, int $now): void
    {
        if (($result['outcome'] ?? '') !== 'wait' || ($result['reason'] ?? '') !== 'dependency'
            || !in_array($taskId, $this->runnable($monotonic), true)) { throw new InvalidArgumentException('Invalid dependency admission wait.'); }
        $task =& $this->state['tasks'][$taskId];
        $task['state'] = 'waiting'; $task['blocked'] = 'dependency'; $task['result'] = $result;
        $task['retryAt'] = $now + 30; $task['retryMonotonic'] = $monotonic + 30;
        $this->commit();
    }

    /** Admission failures do not need a worker or a destructive validation retry. */
    public function rejectAdmission(string $taskId, array $result, float $monotonic, int $now): void
    {
        if (($result['outcome'] ?? '') !== 'validation_failure'
            || !in_array($taskId, $this->runnable($monotonic), true)) {
            throw new InvalidArgumentException('Only runnable work can fail admission validation.');
        }
        $task =& $this->state['tasks'][$taskId];
        $task['state'] = 'failed'; $task['result'] = $result;
        $task['blocked'] = $result['reason'] ?? '';
        $task['retryAt'] = null; $task['retryMonotonic'] = null;
        $this->finishSharedCleanup($taskId, $now);
        $this->settle($task['runId'], $now);
        $this->commit();
    }

    public function claim(string $taskId, float $monotonic, int $now, string $generation = ''): string
    {
        if (!in_array($taskId, $this->runnable($monotonic), true)) { throw new InvalidArgumentException('Task is not runnable.'); }
        if (!empty($this->state['tasks'][$taskId]['parameters']['remoteOwnership']) && $this->state['version']<5) {
            // Publish the old-reader rejection boundary before a remote grant.
            // Older executors cannot prove that an SSH receiver has stopped.
            $this->state['version']=5;$this->checkpoint();
        }
        $token = bin2hex(random_bytes(24));
        $task =& $this->state['tasks'][$taskId];
        $task['attempt'] = $token; $task['state'] = 'launching'; $task['blocked'] = '';
        $this->state['attempts'][$token] = ['token' => $token, 'taskId' => $taskId, 'state' => 'launching', 'pid' => null, 'start' => null, 'createdAt' => $now, 'generation' => $generation];
        $this->state['runs'][$task['runId']]['state'] = 'running';
        $this->publish(['runs'=>[$task['runId']],'tasks'=>[$taskId],'attempts'=>[$token]]);
        return $token;
    }

    public function owned(string $taskId, string $token): bool
    {
        $task = $this->state['tasks'][$taskId] ?? [];
        return isset($task['attempt']) && hash_equals($task['attempt'], $token)
            && in_array($task['state'], ['launching', 'running'], true)
            && ($this->state['runs'][$task['runId']]['state'] ?? '') !== 'canceling';
    }

    public function started(string $taskId, string $token, int $pid, string $start): bool
    {
        if (!$this->owned($taskId, $token) || $pid < 2 || !ctype_digit($start)) { return false; }
        $this->state['attempts'][$token]['pid'] = $pid;
        $this->state['attempts'][$token]['start'] = $start;
        $this->state['attempts'][$token]['state'] = 'running';
        $this->state['tasks'][$taskId]['state'] = 'running';
        $this->publish(['tasks'=>[$taskId],'attempts'=>[$token]]);
        return true;
    }

    public function result(string $taskId, string $token, array $result, float $monotonic, int $now, bool $stopped): bool
    {
        if (!$stopped || !$this->owned($taskId, $token)) { return false; }
        $result = $this->pressureOutcome($taskId, $result, $monotonic);
        $outcome = $result['outcome'] ?? '';
        if (!in_array($outcome, ['success', 'transient_failure', 'validation_failure', 'wait'], true)) { throw new InvalidArgumentException('Explicit task outcome required.'); }
        if ($outcome === 'wait' && !in_array($result['reason'] ?? '', ['dependency', 'resource', 'array', 'configuration', 'space'], true)) {
            throw new InvalidArgumentException('Explicit wait reason required.');
        }
        $this->recoverItems($taskId, $token, $now);
        if (isset($this->state['tasks'][$taskId]['items']) && $outcome !== 'transient_failure') { $result = $this->itemTaskOutcome($taskId); $outcome = $result['outcome']; }
        $task =& $this->state['tasks'][$taskId];
        $task['result'] = $result; $task['attempt'] = null;
        if(!empty($result['diagnostic']) && in_array($outcome,['transient_failure','validation_failure'],true))$task['lastDiagnostic']=['text'=>$result['diagnostic'],'at'=>$now];
        $this->state['attempts'][$token]['state'] = 'stopped';
        $this->state['attempts'][$token]['finishedAt']=$now;
        $this->state['attempts'][$token]['result']=$result;
        unset($this->state['attempts'][$token]['reportedResult']);
        if ($outcome === 'wait') {
            $reason = $result['reason'] ?? '';
            $task['state'] = 'waiting'; $task['blocked'] = $reason;
            $delay = max(1, min(30, (int) ($result['delay'] ?? 30)));
        } elseif ($outcome === 'success') {
            $task['state'] = 'complete'; $delay = 0;
        } else {
            $task['attemptCount']++;
            if ($outcome === 'transient_failure' && $task['attemptCount'] < 3) {
                $delay = [1 => 60, 2 => 300][$task['attemptCount']]; $task['state'] = 'retry_wait';
            } else { $task['state'] = 'failed'; $delay = 0; }
        }
        $task['retryAt'] = $delay ? $now + $delay : null;
        $task['retryMonotonic'] = $delay ? $monotonic + $delay : null;
        $this->finishSharedCleanup($taskId, $now);
        $this->settle($task['runId'], $now);
        $this->commit(); return true;
    }

    private function settle(string $runId, int $now): void
    {
        $run =& $this->state['runs'][$runId];
        $failed = false; $allComplete = true; $active = false;
        foreach ($run['tasks'] as $id) {
            if(!empty($this->state['tasks'][$id]['supersededBy']))continue;
            $state = $this->state['tasks'][$id]['state'] ?? 'missing';
            $failed = $failed || $state === 'failed';
            $allComplete = $allComplete && $state === 'complete';
            $active = $active || in_array($state, ['launching', 'running', 'stopping'], true);
            $physicalId=$this->state['tasks'][$id]['parameters']['cleanupTaskId'] ?? '';
            $physical=$this->state['tasks'][$physicalId] ?? null;
            if ($physical && ($physical['parameters']['cleanupSelected'] ?? '')===$id
                && in_array($physical['state'],['launching','running','stopping'],true)) { $active=true; }
        }
        if ($failed) {
            foreach ($run['tasks'] as $id) {
                if (in_array($this->state['tasks'][$id]['state'], ['queued', 'waiting', 'retry_wait'], true)) {
                    $this->state['tasks'][$id]['state'] = 'canceled';
                }
            }
        }
        if (!$active && ($failed || $allComplete)) {
            $run['state'] = $failed ? 'failed' : 'complete'; $run['finishedAt'] = $now;
            $origin=$this->state['tasks'][$runId.':prepare']['parameters'] ?? [];
            if (!$failed && ($origin['phase'] ?? '')==='replication_schedule' && ($origin['sourcePolicy']['keep'] ?? 0)>0
                && !isset($run['sourceCleanupRunId'])) { $run['sourceCleanupPending']=true; }
        }
    }

    /** Runs with exclusive execution authority inherited from this owner. */
    public function ownedRuns(string $runId): array
    {
        $owned = [];
        foreach ($this->state['tasks'] as $task) {
            if (($task['parameters']['ownerRunId'] ?? '') === $runId) { $owned[$task['runId']] = true; }
        }
        return array_keys($owned);
    }

    private function finishCancellation(string $runId, int $now): void
    {
        $run =& $this->state['runs'][$runId];
        if ($run['state'] !== 'canceling') { return; }
        foreach ($run['cleanupShutdown'] ?? [] as $token=>$_) {
            if (($this->state['attempts'][$token]['state'] ?? '') !== 'stopped') { return; }
        }
        foreach ($run['tasks'] as $id) {
            if (in_array($this->state['tasks'][$id]['state'], ['launching', 'running', 'stopping'], true)) { return; }
        }
        foreach ($this->ownedRuns($runId) as $id) {
            if (!self::terminal($this->state['runs'][$id]['state'])) { return; }
        }
        $run['state'] = 'canceled'; $run['finishedAt'] = $now;
        foreach ($run['tasks'] as $id) {
            $parent = $this->state['tasks'][$id]['parameters']['ownerRunId'] ?? '';
            if ($parent !== '' && isset($this->state['runs'][$parent])) { $this->finishCancellation($parent, $now); }
        }
    }

    // Persistent pause/cancel decisions must be synchronized by the caller first.
    public function cancel(string $runId, int $now): array
    {
        if (!isset($this->state['runs'][$runId])) { throw new InvalidArgumentException('Unknown run.'); }
        $run =& $this->state['runs'][$runId];
        if (self::terminal($run['state'])) { return []; }
        $run['state'] = 'canceling'; $tokens = [];
        foreach ($run['tasks'] as $id) {
            $task =& $this->state['tasks'][$id];
            foreach ($task['items'] ?? [] as $itemId) {
                if ($this->state['items'][$itemId]['state'] !== 'queued') { continue; }
                $this->state['items'][$itemId]['state'] = 'failed';
                $this->state['items'][$itemId]['finishedAt'] = $now;
                $this->state['items'][$itemId]['result'] = ['state'=>'failed',
                    'error'=>'Canceled before execution. Review a new selection to retry.'];
            }
            if (in_array($task['state'], ['launching', 'running', 'stopping'], true)) {
                if (($task['parameters']['phase'] ?? '') === 'replication_transfer') { $task['result']=['outcome'=>'validation_failure','recoveryRequired'=>true,'message'=>'Transfer canceled; explicit validated Retry is required for any interrupted receive.']; }
                $task['state'] = 'stopping'; $tokens[] = $task['attempt'];
            } elseif (!self::terminal($task['state'])) { $task['state'] = 'canceled'; }
            $tokens = array_merge($tokens, $this->revokeCleanupOwner($id, $now));
        }
        foreach ($this->ownedRuns($runId) as $child) { $tokens = array_merge($tokens, $this->cancel($child, $now)); }
        $this->finishCancellation($runId, $now);
        foreach ($run['tasks'] as $id) { $this->finishSharedCleanup($id,$now); }
        $this->commit(); return $tokens;
    }

    public function stopped(string $token, int $now, float $monotonic): void
    {
        if (!isset($this->state['attempts'][$token])) { throw new InvalidArgumentException('Unknown attempt.'); }
        $attempt =& $this->state['attempts'][$token];
        $task =& $this->state['tasks'][$attempt['taskId']];
        if ($task['attempt'] !== $token) { return; }
        $this->recoverItems($task['id'], $token, $now);
        $attempt['state'] = 'stopped'; $task['attempt'] = null;
        $run =& $this->state['runs'][$task['runId']];
        if ($run['state'] === 'canceling') {
            $task['state'] = 'canceled';
            $this->finishCancellation($run['id'], $now);
        } elseif (isset($task['parameters']['retirement']) || !empty($task['parameters']['individualMutations']) || isset($task['parameters']['autoMutation'])) {
            $task['state']='failed';$task['blocked']='recovery_required';
            $task['result']=['outcome'=>'validation_failure','recoveryRequired'=>true,
                'message'=>isset($task['parameters']['retirement']) ? 'Dataset cleanup stopped after interruption. Completed deletions remain; review the remaining snapshots before another cleanup.' : 'Automatic work stopped after interruption. Completed mutations are retained; review the remaining work before another run.'];
            $this->settle($run['id'],$now);
        } elseif (!empty($task['parameters']['remoteOwnership'])) {
            $task['state']='failed';$task['blocked']='recovery_required';
            $task['result']=['outcome'=>'validation_failure','recoveryRequired'=>true,
                'message'=>'Remote worker shutdown verified after interruption. Review the original receiver checkpoint before another transfer.'];
            $this->settle($run['id'],$now);
        } elseif (!empty($run['upgradeReviewRequired'])) {
            $task['state'] = 'failed'; $task['blocked'] = 'recovery_required';
            $task['result'] = ['outcome' => 'validation_failure', 'recoveryRequired' => true,
                'message' => 'Coordinator ownership upgraded. Worker shutdown verified; fresh approval is required.'];
            $this->settle($run['id'], $now);
        } else {
            $task['state'] = 'queued'; $task['retryAt'] = $now; $task['retryMonotonic'] = $monotonic;
        }
        $this->finishSharedCleanup($task['id'],$now);
        foreach ($task['parameters']['cleanupOwners'] ?? [] as $ownerId=>$_) {
            $ownerRun=$this->state['tasks'][$ownerId]['runId'] ?? null;
            if ($ownerRun) {
                if ($this->state['runs'][$ownerRun]['state']==='canceling') { $this->finishCancellation($ownerRun,$now); }
                elseif (!self::terminal($this->state['runs'][$ownerRun]['state'])) { $this->settle($ownerRun,$now); }
            }
        }
        $this->commit();
    }

    public function resolveReplicationRecovery(string $successor): void
    {
        $run=$this->state['runs'][$successor] ?? null;
        if (!$run || $run['state'] !== 'complete') { return; }
        $parameters=$this->state['tasks'][$successor.':prepare']['parameters'] ?? [];
        if (($parameters['phase'] ?? '')==='recovery_execute_start') {
            $reviewId=$parameters['reviewRunId'] ?? '';
            $originId=$parameters['originRunId'] ?? '';
            $prior=$this->state['runs'][$originId] ?? null;
            $scan=$this->state['tasks'][$reviewId.':prepare']['parameters'] ?? [];
            $origin=$this->state['tasks'][$originId.':prepare']['parameters'] ?? [];
            if (!$prior || !self::terminal($prior['state']) || ($scan['originRunId'] ?? '')!==$originId
                || ($this->state['runs'][$reviewId]['state'] ?? '')!=='complete'
                || ($origin['job']['id'] ?? null)!==($parameters['job']['id'] ?? '')
                || ($scan['job'] ?? null)!==$parameters['job']) return;
            $verified=[];$resumed=[];
            foreach ($run['tasks'] as $id) {
                $task=$this->state['tasks'][$id];$p=$task['parameters'];
                if (($p['phase'] ?? '')!=='replication_verify' || ($p['reviewRunId'] ?? '')!==$reviewId
                    || $task['state']!=='complete' || ($task['result']['outcome'] ?? '')!=='success') continue;
                $request=$p['replication'];$inspection=$p['inspection'];
                $source=explode('@',$request['sourceSnapshot'])[0];
                $verified[$source.'|'.$request['destination']]=$inspection;
                if ($inspection['mode']==='resume') {
                    if (empty($inspection['receiverEndpoint']) || empty($inspection['resumeHash']) || empty($inspection['destinationDatasetGuid'])) return;
                    $resumed[]=['source'=>$source,'destination'=>$request['destination']]+$inspection;
                }
            }
            $digest=$resumed?zfsas_interruption_digest($resumed):null;
            $changed=false;
            foreach ($prior['tasks'] as $id) {
                $task=$this->state['tasks'][$id];$p=$task['parameters'];$r=$task['result'] ?? [];
                if (isset($task['recoveryResolvedBy']) || (empty($r['recoveryRequired']) && empty($p['inspection']['resumeRequired']))) continue;
                if (isset($r['blockedDigest'])) {
                    if ($digest===null || !hash_equals($r['blockedDigest'],$digest)) continue;
                } else {
                    $old=$p['inspection'] ?? $r['inspection'] ?? [];
                    $source=$p['source'] ?? explode('@',$p['replication']['sourceSnapshot'] ?? '')[0];
                    $destination=$p['destination'] ?? $p['replication']['destination'] ?? '';
                    $current=$verified[$source.'|'.$destination] ?? null;
                    if (!$current) continue;
                    foreach (['receiverEndpoint','sourceDatasetGuid','destinationDatasetGuid'] as $field) {
                        if (!isset($old[$field]) || $old[$field]!==($current[$field] ?? null)) continue 2;
                    }
                    if (!empty($old['resumeRequired'])) {
                        if (!isset($old['resumeHash']) || $old['resumeHash']!==($current['resumeHash'] ?? null)) continue;
                    } elseif (!isset($old['sourceSnapshot'],$old['sourceGuid'])
                        || $old['sourceSnapshot']!==$current['sourceSnapshot'] || $old['sourceGuid']!==$current['sourceGuid']) continue;
                }
                $this->state['tasks'][$id]['recoveryResolvedBy']=$successor;
                $changed=true;
            }
            if ($changed) $this->commit();
            return;
        }
        $original=$parameters['retryOf'] ?? ''; $prior=$this->state['runs'][$original] ?? null;
        if (!$prior || !self::terminal($prior['state']) || isset($prior['recoveryResolvedBy'])) { return; }
        $old=$this->state['tasks'][$original.':prepare']['parameters']['replication'] ?? [];
        foreach (['sourceSnapshot','sourceGuid','destination'] as $field) {
            if (!isset($old[$field]) || $old[$field] !== ($parameters['replication'][$field] ?? null)) { throw new InvalidArgumentException('Recovery successor has a different selection.'); }
        }
        $priorParameters=$this->state['tasks'][$original.':prepare']['parameters'];
        if (($old['purpose'] ?? 'backup')!==($parameters['replication']['purpose'] ?? 'backup')
            || ($old['transport'] ?? 'local')!==($parameters['replication']['transport'] ?? 'local')
            || ($priorParameters['sourceDatasetGuid'] ?? null)!==($parameters['sourceDatasetGuid'] ?? '')) return;
        $this->state['runs'][$original]['recoveryResolvedBy']=$successor;
        $this->commit();
    }

    public function runRequiresReview(string $runId): bool
    {
        if (isset($this->state['runs'][$runId]['recoveryResolvedBy'])) { return false; }
        $run=$this->state['runs'][$runId];
        if (($this->state['tasks'][$runId.':prepare']['parameters']['phase'] ?? '')==='recovery_scan') {
            return !self::terminal($run['state']) || ($run['state']==='complete' && time()<($run['finishedAt'] ?? 0)+300);
        }
        foreach ($this->state['runs'][$runId]['tasks'] as $id) {
            $task = $this->state['tasks'][$id];
            if (isset($task['recoveryResolvedBy']) || !empty($task['supersededBy'])) { continue; }
            if (!empty($task['parameters']['inspection']['resumeRequired']) && $task['state']!=='complete') { return true; }
            if (!empty($task['result']['recoveryRequired']) || $task['blocked'] === 'recovery_required') { return true; }
            foreach ($task['items'] ?? [] as $itemId) {
                if (!empty($this->state['items'][$itemId]['result']['recoveryRequired'])) { return true; }
            }
        }
        return false;
    }

    public function prune(int $now): void
    {
        $terminal = array_filter($this->state['runs'], fn($run) => self::terminal($run['state']));
        uasort($terminal, fn($a, $b) => $b['finishedAt'] <=> $a['finishedAt']);
        $changed = false; $count = 0;$neededReviews=[];$neededCleanupOwners=[];
        foreach (array_keys($this->sharedCleanupTasks) as $taskId) {
            foreach ($this->state['tasks'][$taskId]['parameters']['cleanupOwners'] as $ownerId=>$_) {
                $ownerRun=$this->state['tasks'][$ownerId]['runId'] ?? null;
                if ($ownerRun) { $neededCleanupOwners[$ownerRun]=true; }
                $approvalRun=$this->state['tasks'][$ownerId]['parameters']['ownerRunId'] ?? '';
                if ($approvalRun!=='') { $neededCleanupOwners[$approvalRun]=true; }
            }
        }
        foreach($this->state['tasks'] as $consumer){
            $review=$consumer['parameters']['reviewRunId'] ?? null;
            if(!$review)continue;
            $owner=$this->state['runs'][$consumer['runId']] ?? null;
            if($owner && (!self::terminal($owner['state']) || $this->runRequiresReview($owner['id'])))$neededReviews[$review]=true;
        }
        $owned=null;
        foreach ($terminal as $id => $run) {
            if ($this->runRequiresReview($id) || !empty($run['sourceCleanupPending'])) { continue; }
            $cleanup=$this->state['runs'][$run['sourceCleanupRunId'] ?? ''] ?? null;
            if ($cleanup && !self::terminal($cleanup['state'])) { continue; }
            // A child deletion result remains evidence for its unfinished owner.
            foreach ($run['tasks'] as $taskId) {
                foreach ($this->state['tasks'][$taskId]['parameters']['cleanupOwners'] ?? [] as $ownerTaskId=>$_) {
                    $sharedOwner=$this->state['runs'][$this->state['tasks'][$ownerTaskId]['runId'] ?? ''] ?? null;
                    if ($sharedOwner && (!self::terminal($sharedOwner['state']) || $this->runRequiresReview($sharedOwner['id']))) { continue 3; }
                }
                $ownerId = $this->state['tasks'][$taskId]['parameters']['ownerRunId'] ?? '';
                if ($ownerId !== '' && isset($this->state['runs'][$ownerId])
                    && (!self::terminal($this->state['runs'][$ownerId]['state']) || $this->runRequiresReview($ownerId))) { continue 2; }
            }
            if(isset($neededReviews[$id]) || isset($neededCleanupOwners[$id]))continue;
            if (++$count <= 1000 && $run['finishedAt'] >= $now - 30 * 86400) { continue; }
            if ($owned===null) {
                $owned=[];
                foreach (['attempts','plans','references'] as $collection) {
                    foreach ($this->state[$collection] as $key=>$row) {
                        if (isset($row['taskId'])) $owned[$row['taskId']][$collection][]=$key;
                    }
                }
            }
            foreach ($run['tasks'] as $task) {
                foreach ($owned[$task] ?? [] as $collection=>$keys) {
                    foreach ($keys as $key) unset($this->state[$collection][$key]);
                }
                foreach ($this->state['tasks'][$task]['items'] ?? [] as $itemId) unset($this->state['items'][$itemId]);
                unset($this->state['tasks'][$task]);
            }
            // Keep compact command receipts for idempotency for this entire boot.
            unset($this->state['runs'][$id]); $changed = true;
        }
        if ($changed) { $this->commit(); }
    }
}
