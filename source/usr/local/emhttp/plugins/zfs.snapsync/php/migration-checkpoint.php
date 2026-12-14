<?php
// CLI codec for a fixed NUL-delimited worker protocol. Never interpret checkpoint
// strings as shell input, variable names, array subscripts or command options.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/migrate-datasets-helpers.php';
const MIGRATION_FIELDS = ['dataset','datasetGuid','mount','phase','index','source','temporary','inode','target','targetGuid','started','batch'];
const CONTAINER_FIELDS = ['id','name','policy','max','disabled','dependencies'];
function migration_require(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Untrusted or incomplete migration checkpoint. Preserve both copies and review recovery manually.');
}
function migration_indices(string $text, int $size): void
{
    if ($text === '') return;
    $items = explode("\n",$text);
    migration_require(count($items) === count(array_unique($items)));
    foreach ($items as $index) migration_require((string)(int)$index === $index && (int)$index >= 0 && (int)$index < $size);
}
function migration_validate(array $data): void
{
    migration_require(array_keys($data) === ['version',...MIGRATION_FIELDS,'containers'] && $data['version'] === 3);
    foreach (MIGRATION_FIELDS as $key) migration_require(is_string($data[$key]) && !str_contains($data[$key],"\0"));
    $guid = static fn($s) => preg_match('/^[1-9][0-9]{0,19}$/D',$s) === 1;
    migration_require(zfsas_is_valid_dataset_name($data['dataset']));
    migration_require($guid($data['datasetGuid']) && $guid($data['started']));
    $mount = $data['mount'];
    migration_require(str_starts_with($mount,'/') && $mount !== '/' && !preg_match('~[\x00-\x1f]|//|/\.{1,2}(/|$)|/$~',$mount));
    $phase = $data['phase'];
    migration_require(in_array($phase,['containers','rename_intent','renamed_source','dataset_created','verified','finalizing'],true));
    if ($phase === 'containers') {
        foreach (['source','temporary','inode','target','targetGuid'] as $key) migration_require($data[$key] === '');
        migration_require($data['index'] === '-1');
    } else {
        $name = basename($data['source']);
        migration_require(zfsas_migrate_is_valid_target($data['dataset'], $name));
        migration_require($data['source'] === "$mount/$name" && $data['target'] === $data['dataset'].'/'.$name);
        migration_require((bool)preg_match('~^'.preg_quote($data['source'],'~').'\.__migration_tmp__\.[0-9]+\.[0-9]+\.[0-9]+$~D',$data['temporary']));
        migration_require($guid($data['inode']) && (bool)preg_match('/^(?:0|[1-9][0-9]{0,4})$/D',$data['index']));
        migration_require(in_array($phase,['rename_intent','renamed_source'],true) ? $data['targetGuid'] === '' : $guid($data['targetGuid']));
    }
    $containers = $data['containers'];
    migration_require(is_array($containers) && array_is_list($containers) && count($containers) <= 2048);
    migration_indices($data['batch'],count($containers));
    $ids = [];
    foreach ($containers as $row) {
        migration_require(is_array($row) && array_keys($row) === CONTAINER_FIELDS);
        foreach (CONTAINER_FIELDS as $key) migration_require(is_string($row[$key]));
        migration_require((bool)preg_match('/^[a-f0-9]{64}$/D',$row['id']) && !isset($ids[$row['id']]));
        $ids[$row['id']] = true;
        migration_require((bool)preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D',$row['name']));
        migration_require(in_array($row['policy'],['no','always','on-failure','unless-stopped'],true));
        migration_require((bool)preg_match('/^[0-9]{1,9}$/D',$row['max']) && in_array($row['disabled'],['0','1'],true));
        migration_indices($row['dependencies'],count($containers));
    }
}

try {
    $path = $argv[2];
    $parent = dirname($path);
    $write = $argv[1] === 'write';
    zfsas_storage_path($parent,$write);
    // Flash can ignore chmod. Refuse automatic replay on insecure mounts.
    migration_require(realpath($parent) === $parent && !is_link($path));
    if (file_exists($path)) zfsas_trusted_file($path);
    if ($write) {
        $raw = stream_get_contents(STDIN,1048577);
        migration_require(strlen($raw)<=1048576 && str_ends_with($raw,"\0"));
        $values = explode("\0",substr($raw,0,-1));
        $data = ['version'=>3] + array_combine(MIGRATION_FIELDS,array_splice($values,0,count(MIGRATION_FIELDS)));
        $data['containers'] = [];
        foreach (array_chunk($values,count(CONTAINER_FIELDS)) as $row) $data['containers'][] = array_combine(CONTAINER_FIELDS,$row);
        migration_validate($data);
        $text = json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        migration_require(strlen($text)<=1048576);
        $temp = tempnam($parent,'.checkpoint-');
        migration_require($temp !== false && dirname($temp) === $parent);
        try {
            $stream = fopen($temp,'wb');
            migration_require(fileowner($temp)===0 && !(fileperms($temp)&0022));
            migration_require(fwrite($stream,$text)===strlen($text) && fflush($stream) && fsync($stream) && fclose($stream));
            migration_require(rename($temp,$path));
        } finally { if(is_file($temp)) unlink($temp); }
    } else {
        migration_require(is_file($path) && filesize($path)<=1048576);
        $data = json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
        migration_validate($data);
        foreach (MIGRATION_FIELDS as $field) echo $data[$field],"\0";
        foreach ($data['containers'] as $row) foreach (CONTAINER_FIELDS as $field) echo $row[$field],"\0";
    }
} catch (Throwable $error) {
    fwrite(STDERR,"Migration checkpoint is legacy, invalid or not protected by root permissions. Preserve the original files and review manually.\n");
    exit(1);
}
