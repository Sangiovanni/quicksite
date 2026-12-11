<?php
/**
 * setPrivacyOperator Command — say who runs the site, for the privacy page's "Who runs this site" section and the
 * contact its "Your rights" section gives.
 *
 * @method POST
 * @route  /management/setPrivacyOperator
 * @auth   required (write permission)
 *
 * Body (each field optional, at least one given; a field given replaces what is held, an empty text clears it):
 *   { "name": "Sangio", "kind": "natural" | "legal" | null, "contact": "contact@example.com",
 *     "noticeUrl": "https://example.com/legal", "noticeLabel": "Example", "lang": "en" }
 *   name         the person or the organisation running the site, as the page shows it in every language; with
 *                none, the page has no "Who runs this site" section
 *   kind         a natural person or a legal person (a company, an association); null says neither
 *   contact      an e-mail address: the page links it (mailto:) here and in "Your rights"
 *   noticeUrl    where the legal notice is: an http(s) address, or an address of the site (/legal)
 *   noticeLabel  the notice link's words, a word of the site written in `lang` (one of the project's languages) or,
 *                without it, in every language. Until the author gives some, the link reads "<name>'s website", the
 *                name the notice's server's as declared (setPrivacyHost), else the server itself, or "this site" for a
 *                notice inside the site. Empty with `lang`: that language reads the default words, written at once;
 *                empty without it: every language reads them from the next generation, the page keeping the
 *                author's words until then
 *
 * Nothing is written into a page: the privacy page shows it once generated again.
 *
 * @return ApiResponse 200 { operator: { name, kind, contact, noticeUrl } } | 400
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyPageHelpers.php'; // privacyNoticeDefaultWords
require_once SECURE_FOLDER_PATH . '/src/functions/startingTexts.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

$params = $trimParametersManagement->params();

$fields = ['name', 'kind', 'contact', 'noticeUrl', 'noticeLabel'];
if (array_intersect($fields, array_keys($params)) === []) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Give at least one of: ' . implode(', ', $fields))
        ->withErrors([['field' => 'name', 'reason' => 'missing']])
        ->send();
}
$invalid = static function (string $field, string $message): void {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage($message)
        ->withErrors([['field' => $field, 'reason' => 'invalid']])
        ->send();
};
// A text a page shows: one line, no control character, at most 200 characters.
$text = static function (string $field) use ($params, $invalid): ?string {
    if (!array_key_exists($field, $params)) {
        return null;
    }
    $value = $params[$field];
    if ($value === null) {
        return '';
    }
    if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || mb_strlen(trim($value)) > 200) {
        $invalid($field, "$field must be a text of one line, at most 200 characters");
    }
    return trim($value);
};

$name = $text('name');
$contact = $text('contact');
if ($contact !== null && $contact !== '' && filter_var($contact, FILTER_VALIDATE_EMAIL) === false) {
    $invalid('contact', 'contact must be an e-mail address (contact@example.com)');
}
$noticeUrl = $text('noticeUrl');
if ($noticeUrl !== null && $noticeUrl !== '') {
    $form = qs_address_form($noticeUrl)['form'];
    if (!($form === 'root' || ($form === 'absolute' && preg_match('#^https?://#i', $noticeUrl) === 1))) {
        $invalid('noticeUrl', 'noticeUrl must be an http(s) address (https://example.com/legal) or an address of the site (/legal)');
    }
}
$noticeLabel = $text('noticeLabel');
$kindGiven = array_key_exists('kind', $params);
$kind = $params['kind'] ?? null;
if ($kind === '') {
    $kind = null;
}
if ($kindGiven && $kind !== null && !in_array($kind, PRIVACY_OPERATOR_KINDS, true)) {
    ApiResponse::create(400, 'validation.invalid')
        ->withMessage('kind must be "natural", "legal" or null')
        ->withErrors([['field' => 'kind', 'reason' => 'invalid', 'expected' => implode('|', PRIVACY_OPERATOR_KINDS) . '|null']])
        ->send();
}
$lang = $params['lang'] ?? null;
if ($lang !== null && !qs_project_has_language($lang)) {
    qs_language_not_in_project_response($lang, 'lang')->send();
}

$reg = loadPrivacyRegistry();
foreach (['name' => $name, 'contact' => $contact, 'noticeUrl' => $noticeUrl] as $field => $value) {
    if ($value !== null) {
        $reg['operator'][$field] = $value;
    }
}
if ($kindGiven) {
    $reg['operator']['kind'] = $kind;
}
// The author's words in use from a text; given up everywhere by an empty text with no language (the page keeps
// them until its next generation, so it never names a word that is gone).
if ($noticeLabel !== null && $noticeLabel !== '') {
    $reg['operator']['ownNoticeWords'] = true;
} elseif ($noticeLabel === '' && $lang === null) {
    $reg['operator']['ownNoticeWords'] = false;
}
if (!savePrivacyRegistry($reg)) {
    qs_small_write_send_refusal();
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage('Failed to write the privacy registry')
        ->send();
}
if ($noticeLabel !== null && $noticeLabel !== '') {
    $refused = privacyWriteWord(PRIVACY_NOTICE_LABEL_KEY, $lang, $noticeLabel);
    if ($refused !== null) {
        qs_translation_write_refusal_response($refused)->send();
    }
} elseif ($noticeLabel === '' && $lang !== null && $reg['operator']['ownNoticeWords'] === true) {
    // One language gives its words up: it reads the default words at once, in its own language.
    $default = privacyNoticeDefaultWords($reg);
    $text = qs_starting_word($lang, $default['word'], $default['params'] ?? []);
    if ($text !== null) {
        $refused = privacyWriteWord(PRIVACY_NOTICE_LABEL_KEY, $lang, $text);
        if ($refused !== null) {
            qs_translation_write_refusal_response($refused)->send();
        }
    }
}

$operator = privacyNormaliseOperator($reg['operator']);
ApiResponse::create(200, 'success')
    ->withMessage($operator['name'] !== '' ? "The site is run by {$operator['name']}" : 'No one is named as running the site')
    ->withData(['operator' => $operator])
    ->send();
