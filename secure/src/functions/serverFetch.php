<?php
/**
 * Server-side equivalent of QS.fetch: serverFetchMulti().
 *
 * Resolves each endpoint reference against the project's API registry
 * (the same `api-endpoints.json` that drives the client-side QS.fetch),
 * substitutes path placeholders + body / query inputs, attaches auth
 * for server-callable endpoints (apiKey / bearer-with-session / cookie),
 * fires curl, and returns a normalised response shape.
 *
 * Used by secure/src/classes/DataResolver.php: per-route resolvers that
 * populate template variables before render.
 *
 *
 * Refusing client-only endpoints:
 *
 *   Endpoints carry a `callableFrom` marker (see
 *   qs_api_effective_callable_from). Endpoints whose effective
 *   value is `client` cannot be invoked here — the call answers
 *   ok=false with a clear error. This is the server-side mirror of the
 *   client-side guard in QS.fetch + the qs-api-config.js filtering that
 *   keeps server-only endpoints out of the public bundle. Defence in
 *   depth: even if a malformed route config tries to call a client-only
 *   endpoint from the server, it fails loudly instead of silently
 *   leaking auth context.
 *
 *
 * Auth handling:
 *
 *   - `none`   → no auth header.
 *   - `apiKey` → read the key from secure/admin/config/api-secrets.php
 *                (gitignored — copy from .example to set up). The key
 *                is looked up by the endpoint's apiId. The tokenSource
 *                names the header it is sent in (`header:<name>`); any
 *                other source is refused, with nothing sent.
 *   - `bearer` → uses the user's session token from $context['session']
 *                ['token']. Without that, the call goes auth-less and
 *                will likely 401 — Tier 3 server-side session wiring
 *                populates this.
 *   - `cookie` → passes through the visitor's cookies (from
 *                $context['cookieHeader'] or $_SERVER['HTTP_COOKIE']), as
 *                qs_api_forwarded_cookies() leaves them: never the engine's
 *                own, never over plain http from a page served over https,
 *                and on an installation only to the page's own host.
 *
 *   An endpoint's own `auth` decides which of these applies:
 *   qs_api_effective_auth(). An endpoint's `headers` are checked before
 *   anything is sent (qs_api_header_map_problem()), because a registry
 *   can arrive by import or by hand.
 *
 *
 * Inputs handling:
 *
 *   $inputs is a flat map of name → value. Inputs whose name matches a
 *   `:placeholder` segment in the endpoint's path get substituted into
 *   the URL (URL-encoded). Remaining inputs go to the request body for
 *   POST/PUT/PATCH (as JSON) or to the query string for GET/HEAD.
 *
 *   The DataResolver is responsible for source resolution
 *   ('param:slug' → routeParams['slug']); this file just consumes the
 *   already-resolved flat values.
 *
 *
 * Return shape:
 *
 *   [
 *       'ok'       => bool,    // 2xx status
 *       'status'   => int,     // HTTP status (0 on transport failure)
 *       'data'     => mixed,   // decoded JSON, or raw string when not JSON
 *       'error'    => string,  // present only on ok=false
 *   ]
 *
 *
 * What a call takes:
 *
 *   endpointRef  Endpoint reference, '@apiId/endpointId' or
 *                'apiId/endpointId' or just 'endpointId'
 *                (searches all APIs in that case).
 *   inputs       Map of input name → already-resolved value.
 *   context      Optional execution context:
 *                  'session'      => ['token' => string, ...]
 *                                    bearer token for the user
 *                  'cookieHeader' => string  the request's Cookie
 *                                    header, read as above
 *                  'apiSecrets'   => array  inject for testing
 *                                    (default: require the
 *                                    gitignored file).
 */

// The API registry READ half only — this file runs on every served page,
// including a built one, and must not drag the authoring class (and its
// utilsManagement dependency) along with it.
require_once __DIR__ . '/apiRegistry.php';
require_once __DIR__ . '/resolverRegistry.php';
require_once __DIR__ . '/installationHelpSource.php';
require_once __DIR__ . '/../classes/OutboundUrlPolicy.php';

/**
 * Internal — build a curl handle + bookkeeping for one call. Holds all
 * the deterministic work (registry lookup, callableFrom gate,
 * URL/body/headers construction, auth resolution, cache eligibility +
 * read) so serverFetchMulti does ONLY the actual transport, and only
 * for the genuine cache misses.
 *
 * Return shape:
 *   ['state' => 'error',    'result' => <response envelope, ok:false>]
 *   ['state' => 'hit',      'result' => <cached envelope, ok:true>,
 *                            'cacheStatus' => 'hit']
 *   ['state' => 'prepared', 'handle' => <curl handle>,
 *                            'endpointRef' => '<apiId/endpointId without leading @>',
 *                            'inputs' => <canonicalised inputs for cache key>,
 *                            'cacheable' => <bool>,
 *                            'cacheTTL' => <int>,
 *                            'cacheStatus' => 'miss'|'skip'|'disabled']
 */
function _serverFetchPrepare(string $endpointRef, array $inputs, array $context): array {
    // Strip leading '@' if present (registry-mode convention from QS.fetch).
    $endpointRef = ltrim($endpointRef, '@');

    // Parse 'apiId/endpointId' vs bare 'endpointId'.
    $apiId = null;
    $endpointId = $endpointRef;
    if (strpos($endpointRef, '/') !== false) {
        [$apiId, $endpointId] = explode('/', $endpointRef, 2);
    }

    // Resolve the endpoint via the project's registry.
    $endpoint = qs_api_get_endpoint($endpointId, $apiId);
    if ($endpoint === null) {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => "Endpoint not found in registry: @{$endpointRef}",
        ]];
    }

    // callableFrom enforcement. Need the merged API config for
    // effectiveCallableFrom; getEndpoint gives us apiAuth + apiId but not
    // the full $api array, so re-fetch via getApi.
    $api = qs_api_get($endpoint['apiId']);
    if ($api === null) {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => "API not found for resolved endpoint: {$endpoint['apiId']}",
        ]];
    }
    $callableFrom = qs_api_effective_callable_from($api, $endpoint);
    if ($callableFrom === 'client') {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => "Endpoint @{$endpointRef} is marked callableFrom='client' and cannot be invoked server-side. Either change its callableFrom to 'server' / 'both' in /admin/apis, or call it from the browser via QS.fetch.",
        ]];
    }

    if (!empty($context['remoteHelp']) && !qs_is_remote_help_endpoint($api, $endpoint)) {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => 'Remote help requires an anonymous server-callable HTTPS GET endpoint',
        ]];
    }

    // Identify which inputs map to path :placeholders so they don't
    // also end up in the body / query string.
    $rawPath = $endpoint['path'] ?? '';
    $pathPlaceholders = [];
    if (preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $rawPath, $matches)) {
        $pathPlaceholders = $matches[1];
    }

    // Substitute path placeholders through the SHARED rule
    // (qs_api_substitute_path in apiRegistry.php), so the resolver, the test
    // panel and QS.fetch agree on what an omitted parameter leaves behind.
    //
    // This used to substitute only what was supplied and leave every other
    // `:name` literal, without distinguishing required from optional — so a
    // resolver with an optional path parameter and no input for it fetched a
    // URL containing the literal string `:name`. Optional-and-omitted is now
    // removed (with its label, for the key/value path-pair convention);
    // required-and-missing is still left literal, deliberately, so the
    // upstream's own 404 surfaces the misconfiguration.
    $substitution = qs_api_substitute_path($rawPath, $inputs, $endpoint['parameters'] ?? []);
    $path = $substitution['path'];
    $url = rtrim($endpoint['baseUrl'] ?? '', '/') . $path;

    // Method.
    $method = strtoupper($endpoint['method'] ?? 'GET');
    $isBodyless = in_array($method, ['GET', 'HEAD'], true);

    // Split the non-path inputs into either body (POST/PUT/PATCH) or
    // query string (GET/HEAD).
    $nonPathInputs = [];
    foreach ($inputs as $name => $value) {
        if (!in_array($name, $pathPlaceholders, true)) {
            $nonPathInputs[$name] = $value;
        }
    }

    $body = null;
    if ($isBodyless) {
        if (!empty($nonPathInputs)) {
            $queryParts = [];
            foreach ($nonPathInputs as $name => $value) {
                if ($value === null || $value === '') continue;
                $queryParts[] = rawurlencode($name) . '=' . rawurlencode((string) $value);
            }
            if (!empty($queryParts)) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . implode('&', $queryParts);
            }
        }
    } else {
        if (!empty($nonPathInputs)) {
            $body = json_encode($nonPathInputs);
        }
    }

    // SSRF guard: baseUrl comes from the project's API
    // registry (author-controlled), so validate the final URL before fetching
    // — block non-http(s) schemes + loopback/private/metadata addresses and
    // pin the resolved IP so DNS can't rebind. Checked before the cache read
    // so an internal URL is refused outright, cached or not. A host that does
    // not resolve is not refused: it gives no answer, like a server that is
    // down, and its last good copy is looked for below.
    $ssrf = OutboundUrlPolicy::check($url);
    $unresolved = $ssrf['unresolved'] ?? false;
    if (!$ssrf['ok'] && !$unresolved) {
        return ['state' => 'error', 'result' => [
            'ok'     => false,
            'status' => 0,
            'data'   => null,
            'error'  => "Endpoint @{$endpointRef} blocked by SSRF policy: {$ssrf['error']}",
        ]];
    }

    // Build headers.
    $headers = ['Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    // What this endpoint's own `auth` means. A value that means nothing is
    // refused here as it is when saved: a registry can arrive by import or by hand.
    $auth = qs_api_effective_auth(($endpoint['apiAuth'] ?? []) ?: ['type' => 'none'], $endpoint['auth'] ?? null);
    if ($auth === null) {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => "Invalid auth on endpoint @{$endpointRef}: it is inherit, none, required or an auth object.",
        ]];
    }
    $authType = $auth['type'] ?? 'none';

    if ($authType === 'apiKey') {
        // The key goes in a request header and nowhere else: refused rather than
        // sent bare, whatever a registry written by hand names.
        $tokenSource = $auth['tokenSource'] ?? null;
        $headerName = is_string($tokenSource) && strpos($tokenSource, 'header:') === 0 ? substr($tokenSource, 7) : null;
        if ($headerName === null) {
            return ['state' => 'error', 'result' => [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => "The tokenSource of API '{$endpoint['apiId']}' must be header:<name>: an API key is sent in a request header.",
            ]];
        }
        // The name is sent verbatim, so it must be an RFC 7230 token. Saving an
        // API refuses any other name, but an imported registry reaches this point
        // without that check.
        if (!qs_http_header_name_is_token($headerName)) {
            return ['state' => 'error', 'result' => [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => "Invalid header name in the tokenSource of API '{$endpoint['apiId']}'.",
            ]];
        }
        // Pull the secret from secure/admin/config/api-secrets.php. The
        // file is gitignored — see api-secrets.php.example for the format
        // + the security disclosure. $context['apiSecrets'] allows tests
        // to inject without touching disk.
        $apiSecrets = $context['apiSecrets'] ?? null;
        if ($apiSecrets === null) {
            $secretsPath = defined('SECURE_FOLDER_PATH')
                ? SECURE_FOLDER_PATH . '/admin/config/api-secrets.php'
                : __DIR__ . '/../../admin/config/api-secrets.php';
            $apiSecrets = file_exists($secretsPath) ? require $secretsPath : [];
        }
        $apiIdForSecret = $endpoint['apiId'];
        if (!isset($apiSecrets[$apiIdForSecret]) || $apiSecrets[$apiIdForSecret] === '') {
            return ['state' => 'error', 'result' => [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => "apiKey not configured for API '{$apiIdForSecret}' in <secure>/admin/config/api-secrets.php (see .example template).",
            ]];
        }
        $keyValue = $apiSecrets[$apiIdForSecret];
        if (!is_string($keyValue) || !qs_http_header_value_is_safe($keyValue)) {
            return ['state' => 'error', 'result' => [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => "The apiKey of API '{$apiIdForSecret}' must be text with no line break or NUL.",
            ]];
        }
        $headers[] = $headerName . ': ' . $keyValue;
    } elseif ($authType === 'bearer') {
        // The user's session bearer token. Provided by the caller via
        // $context['session']['token'] — Tier 3 server-side session
        // wiring populates this from the cookie/header on the incoming
        // request. Without it the call goes auth-less and will likely 401
        // — that's a clearer signal than silently calling unauthed.
        $token = $context['session']['token'] ?? null;
        if ($token !== null && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
    } elseif ($authType === 'cookie') {
        // The server side of the browser's `credentials: 'include'`: the visitor's
        // cookies, as the one function leaves them. Nothing left, no header.
        $cookieHeader = qs_api_forwarded_cookies(
            $context['cookieHeader'] ?? ($_SERVER['HTTP_COOKIE'] ?? null),
            (string) ($ssrf['host'] ?? ''),
            (string) ($ssrf['scheme'] ?? '')
        );
        if ($cookieHeader !== null) {
            $headers[] = 'Cookie: ' . $cookieHeader;
        }
    } elseif ($authType === 'basic') {
        // Basic auth from $context — same shape as bearer (token = the
        // already-base64-encoded user:pass blob). Rare server-side use
        // case; ship for completeness.
        $token = $context['session']['token'] ?? null;
        if ($token !== null && $token !== '') {
            $headers[] = 'Authorization: Basic ' . $token;
        }
    }
    // authType === 'none' or anything unrecognised → no auth header.

    // Endpoint-level extra headers (rare but supported), each sent verbatim, so the
    // map is checked as it is when saved: a registry can arrive by import or by hand.
    $headerProblem = qs_api_header_map_problem($endpoint['headers'] ?? null, $auth);
    if ($headerProblem !== null) {
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => "Endpoint @{$endpointRef} not called: {$headerProblem}",
        ]];
    }
    foreach ($endpoint['headers'] ?? [] as $key => $value) {
        $headers[] = $key . ': ' . $value;
    }

    // TODO: telemetry hook.
    // The right place for a per-call observe(start, endpoint, callableFrom)
    // before curl_exec + observe(end, status, durationMs, cacheHit) after.

    $cache = qs_server_fetch_cache_lookup('@' . $endpointRef, $inputs, $context, $authType);
    if (isset($cache['state'])) {
        return $cache;
    }
    ['cacheTTL' => $cacheTTL, 'cacheable' => $cacheable, 'cacheStatus' => $cacheStatus,
        'stale' => $stale, 'budget' => $budget] = $cache;

    if ($unresolved) {
        $copy = qs_server_fetch_last_copy('@' . $endpointRef, $inputs, $stale, $budget);
        if ($copy !== null) {
            return ['state' => 'hit', 'result' => $copy, 'cacheStatus' => 'stale'];
        }
        return ['state' => 'error', 'result' => [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'down' => true,
            'error' => "Endpoint @{$endpointRef} could not be reached: {$ssrf['error']}",
        ]];
    }

    $transfer = null;
    // Prepare the curl handle. CURLOPT_RETURNTRANSFER is on so we can
    // recover the body via curl_multi_getcontent.
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, // SSRF: no redirect-following (OutboundUrlPolicy checks one URL)
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($budget !== null) {
        $transfer = (object) ['body' => '', 'refused' => false];
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $piece) use ($budget, $transfer): int {
            $bytes = strlen($piece);
            if (!$budget->reserve(strlen($transfer->body) + $bytes, $bytes)) {
                $transfer->refused = true;
                return 0;
            }
            $transfer->body .= $piece;
            return $bytes;
        });
    }
    if (!empty($ssrf['resolve'])) {
        curl_setopt($ch, CURLOPT_RESOLVE, $ssrf['resolve']); // pin the checked IP
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    return [
        'state'       => 'prepared',
        'handle'      => $ch,
        'transfer'    => $transfer,
        'stale'       => $stale,
        'budget'      => $budget,
        'endpointRef' => $endpointRef,   // stripped of leading '@'
        'inputs'      => $inputs,        // for cache key on write
        'cacheable'   => $cacheable,
        'cacheTTL'    => $cacheTTL,
        'cacheStatus' => $cacheStatus,
    ];
}

/**
 * Decode a response body.
 */
function _serverFetchParseResponse(string $responseBody, int $httpCode): array {
    // JSON when it parses; raw string otherwise (the resolver's expose
    // mapping reads dot-paths into the decoded value, so non-JSON
    // responses simply yield null exposes — the template's `onMiss`
    // fallback handles it).
    $decoded = json_decode($responseBody, true, flags: JSON_BIGINT_AS_STRING);
    $data = ($decoded !== null || json_last_error() === JSON_ERROR_NONE)
        ? $decoded
        : $responseBody;
    return [
        'ok'     => $httpCode >= 200 && $httpCode < 300,
        'status' => $httpCode,
        'data'   => $data,
    ];
}

function qs_server_fetch_cache_lookup(string $cacheRef, array $inputs, array $context, string $authType): array {
    require_once __DIR__ . '/resolverCache.php';
    $cacheTTL = (int) ($context['cacheTTL'] ?? 0);
    $cacheable = false;
    $cacheStatus = 'skip';
    $stale = null;
    $budget = $context['answerBudget'] ?? null;
    if ($cacheTTL <= 0) {
        $cacheStatus = 'skip';
    } elseif (!isResolverAuthCacheable($authType)) {
        $cacheStatus = 'disabled';
    } else {
        $cacheable = true;
        $cached = qs_read_resolver_cache_entry($cacheRef, $inputs, $budget);
        if ($cached !== null) {
            $fresh = $cached['expires_at'] >= time();
            if ($fresh || ($cached['retry_at'] ?? 0) > time()) {
                if (qs_resolver_cache_take($cached, $budget)) {
                    return ['state' => 'hit', 'result' => $cached['response'], 'cacheStatus' => $fresh ? 'hit' : 'stale'];
                }
                return ['state' => 'error', 'result' => qs_server_fetch_size_error()];
            }
            $stale = $cached;
        }
        $cacheStatus = 'miss';
    }

    return compact('cacheTTL', 'cacheable', 'cacheStatus', 'stale', 'budget');
}

/** The last good copy of a source that is down, its next call put off. Null with none, or with none the page has room for. */
function qs_server_fetch_last_copy(string $endpointRef, array $inputs, ?array $stale, ?QsRepeatAnswerBudget $budget): ?array {
    if ($stale === null || ($budget !== null && !$budget->fits($stale['body_bytes'], $stale['body_bytes']))) {
        return null;
    }
    qs_resolver_cache_defer($endpointRef, $inputs, $stale, $budget);
    return qs_resolver_cache_take($stale, $budget) ? $stale['response'] : null;
}

function qs_server_fetch_size_error(): array {
    return ['ok' => false, 'status' => 0, 'data' => null, 'down' => true,
        'error' => 'Resolver answer exceeds the repeat byte budget'];
}

/**
 * Parallel multi-endpoint fetch.
 *
 * Accepts an array of fetch specs and fires them concurrently via
 * curl_multi_*. Each spec gets its OWN preparation pass (cache lookup,
 * URL/header build, auth resolution); cache hits short-circuit without
 * touching curl_multi. Only the genuine cache-miss specs are added to
 * the multi-handle.
 *
 * Returns results in the SAME order as the input specs (a results array
 * indexed 0..N-1). Each result has the return shape at the top of this file.
 *
 * Per-resolver cache statuses are collected into
 * $GLOBALS['__qs_resolver_cache_statuses'] (array, in spec order).
 * qs_resolve_route_data() sends the X-QS-Resolver-Cache header as a
 * comma-separated list of these per-call statuses.
 *
 * @param array $specs Array of `['endpointRef' => ..., 'inputs' => [...],
 *                      'context' => [...]]`. The per-spec `context` is
 *                      merged on top of the outer `$context` so callers
 *                      can per-spec-override cacheTTL etc.
 * @param array $context Default execution context applied to every spec
 *                       (session, cookieHeader, apiSecrets test-injection).
 * @return array Indexed array of result envelopes (same order as $specs).
 */
function serverFetchMulti(array $specs, array $context = []): array {
    $n = count($specs);
    $results  = array_fill(0, $n, null);
    $statuses = array_fill(0, $n, 'skip');
    $prepared = [];   // idx => prep array (for the genuine misses)

    // Preparation phase — registry lookup + auth + cache check per spec.
    foreach ($specs as $idx => $spec) {
        $endpointRef    = (string) ($spec['endpointRef'] ?? '');
        $specInputs     = $spec['inputs'] ?? [];
        $mergedContext  = array_merge($context, $spec['context'] ?? []);

        $buildEndpoint = $spec['buildEndpoint'] ?? null;
        if ($endpointRef === QS_INSTALLATION_HELP && qs_installation_help_file() === null
            && is_string($buildEndpoint) && $buildEndpoint !== ''
        ) {
            $endpointRef = $buildEndpoint;
            $mergedContext['remoteHelp'] = true;
        }

        $prep = $endpointRef === QS_INSTALLATION_HELP
            ? qs_prepare_installation_help($specInputs, $mergedContext)
            : _serverFetchPrepare($endpointRef, $specInputs, $mergedContext);

        if ($prep['state'] === 'error') {
            $results[$idx]  = $prep['result'];
            $statuses[$idx] = 'skip';   // no cache interaction happened
            continue;
        }
        if ($prep['state'] === 'hit') {
            $results[$idx]  = $prep['result'];
            $statuses[$idx] = $prep['cacheStatus'];
            continue;
        }
        // prepared — needs curl
        $statuses[$idx]  = $prep['cacheStatus'];
        $prepared[$idx]  = $prep;
    }

    // Multi-curl phase — fire all the prepared handles in parallel.
    if (!empty($prepared)) {
        $multi = curl_multi_init();
        foreach ($prepared as $idx => $prep) {
            curl_multi_add_handle($multi, $prep['handle']);
        }

        $stillRunning = null;
        do {
            $multiStatus = curl_multi_exec($multi, $stillRunning);
            if ($stillRunning > 0) {
                // Block until at least one handle has activity — keeps
                // CPU off the busy-loop while the network does its work.
                curl_multi_select($multi, 1.0);
            }
        } while ($stillRunning > 0 && $multiStatus === CURLM_OK);

        $curlResults = [];
        while (($info = curl_multi_info_read($multi)) !== false) {
            $curlResults[spl_object_id($info['handle'])] = $info['result'];
        }

        $collected = [];
        // Collection phase — read each response body + parse + cache write.
        foreach ($prepared as $idx => $prep) {
            $ch           = $prep['handle'];
            $transfer     = $prep['transfer'];
            $responseBody = $transfer === null ? curl_multi_getcontent($ch) : $transfer->body;
            $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrno    = $curlResults[spl_object_id($ch)] ?? curl_errno($ch);
            $curlError    = $curlErrno !== 0 ? curl_error($ch) : '';

            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);

            $unreadable = false;
            if ($transfer !== null && $transfer->refused) {
                $result = qs_server_fetch_size_error();
            } elseif ($curlErrno !== 0 || $responseBody === false || $responseBody === null || $httpCode === 0) {
                $result = [
                    'ok'     => false,
                    'status' => 0,
                    'data'   => null,
                    'down'   => true,
                    'error'  => "curl failed for @{$prep['endpointRef']}: {$curlError}",
                ];
            } else {
                $result = _serverFetchParseResponse($responseBody, $httpCode);
                $unreadable = $result['ok'] && json_last_error() !== JSON_ERROR_NONE;
                if ($httpCode === 429 || $httpCode >= 500) {
                    $result['down'] = true;
                } elseif ($unreadable && ($transfer !== null || is_array($prep['stale']['response']['data'] ?? null))) {
                    // A source that answered JSON and now answers something else (a maintenance page, an
                    // answer cut short) is down, whichever page asks. With no such copy, a page with no
                    // repeat takes the text, as it takes a source that only ever answers text.
                    $result = ['ok' => false, 'status' => 0, 'data' => null, 'down' => true,
                        'error' => 'Resolver answer is not valid JSON'];
                }
            }

            $bodyBytes = is_string($responseBody) ? strlen($responseBody) : 0;
            if ($transfer !== null) {
                $prep['budget']->finish($bodyBytes, $result['ok']);
                $transfer->body = '';
            }
            $collected[$idx] = [$result, $bodyBytes, $unreadable];
        }

        // All discarded transfers have released their bytes before any copy can claim them.
        foreach ($collected as $idx => [$result, $bodyBytes, $unreadable]) {
            $prep = $prepared[$idx];
            $copy = ($result['down'] ?? false)
                ? qs_server_fetch_last_copy('@' . $prep['endpointRef'], $prep['inputs'], $prep['stale'], $prep['budget']) : null;
            if ($copy !== null) {
                $results[$idx] = $copy;
                $statuses[$idx] = 'stale';
                continue;
            }
            if ($prep['cacheable'] && $result['ok']) {
                // An entry with no length is one a page with a repeat does not read: it asks the source itself.
                writeResolverCache('@' . $prep['endpointRef'], $prep['inputs'], $result, $prep['cacheTTL'],
                    $unreadable ? null : $bodyBytes);
            }
            $results[$idx] = $result;
        }

        curl_multi_close($multi);
    }

    // Per-resolver cache status array for observability. qs_resolve_route_data()
    // sends this as a comma-separated X-QS-Resolver-Cache header so
    // DevTools shows "hit,miss,disabled" for a 3-resolver route.
    $GLOBALS['__qs_resolver_cache_statuses'] = $statuses;

    return $results;
}
