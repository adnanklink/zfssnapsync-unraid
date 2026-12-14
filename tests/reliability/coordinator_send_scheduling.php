<?php
if (!is_file('/.dockerenv')) { throw new RuntimeException('Requires disposable container.'); }
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/send-queue-helpers.php';
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-state.php';
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-scheduled-replication.php';
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/coordinator-send-scheduling.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$root='/tmp/snapsync-send-timing-'.bin2hex(random_bytes(6));
try {
 $j=new ZfsasCoordinatorState($root);$cache=[];$id='abcdef123456';
 $send=zfsas_send_defaults();$send['SEND_JOBS']="$id|tank/data|backup/data|6h|0G|0|local";
 $send['SEND_SCHEDULE_SPECS']=json_encode([$id=>['version'=>1,'kind'=>'interval','seconds'=>21600,'anchor'=>1000]]);
 $config=['send'=>$send,'auto'=>['PREFIX'=>'snapsync-auto-'],'timezone'=>new DateTimeZone('UTC'),'revision'=>str_repeat('a',64),'rawSend'=>'fixture'];
 $job=zfsas_send_parse_jobs($send['SEND_JOBS'])[0];
 check(zfsas_coordinator_send_tick($j,$config,1000,$cache)===22600 && !$j->state['runs'],'Ran on Save');
 $manual=zfsas_coordinator_submit_schedule($j,$job,$config,2000,true,'manual-one');
 check(zfsas_coordinator_submit_schedule($j,$job,$config,2001,true,'manual-one')===$manual,'Duplicate command created another run');
 zfsas_coordinator_send_tick($j,$config,22600,$cache);
 check(count($j->state['runs'])===1 && !isset($j->state['schedules'][$id]),'Scheduled run overlapped Run Now or consumed occurrence');
 $j->cancel($manual['runId'],22601);
 zfsas_coordinator_send_tick($j,$config,22601,$cache);
 check(count($j->state['runs'])===2 && $j->state['schedules'][$id]['accepted']===22600,'Due occurrence not admitted after Run Now');
 $run=$j->state['schedules'][$id]['runId'];$task=$run.':prepare';
 $j->rejectAdmission($task,['outcome'=>'validation_failure','message'=>'fixture'],0,22602);
 zfsas_coordinator_send_tick($j,$config,22603,$cache);check(count($j->state['runs'])===2,'Failed occurrence recreated');
 // Compact the failed occurrence and restart. Acceptance survives even if
 // the display history and in-memory calendar cache are both gone.
 $j->prune(22603 + 31 * 86400);
 unset($j);
 $j=new ZfsasCoordinatorState($root);$cache=[];
 check(!isset($j->state['runs'][$run]) && $j->state['schedules'][$id]['accepted']===22600,'Pruning lost schedule acceptance');
 $count=count($j->state['runs']);
 foreach ([22600,22599,22604] as $wall) zfsas_coordinator_send_tick($j,$config,$wall,$cache);
 check(count($j->state['runs'])===$count,'Pruned or earlier occurrence recreated after restart');
 $pause=zfsas_ops_control_path('paused',$id);
 check(!file_exists($pause) && zfsas_ops_persist_control($pause,'explicit_pause'),'Cannot create schedule pause');
 zfsas_coordinator_send_tick($j,$config,100000,$cache);
 check(count($j->state['runs'])===$count && $j->state['schedules'][$id]['accepted']===22600,'Pause admitted or consumed an occurrence');
 check(zfsas_ops_resume_schedule($id,$error),'Could not resume paused schedule');
 zfsas_coordinator_send_tick($j,$config,100000,$cache);
 check(count($j->state['runs'])===$count+1 && $j->state['schedules'][$id]['accepted']===87400,'Missed occurrences were not coalesced');
 check($cache['jobs'][$id]['next']===109000,'Run Now shifted cadence');
 $remoteId='fedcba654321';$send['SEND_JOBS']="$remoteId|tank/data|backup/data|6h|0G|0|ssh";
 $send['SEND_SSH_HOST']='receiver.example';$send['SEND_SCHEDULE_SPECS']=json_encode([$remoteId=>['version'=>1,'kind'=>'interval','seconds'=>21600,'anchor'=>1000]]);
 $remoteConfig=array_replace($config,['send'=>$send,'revision'=>str_repeat('b',64)]);$remoteCache=[];$count=count($j->state['runs']);
 check(zfsas_coordinator_send_tick($j,$remoteConfig,1000,$remoteCache)===22600 && count($j->state['runs'])===$count,'SSH job ran on Save');
 zfsas_coordinator_send_tick($j,$remoteConfig,22600,$remoteCache);
 check(count($j->state['runs'])===$count+1 && $j->state['schedules'][$remoteId]['accepted']===22600,'Native SSH occurrence was not admitted');
 $remoteRun=$j->state['schedules'][$remoteId]['runId'];$capture=$j->state['tasks'][$remoteRun.':prepare']['parameters'];
 check($capture['job']['transport']==='ssh' && $capture['receiverConfig']['SEND_SSH_HOST']==='receiver.example','SSH occurrence lost saved connection capture');
 zfsas_coordinator_send_tick($j,$remoteConfig,22601,$remoteCache);check(count($j->state['runs'])===$count+1,'SSH occurrence duplicated');
 $mixed=$config;
 $mixed['send']['SEND_JOBS']="111111111111|tank/bad|backup//typo|6h|0G|0|local;222222222222|tank/other|backup/other|6h|0G|0|local;333333333333|tank/good|backup/good|6h|0G|0|local";
 $mixed['send']['SEND_SCHEDULE_SPECS']='{"222222222222":null}';
 $mixed['revision']='mixed';$cache=[];zfsas_coordinator_send_tick($j,$mixed,99000,$cache);
 check(count($cache['errors'])===2 && isset($j->state['schedules']['333333333333']),'One bad job starved a later valid job');
 $mixed['revision']='corrupt';$mixed['send']['SEND_SCHEDULE_SPECS']='{';
 $n=count($j->state['runs']);zfsas_coordinator_send_tick($j,$mixed,120000,$cache);
 check(isset($cache['errors']['replication']) && $n===count($j->state['runs']),'Corrupt shared policy admitted work');
 echo "PASS: native local and SSH timing, stable receipts after pruning and restart, overlap exclusion, pause and coalesced catch-up\n";
} finally {unset($j);foreach(glob($root.'/*')?:[] as $path)unlink($path);@rmdir($root);}
