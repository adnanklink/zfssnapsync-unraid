<?php
if (!is_file('/.dockerenv')) { exit(77); }
$plugin=realpath(__DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php');
require $plugin.'/coordinator-socket.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$config='/boot/config/plugins/zfs.snapsync';@mkdir($config,0770,true);
file_put_contents($config.'/zfs_snapsync.conf',"PREFIX=snapsync-auto-\nDATASETS=''\n");
$spec=json_encode(['abcdef123456'=>['version'=>1,'kind'=>'interval','seconds'=>21600,'anchor'=>time()],'fedcba654321'=>['version'=>1,'kind'=>'interval','seconds'=>21600,'anchor'=>time()]]);
file_put_contents($config.'/zfs_send.conf',"SEND_JOBS='abcdef123456|tank/data|backup/data|6h|0G|0|local;fedcba654321|tank/data|backup/data|6h|0G|0|ssh'\nSEND_SSH_HOST='receiver.example'\nSEND_SCHEDULE_SPECS='$spec'\n");
@mkdir('/var/local/emhttp',0770,true);file_put_contents('/var/local/emhttp/var.ini','mdState="STOPPED"');
$runner=tempnam('/tmp','snapsync-now-');
file_put_contents($runner,'<?php $GLOBALS["csrf_token"]="fixture"; $_SERVER["REQUEST_METHOD"]="POST"; $_POST=["csrf_token"=>"fixture","command_id"=>$argv[2]]; require $argv[1];');
$daemon=proc_open([PHP_BINARY,$plugin.'/coordinator-daemon.php'],[1=>['file','/tmp/snapsync-now-daemon.log','a'],2=>['file','/tmp/snapsync-now-daemon.log','a']],$pipes);
try {
 for($i=0;$i<100;$i++){try{if(zfsas_coordinator_request(['action'=>'status'])['ok'])break;}catch(Throwable $e){}usleep(50000);}
 $invoke=static function($command)use($runner,$plugin){
  $proc=proc_open([PHP_BINARY,$runner,$plugin.'/run-send-now.php',$command],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
  $output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);proc_close($proc);
  check((bool)preg_match('/ZFSAS_JSON_BEGIN\s*(.*?)\s*ZFSAS_JSON_END/s',$output,$match),'Invalid endpoint response: '.$output.$errors);
  return json_decode($match[1],true);
 };
 $first=$invoke('manual-send-endpoint');check($first['ok'],json_encode($first));
 $second=$invoke('manual-send-endpoint');check($second['runs']===$first['runs'],'Retry duplicated operation');
 $other=$invoke('manual-send-overlap');check($other['ok'] && $other['runs']['abcdef123456']['runId']===$first['runs']['abcdef123456']['runId'],'Run Now overlapped active job');
 $state=ZfsasCoordinatorState::readCommitted('/tmp/zfs-snapsync-coordinator');
 check(count($state['runs'])===2 && !$state['schedules'],'Run Now consumed cadence or omitted a transport');
 check(count($first['runs'])===2 && $first['networkQueued']===true,'SSH Run Now did not use stable native receipts');
 check($other['active']===2 && !$other['networkQueued'] && !$other['blocked'],'Coalesced work reported as new');
 $paused=$config.'/send-control/paused';
 @mkdir($paused,0700,true);
 file_put_contents($paused.'/abcdef123456','pause');
 $partial=$invoke('manual-send-partial');
 check($partial['ok'] && $partial['active']===1 && $partial['blocked']===1 && str_contains($partial['message'],'1 paused'),'Mixed outcome hidden');
 file_put_contents($paused.'/fedcba654321','pause');
 $none=$invoke('manual-send-paused');
 check(!$none['ok'] && $none['blocked']===2 && !$none['networkQueued'] && str_contains($none['error'],'2 paused'),'All-paused request reported success');
 check($invoke('manual-send-endpoint')['runs']===$first['runs'],'Pause changed previously committed receipt');
 file_put_contents($config.'/zfs_send.conf',"SEND_JOBS='broken'\n");
 $broken=$invoke('manual-send-broken');
 check(!$broken['ok'] && $broken['blocked']===1 && str_contains($broken['error'],'configuration'),'Invalid job reported as accepted or absent');
 echo "PASS: actual Run Now endpoint, stable receipts, overlap coalescing and preserved cadence\n";
} finally {proc_terminate($daemon,15);proc_close($daemon);unlink($runner);}
