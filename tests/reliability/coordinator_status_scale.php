<?php
if (!is_file('/.dockerenv')) exit(77);
require '/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-socket.php';
function check($ok,$why){if(!$ok)throw new RuntimeException($why);}
function rpc($action,$params=[]){
    $r=zfsas_coordinator_request(['action'=>$action]+$params);
    check($r['ok'],$r['error'] ?? 'Request failed');
    return $r['result'];
}
$dir='/boot/config/plugins/zfs.snapsync';mkdir($dir,0700,true);
file_put_contents($dir.'/zfs_snapsync.conf',"SCHEDULE_MODE=\"disabled\"\n");
$root='/tmp/zfs-snapsync-coordinator';
$j=new ZfsasCoordinatorState($root);
$now=time();$single=['tasks'=>['auto'=>['kind'=>'auto']]];
$active=$j->submit('old-active',$single,$now-200)['runId'];
for ($i=0;$i<121;$i++) $j->cancel($j->submit("history-$i",$single,$now-150+$i)['runId'],$now);
$tasks=[];
for ($i=0;$i<10000;$i++) $tasks["item-$i"]=['kind'=>'prepare','dataset'=>'tank/long-name-for-summary/data'.$i,'parameters'=>['phase'=>'replication_inspect']];
for ($i=0;$i<3;$i++) {
    $run=$j->submit("large-$i",['tasks'=>$tasks],$now+$i)['runId'];
    $j->cancel($run,$now);
}
unset($tasks);
function stateDigest(array $state): string {
    $hash=hash_init('sha256');
    foreach ($state as $key=>$values) {
        hash_update($hash,$key);
        foreach ((array)$values as $id=>$value) hash_update($hash,serialize([$id,$value]));
    }
    return hash_final($hash);
}
function verifyReplay($root,&$j,$message) {
    $digest=stateDigest($j->state);
    $j=null;
    check(stateDigest(ZfsasCoordinatorState::readCommitted($root))===$digest,$message);
    $j=new ZfsasCoordinatorState($root);
}
$j->checkpoint();
$task=$active.':auto';$gen=str_repeat('a',48);
$token=$j->claim($task,0,time(),$gen);
verifyReplay($root,$j,'Claim delta not replayable');
$j->started($task,$token,123,'123');
verifyReplay($root,$j,'Start delta not replayable');
$start=hrtime(true);
for ($seq=1;$seq<=20;++$seq) {
    $j->workerReport(['taskId'=>$task,'generation'=>$gen,'token'=>$token,'sequence'=>$seq,
        'type'=>'progress','payload'=>['phase'=>'fixture','percent'=>$seq]],$gen,$now);
}
$elapsed=(hrtime(true)-$start)/1e6;
clearstatcache();$bytes=filesize($root.'/journal.ndjson');
check($bytes<65536,'Progress delta grew with idle tasks');
verifyReplay($root,$j,'Progress delta not replayable');
printf("20 progress commits on 30k tasks in %.2f ms, %d bytes including start and claim, peak %d bytes including replay\n",$elapsed,$bytes,memory_get_peak_usage(true));
$j->stopped($token,$now,0);
$j->checkpoint();
unset($j,$tasks);
mkdir('/var/run/zfs-snapsync-coordinator',0700,true);
file_put_contents('/var/run/zfs-snapsync-coordinator/refresh.json','{}');
$daemon=proc_open([PHP_BINARY,'-d','memory_limit=128M','/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-daemon.php'],[1=>['file','/tmp/status.log','a'],2=>['file','/tmp/status.log','a']],$pipes);
try {
    for ($i=0;$i<100;$i++) {
        try {rpc('handshake');break;}catch(Throwable $e){usleep(50000);}
    }
    $slow=[];
    for ($i=0;$i<5;$i++) {
        $socket=stream_socket_client('unix:///var/run/zfs-snapsync-coordinator/control.sock');
        fwrite($socket,"{\"action\":\"status\"}\n");$slow[]=$socket;
    }
    $page=rpc('status');
    check($page['runs'][0]['id']===$active && $page['runs'][1]['tasksTruncated'],'Old active run or large history missing');
    check(strlen(json_encode($page))<524288,'Unbounded status');
    check(rpc('barrier')['barrier'],'Barrier unavailable');
    $page2=rpc('status',['scope'=>'history','before'=>$page['nextHistoryPage']]);
    check(!array_intersect(array_column($page['runs'],'id'),array_column($page2['runs'],'id')),'Duplicate status pages');
    require_once '/usr/local/emhttp/plugins/zfs.snapsync/php/workspace-summary.php';
    $summary=zfsas_workspace_summary();
    $ids=array_column($summary['operations'],'nativeId');
    check($summary['sources']['coordinator']['available'] && $summary['service']['refreshPending']
        && !empty($summary['service']['message']),'Incomplete lifecycle state disabled Activity');
    check(count($ids)===120 && count(array_unique($ids))===120 && $ids[0]===$active,
        'Activity truncated history at a status page or lost active work');
    $detail=rpc('operation_detail',['runId'=>$run,'stage'=>'inspect','stageOffset'=>9950,'offset'=>-1]);
    check(count($detail['checklist']['page']['rows'])===50 && $detail['checklist']['page']['total']===10000,
        'Last detail page missing under load');
    $older=rpc('operation_detail',['runId'=>$run,'offset'=>$detail['previousOffset']]);
    check($older['nextOffset']===10000-count($detail['entries']),'Earlier log page does not meet the latest page');
    check(rpc('cancel',['runId'=>$active])['cancellationCommitted'],'Could not cancel old operation');
    check(rpc('handshake')['capabilities']['boundedStatus']===1,'Service unavailable after cancel');
    echo "PASS: 30k tasks, 128 MiB, slow readers, older active work, paged history, barrier and cancel. Status bytes ".strlen(json_encode($page))."\n";
} finally {
    proc_terminate($daemon);proc_close($daemon);echo file_get_contents('/tmp/status.log');
}
