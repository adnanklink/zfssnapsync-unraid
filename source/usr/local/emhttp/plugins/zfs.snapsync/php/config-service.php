<?php
require_once __DIR__.'/config-numbers.php';
require_once __DIR__.'/private-storage.php';
require_once __DIR__ . "/schedule-spec.php";
require_once __DIR__ . "/send-schedule.php";
function zfsas_auto_defaults()
{
    return ['DATASETS' => '', 'PREFIX' => 'snapsync-auto-', 'DRY_RUN' => '0',
        'KEEP_ALL_FOR_DAYS' => '14', 'KEEP_DAILY_UNTIL_DAYS' => '30', 'KEEP_WEEKLY_UNTIL_DAYS' => '183',
        'SCHEDULE_SPEC' => '', 'SCHEDULE_MODE' => 'disabled', 'SCHEDULE_EVERY_MINUTES' => '15', 'SCHEDULE_EVERY_HOURS' => '1',
        'SCHEDULE_DAILY_HOUR' => '3', 'SCHEDULE_DAILY_MINUTE' => '0', 'SCHEDULE_WEEKLY_DAY' => '0',
        'SCHEDULE_WEEKLY_HOUR' => '3', 'SCHEDULE_WEEKLY_MINUTE' => '0', 'CUSTOM_CRON_SCHEDULE' => '', 'CRON_SCHEDULE' => ''];
}

// A per-configuration lock on RAM, shared with sync-cron.sh. Reading settings
// must never create a file or change directory metadata on the boot device.
function zfsas_config_lock($dir)
{
    $root = '/tmp/zfs-snapsync-config-locks';
    zfsas_private_directory($root);
    $path = $root . '/' . hash('sha256', $dir) . '.lock';
    return zfsas_lock_file($path);
}

// A rename is atomic for one file. A retirement must publish both files
// before readers can consume a revision, including after power loss.
function zfsas_sync_settings_directory(string $dir): void
{
    $handle=fopen($dir,'r');
    if (!$handle) throw new RuntimeException('Cannot open settings directory.');
    try {
        if (!fsync($handle)) throw new RuntimeException('Cannot synchronize settings directory.');
    } finally { fclose($handle); }
}

function zfsas_config_finish_pair(string $dir): void
{
    $path=$dir.'/.settings-transaction.json';
    if (!file_exists($path) && !is_link($path)) return;
    zfsas_storage_path($dir);
    zfsas_trusted_file($path);
    if (filesize($path)>16777216) throw new RuntimeException('Unsafe pending settings transaction.');
    $doc=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
    if (($doc['version'] ?? null)!==1) throw new RuntimeException('Unknown settings transaction.');
    $writes=[];
    foreach (['zfs_snapsync.conf','zfs_send.conf'] as $name) {
        $file=$dir.'/'.$name;
        $row=$doc['files'][$name] ?? [];
        $content=$row['content'] ?? null;
        if (!is_string($content) || hash('sha256',$content)!==($row['after'] ?? '') || is_link($file)) {
            throw new RuntimeException('Settings transaction is incomplete.');
        }
        zfsas_trusted_file($file);
        $actual=hash_file('sha256',$file);
        if ($actual===$row['after']) continue;
        if (!$actual || $actual!==($row['before'] ?? '')) throw new RuntimeException('Settings changed outside an interrupted save. Review both files before recovery.');
        $writes[$file]=$content;
    }
    foreach ($writes as $file=>$content) {
        if (zfsas_send_write_config_atomically($file,$content)===false) throw new RuntimeException('Settings transaction interrupted. Fix flash storage and retry.');
    }
    zfsas_sync_settings_directory($dir);
    if (!unlink($path)) throw new RuntimeException('Cannot finalize paired settings.');
    zfsas_sync_settings_directory($dir);
    clearstatcache();
}

function zfsas_config_publish_pair(string $dir,string $auto,string $send): void
{
    zfsas_storage_path($dir);
    $doc=['version'=>1];
    foreach (['zfs_snapsync.conf'=>$auto,'zfs_send.conf'=>$send] as $name=>$content) {
        zfsas_trusted_file($dir.'/'.$name);
        $doc['files'][$name]=['before'=>hash_file('sha256',$dir.'/'.$name),'after'=>hash('sha256',$content),'content'=>$content];
    }
    $data=json_encode($doc,JSON_THROW_ON_ERROR);
    if (strlen($data)>16777216 || zfsas_send_write_config_atomically($dir.'/.settings-transaction.json',$data)===false) {
        throw new RuntimeException('Cannot record paired settings.');
    }
    zfsas_sync_settings_directory($dir);
    zfsas_config_finish_pair($dir);
}

// Missing files use first-install defaults. Existing files must be readable
// and trusted, including the list of previously protected prefixes.
function zfsas_settings_content(string $path): string
{
    if (!file_exists($path) && !is_link($path)) return '';
    zfsas_trusted_file($path);
    $raw=file_get_contents($path);
    if ($raw===false || str_contains($raw,"\0")) throw new RuntimeException('Cannot read '.basename($path).'. Check flash storage.');
    return $raw;
}

function zfsas_config_contents(string $dir): array
{
    if (file_exists($dir) || is_link($dir)) zfsas_storage_path($dir);
    $auto=zfsas_settings_content($dir.'/zfs_snapsync.conf');
    $send=zfsas_settings_content($dir.'/zfs_send.conf');
    return ['rawAuto'=>$auto,'rawSend'=>$send,'revision'=>hash('sha256',$auto."\0".$send)];
}

// Only for comparison with an already captured revision at a worker boundary.
// New approvals use the locked reader, which never issues a sentinel revision.
function zfsas_config_revision($dir)
{
    if (file_exists($dir.'/.settings-transaction.json') || is_link($dir.'/.settings-transaction.json')) return 'pending';
    try { return zfsas_config_contents($dir)['revision']; }
    catch (RuntimeException $error) { return 'unavailable'; }
}

// Caller holds the configuration lock and has completed any paired save.
function zfsas_config_snapshot(string $dir): array
{
    $pair=zfsas_config_contents($dir);
    return $pair+['auto'=>zfsas_send_parse_config($pair['rawAuto'],zfsas_auto_defaults()),
        'send'=>zfsas_send_parse_config($pair['rawSend'],zfsas_send_defaults()),
        'prefixHistory'=>zfsas_settings_content($dir.'/send-prefix-history')];
}

function zfsas_tuning_defaults($kind)
{
    $defaults = $kind === 'send' ? zfsas_send_defaults() : zfsas_auto_defaults();
    $result = [];
    foreach ($defaults as $key => $value) {
        if ($key === 'SCHEDULE_SPEC') { continue; }
        if (strpos($key, 'KEEP_') === 0 || strpos($key, 'SEND_KEEP_') === 0
            || ($kind === 'auto' && (strpos($key, 'SCHEDULE_') === 0 || $key === 'CUSTOM_CRON_SCHEDULE'))
            || in_array($key, ['SEND_MAX_PARALLEL', 'SEND_RATE_LIMIT', 'SEND_PREP_EXTRA_WORKERS'], true)) {
            $result[strtolower($key)] = $value;
        }
    }
    return $result;
}

function zfsas_known_send_prefixes($dir, ?array $pair=null)
{
    $pair ??= zfsas_config_read_pair($dir);
    $history = preg_split('/\R/', $pair['prefixHistory'], -1, PREG_SPLIT_NO_EMPTY);
    $history[] = $pair['send']['SEND_SNAPSHOT_PREFIX'];
    return array_values(array_unique(array_filter($history, function ($value) { return preg_match('/^[A-Za-z0-9._:-]+$/', $value); })));
}

// The counterpart prefix and revision are always read here under one lock. No
// endpoint can bypass validation by omitting the other page's prefix.
function zfsas_config_save($kind, $dir, array $submitted, $revision, $render, $syncScript)
{
    $result = ['saved' => false, 'schedulerApplied' => false, 'errors' => [], 'notices' => [], 'revision' => zfsas_config_revision($dir)];
    $lock = zfsas_config_lock($dir);
    if (!$lock || !flock($lock, LOCK_EX)) { $result['errors'][] = 'Unable to lock configuration.'; return $result; }
    try {
        zfsas_config_finish_pair($dir);
        $pair=zfsas_config_snapshot($dir);
        $auto=$pair['auto'];
        $send=$pair['send'];
        $result['revision']=$pair['revision'];
        if (!is_string($revision) || !hash_equals($result['revision'], $revision)) {
            $result['errors'][] = 'Settings changed or the revision is missing. Reload both configuration pages before saving.';
            return $result;
        }
        $autoPrefix = $kind === 'auto' ? $submitted['PREFIX'] : $auto['PREFIX'];
        $sendPrefix = $kind === 'send' ? $submitted['SEND_SNAPSHOT_PREFIX'] : $send['SEND_SNAPSHOT_PREFIX'];
        if ($autoPrefix === '' || $sendPrefix === '' || zfsas_snapshot_prefixes_conflict($autoPrefix, $sendPrefix)) {
            $result['errors'][] = zfsas_snapshot_prefix_conflict_message($autoPrefix, $sendPrefix);
            return $result;
        }
        if ($kind === 'auto') {
            try {
                $spec = ZfsasSchedule::autoSave($auto, $submitted, !empty($submitted['__convert_schedule']), time());
                $submitted['SCHEDULE_SPEC'] = json_encode($spec, JSON_THROW_ON_ERROR);
                $result['schedulePreview'] = ZfsasSchedule::preview($spec, time(), ZfsasSchedule::hostTimezone());
            } catch (InvalidArgumentException | JsonException $error) { $result['errors'][] = $error->getMessage(); return $result; }
        }
        if ($kind === 'send') {
            try {
                $jobs=zfsas_send_parse_jobs($submitted['SEND_JOBS'] ?? '');
                zfsas_check_local_receivers($jobs,$auto);
                $submitted['SEND_SOURCE_RETENTION']=zfsas_source_save($send,$jobs,$submitted['__source_choices'] ?? [],$submitted['__source_tokens'] ?? [],$revision,null,null,$submitted);
                $submitted['SEND_CLEANUP_POLICIES']=zfsas_send_cleanup_save($send,$jobs,$submitted['__cleanup_choices'] ?? []);
                $submitted['SEND_SCHEDULE_SPECS'] = zfsas_send_schedule_specs_save($send, $submitted, $submitted['__schedule_options'] ?? [], time()); }
            catch (InvalidArgumentException | JsonException | RuntimeException $error) { $result['errors'][] = $error->getMessage(); return $result; }
        }
        $prefixes = zfsas_known_send_prefixes($dir,$pair);
        $prefixes[] = $sendPrefix;
        if (zfsas_send_write_config_atomically($dir . '/send-prefix-history', implode("\n", array_unique($prefixes)) . "\n") === false) {
            $result['errors'][] = 'Unable to preserve replication checkpoint prefix history.'; return $result;
        }
        $file = $dir . ($kind === 'auto' ? '/zfs_snapsync.conf' : '/zfs_send.conf');
        $content = $render($submitted);
        if ($kind === 'send') { $content = rtrim($content, "\n") . "\nSEND_SCHEDULE_SPECS=" . zfsas_send_quote_config_string($submitted['SEND_SCHEDULE_SPECS']) . "\n"; }
        if ($kind === 'auto') { $content = rtrim($content, "\n") . "\nSCHEDULE_SPEC=" . zfsas_send_quote_config_string($submitted['SCHEDULE_SPEC']) . "\n"; }
        if (zfsas_send_write_config_atomically($file, $content) === false) {
            $result['errors'][] = 'Unable to write configuration atomically.'; return $result;
        }
        $result['config'] = array_filter($submitted, static fn($key) => !str_starts_with($key, '__'), ARRAY_FILTER_USE_KEY);
        $result['saved'] = true;
        $result['revision'] = zfsas_config_revision($dir);
        $output = []; $exit = 0;
        // sync-cron inherits this transaction's lock; standalone invocations lock themselves.
        exec('ZFSAS_CONFIG_LOCK_HELD=1 ' . escapeshellarg($syncScript) . ' 2>&1', $output, $exit);
        $result['schedulerApplied'] = $exit === 0;
        $result['notices'][] = $exit === 0 ? 'Settings saved and scheduler applied.' : 'Settings saved; scheduler application failed: ' . implode(' | ', $output);
        return $result;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function zfsas_config_read_pair($dir, $nonblocking = false)
{
    $lock = zfsas_config_lock($dir);
    if (!$lock) { throw new RuntimeException('Unable to open configuration lock.'); }
    if (!flock($lock, LOCK_SH | ($nonblocking ? LOCK_NB : 0))) {
        fclose($lock);
        if ($nonblocking) { return null; }
        throw new RuntimeException('Unable to read configuration under its lock.');
    }
    try {
        if (file_exists($dir.'/.settings-transaction.json') || is_link($dir.'/.settings-transaction.json')) {
            if (!flock($lock, LOCK_EX | ($nonblocking ? LOCK_NB : 0))) {
                if ($nonblocking) return null;
                throw new RuntimeException('Cannot resume paired settings.');
            }
            clearstatcache();
            zfsas_config_finish_pair($dir);
        }
        return zfsas_config_snapshot($dir);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function zfsas_config_tools_markup($kind, $dir, $pair = null)
{
    $pair = $pair ?? zfsas_config_read_pair($dir);
    $other = $kind === 'send' ? $pair['auto']['PREFIX'] : $pair['send']['SEND_SNAPSHOT_PREFIX'];
    $options = ['defaults' => zfsas_tuning_defaults($kind), 'otherPrefix' => $other,
        'prefixField' => $kind === 'send' ? 'send_snapshot_prefix' : 'prefix'];
    return '<input type="hidden" name="config_revision" value="' . $pair['revision'] . '">'
        . '<div data-config-tools="' . htmlspecialchars(json_encode($options), ENT_QUOTES, 'UTF-8') . '">'
        . '<button type="button" class="btn" title="Populate tuning defaults in this form. Save to apply." data-restore-tuning>Restore tuning defaults</button> '
        . '<span data-dirty role="status"></span><p data-prefix-feedback role="status"></p>'
        . '</div>';
}
