<?php
/**
 * deletePrivacyPolicy Command — delete the generated privacy page (the route recorded in data/privacy.json): its
 * blocks taken out, the route and its page removed when nothing of the author's is left on it, kept otherwise; the
 * recorded route cleared.
 *
 * @method DELETE
 * @route  /management/deletePrivacyPolicy
 * @auth   required (write permission)
 *
 * No body — the route comes from privacy.json (single source of truth, so an unrelated route can't be deleted by
 * accident). A page holding the author's own parts beside the generator's blocks (a page the blocks were added to)
 * keeps them, and its route (pageKept). Parent routes stay.
 *
 * @return ApiResponse 200 { route, routeDeleted, pageKept } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

// This command only removes content: neither the size cap nor the over-quota rule refuses
// its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
qs_small_write_removal_only();

$reg = loadPrivacyRegistry();
$route = $reg['privacyRoute'] ?? null;
if (!is_string($route) || trim($route, '/') === '') {
    ApiResponse::create(400, 'privacy.no_policy_route')
        ->withMessage('No privacy-policy route is configured for this project')
        ->send();
}

$segments = array_values(array_filter(explode('/', trim($route, '/')), fn($s) => $s !== ''));
$done = policyDeleteGenerated($segments, PRIVACY_POLICY_GENERATOR, $reg['pageNoticeSeed'] ?? null);

$reg['privacyRoute'] = null;
$reg['pageFingerprint'] = null;
unset($reg['pageNoticeSeed']);
savePrivacyRegistry($reg);
// A removal, so the size check never refuses (marked above); answered like every
// chain all the same (qs_small_write_guard).
qs_small_write_send_refusal();

ApiResponse::create(200, 'success')
    ->withMessage($done['routeDeleted'] ? "Privacy-policy page deleted ($route)"
        : ($done['pageKept'] ? "Privacy-policy blocks removed from $route; the rest of the page stays" : "Cleared stale privacy-policy route ($route)"))
    ->withData(['route' => $route, 'routeDeleted' => $done['routeDeleted'], 'pageKept' => $done['pageKept'], 'translationsRemoved' => $done['translationsRemoved']])
    ->send();
