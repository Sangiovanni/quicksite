<?php
/**
 * privacyScanHelpers.php — scan the API registry (data/api-endpoints.json) for
 * the outbound data the site is configured to send, and build the privacy
 * coverage/status report consumed by getPrivacyStatus + the /admin/privacy page.
 *
 * The scan is SCHEMA-DRIVEN, not runtime: it reads declared `parameters` +
 * `requestSchema.properties` as the fields sent outward (response schemas are
 * ignored — persisted responses are the storage registry's concern). An atom is
 * a (endpoint, field) pair. Two coverage flags: (a) an atom not mapped to a
 * collected datum; (b) a body-bearing endpoint with NO request schema — we
 * can't verify what it sends and won't guess.
 *
 * THE OUTSIDE SERVERS are every server the site names, once each
 * (privacyOutsideServers()): the API registry's base addresses and what the pages,
 * the stylesheet and the head load from or link to (qs_site_sources()). A third flag
 * counts those the registry does not declare.
 */

if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';

const PRIVACY_BODY_METHODS = ['POST', 'PUT', 'PATCH'];

function privacyApiEndpointsPath(): string {
    return PROJECT_PATH . '/data/api-endpoints.json';
}

/** The `apis` map from data/api-endpoints.json ({} when absent/invalid). */
function privacyLoadApis(): array {
    $path = privacyApiEndpointsPath();
    if (!file_exists($path)) return [];
    $decoded = json_decode((string) @file_get_contents($path), true);
    return (is_array($decoded) && isset($decoded['apis']) && is_array($decoded['apis'])) ? $decoded['apis'] : [];
}

/**
 * Enumerate every endpoint with its outbound field atoms. Each entry:
 *   { apiId, endpointId, key:"apiId/endpointId", name, method, path, baseUrl,
 *     fields:[fieldName,...], undeclaredBody:bool }
 */
function privacyScanEndpoints(): array {
    $apis = privacyLoadApis();
    $out = [];
    foreach ($apis as $apiId => $api) {
        if (!is_array($api)) continue;
        $baseUrl = is_string($api['baseUrl'] ?? null) ? $api['baseUrl'] : '';
        $endpoints = (isset($api['endpoints']) && is_array($api['endpoints'])) ? $api['endpoints'] : [];
        foreach ($endpoints as $ep) {
            if (!is_array($ep)) continue;
            $epId = $ep['id'] ?? ($ep['name'] ?? ($ep['path'] ?? null));
            if (!is_string($epId) || $epId === '') continue;
            $method = strtoupper((string) ($ep['method'] ?? 'GET'));

            $fields = [];
            if (isset($ep['parameters']) && is_array($ep['parameters'])) {
                foreach ($ep['parameters'] as $p) {
                    if (is_array($p) && isset($p['name']) && is_string($p['name']) && $p['name'] !== '') {
                        $fields[$p['name']] = true;
                    }
                }
            }
            $hasReqSchema = isset($ep['requestSchema']['properties'])
                && is_array($ep['requestSchema']['properties'])
                && !empty($ep['requestSchema']['properties']);
            if ($hasReqSchema) {
                foreach (array_keys($ep['requestSchema']['properties']) as $fn) {
                    if (is_string($fn) && $fn !== '') $fields[$fn] = true;
                }
            }

            $out[] = [
                'apiId'          => (string) $apiId,
                'endpointId'     => $epId,
                'key'            => $apiId . '/' . $epId,
                'name'           => is_string($ep['name'] ?? null) ? $ep['name'] : $epId,
                'method'         => $method,
                'path'           => is_string($ep['path'] ?? null) ? $ep['path'] : '',
                'baseUrl'        => $baseUrl,
                // The server the base address names, the name it is declared under; null when it names none
                // (a relative base address is the site's own).
                'host'           => privacyAddressHost($baseUrl),
                'fields'         => array_keys($fields),
                // Blind spot: a body-bearing method that declares NO fields at all
                // (no parameters, no request schema). An endpoint that declares
                // fields — even via path params — is not "undeclared".
                'undeclaredBody' => in_array($method, PRIVACY_BODY_METHODS, true) && empty($fields),
            ];
        }
    }
    return $out;
}

/**
 * The servers the API registry's base addresses name, each with the apiIds on it:
 * { server: [apiId,...] }. An API whose base address names no server is the site's own.
 */
function privacyScanHosts(): array {
    $apis = privacyLoadApis();
    $hosts = [];
    foreach ($apis as $apiId => $api) {
        if (!is_array($api)) continue;
        $host = privacyAddressHost(is_string($api['baseUrl'] ?? null) ? $api['baseUrl'] : '');
        if ($host === null) continue;
        if (!isset($hosts[$host])) $hosts[$host] = [];
        $hosts[$host][] = (string) $apiId;
    }
    return $hosts;
}

/**
 * Every server the site names by an absolute address, once each, in this order: the API
 * registry's, then those its pages, stylesheet and head load from or link to
 * (qs_site_sources()), then a declared server nothing names any more. Each entry: `host`;
 * `kind` (how it is declared, null when it is not); `apiIds`; `found`, what the site's
 * sources ask of it (how many, by kind, when, in which structures), null when no source
 * names it; a third party's `name` and `privacyUrl`. A server declared the site itself is
 * listed with the others, so its declaration can be seen and changed; its addresses are
 * internal, and it is never among the undeclared.
 *
 * What the two policy generators wrote is not read (policyGeneratedBlocks()): a server a
 * policy page names itself (the chosen authority's, a provider's or a declared third
 * party's privacy policy) needs no declaration. The legal notice's server is the author's
 * choice, linked from the privacy page: it is listed (`notice`) and counted like a found one.
 *
 * @return array{hosts: list<array>, undeclared: string[], unknownRowSources: int}
 */
function privacyOutsideServers(array $reg): array {
    $servers = [];
    foreach (privacyScanHosts() as $host => $apiIds) {
        $servers[$host] = ['apiIds' => $apiIds, 'found' => null];
    }
    $siteHosts = privacySiteHosts($reg);
    $cookieRoute = loadConsentConfig()['policyRoute'] ?? null;
    $without = policyGeneratedBlocks(is_string($cookieRoute) ? $cookieRoute : null,
        is_string($reg['privacyRoute'] ?? null) ? $reg['privacyRoute'] : null);
    $siteSources = qs_site_sources(['declared' => privacyDeclaredHosts($reg), 'siteHosts' => $siteHosts, 'without' => $without]);
    $unknownRowSources = count(array_filter($siteSources['sources'], static fn(array $source): bool =>
        $source['outside'] === null && is_string($source['address']) && str_contains($source['address'], '{{row:')));
    foreach ($siteSources['hosts'] as $found) {
        if ($found['outside'] !== true && !in_array($found['host'], $siteHosts, true)) continue;
        $host = (string) $found['host'];
        if (!isset($servers[$host])) $servers[$host] = ['apiIds' => [], 'found' => null];
        $servers[$host]['found'] = [
            'sources' => $found['sources'],
            'kinds'   => $found['kinds'],
            'loads'   => $found['loads'],
            'structs' => $found['structs'],
        ];
    }
    $noticeHost = privacyAddressHost((string) ($reg['operator']['noticeUrl'] ?? ''));
    if ($noticeHost !== null && !in_array($noticeHost, $siteHosts, true)) {
        if (!isset($servers[$noticeHost])) $servers[$noticeHost] = ['apiIds' => [], 'found' => null];
        $servers[$noticeHost]['notice'] = true;
    }
    foreach (array_keys(privacyDeclaredHosts($reg)) as $host) {
        if (!isset($servers[$host])) $servers[$host] = ['apiIds' => [], 'found' => null];
    }

    $hosts = [];
    $undeclared = [];
    foreach ($servers as $host => $info) {
        $host = (string) $host;
        $kind = privacyHostKind($reg, $host);
        if ($kind === null) $undeclared[] = $host;
        $entry = ['host' => $host, 'kind' => $kind, 'apiIds' => $info['apiIds'], 'found' => $info['found'],
            'notice' => !empty($info['notice'])];
        if ($kind === 'self') {
            $entry['retention'] = $reg['hosts'][$host]['retention'] ?? null;
        }
        if ($kind === 'third-party') {
            $entry['name']       = $reg['hosts'][$host]['name'] ?? '';
            $entry['privacyUrl'] = $reg['hosts'][$host]['privacyUrl'] ?? '';
            // Its name as each language's pages show it ('' where a language has none yet).
            $entry['names'] = [];
            foreach (qs_project_language_codes() as $code) {
                $entry['names'][$code] = (string) (qs_translation_shown_word((string) $code, privacyHostNameKey($host)) ?? '');
            }
        }
        $hosts[] = $entry;
    }
    return ['hosts' => $hosts, 'undeclared' => $undeclared, 'unknownRowSources' => $unknownRowSources];
}

// ---- known-flow auto-seed (OAuth + magic-link) ----------------------------

/** Structure JSON files a verb chain could live in (pages/menu/footer/components). */
function privacyStructureFiles(): array {
    $files = [];
    $pagesDir = PROJECT_PATH . '/templates/model/json/pages';
    if (is_dir($pagesDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pagesDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD); // a page deleted meanwhile takes its folder away
        foreach ($it as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'json') $files[] = $f->getPathname();
        }
    }
    foreach (['menu.json', 'footer.json'] as $n) {
        $p = PROJECT_PATH . '/templates/model/json/' . $n;
        if (file_exists($p)) $files[] = $p;
    }
    $compDir = PROJECT_PATH . '/templates/model/json/components';
    if (is_dir($compDir)) {
        foreach (glob($compDir . '/*.json') as $f) $files[] = $f;
    }
    return $files;
}

/** Magic-link is "wired" when its qs.js verbs appear in any structure chain. */
function privacyDetectMagicLink(): bool {
    $needles = ['requestMagicLink', 'exchangeMagicLink'];
    foreach (privacyStructureFiles() as $file) {
        $raw = @file_get_contents($file);
        if ($raw === false) continue;
        foreach ($needles as $n) {
            if (strpos($raw, $n) !== false) return true;
        }
    }
    return false;
}

/**
 * Auto-seed suggestions from KNOWN auth flows — fields QuickSite already knows
 * the shape of (unlike arbitrary API schemas). OAuth + magic-link both collect a
 * fixed field set; OAuth providers also feed the page's third-party links section
 * (consentOAuthLinks, reused at generation time). Suggestions are datum-id slugs
 * the admin offers to one-click add; nothing is written here.
 */
function privacyAuthSeed(): array {
    $oauthLinks = function_exists('consentOAuthLinks') ? consentOAuthLinks() : [];
    $oauthWired = !empty($oauthLinks);
    $magicWired = privacyDetectMagicLink();
    return [
        'oauth' => [
            'wired'                => $oauthWired,
            'providers'            => $oauthLinks, // [{name, url|null}]
            'collectedSuggestions' => $oauthWired ? ['email', 'name', 'provider-account-id'] : [],
        ],
        'magicLink' => [
            'wired'                => $magicWired,
            'collectedSuggestions' => $magicWired ? ['email'] : [],
        ],
    ];
}

/**
 * Build the full privacy status report — the registry state joined with the live
 * API scan + coverage counts + the auth auto-seed + the cookie cross-link signal.
 * The collected data's label and purpose are $lang's, as its pages show them ('' where
 * it has none): $lang is one of the project's languages (the caller checks it), the
 * project's default language when null.
 */
function privacyBuildStatus(?string $lang = null): array {
    require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
    $reg = loadPrivacyRegistry();
    $default = qs_project_default_language();
    $lang = $lang ?? $default;

    $collected = [];
    foreach ($reg['collectedData'] as $id) {
        $collected[] = [
            'id'      => (string) $id,
            'label'   => privacyDatumLabel((string) $id, $lang) ?? '',
            'purpose' => privacyDatumPurpose((string) $id, $lang) ?? '',
        ];
    }

    // Endpoints + per-field mapping + coverage.
    $totalAtoms = 0;
    $mappedAtoms = 0;
    $unmapped = [];
    $undeclared = [];
    $epOut = [];
    foreach (privacyScanEndpoints() as $ep) {
        $fieldsOut = [];
        foreach ($ep['fields'] as $f) {
            $datum = privacyGetMapping($reg, $ep['key'], $f);
            $totalAtoms++;
            if ($datum !== null) {
                $mappedAtoms++;
            } else {
                $unmapped[] = ['endpoint' => $ep['key'], 'field' => $f];
            }
            $fieldsOut[] = ['field' => $f, 'datum' => $datum];
        }
        if ($ep['undeclaredBody']) {
            $undeclared[] = ['endpoint' => $ep['key'], 'method' => $ep['method']];
        }
        $ep['fields'] = $fieldsOut;
        $epOut[] = $ep;
    }

    // The outside servers and how each is declared.
    $servers = privacyOutsideServers($reg);
    $hostsOut = $servers['hosts'];
    $unclassified = count($servers['undeclared']);

    // Privacy-page existence + cookie-page cross-link signal.
    $privacyRoute = $reg['privacyRoute'];
    $privacyRouteExists = (is_string($privacyRoute) && trim($privacyRoute, '/') !== '')
        ? consentRouteExists($privacyRoute) : false;
    $cookieCfg = loadConsentConfig();
    $cookieRoute = $cookieCfg['policyRoute'] ?? null;
    $cookieRouteExists = (is_string($cookieRoute) && trim($cookieRoute, '/') !== '')
        ? consentRouteExists($cookieRoute) : false;

    $languages = array_values(array_unique(array_filter(qs_project_language_codes(), fn($l) => $l !== 'default')));
    if (empty($languages)) $languages = [$default];
    $names = [];
    foreach ($languages as $code) $names[$code] = qs_language_label($code);

    return [
        'lang'            => $lang,
        'defaultLanguage' => $default,
        'languages'       => $languages,
        'languageNames'   => $names,
        'collectedData' => $collected,
        'hosts'         => $hostsOut,
        'endpoints'     => $epOut,
        'coverage'      => [
            'totalAtoms'          => $totalAtoms,
            'mappedAtoms'         => $mappedAtoms,
            'unmappedAtoms'       => count($unmapped),
            'unmapped'            => $unmapped,
            'undeclaredEndpoints' => $undeclared,
            'unclassifiedHosts'   => $unclassified,
            'undeclaredHosts'     => $servers['undeclared'],
            'unknownRowSources'   => $servers['unknownRowSources'],
            'complete'            => (count($unmapped) === 0 && count($undeclared) === 0 && $unclassified === 0
                && $servers['unknownRowSources'] === 0),
        ],
        'authSeed'           => privacyAuthSeed(),
        'privacyRoute'       => $privacyRoute,
        'privacyRouteExists' => $privacyRouteExists,
        'cookieSection'      => $reg['cookieSection'],
        'cookie'             => ['policyRoute' => $cookieRoute, 'policyRouteExists' => $cookieRouteExists],
    ];
}
