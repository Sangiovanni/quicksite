<?php
/**
 * setPrivacyHost Command — declare a server the site names, once: the site itself
 * under one of its own names, a server you operate, or a third party. The declaration
 * covers every address on that server: an API's base address, a picture or a video a
 * page loads from it, a link to it. Third parties carry an optional display name +
 * privacy-policy URL (named on the privacy page); a server you operate may keep its
 * logs for its own time (`retention`), else as long as the site's.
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
 *   retention: a server you operate only: a duration as the storage registry writes
 *         one (30d, 6mo, 1y); absent, its logs are kept as long as the site's.
 *   name: a third party's name as the pages show it. It is a word of the site, written
 *         in `lang` (one of the project's languages) or, without `lang`, in every
 *         language; without `lang` it is also the name the registry keeps, the text a
 *         language with no word of its own is given when the page is generated.
 *
 * @return ApiResponse 200 { host: { host, kind, name?, privacyUrl?, retention? } } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';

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

// A word of another kind is refused: read as one left out, it would take the one that is kept away.
qs_param_type_refusal($params, ['name', 'privacyUrl'])?->send();
$name = isset($params['name']) ? trim((string) $params['name']) : null;
$privacyUrl = isset($params['privacyUrl']) ? trim((string) $params['privacyUrl']) : null;
$lang = $params['lang'] ?? null;
if ($lang !== null && !qs_project_has_language($lang)) {
    qs_language_not_in_project_response($lang, 'lang')->send();
}
$retention = $params['retention'] ?? null;
if ($retention !== null && $retention !== '' && (!is_string($retention) || !privacyIsDuration($retention))) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('retention must be a duration: a number from 1 to 9999 and a unit, d, w, mo or y (30d, 6mo, 1y)')
        ->withErrors([['field' => 'retention', 'reason' => 'invalid']])
        ->send();
}

$reg = loadPrivacyRegistry();
if ($forget) {
    privacyForgetHost($reg, $server);
} else {
    // A name given in one language is that language's word: the name the registry keeps stays (or is this one,
    // when it held none).
    $kept = $name;
    if ($lang !== null && $kind === 'third-party') {
        $before = $reg['hosts'][$server]['name'] ?? '';
        $kept = $before !== '' ? $before : $name;
    }
    privacySetHost($reg, $server, $kind, $kept, $privacyUrl, is_string($retention) && $retention !== '' ? $retention : null);
}
if (!savePrivacyRegistry($reg)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the privacy registry')
        ->send();
}
if (!$forget && $kind === 'third-party' && is_string($name) && $name !== '') {
    $refused = privacyWriteWord(privacyHostNameKey($server), $lang, $name);
    if ($refused !== null) {
        qs_translation_write_refusal_response($refused)->send();
    }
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
