<?php
require_once __DIR__ . '/snapshot-manager-helpers.php';
$datasets = zfsas_sm_list_datasets($error);
if ($error) { zfsas_emit_marked_json(['ok' => false, 'error' => $error], 500); }
try { $config = zfsas_config_read_pair(zfsas_sm_plugin_config_dir())['send']; }
catch (RuntimeException|JsonException $e) { zfsas_emit_marked_json(['ok'=>false,'error'=>'Cannot verify saved receiver settings. Check configuration storage.'],503); }
$jobs = zfsas_send_parse_jobs($config['SEND_JOBS'] ?? '', $errors, $warnings);
$destinations = zfsas_send_destination_datasets_from_jobs($jobs, $datasets);
zfsas_emit_marked_json(['ok' => true, 'datasets' => array_map(function ($dataset) use ($destinations) {
    return ['dataset' => $dataset, 'pool' => explode('/', $dataset)[0], 'sendDestination' => isset($destinations[$dataset])];
}, $datasets)]);
