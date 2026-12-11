<?php
/**
 * setPrivacyHost Command — declare a server the site names, once: the site itself
 * under one of its own names, a server you operate, or a third party. The declaration
 * covers every address on that server: an API's base address, a picture or a video a
 * page loads from it, a link to it. Third parties carry an optional display name +
 * privacy-policy URL (rendered on the privacy page's data-sharing section).
 *
 * @method POST
 * @route  /management/setPrivacyHost
 * @auth   required (write permission)
 *
 * Body:
 *   { "host": "hooks.x.com", "kind": "third-party",
 *     "name": "X", "privacyUrl": "https://x.com/privacy" }
 *   host: the server's name, or any address on it (its server is taken).
 *   kind: "site" | "self" | "third-party", or "none" (or null) to forget the
 *         declaration. name/privacyUrl apply to third parties only.
 *
 * @return ApiResponse 200 { host: { host, kind, name?, privacyUrl? } } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

$host = $params['host'] ?? null;
if (!is_string($host) || trim($host) === '') {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('A host is required: a server\'s name, or any address on it')
        ->withErrors([['field' => 'host', 'reason' => 'missing']])
        ->send();
}
// The name the server is declared under; an address that names no server (a relative
// one) is the site's own and takes no declaration.
$server = privacyHostKey($host);
if ($server === null) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('host must be a server\'s name (api.example.com) or an address that names one (https://api.example.com/v1)')
        ->withErrors([['field' => 'host', 'reason' => 'invalid']])
        ->send();
}

// "none", or a null, forgets the declaration; a kind left out is refused, so that a
// request missing its kind never forgets one.
$forget = array_key_exists('kind', $params) && ($params['kind'] === null || $params['kind'] === 'none');
$kind = $params['kind'] ?? null;
if (!$forget && !in_array($kind, PRIVACY_HOST_KINDS, true)) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('kind must be "site", "self" or "third-party", or "none" to forget the declaration')
        ->withErrors([['field' => 'kind', 'reason' => 'invalid', 'expected' => implode('|', PRIVACY_HOST_KINDS) . '|none']])
        ->send();
}

$name = is_string($params['name'] ?? null) ? trim($params['name']) : null;
$privacyUrl = is_string($params['privacyUrl'] ?? null) ? trim($params['privacyUrl']) : null;

$reg = loadPrivacyRegistry();
if ($forget) {
    privacyForgetHost($reg, $server);
} else {
    privacySetHost($reg, $server, $kind, $name, $privacyUrl);
}
if (!savePrivacyRegistry($reg)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the privacy registry')
        ->send();
}

if ($forget) {
    ApiResponse::create(200, 'success')
        ->withMessage("Server '{$server}' is no longer declared")
        ->withData(['host' => ['host' => $server, 'kind' => null]])
        ->send();
}
$said = ['site' => 'the site itself', 'self' => 'your server', 'third-party' => 'a third party'];
ApiResponse::create(200, 'success')
    ->withMessage("Server '{$server}' declared as " . $said[$kind])
    ->withData(['host' => array_merge(['host' => $server], $reg['hosts'][$server])])
    ->send();
