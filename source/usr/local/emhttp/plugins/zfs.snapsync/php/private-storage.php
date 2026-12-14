<?php
/** Walk from a trusted parent before creating anything. /var/run is commonly
 * a system-managed alias of /run. No plugin-controlled component may be one. */
function zfsas_storage_path(string $dir,bool $create=false): void
{
    if (!str_starts_with($dir,'/') || $dir==='/' || str_contains($dir,"\0")) throw new RuntimeException('Invalid storage directory.');
    $path='';
    foreach (explode('/',substr($dir,1)) as $component) {
        if (in_array($component,['','.','..'],true)) throw new RuntimeException('Invalid storage directory.');
        $path.='/'.$component;
        if (is_link($path) && !($path==='/var/run' && realpath($path)==='/run')) throw new RuntimeException('Unsafe storage alias.');
        if ($create && !is_dir($path) && !@mkdir($path,0700) && !is_dir($path)) throw new RuntimeException('Cannot create SnapSync storage.');
        if (!is_dir($path) || fileowner($path)!==0 ||
            ((fileperms($path)&0022) && !($path==='/tmp' && (fileperms($path)&01000)))) {
            throw new RuntimeException('Unsafe SnapSync directory. Check ownership and retry installation.');
        }
    }
}

function zfsas_private_directory(string $dir): void
{
    if (in_array($dir,['/tmp','/var','/run','/var/run','/var/log','/boot'],true)) throw new RuntimeException('Expected a private plugin directory.');
    zfsas_storage_path($dir,true);
    if ((fileperms($dir)&0777)!==0700 && !chmod($dir,0700)) throw new RuntimeException('Cannot secure SnapSync storage.');
}

function zfsas_trusted_file(string $path): void
{
    if (is_link($path) || !is_file($path) || fileowner($path)!==0 || (fileperms($path)&0022) || stat($path)['nlink']!==1) {
        throw new RuntimeException('Unsafe SnapSync file. Inspect ownership and permissions.');
    }
}

function zfsas_lock_file(string $path)
{
    if (file_exists($path) || is_link($path)) zfsas_trusted_file($path);
    $lock=fopen($path,'c');
    if (!$lock || !chmod($path,0600)) throw new RuntimeException('Cannot protect SnapSync lock.');
    return $lock;
}
