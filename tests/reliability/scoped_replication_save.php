<?php
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/response-helpers.php';
require __DIR__.'/../../source/usr/local/emhttp/plugins/zfs.snapsync/php/send-helpers.php';
$dir=sys_get_temp_dir().'/scoped-send-'.bin2hex(random_bytes(6));mkdir($dir);
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
function save_scope($post,$sync='/bin/true') {global $dir;return zfsas_send_handle_save_request($post+['config_revision'=>zfsas_config_revision($dir)],$dir,$sync, '/');}
function job_post($source,$destination) {return ['job_id'=>[''],'job_source'=>[$source],'job_destination'=>[$destination],'job_frequency'=>['1d'],'job_time'=>['23:17'],'job_threshold'=>['100G'],'job_transport'=>['local'],'job_children'=>['0'],'job_source_keep'=>['0']];}
try {
$a=save_scope(['scope'=>'job_create','send_max_parallel'=>'8']+job_post('tank/a','backup/a'));
check($a['saved'],'Create failed: '.json_encode($a));$id=$a['formJobs'][0]['id'];
check($a['config']['SEND_MAX_PARALLEL']===zfsas_send_defaults()['SEND_MAX_PARALLEL'],'Job persisted unrelated shared draft');
$revision=$a['revision'];$spec=json_decode($a['config']['SEND_SCHEDULE_SPECS'],true)[$id];
$b=save_scope(['scope'=>'job_create']+job_post('tank/b','backup/b'));check($b['saved'],'Second create failed');
$stale=save_scope(['scope'=>'job_update','config_revision'=>$revision,'job_id'=>[$id]]+job_post('tank/a','backup/changed'));check(!$stale['saved'],'Stale revision saved');
$duplicate=save_scope(['scope'=>'job_create']+job_post('tank/a','backup/a'));check(!$duplicate['saved'],'Duplicate create accepted');
$shared=save_scope(['scope'=>'shared','send_max_parallel'=>'4']+job_post('tank/evil','backup/evil'));
check($shared['saved']&&count($shared['formJobs'])===2,'Shared save changed jobs');check($shared['config']['SEND_MAX_PARALLEL']==='4','Shared setting not saved');
check(json_decode($shared['config']['SEND_SCHEDULE_SPECS'],true)[$id]===$spec,'Shared save changed schedule');
$update=save_scope(['scope'=>'job_update','job_id'=>[$id],'send_max_parallel'=>'7']+job_post('tank/a','backup/changed'));
check($update['saved']&&count($update['formJobs'])===2,'Update lost other job');check($update['formJobs'][0]['id']===$id,'Update reordered jobs');check($update['config']['SEND_MAX_PARALLEL']==='4','Update changed shared setting');
check(count(array_filter($update['formJobs'],fn($j)=>$j['id']===$id&&$j['destination']==='backup/changed'))===1,'Update changed identity');
$failed=save_scope(['scope'=>'job_update','job_id'=>[$id]]+job_post('bad@dataset','backup/changed'));check(!$failed['saved'],'Invalid job saved');
check(zfsas_config_revision($dir)===$update['revision'],'Failed save mutated config');
foreach (['send_max_parallel'=>'9','send_prep_extra_workers'=>'65','send_keep_all_for_days'=>'bad',
          'send_keep_daily_until_days'=>'30days','send_keep_weekly_until_days'=>'9999999999999999999999'] as $key=>$value) {
    $invalid=save_scope(['scope'=>'shared',$key=>$value]);
    check(!$invalid['saved'] && $invalid['errors'] && zfsas_config_revision($dir)===$update['revision'],"Invalid $key was coerced or saved");
}
$decimal=save_scope(['scope'=>'shared','send_max_parallel'=>'08','send_keep_all_for_days'=>'010']);
$saved=zfsas_config_read_pair($dir)['send'];
check($decimal['saved'] && $saved['SEND_KEEP_ALL_FOR_DAYS']==='10' && $saved['SEND_MAX_PARALLEL']==='8','Saved numbers lost decimal meaning');
$runtime=save_scope(['scope'=>'shared','send_max_parallel'=>'5'],'/bin/false');check($runtime['saved']&&!$runtime['schedulerApplied'],'Runtime failure lost saved result');
$removed=save_scope(['scope'=>'job_remove','job_id'=>[$id]]);check($removed['saved']&&count($removed['formJobs'])===1,'Remove did not isolate job');
check(!save_scope(['scope'=>'job_remove','job_id'=>[$id]])['saved'],'Repeated removal accepted');
check(!save_scope(['scope'=>'unknown'])['saved'],'Unknown scope accepted');
check(!save_scope(['scope'=>'job_create']+job_post('tank/c','backup//typo'))['saved'],'Empty segment accepted');
$ssh=job_post('tank/remote','tank/remote');$ssh['job_transport']=['ssh'];
check(count(zfsas_send_collect_submitted_jobs($ssh,$errors))===1 && !$errors,'Equal paths on distinct hosts rejected');
file_put_contents($dir.'/zfs_send.conf',"\nSEND_JOBS=\"aaaaaaaaaaaa|tank/a|backup/a|invalid|0G|0|local;bbbbbbbbbbbb|tank/b|backup/b|1d|0G|0|local\"\n",FILE_APPEND);
$before=zfsas_config_revision($dir);
check(!save_scope(['scope'=>'shared','send_max_parallel'=>'3'])['saved'] && zfsas_config_revision($dir)===$before,'Malformed job disappeared on shared save');
echo "PASS: scoped create/update/remove/shared isolation, identities, duplicate submissions, revisions, validation and scheduler failure\n";
} finally {foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}
