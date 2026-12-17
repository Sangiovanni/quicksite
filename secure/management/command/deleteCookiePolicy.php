<?php
/**
 * deleteCookiePolicy Command — delete the generated cookie page (the route recorded in data/consent.json): its blocks
 * taken out, the route and its page removed when nothing of the author's is left on it, kept otherwise; the recorded
 * route cleared, and the banner's link to it taken away (its link node alone).
 *
 * @method DELETE
 * @route  /management/deleteCookiePolicy
 * @auth   required (write permission)
 *
 * No body — the route comes from consent.json (single source of truth, so the admin can't delete an unrelated route
 * by accident). A page holding the author's own parts beside the generator's blocks (a page the blocks were added
 * to) keeps them, and its route (pageKept). Parent routes stay.
 *
 * @return ApiResponse 200 { route, routeDeleted, pageKept }
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

// This command only removes content: neither the size cap nor the over-quota rule refuses
// its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
qs_small_write_removal_only();

$cfg = loadConsentConfig();
$route = $cfg['policyRoute'] ?? null;
if (!is_string($route) || trim($route, '/') === '') {
    ApiResponse::create(400, 'consent.no_policy_route')
        ->withMessage('No cookie-policy route is configured for this project')
        ->send();
}

$segments = array_values(array_filter(explode('/', trim($route, '/')), fn($s) => $s !== ''));
$done = policyDeleteGenerated($segments, COOKIE_POLICY_GENERATOR);

// Forget the route + drop the banner's policy link.
consentForgetPolicyRoute($cfg);

ApiResponse::create(200, 'success')
    ->withMessage($done['routeDeleted'] ? "Cookie-policy page deleted ($route)"
        : ($done['pageKept'] ? "Cookie-policy blocks removed from $route; the rest of the page stays" : "Cleared stale cookie-policy route ($route)"))
    ->withData(['route' => $route, 'routeDeleted' => $done['routeDeleted'], 'pageKept' => $done['pageKept'], 'translationsRemoved' => $done['translationsRemoved']])
    ->send();
