<?php
/**
 * scanStorageUsage Command — scan the build for storage-key references and
 * reconcile them against the declared registry.
 *
 * @method GET
 * @route  /management/p/<projectId>/scanStorageUsage
 * @auth   required (read permission)
 *
 * Reports undeclared keys and dangling reads. Scans structures, handler
 * chains, API endpoint auth sources and state-store initial values through
 * storageScanHelpers.php.
 *
 * @return ApiResponse 200 { buckets: {ok, incomplete, dangling_read, orphan}, counts }
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/storageScanHelpers.php';

$result = scanStorageUsage();
$c = $result['counts'];

ApiResponse::create(200, 'success')
    ->withMessage("{$c['incomplete']} undeclared, {$c['dangling_read']} dangling-read, {$c['orphan']} orphan, {$c['ok']} ok")
    ->withData($result)
    ->send();
