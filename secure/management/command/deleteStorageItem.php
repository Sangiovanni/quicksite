<?php
/**
 * deleteStorageItem Command — remove a storage item from the registry.
 *
 * @method DELETE
 * @route  /management/deleteStorageItem
 * @auth   required (write permission)
 *
 * Body: { id }
 *
 * @return ApiResponse 200 { id } | 400 | 404 not_found | 500
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/storageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

// This command only removes content: neither the size cap nor the over-quota rule refuses
// its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
qs_small_write_removal_only();

$params = $trimParametersManagement->params();

$id = $params['id'] ?? null;
if (is_int($id) || is_float($id)) {
    $id = (string) $id;
}
if (!is_string($id) || $id === '') {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Storage item id is required')
        ->withErrors([['field' => 'id', 'reason' => 'missing']])
        ->send();
}

$registry = loadStorageRegistry();

if (!isset($registry['items'][$id])) {
    ApiResponse::create(404, 'storage.not_found')
        ->withMessage("No storage item '{$id}' to delete")
        ->withData(['id' => $id])
        ->send();
}

unset($registry['items'][$id]);

if (!saveStorageRegistry($registry)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the storage registry')
        ->send();
}

// Drop the item's keyed description from translate/ (no orphan left behind).
storageClearDescription($id);

ApiResponse::create(200, 'storage.deleted')
    ->withMessage("Storage item '{$id}' deleted")
    ->withData(['id' => $id])
    ->send();
