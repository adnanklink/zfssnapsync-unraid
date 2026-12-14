<?php
require_once __DIR__.'/coordinator-socket.php';

// The archive contains one fixed-schema document. Never copy an input string,
// log line, filename, label, command error or coordinator message into it.
function zfsas_diagnostics_files(string $path): ?array
{
    if (!is_dir($path) || is_link($path) || realpath($path)!==$path || !is_readable($path)) return null;
    $count=0; $bytes=0; $scanned=0;
    foreach (new DirectoryIterator($path) as $entry) {
        if ($entry->isDot()) continue;
        if (++$scanned>10000) break;
        if ($entry->isLink() || !$entry->isFile()) continue;
        ++$count;
        $bytes+=$entry->getSize();
    }
    return ['files'=>$count,'bytes'=>$bytes,'truncated'=>$scanned>10000];
}

function zfsas_diagnostics_text(string $path): string
{
    if (!is_file($path) || is_link($path) || !is_readable($path)) return '';
    return (string)file_get_contents($path,false,null,0,65536);
}

function zfsas_diagnostics_auto(): array
{
    $summary=zfsas_diagnostics_text('/var/log/zfs_snapsync.last.log');
    $counts=[];
    foreach (['configured'=>'Datasets configured','active'=>'Datasets active this run',
        'missing'=>'Configured datasets skipped because missing','failed'=>'Inventory failures',
        'deferred'=>'Deferred creations','unresolved'=>'Datasets left below target because reclaim is blocked'] as $key=>$label) {
        $counts[$key]=preg_match('/^'.$label.': ([0-9]{1,10})$/m',$summary,$match)?(int)$match[1]:null;
    }
    $counts['result']=preg_match('/^Result: Success$/m',$summary)?'success':
        (preg_match('/^Result: Partial coverage$/m',$summary)?'partial':
        (preg_match('/^Result: Failed \(exit code [0-9]+\)$/m',$summary)?'failed':'unknown'));
    return $counts;
}

function zfsas_diagnostics_coordinator(): array
{
    try {
        $reply=zfsas_coordinator_request(['action'=>'status'],'/var/run/zfs-snapsync-coordinator/control.sock',1);
    } catch (RuntimeException $error) {
        return ['available'=>false];
    }
    if (empty($reply['ok'])) return ['available'=>false];
    $status=$reply['result'];
    $states=array_fill_keys(['queued','running','waiting','canceling','complete','failed','canceled','other'],0);
    foreach ($status['runs'] ?? [] as $row) {
        $state=$row['state'] ?? 'other';
        ++$states[isset($states[$state])?$state:'other'];
    }
    return ['available'=>true,'recentStates'=>$states,'scheduleErrors'=>count($status['scheduleErrors'] ?? []),
        'more'=>isset($status['nextActivePage']) || isset($status['nextHistoryPage'])];
}

function zfsas_diagnostics_storage(): ?array
{
    // Stream the inventory into fixed counters. A timeout or command failure
    // invalidates the entire result, even when some lines were returned.
    $cmd=<<<'SH'
timeout -k 1 5 zfs list -H -t filesystem,volume,snapshot -o type | awk '
    $1=="filesystem"{f++} $1=="volume"{v++} $1=="snapshot"{s++}
    END {printf "%d %d %d\n",f,v,s}'
SH;
    $out=[]; $status=1;
    exec('/bin/bash -o pipefail -c '.escapeshellarg($cmd).' 2>/dev/null',$out,$status);
    if ($status!==0 || !preg_match('/^([0-9]+) ([0-9]+) ([0-9]+)$/D',$out[0] ?? '',$m)) return null;
    return ['filesystems'=>(int)$m[1],'volumes'=>(int)$m[2],'snapshots'=>(int)$m[3]];
}

function zfsas_diagnostics_archive(string $directory,string $path,string $content): void
{
    if (class_exists(ZipArchive::class)) {
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true ||
            !$zip->addFromString('summary.json',$content) || !$zip->close()) throw new RuntimeException('Archive failed.');
    } elseif (class_exists(PharData::class)) {
        $zip=new PharData($path);
        $zip->addFromString('summary.json',$content);
        unset($zip);
    } else {
        if (file_put_contents($directory.'/summary.json',$content)!==strlen($content)) throw new RuntimeException('Cannot write summary.');
        exec('cd '.escapeshellarg($directory).' && zip -q -X diagnostics.zip summary.json 2>/dev/null',$output,$exit);
        if ($exit!==0) throw new RuntimeException('Archive failed.');
    }
}

$directory=sys_get_temp_dir().'/snapsync-export-'.bin2hex(random_bytes(16));
if (!mkdir($directory,0700)) { http_response_code(500); exit; }
$path=$directory.'/diagnostics.zip';
try {
    $ops='/tmp/zfs-snapsync-ops';
    $manifest=zfsas_diagnostics_text('/boot/config/plugins/zfs.snapsync.plg');
    $unraid=zfsas_diagnostics_text('/etc/unraid-version');
    $summary=['schema'=>1,'php'=>PHP_VERSION_ID,
        'plugin'=>preg_match('/<PLUGIN\b[^>]*\bversion="([0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]{2})"/',$manifest,$m)?$m[1]:null,
        'unraid'=>preg_match('/^version="?([0-9]{1,2}\.[0-9]{1,2}\.[0-9]{1,2})"?$/m',$unraid,$m)?$m[1]:null,
        'coordinator'=>zfsas_diagnostics_coordinator(),'auto'=>zfsas_diagnostics_auto(),
        'jobs'=>zfsas_diagnostics_files($ops.'/jobs'),'status'=>zfsas_diagnostics_files($ops.'/status'),
        'queue'=>zfsas_diagnostics_files($ops.'/runtime_queue'),
        'failedLogs'=>zfsas_diagnostics_files('/var/log/zfs-snapsync-failed-sends'),'storage'=>zfsas_diagnostics_storage()];
    zfsas_diagnostics_archive($directory,$path,json_encode($summary,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n");
    if (!is_file($path) || !filesize($path)) throw new RuntimeException('Archive missing.');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="zfs_snapsync_diagnostics.zip"');
    header('Content-Length: '.filesize($path));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch (Throwable $error) {
    http_response_code(500);
    echo 'Unable to create the diagnostics archive. Check temporary storage and ZIP support.';
} finally {
    foreach ([$path,$directory.'/summary.json'] as $file) if (is_file($file)) unlink($file);
    rmdir($directory);
}
