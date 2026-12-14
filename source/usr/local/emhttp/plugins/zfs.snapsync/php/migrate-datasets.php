<?php
if (!defined('ZFSAS_WORKSPACE')) {
    $_GET['section'] = 'tools';
    $_GET['tab'] = 'migrator';
    require __DIR__ . '/workspace.php';
    return;
}
$pluginName = 'zfs.snapsync';
$statusUrl = "/plugins/{$pluginName}/php/migrate-datasets-status.php";
$actionUrl = "/plugins/{$pluginName}/php/migrate-datasets-action.php";
require __DIR__ . '/views/migration.php';
