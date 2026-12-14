<?php
// Disposable container only; can run with /boot mounted read-only.
if (!is_file('/.dockerenv')) { throw new RuntimeException('Requires disposable isolation.'); }
$plugin = realpath(__DIR__ . '/../../source/usr/local/emhttp/plugins/zfs.snapsync');
require $plugin . '/php/workspace-summary.php';
function check_ui($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
function ui_endpoint($name, $query = '', ?array $post = null) {
    global $plugin;
    $command = [PHP_BINARY, '-d', 'display_errors=stderr', '-r', '
        parse_str($argv[2], $_GET);
        $_SERVER["SCRIPT_FILENAME"]=$argv[1];
        if ($argv[3]!=="") {
            $GLOBALS["csrf_token"]="fixture";
            $_SERVER["REQUEST_METHOD"]="POST";
            parse_str($argv[3],$_POST);
        }
        require $argv[1];', $plugin . '/php/' . $name, $query, $post===null?'':http_build_query($post)];
    $proc = proc_open($command, [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($proc);
    check_ui($code === 0 && $error === '', $name . ': ' . $error);
    return $out;
}
function ui_json($name, $query = '', ?array $post = null) {
    $output = ui_endpoint($name, $query, $post);
    check_ui(preg_match('/ZFSAS_JSON_BEGIN\s*(.*?)\s*ZFSAS_JSON_END/s', $output, $match), 'Missing JSON: ' . $output);
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
}
foreach (['settings.php','send-settings.php','migrate-datasets.php','snapshot-manager-page.php'] as $page) {
    $html = ui_endpoint($page);
    check_ui(substr_count($html, '<h1>') === 1, 'Legacy entry must render one shell: ' . $page);
    check_ui(!str_contains($html, '<iframe'), 'Legacy iframe returned');
}
check_ui(str_contains(ui_endpoint('workspace.php', 'section=../../bad'), '<h1>Overview</h1>'), 'Unknown route must use Overview');
check_ui(str_contains(ui_endpoint('workspace.php', 'section=main'), 'id="zfsas_settings_form"'), 'Legacy main alias');
$summary = ui_json('workspace-summary.php');
check_ui($summary['ok'] && !$summary['sources']['coordinator']['available'], 'Unavailable coordinator must be explicit');
check_ui(!is_dir('/var/run/zfs-snapsync-coordinator'), 'Read-only summary started coordinator');
zfsas_ops_ensure_storage_dirs();
$job = ['JOB_ID'=>'ui-fixture','JOB_TYPE'=>'send','STATE'=>'failed','PARENT_RUN_ID'=>'parent','SCHEDULE_JOB_ID'=>'schedule','SOURCE_ROOT'=>'tank/source','DESTINATION_ROOT'=>'tank/target','LAST_ERROR'=>'Receiver unavailable','REQUESTED_AT'=>gmdate('c')];
zfsas_ops_write_job_file_unlocked(zfsas_ops_jobs_dir() . '/ui-fixture.job', $job);
@mkdir(zfsas_migrate_plugin_dir(), 0775, true);
file_put_contents(zfsas_migrate_status_file(), "STATE=\"migrating\"\nPID=\"99999999\"\nDATASET=\"tank/migrate\"\n");
$before = hash_file('sha256', zfsas_migrate_status_file());
$summary = ui_json('workspace-summary.php');
$operations = array_column($summary['operations'], null, 'id');
check_ui(isset($operations['replication:ui-fixture']), 'Replication missing');
check_ui($operations['replication:ui-fixture']['parentId'] === 'parent', 'Child relationship lost');
$legacyPath=zfsas_ops_jobs_dir().'/ui-fixture.job';
$evidence=file_get_contents($legacyPath);
$refused=ui_json('send-queue-action.php','',['action'=>'retry','job_id'=>'ui-fixture','csrf_token'=>'fixture']);
check_ui(!$refused['ok'] && str_contains($refused['error'],'legacy'), 'Legacy retry appeared to work. '.json_encode($refused));
check_ui(file_get_contents($legacyPath)===$evidence, 'Legacy retry changed recorded failure evidence');
$actions=$operations['replication:ui-fixture']['actions'];
check_ui(!in_array('retry',$actions,true) && in_array('clear_failed',$actions,true), 'Legacy history offered replay or lost the Clear action');
check_ui(str_contains($operations['replication:ui-fixture']['message'],'Receiver unavailable'), 'Legacy history lost the failure reason');
check_ui($operations['migration:current']['recoveryRequired'], 'Stale migration must need recovery');
$status = ui_json('migrate-datasets-status.php', 'mode=runtime&dataset=tank/migrate');
check_ui($status['status']['isStale'] && !isset($status['datasets']) && !isset($status['docker']), 'Runtime polling must not inspect inventories');
check_ui(hash_file('sha256', zfsas_migrate_status_file()) === $before, 'Status polling rewrote state');
file_put_contents(zfsas_migrate_status_file(), "STATE=\"recovering\"\nPID=\"99999999\"\n");
$recovery = array_column(ui_json('workspace-summary.php')['operations'], null, 'id')['migration:current'];
check_ui($recovery['recoveryRequired'] && $recovery['state'] === 'failed', 'Interrupted boot recovery missing from Activity');
file_put_contents(zfsas_migrate_status_file(), "STATE=\"failed\"\nPID=\"99999999\"\nDATASET=\"tank/migrate\"\nLAST_ERROR=\"preflight failed\"\n");
check_ui(!zfsas_migrate_wait_for_start('tank/migrate',99999999,$error) && $error==='preflight failed',
    'Startup mistook the worker failure for success');
file_put_contents(zfsas_migrate_status_file(), "STATE=\"complete\"\nPID=\"99999999\"\nDATASET=\"tank/migrate\"\n");
check_ui(zfsas_migrate_wait_for_start('tank/migrate',99999999,$error), 'Fast worker completion lost');
check_ui(!zfsas_migrate_wait_for_start('tank/other',99999999,$error), 'Unrelated status accepted as startup');
file_put_contents(zfsas_migrate_status_file(), "STATE=\"preparing\"\nPID=\"".getmypid()."\"\nDATASET=\"tank/migrate\"\n");
check_ui(zfsas_migrate_wait_for_start('tank/migrate',getmypid(),$error), 'Running worker not acknowledged');
unlink(zfsas_migrate_status_file());

$inventory = sys_get_temp_dir().'/migrate-preview-'.bin2hex(random_bytes(5));
mkdir($inventory,0700);
mkdir("$inventory/parent",0700);
foreach (['app','.zfs',"newline\n",str_repeat('x',250),'backups'] as $name) mkdir("$inventory/parent/$name");
$originalPath=getenv('PATH');
putenv("PATH=$inventory:$originalPath");
putenv("FIXTURE=$inventory");
file_put_contents("$inventory/zfs", <<<'BASH'
#!/bin/bash
case "$*" in
  *"value mountpoint"*) echo "$FIXTURE/parent" ;;
  *"value guid"*) echo 42 ;;
  *"name,mountpoint"*) printf 'tank/migrate\t%s\n' "$FIXTURE/parent" ;;
  *"list -H -r"*) printf 'tank/migrate\ntank/migrate/backups\n' ;;
  *) exit 91 ;;
esac
BASH);
file_put_contents("$inventory/du", <<<'BASH'
#!/bin/bash
echo "${@: -1}" >> "$FIXTURE/measured"
printf '8388608\t%s\n' "${@: -1}"
exit "${DU_EXIT:-0}"
BASH);
file_put_contents("$inventory/docker", "#!/bin/bash\n[[ \$1 == ps ]]\n");
foreach (['zfs','du','docker'] as $tool) chmod("$inventory/$tool",0700);
$review = ui_json('migrate-datasets-status.php','dataset=tank/migrate');
$folders = array_column($review['preview']['folders'],null,'name');
check_ui(!$review['previewError'] && isset($review['preview']['review']) && $review['preview']['eligibleCount']===1
    && $folders['app']['sizeBytes']===8589934592 && $review['preview']['eligibleBytes']===8589934592,
    'Large folder size or review membership incorrect');
check_ui(file_get_contents("$inventory/measured")==="$inventory/parent/app\n", 'Inspected an excluded dataset or unsafe folder');
putenv('DU_EXIT=1');
$partial = ui_json('migrate-datasets-status.php','dataset=tank/migrate');
check_ui($partial['previewError'] && !isset($partial['preview']['review']) && $partial['preview']['eligibleBytes']===null
    && array_column($partial['preview']['folders'],null,'name')['app']['sizeBytes']===null,
    'Failed du output accepted as a completed review');
putenv('DU_EXIT');
putenv('FIXTURE');
putenv("PATH=$originalPath");
echo "PASS: migration preview target checks, large and failed measurements, exact startup outcomes\n";
$checkpoint = '/boot/config/plugins/zfs.snapsync/dataset_migrator/recovery.env';
mkdir(dirname($checkpoint), 0700, true);
file_put_contents($checkpoint, 'legacy');
check_ui(ui_json('migrate-datasets-status.php', 'mode=runtime')['status']['recoveryPending'], 'Pending recovery invisible after RAM loss');
$recovery = array_column(ui_json('workspace-summary.php')['operations'], null, 'id')['migration:current'];
check_ui($recovery['recoveryRequired'] && $recovery['state']==='failed' && str_contains($recovery['message'],'pending'),
    'Recovery checkpoint after RAM loss did not surface in Activity');
check_ui(!zfsas_migrate_start('tank/migrate', '', $error) && str_contains($error, 'recovery is pending'), 'Start ignored pending recovery');
for ($i = 0; $i < 130; $i++) {
    $completed = array_merge($job, ['JOB_ID'=>'old-' . $i, 'STATE'=>'complete', 'REQUESTED_EPOCH'=>(string) (time() - $i)]);
    zfsas_ops_write_job_file_unlocked(zfsas_ops_jobs_dir() . '/old-' . $i . '.job', $completed);
}
$active = array_merge($job, ['JOB_ID'=>'active-old', 'STATE'=>'running', 'REQUESTED_EPOCH'=>'1']);
zfsas_ops_write_job_file_unlocked(zfsas_ops_jobs_dir() . '/active-old.job', $active);
$bounded = ui_json('workspace-summary.php');
check_ui(count($bounded['operations']) <= 120, 'Summary exceeded response bound');
check_ui(in_array('replication:active-old', array_column($bounded['operations'], 'id'), true), 'Old active work was hidden by completed records');
$unknown = ui_json('workspace-log.php', 'type=../../boot/config/super.dat');
check_ui(!$unknown['ok'], 'Log path allowlist bypass');
file_put_contents('/var/log/zfs_snapsync.last.log', str_repeat("bounded log\n", 10000));
$log = ui_json('workspace-log.php');
check_ui($log['ok'] && strlen($log['content']) <= 131072 && substr_count($log['content'], "\n") <= 200, 'Log response is not bounded');
echo "PASS: legacy routes, allowlisted shell/logs, unavailable sources, send identities, stale migration, read-only runtime polling and bounded logs\n";

foreach (['overview','automation','snapshots','replication','activity','settings','tools','help'] as $section) {
    $html=ui_endpoint('workspace.php','section='.$section);
    check_ui(preg_match('~<nav\b[^>]*id="workspace-navigation"[^>]*>(.*?)</nav>~s', $html, $navigation)
        && str_contains($navigation[1], 'href="/Settings/ZFSSnapSync?section=help"'), 'Help missing from navigation: ' . $section);
    check_ui(str_contains($html,'data-section="'.($section==='tools'?'settings':$section).'"'), 'Navigation selected wrong section: '.$section);
}
$source=file_get_contents($plugin.'/php/workspace-summary.php');
check_ui(!str_contains($source, "$"."replication ? '/Settings/ZFSSnapSync?section=activity'"), 'Replication workflow links back to Activity');
echo "PASS: primary workspace routes and replication workflow destination\n";
