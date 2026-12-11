<?php
/**
 * getConsentStatus Command — current state of the consent layer and of the cookie
 * page for the active project. Drives the /admin/storage page's Consent layer dialog
 * and its Cookies page section (the route locked once the page exists, Generate ↔
 * Update ↔ Delete, the line saying the page no longer matches the settings).
 *
 * @method POST
 * @route  /management/getConsentStatus
 * @auth   required (read permission)
 *
 * policyStale: true when the cookie page's blocks a generation would write now differ
 * from those the last one wrote; null with no page, or with a page no generation
 * recorded.
 *
 * policyOwnParts: whether the cookie page holds anything of the author's beside its generated blocks (its Delete then
 * keeps the page and its route); null with no page.
 *
 * @return ApiResponse 200 { enabled, generated, policyRoute, policyRouteExists, policyStale, policyOwnParts, asks, essentialBanner }
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';

$cfg = loadConsentConfig();
$policyRoute = $cfg['policyRoute'] ?? null;
$policyRouteExists = (is_string($policyRoute) && trim($policyRoute, '/') !== '')
    ? consentRouteExists($policyRoute)
    : false;

ApiResponse::create(200, 'success')
    ->withMessage('Consent status')
    ->withData([
        'enabled'           => !empty($cfg['enabled']),
        'generated'         => consentLayerGenerated(),
        'policyRoute'       => $policyRoute,
        'policyRouteExists' => $policyRouteExists,
        'policyStale'       => cookiePolicyStale(),
        'policyOwnParts'    => $policyRouteExists
            ? policyPageOwnParts(array_values(array_filter(explode('/', trim($policyRoute, '/')), 'strlen')), COOKIE_POLICY_GENERATOR) : null,
        'asks'              => qs_consent_asks($cfg, consentCategoryMap()),
        'essentialBanner'   => !empty($cfg['essentialBanner']),
    ])
    ->send();
