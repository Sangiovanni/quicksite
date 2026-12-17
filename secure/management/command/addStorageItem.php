<?php
/**
 * addStorageItem Command — declare a new storage key in the registry.
 *
 * @method POST
 * @route  /management/addStorageItem
 * @auth   required (write permission)
 *
 * Body:
 *   {
 *     "id":          "authToken",                      required (the key name)
 *     "scope":       "localStorage|sessionStorage|cookie", required
 *     "category":    "essential|functional|analytics|marketing", required
 *     "description": { "en": "..." },                  optional: each language's word,
 *                                                       every language one of the project's;
 *                                                       a plain string is the default language's
 *     "retention":   "session" | "30d" | "1y" | "...", optional
 *     // cookie scope only:
 *     "domain": "auto", "path": "/", "secure": true, "sameSite": "Lax"
 *   }
 *
 * @return ApiResponse 201 { item } | 400 validation | 409 duplicate | 500
 *
 * @example
 *   {"id":"cartSession","scope":"localStorage","category":"functional",
 *    "description":{"en":"Saved shopping cart"},"retention":"30d"}
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/storageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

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

// Converge any not-yet-keyed descriptions into translate/ before writing. A refused
// write is answered with everything it wrote put back.
$migrated = storageMigrateInlineDescriptions($registry);
if ($migrated['refused'] !== null) {
    qs_translation_write_refusal_response($migrated['refused'])->send();
}

if (isset($registry['items'][$id])) {
    ApiResponse::create(409, 'storage.duplicate')
        ->withMessage("A storage item '{$id}' already exists — use editStorageItem to change it")
        ->withData(['id' => $id])
        ->send();
}

$result = validateStorageItem($id, $params, true);
if (!empty($result['errors'])) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('Invalid storage item — see errors')
        ->withErrors($result['errors'])
        ->send();
}

$registry['items'][$id] = $result['item'];
if (!saveStorageRegistry($registry)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the storage registry')
        ->send();
}

// Persist the description (if any) into translate/, keyed — not inline: each
// language named gets its word (an empty text is no word). A refused write takes
// back the registry above too, and every word written.
$description = array_filter($result['description'] ?? [], fn($t) => $t !== '');
if (!empty($description)) {
    $refused = storageWriteDescription($id, $description);
    if ($refused !== null) {
        qs_translation_write_refusal_response($refused)->send();
    }
}
qs_small_write_send_refusal();

$stored = $result['item'];
$stored['id'] = $id;
$stored['consentRequired'] = storageConsentRequired($result['item']);
if (!empty($description)) {
    $stored['description'] = $description; // echo for the admin card
}

ApiResponse::create(201, 'storage.created')
    ->withMessage("Storage item '{$id}' declared")
    ->withData(['item' => $stored])
    ->send();
