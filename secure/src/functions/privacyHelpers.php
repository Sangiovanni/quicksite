<?php
require_once __DIR__ . '/utilsManagement.php'; // qs_json_write
require_once __DIR__ . '/projectLanguage.php';
/**
 * privacyHelpers.php — read / write the per-project privacy registry
 * (data/privacy.json). Structure-only (mirrors storage.json): the human-readable
 * collected-data labels + purposes live in translate/ under convention keys
 * (privacy.collected.<id>.label / .purpose). Each language keeps its own words: a
 * write names its language and touches that language's words alone.
 *
 * Shape:
 *   {
 *     "collectedData": ["email", "full-name"],   // datum ids (prose keyed in translate/)
 *     "mappings": {                               // atom (endpoint, field) -> datum id | null
 *       "<apiId>/<endpointId>": { "email": "email", "userId": null }
 *     },
 *     "hosts": {                                  // each outside server, declared once, by its name
 *       "api.example.com":  { "kind": "self", "retention": "30d" },
 *       "hooks.x.com":      { "kind": "third-party", "name": "X", "privacyUrl": "..." },
 *       "my-site.example":  { "kind": "site" }
 *     },
 *     "privacyRoute": "/privacy" | null,          // null until the page is generated
 *     "cookieSection": "auto" | "omit",           // omit = the page's browser-storage section left out
 *     "operator": { "name": "...", "kind": "natural" | "legal", "contact": "a@b.c", "noticeUrl": "https://...",
 *                   "ownNoticeWords": true },        // the notice link reads the author's words, not the default
 *     "logs": { "mode": "classic", "retention": "30d" } | { "mode": "custom" },   // absent: no logs section
 *     "authority": "be" | null,                   // a supervisory authority of the shipped list, by its id
 *     "pageFingerprint": "<sha1>" | null          // what the last generation wrote (the page's staleness)
 *   }
 *
 * A text that differs by language is a word of the site, written by the command that sets it:
 * a third party's name (privacyHostNameKey()), the legal notice link's words
 * (PRIVACY_NOTICE_LABEL_KEY), the author's own logs text (PRIVACY_LOGS_CUSTOM_KEY). The
 * registry keeps a third party's `name` as the text a language with no word of its own is
 * given when the page is generated.
 *
 * A datum's recipient is DERIVED, never stored: atom -> endpoint -> baseUrl ->
 * its server -> that server's declaration. The mapping holds only (endpoint, field)
 * -> datum id.
 *
 * A SERVER IS DECLARED ONCE, UNDER ITS NAME (privacyHostKey()): the declaration covers
 * every address on it, an API's base address and a page's picture or link alike. A key
 * written as a whole address is read as its server, the first one of a server kept.
 * Three kinds: `self`, a server the author operates; `third-party`, anyone else's;
 * `site`, the site itself under one of its own names: an address on it is internal,
 * as a relative one is (privacySiteHosts() is the list the address rule takes).
 */

if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/siteSources.php'; // qs_address_form: a server's name

const PRIVACY_HOST_KINDS    = ['site', 'self', 'third-party'];
const PRIVACY_COOKIE_SECTION = ['auto', 'omit'];
// Who runs the site: a natural person or a legal person (a company, an association).
const PRIVACY_OPERATOR_KINDS = ['natural', 'legal'];
// What the page says the servers keep: the classic sentences, or the author's own text. No default: until the
// author chooses, the page has no such section.
const PRIVACY_LOGS_MODES = ['classic', 'custom'];
// The site words the commands write, per language.
const PRIVACY_NOTICE_LABEL_KEY = 'privacy.operator.notice_label';
const PRIVACY_LOGS_CUSTOM_KEY  = 'privacy.logs.custom';

function getPrivacyRegistryPath(?string $projectPath = null): string {
    return ($projectPath ?? PROJECT_PATH) . '/data/privacy.json';
}

/**
 * Load the registry, normalised to the full shape (safe defaults): the bound project's, or
 * a named project folder's for a reader outside a command (the editor's page).
 */
function loadPrivacyRegistry(?string $projectPath = null): array {
    $path = getPrivacyRegistryPath($projectPath);
    $reg = [];
    if (file_exists($path)) {
        $raw = @file_get_contents($path);
        $decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $reg = $decoded;
        }
    }
    if (!isset($reg['collectedData']) || !is_array($reg['collectedData'])) $reg['collectedData'] = [];
    if (!isset($reg['mappings']) || !is_array($reg['mappings']))           $reg['mappings'] = [];
    if (!isset($reg['hosts']) || !is_array($reg['hosts']))                 $reg['hosts'] = [];
    // Each declaration under its server's name: a key that names no server is left out.
    $hosts = [];
    foreach ($reg['hosts'] as $key => $declaration) {
        $host = privacyHostKey((string) $key);
        if ($host !== null && !isset($hosts[$host]) && is_array($declaration)) {
            $hosts[$host] = $declaration;
        }
    }
    $reg['hosts'] = $hosts;
    if (!isset($reg['cookieSection']) || !in_array($reg['cookieSection'], PRIVACY_COOKIE_SECTION, true)) $reg['cookieSection'] = 'auto';
    if (!array_key_exists('privacyRoute', $reg))                           $reg['privacyRoute'] = null;
    $reg['operator'] = privacyNormaliseOperator($reg['operator'] ?? null);
    $reg['logs'] = privacyNormaliseLogs($reg['logs'] ?? null);
    $reg['authority'] = is_string($reg['authority'] ?? null) && $reg['authority'] !== '' ? $reg['authority'] : null;
    $reg['pageFingerprint'] = is_string($reg['pageFingerprint'] ?? null) && $reg['pageFingerprint'] !== '' ? $reg['pageFingerprint'] : null;
    return $reg;
}

/** Who runs the site, as the registry keeps it: each field a text ('' when unset), `kind` one of PRIVACY_OPERATOR_KINDS or null. */
function privacyNormaliseOperator($operator): array {
    $operator = is_array($operator) ? $operator : [];
    $out = [];
    foreach (['name', 'contact', 'noticeUrl'] as $field) {
        $out[$field] = is_string($operator[$field] ?? null) ? trim($operator[$field]) : '';
    }
    $out['kind'] = in_array($operator['kind'] ?? null, PRIVACY_OPERATOR_KINDS, true) ? $operator['kind'] : null;
    $out['ownNoticeWords'] = ($operator['ownNoticeWords'] ?? false) === true;
    return $out;
}

/**
 * What the page says the servers keep: [] until the author chooses; classic holds a duration; custom keeps the
 * classic duration it was chosen over, if any, so the panel can offer it again for the classic sentences.
 */
function privacyNormaliseLogs($logs): array {
    $mode = is_array($logs) ? ($logs['mode'] ?? null) : null;
    if ($mode === 'custom') {
        $retention = $logs['retention'] ?? null;
        return is_string($retention) && privacyIsDuration($retention) ? ['mode' => 'custom', 'retention' => $retention] : ['mode' => 'custom'];
    }
    if ($mode === 'classic' && is_string($logs['retention'] ?? null) && privacyIsDuration($logs['retention'])) {
        return ['mode' => 'classic', 'retention' => $logs['retention']];
    }
    return [];
}

/**
 * Whether a text is a duration as the storage registry writes one (a number from 1 to 9999 and a unit of
 * CONSENT_RETENTION_UNITS: 30d, 6mo, 1y): the one rule a retention follows on both pages.
 */
function privacyIsDuration(string $value): bool {
    require_once __DIR__ . '/consentLayerHelpers.php';
    return consentRetentionDuration($value) !== null;
}

/** The site word holding a declared server's name, per language (setPrivacyHost writes it; the privacy page reads it). */
function privacyHostNameKey(string $host): string {
    return 'privacy.host.' . _privacySanitizeId($host) . '.name';
}

/**
 * A site word written in one language, or in every language a write of the site's words reaches ($lang null:
 * qs_translation_write_languages()), through the shared writer (its copy into default.json by its own rule).
 * Null once written; else the writer's refusal, for qs_translation_write_refusal_response().
 */
function privacyWriteWord(string $key, ?string $lang, string $text): ?array {
    $langs = $lang !== null ? [$lang] : array_column(qs_translation_write_languages(), 'lang');
    foreach ($langs as $code) {
        $written = writeTranslationsToFile((string) $code, convertDotNotationToNested([$key => $text]), false);
        if (!$written['ok']) {
            return $written;
        }
    }
    return null;
}

/** Write the registry. Creates data/ if missing. Empty maps encode as {} not []. */
function savePrivacyRegistry(array $reg): bool {
    $path = getPrivacyRegistryPath();
    $cd = (isset($reg['collectedData']) && is_array($reg['collectedData']))
        ? array_values(array_unique(array_filter($reg['collectedData'], 'is_string'))) : [];
    sort($cd);

    // A top-level field an older registry carries (a description language) is read as
    // nothing and not written back.
    $out = [];
    $out['collectedData'] = $cd;
    $out['mappings']      = (isset($reg['mappings']) && is_array($reg['mappings']) && !empty($reg['mappings'])) ? $reg['mappings'] : (object) [];
    $out['hosts']         = (isset($reg['hosts']) && is_array($reg['hosts']) && !empty($reg['hosts'])) ? $reg['hosts'] : (object) [];
    $out['cookieSection'] = (isset($reg['cookieSection']) && in_array($reg['cookieSection'], PRIVACY_COOKIE_SECTION, true)) ? $reg['cookieSection'] : 'auto';
    $out['privacyRoute']  = (isset($reg['privacyRoute']) && is_string($reg['privacyRoute']) && $reg['privacyRoute'] !== '') ? $reg['privacyRoute'] : null;
    // The page's settings, each written only once it holds something.
    $operator = privacyNormaliseOperator($reg['operator'] ?? null);
    if (array_filter($operator, static fn($v): bool => $v !== '' && $v !== null && $v !== false) !== []) {
        $out['operator'] = $operator;
    }
    $logs = privacyNormaliseLogs($reg['logs'] ?? null);
    if ($logs !== []) {
        $out['logs'] = $logs;
    }
    if (is_string($reg['authority'] ?? null) && $reg['authority'] !== '') {
        $out['authority'] = $reg['authority'];
    }
    if (is_string($reg['pageFingerprint'] ?? null) && $reg['pageFingerprint'] !== '') {
        $out['pageFingerprint'] = $reg['pageFingerprint'];
        if (is_array($reg['pageNoticeSeed'] ?? null)) {
            $out['pageNoticeSeed'] = $reg['pageNoticeSeed'];
        }
    }

    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    // The size check, write by write (the registry is saved inside chains of
    // helpers); a refusal is answered by the command (qs_small_write_refused).
    require_once __DIR__ . '/quota.php';
    if (!qs_small_write_guard($path, qs_json_size($out, $flags))) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return qs_json_write($path, $out, $flags, LOCK_EX);
}

/** Project languages plus the synthetic `default` bucket. */
function privacyAllLangs(): array {
    $langs = qs_project_language_codes();
    $langs[] = 'default';
    return array_values(array_unique(array_filter($langs, fn($l) => is_string($l) && $l !== '')));
}

// ---- collected-data prose (translate/ convention keys) --------------------

function _privacySanitizeId(string $id): string {
    return preg_replace('/[^a-z0-9_]/i', '_', $id);
}
function privacyLabelKey(string $id): string {
    return 'privacy.collected.' . _privacySanitizeId($id) . '.label';
}
function privacyPurposeKey(string $id): string {
    return 'privacy.collected.' . _privacySanitizeId($id) . '.purpose';
}

/**
 * A datum's label / purpose in $lang, as that language's pages show it
 * (qs_translation_shown_word(): default.json on a one-language project); null when
 * the language has none — another language's word is never offered in its place.
 */
function privacyDatumLabel(string $id, string $lang): ?string {
    return qs_translation_shown_word($lang, privacyLabelKey($id));
}
function privacyDatumPurpose(string $id, string $lang): ?string {
    return qs_translation_shown_word($lang, privacyPurposeKey($id));
}

/**
 * Write a datum's label + purpose into translate/<lang> (skips empty values): $lang is
 * one of the project's languages, checked by the caller. Null once written; else the
 * shared writer's refusal, for the command to answer with
 * qs_translation_write_refusal_response().
 */
function privacyWriteDatumText(string $id, string $lang, ?string $label, ?string $purpose): ?array {
    $flat = [];
    if (is_string($label) && $label !== '')     $flat[privacyLabelKey($id)] = $label;
    if (is_string($purpose) && $purpose !== '') $flat[privacyPurposeKey($id)] = $purpose;
    if (!empty($flat)) {
        $written = writeTranslationsToFile($lang, convertDotNotationToNested($flat), false);
        if (!$written['ok']) {
            return $written;
        }
    }
    return null;
}

/** Remove a datum's label + purpose keys from every project language. */
function privacyClearDatumText(string $id): void {
    foreach (privacyAllLangs() as $lang) {
        translationUnsetKey($lang, privacyLabelKey($id));
        translationUnsetKey($lang, privacyPurposeKey($id));
    }
}

// ---- collected-data CRUD --------------------------------------------------

function privacyAddDatum(array &$reg, string $id): bool {
    if ($id === '' || in_array($id, $reg['collectedData'], true)) {
        return false;
    }
    $reg['collectedData'][] = $id;
    return true;
}

/** Remove a datum + null out any mappings that referenced it. */
function privacyRemoveDatum(array &$reg, string $id): void {
    $reg['collectedData'] = array_values(array_filter($reg['collectedData'], fn($d) => $d !== $id));
    foreach ($reg['mappings'] as $endpoint => $fields) {
        if (!is_array($fields)) continue;
        foreach ($fields as $field => $datum) {
            if ($datum === $id) {
                $reg['mappings'][$endpoint][$field] = null;
            }
        }
    }
}

// ---- atom -> datum mapping ------------------------------------------------

/** Set the datum a scanned atom (endpoint, field) maps to. null = unset. */
function privacySetMapping(array &$reg, string $endpoint, string $field, ?string $datumId): void {
    if (!isset($reg['mappings'][$endpoint]) || !is_array($reg['mappings'][$endpoint])) {
        $reg['mappings'][$endpoint] = [];
    }
    $reg['mappings'][$endpoint][$field] = $datumId;
}
function privacyGetMapping(array $reg, string $endpoint, string $field): ?string {
    $d = $reg['mappings'][$endpoint][$field] ?? null;
    return is_string($d) && $d !== '' ? $d : null;
}

// ---- the declared servers --------------------------------------------------

/**
 * The server an address names, as qs_address_form() reads it; null for an address that
 * names none (a relative one, a root one, any scheme with no server).
 */
function privacyAddressHost(string $address): ?string {
    $form = qs_address_form(qs_address_trim($address));
    return ($form['form'] === 'absolute' && $form['host'] !== '') ? $form['host'] : null;
}

/**
 * The name a server is declared under, from its name or from any address on it: the
 * address's server as qs_address_form() reads it (lower case, a port kept), or the
 * text itself when it is a bare name (`api.example.com`, `localhost:8080`). Null when
 * it names no server: a relative address is the site's own, and needs no declaration.
 */
function privacyHostKey(string $hostOrAddress): ?string {
    $text = qs_address_trim($hostOrAddress);
    if (qs_address_form($text)['form'] === 'absolute') {
        return privacyAddressHost($text);
    }
    // A bare name: letters, digits, dots and hyphens (a bracketed IPv6 address too), an optional port.
    if (preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?$/iD', $text) === 1) {
        return rtrim(strtolower($text), '.');
    }
    return null;
}

/**
 * Declare a server: kind = site | self | third-party; name/url stored for third parties, a
 * retention (a duration, privacyIsDuration()) for a server the author operates, which
 * otherwise keeps its logs as long as the site does. A server declared again keeps its place
 * in the order of declaration. $host is a server's name or any address on it; false when it
 * names none.
 */
function privacySetHost(array &$reg, string $host, string $kind, ?string $name = null, ?string $privacyUrl = null, ?string $retention = null): bool {
    $key = privacyHostKey($host);
    if ($key === null) {
        return false;
    }
    $kind = in_array($kind, PRIVACY_HOST_KINDS, true) ? $kind : 'self';
    $h = ['kind' => $kind];
    if ($kind === 'third-party') {
        if (is_string($name) && $name !== '')             $h['name'] = $name;
        if (is_string($privacyUrl) && $privacyUrl !== '') $h['privacyUrl'] = $privacyUrl;
    }
    if ($kind === 'self' && is_string($retention) && privacyIsDuration($retention)) {
        $h['retention'] = $retention;
    }
    $reg['hosts'][$key] = $h;
    return true;
}

/** How a server is declared (by its name or any address on it), or null when it is not. */
function privacyHostKind(array $reg, string $host): ?string {
    $key = privacyHostKey($host);
    $k = $key !== null ? ($reg['hosts'][$key]['kind'] ?? null) : null;
    return in_array($k, PRIVACY_HOST_KINDS, true) ? $k : null;
}

/** Forget a server's declaration (by its name or any address on it); false when it had none. */
function privacyForgetHost(array &$reg, string $host): bool {
    $key = privacyHostKey($host);
    if ($key === null || !isset($reg['hosts'][$key])) {
        return false;
    }
    unset($reg['hosts'][$key]);
    return true;
}

/**
 * The servers declared as the site itself, in the order declared: what qs_address_outside() and
 * qs_site_sources() take as the site's own.
 * @return string[]
 */
function privacySiteHosts(array $reg): array {
    return array_map('strval', array_keys(array_filter(privacyDeclaredHosts($reg), static fn(string $kind): bool => $kind === 'site')));
}

/**
 * Every declared server: its name => how it is declared.
 * @return array<string, string>
 */
function privacyDeclaredHosts(array $reg): array {
    $declared = [];
    foreach ($reg['hosts'] as $host => $declaration) {
        $kind = is_array($declaration) ? ($declaration['kind'] ?? null) : null;
        if (in_array($kind, PRIVACY_HOST_KINDS, true)) {
            $declared[(string) $host] = $kind;
        }
    }
    return $declared;
}
