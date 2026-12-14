<?php
if (!is_file('/.dockerenv')) { throw new RuntimeException('Requires disposable container.'); }
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-lifecycle.php';
function check($ok,$why){if(!$ok)throw new RuntimeException($why);}
function blocked($root, string $reason='worker process group'){
 try{zfsas_lifecycle_idle($root);}
 catch(RuntimeException $e){check(str_contains($e->getMessage(),$reason),$e->getMessage());return;}
 throw new RuntimeException('Unverified process group accepted');
}
$root='/tmp/lifecycle-ownership-'.bin2hex(random_bytes(8));mkdir($root,0700,true);mkdir($root.'/attempts/test',0700,true);
file_put_contents($root.'/worker.sh',"#!/bin/bash\necho \$BASHPID > \"\$1/leader\"\nsleep 60 &\necho \$! > \"\$1/child\"\nwait\n");
$proc=proc_open(['setsid','bash',$root.'/worker.sh',$root],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes);
$leader=null;$child=null;
try{
 for($i=0;$i<100&&!is_file($root.'/child');$i++)usleep(20000);
 $pid=(int)file_get_contents($root.'/leader');$leader=ZfsasCoordinatorExecutor::identity($pid);$child=(int)file_get_contents($root.'/child');
 check($leader['pid']===$leader['group'],'Fixture lacks own process group');
 check(zfsas_ops_ensure_storage_dirs(),'Cannot initialize legacy jobs');
 $legacy=zfsas_ops_jobs_dir().'/lifecycle.job';
 check(zfsas_ops_write_job_file_unlocked($legacy,['JOB_TYPE'=>'send','JOB_ID'=>'lifecycle','STATE'=>'running',
     'WORKER_PGID'=>(string)$pid,'WORKER_START'=>$leader['start']]),'Could not publish legacy owner');
 $before=file_get_contents($legacy);
 blocked($root,'legacy pipeline');
 check(file_get_contents($legacy)===$before && posix_kill($pid,0) && posix_kill($child,0),'Idle check changed legacy work');
 file_put_contents($root.'/attempts/test/owner.json',json_encode($leader));
 blocked($root);check(posix_kill($pid,0)&&posix_kill($child,0),'Idle check killed active work');
 posix_kill($pid,9);proc_close($proc);$proc=null;usleep(50000);
 blocked($root);check(posix_kill($child,0),'Idle check killed orphan pipeline child');
 unlink($root.'/attempts/test/owner.json');
 blocked($root,'legacy pipeline');
 check(posix_kill($child,0),'Installer signaled a legacy worker');
 posix_kill($child,9);usleep(50000);zfsas_lifecycle_idle($root);
 check(file_get_contents($legacy)===$before,'Installer discarded legacy job evidence');
 unlink($legacy);
 $identity=ZfsasCoordinatorExecutor::identity(getmypid());$identity['start']='0';file_put_contents($root.'/attempts/test/owner.json',json_encode($identity));blocked($root);
 unlink($root.'/attempts/test/owner.json');
 $journal=new ZfsasCoordinatorState($root);$receipt=$journal->submit('queued',['tasks'=>['send'=>['kind'=>'send']]],time());unset($journal);
 $before=ZfsasCoordinatorState::readCommitted($root);zfsas_lifecycle_idle($root);check(ZfsasCoordinatorState::readCommitted($root)===$before,'Idle inspection changed queued work or receipts');
 $journal=new ZfsasCoordinatorState($root);
 $remote=$journal->submit('remote-unverified',['tasks'=>['send'=>['kind'=>'send','parameters'=>['remoteOwnership'=>true]]]],time())['runId'].':send';
 $token=$journal->claim($remote,1,time(),'fixture');$journal->started($remote,$token,999999999,'1');unset($journal);
 blocked($root,'Receiver shutdown is unverified');
 $before=ZfsasCoordinatorState::readCommitted($root);zfsas_lifecycle_idle($root,false,true);
 check(ZfsasCoordinatorState::readCommitted($root)===$before,'Recovery startup inspection changed captured ownership');
 try {zfsas_lifecycle_idle($root,true,true);throw new LogicException('Settled refresh accepted unverified receiver');}catch(RuntimeException $e){}
 echo "PASS: complete process groups, surviving pipeline children, reused identity rejection, no worker signals, queued journal preserved\n";
}finally{if($proc){proc_terminate($proc,9);proc_close($proc);}if($leader)foreach(ZfsasCoordinatorExecutor::members($leader['pid'],$leader['start'])??[] as $member)posix_kill($member['pid'],9);}
