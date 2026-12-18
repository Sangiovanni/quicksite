<?php
/**
 * getPrivacyStatus Command — full privacy-helper state for /admin/privacy.
 *
 * @method GET
 * @route  /management/p/<projectId>/getPrivacyStatus
 * @auth   required (read permission)
 *
 * Joins the privacy registry (collected data, declared servers, the page's settings, its route) with the live API
 * request-schema scan, the site's sources + coverage (unmapped atoms, undeclared-body endpoints, outside servers not
 * declared), the cookie-page cross-link signal, the supervisory authorities an author picks from, and whether the
 * generated page still matches the settings.
 *
 * Query (optional): ?lang=fr — the language the collected data's label and purpose, the authorities' names
 * and the classic logs sentences are answered in, as its pages show them: one of the project's languages, the
 * project's default language when absent. Each language keeps its own words; a language with none answers ''.
 *
 * @return ApiResponse 200 { lang, defaultLanguage, languages, languageNames, collectedData, hosts, endpoints,
 *                           coverage, privacyRoute, privacyRouteExists, cookieSection, cookie, operator, logs,
 *                           authority, authorities, logsPreview, stale, pageOwnParts } | 400
 *
 * pageOwnParts: whether the privacy page holds anything of the author's beside its generated blocks (its Delete then
 * keeps the page and its route); null with no page.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyScanHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyPageHelpers.php';

$params = $trimParametersManagement->params();

$lang = $params['lang'] ?? null;
if ($lang !== null && !qs_project_has_language($lang)) {
    qs_language_not_in_project_response($lang, 'lang')->send();
}

$status = privacyBuildStatus($lang);
$reg = loadPrivacyRegistry();

// The page's settings, each text that differs by language as each language's pages show it ('' where none).
$perLanguage = static function (string $key) use ($status): array {
    $out = [];
    foreach ($status['languages'] as $code) {
        $out[$code] = (string) (qs_translation_shown_word((string) $code, $key) ?? '');
    }
    return $out;
};
// The notice link's words: the author's while in use, '' in every language once given up (the default reads then).
$status['operator'] = $reg['operator'] + ['noticeLabel' => $reg['operator']['ownNoticeWords']
    ? $perLanguage(PRIVACY_NOTICE_LABEL_KEY) : array_fill_keys($status['languages'], '')];
$status['logs'] = ['mode' => $reg['logs']['mode'] ?? null, 'retention' => $reg['logs']['retention'] ?? null,
    'custom' => $perLanguage(PRIVACY_LOGS_CUSTOM_KEY)];
$status['authority'] = $reg['authority'];
$status['authorities'] = privacyAuthoritiesOffered($status['lang']);
$status['logsPreview'] = privacyLogsPreview($reg, $status['lang']);
$status['stale'] = privacyPolicyStale($reg);
$status['pageOwnParts'] = $status['privacyRouteExists']
    ? policyPageOwnParts(array_values(array_filter(explode('/', trim((string) $reg['privacyRoute'], '/')), 'strlen')), PRIVACY_POLICY_GENERATOR) : null;

ApiResponse::create(200, 'success')
    ->withMessage('Privacy status')
    ->withData($status)
    ->send();
