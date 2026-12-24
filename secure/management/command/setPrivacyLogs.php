<?php
/**
 * setPrivacyLogs Command — choose what the privacy page says the site's servers keep: QuickSite's classic sentences,
 * the author's own text, or nothing. There is no default: until the author chooses, the page has no such section.
 *
 * @method POST
 * @route  /management/setPrivacyLogs
 * @auth   required (write permission)
 *
 * Body:
 *   { "mode": "classic", "retention": "30d" }
 *   { "mode": "custom", "text": "Our host keeps…", "lang": "en" }
 *   { "mode": "none" }
 *   classic    the classic sentences: like any web server, ours keep access logs with the visitor's IP address
 *              for `retention` (a duration: 30d, 6mo, 1y); they cover the servers declared yours that the pages
 *              load from; they are kept only to keep the site secure and working (the site's legitimate interest)
 *              and shared with no one. They state those things for the author: a site on a hosting company's
 *              server, whose logs that company keeps, writes its own text instead. Each sentence is a word of the
 *              site the author may reword.
 *   custom     the author's own text, a word of the site written in `lang` (one of the project's languages) or,
 *              without it, in every language; needed until a language holds one
 *   none       no section
 *
 * Nothing is written into a page: the privacy page shows it once generated again.
 *
 * @return ApiResponse 200 { logs: { mode, retention? } } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

$mode = $params['mode'] ?? null;
if (!in_array($mode, array_merge(PRIVACY_LOGS_MODES, ['none']), true)) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('mode must be "classic", "custom" or "none"')
        ->withErrors([['field' => 'mode', 'reason' => 'invalid', 'expected' => implode('|', PRIVACY_LOGS_MODES) . '|none']])
        ->send();
}
$retention = $params['retention'] ?? null;
if ($retention !== null && !is_string($retention)) {
    qs_type_refusal('retention')->send();
}
if ($mode === 'classic' && (!is_string($retention) || !privacyIsDuration($retention))) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('The classic sentences need a retention: a number from 1 to 9999 and a unit, d, w, mo or y (30d, 6mo, 1y)')
        ->withErrors([['field' => 'retention', 'reason' => $retention === null ? 'missing' : 'invalid']])
        ->send();
}
$lang = $params['lang'] ?? null;
if ($lang !== null && !qs_project_has_language($lang)) {
    qs_language_not_in_project_response($lang, 'lang')->send();
}
$text = $params['text'] ?? null;
if ($text !== null && (!is_string($text) || mb_strlen(trim($text)) > 2000)) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('text must be a text of at most 2000 characters')
        ->withErrors([['field' => 'text', 'reason' => 'invalid']])
        ->send();
}
$text = is_string($text) ? trim($text) : '';
if ($mode === 'custom' && $text === '' && !qs_translation_any_shown_word(PRIVACY_LOGS_CUSTOM_KEY)) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Your own text is needed: no language holds one yet')
        ->withErrors([['field' => 'text', 'reason' => 'missing']])
        ->send();
}

$reg = loadPrivacyRegistry();
$reg['logs'] = $mode === 'none' ? [] : ($mode === 'classic' ? ['mode' => 'classic', 'retention' => $retention]
    : ['mode' => 'custom'] + (isset($reg['logs']['retention']) ? ['retention' => $reg['logs']['retention']] : []));
if (!savePrivacyRegistry($reg)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the privacy registry')
        ->send();
}
if ($mode === 'custom' && $text !== '') {
    $refused = privacyWriteWord(PRIVACY_LOGS_CUSTOM_KEY, $lang, $text);
    if ($refused !== null) {
        qs_translation_write_refusal_response($refused)->send();
    }
}

$said = ['classic' => "the classic sentences, logs kept $retention", 'custom' => 'your own text', 'none' => 'nothing'];
ApiResponse::create(200, 'success')
    ->withMessage('What the servers keep: ' . $said[$mode])
    ->withData(['logs' => $mode === 'none' ? ['mode' => null] : $reg['logs']])
    ->send();
