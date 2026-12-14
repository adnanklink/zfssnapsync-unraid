<?php
require_once __DIR__ . '/schedule-spec.php';

function zfsas_send_schedule_map(array $config): array
{
    $raw=$config['SEND_SCHEDULE_SPECS'] ?? '{}';
    if (!is_string($raw) || strlen($raw)>1048576 || !str_starts_with(ltrim($raw),'{')) {
        throw new InvalidArgumentException('Invalid replication schedule document.');
    }
    try { return json_decode($raw,true,64,JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new InvalidArgumentException('Unreadable replication schedule document.',0,$e); }
}

function zfsas_send_schedule_spec(array $config, array $job, ?array $specs=null): array
{
    $specs ??= zfsas_send_schedule_map($config);
    if (array_key_exists($job['id'],$specs)) {
        if (!is_array($specs[$job['id']])) throw new InvalidArgumentException('Invalid job schedule.');
        return ZfsasSchedule::validate($specs[$job['id']]);
    }
    $seconds = ['6h'=>21600, '12h'=>43200, '1d'=>86400, '7d'=>604800][$job['frequency']] ?? null;
    if (!$seconds) { throw new InvalidArgumentException('Invalid send frequency.'); }
    return ['version'=>1, 'kind'=>'legacy_window', 'seconds'=>$seconds, 'legacy'=>true];
}

function zfsas_send_schedule_save(?array $old, array $job, array $options, int $now): array
{
    $isNew = $old===null;
    $convert = ($options['convert'] ?? '') === '1';
    if (!$isNew && !$convert && !empty($old['legacy'])) {
        // Keep the recurrence that was actually active, including its timezone
        // alignment. A different frequency requires explicit conversion.
        return $old;
    }
    $seconds = ['6h'=>21600, '12h'=>43200, '1d'=>86400, '7d'=>604800][$job['frequency']] ?? null;
    if (!$seconds) { throw new InvalidArgumentException('Invalid send frequency.'); }
    if (in_array($job['frequency'], ['6h','12h'], true)) {
        return ['version'=>1, 'kind'=>'interval', 'seconds'=>$seconds,
            'anchor'=>!$convert && !$isNew && $old['kind']==='interval' && $old['seconds']===$seconds ? $old['anchor'] : $now];
    }
    $time = $options['time'] ?? sprintf('%02d:%02d', $old['hour'] ?? 0, $old['minute'] ?? 0);
    if (!is_string($time) || !preg_match('/^(\d{2}):(\d{2})$/D', $time, $match)) { throw new InvalidArgumentException('Choose a valid send start time.'); }
    $spec = ['version'=>1, 'kind'=>$job['frequency']==='1d' ? 'daily' : 'weekly', 'hour'=>(int)$match[1], 'minute'=>(int)$match[2]];
    if ($spec['kind']==='weekly') {
        $day = (string) ($options['day'] ?? $old['day'] ?? '0');
        if (!preg_match('/^[0-6]$/D', $day)) { throw new InvalidArgumentException('Choose a valid send weekday.'); }
        $spec['day'] = (int)$day;
    }
    $comparison = $old; unset($comparison['notBefore']);
    $spec['notBefore'] = !$convert && !$isNew && $comparison == $spec ? ($old['notBefore'] ?? $now) : $now+1;
    return ZfsasSchedule::validate($spec);
}

function zfsas_send_schedule_specs_save(array $previous, array $submitted, array $options, int $now): string
{
    $oldJobs = zfsas_send_parse_jobs($previous['SEND_JOBS'] ?? '', $errors, $warnings);
    $oldJobs = array_column($oldJobs, null, 'id');
    $jobs = zfsas_send_parse_jobs($submitted['SEND_JOBS'] ?? '', $errors, $warnings);
    $mapping = zfsas_send_schedule_map($previous);
    $specs = [];
    foreach ($jobs as $job) {
        $id = $job['id'];
        // Existing legacy windows use the old frequency. Orphaned settings
        // cannot re-anchor a new job that happens to have the same ID.
        $old = isset($oldJobs[$id]) ? zfsas_send_schedule_spec($previous,$oldJobs[$id],$mapping) : null;
        $specs[$id] = zfsas_send_schedule_save($old, $job, $options[$id] ?? [], $now);
    }
    ksort($specs);
    return json_encode((object)$specs, JSON_THROW_ON_ERROR);
}

/** Project valid schedules and isolate individual job errors for both views. */
function zfsas_send_display_schedules(array $config,array $jobs,array &$errors): array
{
    $errors=$specs=[];
    try { $map=zfsas_send_schedule_map($config); }
    catch (InvalidArgumentException $error) { $errors['replication']=$error->getMessage(); return []; }
    foreach ($jobs as $job) {
        try { $specs[$job['id']]=zfsas_send_schedule_spec($config,$job,$map); }
        catch (InvalidArgumentException $error) { $errors[$job['id']]=$error->getMessage(); }
    }
    return $specs;
}
