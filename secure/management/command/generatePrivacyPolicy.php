<?php
/**
 * generatePrivacyPolicy Command — write the privacy page's blocks at an author-chosen route, deterministically from
 * the privacy registry's settings, the site's sources, the API scan and what the browser keeps.
 *
 * @method POST
 * @route  /management/generatePrivacyPolicy
 * @auth   required (write permission)
 *
 * Body: { "route": "privacy", "overwrite": true?, "rebuild": true? }
 *   overwrite  the route exists and its page may change: needed when it holds none of this page's blocks yet (they
 *              are added to it), or with rebuild
 *   rebuild    write the whole page anew, the author's nodes on it dropped (false by default)
 *
 * The page is made of blocks, each one node the generator marks as its own (privacyPolicyBlocks()), each written only
 * when it has something to say: the title and the intro; who runs the site; what the servers keep (once the author
 * chose the classic sentences or wrote their own); the data collected, shared and the third-party sign-in; what the
 * site keeps in the browser; content loaded from other sites before any click; links to other sites; the visitor's
 * rights and the chosen supervisory authority. On a page that exists, each block is replaced where it stands (its
 * own class kept), one with nothing to say is removed, a missing one is added beside its neighbours; the wrapper,
 * its classes and every node of the author's stay. A new route, an empty page and `rebuild` get the whole page.
 * Records the route and what was written in data/privacy.json, and seeds the words the blocks show in every
 * language the pages read (new keys only). It never refuses for an outside server nobody declared: the page does
 * not mention it, and `undeclaredHosts` names it.
 *
 * @return ApiResponse 200 { route, overwritten, rebuilt, blocks, collected, thirdParties, undeclaredHosts,
 *                           languagesSeeded, languagesFailed?, olderPage? } | 409 route.exists | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyScanHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

$route = $params['route'] ?? null;
if (!is_string($route) || trim($route) === '') {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('A route is required for the privacy-policy page')
        ->withErrors([['field' => 'route', 'reason' => 'missing']])
        ->send();
}
$valid = policyValidateRoute($route);
if ($valid['error']) {
    ApiResponse::create(400, $valid['error']['code'])->withMessage($valid['error']['message'])->send();
}

qs_param_type_refusal($params, [], [], ['overwrite', 'rebuild'])?->send();
$done = privacyPolicyGenerate($valid['segments'], qs_param_yes($params, 'overwrite'), qs_param_yes($params, 'rebuild'));
if ($done['refused'] !== null) {
    ApiResponse::create(409, $done['refused']['code'])
        ->withMessage($done['refused']['message'])
        ->withData($done['refused']['data'])
        ->send();
}
$answer = $done['answer'];
$route = $answer['route'];
ApiResponse::create(200, 'success')
    ->withMessage($answer['rebuilt'] ? "Privacy-policy page rebuilt at $route"
        : ($answer['overwritten'] ? "Privacy-policy page's blocks written at $route" : "Privacy-policy page created at $route"))
    ->withData($answer)
    ->send();
