<?php
/** Parse settings before casting. A malformed retention window must never become zero. */
function zfsas_setting_integer(array $config, string $key, int $min, int $max): int
{
    $raw=$config[$key] ?? null;
    if ((!is_string($raw) && !is_int($raw)) || !ctype_digit((string)$raw)
        || (int)$raw<$min || (int)$raw>$max) {
        throw new InvalidArgumentException("$key must be a whole number between $min and $max.");
    }
    return (int)$raw;
}

/** Stored replication policies can explicitly disable a window with zero.
 * WebGUI submissions and Auto require positive, increasing windows. */
function zfsas_retention_days(array $config, bool $send=false, bool $allowZero=false): array
{
    $prefix=$send?'SEND_':'';
    $min=$send && $allowZero ? 0 : 1;
    $all=zfsas_setting_integer($config,$prefix.'KEEP_ALL_FOR_DAYS',$min,36500);
    $daily=zfsas_setting_integer($config,$prefix.'KEEP_DAILY_UNTIL_DAYS',$min,36500);
    $weekly=zfsas_setting_integer($config,$prefix.'KEEP_WEEKLY_UNTIL_DAYS',$min,36500);
    if (($all>0 && $all>=$daily) || ($daily>0 && $daily>=$weekly)) {
        throw new InvalidArgumentException('Retention windows must increase from all snapshots to daily and then weekly.');
    }
    return ['keepAll'=>$all,'keepDaily'=>$daily,'keepWeekly'=>$weekly];
}

function zfsas_send_worker_limits(array $config): array
{
    return [
        'send'=>zfsas_setting_integer($config,'SEND_MAX_PARALLEL',1,8),
        'prepare'=>zfsas_setting_integer($config,'SEND_PREP_EXTRA_WORKERS',0,64),
    ];
}
