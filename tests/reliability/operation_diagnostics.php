<?php
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-state.php';
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/operation-diagnostics.php';
function check($ok,$why){if(!$ok)throw new RuntimeException($why);}
$root='/tmp/diagnostics-'.bin2hex(random_bytes(8));
$j=new ZfsasCoordinatorState($root);
$r=$j->submit('errors',['tasks'=>['success'=>['kind'=>'prepare'],'bad'=>['kind'=>'send','dataset'=>'tank/data','parameters'=>['replication'=>['sourceSnapshot'=>'tank/data@s','destination'=>'backup/data']]],'later'=>['kind'=>'finalize','dependencies'=>['bad']]]],time())['runId'];
$id=$r.':success';$token=$j->claim($id,1,time());$j->result($id,$token,['outcome'=>'success','message'=>'Verified expected receiver snapshot.'],1,time(),true);
$id=$r.':bad';$token=$j->claim($id,1,time());$j->result($id,$token,['outcome'=>'transient_failure','message'=>'Pipeline failed','exitCode'=>1,'diagnostic'=>'cannot receive: out of space'],1,time(),true);
$token=$j->claim($id,62,time());$j->result($id,$token,['outcome'=>'validation_failure','failureCode'=>'interrupted_receive','message'=>'An earlier transfer is unfinished.','recoveryRequired'=>true],62,time(),true);
mkdir($root.'/attempts/'.$token,0700,true);
file_put_contents($root.'/attempts/'.$token.'/output.log',"auto output password=hidden-secret\n");
$d=zfsas_operation_detail($j,$r);
check(str_contains(json_encode($d),'auto output') && !str_contains(json_encode($d),'hidden-secret'),'Attempt output missing or unredacted');
check($d['problem']['code']==='interrupted_receive','Failure was obscured by a successful task');
check($d['problem']['destination']==='backup/data','Failure has no destination');
check(count($d['entries'])===4,'Earlier attempt or blocked task was lost');
check(str_contains(json_encode($d),'out of space'),'Original ZFS error was overwritten');
check(!str_contains($d['problem']['summary'],'Verified'),'Success leaked into the failure headline');
check(str_contains(json_encode($d),'prerequisite'),'Blocked child lacks explanation');
$other=$j->submit('other',['tasks'=>['send'=>['kind'=>'send']]],time())['runId'];
check(!str_contains(json_encode(zfsas_operation_detail($j,$other)),'out of space'),'Different jobs share diagnostics');
check(!str_contains(json_encode(zfsas_operation_detail($j,$other)),'auto output'),'Another job leaked attempt output');
file_put_contents($root.'/attempts/'.$token.'/output.log',str_repeat('x',100000).'TAIL');
check(strlen($j->attemptOutput($token))<66000 && str_ends_with($j->attemptOutput($token),'TAIL'),'Attempt output is not bounded');
unlink($root.'/attempts/'.$token.'/output.log');
symlink('/etc/passwd',$root.'/attempts/'.$token.'/output.log');
check($j->attemptOutput($token)==='','Symlink output accepted');
unlink($root.'/attempts/'.$token.'/output.log');
$secret=zfsas_diagnostic_text("password=hunter2 receive_resume_token=raw-secret\nRun zfs send -t raw-secret\nAuthorization: Bearer private\n");
check(!preg_match('/hunter2|raw-secret|private/',$secret),'Diagnostic leaked secrets');
check(strlen(zfsas_diagnostic_text(str_repeat('x',10000)))===4096,'Unbounded diagnostic');
for($i=0;$i<350;$i++)$j->state['attempts']['fixture'.$i]=['taskId'=>$r.':bad','state'=>'stopped','createdAt'=>$i,'reportedResult'=>['outcome'=>'validation_failure','message'=>str_repeat('a',4000)]];
$d=zfsas_operation_detail($j,$r,-1);check(count($d['entries'])<=200&&strlen(json_encode($d))<131072,'History exceeds response bound');
check($d['previousOffset']!==null,'Large history lost pagination');
check(zfsas_operation_detail($j,$r,'latest')===$d && zfsas_operation_detail($j,$r,'-1')===$d,
    'Latest cursor changed over RPC');
check(zfsas_operation_detail($j,$r,'15')===zfsas_operation_detail($j,$r,15),'Numeric string is not a forward cursor');
foreach ([-2,'-2','before--1','before-latest','before-','before-123456789','15x'] as $invalid) {
    try { zfsas_operation_detail($j,$r,$invalid); throw new RuntimeException('Invalid cursor was accepted'); }
    catch (InvalidArgumentException $expected) {}
}
$ordered=[];
foreach ([-1,0] as $start) {
    $cursor=$start;
    $entries=[];
    do {
        $d=zfsas_operation_detail($j,$r,$cursor);
        check(count($d['entries'])>0 && count($d['entries'])<=200 && strlen(json_encode($d))<131072,
            'Unbounded or empty log page');
        $entries=$start===-1 ? array_merge($d['entries'],$entries) : array_merge($entries,$d['entries']);
        check(count($entries)<=$d['total'],'Overlapping log pages');
        $cursor=$d[$start===-1 ? 'previousOffset' : 'nextOffset'];
    } while ($cursor!==null);
    check(count($entries)===354 && count(array_unique(array_column($entries,'attemptId')))===353,
        'Paging skipped or repeated attempts');
    if ($start===-1) $ordered=$entries;
    else check($entries===$ordered,'Older and newer navigation disagree');
}
echo "PASS: byte-limited log pages traverse all entries in both directions\n";
echo "PASS: job-only diagnostics, original attempt retention, failure priority, dependency explanations, redaction and bounded history\n";
$oldResume = ['kind'=>'prepare','state'=>'failed','parameters'=>['inspection'=>['mode'=>'resume']],
    'result'=>['message'=>'Unable to measure the incremental stream size.']];
check(zfsas_operation_problem([$oldResume])['code']==='resume_estimate','Old resume failure lacks recovery guidance');
$oldResume['parameters']['inspection']['mode']='full';
check(zfsas_operation_problem([$oldResume])['code']!=='resume_estimate','Unrelated failure labeled as interrupted receive');
