<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/coordinator-worker-client.php';
require_once __DIR__.'/replication-schedule-plan.php';
require_once __DIR__.'/replication-snapshot.php';
require_once __DIR__.'/replication-cleanup.php';
require_once __DIR__.'/send-helpers.php';
require_once __DIR__.'/replication-recovery.php';
require_once __DIR__.'/replication-receiver-context.php';
try{
    zfsas_coordinator_worker_report('progress',2,['phase'=>'scheduled_preparation','message'=>'Checking captured scheduled replication work.']);$sequence=3;
    $path=$argv[1]??'';$task=getenv('ZFSAS_TASK_ID');
    if($path!=='/tmp/zfs-snapsync-coordinator/attempt-inputs/'.hash('sha256',(string)$task).'.schedule.json'||is_link($path)){throw new InvalidArgumentException('Invalid scheduled task capture.');}
    $input=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    if(($input['taskId']??'')!==$task){throw new InvalidArgumentException('Capture belongs to another task.');}
    $p=$input['parameters'];
    try{
        if($p['revision']!==zfsas_config_revision('/boot/config/plugins/zfs.snapsync')){throw new InvalidArgumentException('Configuration changed; prepare a new run.');}
        if($p['phase']==='replication_run_verify' && !empty($p['childrenVerified'])){
            $result=['outcome'=>'success','message'=>'Every captured replication member completed verification.'];
        }elseif($p['phase']==='replication_schedule'){
            $members=zfsas_replication_membership($p['job']);
            $context=zfsas_receiver_context($p['job'],$p['receiverConfig'] ?? []);
            if ($context['capture']!==null) {$p['receiverCapture']=$context['capture'];}
            $pair=zfsas_config_read_pair('/boot/config/plugins/zfs.snapsync');
            if ($p['revision']!==$pair['revision']) throw new InvalidArgumentException('Configuration changed during receiver inspection.');
            zfsas_check_receiver_scope($p['job'],$context['endpoint'],$pair['auto']);
            $result=zfsas_recovery_preflight($p['job'],$members,$context['read'],$context['endpoint']);
            if($result===null){
                $plan=zfsas_replication_schedule_plan($p,null,$members);zfsas_replication_publish_plan($plan,$sequence);
                $result=['outcome'=>'success','message'=>'Captured fixed dataset membership and scheduled child tasks.'];
            }
        }elseif($p['phase']==='replication_snapshot'){
            $result=zfsas_replication_snapshot($p);
        }elseif($p['phase']==='replication_member'){
            $remote=isset($p['receiverCapture']);
            $context=zfsas_receiver_context(['transport'=>$remote?'ssh':'local','destination'=>$p['destination']],$p['receiverCapture']['config'] ?? [],$p['receiverCapture'] ?? null);
            $readReceiver=$context['read'];
            $request=['sourceSnapshot'=>$p['source'].'@'.$p['snapshotName'],'sourceGuid'=>$p['sourceGuid'],'destination'=>$p['destination']];
            if ($context['capture']!==null) {$request['transport']='ssh';}
            $parent=substr($p['destination'],0,strrpos($p['destination'],'/'));
            $names=explode("\n",trim($readReceiver(['list','-H','-o','name','-r','-d','1','--',$parent])));
            if(!in_array($parent,$names,true)){throw new RuntimeException('Receiver parent inventory is unavailable.');}
            $identity=trim($readReceiver(['get','-H','-p','-o','value','guid','--',in_array($p['destination'],$names,true)?$p['destination']:$parent]));
            if(in_array($p['destination'],$names,true)){$request['destinationGuid']=$identity;}
            else{$request+=['createDestination'=>true,'destinationParentGuid'=>$identity];}
            $result=ZfsasReplicationInspection::inspect($request,null,$readReceiver,$context['endpoint']);
            if($result['outcome']==='success'){
                if($result['inspection']['sourceDatasetGuid']!==$p['sourceDatasetGuid']){throw new InvalidArgumentException('Captured member dataset changed.');}
                $plan=zfsas_replication_plan($request,$result['inspection'],$p['revision'],$p['rateLimit'],$context['capture']);
                if ($result['inspection']['mode']!=='already_received' && is_array($p['cleanupPolicy'] ?? null)) {
                    foreach (['space','transfer'] as $phase) { $plan['tasks'][$phase]['parameters']['freeSpaceFloor']=$p['cleanupPolicy']['freeSpaceFloor'] ?? '0G'; }
                    $plan['tasks']['space']['parameters']['cleanupPolicy']=$p['cleanupPolicy'];
                    $cleanup=zfsas_replication_cleanup($request,$result['inspection'],$p['cleanupPolicy'],$readReceiver);
                    if ($context['capture']!==null) {
                        foreach($cleanup as &$cleanupTask) {
                            $cleanupTask['parameters']+=['receiverCapture'=>$context['capture'],'remoteOwnership'=>true,'revision'=>$p['revision']];
                        }unset($cleanupTask);
                    }
                    $plan['tasks']['space']['dependencies']=array_keys($cleanup);
                    $plan['tasks']=$cleanup+$plan['tasks'];
                }
                zfsas_replication_publish_plan($plan,$sequence);
            }
        }else{throw new InvalidArgumentException('Unknown scheduled replication phase.');}
    }catch(InvalidArgumentException $error){$result=zfsas_replication_error_result($error,'validation_failure');}
     catch(RuntimeException $error){$result=zfsas_replication_error_result($error,'transient_failure');}
    zfsas_coordinator_worker_report('result',$sequence,$result);
}catch(Throwable $error){fwrite(STDERR,$error->getMessage()."\n");exit(1);}
