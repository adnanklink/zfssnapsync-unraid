<?php
if (!is_file('/.dockerenv')) { throw new RuntimeException('Use the disposable test container.'); }
$base = realpath(__DIR__ . '/../../source/usr/local/emhttp/plugins/zfs.snapsync/php');
if (isset($argv[1])) {
    $GLOBALS['csrf_token'] = 'fixture';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = json_decode($argv[1], true, 32, JSON_THROW_ON_ERROR) + ['csrf_token'=>'fixture', 'dataset'=>'tank/data'];
    $route = in_array($_POST['action'], ['take_snapshot', 'hold', 'release'], true) ? 'action' : 'batch';
    require $base . '/snapshot-manager-' . $route . '.php';
    exit;
}
require $base . '/coordinator-client.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function post(string $action, array $data, bool $success = true): array
{
    $process = proc_open([PHP_BINARY, __FILE__, json_encode(['action'=>$action] + $data, JSON_THROW_ON_ERROR)],
        [1=>['pipe','w'], 2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process) === 0 && $err === '' && preg_match('/ZFSAS_JSON_BEGIN(.*?)ZFSAS_JSON_END/s', $out, $m),
        'Invalid endpoint response ' . $out . $err);
    $response = json_decode($m[1], true, 32, JSON_THROW_ON_ERROR);
    check($response['ok'] === $success, $action . ' returned ' . $out);
    return $response;
}
function submit(array $review): array
{
    $target = ['token'=>$review['token']];
    $submitted = post('submit', $target);
    check(!empty($submitted['runId']), 'Expected a coordinator receipt');
    $deadline = microtime(true) + 15;
    do {
        usleep(50000);
        $result = post('status', $target);
        if ($result['state'] === 'complete') { return $result; }
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No terminal projection ' . json_encode($result) . file_get_contents('/tmp/actions/daemon.log'));
}
$root = '/tmp/actions';
mkdir($root);
$config = '/boot/config/plugins/zfs.snapsync';
mkdir($config, 0755, true);
file_put_contents($config . '/zfs_snapsync.conf', "PREFIX=\"auto-\"\nSCHEDULE_MODE=\"disabled\"\n");
file_put_contents($config . '/zfs_send.conf', "SEND_SNAPSHOT_PREFIX=\"send-\"\n");
file_put_contents($root . '/zfs', <<<'PY'
#!/usr/bin/python3
from pathlib import Path
import sys
root = Path('/tmp/actions')
cmd, target = sys.argv[1], sys.argv[-1]
names = ['query-error', 'wrong-name', 'wrong-guid', 'missing', 'extra-row', 'wrong-hold', 'released', 'held', 'duplicate-tag']
if (root / 'created').exists():
    names.append('create')
if cmd == 'list':
    for guid, name in enumerate(names, 1):
        snapshot = 'tank/data@' + name
        live = target == snapshot
        if not live and target != 'tank/data':
            continue
        count = int(name not in ['held', 'create'])
        if live:
            if name == 'missing':
                continue
            if name == 'wrong-name':
                snapshot = 'tank/data@different'
            if name == 'wrong-guid':
                guid += 1000
            if name in ['held', 'released']:
                count = 1 - count
            if name == 'duplicate-tag':
                count = 2
        for _ in range(2 if live and name == 'extra-row' else 1):
            print(snapshot, 1700000000, 0, 0, count, guid, guid, '-', sep='\t')
elif cmd == 'holds':
    for name in sys.argv[3:]:
        if len(sys.argv) == 4:
            if name.endswith('@query-error'):
                sys.exit(1)
            if name.endswith('@wrong-hold'):
                name = 'tank/data@different'
            if name.endswith('@duplicate-tag'):
                print(name, 'external', 'time', sep='\t')
                print(name, 'external', 'time', sep='\t')
                continue
        print(name, 'snapsync-manual', 'time', sep='\t')
elif cmd in ('hold', 'release', 'snapshot', 'rollback', 'destroy'):
    with open(root / 'mutations', 'a') as log:
        log.write(cmd + ' ' + target + '\n')
    if cmd != 'snapshot' or target != 'tank/data@create' or (root / 'fail').exists():
        sys.exit('injected failure')
    (root / 'created').touch()
else:
    sys.exit('unexpected ZFS operation')
PY);
chmod($root . '/zfs', 0755);
putenv('PATH=' . $root . ':' . getenv('PATH'));
$daemon = proc_open([PHP_BINARY, $base . '/coordinator-daemon.php'],
    [0=>['file','/dev/null','r'], 1=>['file',$root.'/daemon.log','a'], 2=>['file',$root.'/daemon.log','a']], $pipes);
try {
    $ready = false;
    for ($i=0; !$ready && $i<100; $i++) {
        usleep(50000);
        try { $ready = zfsas_coordinator_request(['action'=>'status'])['ok']; } catch (RuntimeException $startup) {}
    }
    check($ready, 'Daemon failed to start ' . file_get_contents($root . '/daemon.log'));
    touch($root . '/fail');
    $review = post('take_snapshot', ['snapshot_name'=>'create']);
    check($review['eligible'] === 1 && $review['state'] === 'review' && !file_exists($root . '/mutations'), 'Preview created a snapshot');
    $failed = submit($review);
    check($failed['counts']['failed'] === 1 && str_contains($failed['items'][0]['error'], 'injected failure'), 'Failure was lost');
    unlink($root . '/fail');
    $original = ['token'=>$review['token']];
    $retry = post('retry', $original);
    check($retry['state'] === 'review' && $retry['eligible'] === 1 && $retry['token'] !== $review['token']
        && $retry['items'] === $review['items'] && !$retry['runId'], 'Retry did not offer a fresh creation review');
    check(count(file($root . '/mutations')) === 1, 'Retry bypassed approval');
    touch($root . '/created');
    check(str_contains(post('retry', $original, false)['error'], 'already exists'), 'Name conflict accepted');
    post('take_snapshot', ['snapshot_name'=>'create'], false);
    check(submit($retry)['counts']['skipped'] === 1, 'Did not recheck the name at execution');
    unlink($root . '/created');
    $completed = submit(post('retry', $original));
    check($completed['counts']['completed'] === 1, 'Reviewed retry failed');
    post('retry', ['token'=>$completed['token']], false);
    check(post('submit', ['token'=>$completed['token']])['runId'] === $completed['runId'], 'Replay changed the run');
    check(post('status', $original)['counts']['failed'] === 1, 'Retry overwrote the original failure');

    $names = ['query-error', 'wrong-name', 'wrong-guid', 'missing', 'extra-row', 'wrong-hold', 'released', 'duplicate-tag'];
    $release = post('release', ['snapshots'=>array_map(fn($name) => 'tank/data@' . $name, $names)]);
    check($release['eligible'] === count($names), 'Initial hold evidence was incomplete');
    $items = array_column(submit($release)['items'], null, 'snapshot');
    foreach ($names as $name) {
        $item = $items['tank/data@' . $name];
        $expected = match ($name) { 'released'=>'completed', 'wrong-guid'=>'skipped', default=>'failed' };
        check($item['state'] === $expected && ($expected === 'completed' || !empty($item['error'])), json_encode($item));
    }
    $hold = post('hold', ['snapshots'=>['tank/data@held']]);
    check($hold['eligible'] === 1 && submit($hold)['counts']['completed'] === 1, 'Verified existing hold was not idempotent');
    check(file($root . '/mutations', FILE_IGNORE_NEW_LINES) === array_fill(0, 2, 'snapshot tank/data@create'),
        'Unexpected mutation after conflict, incomplete metadata or replay');
    echo "PASS: failed creation review, fresh approval, name conflicts, no replay, exact live identity and verified hold idempotence\n";
} finally {
    proc_terminate($daemon, 9); proc_close($daemon);
}
