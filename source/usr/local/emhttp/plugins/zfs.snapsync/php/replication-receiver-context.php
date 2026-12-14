<?php
require_once __DIR__.'/replication-ssh-receiver.php';
require_once __DIR__.'/send-helpers.php';

/** A loopback pool has the same exclusions as a directly configured local
 * receiver. Only workers resolve SSH, and only after acquiring a grant. */
function zfsas_check_receiver_scope(array $job,string $endpoint,array $auto): void
{
    if ($endpoint!=='local') return;
    ZfsasReplicationInspection::validate(['sourceSnapshot'=>$job['source'].'@probe','sourceGuid'=>'0','destination'=>$job['destination']]);
    $job['transport']='local';
    zfsas_check_local_receivers([$job],$auto);
}

function zfsas_check_auto_receiver(string $dataset,array $send): void
{
    foreach (zfsas_send_parse_jobs($send['SEND_JOBS'] ?? '') as $job) {
        if ($dataset!==$job['destination'] && ($job['children']!=='1' || !str_starts_with($dataset,$job['destination'].'/'))) continue;
        $context=zfsas_receiver_context($job,$send);
        if ($context['endpoint']==='local') throw new InvalidArgumentException(
            $dataset.' is a local replication receiver. Review Automatic snapshots and replication settings.');
    }
}

/** Capture only connection fields; shared retention drafts never enter a plan. */
function zfsas_receiver_connection_capture(array $config): array
{
    $keys=['SEND_SSH_HOST','SEND_SSH_PORT','SEND_SSH_USER','SEND_SSH_KEY_PATH'];
    $capture=array_intersect_key($config,array_fill_keys($keys,true));
    ZfsasSshConnection::normalize($capture);return $capture;
}

/** Runs inside a granted worker, never inside the coordinator event loop. */
function zfsas_receiver_context(array $job,array $config,?array $expected=null): array
{
    if (($job['transport'] ?? 'local')==='local') {
        return ['read'=>[ZfsasReplicationInspection::class,'command'],'poolRead'=>[ZfsasReplicationInspection::class,'poolCommand'],'endpoint'=>'local','capture'=>null];
    }
    if (($job['transport'] ?? '')!=='ssh') {throw new InvalidArgumentException('Unsupported receiver transport.');}
    $connection=zfsas_receiver_connection_capture($config);
    $pool=explode('/',$job['destination'])[0];
    $local=trim(ZfsasReplicationInspection::poolCommand(['list','-H','-o','guid']));
    $guids=$local===''?[]:explode("\n",$local);
    foreach($guids as $guid) {if(!preg_match('/^[0-9]{1,20}$/D',$guid)){throw new RuntimeException('Local pool identities are unavailable.');}}
    $reader=new ZfsasSshReceiverRead($connection,$pool,$guids,$expected['identity'] ?? null);
    $identity=$reader->identity();
    if ($identity['endpoint']==='local') {
        // Loopback SSH shares local mutation gates and process ownership.
        // A changed pool import cannot silently switch an existing remote plan.
        return ['read'=>[ZfsasReplicationInspection::class,'command'],'poolRead'=>[ZfsasReplicationInspection::class,'poolCommand'],'endpoint'=>'local','capture'=>null];
    }
    return ['read'=>[$reader,'read'],'poolRead'=>[$reader,'poolRead'],'endpoint'=>$identity['endpoint'],
        'capture'=>['config'=>$connection,'identity'=>$identity]];
}
