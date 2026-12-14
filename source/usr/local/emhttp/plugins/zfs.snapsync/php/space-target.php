<?php
require_once __DIR__.'/response-helpers.php';

/** Parse decimal input once, before it can reach shell arithmetic. Reserve
 * room for the largest supported 18-digit stream estimate in a signed int. */
function zfsas_space_target($raw): ?array
{
    if (!is_string($raw)) return null;
    $value = strtoupper(str_replace(' ', '', trim($raw)));
    if (!preg_match('/^([0-9]+)([KMGT])B?$/D', $value, $match)) return null;
    $digits = ltrim($match[1], '0');
    $factor = ['K'=>1024, 'M'=>1048576, 'G'=>1073741824, 'T'=>1099511627776][$match[2]];
    if (strlen($digits) > 15 || (int)$digits > intdiv(PHP_INT_MAX - 1000000000000000000, $factor)) return null;
    return ['value'=>(int)$digits . $match[2], 'bytes'=>(int)$digits * $factor];
}

function zfsas_auto_dataset_valid($name): bool
{
    return zfsas_is_valid_dataset_name($name) && strpbrk($name, '+:') === false;
}

/** The form can show valid rows alongside errors. Workers must reject the
 * entire selection on ambiguity, before applying even age-based cleanup. */
function zfsas_parse_auto_targets(string $csv, array &$warnings): array
{
    $warnings = [];
    $targets = [];
    foreach (explode(',', $csv) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        [$name, $raw] = array_pad(explode(':', $entry, 2), 2, '');
        $name = trim($name);
        $target = zfsas_space_target($raw);
        if (!zfsas_auto_dataset_valid($name) || !$target || isset($targets[$name])) {
            $warnings[] = "Invalid or duplicate Auto dataset and free-space target '$entry'. Review the selection.";
            continue;
        }
        $targets[$name] = $target;
    }
    return $targets;
}

/** @return array<string,int> Dataset names mapped to required free bytes. */
function zfsas_auto_targets(string $csv): array
{
    $warnings = [];
    $targets = zfsas_parse_auto_targets($csv, $warnings);
    if ($warnings) throw new InvalidArgumentException($warnings[0]);
    return array_map(static fn($target) => $target['bytes'], $targets);
}

function zfsas_pressure_targets_allow(array $targets, string $candidate, array $pressure): bool
{
    $trigger = $pressure['dataset'] ?? null;
    return is_string($trigger) && !empty($targets[$candidate]) && !empty($targets[$trigger])
        && ($pressure['requiredBytes'] ?? null) === $targets[$trigger];
}
