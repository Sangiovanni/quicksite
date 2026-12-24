<?php
/**
 * generateCookiePolicy Command — write the cookie page's blocks at an author-chosen route, as a deterministic table
 * from the registry and from what QuickSite itself keeps in a visitor's browser.
 *
 * @method POST
 * @route  /management/generateCookiePolicy
 * @auth   required (write permission)
 *
 * Body:
 *   { "route": "cookies" }   required — the route to host the cookie page
 *   "overwrite": true         the route exists and its page may change: needed when it holds none of this page's
 *                             blocks yet (they are added to it), or with rebuild
 *   "rebuild": true           write the whole page anew, the author's nodes on it dropped (false by default)
 *
 * The page is made of blocks, each one node the generator marks as its own (cookiePolicyBlocks()): the title, the
 * intro, the way back to the cookie preferences, the table, the line that stands for an empty table, the note on a
 * name's prefix, the sign-in providers' privacy links. The preferences, the consent record's row and a note that
 * row alone needs are written only while the site asks its visitors something (the consent layer on, something to
 * ask). On a page that exists, each block is replaced where it stands (its own class kept), one with nothing to
 * say is removed, a missing one is added beside its neighbours; the wrapper, its classes and every node of the
 * author's stay. A new route, an empty page and `rebuild` get the whole page. Seeds the words the blocks show in
 * every language the pages read (new keys only), records the route in data/consent.json (the banner links to it)
 * and what was written (the status says when the page no longer matches the settings).
 *
 * @return ApiResponse 200 { route, overwritten, rebuilt, blocks, rows, builtIn, asks, languagesSeeded,
 *                           languagesFailed?, olderPage? } | 409 route.exists | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/routeHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/storageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

$route = $params['route'] ?? null;
if (!is_string($route) || trim($route) === '') {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('A route is required for the cookie-policy page')
        ->withErrors([['field' => 'route', 'reason' => 'missing']])
        ->send();
}
$valid = policyValidateRoute($route);
if ($valid['error']) {
    ApiResponse::create(400, $valid['error']['code'])->withMessage($valid['error']['message'])->send();
}

qs_param_type_refusal($params, [], [], ['overwrite', 'rebuild'])?->send();
$done = cookiePolicyGenerate($valid['segments'], qs_param_yes($params, 'overwrite'), qs_param_yes($params, 'rebuild'));
if ($done['refused'] !== null) {
    ApiResponse::create(409, $done['refused']['code'])
        ->withMessage($done['refused']['message'])
        ->withData($done['refused']['data'])
        ->send();
}
$answer = $done['answer'];
$route = $answer['route'];
ApiResponse::create(200, 'success')
    ->withMessage($answer['rebuilt'] ? "Cookie-policy page rebuilt at $route"
        : ($answer['overwritten'] ? "Cookie-policy page's blocks written at $route" : "Cookie-policy page created at $route"))
    ->withData($answer)
    ->send();
