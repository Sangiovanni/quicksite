<?php
/**
 * setPrivacyAuthority Command — choose the supervisory authority the privacy page names as the one a visitor can
 * complain to, from the list QuickSite ships and the operator extends, or none.
 *
 * @method POST
 * @route  /management/setPrivacyAuthority
 * @auth   required (write permission)
 *
 * Body: { "authority": "be" } — an id of the list (a country's two-letter code in lower case for the shipped
 * entries), or "none" (or null) for no authority. No authority is chosen until the author chooses one.
 *
 * The list is `<secure>/management/config/supervisory-authorities.json.example`, shipped, with the operator's own
 * `supervisory-authorities.json` beside it adding or replacing entries by id; no command writes either. Each entry
 * holds the authority's name and address in English and French (another language reads English). Choosing one
 * writes nothing into a page: the privacy page names it once generated again, and that generation writes its name,
 * its phrase and its address as words of the site where the site has none.
 *
 * @return ApiResponse 200 { authority, entry? } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

if (!array_key_exists('authority', $params)) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('authority is required: an id of the supervisory authorities\' list, or "none"')
        ->withErrors([['field' => 'authority', 'reason' => 'missing']])
        ->send();
}
$id = $params['authority'];
$none = $id === null || $id === 'none' || $id === '';
$list = privacyAuthorities();
if (!$none && (!is_string($id) || !isset($list[$id]))) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('authority must be an id of the supervisory authorities\' list, or "none"')
        ->withErrors([['field' => 'authority', 'reason' => 'invalid', 'expected' => implode('|', array_keys($list)) . '|none']])
        ->send();
}

$reg = loadPrivacyRegistry();
$reg['authority'] = $none ? null : $id;
if (!savePrivacyRegistry($reg)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the privacy registry')
        ->send();
}

if ($none) {
    ApiResponse::create(200, 'success')
        ->withMessage('No supervisory authority is named')
        ->withData(['authority' => null])
        ->send();
}
$entry = $list[$id];
ApiResponse::create(200, 'success')
    ->withMessage("Supervisory authority: {$entry['name']['en']}")
    ->withData(['authority' => $id, 'entry' => [
        'official'   => $entry['official'] ?? '',
        'name'       => $entry['name'],
        'url'        => $entry['url'],
        'note'       => $entry['note'] ?? null,
        'unverified' => !empty($entry['unverified']),
    ]])
    ->send();
