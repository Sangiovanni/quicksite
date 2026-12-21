<?php
/**
 * The runtime handoff — everything the server tells qs.js about this page.
 *
 * A rendered page ends with a run of `<script>` tags: the route schema, the
 * storage namespace, the consent map, the library itself, the theme wiring, the
 * API config, the enum tables, this page's count-sentence strings, QuickSite's
 * own words for its visitor, this route's state stores, and what the server-side
 * resolver already fetched. Together they are the contract between PHP and the
 * browser runtime.
 *
 * WHY THIS FILE EXISTS. That contract had TWO writers that did not agree.
 * PageManagement (the live `/p/<projectId>/` render) emitted seven blocks;
 * Page.php (a compiled page) emitted four, and the compiler emitted one of the
 * missing three by itself. A built site therefore lost QS_CONSENT, QS_RESOLVED
 * and QS_RESOLVED_BY_INDEX — which is not a cosmetic gap:
 *
 *   - qs.js reads an absent window.QS_CONSENT as "no consent layer configured"
 *     and lets every storage write through. A project that had configured
 *     consent lost the gate in production, silently, while its own policy pages
 *     went on promising a banner.
 *   - without the resolved blocks, a state store bound to the same endpoint the
 *     resolver already fetched re-fetches it on load, and client code has no
 *     access to the values the page was rendered with.
 *
 * ⚠ ORDER IS PART OF THE CONTRACT, not formatting.
 *   - the storage namespace and the served route go BEFORE qs.js, because its
 *     IIFE reads window.QS_PROJECT and window.QS_ROUTE synchronously at load;
 *     after it, QS.routeParams has already been set from undefined
 *   - the consent map goes BEFORE qs.js too: the gate reads an absent map as a
 *     layer that is off, so from the library's first line every read and write
 *     is judged against the map the page carries
 *   - the state stores go AFTER qs-api-config, because a store's endpoint
 *     resolves against QS_API_ENDPOINTS
 *   - the page-events script goes LAST, because an onload chain can call
 *     fetchState and needs the stores to exist
 *
 * ⚠ WHAT IT DOES NOT DO: gather. Each caller supplies values, because the
 * SOURCES legitimately differ — a live render reads data/state-stores.json for
 * the current route, a compiled page already has that route's stores baked in.
 * What must never differ is the order and the content, and that is what lives
 * here.
 *
 * ⚠ EVERY VALUE IN AN INLINE SCRIPT GOES THROUGH qs_inline_script_json(), here
 * and in every other file that writes one. See that function for why.
 */

if (!function_exists('qs_inline_script_json')) {
    /**
     * A data value, as the JavaScript expression that reads it, for writing
     * inside an inline `<script>` element.
     *
     * The HTML tokenizer reads a script element's content before JavaScript
     * does, and it knows nothing of JavaScript strings: it ends the element at
     * the first end tag it meets, and a `<!--` switches it into states where
     * the real end tag no longer counts. A `<` taken from a value can do either,
     * whatever quoting surrounds it. So the rule is that the element's content
     * holds no `<` from a value at all:
     *
     *   JSON_HEX_TAG            writes `<` and `>` as \u003C and \u003E, which
     *                           JavaScript reads as the same characters. This is
     *                           the flag the rule rests on.
     *   JSON_UNESCAPED_SLASHES  kept. The `\/` it switches off only existed to
     *                           break an end tag, which the flag above already
     *                           makes impossible; keeping it leaves every page
     *                           whose values hold no `<` or `>` byte-identical.
     *   unicode left escaped    (no JSON_UNESCAPED_UNICODE) — as before, so every
     *                           non-ASCII character, U+2028 and U+2029 included,
     *                           is written \uXXXX.
     *   no HEX_AMP/APOS/QUOT    those matter inside an HTML attribute; script
     *                           data has no character references and no
     *                           attribute quotes to break.
     *   JSON_INVALID_UTF8_SUBSTITUTE
     *                           a byte sequence that is not UTF-8 becomes
     *                           U+FFFD (written \ufffd) instead of failing the
     *                           whole value. Values reach this function from the
     *                           request — a route param is the URL segment,
     *                           decoded — and from an API's response body, and
     *                           neither is promised to be UTF-8.
     *
     * ⚠ IT NEVER RETURNS AN EMPTY VALUE. Every caller writes the result after
     * `=` or inside a call, so an empty result leaves `x=;` and the browser drops
     * the whole script, every other statement in it included. A value that still
     * cannot be encoded (INF, NAN, a resource, nesting past json_encode's depth)
     * is written as `null`. Valid input is written exactly as without the flag.
     *
     * One function for every writer, so the rule has no exceptions: the runtime
     * handoff's blocks below, both theme scripts (Page.php, PageManagement.php),
     * the component preview (public/p/index.php) and the admin panel's own config
     * blocks. It lives HERE because a build copies this file and a built page
     * calls it at request time; a file of its own would have to join the build's
     * copy list too.
     *
     * @param mixed $value Any value.
     */
    function qs_inline_script_json(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? 'null' : $json;
    }
}

if (!function_exists('qs_js_single_quoted')) {
    /**
     * One call argument as a complete single-quoted JavaScript literal: whatever
     * $value holds, the literal is valid, reads back as exactly $value, and
     * carries no "<" into the page.
     *
     * A data value goes through qs_inline_script_json() above; a call argument
     * goes through this literal. It lives here, beside the encoder, for the same
     * reason: a build copies this file, and a built page of a multilingual site
     * writes its translated call arguments when it is served
     * (qs_translated_call_argument() below).
     *
     * Single quotes, because CallTransformer::isValidHandler()'s scanner
     * understands only those. What is escaped, and why:
     *   \  '              the literal's own escape and delimiter
     *   LF CR U+2028 U+2029
     *                     line terminators: a raw one ends the literal early, a
     *                     syntax error that takes the whole handler — or the
     *                     whole page-events script — down with it
     *   <                 as \x3C: the call lands inside a <script> element (page
     *                     events) or an attribute, and a "<" from a value could
     *                     end the element or switch the HTML tokenizer's state
     *   NUL               as \x00: the HTML parser replaces a raw one with U+FFFD,
     *                     so the literal would no longer hold the value
     * strtr() makes one pass and never rescans what it wrote, so no escape can
     * be escaped again. The escapes for line terminators, "<" and NUL are a
     * backslash and ASCII letters and digits: htmlspecialchars() leaves them
     * alone, so an attribute reads them exactly as a script element does.
     */
    function qs_js_single_quoted(string $value): string
    {
        return "'" . strtr($value, [
                '\\'       => '\\\\',
                "'"        => "\\'",
                "\n"       => '\\n',
                "\r"       => '\\r',
                "\u{2028}" => '\\u2028',
                "\u{2029}" => '\\u2029',
                '<'        => '\\x3C',
                "\0"       => '\\x00',
        ]) . "'";
    }
}

if (!function_exists('qs_call_argument_js')) {
    /**
     * One argument as it is written into a QS.*() call: the handler's own
     * `event` or `this` bare, anything else as a qs_js_single_quoted() literal.
     */
    function qs_call_argument_js(string $value): string
    {
        return ($value === 'event' || $value === 'this') ? $value : qs_js_single_quoted($value);
    }
}

if (!function_exists('qs_translated_call_argument')) {
    /**
     * A translatable call argument, looked up in THIS request's language and
     * written as qs_call_argument_js() writes any argument.
     *
     * Both surfaces call it: the live render while it renders, and a compiled
     * page of a multilingual build each time it is served. A build compiles
     * each route once, so a lookup made while building would answer in the
     * build's language for every language of the site.
     *
     * @param string      $value   The argument as authored: a translation key.
     * @param string|null $keyword The keyword argument's name (`toastSuccessKey`),
     *                             or null for a positional argument.
     *   positional: a value with no translation passes through unchanged — it is
     *               the author's own text (the "Custom text" choice)
     *   keyword:    written as `name=<translation>`, the missing marker included
     * qs.js shows these as text: a translation's markers are removed and its words kept
     * (qs_text_word_plain(), textMarkers.php).
     */
    function qs_translated_call_argument(string $value, ?string $keyword): string
    {
        require_once __DIR__ . '/../classes/Translator.php';
        require_once __DIR__ . '/textMarkers.php';
        $translated = qs_text_word_plain(Translator::translate($value), $value);
        if ($keyword !== null) {
            return qs_call_argument_js($keyword . '=' . $translated);
        }
        if (Translator::isMissing($translated)) {
            $translated = $value;
        }
        return qs_call_argument_js($translated);
    }
}

// ---------------------------------------------------------------------------
// What a page's head and its script tags link: the icon, and the `?v=` number
// after each file. Here because both page shells (PageManagement on /p/, Page in
// a build) and the build command need them, and a build already carries this
// file.
// ---------------------------------------------------------------------------

if (!function_exists('qs_asset_version')) {
    /**
     * The `?v=` number a page writes after a file it links: the file's date.
     *
     * A browser keeps a file under its whole address, query included. When the
     * file changes its date changes, the address is new, and the browser fetches
     * it once and keeps that copy as before. Without a number a redeployed site
     * can go on running the copy a visitor's browser kept.
     *
     * On /p/ every page reads it, because the files change while the author
     * works. A build writes ONE number, the time it was made, into its parameters
     * (qs-site.php), and its pages use that: they make no check of their own.
     * A file that is not there gets the current time, as style.css always has.
     */
    function qs_asset_version(string $file): string
    {
        return (string) (is_file($file) ? filemtime($file) : time());
    }
}

if (!function_exists('qs_page_icon_path')) {
    /**
     * The icon a page of this project names: CONFIG['FAVICON_PATH'], else the
     * conventional /assets/images/favicon.png. Whether a page LINKS it is
     * qs_page_icon_linked()'s question.
     */
    function qs_page_icon_path(): string
    {
        return (defined('CONFIG') && isset(CONFIG['FAVICON_PATH']) && is_string(CONFIG['FAVICON_PATH'])
                && CONFIG['FAVICON_PATH'] !== '')
            ? CONFIG['FAVICON_PATH']
            : '/assets/images/favicon.png';
    }
}

if (!function_exists('qs_page_icon_linked')) {
    /**
     * Whether a page links its icon: an absolute URL (https?://, //, data:) always,
     * a path on the site only when the file is in $contentPath (the folder holding
     * assets/). A link to a file that is not there costs a request that fails on
     * every page view, which is what a new project's default path did.
     *
     * Asked on /p/ by every page, and by the build once, for the copy it made: a
     * built page links what the build found and makes no check of its own.
     */
    function qs_page_icon_linked(string $iconPath, string $contentPath): bool
    {
        if (preg_match('#^(https?:)?//|^data:#i', $iconPath) === 1) {
            return true;
        }
        return $contentPath !== '' && is_file($contentPath . '/' . ltrim($iconPath, '/'));
    }
}

if (!function_exists('qs_page_icon_href')) {
    /**
     * The icon link's href: an absolute URL as written, a path on the site joined
     * with the base the page composes against (it ends with '/').
     */
    function qs_page_icon_href(string $iconPath, string $base): string
    {
        return preg_match('#^(https?:)?//|^data:#i', $iconPath) === 1
            ? $iconPath
            : $base . ltrim($iconPath, '/');
    }
}

if (!function_exists('qs_runtime_handoff')) {
    /**
     * Emit the whole handoff for one page.
     *
     * @param array $ctx {
     *   base:               string  URL prefix for script srcs, trailing slash —
     *                               the base the page is served under, which
     *                               QS_ROUTE also hands the browser
     *   contentPath:        string  filesystem dir holding scripts/
     *   runtimeFile:        ?string the file `scripts/qs.js` serves, when it is
     *                               not the one in contentPath (on /p/, the
     *                               engine's own copy)
     *   assetVersion:       ?string a build's one `?v=` number; null on /p/,
     *                               where each script carries its file's date
     *   projectKey:         string  PROJECT_NAME — the browser-storage namespace
     *   route:              ?array  the route this request resolved, from the
     *                               router call the page was rendered with:
     *                               ['path' => string, 'params' => array,
     *                                'found' => bool]; null when there is none
     *   lang:               string  the language this page composed its site
     *                               addresses with (processUrl()), as that render
     *                               path holds it; QuickSite's own words for the
     *                               visitor (6c) are written in it
     *   languages:          array   qs_project_languages(): the project's codes,
     *                               [] when it is in one language
     *   themeEnabled:       bool
     *   themeToggleEnabled: bool
     *   consentPayload:     ?array  from qs_consent_payload(), null when off
     *   countStrings:       array   from qs_api_count_strings() — this page's
     *                               language, for count-sentence bindings
     *   stateStores:        array   this route's stores ({storeId => def})
     *   resolverConfigs:    array   this route's resolvers (for hydration matching)
     *   resolvedVars:       array   what they resolved to
     *   pageEventsScript:   string  precompiled <script> tag, or ''
     *   extraScripts:       array   additional script URLs
     * }
     */
    function qs_runtime_handoff(array $ctx): string
    {
        $base        = (string) ($ctx['base'] ?? '/');
        $contentPath = (string) ($ctx['contentPath'] ?? '');
        $projectKey  = (string) ($ctx['projectKey'] ?? 'default');

        // Every script this page loads carries a `?v=` number (qs_asset_version()).
        $fixedVersion = isset($ctx['assetVersion']) ? (string) $ctx['assetVersion'] : null;
        $v = static function (string $file) use ($fixedVersion): string {
            return '?v=' . ($fixedVersion ?? qs_asset_version($file));
        };

        $out = '';

        // 1. Route schema — window.QS_ROUTES, the project's route table.
        if ($contentPath !== '' && file_exists($contentPath . '/scripts/qs-route-schema.js')) {
            $out .= '<script src="' . $base . 'scripts/qs-route-schema.js' . $v($contentPath . '/scripts/qs-route-schema.js') . '"></script>';
        }

        // 2. Storage namespace. It MUST come from the server: at /p/<id>/ the id
        //    is a URL segment, but a built site is served from its own root and
        //    the path carries no id at all, so anything derived from
        //    location.pathname would give development and production different
        //    key prefixes for the same site.
        //
        //    QS_ROUTE rides the same tag, for the same reason: qs.js sets
        //    QS.routePath / QS.routeParams / QS.routeFound from it when it loads.
        //    It is the route the SERVER resolved for this request, so the browser
        //    derives nothing from its own address. That address may start with a
        //    base the router removed (the /p/<projectId>/ preview, a URL space)
        //    and the router also takes off a multilingual site's language
        //    segment, applies internal aliases, decodes segments and picks the
        //    winning route; a second router in qs.js would have to agree with it
        //    on all of that. A route that was not found carries no path and no
        //    params, and the params are always written as an object.
        //
        //    It also carries the base the page is served under (`/p/<id>/`, a
        //    URL space, `/`): qs.js composes the one target the server never sees
        //    as an argument — the magic-link `?return=` — against it, and exposes
        //    it as QS.basePath to code an author writes by hand.
        //
        //    And what else the page composed its own site addresses with
        //    (processUrl()): the page's language and the project's languages. A
        //    binding writes an address from data after the page is served, and
        //    qs.js composes it as the server composed a written one, so the two
        //    land in the same place (its _qsComposeSiteAddress()).
        $routeCtx = is_array($ctx['route'] ?? null) ? $ctx['route'] : [];
        $found = ($routeCtx['found'] ?? false) === true;
        $route = [
            'path'      => $found && is_string($routeCtx['path'] ?? null) ? $routeCtx['path'] : null,
            'params'    => (object) ($found && is_array($routeCtx['params'] ?? null) ? $routeCtx['params'] : []),
            'found'     => $found,
            'base'      => $base,
            'lang'      => (string) ($ctx['lang'] ?? ''),
            'languages' => array_values(array_filter(
                is_array($ctx['languages'] ?? null) ? $ctx['languages'] : [],
                static fn($l): bool => is_string($l) && $l !== ''
            )),
        ];
        $out .= '<script>window.QS_PROJECT=' . qs_inline_script_json($projectKey)
              . ';window.QS_ROUTE=' . qs_inline_script_json($route) . ';</script>';

        // 3. Consent map — drives qs.js's read and write gating. Emitting nothing
        //    means "no layer configured", which is why the payload must be passed
        //    in rather than assumed absent. It is plain data, written BEFORE the
        //    library: the gate reads an absent map as a layer that is off, so a
        //    reader running between the library and a map written after it would
        //    read a refused value.
        if (!empty($ctx['consentPayload']) && is_array($ctx['consentPayload'])) {
            $out .= qs_consent_hydration_script($ctx['consentPayload']);
        }

        // 4. The library.
        $runtimeFile = is_string($ctx['runtimeFile'] ?? null) ? $ctx['runtimeFile'] : $contentPath . '/scripts/qs.js';
        $out .= '<script src="' . $base . 'scripts/qs.js' . $v($runtimeFile) . '"></script>';

        // 5. Theme toggle wiring.
        if (!empty($ctx['themeEnabled']) && !empty($ctx['themeToggleEnabled'])) {
            $out .= qs_theme_toggle_script($projectKey);
        }

        // 6. API config, then the enum registry. Enums load even when empty so
        //    QS.enum has a table to look against instead of warning.
        $apiConfigFile = $contentPath . '/scripts/qs-api-config.js';
        $apiConfig = $contentPath !== '' && is_file($apiConfigFile) ? @file_get_contents($apiConfigFile) : false;
        // The compiled registry is a JSON object. A quoted key after its opening brace names a client API.
        if (is_string($apiConfig) && preg_match('/^window\.QS_API_ENDPOINTS\s*=\s*\{\s*"/m', $apiConfig) === 1) {
            $out .= '<script src="' . $base . 'scripts/qs-api-config.js' . $v($apiConfigFile) . '"></script>';
        }
        if ($contentPath !== '' && file_exists($contentPath . '/scripts/qs-enums.js')) {
            $out .= '<script src="' . $base . 'scripts/qs-enums.js' . $v($contentPath . '/scripts/qs-enums.js') . '"></script>';
        }

        // 6b. Count-sentence strings, in THIS page's language.
        //
        // They cannot travel in qs-api-config.js above: that file is written
        // once per project, so whichever language wrote it last would be served
        // to everyone. The compiled config carries the translation KEYS, which
        // are language-independent; the sentences ride the page, like every
        // other per-request value in this run.
        $countStrings = is_array($ctx['countStrings'] ?? null) ? $ctx['countStrings'] : [];
        if (!empty($countStrings)) {
            $out .= '<script>window.QS_COUNT_STRINGS=' . qs_inline_script_json($countStrings) . ';</script>';
        }

        // 6c. QuickSite's own words for this page's visitor, in THIS page's
        //     language, like the sentences above: the toasts qs.js shows after a
        //     call, and, when step 5 wired the theme switch, its two labels, which
        //     that wiring reads. The words the runtime shows, and no other: a
        //     page's other QuickSite words are written into its HTML. The language
        //     is the one this page composed its addresses with, the project's
        //     default on a site in one language (whose addresses name none).
        $wordsLang = (string) ($ctx['lang'] ?? '');
        if (function_exists('qs_resolve_project_language')) {
            $wordsLang = qs_resolve_project_language($wordsLang !== '' ? $wordsLang : null);
        }
        $shownGroups = ['toast' => true];
        if (!empty($ctx['themeEnabled']) && !empty($ctx['themeToggleEnabled'])) {
            $shownGroups['themeSwitch'] = true;
        }
        $visitorWords = array_intersect_key(qs_visitor_words($wordsLang), $shownGroups);
        if ($visitorWords !== []) {
            $out .= '<script>window.QS_VISITOR_WORDS=' . qs_inline_script_json($visitorWords) . ';</script>';
        }

        // 7. This route's state stores.
        $stateStores = is_array($ctx['stateStores'] ?? null) ? $ctx['stateStores'] : [];
        if (!empty($stateStores)) {
            $out .= '<script>window.QS_STATE_STORES=' . qs_inline_script_json($stateStores) . ';</script>';
        }

        // 8 + 9. Resolver handoff.
        $out .= qs_resolved_hydration_scripts(
            $stateStores,
            is_array($ctx['resolverConfigs'] ?? null) ? $ctx['resolverConfigs'] : [],
            is_array($ctx['resolvedVars'] ?? null) ? $ctx['resolvedVars'] : []
        );

        // 10. Caller-supplied extras.
        foreach (($ctx['extraScripts'] ?? []) as $src) {
            $out .= '<script src="' . htmlspecialchars((string) $src, ENT_QUOTES, 'UTF-8') . '"></script>';
        }

        // 11. Page events LAST — an onload chain may call fetchState.
        $out .= (string) ($ctx['pageEventsScript'] ?? '');

        return $out;
    }
}

if (!function_exists('qs_resolved_hydration_scripts')) {
    /**
     * `window.QS_RESOLVED` and `window.QS_RESOLVED_BY_INDEX`.
     *
     * QS_RESOLVED is store-keyed and exists to SKIP work: when the server-side
     * resolver already fetched the endpoint a state store is bound to, the
     * store seeds itself from these values and does not fetch again on load.
     * The data is already in the DOM; a second request for it on first paint is
     * pure waste. Later fetches (search, paginate, load more) are unaffected.
     *
     * The match is "same endpoint, same field name". An author who exposes a
     * resolver key under a different name than the store's field gets no
     * hydration and a normal fetch — a silent no-op, not an error.
     *
     * QS_RESOLVED_BY_INDEX mirrors the PHP-side `r0` / `r1` namespace, so client
     * code can address values the same way a template does. It is emitted
     * for shared resolvers, with or without state stores. With server-only
     * delivery on the route, a store needs every response field from shared
     * resolvers of its own endpoint before it can skip its first fetch.
     *
     * @param array $stateStores     This route's stores.
     * @param array $resolverConfigs This route's resolvers.
     * @param array $resolvedVars    Flat + `rN` values from the lifecycle.
     */
    function qs_resolved_hydration_scripts(array $stateStores, array $resolverConfigs, array $resolvedVars): string
    {
        if (empty($resolverConfigs) || empty($resolvedVars)) {
            return '';
        }

        // Only omission and explicit browser delivery allow sharing. Keep original indexes.
        $shared = array_filter($resolverConfigs, static fn(array $config): bool =>
            !array_key_exists('delivery', $config) || $config['delivery'] === 'browser'
        );
        $restricted = count($shared) !== count($resolverConfigs);
        $byIndex = [];
        $byEndpoint = [];
        $ambiguous = [];
        if ($restricted) {
            foreach ($shared as $index => $config) {
                if (empty($config['endpoint'])) {
                    continue;
                }
                $key = 'r' . $index;
                $values = $resolvedVars[$key] ?? null;
                if (!is_array($values) || $values === []) {
                    continue;
                }
                $byIndex[$key] = $values;
                $endpoint = $config['endpoint'];
                $previous = $byEndpoint[$endpoint] ?? [];
                $ambiguous[$endpoint] = ($ambiguous[$endpoint] ?? []) + array_intersect_key($previous, $values);
                $byEndpoint[$endpoint] = $previous + $values;
            }
        }

        $out = '';

        // --- store-keyed hydration ---
        if (!empty($stateStores)) {
            $resolverEndpoints = [];
            foreach ($resolverConfigs as $cfg) {
                if (is_array($cfg) && !empty($cfg['endpoint'])) {
                    $resolverEndpoints[] = (string) $cfg['endpoint'];
                }
            }
            $resolverEndpoints = array_unique($resolverEndpoints);

            $byStore = [];
            foreach ($stateStores as $storeId => $store) {
                if (!is_array($store)) {
                    continue;
                }
                $storeEndpoint = (string) ($store['endpoint'] ?? '');
                if ($storeEndpoint === '' || !in_array($storeEndpoint, $resolverEndpoints, true)) {
                    continue;
                }
                $source = $restricted ? ($byEndpoint[$storeEndpoint] ?? []) : $resolvedVars;
                $hydration = [];
                foreach (($store['fields'] ?? []) as $fieldName => $fieldDef) {
                    // Request-only fields carry nothing back from the server.
                    $dir = $fieldDef['dir'] ?? 'request';
                    if ($dir !== 'response' && $dir !== 'both') {
                        continue;
                    }
                    if ($restricted && (!array_key_exists($fieldName, $source)
                        || array_key_exists($fieldName, $ambiguous[$storeEndpoint] ?? []))) {
                        // A partial store seed would suppress the fetch for the missing fields.
                        continue 2;
                    }
                    if (array_key_exists($fieldName, $source)) {
                        $hydration[$fieldName] = $source[$fieldName];
                    }
                }
                if (!empty($hydration)) {
                    $byStore[$storeId] = $hydration;
                }
            }
            if (!empty($byStore)) {
                $out .= '<script>window.QS_RESOLVED=' . qs_inline_script_json($byStore) . ';</script>';
            }
        }

        // --- per-resolver namespace ---
        foreach ($restricted ? [] : $resolvedVars as $key => $val) {
            // `rN` keys only, so a flat variable an author happened to name `r1`
            // stays out of the namespaced bucket.
            if (is_string($key) && preg_match('/^r\d+$/D', $key) && is_array($val)) {
                $byIndex[$key] = $val;
            }
        }
        if (!empty($byIndex)) {
            $out .= '<script>window.QS_RESOLVED_BY_INDEX=' . qs_inline_script_json($byIndex) . ';</script>';
        }

        return $out;
    }
}

if (!function_exists('qs_theme_storage_key')) {
    /**
     * The local-storage key the theme switch keeps a visitor's choice under —
     * the one spelling of it: both page shells read it at load, the toggle
     * script writes it on a click, and the generated cookie policy lists it.
     *
     * The key is namespaced by project for the same reason QS_PROJECT is: two
     * built sites deployed under one origin must not share a theme setting. It
     * stays outside the consent rule: only the visitor's own click on the
     * switch sets it, to keep the choice they just made.
     */
    function qs_theme_storage_key(string $projectKey): string
    {
        return 'qs-theme-' . $projectKey;
    }
}

if (!function_exists('qs_visitor_words')) {
    /**
     * QuickSite's own words for a site's visitor, in $lang: the `visitor` tree of
     * the word files (<secure>/src/translations/<lang>.json, read through
     * qs_starting_words_tree(): the language's own file, its base language's,
     * else English), each {{name}} marker left for whoever shows the word to fill.
     *
     * A build carries no word file and no reader of one: it carries these words
     * resolved, one set per language of its site, in its parameters (qs-site.php,
     * which its front controller defines as QS_BUILD_WORDS), and a built page
     * reads its language's set. [] when neither holds the language.
     *
     * Read by the handoff above (the words the runtime shows, per page), by a
     * build's front controller for the 404 page of a site that has none, and by
     * the build, which writes the sets. A site's fatal page reads QS_BUILD_WORDS
     * itself (errorHygiene.php): it can be written before this file is loaded.
     */
    function qs_visitor_words(string $lang): array
    {
        if (defined('QS_BUILD_WORDS')) {
            $sets = QS_BUILD_WORDS;
            return is_array($sets[$lang] ?? null) ? $sets[$lang] : [];
        }
        if (!defined('SECURE_FOLDER_PATH') || !is_file(SECURE_FOLDER_PATH . '/src/functions/startingTexts.php')) {
            return [];
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/startingTexts.php';
        return qs_starting_words_tree($lang, 'visitor');
    }
}

if (!function_exists('qs_theme_toggle_script')) {
    /**
     * The `[data-theme-toggle]` wiring: set the icon and label on load and on
     * click, and persist the choice under this project's own key
     * (qs_theme_storage_key()).
     *
     * The label names the mode a press switches to, in QuickSite's word for it in
     * the page's language: read from the page's own words (window.QS_VISITOR_WORDS,
     * which the handoff writes after this script) each time the label is set, so
     * on load and at every press. A page that carries no such word keeps the
     * label it shows.
     */
    function qs_theme_toggle_script(string $projectKey): string
    {
        $js  = '(function(){';
        $js .= 'var key=' . qs_inline_script_json(qs_theme_storage_key($projectKey)) . ';';
        $js .= 'function apply(t){document.documentElement.setAttribute("data-theme",t);try{localStorage.setItem(key,t);}catch(e){}}';
        $js .= 'function word(n){var w=window.QS_VISITOR_WORDS&&window.QS_VISITOR_WORDS.themeSwitch;var v=w?w[n]:null;return typeof v==="string"&&v!==""?v:null;}';
        $js .= 'function sync(t){var label=word(t==="dark"?"light":"dark");document.querySelectorAll("[data-theme-toggle]").forEach(function(b){';
        $js .= 'var icon=b.querySelector(".theme-switch-icon");';
        $js .= 'var lbl=b.querySelector(".theme-switch-label");';
        $js .= 'if(icon)icon.textContent=t==="dark"?"☀️":"🌙";';
        $js .= 'if(lbl&&label!==null)lbl.textContent=label;';
        $js .= 'b.setAttribute("aria-pressed",t==="dark"?"true":"false");';
        $js .= '});}';
        $js .= 'document.addEventListener("DOMContentLoaded",function(){';
        $js .= 'var cur=document.documentElement.getAttribute("data-theme")||"light";';
        $js .= 'sync(cur);';
        $js .= 'document.querySelectorAll("[data-theme-toggle]").forEach(function(b){';
        $js .= 'b.addEventListener("click",function(){';
        $js .= 'var cur=document.documentElement.getAttribute("data-theme")||"light";';
        $js .= 'var next=cur==="dark"?"light":"dark";apply(next);sync(next);';
        $js .= '});});';
        $js .= '});';
        $js .= '})();';
        return '<script>' . $js . '</script>';
    }
}

/**
 * The `<script>` tag that hands a payload to qs.js.
 *
 * ⚠ ABSENCE IS MEANINGFUL. qs.js reads a missing window.QS_CONSENT as "this
 * project has no consent layer" and lets every storage write through. That is
 * correct for a project that never configured one — and it is why a build that
 * merely FORGOT to emit the payload did not look broken: the gate failed open,
 * silently, while the project's own policy pages went on promising a banner.
 * Both surfaces emit through this one function so neither can forget.
 *
 * @param array $payload From qs_consent_payload().
 */
if (!function_exists('qs_consent_hydration_script')) {
function qs_consent_hydration_script(array $payload): string
{
    return '<script>window.QS_CONSENT=' . qs_inline_script_json($payload) . ';</script>';
}
}
