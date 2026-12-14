<?php
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && !defined('ZFSAS_WORKSPACE')) {
    $_GET['section'] = 'replication';
    require __DIR__ . '/workspace.php';
    return;
} else {
$pluginName = 'zfs.snapsync';
$configDir = "/boot/config/plugins/{$pluginName}";
$syncScript = "/usr/local/emhttp/plugins/{$pluginName}/scripts/sync-cron.sh";
$saveApiUrl = "/plugins/{$pluginName}/php/save-send-settings.php";
$runApiUrl = "/plugins/{$pluginName}/php/run-send-now.php";
$queueStatusApiUrl = "/plugins/{$pluginName}/php/send-queue-status.php";
$queueStreamApiUrl = "/plugins/{$pluginName}/php/send-queue-stream.php";
$queueActionApiUrl = "/plugins/{$pluginName}/php/send-queue-action.php";
$queueLogDownloadApiUrl = "/plugins/{$pluginName}/php/send-log-download.php";
$mainSettingsUrl = '/Settings/ZFSSnapSync?section=special-features';

require_once __DIR__ . '/response-helpers.php';
require_once __DIR__ . '/send-helpers.php';
require_once __DIR__ . '/send-queue-helpers.php';

$csrfToken = zfsas_get_csrf_token();


$isPostRequest = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
$isAjaxSaveRequest = ((defined('ZFSAS_FORCE_SEND_AJAX_SAVE') && ZFSAS_FORCE_SEND_AJAX_SAVE) || ($isPostRequest && zfsas_send_is_ajax_request()));
$defaultReturnUrl = '/Settings/ZFSSnapSync?section=replication';

try { $pageConfig = zfsas_config_read_pair($configDir); }
catch (RuntimeException|JsonException $failure) {
    $message='Unable to verify saved settings. Check configuration storage and permissions before retrying.';
    if ($isAjaxSaveRequest) zfsas_emit_marked_json(['ok'=>false,'saved'=>false,'errors'=>[$message],'notices'=>[]],503);
    echo '<p role="alert">'.$message.'</p>';
    return;
}
$config = $pageConfig['send'];
$errors = [];
$notices = [];
$parseErrors = [];
$parseWarnings = [];
$jobs = zfsas_send_parse_jobs($config['SEND_JOBS'] ?? '', $parseErrors, $parseWarnings);
$formJobs = $jobs;
$queueJobs = zfsas_ops_recent_send_jobs(120);
$pendingDeleteCount = zfsas_ops_pending_delete_job_count();
$datasetDiscoveryError = null;
$availableDatasets = array_values(array_unique(array_column($jobs, 'source')));

if (($_GET['saved'] ?? '') === '1' && !$isPostRequest) {
    $notices[] = 'ZFS send settings saved and schedule applied.';
}

foreach ($parseWarnings as $warning) {
    $notices[] = $warning;
}

if ($isPostRequest) {
    $csrfError = null;
    if (!zfsas_validate_csrf_token($csrfError)) {
        if ($isAjaxSaveRequest) {
            zfsas_emit_marked_json([
                'ok' => false,
                'errors' => [$csrfError],
                'notices' => [],
                'jobCount' => count($formJobs),
            ], 403);
        }

        $errors[] = $csrfError;
    } else {
        $saveResult = zfsas_send_handle_save_request($_POST, $configDir, $syncScript, $defaultReturnUrl);
        $config = $saveResult['config'];
        $formJobs = $saveResult['formJobs'];
        $errors = $saveResult['errors'];
        $notices = array_merge($notices, $saveResult['notices']);

        if ($saveResult['saved'] && !$isAjaxSaveRequest) {
            $separator = (strpos($saveResult['returnTarget'], '?') === false) ? '?' : '&';
            zfsas_send_redirect_page(
                $saveResult['returnTarget'] . $separator . 'saved=1',
                'ZFS send settings saved. Returning to the send settings page...'
            );
        }

        if ($isAjaxSaveRequest) {
            zfsas_emit_marked_json([
                'ok' => empty($errors),
                'errors' => array_values($errors),
                'notices' => array_values($notices),
                'saved' => $saveResult['saved'],
                'schedulerApplied' => $saveResult['schedulerApplied'],
                'revision' => $saveResult['revision'],
                'jobCount' => count($formJobs),
            ], empty($errors) ? 200 : 400);
        }
    }
}
$scheduleProblems=[];
$displaySpecs=zfsas_send_display_schedules($config,$formJobs,$scheduleProblems);
foreach ($scheduleProblems as $id=>$message) {
    $notices[]='Repair the schedule for '.$id.'. '.$message;
    $displaySpecs[$id]=['error'=>$message];
}
try { $sourcePolicies=zfsas_source_policies($config); }
catch (InvalidArgumentException $error) {
    $notices[]='Repair saved source retention before editing jobs. '.$error->getMessage();
    $sourcePolicies=[];
}
try {
    $cleanupPolicies=zfsas_send_cleanup_policies($config);
    foreach ($formJobs as $job) zfsas_send_cleanup_mode($config,$job,$cleanupPolicies);
} catch (InvalidArgumentException $error) {
    $notices[]='Repair saved cleanup policies before editing jobs. '.$error->getMessage();
    $cleanupPolicies=[];
}
require __DIR__ . '/views/replication.php';
}
