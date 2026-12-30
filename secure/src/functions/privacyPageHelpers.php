<?php
/**
 * privacyPageHelpers.php — the generated privacy page: what it is written from (privacyPolicyInputs()), its
 * blocks (privacyPolicyBlocks()), and the supervisory authorities an author picks one of (privacyAuthorities()).
 * The blocks are written into the page by policyPageHelpers.php's block machinery, each owned by the generator
 * and marked; everything else on the page is the author's.
 *
 * Every sentence is words of the site (textKeys), cut where a value sits, so a language reads its own and an
 * author rewords any of them:
 *   - QuickSite's own sentences: privacy.policy.* (their words in <secure>/src/translations/<lang>.json)
 *   - collected-data labels/purposes: privacy.collected.<id>.label / .purpose (authored via the registry)
 *   - a third party's name, the legal notice link, the author's own logs text: written by the commands that set
 *     them (privacyHelpers.php)
 *   - a value a sentence turns on (a duration, a count, the chosen authority's phrases): in the word's key, seeded
 *     with the page where the site has no word (privacyPolicyBlocks()' `seed`)
 */

if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyScanHelpers.php';  // privacyScanEndpoints, privacyOutsideServers
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php'; // _cNode/_cText/_cRaw, consentOAuthLinks, consentBuiltInEntries
require_once SECURE_FOLDER_PATH . '/src/functions/policyPageHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/siteSources.php';

/** The generated privacy page's class, and the classes an older generation left behind (PRIVACY_POLICY_GENERATOR names its blocks). */
const PRIVACY_POLICY_PAGE_CLASS = 'qs-privacy-policy-page';
const PRIVACY_POLICY_RETIRED_CLASSES = ['qs-privacy-policy__disclaimer'];

// ── The supervisory authorities' list ──────────────────────────────────────────────────────────────────────

/** Where the shipped list of supervisory authorities is, and where an operator adds to it. */
function privacyAuthoritiesFiles(): array {
    $own = SECURE_FOLDER_PATH . '/management/config/supervisory-authorities.json';
    return [$own . '.example', $own];
}

/**
 * The supervisory authorities an author picks from, id => entry, in the list's order: the shipped list
 * (`supervisory-authorities.json.example`), then the operator's own file beside it, whose entries are added or
 * replace a shipped one of the same id. A key starting with an underscore is documentation. An entry is usable
 * when it holds, in English at least, a `name`, a `complain` phrase and a `url` that is an https address; one
 * that does not is left out and the reason written to the error log. No command writes either file, and no entry
 * is a default: naming an authority on a page is the site author's choice.
 *
 * @return array<string, array{country: array, official: string, name: array, complain: array, url: array, note?: array, unverified?: bool}>
 */
function privacyAuthorities(): array {
    static $list = null;
    if ($list !== null) {
        return $list;
    }
    $list = [];
    foreach (privacyAuthoritiesFiles() as $file) {
        if (!is_file($file)) {
            continue;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            error_log('supervisory authorities: <secure>/management/config/' . basename($file) . ' is not valid JSON');
            continue;
        }
        foreach ($data as $id => $entry) {
            $id = (string) $id;
            if ($id === '' || $id[0] === '_') {
                continue;
            }
            $problem = privacyAuthorityProblem($id, $entry);
            if ($problem !== null) {
                error_log("supervisory authorities: entry '$id' of <secure>/management/config/" . basename($file) . " is left out: $problem");
                continue;
            }
            $list[$id] = $entry;
        }
    }
    return $list;
}

/** Why an entry of the list cannot be used, or null when it can. */
function privacyAuthorityProblem(string $id, $entry): ?string {
    if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $id) !== 1) {
        return 'its id is not lower-case letters, digits and hyphens';
    }
    if (!is_array($entry)) {
        return 'it is not an object';
    }
    foreach (['name', 'complain', 'url'] as $field) {
        if (!is_array($entry[$field] ?? null) || !is_string($entry[$field]['en'] ?? null) || trim($entry[$field]['en']) === '') {
            return "it has no `$field` in English";
        }
        foreach ($entry[$field] as $lang => $text) {
            if (!is_string($text) || trim($text) === '') {
                return "its `$field` for '$lang' is not a text";
            }
            if ($field === 'url' && stripos(trim($text), 'https://') !== 0) {
                return "its `url` for '$lang' is not an https address";
            }
        }
    }
    return null;
}

/** The site words a chosen supervisory authority's sentences read, per language (seeded from the list). */
function privacyAuthorityKey(string $id, string $word): string {
    return 'privacy.authority.' . _privacySanitizeId($id) . '.' . $word;
}

/**
 * A chosen authority as the page's blocks take it: its id and, per language, the words the page reads (its name
 * in a list, the phrase after "You can also complain", its address, and the address as shown: its server).
 * Null when the id is not in the list.
 */
function privacyAuthorityWords(?string $id): ?array {
    $entry = $id !== null ? (privacyAuthorities()[$id] ?? null) : null;
    if ($entry === null) {
        return null;
    }
    $site = [];
    foreach ($entry['url'] as $lang => $url) {
        $site[$lang] = (string) (privacyAddressHost($url) ?? $url);
    }
    return ['id' => $id, 'name' => $entry['name'], 'complain' => $entry['complain'], 'url' => $entry['url'], 'site' => $site];
}

/**
 * The list as the panel offers it: each entry's id, country, name and note in $lang (English when the entry has
 * none in it), its official name, its address in $lang, and whether its address is the European list's alone.
 *
 * @return list<array{id: string, country: string, official: string, name: string, url: string, note: ?string, unverified: bool}>
 */
function privacyAuthoritiesOffered(string $lang): array {
    $in = static fn($texts): ?string => is_array($texts) ? (string) ($texts[$lang] ?? $texts[strtok($lang, '-')] ?? $texts['en'] ?? '') : null;
    $out = [];
    foreach (privacyAuthorities() as $id => $entry) {
        $out[] = [
            'id'         => (string) $id,
            'country'    => (string) ($in($entry['country'] ?? null) ?? $id),
            'official'   => is_string($entry['official'] ?? null) ? $entry['official'] : '',
            'name'       => (string) $in($entry['name']),
            'url'        => (string) $in($entry['url']),
            'note'       => $in($entry['note'] ?? null),
            'unverified' => !empty($entry['unverified']),
        ];
    }
    return $out;
}

// ── What the privacy page is written from ──────────────────────────────────────────────────────────────────

/**
 * The site word the legal notice link reads when the author gave none: "<name>'s website" in each language, the name
 * in its key, so a notice on another site brings its own word and an author's rewording of one is kept.
 */
function privacyNoticeSiteKey(string $name): string {
    return 'privacy.operator.notice_site.' . _privacySanitizeId($name);
}

/** The site word a logs or a storage sentence reads for one duration ("30 days"), seeded from the counted words. */
function privacyDurationKey(string $duration): string {
    return 'privacy.policy.duration_' . $duration;
}

/**
 * Everything privacyPolicyBlocks() writes the page from, gathered once: the registry's settings, the site's
 * sources (but what the two generators wrote: a link a policy page writes itself never decides what the page
 * says, so a generation run twice writes the same page), what the browser keeps, the chosen authority. The
 * generator takes it to write the page, and the status to say whether the page still matches.
 *
 * @param string|null $route the privacy page's route (no slash at either end), null for the one the registry holds
 * @return array the builder's input, and `undeclaredHosts`: the outside servers the page will not mention
 */
function privacyPolicyInputs(array $reg, ?string $route = null, ?array $oauthLinks = null): array {
    $route = $route ?? (is_string($reg['privacyRoute'] ?? null) ? trim($reg['privacyRoute'], '/') : '');
    $siteHosts = privacySiteHosts($reg);
    $cookieRoute = loadConsentConfig()['policyRoute'] ?? null;
    $sources = qs_site_sources([
        'siteHosts' => $siteHosts,
        'without'   => policyGeneratedBlocks(is_string($cookieRoute) ? $cookieRoute : null, $route),
    ])['sources'];

    // What the site asks of each outside server: when, whether every link to it opens in a new tab, and whether
    // everything asked of it before a click is a video.
    $asked = [];
    $fresh = ['load' => false, 'play' => false, 'click' => false, 'newTab' => true, 'video' => true];
    foreach ($sources as $source) {
        $host = $source['host'] ?? null;
        if ($source['outside'] !== true || !is_string($host) || $host === '') {
            continue;
        }
        $asked[$host] = $asked[$host] ?? $fresh;
        if (in_array($source['loads'], ['load', 'play', 'click'], true)) {
            $asked[$host][$source['loads']] = true;
        }
        if ($source['loads'] === 'click' && empty($source['newTab'])) {
            $asked[$host]['newTab'] = false;
        }
        if (($source['loads'] === 'load' || $source['loads'] === 'play') && ($source['player'] ?? null) !== 'video') {
            $asked[$host]['video'] = false;
        }
    }
    // The legal notice's link is the page's own, and leaves the site in a new tab: its server counts as linked.
    $operator = $reg['operator'];
    $noticeHost = privacyAddressHost($operator['noticeUrl']);
    if ($noticeHost !== null && !in_array($noticeHost, $siteHosts, true)) {
        $asked[$noticeHost] = $asked[$noticeHost] ?? $fresh;
        $asked[$noticeHost]['click'] = true;
    }

    $logs = $reg['logs'];
    $ours = [];
    $onLoad = [];
    $onPlay = [];
    $linked = [];
    $allNewTab = true;
    foreach ($reg['hosts'] as $host => $declaration) {
        $host = (string) $host;
        $found = $asked[$host] ?? null;
        if ($found === null || !is_array($declaration)) {
            continue;
        }
        $early = $found['load'] || $found['play'];
        if (($declaration['kind'] ?? null) === 'self') {
            if ($early) {
                $ours[] = ['host' => $host, 'retention' => $declaration['retention'] ?? ($logs['retention'] ?? null), 'video' => $found['video']];
            }
        } elseif (($declaration['kind'] ?? null) === 'third-party') {
            $server = ['host' => $host, 'name' => (string) ($declaration['name'] ?? ''), 'privacyUrl' => (string) ($declaration['privacyUrl'] ?? '')];
            if ($found['load']) {
                $onLoad[] = $server;
            } elseif ($found['play']) {
                $onPlay[] = $server;
            } elseif ($found['click']) {
                $linked[] = $server;
                $allNewTab = $allNewTab && $found['newTab'];
            }
        }
    }

    // Data sharing: the third parties an API sends a mapped field to.
    $byHost = [];
    foreach (privacyScanEndpoints() as $endpoint) {
        if ($endpoint['host'] === null) {
            continue;
        }
        foreach ($endpoint['fields'] as $field) {
            $datum = privacyGetMapping($reg, $endpoint['key'], $field);
            if ($datum !== null) {
                $byHost[$endpoint['host']][$datum] = true;
            }
        }
    }
    $sharing = [];
    foreach ($byHost as $host => $datums) {
        if (privacyHostKind($reg, (string) $host) !== 'third-party') {
            continue;
        }
        $declaration = $reg['hosts'][$host] ?? [];
        $sharing[] = ['host' => (string) $host, 'name' => (string) ($declaration['name'] ?? ''),
            'privacyUrl' => (string) ($declaration['privacyUrl'] ?? ''), 'datumIds' => array_map('strval', array_keys($datums))];
    }

    // What the browser keeps: the registry's keys and what QuickSite itself keeps (the cookie page's own list).
    $oauthLinks ??= consentOAuthLinks();
    $cookies = 0;
    $others = 0;
    foreach (loadStorageRegistry()['items'] as $item) {
        if (is_array($item)) {
            (($item['scope'] ?? '') === 'cookie') ? $cookies++ : $others++;
        }
    }
    $themeOnly = $others === 0;
    foreach (consentBuiltInEntries($oauthLinks, consentAsksNow()) as $entry) {
        ($entry['scope'] === 'cookie') ? $cookies++ : $others++;
        if ($entry['scope'] !== 'cookie' && $entry['id'] !== 'theme') {
            $themeOnly = false;
        }
    }
    $cookieRoute = (is_string($cookieRoute) && trim($cookieRoute, '/') !== '' && consentRouteExists($cookieRoute)) ? $cookieRoute : '';

    // The legal notice link's words: the author's (PRIVACY_NOTICE_LABEL_KEY, in any language), else "<name>'s website",
    // the name its server's as declared a third party's, else the server; a notice inside the site reads its own word.
    $noticeName = '';
    if ($operator['noticeUrl'] !== '' && $noticeHost !== null && !in_array($noticeHost, $siteHosts, true)) {
        $noticeName = (string) (($reg['hosts'][$noticeHost]['name'] ?? '') !== '' ? $reg['hosts'][$noticeHost]['name'] : $noticeHost);
    }

    return [
        'siteHosts'   => $siteHosts,
        'operator'    => $operator + ['noticeName' => $noticeName, 'noticeOwnWords' => $operator['ownNoticeWords']],
        'logs'        => $logs,
        'ours'        => $ours,
        'collected'   => $reg['collectedData'],
        'sharing'     => $sharing,
        'oauthLinks'  => $oauthLinks,
        'storage'     => ['omit' => $reg['cookieSection'] === 'omit', 'cookies' => $cookies, 'others' => $others,
                          'themeOnly' => $themeOnly, 'cookieRoute' => $cookieRoute],
        'embeds'      => ['load' => $onLoad, 'play' => $onPlay],
        'links'       => ['servers' => $linked, 'allNewTab' => $allNewTab],
        'authority'   => privacyAuthorityWords($reg['authority']),
        'undeclaredHosts' => privacyOutsideServers($route !== '' ? ['privacyRoute' => '/' . $route] + $reg : $reg)['undeclared'],
    ];
}

/**
 * The default words of the legal notice link, as a seed entry without its key (qs_starting_texts_plan()): "<name>'s
 * website", the name the notice's server's as declared a third party's, else the server; "this site" for a notice
 * inside the site. What the page reads when the author gave no words, and what a language is given when the author
 * takes theirs away there.
 *
 * @return array{word: string, params?: array}
 */
function privacyNoticeDefaultWords(array $reg): array {
    $host = privacyAddressHost($reg['operator']['noticeUrl']);
    if ($host === null || in_array($host, privacySiteHosts($reg), true)) {
        return ['word' => 'privacy.policy.who_notice_here'];
    }
    $name = (string) (($reg['hosts'][$host]['name'] ?? '') !== '' ? $reg['hosts'][$host]['name'] : $host);
    return ['word' => 'privacy.policy.who_notice_site', 'params' => ['name' => $name]];
}

// ── The page's blocks ──────────────────────────────────────────────────────────────────────────────────────

/**
 * A link that leaves the site opens in a new tab and says so (a `title` in the page's language); a link inside
 * the site is a plain link. The one place the generated page decides it, by the address rule.
 */
function privacyLinkParams(string $href, array $siteHosts): array {
    if (qs_address_outside(qs_address_trim($href), $siteHosts)) {
        return ['href' => $href, 'target' => '_blank', 'rel' => 'noopener', 'title' => 'privacy.policy.new_tab'];
    }
    return ['href' => $href];
}

/** Names in a sentence: "A", "A and B", "A, B and C", the "and" a word of the page's language. */
function privacyJoinNames(array $names): array {
    $out = [];
    $last = count($names) - 1;
    foreach (array_values($names) as $i => $name) {
        if ($i > 0) {
            if ($i === $last) {
                $out[] = _cRaw(' ');
                $out[] = _cText('privacy.policy.list_and');
                $out[] = _cRaw(' ');
            } else {
                $out[] = _cRaw(', ');
            }
        }
        $out[] = $name;
    }
    return $out;
}

/** The word a count in the browser storage section reads. */
function privacyCountSeedEntry(string $word, int $count): array {
    $base = 'privacy.policy.' . $word;
    return ['key' => $base . '_' . $count, 'word' => $base . ($count === 1 ? '.one' : '.other'),
        'params' => ['count' => $count]];
}

/** A dynamic Privacy word whose starting text can still be established. */
function privacyPolicyPruneSeed(string $key, ?array $noticeSeed): ?array {
    if (str_starts_with($key, 'privacy.policy.duration_')) {
        return consentDurationSeedEntry($key, substr($key, strlen('privacy.policy.duration_')));
    }
    if (preg_match('/^privacy\.policy\.(storage_cookies|storage_entries|storage_entries_also)_([1-9][0-9]*)$/D', $key, $parts)) {
        return privacyCountSeedEntry($parts[1], (int) $parts[2]);
    }
    if (str_starts_with($key, 'privacy.authority.')) {
        foreach (array_keys(privacyAuthorities()) as $id) {
            $words = privacyAuthorityWords($id);
            foreach (['name', 'complain', 'url', 'site'] as $word) {
                if (privacyAuthorityKey($id, $word) === $key) {
                    return ['key' => $key, 'byLanguage' => $words[$word]];
                }
            }
        }
    }
    $name = $noticeSeed['params']['name'] ?? null;
    if (is_string($name) && privacyNoticeSiteKey($name) === $key) {
        return ['key' => $key, 'word' => 'privacy.policy.who_notice_site', 'params' => ['name' => $name]];
    }
    return null;
}

/**
 * The privacy page's blocks, in its order, each one node or null when the page has nothing to say for it
 * (policyMergeBlocks() writes, replaces or removes each), and the words the blocks need that no word file holds as
 * they are (a duration, a count, a server's name, the chosen authority's phrases): `seed`, entries for
 * qs_starting_texts_plan(), written only where the site has no text.
 *
 * A section is written only when it has something to say:
 *   who       a name is set: the name, a natural or a legal person, the contact, the legal notice
 *   logs      the author chose the classic sentences (with a retention) or wrote their own
 *   collect, sharing, oauth   a datum is declared; a third party receives a mapped field; a provider is offered
 *   storage   the site keeps something in the browser, and the section is not left out
 *   embeds    a server declared a third party's is asked for something before any click
 *   links     the pages link to a server declared a third party's, or an authority is chosen
 *   rights    a contact is set or an authority chosen
 *
 * @param array $in what privacyPolicyInputs() gathered (see there)
 * @return array{blocks: array<string, ?array>, seed: list<array>}
 */
function privacyPolicyBlocks(array $in): array {
    $seed = [];
    $siteHosts = $in['siteHosts'] ?? [];
    $section = static fn(string $id, array $children): array
        => _cNode('section', ['class' => 'qs-privacy-policy__section qs-privacy-policy__' . $id], $children);
    $duration = static function (string $value) use (&$seed): array {
        $seed[] = consentDurationSeedEntry(privacyDurationKey($value), $value);
        return _cText(privacyDurationKey($value));
    };
    $hostCode = static fn(string $host): array => _cNode('code', ['class' => 'qs-privacy-policy__host'], [_cRaw($host)]);
    // A third party's name: its word when the author gave one, else the server's own name.
    $hostName = static function (array $server) use (&$seed): array {
        if (($server['name'] ?? '') === '') {
            return _cRaw($server['host']);
        }
        $seed[] = ['key' => privacyHostNameKey($server['host']), 'text' => $server['name']];
        return _cText(privacyHostNameKey($server['host']));
    };
    $mailto = static fn(string $contact): array => _cNode('a', ['href' => 'mailto:' . $contact], [_cRaw($contact)]);

    $blocks = [
        'title' => _cNode('h1', [], [_cText('privacy.policy.title')]),
        'intro' => _cNode('p', ['class' => 'qs-privacy-policy__intro'], [_cText('privacy.policy.intro')]),
        'who' => null, 'logs' => null, 'collect' => null, 'sharing' => null, 'oauth' => null,
        'storage' => null, 'embeds' => null, 'links' => null, 'rights' => null,
    ];

    // --- Who runs this site ---
    $operator = $in['operator'] ?? [];
    $contact = (string) ($operator['contact'] ?? '');
    if (($operator['name'] ?? '') !== '') {
        $kindWord = ['natural' => 'privacy.policy.who_natural', 'legal' => 'privacy.policy.who_legal'][$operator['kind'] ?? ''] ?? null;
        $children = [
            _cNode('h2', [], [_cText('privacy.policy.who_title')]),
            _cNode('p', [], [_cText('privacy.policy.who_run'), _cRaw(' '), _cRaw((string) $operator['name']),
                $kindWord !== null ? _cText($kindWord) : _cRaw('.')]),
        ];
        if ($contact !== '') {
            $children[] = _cNode('p', [], [_cText('privacy.policy.who_write'), _cRaw(' '), $mailto($contact), _cRaw('.')]);
        }
        if (($operator['noticeUrl'] ?? '') !== '') {
            // The link's words: the author's when they wrote some (a language with none of its own is given the
            // default's text); else "<name>'s website" under a key naming the site, so it follows the notice; a
            // notice inside the site reads "this site".
            $name = (string) ($operator['noticeName'] ?? '');
            $default = $name !== ''
                ? ['word' => 'privacy.policy.who_notice_site', 'params' => ['name' => $name]]
                : ['word' => 'privacy.policy.who_notice_here'];
            if (!empty($operator['noticeOwnWords'])) {
                $labelKey = PRIVACY_NOTICE_LABEL_KEY;
                $seed[] = ['key' => $labelKey] + $default;
            } elseif ($name !== '') {
                $labelKey = privacyNoticeSiteKey($name);
                $seed[] = ['key' => $labelKey] + $default;
            } else {
                $labelKey = 'privacy.policy.who_notice_here';
            }
            $children[] = _cNode('p', [], [_cText('privacy.policy.who_notice'), _cRaw(' '),
                _cNode('a', privacyLinkParams((string) $operator['noticeUrl'], $siteHosts), [_cText($labelKey)]), _cRaw('.')]);
        }
        $blocks['who'] = $section('who', $children);
    }

    // --- What our servers keep ---
    $logs = $in['logs'] ?? [];
    if (($logs['mode'] ?? null) === 'custom') {
        $blocks['logs'] = $section('logs', [
            _cNode('h2', [], [_cText('privacy.policy.logs_title')]),
            _cNode('p', ['class' => 'qs-privacy-policy__logs-text'], [_cText(PRIVACY_LOGS_CUSTOM_KEY)]),
        ]);
    } elseif (($logs['mode'] ?? null) === 'classic' && consentRetentionDuration((string) ($logs['retention'] ?? '')) !== null) {
        $retention = (string) $logs['retention'];
        $text = [_cText('privacy.policy.logs_kept'), _cRaw(' '), $duration($retention), _cRaw('.')];
        // The author's own servers the pages load from: those kept as long as the site's logs in one clause, each
        // other with its own length.
        $same = [];
        $others = [];
        foreach ($in['ours'] ?? [] as $server) {
            if (($server['retention'] ?? $retention) === $retention || consentRetentionDuration((string) ($server['retention'] ?? '')) === null) {
                $same[] = $server;
            } else {
                $others[] = $server;
            }
        }
        if ($same !== []) {
            $video = !in_array(false, array_map(static fn(array $s): bool => !empty($s['video']), $same), true);
            $many = count($same) > 1;
            $text[] = _cRaw(' ');
            $text[] = _cText('privacy.policy.logs_' . ($video ? 'video' : 'server') . ($many ? '_many' : '_one'));
            $text[] = _cRaw(' ');
            foreach ($same as $i => $server) {
                if ($i > 0) {
                    $text[] = _cRaw(', ');
                }
                $text[] = $hostCode($server['host']);
            }
            $text[] = _cText('privacy.policy.logs_ours' . ($many ? '_many' : '_one'));
        }
        foreach ($others as $server) {
            $text[] = _cRaw(' ');
            $text[] = $hostCode($server['host']);
            $text[] = _cText('privacy.policy.logs_other');
            $text[] = _cRaw(' ');
            $text[] = $duration((string) $server['retention']);
            $text[] = _cRaw('.');
        }
        $text[] = _cRaw(' ');
        $text[] = _cText('privacy.policy.logs_use');
        $blocks['logs'] = $section('logs', [
            _cNode('h2', [], [_cText('privacy.policy.logs_title')]),
            _cNode('p', ['class' => 'qs-privacy-policy__logs-text'], $text),
        ]);
    }

    // --- Data we collect (table: label | purpose) ---
    if (!empty($in['collected'])) {
        $rows = [];
        foreach ($in['collected'] as $id) {
            $rows[] = _cNode('tr', [], [
                _cNode('td', [], [_cText(privacyLabelKey((string) $id))]),
                _cNode('td', [], [_cText(privacyPurposeKey((string) $id))]),
            ]);
        }
        $blocks['collect'] = $section('collect', [
            _cNode('h2', [], [_cText('privacy.policy.collect_title')]),
            _cNode('table', ['class' => 'qs-privacy-policy'], [
                _cNode('thead', [], [_cNode('tr', [], [
                    _cNode('th', [], [_cText('privacy.policy.col_data')]),
                    _cNode('th', [], [_cText('privacy.policy.col_purpose')]),
                ])]),
                _cNode('tbody', [], $rows),
            ]),
        ]);
    }

    // --- Data sharing (third parties an API sends a mapped field to) ---
    $shareItems = [];
    foreach ($in['sharing'] ?? [] as $tp) {
        $li = [$hostName($tp)];
        foreach (array_values($tp['datumIds'] ?? []) as $idx => $did) {
            $li[] = _cRaw($idx === 0 ? ' — ' : ', ');
            $li[] = _cText(privacyLabelKey((string) $did));
        }
        if (!empty($tp['privacyUrl'])) {
            $li[] = _cRaw(' — ');
            $li[] = _cNode('a', privacyLinkParams((string) $tp['privacyUrl'], $siteHosts), [_cText('privacy.policy.provider_link')]);
        }
        $shareItems[] = _cNode('li', [], $li);
    }
    if ($shareItems !== []) {
        $blocks['sharing'] = $section('sharing', [
            _cNode('h2', [], [_cText('privacy.policy.sharing_title')]),
            _cNode('p', ['class' => 'qs-privacy-policy__sharing-intro'], [_cText('privacy.policy.sharing_intro')]),
            _cNode('ul', ['class' => 'qs-privacy-policy__sharing'], $shareItems),
        ]);
    }

    // --- Third-party sign-in (OAuth) ---
    $oauthItems = [];
    foreach ($in['oauthLinks'] ?? [] as $p) {
        $name = (string) ($p['name'] ?? '');
        if ($name === '') continue;
        $oauthItems[] = !empty($p['url'])
            ? _cNode('li', [], [_cRaw($name . ' — '), _cNode('a', privacyLinkParams((string) $p['url'], $siteHosts), [_cText('privacy.policy.provider_link')])])
            : _cNode('li', [], [_cRaw($name)]);
    }
    if ($oauthItems !== []) {
        $blocks['oauth'] = $section('oauth', [
            _cNode('h2', [], [_cText('privacy.policy.oauth_title')]),
            _cNode('p', ['class' => 'qs-privacy-policy__oauth-intro'], [_cText('privacy.policy.oauth_intro')]),
            _cNode('ul', ['class' => 'qs-privacy-policy__providers'], $oauthItems),
        ]);
    }

    // --- What this site keeps in your browser ---
    $storage = $in['storage'] ?? [];
    $cookies = (int) ($storage['cookies'] ?? 0);
    $others = (int) ($storage['others'] ?? 0);
    if (empty($storage['omit']) && $cookies + $others > 0) {
        $counted = static function (string $word, int $count) use (&$seed): array {
            $entry = privacyCountSeedEntry($word, $count);
            $seed[] = $entry;
            return _cText($entry['key']);
        };
        $text = [$cookies === 0 ? _cText('privacy.policy.storage_no_cookie') : $counted('storage_cookies', $cookies)];
        if ($others > 0) {
            $text[] = _cRaw(' ');
            $text[] = ($cookies === 0 && $others === 1 && !empty($storage['themeOnly']))
                ? _cText('privacy.policy.storage_theme_only')
                : $counted($cookies === 0 ? 'storage_entries' : 'storage_entries_also', $others);
        }
        if (($storage['cookieRoute'] ?? '') !== '') {
            array_push($text, _cRaw(' '), _cText('privacy.policy.storage_more'), _cRaw(' '),
                _cNode('a', ['href' => (string) $storage['cookieRoute']], [_cText('privacy.policy.storage_link')]), _cRaw('.'));
        }
        $blocks['storage'] = $section('storage', [
            _cNode('h2', [], [_cText('privacy.policy.storage_title')]),
            _cNode('p', [], $text),
        ]);
    }

    // --- Content from other sites: what a third party's server is asked for before any click ---
    $named = static function (array $servers) use ($hostName, $siteHosts): array {
        $names = [];
        foreach ($servers as $server) {
            $names[] = !empty($server['privacyUrl'])
                ? _cNode('a', privacyLinkParams((string) $server['privacyUrl'], $siteHosts), [$hostName($server)])
                : $hostName($server);
        }
        return privacyJoinNames($names);
    };
    $onLoad = $in['embeds']['load'] ?? [];
    $onPlay = $in['embeds']['play'] ?? [];
    if ($onLoad !== [] || $onPlay !== []) {
        $text = [];
        if ($onLoad !== []) {
            array_push($text, _cText('privacy.policy.embeds_load'), _cRaw(' '), ...$named($onLoad));
            $text[] = _cRaw('.');
        }
        if ($onPlay !== []) {
            if ($text !== []) {
                $text[] = _cRaw(' ');
            }
            array_push($text, _cText('privacy.policy.embeds_play'), _cRaw(' '), ...$named($onPlay));
            $text[] = _cRaw('.');
        }
        $text[] = _cRaw(' ');
        $text[] = _cText('privacy.policy.embeds_rest_' . (count($onLoad) + count($onPlay) > 1 ? 'many' : 'one'));
        $blocks['embeds'] = $section('embeds', [
            _cNode('h2', [], [_cText('privacy.policy.embeds_title')]),
            _cNode('p', [], $text),
        ]);
    }

    // --- Links to other sites: the third parties' servers the pages only link to, then the chosen authority ---
    $authority = $in['authority'] ?? null;
    $linkNames = [];
    foreach ($in['links']['servers'] ?? [] as $server) {
        $linkNames[] = $hostName($server);
    }
    if ($authority !== null) {
        $linkNames[] = _cText(privacyAuthorityKey($authority['id'], 'name'));
        foreach (['name', 'complain', 'url', 'site'] as $word) {
            $seed[] = ['key' => privacyAuthorityKey($authority['id'], $word), 'byLanguage' => $authority[$word]];
        }
    }
    if ($linkNames !== []) {
        $text = !empty($in['links']['allNewTab'])
            ? array_merge([_cText('privacy.policy.links_lead'), _cRaw(' ')], privacyJoinNames($linkNames), [_cRaw(' '), _cText('privacy.policy.links_new_tab')])
            : array_merge([_cText('privacy.policy.links_lead_plain'), _cRaw(' ')], privacyJoinNames($linkNames), [_cRaw('.')]);
        $text[] = _cRaw(' ');
        $text[] = _cText('privacy.policy.links_rest_' . (count($linkNames) > 1 ? 'many' : 'one'));
        $blocks['links'] = $section('links', [
            _cNode('h2', [], [_cText('privacy.policy.links_title')]),
            _cNode('p', [], $text),
        ]);
    }

    // --- Your rights ---
    if ($contact !== '' || $authority !== null) {
        $children = [
            _cNode('h2', [], [_cText('privacy.policy.rights_title')]),
            _cNode('p', [], [_cText('privacy.policy.rights_text')]),
        ];
        if ($contact !== '') {
            $children[] = _cNode('p', [], [_cText('privacy.policy.rights_write'), _cRaw(' '), $mailto($contact), _cRaw('.')]);
        }
        if ($authority !== null) {
            // The authority's address is its word in the page's language: one link, each language its own site.
            $children[] = _cNode('p', [], [_cText('privacy.policy.rights_complain'), _cRaw(' '),
                _cText(privacyAuthorityKey($authority['id'], 'complain')), _cText('privacy.policy.rights_at'), _cRaw(' '),
                _cNode('a', ['href' => '{{word:' . privacyAuthorityKey($authority['id'], 'url') . '}}', 'target' => '_blank',
                    'rel' => 'noopener', 'title' => 'privacy.policy.new_tab'], [_cText(privacyAuthorityKey($authority['id'], 'site'))]),
                _cRaw('.')]);
        }
        $blocks['rights'] = $section('rights', $children);
    }

    return ['blocks' => $blocks, 'seed' => $seed];
}

// ── A generation ───────────────────────────────────────────────────────────────────────────────────────────

/**
 * The privacy page generated at a route: its blocks written into the page (policyPlanGeneration(): replaced where
 * they stand, the whole page on a new route, an empty page or $rebuild), the route and the fingerprint of what was
 * written recorded in the registry (the status says when the page no longer matches), its words seeded where the
 * site has none. A refusal of the size check, or a value of the page no structure may hold, is answered here. It
 * never refuses for an outside server nobody declared: it answers them (`undeclaredHosts`), and the page does not
 * mention them.
 *
 * @return array{refused: ?array, answer: ?array}
 */
function privacyPolicyGenerate(array $segments, bool $overwrite, bool $rebuild): array {
    require_once __DIR__ . '/nodeParamPolicy.php';
    require_once __DIR__ . '/quota.php';
    $reg = loadPrivacyRegistry();
    $in = privacyPolicyInputs($reg, implode('/', $segments), consentOAuthLinks(true));
    $built = privacyPolicyBlocks($in);
    $blocks = $built['blocks'];
    // The page carries values the author set elsewhere (a third party's privacy link, the legal notice), so it is
    // checked before any route or page is written.
    $unsafe = qs_first_unsafe_structure_param(array_values(array_filter($blocks)));
    if ($unsafe !== null) {
        qs_unsafe_structure_param_response($unsafe)->send();
    }
    $plan = policyPlanGeneration($segments, 'privacy-policy', PRIVACY_POLICY_GENERATOR, $blocks, PRIVACY_POLICY_PAGE_CLASS,
        PRIVACY_POLICY_RETIRED_CLASSES, $overwrite, $rebuild);
    if ($plan['refused'] !== null) {
        return ['refused' => $plan['refused'], 'answer' => null];
    }
    $seeded = policyWriteGeneration($segments, $plan, $blocks, PRIVACY_POLICY_GENERATOR, 'privacy.policy.title',
        $built['seed'], $reg['pageNoticeSeed'] ?? null);
    unset($reg['pageNoticeSeed']);
    foreach ($built['seed'] as $entry) {
        if (str_starts_with($entry['key'], 'privacy.operator.notice_site.')) {
            $reg['pageNoticeSeed'] = $entry;
            break;
        }
    }
    $reg['privacyRoute'] = '/' . implode('/', $segments);
    $reg['pageFingerprint'] = policyBlocksFingerprint($blocks);
    savePrivacyRegistry($reg);
    qs_small_write_send_refusal();

    $answer = [
        'route'           => '/' . implode('/', $segments),
        'overwritten'     => $plan['exists'],
        'rebuilt'         => $plan['rebuilt'],
        'blocks'          => $plan['blocks'],
        'collected'       => count($in['collected']),
        'thirdParties'    => count($in['sharing']),
        'undeclaredHosts' => $in['undeclaredHosts'],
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
 * Whether the privacy page no longer matches the settings: the blocks a generation would write now differ from
 * those the last one wrote. Null when there is no page, or no generation recorded what it wrote.
 */
function privacyPolicyStale(array $reg): ?bool {
    $route = $reg['privacyRoute'] ?? null;
    if (!is_string($route) || trim($route, '/') === '' || !consentRouteExists($route) || $reg['pageFingerprint'] === null) {
        return null;
    }
    return policyBlocksFingerprint(privacyPolicyBlocks(privacyPolicyInputs($reg))['blocks']) !== $reg['pageFingerprint'];
}

/**
 * The classic logs sentences as the page would write them in $lang, for the panel to show in full before the
 * author chooses them: the site's own words where it has them, QuickSite's otherwise, the retention given or the
 * one held (30 days when none). Nothing is written.
 */
function privacyLogsPreview(array $reg, string $lang, ?string $retention = null): string {
    $retention = $retention ?? ($reg['logs']['retention'] ?? '30d');
    $in = privacyPolicyInputs($reg);
    $in['logs'] = ['mode' => 'classic', 'retention' => $retention];
    $built = privacyPolicyBlocks($in);
    return policyBlockText($built['blocks']['logs']['children'][1] ?? [], $lang, $built['seed']);
}
