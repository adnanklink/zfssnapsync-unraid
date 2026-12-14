<?php
require_once __DIR__.'/migrate-datasets-helpers.php';

function zfsas_migration_mount_overlap(string $source, string $folder): bool
{
    $source = rtrim(realpath($source) ?: $source, '/');
    // A pool path /mnt/pool/share/... may be exported by either user-share view.
    $paths = [$folder];
    if (preg_match('~^/mnt/[^/]+(/.+)$~D',$folder,$match)) {
        $paths[] = '/mnt/user'.$match[1];
        $paths[] = '/mnt/user0'.$match[1];
    }
    foreach ($paths as $path) {
        if (str_starts_with($source.'/',$path.'/') || str_starts_with($path.'/',$source.'/')) return true;
    }
    return false;
}

/** Capture only the container fields required to stop and restore this batch. */
function zfsas_migration_containers(array $paths): array
{
    $ids = zfsas_migrate_exec_lines('docker ps --no-trunc -q',$code);
    if ($code || count($ids)>2048) throw new RuntimeException('Docker inventory unavailable or too large. Check Docker and preview again.');
    sort($ids,SORT_STRING);
    $rows = [];
    foreach ($ids as $id) {
        if (!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new RuntimeException('Invalid Docker identity.');
        $format = '{{json .Name}} {{json .HostConfig.RestartPolicy}} {{json .HostConfig.NetworkMode}} {{json .HostConfig.VolumesFrom}} {{json (index .Config.Labels "com.docker.compose.depends_on")}} {{json .Mounts}}';
        $format = '['.str_replace('}} {{','}},{{',$format).']';
        $out = zfsas_migrate_exec_lines('docker inspect -f '.escapeshellarg($format).' '.$id,$code);
        if ($code || count($out)!==1) throw new RuntimeException('Container inspection failed. Preview again.');
        $info = json_decode($out[0],true,16,JSON_THROW_ON_ERROR);
        if (!is_array($info) || count($info)!==6 || !is_array($info[5])) throw new RuntimeException('Incomplete Docker inspection.');
        [$name,$policy,$network,$volumes,$depends,$mounts] = $info;
        $affected = $sources = [];
        foreach ($mounts as $mount) {
            $source = $mount['Source'] ?? '';
            if ($source==='' && ($mount['Type'] ?? '')==='tmpfs') continue;
            if (!str_starts_with($source,'/') || preg_match('/[\r\n]/',$source)) throw new RuntimeException('Unknown container mount source.');
            foreach ($paths as $i=>$path) {
                if (!zfsas_migration_mount_overlap($source,$path)) continue;
                $affected[$i]=true;
                $sources[$source]=true;
            }
        }
        if (!$affected) continue;
        $refs = $volumes ?: [];
        if (str_starts_with($network,'container:')) $refs[]=substr($network,10);
        foreach (explode(',',(string)$depends) as $ref) if ($ref!=='') $refs[]=$ref;
        $rows[] = ['id'=>$id,'name'=>ltrim($name,'/'),'restartName'=>$policy['Name'] ?: 'no',
            'restartMax'=>(string)$policy['MaximumRetryCount'],'folders'=>array_keys($affected),'mounts'=>array_keys($sources),
            'dependencies'=>array_map(static fn($r)=>ltrim(explode(':',$r)[0],'/'),$refs)];
    }
    return $rows;
}

function zfsas_migration_plan(array $preview): array
{
    $folders = [];
    $guid = zfsas_migrate_exec_lines('zfs get -H -p -o value guid '.escapeshellarg($preview['dataset']),$exit);
    if ($exit || !preg_match('/^[1-9][0-9]{0,19}$/D',$guid[0] ?? '')) throw new RuntimeException('Parent dataset identity unavailable.');
    foreach ($preview['folders'] as $row) {
        if (!$row['eligible']) continue;
        $stat = lstat($row['path']);
        if (!$stat || ($stat['mode'] & 0170000)!==0040000 || count($folders)>=10000) throw new RuntimeException('Folder changed or review exceeds 10,000 folders.');
        $folders[] = [$row['name'],$row['path'],$row['targetDataset'],(string)$stat['ino']];
    }
    $containers = zfsas_migration_containers(array_column($folders,1));
    $digest = hash('sha256',json_encode([$preview['dataset'],$guid[0],$preview['mountpoint'],$folders,$containers],JSON_THROW_ON_ERROR));
    return ['guid'=>$guid[0],'folders'=>$folders,'containers'=>$containers,'digest'=>$digest];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
try {
    if ($argv[1] === '--check-writers') {
        if (zfsas_migration_containers(array_slice($argv,2))) throw new RuntimeException('A running container can write to this folder. Stop it before recovery.');
        exit;
    }
    $preview = zfsas_migrate_preview_dataset($argv[1],$error,false);
    if ($error) throw new RuntimeException($error);
    $plan = zfsas_migration_plan($preview);
    if (!hash_equals($plan['digest'],$argv[2]) || !$plan['folders']) throw new RuntimeException('The reviewed migration plan changed. Preview again.');
    echo $plan['guid'],"\0",$preview['mountpoint'],"\0",count($plan['folders']),"\0";
    foreach ($plan['folders'] as $row) echo implode("\0",$row),"\0";
    foreach ($plan['containers'] as $row) {
        foreach (['id','name','restartName','restartMax'] as $key) echo $row[$key],"\0";
        echo implode("\n",$row['folders']),"\0",implode("\n",$row['dependencies']),"\0";
    }
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage()."\n");
    exit(1);
}
