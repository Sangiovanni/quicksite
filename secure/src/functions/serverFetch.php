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
 *   - `apiKey` → the project's own key for the API, and only when the
 *                finished address of the call is on the server the key was
 *                saved for: qs_api_key_for() (apiKeys.php) answers it, or
 *                why nothing is sent. The tokenSource names the header it
 *                is sent in (`header:<name>`); any other source is refused,
 *                with nothing sent. An answer that repeats the key is
 *                masked before anything reads it.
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
 *       'misconfigured' => true, // present only when nothing was sent because
 *                              // of a setting of the site (_serverFetchRefused())
 *       'down'     => true,    // present only when the source did not answer
 *   ]
 *
 *
 * The order of a call:
 *
 *   1. What needs nobody: the registry, the shape of the address and a host
 *      written as an address (OutboundUrlPolicy::read()), the authentication
 *      and its key, the headers.
 *   2. An answer kept from a public address and still good is shown, and the
 *      name service is not asked: it was judged when that answer came.
 *   3. The host's name is looked up and judged (OutboundUrlPolicy::check()).
 *      An internal address is refused, whatever is kept of it.
 *   4. The source is asked, or, when it cannot be, its last good copy shown.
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
 */

// The API registry READ half only — this file runs on every served page,
// including a built one, and must not drag the authoring class (and its
// utilsManagement dependency) along with it.
require_once __DIR__ . '/apiRegistry.php';
require_once __DIR__ . '/apiKeys.php';
require_once __DIR__ . '/resolverCache.php';
require_once __DIR__ . '/resolverRegistry.php';
require_once __DIR__ . '/installationHelpSource.php';
require_once __DIR__ . '/../classes/OutboundUrlPolicy.php';

/**
 * A call that cannot be made because of a setting of the site: nothing was
 * sent. `misconfigured` is what tells it from a source that failed, for
 * whoever reads the answer (DataResolver, qs_resolve_route_data()); $why is
 * for the person who can mend it, never for a visitor.
 */
function _serverFetchRefused(string $why): array {
    return ['state' => 'error', 'result' => [
        'ok' => false,
        'status' => 0,
        'data' => null,
        'misconfigured' => true,
        'error' => $why,
    ]];
}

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
 *                            'cache' => <qs_server_fetch_cache()'s answer>,
 *                            'internal' => <bool: the address is inside the server's network>,
 *                            'apiKey' => <the API key it sends, or null>]
 */
function _serverFetchPrepare(string $endpointRef, array $inputs, array $context): array {
    // Strip leading '@' if present (registry-mode convention from QS.fetch).
    $endpointRef = ltrim($endpointRef, '@');

    // Resolve the endpoint via the project's registry: 'apiId/endpointId', or a bare 'endpointId'.
    $endpoint = qs_api_endpoint_named($endpointRef);
    if ($endpoint === null) {
        return _serverFetchRefused("Endpoint not found in registry: @{$endpointRef}");
    }

    // callableFrom enforcement. Need the merged API config for
    // effectiveCallableFrom; getEndpoint gives us apiAuth + apiId but not
    // the full $api array, so re-fetch via getApi.
    $api = qs_api_get($endpoint['apiId']);
    if ($api === null) {
        return _serverFetchRefused("API not found for resolved endpoint: {$endpoint['apiId']}");
    }
    $callableFrom = qs_api_effective_callable_from($api, $endpoint);
    if ($callableFrom === 'client') {
        return _serverFetchRefused("Endpoint @{$endpointRef} is marked callableFrom='client' and cannot be invoked server-side. Either change its callableFrom to 'server' / 'both' in /admin/apis, or call it from the browser via QS.fetch.");
    }

    if (!empty($context['remoteHelp']) && !qs_is_remote_help_endpoint($api, $endpoint)) {
        return _serverFetchRefused('Remote help requires an anonymous server-callable HTTPS GET endpoint');
    }

    // Identify which inputs map to path :placeholders so they don't
    // also end up in the body / query string.
    $rawPath = $endpoint['path'] ?? '';
    if (!qs_api_path_ok($rawPath)) {
        return _serverFetchRefused("Endpoint @{$endpointRef} not called: its path must begin with a slash.");
    }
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
    $method = qs_api_method($endpoint['method'] ?? null);
    if ($method === null) {
        return _serverFetchRefused("Endpoint @{$endpointRef} not called: its method is none of " . implode(', ', QS_API_METHODS) . '.');
    }
    $isBodyless = $method === 'GET';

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

    // SSRF guard, first half: baseUrl comes from the project's API
    // registry (author-controlled), so the final URL is judged before
    // anything else is done with it — a scheme that is not http(s), a
    // malformed address, a host written as a loopback / private / metadata
    // address. The second half, a host's name, is below.
    $address = OutboundUrlPolicy::read($url);
    if (!$address['ok']) {
        return _serverFetchRefused("Endpoint @{$endpointRef} blocked by SSRF policy: {$address['error']}");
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
        return _serverFetchRefused("Invalid auth on endpoint @{$endpointRef}: it is inherit, none, required or an auth object.");
    }
    $authType = $auth['type'] ?? 'none';
    $apiKey = null;

    // What is the visitor's own, their session's token or their cookies, goes to the API's own server alone, as a key
    // does (qs_api_key_for()): asked of the finished address, whatever the registry wrote it from.
    if (in_array($authType, ['bearer', 'basic', 'cookie'], true)) {
        $own = qs_api_own_origin($endpoint);
        if ($own === null || qs_url_origin($url) !== $own) {
            return _serverFetchRefused("Endpoint @{$endpointRef} not called: its finished address is not plainly on the server of its API, and the visitor's credentials go nowhere else. The API's address is a server's (https://api.example.com/v1): with no name and password in it, and no dot after the server's name.");
        }
    }

    if ($authType === 'apiKey') {
        // The key goes in a request header and nowhere else: refused rather than
        // sent bare, whatever a registry written by hand names.
        $tokenSource = $auth['tokenSource'] ?? null;
        $headerName = is_string($tokenSource) && strpos($tokenSource, 'header:') === 0 ? substr($tokenSource, 7) : null;
        if ($headerName === null) {
            return _serverFetchRefused("The tokenSource of API '{$endpoint['apiId']}' must be header:<name>: an API key is sent in a request header.");
        }
        // The name is sent verbatim, so it must be an RFC 7230 token. Saving an
        // API refuses any other name, but an imported registry reaches this point
        // without that check.
        if (!qs_http_header_name_is_token($headerName)) {
            return _serverFetchRefused("Invalid header name in the tokenSource of API '{$endpoint['apiId']}'.");
        }
        // The project's key, asked with the finished address: it is answered only
        // for the server it was saved for.
        $found = qs_api_key_for((string) $endpoint['apiId'], $url);
        if ($found['key'] === null) {
            return _serverFetchRefused("Endpoint @{$endpointRef} not called: {$found['error']}");
        }
        $apiKey = $found['key'];
        $headers[] = $headerName . ': ' . $apiKey;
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
            $address['host'],
            $address['scheme']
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
        return _serverFetchRefused("Endpoint @{$endpointRef} not called: {$headerProblem}");
    }
    foreach ($endpoint['headers'] ?? [] as $key => $value) {
        $headers[] = $key . ': ' . $value;
    }

    // TODO: telemetry hook.
    // The right place for a per-call observe(start, endpoint, callableFrom)
    // before curl_exec + observe(end, status, durationMs, cacheHit) after.

    // What an earlier call kept of this one's answer: the endpoint by its whole
    // name, and all the request is made of, so that a registry changed by any way
    // does not show the answer of the server it named before.
    $cache = qs_server_fetch_cache('@' . $endpoint['apiId'] . '/' . $endpoint['id'], $inputs, [
        'address' => $endpoint['baseUrl'] ?? '', 'path' => $rawPath, 'method' => $method,
        'parameters' => $endpoint['parameters'] ?? [], 'headers' => $endpoint['headers'] ?? [],
        'auth' => [$authType, $auth['tokenSource'] ?? null],
    ], $context, $authType);
    $budget = $cache['budget'];

    // An answer that came from a public address, and is still good, is shown
    // without asking the name service: nothing is sent, and it came from no
    // internal address.
    $public = ($cache['entry']['internal'] ?? null) === false;
    $kept = $public ? qs_server_fetch_kept($cache) : null;
    if ($kept !== null) {
        return $kept;
    }

    // SSRF guard, second half: the host's name is looked up and judged, and the
    // address found is pinned below, so DNS can't rebind. An internal address is
    // refused, cached or not. A host that does not resolve is not refused: it
    // gives no answer, like a server that is down, and its last good copy is
    // looked for.
    $ssrf = OutboundUrlPolicy::check($url);
    $unresolved = $ssrf['unresolved'] ?? false;
    if (!$ssrf['ok'] && !$unresolved) {
        return _serverFetchRefused("Endpoint @{$endpointRef} blocked by SSRF policy: {$ssrf['error']}");
    }
    if (!$public) {
        // An answer that came from inside the server's network, or from nobody
        // knows where: shown on a development installation alone.
        if (!qs_is_development()) {
            $cache['entry'] = null;
        }
        $kept = qs_server_fetch_kept($cache);
        if ($kept !== null) {
            return $kept;
        }
    }

    if ($unresolved) {
        $copy = qs_server_fetch_last_copy($cache);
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
        'endpointRef' => $endpointRef,   // stripped of leading '@'
        'cache'       => $cache,
        'internal'    => $ssrf['internal'],
        'apiKey'      => $apiKey,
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

/**
 * What is kept of an earlier answer to this call, and whether this one may be kept: its place in the
 * cache (`slot`, null when nothing is kept: no cacheTTL, an authentication of one person, no project),
 * and the entry found there, whatever its age.
 *
 * @param array $asked what the request is made of (qs_resolver_cache_slot())
 * @return array{slot: ?array, entry: ?array, cacheTTL: int, cacheStatus: string, budget: ?QsRepeatAnswerBudget}
 */
function qs_server_fetch_cache(string $endpoint, array $inputs, array $asked, array $context, string $authType): array {
    $cacheTTL = (int) ($context['cacheTTL'] ?? 0);
    $budget = $context['answerBudget'] ?? null;
    $slot = $cacheTTL > 0 && isResolverAuthCacheable($authType) ? qs_resolver_cache_slot($endpoint, $inputs, $asked) : null;
    return [
        'slot'        => $slot,
        'entry'       => $slot === null ? null : qs_read_resolver_cache_entry($slot, $budget),
        'cacheTTL'    => $cacheTTL,
        'cacheStatus' => $cacheTTL <= 0 ? 'skip' : ($slot === null ? 'disabled' : 'miss'),
        'budget'      => $budget,
    ];
}

/** The answer kept (qs_server_fetch_cache()) while it is good: fresh, or of a source that is down and whose next call was put off. Else null. */
function qs_server_fetch_kept(array $cache): ?array {
    $entry = $cache['entry'];
    $fresh = $entry !== null && $entry['expires_at'] >= time();
    if ($entry === null || (!$fresh && ($entry['retry_at'] ?? 0) <= time())) {
        return null;
    }
    return qs_resolver_cache_take($entry, $cache['budget'])
        ? ['state' => 'hit', 'result' => $entry['response'], 'cacheStatus' => $fresh ? 'hit' : 'stale']
        : ['state' => 'error', 'result' => qs_server_fetch_size_error()];
}

/** The last good copy of a source that is down, its next call put off. Null with none, or with none the page has room for. */
function qs_server_fetch_last_copy(array $cache): ?array {
    ['entry' => $stale, 'budget' => $budget] = $cache;
    if ($stale === null || ($budget !== null && !$budget->fits($stale['body_bytes'], $stale['body_bytes']))) {
        return null;
    }
    qs_resolver_cache_defer($cache['slot'], $stale, $budget);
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
 *                       (session, cookieHeader).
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
        $statuses[$idx]  = $prep['cache']['cacheStatus'];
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
                if ($prep['apiKey'] !== null) {
                    // A server that repeats the headers it received would show the key on the page.
                    $result['data'] = qs_api_key_masked($result['data'], $prep['apiKey']);
                }
                if ($httpCode === 429 || $httpCode >= 500) {
                    $result['down'] = true;
                } elseif ($unreadable && ($transfer !== null || is_array($prep['cache']['entry']['response']['data'] ?? null))) {
                    // A source that answered JSON and now answers something else (a maintenance page, an
                    // answer cut short) is down, whichever page asks. With no such copy, a page with no
                    // repeat takes the text, as it takes a source that only ever answers text.
                    $result = ['ok' => false, 'status' => 0, 'data' => null, 'down' => true,
                        'error' => 'Resolver answer is not valid JSON'];
                }
            }

            $bodyBytes = is_string($responseBody) ? strlen($responseBody) : 0;
            if ($transfer !== null) {
                $prep['cache']['budget']->finish($bodyBytes, $result['ok']);
                $transfer->body = '';
            }
            $collected[$idx] = [$result, $bodyBytes, $unreadable];
        }

        // All discarded transfers have released their bytes before any copy can claim them.
        foreach ($collected as $idx => [$result, $bodyBytes, $unreadable]) {
            $prep = $prepared[$idx];
            $cache = $prep['cache'];
            $copy = ($result['down'] ?? false) ? qs_server_fetch_last_copy($cache) : null;
            if ($copy !== null) {
                $results[$idx] = $copy;
                $statuses[$idx] = 'stale';
                continue;
            }
            if ($cache['slot'] !== null && $result['ok']) {
                // An entry with no length is one a page with a repeat does not read: it asks the source itself.
                writeResolverCache($cache['slot'], $result, $cache['cacheTTL'], $unreadable ? null : $bodyBytes, $prep['internal']);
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
