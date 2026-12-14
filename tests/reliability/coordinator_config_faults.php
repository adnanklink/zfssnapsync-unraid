<?php
if (!is_file('/.dockerenv')) exit(77);
require '/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-socket.php';
function check($ok,$why){if(!$ok)throw new RuntimeException($why);}
function rpc($action,$extra=[]){
    $r=zfsas_coordinator_request(['action'=>$action]+$extra);
    check($r['ok'],$r['error'] ?? 'RPC failed');
    return $r['result'];
}
$dir='/boot/config/plugins/zfs.snapsync'; mkdir($dir,0700,true);
$send=$dir.'/zfs_send.conf';$auto=$dir.'/zfs_snapsync.conf';
$job='abcdef123456|tank/data|backup/data|6h|0G|0|local';
file_put_contents($send,"SEND_JOBS=\"$job\"\nSEND_SCHEDULE_SPECS=\"{\"\nSEND_MAX_PARALLEL=999\n");
file_put_contents($auto,"SCHEDULE_SPEC=\"{\"\n");
$root='/tmp/zfs-snapsync-coordinator';
$j=new ZfsasCoordinatorState($root);
$run=$j->submit('pending',['tasks'=>['auto'=>['kind'=>'auto']]],time())['runId'];
unset($j);
// Hold worker launches still, allowing real tick, command and cancellation paths.
mkdir('/var/run/zfs-snapsync-coordinator',0700,true);
file_put_contents('/var/run/zfs-snapsync-coordinator/refresh.json','{}');
$daemon=proc_open([PHP_BINARY,'/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-daemon.php'],
    [1=>['file','/tmp/config.log','a'],2=>['file','/tmp/config.log','a']],$pipes);
try {
    for ($i=0;$i<100;$i++) {
        try { rpc('handshake');break; } catch(Throwable $e) { usleep(30000); }
    }
    $status=rpc('status');
    check(isset($status['scheduleErrors']['auto'],$status['scheduleErrors']['replication']) && count($status['runs'])===1,'Corruption was hidden or admitted work');
    file_put_contents($dir.'/.settings-transaction.json','{');
    check(!zfsas_coordinator_request(['action'=>'reload'])['ok'],'Corrupt transaction accepted');
    check(rpc('status')['configRevision']==='unavailable','Status used stale policy');
    mkdir($dir.'/send-control/paused',0700,true);
    chmod($dir.'/send-control/paused',0777);
    check(!zfsas_coordinator_request(['action'=>'cancel','runId'=>$run])['ok'],'Untrusted pause directory accepted');
    check(!zfsas_coordinator_request(['action'=>'resume'])['ok'],'Untrusted resume path accepted');
    check(rpc('status')['runs'][0]['state']==='queued','Failed pause canceled active work or stopped daemon');
    chmod($dir.'/send-control/paused',0700);
    check(rpc('cancel',['runId'=>$run])['cancellationCommitted'],'Cancellation unavailable during repair');
    unlink($dir.'/.settings-transaction.json');
    rename($send,$send.'.real');
    symlink($send.'.real',$send);
    check(!zfsas_coordinator_request(['action'=>'reload'])['ok'] && rpc('status')['configRevision']==='unavailable','Symlink settings gained authority');
    unlink($send);
    mkdir($send);
    check(!zfsas_coordinator_request(['action'=>'reload'])['ok'] && rpc('status')['configRevision']==='unavailable','Unreadable settings became defaults');
    rmdir($send);
    rename($send.'.real',$send);
    file_put_contents($auto,"SCHEDULE_MODE=\"disabled\"\n");
    file_put_contents($send,"SEND_JOBS=\"$job\"\nSEND_CLEANUP_POLICIES=\"{\"\n");
    rpc('reload');
    check(isset(rpc('status')['scheduleErrors']['replication']),'Malformed policy hidden');
    file_put_contents($auto,"SCHEDULE_MODE=\"disabled\"\nKEEP_ALL_FOR_DAYS=08x\n");
    foreach (['SEND_MAX_PARALLEL=999','SEND_PREP_EXTRA_WORKERS=999','SEND_KEEP_ALL_FOR_DAYS=invalid',
              'SEND_KEEP_DAILY_UNTIL_DAYS=10','SEND_KEEP_WEEKLY_UNTIL_DAYS=18446744073709551617'] as $i=>$bad) {
        file_put_contents($send,"SEND_JOBS=\"$job\"\n$bad\n");
        rpc('reload');
        $status=rpc('status');
        check(count($status['runs'])===1 && isset($status['scheduleErrors']['auto'],$status['scheduleErrors']['replication']),
            "Invalid settings admitted work or were hidden for $bad");
        $manual=rpc('replication_now',['commandId'=>"invalid-$i"]);
        check(($manual['runs']['abcdef123456']['blocked'] ?? '')==='configuration',"Manual trigger bypassed $bad");
        check(rpc('barrier')['barrier'],'Control unavailable with invalid settings');
    }
    file_put_contents($auto,"SCHEDULE_MODE=\"disabled\"\nKEEP_ALL_FOR_DAYS=08\n");
    file_put_contents($send,"SEND_JOBS=\"$job\"\nSEND_MAX_PARALLEL=08\nSEND_KEEP_ALL_FOR_DAYS=010\n");
    rpc('reload');rpc('reload');
    $status=rpc('status');
    check(!$status['scheduleErrors'] && count($status['runs'])===2,'Repair failed or recreated occurrence');
    check(count(array_filter($status['runs'],fn($r)=>$r['schedule']==='abcdef123456'))===1,'Expected exactly one accepted occurrence');
    echo "PASS: daemon startup and reload, malformed schedules, worker limits, retention, policies, transaction, cancellation and repair without duplicate work\n";
} finally {
    proc_terminate($daemon); proc_close($daemon);
    echo file_get_contents('/tmp/config.log');
}
