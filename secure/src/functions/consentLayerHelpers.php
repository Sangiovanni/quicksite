<?php
/**
 * consentLayerHelpers.php — generate + render the consent banner + popup.
 *
 * The banner/popup are ordinary QuickSite structures (templates/model/json/
 * consent-banner.json + consent-popup.json), seeded from the registry, rendered
 * globally like menu/footer, and styleable/editable in the existing tools. They
 * carry reserved data-attributes that qs.js wires:
 *
 *   #qs-consent-banner / #qs-consent-popup  — reserved container ids
 *   [data-consent-action="accept-all|refuse-all|customize|save|close"]
 *                                            — every action inside the banner and
 *                                              the popup; anywhere else only
 *                                              customize, which reopens the
 *                                              preferences (the cookie-policy
 *                                              page carries one)
 *   [data-consent-toggle="<category>"]       — per-category checkbox in the popup;
 *                                              qs.js shows its row while the
 *                                              category has a declared key
 *   [data-consent-asks]                      — on the cookie-policy page: shown only
 *                                              on a site that asks its visitors
 *                                              anything (qs_consent_asks()); valued
 *                                              "false", only on a site with nothing
 *                                              to ask. Written only while the
 *                                              consent layer is on (consentLayerOn()):
 *                                              with no layer no script hides them
 *
 * Visible copy uses translation keys (textKey) so the layer shows in the
 * visitor's language from day one. Their words are in
 * <secure>/src/translations/<lang>.json, read by key (qs_starting_words_seed()).
 */

if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/storageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';

const CONSENT_BANNER_FILE = '/templates/model/json/consent-banner.json';
const CONSENT_POPUP_FILE  = '/templates/model/json/consent-popup.json';
// Categories that can be consent-gated (essential is always-on, shown locked).
const CONSENT_TOGGLE_CATEGORIES = ['functional', 'analytics', 'marketing'];
// The retention presets a storage key can hold, as the registry stores them. The panel's Storage dialog offers the
// same list (storage.js RETENTION_PRESETS): the two change together. Each has a word in the starting-word files,
// consent.policy.retention_<preset>.
const CONSENT_RETENTION_PRESETS = ['session', '1d', '7d', '30d', '90d', '1y', 'persistent', 'signout'];
// A retention may also be a duration, a whole number from 1 to 9999 and one of these units (days, weeks, months, years),
// stored as written here: 13mo, 2w. The dialog writes it from its number and unit fields (storage.js RETENTION_UNITS,
// the same list). Its word is the unit's counted word, consent.duration.<unit>.one / .other. Any other retention is a
// text the registry holds (typed before, or sent through the API), shown as written.
const CONSENT_RETENTION_UNITS = ['d', 'w', 'mo', 'y'];

function consentBannerPath(): string { return PROJECT_PATH . CONSENT_BANNER_FILE; }
function consentPopupPath(): string  { return PROJECT_PATH . CONSENT_POPUP_FILE; }

/** True once the author has generated the layer (files on disk). */
function consentLayerGenerated(): bool {
    return file_exists(consentBannerPath()) && file_exists(consentPopupPath());
}

/**
 * Forget the cookie policy's route, and take the banner's link to it away: the banner has no dead link
 * once the page is gone (consentBannerLinkPolicy()). Each write passes the size check
 * (qs_small_write_guard), so the caller answers qs_small_write_send_refusal() as it does for its own.
 */
function consentForgetPolicyRoute(array $config): void {
    require_once __DIR__ . '/quota.php';
    saveConsentConfig(array_merge($config, ['policyRoute' => null]));
    qs_small_write_send_refusal();
    consentBannerLinkPolicy(null);
}

/**
 * The generated banner's link to the cookie page set to $route, or taken away (null), and nothing else of the
 * banner changed: an author may have restyled or reworded it in the editor. The link is the node classed
 * qs-consent-banner__policy; with none and a route, one is added at the end of the banner's text
 * (qs-consent-banner__text), as buildConsentBannerStructure() writes it. A banner that does not exist yet, or
 * holds neither node, is left as it is: generateConsentLayer writes the link with the banner. The write passes
 * the size check; a refusal is answered here.
 */
function consentBannerLinkPolicy(?string $route): void {
    require_once __DIR__ . '/quota.php';
    $path = consentBannerPath();
    if (!is_file($path)) {
        return;
    }
    $banner = json_decode((string) @file_get_contents($path), true);
    if (!is_array($banner)) {
        return;
    }
    $hasClass = static function ($node, string $class): bool {
        $value = is_array($node) ? ($node['params']['class'] ?? null) : null;
        return is_string($value) && in_array($class, preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY), true);
    };
    $found = false;
    // Each link node set or removed where it stands.
    $walk = static function (array $nodes) use (&$walk, &$found, $hasClass, $route): array {
        $out = [];
        foreach ($nodes as $key => $node) {
            if ($hasClass($node, 'qs-consent-banner__policy')) {
                $found = true;
                if ($route === null) {
                    continue;
                }
                $node['params']['href'] = $route;
            } elseif (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $walk($node['children']);
            }
            $out[$key] = $node;
        }
        return array_is_list($nodes) ? array_values($out) : $out;
    };
    $changed = $walk($banner);
    if (!$found && $route !== null) {
        // No link yet: one at the end of the banner's text.
        $add = static function (array $nodes) use (&$add, $hasClass, $route): array {
            foreach ($nodes as $key => $node) {
                if ($hasClass($node, 'qs-consent-banner__text')) {
                    $nodes[$key]['children'] = array_merge(is_array($node['children'] ?? null) ? $node['children'] : [],
                        [_cNode('a', ['href' => $route, 'class' => 'qs-consent-banner__policy'], [_cText('consent.banner.policy_link')])]);
                    return $nodes;
                }
                if (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                    $nodes[$key]['children'] = $add($node['children']);
                }
            }
            return $nodes;
        };
        $changed = $add($changed);
    }
    if ($changed === $banner) {
        return;
    }
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if (!qs_small_write_guard($path, qs_json_size($changed, $flags, "\n"))) {
        qs_small_write_send_refusal();
    }
    qs_json_write($path, $changed, $flags, "\n");
}

/** Whether a route (slash path) currently exists in the ROUTES structure. */
function consentRouteExists(string $route): bool {
    if (!defined('ROUTES') || !is_array(ROUTES)) return false;
    $segs = array_values(array_filter(explode('/', trim($route, '/')), fn($s) => $s !== ''));
    if (empty($segs)) return false;
    $cur = ROUTES;
    foreach ($segs as $s) {
        if (!is_array($cur) || !isset($cur[$s])) return false;
        $cur = $cur[$s];
    }
    return true;
}

/** Distinct non-essential categories actually declared in the registry. */
function consentDeclaredCategories(): array {
    $items = loadStorageRegistry()['items'];
    $found = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $cat = $item['category'] ?? 'functional';
        if ($cat !== 'essential' && in_array($cat, CONSENT_TOGGLE_CATEGORIES, true) && !in_array($cat, $found, true)) {
            $found[] = $cat;
        }
    }
    // Keep canonical order.
    return array_values(array_filter(CONSENT_TOGGLE_CATEGORIES, function ($c) use ($found) {
        return in_array($c, $found, true);
    }));
}

/** Small node helpers keep the structure trees readable. */
function _cNode(string $tag, array $params = [], array $children = []): array {
    $n = ['tag' => $tag];
    if (!empty($params)) $n['params'] = $params;
    if (!empty($children)) $n['children'] = $children;
    return $n;
}
function _cText(string $key): array { return ['textKey' => $key]; }
function _cRaw(string $literal): array { return ['textKey' => '__RAW__' . $literal]; }

/**
 * A retention read as a duration (CONSENT_RETENTION_UNITS): ['count' => 13, 'unit' => 'mo'] for "13mo", null for
 * anything else (a preset that is not a number, a text the key holds, none).
 */
function consentRetentionDuration(string $retention): ?array {
    $units = implode('|', array_map(fn($u) => preg_quote($u, '/'), CONSENT_RETENTION_UNITS));
    if (!preg_match('/^([1-9][0-9]{0,3})(' . $units . ')$/D', $retention, $m)) {
        return null;
    }
    return ['count' => (int) $m[1], 'unit' => $m[2]];
}

/**
 * A storage key's retention cell: a preset or a duration reads its word in the page's language, through the key
 * consent.policy.retention_<value> (the stored value is unchanged); any other text the key holds shows as written, none a
 * dash. A preset's word is in the starting-word files; a duration's is seeded with the page (consentRetentionSeedEntries()).
 */
function consentRetentionCell($retention): array {
    $retention = is_scalar($retention) ? (string) $retention : '';
    if (in_array($retention, CONSENT_RETENTION_PRESETS, true) || consentRetentionDuration($retention) !== null) {
        return _cText('consent.policy.retention_' . $retention);
    }
    return _cRaw($retention !== '' ? $retention : '—');
}

/**
 * The words a cookie policy's durations need, as qs_starting_words_seed() entries: for each duration the registry
 * holds that is not a preset, its key consent.policy.retention_<value> and the unit's counted word, filled with the
 * number, in each language the pages read ("13 months", "13 mois"; a language with no starting-word file in English).
 * The form is chosen by the number: 1 takes `.one`, every other number `.other`, which is English's and French's rule
 * for the numbers a duration can hold.
 */
function consentRetentionSeedEntries(array $items): array {
    $entries = [];
    foreach ($items as $item) {
        $retention = is_array($item) && is_scalar($item['retention'] ?? null) ? (string) $item['retention'] : '';
        if ($retention === '' || in_array($retention, CONSENT_RETENTION_PRESETS, true)) {
            continue;
        }
        $entry = consentDurationSeedEntry('consent.policy.retention_' . $retention, $retention);
        if ($entry !== null) $entries[$retention] = $entry;
    }
    return array_values($entries);
}

/** A policy's translated word for a stored duration. */
function consentDurationSeedEntry(string $key, string $value): ?array {
    $duration = consentRetentionDuration($value);
    return $duration === null ? null : ['key' => $key,
        'word' => 'consent.duration.' . $duration['unit'] . ($duration['count'] === 1 ? '.one' : '.other'),
        'params' => ['count' => $duration['count']]];
}

/** Banner structure (array of one root node). */
function buildConsentBannerStructure(?string $policyRoute): array {
    $textChildren = [_cText('consent.banner.message')];
    if ($policyRoute) {
        $textChildren[] = _cNode('a', [
            'href' => $policyRoute,
            'class' => 'qs-consent-banner__policy',
        ], [_cText('consent.banner.policy_link')]);
    }
    return [
        _cNode('div', [
            'id' => 'qs-consent-banner',
            'class' => 'qs-consent-banner',
            'role' => 'region',
            'aria-label' => 'consent.banner.aria_label',
            'hidden' => true,
        ], [
            _cNode('p', ['class' => 'qs-consent-banner__text'], $textChildren),
            _cNode('div', ['class' => 'qs-consent-banner__actions'], [
                _cNode('button', ['type' => 'button', 'class' => 'qs-consent-btn qs-consent-btn--ghost', 'data-consent-action' => 'refuse-all'], [_cText('consent.action.refuse_all')]),
                _cNode('button', ['type' => 'button', 'class' => 'qs-consent-btn qs-consent-btn--ghost', 'data-consent-action' => 'customize'], [_cText('consent.action.customize')]),
                _cNode('button', ['type' => 'button', 'class' => 'qs-consent-btn qs-consent-btn--primary', 'data-consent-action' => 'accept-all'], [_cText('consent.action.accept_all')]),
            ]),
        ]),
    ];
}

/**
 * Popup structure (array of one root node). $categories = declared non-essential.
 *
 * One row per category a visitor can choose, whether or not it has a key now: a category declared
 * later brings the banner back by itself, and its row must be there to choose. A category with no
 * declared key is marked hidden. On a page, qs.js shows a row exactly while its category has a key;
 * with no window.QS_CONSENT (the editor) the rows stay as written here.
 */
function buildConsentPopupStructure(array $categories): array {
    $rows = [];
    // Essential is always-on, shown locked.
    $rows[] = _cNode('div', ['class' => 'qs-consent-row qs-consent-row--locked'], [
        _cNode('span', ['class' => 'qs-consent-row__name'], [_cText('consent.category.essential')]),
        _cNode('span', ['class' => 'qs-consent-row__note'], [_cText('consent.category.essential_note')]),
        _cNode('input', ['type' => 'checkbox', 'class' => 'qs-consent-row__toggle', 'checked' => true, 'disabled' => true]),
    ]);
    foreach (CONSENT_TOGGLE_CATEGORIES as $cat) {
        $rowParams = ['class' => 'qs-consent-row'];
        if (!in_array($cat, $categories, true)) {
            $rowParams['hidden'] = true;
        }
        $rows[] = _cNode('label', $rowParams, [
            _cNode('span', ['class' => 'qs-consent-row__name'], [_cText('consent.category.' . $cat)]),
            _cNode('input', ['type' => 'checkbox', 'class' => 'qs-consent-row__toggle', 'data-consent-toggle' => $cat]),
        ]);
    }
    return [
        _cNode('div', [
            'id' => 'qs-consent-popup',
            'class' => 'qs-consent-popup',
            'role' => 'dialog',
            'aria-modal' => 'true',
            'aria-label' => 'consent.popup.aria_label',
            'hidden' => true,
        ], [
            _cNode('div', ['class' => 'qs-consent-popup__dialog'], [
                _cNode('div', ['class' => 'qs-consent-popup__head'], [
                    _cNode('h2', ['class' => 'qs-consent-popup__title'], [_cText('consent.popup.title')]),
                    _cNode('button', ['type' => 'button', 'class' => 'qs-consent-popup__close', 'data-consent-action' => 'close', 'aria-label' => 'consent.popup.close_label'], [_cRaw('✕')]),
                ]),
                _cNode('p', ['class' => 'qs-consent-popup__intro'], [_cText('consent.popup.intro')]),
                _cNode('div', ['class' => 'qs-consent-popup__rows'], $rows),
                _cNode('div', ['class' => 'qs-consent-popup__actions'], [
                    _cNode('button', ['type' => 'button', 'class' => 'qs-consent-btn qs-consent-btn--ghost', 'data-consent-action' => 'refuse-all'], [_cText('consent.action.refuse_all')]),
                    _cNode('button', ['type' => 'button', 'class' => 'qs-consent-btn qs-consent-btn--primary', 'data-consent-action' => 'save'], [_cText('consent.action.save')]),
                ]),
            ]),
        ]),
    ];
}

/**
 * The OAuth providers THIS project signs visitors in with, as [['name', 'url'|null]], for the
 * sign-in section of a generated cookie or privacy policy. The routes come from the one scan of the
 * project's sign-in routes (qs_oauth_project_routes()); a route that takes its provider from the
 * address names none, so for it every offered provider the project has keys for, in either set,
 * is listed. Only a provider the installation's list offers is listed: a route naming another
 * signs nobody in. The name and the privacy link are the list's (qs_oauth_provider_name(),
 * `privacy_url`); a provider without a link is listed by name. A project that wires no sign-in
 * returns [] (no third-party section).
 */
function consentOAuthLinks(bool $writing = false): array {
    if (!defined('PROJECT_PATH')) return [];
    require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
    $offered = qs_oauth_providers();
    $keys = null;
    $ids = [];
    foreach (qs_oauth_project_routes() as $route) {
        $id = $route['provider'];
        if ($id === null) {
            if ($keys === null) {
                $keys = qs_oauth_keys_read($why);
                if ($writing && $why !== null) {
                    qs_project_key_file_refusal(QS_PROJECT_KEY_FILES['oauth'], $why)->send();
                }
            }
            foreach (array_keys($offered) as $offeredId) {
                if (isset($keys[$offeredId])) $ids[$offeredId] = true;
            }
        } elseif (isset($offered[$id])) {
            $ids[$id] = true;
        }
    }

    $out = [];
    foreach (array_keys($ids) as $id) {
        $entry = $offered[$id];
        $out[] = ['name' => qs_oauth_provider_name((string) $id, $entry), 'url' => $entry['privacy_url'] ?? null];
    }
    return $out;
}

/**
 * The cookies QuickSite itself sets for a visitor of this site, outside the registry and the consent
 * rule, each named by what names it: the consent record, and, on a site that signs visitors in, the
 * sign-in's state store and the signed-in session. A site signs visitors in when consentOAuthLinks()
 * finds a provider through the one scan of its routes ($oauthLinks, its answer), so the rows and the
 * sign-in section say the same thing.
 *
 * The consent record is set only by a visitor's choice, so its row follows the same rule as the
 * policy's button (`onlyWhenAsking`): on the cookie page both are written while the consent layer is
 * on (consentLayerOn()) and carry data-consent-asks, so qs.js shows them exactly while the site asks;
 * with no layer nothing would hide them, so they are not written. generateConsentLayer writes the
 * cookie page's blocks again, so they appear with the layer.
 *
 * @return list<array{name: string, text: string, onlyWhenAsking: bool}> `text` starts the row's two
 *         textKeys: consent.policy.<text>_retention and consent.policy.<text>_description
 */
function consentEngineCookies(array $oauthLinks): array {
    $cookies = [['name' => qs_project_cookie_name(QS_CONSENT_COOKIE), 'text' => 'record', 'onlyWhenAsking' => true]];
    if ($oauthLinks !== []) {
        $cookies[] = ['name' => QS_OAUTH_SESSION_COOKIE, 'text' => 'oauth_session', 'onlyWhenAsking' => false];
        $cookies[] = ['name' => qs_project_cookie_name(QS_OAUTH_COOKIE), 'text' => 'oauth_user', 'onlyWhenAsking' => false];
    }
    return $cookies;
}

/**
 * Whether the consent layer is on (data/consent.json `enabled`): then qs.js reads the site's answer at each page
 * load and shows or hides what carries data-consent-asks. What the cookie page writes its consent parts by.
 */
function consentLayerOn(): bool {
    return !empty(loadConsentConfig()['enabled']);
}

/**
 * Whether this site asks its visitors anything NOW: the consent layer is on and the registry has something to ask
 * (qs_consent_payload()'s `asks`, the one place that says so). What a generated cookie page writes its consent
 * parts by: with no layer nothing opens the preferences and no record is ever set, so the page says nothing of them.
 */
function consentAsksNow(): bool {
    $payload = qs_consent_payload();
    return is_array($payload) && ($payload['asks'] ?? false) === true;
}

/**
 * What QuickSite itself keeps in a visitor's browser for this site, outside the registry, each entry only while it
 * is really kept: the theme switch's key while the switch is on (theme mode and the visitor's own toggle), the
 * consent record while the site asks ($asks), the sign-in's two cookies while a provider is offered ($oauthLinks,
 * consentOAuthLinks()'s answer). ONE list: the cookie page's table, the Storage page's read-only rows
 * (listStorageItems' `builtIn`) and the privacy page's sentence all read it, so they cannot disagree. The table
 * passes whether the consent layer is on (the record's row then written, its carrier showing it only while the site
 * asks); the rows and the sentence pass whether the site asks now, as the record is set only then.
 *
 * @return list<array{id: string, name: string, scope: string, category: string, retention: string,
 *                    description: string, onlyWhenAsking: bool}> `retention` and `description` are text keys
 */
function consentBuiltInEntries(array $oauthLinks, bool $asks): array {
    $entries = [];
    if (defined('PROJECT_NAME') && defined('THEME_MODE_ENABLED') && THEME_MODE_ENABLED
        && defined('THEME_USER_TOGGLE_ENABLED') && THEME_USER_TOGGLE_ENABLED) {
        require_once SECURE_FOLDER_PATH . '/src/functions/runtimeHandoff.php'; // qs_theme_storage_key
        $entries[] = ['id' => 'theme', 'name' => qs_theme_storage_key((string) PROJECT_NAME), 'scope' => 'localStorage',
            'category' => 'essential', 'retention' => 'consent.policy.theme_retention',
            'description' => 'consent.policy.theme_description', 'onlyWhenAsking' => false];
    }
    foreach (consentEngineCookies($oauthLinks) as $cookie) {
        if ($cookie['onlyWhenAsking'] && !$asks) {
            continue;
        }
        $entries[] = ['id' => $cookie['text'], 'name' => $cookie['name'], 'scope' => 'cookie', 'category' => 'essential',
            'retention' => 'consent.policy.' . $cookie['text'] . '_retention',
            'description' => 'consent.policy.' . $cookie['text'] . '_description', 'onlyWhenAsking' => $cookie['onlyWhenAsking']];
    }
    return $entries;
}

/** The generated cookie page's class, and the classes an older generation left behind (COOKIE_POLICY_GENERATOR names its blocks). */
const COOKIE_POLICY_PAGE_CLASS = 'qs-cookie-policy-page';
const COOKIE_POLICY_RETIRED_CLASSES = ['qs-cookie-policy__disclaimer'];

/**
 * The cookie page's blocks, in its order, each one node or null when the page has nothing to say for it
 * (policyMergeBlocks() writes, replaces or removes each): the title, the intro, the way back to the cookie
 * preferences, the table built from the registry and from what QuickSite itself keeps (consentBuiltInEntries()),
 * the line that stands for an empty table, the note on a name's prefix, the sign-in providers' privacy links.
 * Structural copy, per-key descriptions and a retention that is a preset or a duration use textKeys
 * (translatable); a name, a scope and a retention held as any other text are written from the registry and the
 * project's settings as they are at generation (the page is generated again to follow them).
 *
 * The consent parts (the preferences, the record's row, a prefix note that row alone needs) are written only while
 * the consent layer is on ($layerOn, consentLayerOn()), each carrying data-consent-asks: qs.js shows them while the
 * site asks its visitors something and hides them while it asks nothing, so a key declared later shows them at the
 * next page load. With no layer nothing would hide them: they are not written. generateConsentLayer refreshes this
 * page, so they appear with the layer.
 *
 * $oauthLinks = [['name'=>..,'url'=>..|null], ...].
 *
 * @return array<string, ?array> block id => node
 */
function cookiePolicyBlocks(array $items, array $oauthLinks, bool $layerOn, array &$setterSeeds = []): array {
    $hasSetter = false;
    foreach ($items as $item) {
        if (is_array($item) && ($item['scope'] ?? null) === 'cookie' && is_string($item['setBy'] ?? null) && $item['setBy'] !== '') {
            $hasSetter = true;
            break;
        }
    }
    $setterHosts = [];
    $privacy = [];
    if ($hasSetter) {
        require_once __DIR__ . '/privacyHelpers.php';
        $privacy = loadPrivacyRegistry();
        $setterHosts = storageCookieSetterHosts($privacy);
    }

    // Table header row.
    $headCols = ['key', 'scope', 'category', 'retention', 'consent', 'description'];
    if ($hasSetter) $headCols[] = 'set_by';
    $headCells = [];
    foreach ($headCols as $c) {
        $headCells[] = _cNode('th', [], [_cText('consent.policy.col_' . $c)]);
    }
    $thead = _cNode('thead', [], [_cNode('tr', [], $headCells)]);

    // One body row per declared key (stable order).
    //
    // ⚠ THE KEY COLUMN SHOWS THE PHYSICAL NAME, not the declared one. This page
    // is a disclosure document: a visitor who opens devtools to check what the
    // site stores must find what this table says. qs.js writes
    // `qsp_<projectId>_<key>`, so the declared name alone would send them
    // looking for something that is not there.
    //
    // Composed HERE, at generation, from the live project id — never persisted
    // into the registry (see qs_storage_physical_key). There is no rename
    // command. A project copied under a new id rebinds its generated key cells
    // without regenerating the rest of the page.
    ksort($items);
    $bodyRows = [];
    $anyPrefixed = false;
    foreach ($items as $id => $item) {
        if (!is_array($item)) continue;
        $cat = $item['category'] ?? 'functional';
        $consentKey = ($cat === 'essential') ? 'consent.policy.no' : 'consent.policy.yes';
        $scope = (string) ($item['scope'] ?? '');
        $physical = qs_storage_physical_key((string) $id, $scope);
        if ($physical !== (string) $id) {
            $anyPrefixed = true;
        }
        // Description cell references the storage registry's canonical
        // description key (translate/ — storageDescKey), resolved live at render
        // in the page's language. The cell is drawn when any of the project's
        // languages holds a description; empty when none does.
        $hasDesc = storageItemHasDescription((string) $id, $item);
        $cells = [
            _cNode('td', ['class' => 'qs-cookie-policy__key'], [_cRaw($physical)]),
            _cNode('td', [], [_cRaw($scope)]),
            _cNode('td', [], [_cText('consent.category.' . $cat)]),
            _cNode('td', [], [consentRetentionCell($item['retention'] ?? '')]),
            _cNode('td', [], [_cText($consentKey)]),
            _cNode('td', [], $hasDesc ? [_cText(storageDescKey((string) $id))] : []),
        ];
        if ($hasSetter) {
            $setter = $scope === 'cookie' ? ($item['setBy'] ?? '') : '';
            $setterText = [];
            if ($setter === 'site') {
                $setterText[] = _cText('consent.policy.set_by_site');
            } elseif ($setter !== '') {
                $name = ($setterHosts[$setter] ?? null) === 'third-party' ? ($privacy['hosts'][$setter]['name'] ?? '') : '';
                if ($name !== '') {
                    $key = privacyHostNameKey($setter);
                    $setterSeeds[$key] = ['key' => $key, 'text' => $name];
                    $setterText[] = _cText($key);
                } else {
                    $setterText[] = _cRaw($setter);
                }
            }
            $cells[] = _cNode('td', [], $setterText);
        }
        $bodyRows[] = _cNode('tr', [], $cells);
    }

    // What QuickSite itself keeps for a visitor, in the same table: outside the registry and the consent rule, and a
    // visitor checking their browser must find it here. Like every row, each is the setting at generation. The
    // prefix note explains a name a visitor can see: when the consent record is the only name holding the prefix,
    // the note follows that row.
    $prefixOnlyWhenAsking = false;
    $onlyWhenAskingRows = 0;
    foreach (consentBuiltInEntries($oauthLinks, $layerOn) as $entry) {
        if ($entry['onlyWhenAsking']) {
            $onlyWhenAskingRows++;
        }
        if (strpos($entry['name'], 'qsp_') === 0) {
            if ($entry['onlyWhenAsking']) {
                $prefixOnlyWhenAsking = true;
            } else {
                $anyPrefixed = true;
            }
        }
        $cells = [
            _cNode('td', ['class' => 'qs-cookie-policy__key'], [_cRaw($entry['name'])]),
            _cNode('td', [], [_cRaw($entry['scope'])]),
            _cNode('td', [], [_cText('consent.category.' . $entry['category'])]),
            _cNode('td', [], [_cText($entry['retention'])]),
            _cNode('td', [], [_cText('consent.policy.no')]),
            _cNode('td', [], [_cText($entry['description'])]),
        ];
        if ($hasSetter) $cells[] = _cNode('td', [], [_cText('consent.policy.set_by_site')]);
        $bodyRows[] = _cNode('tr', $entry['onlyWhenAsking'] ? ['data-consent-asks' => true] : [], $cells);
    }

    // The table, or the line that stands for it. With no row at all the line says so: "declares" on purpose, as an
    // embed or a hand-written script is not in the registry, so the page cannot say the site stores nothing. When
    // the consent record's row is the table's only row, the table follows it and the line waits hidden beside it:
    // a site that stops asking shows the line in the table's place at once.
    $onlyTheRecord = $onlyWhenAskingRows > 0 && count($bodyRows) === $onlyWhenAskingRows;
    $table = null;
    $none = null;
    if ($bodyRows === []) {
        $none = _cNode('p', ['class' => 'qs-cookie-policy__none'], [_cText('consent.policy.none')]);
    } else {
        $tableParams = ['class' => 'qs-cookie-policy'];
        if ($onlyTheRecord) {
            $tableParams['data-consent-asks'] = true;
            $none = _cNode('p', ['class' => 'qs-cookie-policy__none', 'data-consent-asks' => 'false', 'hidden' => true], [_cText('consent.policy.none')]);
        }
        $table = _cNode('table', $tableParams, [$thead, _cNode('tbody', [], $bodyRows)]);
    }

    // The way back to the cookie preferences, right under the intro: withdrawing consent must be as easy as giving
    // it, and a visitor reading the policy has often come to change their choice. qs.js opens the preferences from
    // any element marked customize. The paragraph carries data-consent-asks, not the button, so a site that stops
    // asking keeps no empty gap.
    $preferences = !$layerOn ? null : _cNode('p', ['class' => 'qs-cookie-policy__preferences', 'data-consent-asks' => true], [
        _cNode('button', [
            'type' => 'button',
            'class' => 'qs-consent-btn qs-consent-btn--primary',
            'data-consent-action' => 'customize',
        ], [_cText('consent.policy.change_preferences')]),
    ]);

    // One sentence explaining the prefix, and only when there is a prefixed key to explain. A visitor comparing
    // this table against their browser sees a name they did not choose; saying why turns an oddity into a disclosure.
    $prefixNote = null;
    if ($anyPrefixed || $prefixOnlyWhenAsking) {
        $noteParams = ['class' => 'qs-cookie-policy__prefix-note'];
        if (!$anyPrefixed) {
            $noteParams['data-consent-asks'] = true;
        }
        $prefixNote = _cNode('p', $noteParams, [_cText('consent.policy.prefix_note')]);
    }

    // OAuth provider privacy-policy links (only when providers exist): one block, a section.
    $oauth = null;
    $liItems = [];
    foreach ($oauthLinks as $p) {
        $name = (string) ($p['name'] ?? '');
        if ($name === '') continue;
        if (!empty($p['url'])) {
            $liItems[] = _cNode('li', [], [
                _cRaw($name . ' — '),
                _cNode('a', ['href' => (string) $p['url'], 'target' => '_blank', 'rel' => 'noopener'], [_cText('consent.policy.provider_link')]),
            ]);
        } else {
            $liItems[] = _cNode('li', [], [_cRaw($name)]);
        }
    }
    if (!empty($liItems)) {
        $oauth = _cNode('section', ['class' => 'qs-cookie-policy__oauth'], [
            _cNode('h2', [], [_cText('consent.policy.oauth_title')]),
            _cNode('p', ['class' => 'qs-cookie-policy__oauth-intro'], [_cText('consent.policy.oauth_intro')]),
            _cNode('ul', ['class' => 'qs-cookie-policy__providers'], $liItems),
        ]);
    }

    return [
        'title'       => _cNode('h1', [], [_cText('consent.policy.title')]),
        'intro'       => _cNode('p', ['class' => 'qs-cookie-policy__intro'], [_cText('consent.policy.intro')]),
        'preferences' => $preferences,
        'table'       => $table,
        'none'        => $none,
        'prefix-note' => $prefixNote,
        'oauth'       => $oauth,
    ];
}

/**
 * The cookie page's blocks as the site's settings make them now: the storage registry, the sign-in providers,
 * whether the consent layer is on. What a generation writes and what the status compares with the page's recorded
 * fingerprint.
 *
 * @return array<string, ?array>
 */
function cookiePolicyCurrentBlocks(): array {
    return cookiePolicyBlocks(loadStorageRegistry()['items'], consentOAuthLinks(), consentLayerOn());
}

/**
 * The cookie page generated at a route: its blocks written into the page (policyPlanGeneration(): replaced where
 * they stand, the whole page on a new route, an empty page or $rebuild), the route and the fingerprint of what was
 * written recorded in data/consent.json (the banner links to the page; the status says when the page no longer
 * matches), its words seeded where the site has none. generateCookiePolicy calls it, and generateConsentLayer to
 * write the page's blocks again when the banner changes what the page must say (never a rebuild). A refusal of the
 * size check, or a value of the page no structure may hold, is answered here.
 *
 * @return array{refused: ?array, answer: ?array} refused: the 409 policyPlanGeneration() gave; answer: what the
 *         command answers
 */
function cookiePolicyGenerate(array $segments, bool $overwrite, bool $rebuild): array {
    require_once __DIR__ . '/policyPageHelpers.php';
    require_once __DIR__ . '/nodeParamPolicy.php';
    require_once __DIR__ . '/quota.php';
    require_once __DIR__ . '/translationHelpers.php';
    // Whether the page may be written at all, decided before anything is: a refusal writes nothing.
    $asks = consentAsksNow();
    $layerOn = consentLayerOn();
    $links = consentOAuthLinks(true);
    $registry = loadStorageRegistry();
    $plan = policyPlanGeneration($segments, 'cookie-policy', COOKIE_POLICY_GENERATOR,
        cookiePolicyBlocks($registry['items'], $links, $layerOn), COOKIE_POLICY_PAGE_CLASS,
        COOKIE_POLICY_RETIRED_CLASSES, $overwrite, $rebuild);
    if ($plan['refused'] !== null) {
        return ['refused' => $plan['refused'], 'answer' => null];
    }
    // Every item's description keyed in translate/ before the page names storageDescKey(): converges any inline copy.
    $migrated = storageMigrateInlineDescriptions($registry);
    if ($migrated['refused'] !== null) {
        qs_translation_write_refusal_response($migrated['refused'])->send();
    }
    if ($migrated['changed']) {
        saveStorageRegistry($registry);
    }
    qs_small_write_send_refusal();

    $items = $registry['items'];
    $setterSeeds = [];
    $blocks = cookiePolicyBlocks($items, $links, $layerOn, $setterSeeds);
    // The page carries values the author set elsewhere, so it is checked before any route or page is written.
    $unsafe = qs_first_unsafe_structure_param(array_values(array_filter($blocks)));
    if ($unsafe !== null) {
        qs_unsafe_structure_param_response($unsafe)->send();
    }
    $plan = policyPlanGeneration($segments, 'cookie-policy', COOKIE_POLICY_GENERATOR, $blocks, COOKIE_POLICY_PAGE_CLASS,
        COOKIE_POLICY_RETIRED_CLASSES, $overwrite, $rebuild);
    if ($plan['refused'] !== null) {
        return ['refused' => $plan['refused'], 'answer' => null];
    }
    $seeded = policyWriteGeneration($segments, $plan, $blocks, COOKIE_POLICY_GENERATOR, 'consent.policy.title', array_merge(consentRetentionSeedEntries($items), array_values($setterSeeds)));
    saveConsentConfig(array_merge(loadConsentConfig(), [
        'policyRoute'       => '/' . implode('/', $segments),
        'policyFingerprint' => policyBlocksFingerprint($blocks),
    ]));
    qs_small_write_send_refusal();
    // A banner generated before the page links to it now, at this route.
    consentBannerLinkPolicy('/' . implode('/', $segments));

    $answer = [
        'route'           => '/' . implode('/', $segments),
        'overwritten'     => $plan['exists'],
        'rebuilt'         => $plan['rebuilt'],
        'blocks'          => $plan['blocks'],
        'rows'            => count($items),
        'builtIn'         => array_column(consentBuiltInEntries($links, $asks), 'name'),
        'asks'            => $asks,
        'consentParts'    => $layerOn,
        'languagesSeeded' => $seeded['languagesSeeded'],
        'translationsRemoved' => $seeded['translationsRemoved'],
    ];
    if ($plan['olderPage']) {
        $answer['olderPage'] = true;
    }
    if ($seeded['languagesFailed'] !== []) {
        $answer['languagesFailed'] = $seeded['languagesFailed'];
    }
    return ['refused' => null, 'answer' => $answer];
}

/**
 * Whether the cookie page no longer matches the settings: the blocks a generation would write now differ from
 * those the last one wrote. Null when there is no page, or no generation recorded what it wrote.
 */
function cookiePolicyStale(): ?bool {
    require_once __DIR__ . '/policyPageHelpers.php';
    $cfg = loadConsentConfig();
    $route = $cfg['policyRoute'] ?? null;
    $recorded = $cfg['policyFingerprint'] ?? null;
    if (!is_string($route) || trim($route, '/') === '' || !consentRouteExists($route) || !is_string($recorded) || $recorded === '') {
        return null;
    }
    $blocks = cookiePolicyCurrentBlocks();
    $parts = explode(':', $recorded, 2);
    if (count($parts) === 2 && is_valid_project_name($parts[0])) {
        if ($blocks['table'] !== null) {
            cookiePolicyRebindKeys($blocks['table'], (string) PROJECT_NAME, $parts[0]);
        }
        $recorded = $parts[1];
    }
    return policyBlocksFingerprint($blocks) !== $recorded;
}

/** Change only the physical-name cells in a generated Cookies table. */
function cookiePolicyRebindKeys(array &$table, string $source, string $target): bool {
    require_once __DIR__ . '/runtimeHandoff.php';
    if (($table['tag'] ?? null) !== 'table' || ($table['children'][1]['tag'] ?? null) !== 'tbody'
        || !is_array($table['children'][1]['children'] ?? null)) {
        return false;
    }
    $oldTheme = '__RAW__' . qs_theme_storage_key($source);
    $oldPrefix = '__RAW__' . qs_storage_physical_key('', 'localStorage', $source);
    $newPrefix = '__RAW__' . qs_storage_physical_key('', 'localStorage', $target);
    $changed = false;
    foreach ($table['children'][1]['children'] as &$row) {
        $text = $row['children'][0]['children'][0]['textKey'] ?? null;
        // A restyled key cell still has the generated scope and category beside it.
        $scope = $row['children'][1]['children'][0]['textKey'] ?? null;
        $category = $row['children'][2]['children'][0]['textKey'] ?? null;
        if (($row['tag'] ?? null) !== 'tr' || !is_string($text)
            || ($row['children'][0]['tag'] ?? null) !== 'td'
            || (!in_array('qs-cookie-policy__key', policyNodeClasses($row['children'][0]), true)
                && !(is_string($category) && str_starts_with($category, 'consent.category.')
                    && in_array($scope, ['__RAW__cookie', '__RAW__localStorage', '__RAW__sessionStorage'], true)))) {
            continue;
        }
        if ($text === $oldTheme && $scope === '__RAW__localStorage') {
            $row['children'][0]['children'][0]['textKey'] = '__RAW__' . qs_theme_storage_key($target);
        } elseif (str_starts_with($text, $oldPrefix)) {
            $row['children'][0]['children'][0]['textKey'] = $newPrefix . substr($text, strlen($oldPrefix));
        } else {
            continue;
        }
        $changed = true;
    }
    unset($row);
    return $changed;
}

/**
 * Rebind the first generated table in a new copy. The fingerprint keeps the
 * namespace in which it was recorded so staleness compares the same inputs
 * even if the table has been restyled or its settings have since changed.
 */
function rebindCopiedCookiePolicy(string $projectPath, string $source, string $target): ?ApiResponse {
    require_once __DIR__ . '/policyPageHelpers.php';
    require_once __DIR__ . '/nodeParamPolicy.php';
    require_once __DIR__ . '/quota.php';
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    $config = loadConsentConfig($projectPath);
    $route = $config['policyRoute'] ?? null;
    if ($source === $target || !is_string($route)) {
        return null;
    }
    $parsed = policyValidateRoute($route);
    if ($parsed['error'] !== null) {
        return null;
    }
    $path = policyLeafStructurePath($parsed['segments'], $projectPath);
    $raw = is_file($path) ? @file_get_contents($path) : false;
    $structure = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($structure)) {
        return null;
    }

    $walk = static function (array &$node) use (&$walk, $source, $target): ?bool {
        if (($node[POLICY_BLOCK_KEY] ?? null) === COOKIE_POLICY_GENERATOR . '.table') {
            return cookiePolicyRebindKeys($node, $source, $target);
        }
        if (is_array($node['children'] ?? null)) {
            foreach ($node['children'] as &$child) {
                if (is_array($child) && ($changed = $walk($child)) !== null) {
                    return $changed;
                }
            }
        }
        return null;
    };
    $changed = null;
    if (policyIsSingleNode($structure)) {
        $changed = $walk($structure);
    } else {
        foreach ($structure as &$node) {
            if (is_array($node) && ($changed = $walk($node)) !== null) {
                break;
            }
        }
        unset($node);
    }
    if ($changed !== true) {
        return null;
    }
    $unsafe = qs_first_unsafe_structure_param($structure);
    if ($unsafe !== null) {
        return qs_unsafe_structure_param_response($unsafe);
    }

    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $fingerprint = $config['policyFingerprint'] ?? null;
    if (!qs_small_write_guard($path, qs_json_size($structure, $flags, "\n"))
        || !qs_json_write($path, $structure, $flags, "\n")) {
        return qs_small_write_refused() ?? ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the copied Cookies page');
    }
    if (is_string($fingerprint) && $fingerprint !== '' && !str_contains($fingerprint, ':')) {
        $config['policyFingerprint'] = $source . ':' . $fingerprint;
        if (!saveConsentConfig($config, $projectPath)) {
            return qs_small_write_refused() ?? ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage('Failed to write the copied Cookies page settings');
        }
    }
    return null;
}
