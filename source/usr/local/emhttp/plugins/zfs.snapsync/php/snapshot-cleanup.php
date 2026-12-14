<?php
require_once __DIR__.'/config-numbers.php';
// Caller supplies one dataset's managed history, newest first. Written
// describes the preceding snapshot and cannot override calendar retention.
function zfsas_retention_reason(int $epoch, int $now, array $config, array &$anchors): string
{
    $age=$now-$epoch;
    if ($age > $config['keepWeekly']*86400) return 'age_window';
    if ($age > $config['keepDaily']*86400) {
        $key='week:'.zfsas_sm_retention_week($epoch);
        $reason='weekly_consolidation';
    } elseif ($age > $config['keepAll']*86400) {
        $key='day:'.date('Y-m-d',$epoch);
        $reason='daily_consolidation';
    } else return 'recent';
    if (isset($anchors[$key])) return $reason;
    $anchors[$key]=true;
    return str_starts_with($key,'week:') ? 'weekly_anchor' : 'daily_anchor';
}

// Inputs are validated canonical decimal strings, including unsigned 64-bit TXGs.
function zfsas_compare_decimal(string $a,string $b): int
{
    return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
}

/** Order a single dataset's history without losing snapshot keys. */
function zfsas_order_snapshot_history(array &$rows, string $field): void
{
    // Written refers to the immediately preceding snapshot. Presentation
    // sorting (wall clock then name) cannot establish that relationship.
    $txgs=[];
    foreach ($rows as $row) {
        $txg=(string)($row[$field] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,19}$/D',$txg)
            || zfsas_compare_decimal($txg,'18446744073709551615') > 0 || isset($txgs[$txg])) {
            throw new InvalidArgumentException('Cannot establish snapshot creation order. Refresh the inventory.');
        }
        $txgs[$txg]=true;
    }
    uasort($rows,static fn($a,$b)=>zfsas_compare_decimal($b[$field],$a[$field]));
}

function zfsas_sm_cleanup_plan(array $rows, $mode, array $config, $now = null, $managedOnly = true)
{
    $now = $now ?? time();
    if ($mode!=='zero_change') $days=zfsas_retention_days($config);
    zfsas_order_snapshot_history($rows,'createtxg');
    $newest = null; $anchor = null; $anchors = []; $plan = [];
    foreach ($rows as $row) {
        $reason = ''; $candidate = false;
        $inScope = !$managedOnly || $row['origin'] === 'auto';
        if (!$inScope) { $reason = 'Outside Auto Snapshot prefix'; $anchor = null; }
        elseif ($newest === null) { $newest = $row['identity']; $reason = 'Newest snapshot in cleanup scope'; $anchor = $row['writtenBytes'] === 0 ? $row['identity'] : null; }
        elseif ($mode === 'zero_change') {
            if ($row['writtenBytes'] === 0 && $anchor !== null) { $candidate = true; $reason = 'Older duplicate in a zero-written run'; }
            elseif ($row['writtenBytes'] === 0) { $anchor = $row['identity']; $reason = 'Required zero-written run anchor'; }
            else { $anchor = null; $reason = $row['writtenBytes'] === null ? 'Unknown Written value' : 'Written is not zero'; }
        } else {
            $decision = zfsas_retention_reason($row['createdEpoch'],$now,$days,$anchors);
            $candidate = in_array($decision,['age_window','weekly_consolidation','daily_consolidation'],true);
            $reason = match ($decision) {
                'age_window'=>'Older than configured weekly retention window',
                'weekly_consolidation'=>'Duplicate in configured weekly retention window',
                'daily_consolidation'=>'Duplicate in configured daily retention window',
                'weekly_anchor'=>'Required weekly retention anchor',
                'daily_anchor'=>'Required daily retention anchor',
                'recent'=>'Within configured keep-all window'
            };
        }
        $protection = zfsas_sm_exclusion('delete', $row);
        if ($protection !== '') { $candidate = false; $reason = $protection . ($reason !== '' ? '; ' . $reason : ''); }
        if (empty($row['metadataComplete'])) { $anchor = null; }
        $plan[] = ['snapshot' => $row['snapshot'], 'guid' => $row['guid'], 'identity' => $row['identity'],
            'candidate' => $candidate, 'reason' => $reason, 'state' => $candidate ? 'queued' : 'skipped'];
    }
    return $plan;
}

function zfsas_sm_retention_week($epoch)
{
    $year = date('Y', $epoch);
    $jan = strtotime($year . '-01-01 00:00:00');
    $firstMonday = (8 - (int) date('N', $jan)) % 7;
    $day = (int) date('z', $epoch);
    $week = $day < $firstMonday ? 0 : (int) floor(($day - $firstMonday) / 7) + 1;
    return $year . '-' . sprintf('%02d', $week);
}
