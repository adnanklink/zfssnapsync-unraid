<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auto-mutation.php';
require_once __DIR__.'/coordinator-worker-client.php';
try {
    if (($argv[1] ?? '') === 'targets') {
        $csv = stream_get_contents(STDIN);
        if ($csv === false) throw new RuntimeException('Cannot read the Auto selection.');
        foreach (zfsas_auto_targets($csv) as $name => $bytes) {
            echo $name, ':', $bytes, "\n";
        }
        exit;
    }
    if (($argv[1] ?? '')==='inventory') {
        [,$mode,$dataset,$prefix,$all,$daily,$weekly,$now]=$argv;
        if (getenv('ZFSAS_INDIVIDUAL_AUTO')==='1') {
            $pair=zfsas_config_read_pair('/boot/config/plugins/zfs.snapsync');
            if ($pair['revision']!==getenv('ZFSAS_CONFIG_REVISION')) throw new InvalidArgumentException('Auto settings changed during inventory.');
            zfsas_check_auto_receiver($dataset,$pair['send']);
        }
        $config=['PREFIX'=>$prefix,'KEEP_ALL_FOR_DAYS'=>$all,'KEEP_DAILY_UNTIL_DAYS'=>$daily,'KEEP_WEEKLY_UNTIL_DAYS'=>$weekly];
        $history=zfsas_auto_history(zfsas_auto_inventory($dataset)['rows'],$dataset,$config,(int)$now);
        foreach ($history as $name=>$row) {
            echo implode("\t",[$name,$row['created'],$row['used'],$row['written'],$row['holds'],$row['clones'],$row['decision']]),"\n";
        }
        exit;
    }
    $token=(string)getenv('ZFSAS_ATTEMPT_TOKEN');
    if(!preg_match('/^[a-f0-9]{48}$/D',$token))throw new InvalidArgumentException('Missing Auto policy grant.');
    if (($argv[1] ?? '')==='coverage') {
        [,$mode,$sequence,$dry,$attempted,$created,$already,$missing,$failed,$deferred]=array_map('intval',$argv);
        $preview=$dry?$created:0;
        if ($dry) $created=0;
        $remaining=$missing+$failed+$deferred;
        $outcome=($attempted!==$created+$already+$preview+$remaining || (!$dry && !$created && !$already) || $remaining)
            ? 'validation_failure' : 'success';
        $message=($dry?'Preview':'Protection')." — $created created, $already verified earlier, $preview planned, $missing missing, $failed inventory failures, $deferred deferred for capacity.";
        $inventoryFailures=[];
        for ($i=10; $i<count($argv); $i+=2) {
            $dataset=$argv[$i];
            $reason=$argv[$i+1] ?? '';
            if (!zfsas_auto_dataset_valid($dataset) || !in_array($reason,['dataset','snapshot','timeout'],true)) {
                throw new InvalidArgumentException('Invalid Auto inventory diagnostic.');
            }
            $inventoryFailures[]=['dataset'=>$dataset,'attempts'=>$reason==='timeout'?2:1,'message'=>match ($reason) {
                'timeout'=>'Snapshot inventory timed out twice ('.ZFSAS_AUTO_INVENTORY_SECONDS.' seconds per attempt).',
                'dataset'=>'Dataset inventory unavailable. See the job log.',
                'snapshot'=>'Snapshot inventory unavailable. See the job log.',
            }];
        }
        zfsas_coordinator_worker_report('result',$sequence,['outcome'=>$outcome,'message'=>$message,'inventoryFailures'=>$inventoryFailures,
            'coverage'=>compact('attempted','created','already','missing','failed','deferred','preview')]);
        exit;
    }
    if(($argv[1] ?? '')==='completed') {
        $task=(string)getenv('ZFSAS_TASK_ID');$path=(string)getenv('ZFSAS_AUTO_COMPLETED_FILE');
        if($path!=='/tmp/zfs-snapsync-coordinator/config/'.hash('sha256',$task).'.auto-completed.json' || is_link($path))throw new InvalidArgumentException('Invalid completed Auto capture.');
        $capture=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        if($capture['taskId']!==$task || $capture['revision']!==zfsas_config_revision('/boot/config/plugins/zfs.snapsync'))throw new InvalidArgumentException('Completed Auto capture changed.');
        foreach($capture['snapshots'] as $dataset=>$proof) {
            foreach([$dataset=>$proof['datasetGuid'],$proof['snapshot']=>$proof['guid']] as $name=>$guid) {
                if(trim(ZfsasReplicationInspection::command(['get','-H','-p','-o','value','guid','--',$name]))!==$guid)throw new InvalidArgumentException('A completed Auto snapshot or dataset changed; remaining work requires review.');
            }
            echo $dataset,"\n";
        }
        exit;
    }
    $path='/tmp/zfs-snapsync-coordinator/attempts/'.$token.'/auto-proposal.json';
    if(is_link(dirname($path)) || is_link($path))throw new InvalidArgumentException('Unsafe Auto proposal path.');
    if(($argv[1] ?? '')==='capture') {
        [$action,$snapshot,$scope,$reason,$lowDataset,$required]=array_pad(array_slice($argv,2),6,'');
        if(!in_array($action,['snapshot','delete'],true) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*@[A-Za-z0-9_.:+-]+$/D',$snapshot)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/D',$scope))throw new InvalidArgumentException('Invalid Auto policy proposal.');
        $dataset=explode('@',$snapshot)[0];
        if ($scope!==$dataset) throw new InvalidArgumentException('Snapshot is outside the selected dataset.');
        $inventory=zfsas_auto_inventory($scope);
        $proposal=['action'=>$action,'snapshot'=>$snapshot,'policyDataset'=>$scope,
            'datasetGuid'=>trim(ZfsasReplicationInspection::command(['get','-H','-p','-o','value','guid','--',$dataset])),
            'inventoryHash'=>$inventory['hash']];
        if($action==='delete') {
            $row=$inventory['rows'][$snapshot] ?? null;
            if(!$row)throw new InvalidArgumentException('Auto snapshot disappeared before capture.');
            $proposal+=['guid'=>$row['guid'],'txg'=>$row['txg'],'reason'=>$reason];
            if($reason==='space_pressure') {
                if((string)(int)$required !== $required || (int)$required < 1)throw new InvalidArgumentException('Invalid Auto capacity target.');
                $proposal['pressure']=['dataset'=>$lowDataset,'requiredBytes'=>(int)$required];
            }
        }
        $text=json_encode($proposal,JSON_THROW_ON_ERROR);
        if(file_put_contents($path.'.pending',$text)!==strlen($text) || !rename($path.'.pending',$path))throw new RuntimeException('Cannot capture Auto mutation.');
        exit;
    }
    if(($argv[1] ?? '')!=='submit' || !ctype_digit($argv[2] ?? ''))throw new InvalidArgumentException('Invalid Auto mutation request.');
    $proposal=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
    $receipt=zfsas_coordinator_worker_report('auto_mutation',(int)$argv[2],$proposal);
    $request=['action'=>'auto_mutation_status','taskId'=>(string)getenv('ZFSAS_TASK_ID'),'token'=>$token,
        'generation'=>(string)getenv('ZFSAS_COORDINATOR_GENERATION'),'mutationId'=>$receipt['mutationId']];
    while(true) {
        $reply=zfsas_coordinator_request($request);
        if(!$reply['ok'])throw new RuntimeException($reply['error'] ?? 'Auto mutation ownership expired.');
        $result=$reply['result'];
        if($result['state']==='complete') {
            if(($result['result']['itemState'] ?? '')!=='completed')throw new RuntimeException($result['result']['message'] ?? 'Auto policy changed; remaining work stopped.');
            break;
        }
        if(in_array($result['state'],['failed','canceled'],true))throw new RuntimeException($result['result']['message'] ?? 'Auto mutation stopped.');
        usleep(100000);
    }
} catch (ZfsasAutoInventoryTimeout $error) {
    fwrite(STDERR,$error->getMessage()."\n");
    exit(124);
} catch(Throwable $error) {fwrite(STDERR,$error->getMessage()."\n");exit(1);}
