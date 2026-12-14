<?php
// Use the real worker, RPC socket and journal. The only simulated operation is ZFS.
if (!is_file('/.dockerenv')) { throw new RuntimeException('Use the disposable test container.'); }
$base = realpath(__DIR__ . '/../../source/usr/local/emhttp/plugins/zfs.snapsync/php');
require $base . '/snapshot-manager-helpers.php';
require $base . '/coordinator-socket.php';
require $base . '/coordinator-batch.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
$root = '/tmp/batch-item-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
file_put_contents($root . '/zfs', <<<'STUB'
#!/usr/bin/env php
<?php
if ($argv[1] === 'list') {
    echo "tank/data@before\t1700000000\t0\t0\t0\t42\t2\t-\n";
    exit;
}
require '/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-state.php';
$state = ZfsasCoordinatorState::readCommitted(__DIR__ . '/journal');
$attempt = $state['attempts'][getenv('ZFSAS_ATTEMPT_TOKEN')];
$item = $state['items'][$attempt['activeItem']];
if ($item['state'] !== 'running' || $item['spec']['snapshot'] !== $argv[2]) {
    throw new RuntimeException('ZFS reached without committed start for this snapshot');
}
file_put_contents(__DIR__ . '/actions', $argv[1] . ' ' . $argv[2] . "\n", FILE_APPEND);
if ($argv[1] === 'rollback') { posix_kill($attempt['pid'], 9); }
STUB);
chmod($root . '/zfs', 0755);
putenv('PATH=' . $root . ':' . getenv('PATH'));

function attempt(ZfsasCoordinatorState $journal, string $task, bool $breakIntent): string
{
    global $base, $root;
    $token = $journal->claim($task, 1, time(), 'test');
    $path = $root . '/journal/journal.ndjson';
    $fault = false;
    $deadline = hrtime(true) / 1e9 + 10;
    $server = new ZfsasCoordinatorSocket('/var/run/zfs-snapsync-coordinator/control.sock',
        function($request) use ($journal, $breakIntent, &$fault, $path) {
            check($request['action'] === 'worker_report', 'Unexpected request');
            if (!$breakIntent || $request['type'] !== 'item_start') {
                return $journal->workerReport($request, 'test', time());
            }
            // Force a real append error at the intent boundary. Check the exact
            // filesystem failure, then let the server stop without acknowledging.
            rename($path, $path . '.saved');
            mkdir($path);
            set_error_handler(function($level, $message) use (&$fault, $path) {
                if ($level !== E_WARNING || !str_contains($message, "fopen($path)") || !str_contains($message, 'Is a directory')) {
                    throw new ErrorException($message);
                }
                $fault = true;
                return true;
            });
            try { return $journal->workerReport($request, 'test', time()); }
            finally { restore_error_handler(); rmdir($path); rename($path . '.saved', $path); }
        },
        function($now) use (&$server, &$process, &$status, $deadline) {
            check($now < $deadline, 'Worker failed to exit');
            $status = proc_get_status($process);
            if (!$status['running']) { $server->stop(); }
            return $now + 0.01;
        });
    $process = proc_open([PHP_BINARY, $base . '/coordinator-batch-worker.php'],
        [0=>['file','/dev/null','r'], 1=>['file',$root.'/out','w'], 2=>['file',$root.'/err','w']], $pipes, null,
        ['ZFSAS_TASK_ID'=>$task, 'ZFSAS_ATTEMPT_TOKEN'=>$token, 'ZFSAS_COORDINATOR_GENERATION'=>'test'] + getenv());
    $pid = proc_get_status($process)['pid'];
    check($journal->started($task, $token, $pid, '123'), 'Worker start failed');
    try { $server->serve(); }
    catch (RuntimeException $error) {
        if (!$fault || $error->getMessage() !== 'Cannot append RAM journal.') { throw $error; }
    } finally {
        $server = null;
        $code = proc_close($process);
    }
    $err = file_get_contents($root . '/err');
    if ($breakIntent) {
        check($fault && $code === 1 && str_contains($err, 'disconnected before acknowledgement'), 'Uncommitted start did not stop worker ' . $err);
    } elseif ($journal->state['tasks'][$task]['parameters']['batch']['action'] === 'rollback') {
        check($status['signaled'] && $status['termsig'] === 9, 'Worker survived simulated rollback ' . $err);
    } else {
        check($status['exitcode'] === 0 && $err === '', 'Worker failed ' . $err);
    }
    return $token;
}

foreach (['completed', 'interrupted', 'unpublished'] as $case) {
    $journal = new ZfsasCoordinatorState($root . '/journal');
    $rollback = $case === 'interrupted';
    $batch = zfsas_sm_new_batch('tank/data', $rollback ? 'rollback' : 'take_snapshot');
    $batch['state'] = 'queued'; $batch['approvedAt'] = time();
    $snapshot = $rollback ? 'tank/data@before' : 'tank/data@' . $case;
    $guid = $rollback ? '42' : '';
    $item = ['snapshot'=>$snapshot, 'identity'=>$snapshot . '#' . $guid, 'guid'=>$guid, 'candidate'=>true, 'state'=>'queued'];
    $receipt = $journal->submit($case, ['manual'=>true, 'tasks'=>['items'=>[
        'kind'=>'batch', 'dataset'=>'tank/data', 'items'=>[$item], 'parameters'=>['batch'=>$batch, 'token'=>$batch['token']],
    ]]], time());
    $task = $receipt['runId'] . ':items';
    $token = attempt($journal, $task, $case === 'unpublished');
    unset($journal);
    $journal = new ZfsasCoordinatorState($root . '/journal');
    $id = $task . ':item:0';
    $expected = match ($case) { 'completed'=>'completed', 'interrupted'=>'running', 'unpublished'=>'queued' };
    check($journal->state['items'][$id]['state'] === $expected, 'Lost committed item state ' . $case);
    $journal->stopped($token, time(), 2);
    check(zfsas_coordinator_project_batch($journal, $task), 'Could not publish recovered batch');
    $path = zfsas_sm_batch_path($batch['token']);
    $status = zfsas_sm_batch_payload(zfsas_sm_read_json_file($path));
    check($status['recoveryRequired'] === $rollback && $status['counts'][$rollback ? 'failed' : $expected] === 1, 'Incorrect review status');
    $next = $journal->claim($task, 2, time(), 'test');
    $journal->started($task, $next, 123, '123');
    $grant = $journal->workerReport(['taskId'=>$task,'token'=>$next,'generation'=>'test','sequence'=>1,
        'type'=>'item_chunk','payload'=>[]], 'test', time());
    check(array_column($grant['items'], 'id') === ($case === 'unpublished' ? [$id] : []), 'Reissued a completed or ambiguous item');
    $journal->stopped($next, time(), 3);
    unlink($path); unlink($path . '.lock');
    unset($journal);
}
check(file($root . '/actions', FILE_IGNORE_NEW_LINES) === ['snapshot tank/data@completed', 'rollback tank/data@before'],
    'Unexpected mutation or failed intent allowed execution');
foreach (glob($root . '/journal/*') as $file) { unlink($file); }
rmdir($root . '/journal');
foreach (glob($root . '/*') as $file) { unlink($file); }
rmdir($root);
echo "PASS: real worker intent and result publication, SIGKILL during rollback, no replay, failed journal append stops execution\n";
