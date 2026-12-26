<?php
/**
 * API registry — the READ half, and the only half a served page needs.
 *
 * `ApiEndpointManager` is 1,100 lines, and almost all of it is AUTHORING:
 * add / edit / delete an API, validate a method, compile the client bundle,
 * transform count bindings. A request that renders a page uses exactly three
 * things from it — look up an API, look up an endpoint, decide whether the
 * endpoint may be called from the server — and those three are what
 * `serverFetch` needs to turn `@api/endpoint` into an HTTP call.
 *
 * WHY THE SPLIT EXISTS. A production build carries the runtime that serves its
 * pages and nothing else; that is what precompilation buys. Shipping the whole
 * manager to make three lookups work would drag the authoring surface — and its
 * `utilsManagement.php` dependency — into every deployed site. Splitting the
 * read half out means both surfaces run the SAME lookup code, and only the
 * install carries the half that writes.
 *
 * `ApiEndpointManager` delegates to these functions rather than duplicating
 * them, so there is one definition of "what is this endpoint" in the tree.
 *
 * ⚠ NOTHING HERE WRITES, and nothing here creates a directory. The manager's
 * constructor does both (it mkdir's data/ and seeds an empty config), which is
 * fine for an authoring surface and wrong for a served page — a deployed build
 * may sit on a read-only filesystem, and a page render has no business creating
 * project files.
 */

if (!function_exists('qs_api_config_path')) {
    /**
     * Where this project's API registry lives.
     *
     * @param string|null $projectPath Defaults to PROJECT_PATH, then SECURE_FOLDER_PATH.
     */
    function qs_api_config_path(?string $projectPath = null): string
    {
        if ($projectPath === null) {
            $projectPath = defined('PROJECT_PATH') ? PROJECT_PATH : SECURE_FOLDER_PATH;
        }
        return $projectPath . '/data/api-endpoints.json';
    }
}

if (!function_exists('qs_api_load_config')) {
    /**
     * The registry, or an empty one. Never fails, never writes.
     *
     * @return array{version: string, updated: ?string, apis: array}
     */
    function qs_api_load_config(?string $projectPath = null): array
    {
        $empty = ['version' => '1.0', 'updated' => null, 'apis' => []];

        $path = qs_api_config_path($projectPath);
        if (!file_exists($path)) {
            return $empty;
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return $empty;
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return $empty;
        }
        if (!isset($data['apis']) || !is_array($data['apis'])) {
            $data['apis'] = [];
        }
        return $data;
    }
}

if (!function_exists('qs_api_get')) {
    /** One API's definition (name, baseUrl, auth, endpoints), or null. */
    function qs_api_get(string $apiId, ?string $projectPath = null): ?array
    {
        $config = qs_api_load_config($projectPath);
        return $config['apis'][$apiId] ?? null;
    }
}

if (!function_exists('qs_api_get_endpoint')) {
    /**
     * One endpoint, flattened with the API context a caller needs to issue the
     * request: `apiId`, `apiName`, `baseUrl`, `fullUrl`, `apiAuth`.
     *
     * @param string      $endpointId Endpoint id.
     * @param string|null $apiId      Restrict the search to one API.
     */
    function qs_api_get_endpoint(string $endpointId, ?string $apiId = null, ?string $projectPath = null): ?array
    {
        $config = qs_api_load_config($projectPath);

        foreach ($config['apis'] as $aid => $api) {
            // An id of digits alone is a number once PHP has it as a key: an id is always text.
            $aid = (string) $aid;
            if ($apiId !== null && $aid !== $apiId) {
                continue;
            }
            foreach (($api['endpoints'] ?? []) as $endpoint) {
                if (($endpoint['id'] ?? null) === $endpointId) {
                    return array_merge($endpoint, [
                        'apiId'   => $aid,
                        'apiName' => $api['name'] ?? $aid,
                        'baseUrl' => $api['baseUrl'] ?? '',
                        'fullUrl' => ($api['baseUrl'] ?? '') . ($endpoint['path'] ?? ''),
                        'apiAuth' => $api['auth'] ?? [],
                    ]);
                }
            }
        }
        return null;
    }
}

if (!function_exists('qs_api_endpoint_named')) {
    /**
     * The endpoint a reference names, as a resolver writes one: `@api/endpoint`, or the endpoint alone,
     * looked for in every API, the first that has it. Flattened as qs_api_get_endpoint() answers it.
     */
    function qs_api_endpoint_named(string $ref): ?array
    {
        $parts = explode('/', ltrim($ref, '@'), 2);
        return isset($parts[1]) ? qs_api_get_endpoint($parts[1], $parts[0]) : qs_api_get_endpoint($parts[0]);
    }
}

if (!function_exists('qs_api_derive_callable_from')) {
    /**
     * Where an endpoint may be called from, inferred from its auth type.
     *
     * `apiKey` is the one shape whose secret is meant to live server-side, so
     * it defaults to server-only; every other shape keeps its credential on the
     * client and defaults to both.
     */
    function qs_api_derive_callable_from(string $authType): string
    {
        return $authType === 'apiKey' ? 'server' : 'both';
    }
}

if (!function_exists('qs_api_effective_callable_from')) {
    /**
     * The endpoint's effective `callableFrom`: an explicit value wins,
     * otherwise it is derived from the endpoint's auth type, otherwise the
     * API's.
     */
    function qs_api_effective_callable_from(array $api, array $endpoint): string
    {
        $valid = ['client', 'server', 'both'];
        if (isset($endpoint['callableFrom']) && in_array($endpoint['callableFrom'], $valid, true)) {
            return $endpoint['callableFrom'];
        }
        $authType = $endpoint['auth']['type'] ?? $api['auth']['type'] ?? 'none';
        return qs_api_derive_callable_from((string) $authType);
    }
}

if (!function_exists('qs_http_header_name_is_token')) {
    /**
     * May a request carry a header by this name? RFC 7230's `token`: one or more
     * letters, digits and ! # $ % & ' * + - . ^ _ ` | ~. A name holding anything
     * else — a space, a colon, a CR or an LF — is a header-splitting payload, not a
     * name. ApiEndpointManager refuses such a name when an API is saved, and
     * serverFetch refuses to send one: an endpoint's own auth object and an
     * imported registry reach it without passing the save-time check.
     */
    function qs_http_header_name_is_token(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $name);
    }
}

if (!defined('QS_API_AUTH_TYPES')) {
    /** An auth object's `type`. */
    define('QS_API_AUTH_TYPES', ['none', 'bearer', 'apiKey', 'basic', 'cookie']);
    /**
     * Where each auth type takes its token from, and so the locations the API page offers it. A
     * type absent here takes no token source. Bearer and basic are read from the browser's storage;
     * an API key is sent by the server in a request header. Nothing reads any other pair.
     */
    define('QS_API_TOKEN_LOCATIONS', [
        'bearer' => ['localStorage', 'sessionStorage'],
        'basic'  => ['localStorage', 'sessionStorage'],
        'apiKey' => ['header'],
    ]);
    /** The words an endpoint's `auth` may be, beside an auth object (qs_api_effective_auth()). */
    define('QS_API_ENDPOINT_AUTH_WORDS', ['inherit', 'none', 'required']);
    /**
     * The headers an endpoint's `headers` map may not name, lower case. The first four frame the
     * request: a map that sets one changes where it goes or how it is read. The last two carry a
     * credential: a credential belongs in the API's auth and the secrets file, while the registry
     * travels in every export.
     */
    define('QS_API_RESERVED_HEADERS', ['host', 'content-length', 'transfer-encoding', 'connection', 'authorization', 'cookie']);
    /**
     * The methods an endpoint may have. A method is written at the head of the request as it is, so a call
     * is made with one of these and no other (qs_api_method()).
     */
    define('QS_API_METHODS', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
}

if (!function_exists('qs_api_method')) {
    /**
     * The method a call to an endpoint is made with, in capitals (GET when it names none), or null for one
     * that is not among QS_API_METHODS: checked where a request is built, because a registry also arrives by
     * import or by hand.
     *
     * @param mixed $method The endpoint's `method` as stored.
     */
    function qs_api_method($method): ?string
    {
        $method = $method === null ? 'GET' : (is_string($method) ? strtoupper($method) : '');
        return in_array($method, QS_API_METHODS, true) ? $method : null;
    }
}

if (!defined('QS_API_AUTH_KEYS')) {
    /**
     * The keys of an auth object, and of its `csrf`: every one a runtime reads. An auth object names WHERE a
     * credential is kept (a storage key, a cookie's name), never the credential: it is stored in a registry
     * that travels in every export, and it is written into the page's script (qs-api-config.js), which any
     * visitor reads. A key outside these lists is therefore neither stored nor published
     * (qs_api_auth_known()).
     */
    define('QS_API_AUTH_KEYS', ['type', 'tokenSource', 'csrf', 'refreshEndpoint', 'refreshTokenSource',
        'refreshTokenBodyField', 'responseTokenPath', 'responseRefreshTokenPath']);
    define('QS_API_AUTH_CSRF_KEYS', ['from', 'to']);
    /**
     * What a description says of HOW one signs in, beside the fields above: OpenAPI's security scheme (2 and 3), with its flows,
     * and the few names written in their place. Field => the kind of what stands there: a word of the list below, a header's
     * name, a sentence, an address, or flows. Nothing reads them, and they are dropped at save (qs_api_auth_known()); a workflow's
     * step may hold one, and the runner leaves it there when it is of its kind (js/core/workflow-runner.js). Any other field of an
     * auth object may be the key itself, and is hidden: a name joins this list, the kinds are not widened.
     */
    define('QS_API_AUTH_SAID', [
        'in'               => 'word', 'location'     => 'word', 'scheme'     => 'word', 'prefix'     => 'word',
        'bearerFormat'     => 'word', 'flow'         => 'word',
        'name'             => 'header', 'header'     => 'header', 'headerName' => 'header',
        'description'      => 'sentence', 'scopes'   => 'sentence',
        'authorizationUrl' => 'address', 'tokenUrl'  => 'address', 'refreshUrl' => 'address',
        'openIdConnectUrl' => 'address', 'deviceAuthorizationUrl' => 'address', 'oauth2MetadataUrl' => 'address',
        'flows'            => 'flows',
    ]);
    /** The words of those fields, of a `type` and of an `auth` that is one word, beside QS_API_AUTH_TYPES; read in any letter case. */
    define('QS_API_AUTH_SAID_WORDS', [
        // A scheme's type and its flows.
        'http', 'oauth', 'oauth2', 'openIdConnect', 'mutualTLS', 'api_key', 'implicit', 'password', 'clientCredentials',
        'authorizationCode', 'deviceAuthorization', 'accessCode', 'application',
        // Where it travels, how it is written.
        'header', 'query', 'cookie', 'body', 'path', 'digest', 'token', 'jwt', 'opaque', 'session',
        // Whether one is asked for.
        'public', 'private', 'optional', 'anonymous',
    ]);
}

if (!function_exists('qs_api_path_ok')) {
    /**
     * May an endpoint with this path be called? The path is written after its API's address, so it begins with a slash:
     * without one it goes on with the server's name, and a value of the visitor's in it would choose the server the call,
     * and what it carries, goes to. No path is the address itself. Saving one asks the same (ApiEndpointManager); a
     * registry that came by import or by hand is asked where the call is made, here and in the browser (qs.js).
     *
     * @param mixed $path the endpoint's `path` as stored
     */
    function qs_api_path_ok($path): bool
    {
        return $path === null || $path === '' || (is_string($path) && $path[0] === '/');
    }
}

if (!function_exists('qs_api_auth_known')) {
    /**
     * An auth object with the keys a runtime reads and no other (QS_API_AUTH_KEYS), its `csrf` likewise.
     * Asked where an auth object is stored (ApiEndpointManager, an API's and an endpoint's own) and again
     * where it is written into the page's script, because a registry also arrives by import or by hand.
     * A value that is no object is answered as it is: it means nothing, and no call goes out under it.
     *
     * @param mixed $auth
     * @return mixed
     */
    function qs_api_auth_known($auth)
    {
        if (!is_array($auth)) {
            return $auth;
        }
        $known = array_intersect_key($auth, array_flip(QS_API_AUTH_KEYS));
        if (isset($known['csrf']) && is_array($known['csrf'])) {
            $known['csrf'] = array_intersect_key($known['csrf'], array_flip(QS_API_AUTH_CSRF_KEYS));
        }
        return $known;
    }
}

if (!function_exists('qs_http_header_value_is_safe')) {
    /** May a header carry this value? A CR or an LF would end its line and start another, a NUL cuts it short. */
    function qs_http_header_value_is_safe(#[\SensitiveParameter] string $value): bool
    {
        return strpbrk($value, "\r\n\0") === false;
    }
}

if (!defined('QS_ENGINE_COOKIE_PREFIXES')) {
    /**
     * What the name of every cookie QuickSite sets starts with, lower case: `qs_` (the panel's language, the
     * OAuth state store's session, the session of the shipped example of the user interface) and `qsp_`, the
     * cookies named per project (qs_project_cookie_name(), and _cookieName() in qs.js). The rule is a prefix
     * and no list of names, because a build carries this file and not the code that sets each cookie, and
     * because the engine knows no name of a cookie the user interface sets.
     */
    define('QS_ENGINE_COOKIE_PREFIXES', ['qs_', 'qsp_']);
    /**
     * The two prefixes a browser itself guards, lower case: it takes a `__Host-` or a `__Secure-` cookie only
     * over HTTPS, and a `__Host-` one only from the host that set it. Outside a build such a cookie is the
     * installation's own, never a site's: there the user interface names its session's cookie that way.
     */
    define('QS_GUARDED_COOKIE_PREFIXES', ['__host-', '__secure-']);
}

if (!function_exists('qs_cookie_name_is_engine')) {
    /**
     * Is this cookie one a site's API call never carries? A name starting with one of QuickSite's prefixes,
     * on any surface; and, outside a build, a name starting with `__Host-` or `__Secure-`. In the installation
     * the panel, every project at `/p/<id>/` and the user interface share one host, so a cookie of that host
     * guarded by the browser is the installation's: whoever previews a site is someone signed in, and their
     * session's cookie must not leave with a call an author declared. An implementation of the user interface
     * names its cookies with one of those prefixes. In a build those two prefixes are the built site's own to
     * use, and its registry decides.
     *
     * A cookie's name is case-sensitive, and this compares without case on purpose: a cookie an author named
     * like one of these is one cookie that author does not get forwarded, and one of the installation's under
     * a spelling another reader folds would be the credential.
     */
    function qs_cookie_name_is_engine(string $name): bool
    {
        $name = strtolower($name);
        $prefixes = defined('QS_BUILD_VERSION') ? QS_ENGINE_COOKIE_PREFIXES : array_merge(QS_ENGINE_COOKIE_PREFIXES, QS_GUARDED_COOKIE_PREFIXES);
        foreach ($prefixes as $prefix) {
            if (strncmp($name, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('qs_cookie_name_is_reserved')) {
    /**
     * Is this a name an author may not give a cookie? A name QuickSite's own cookies take: one that starts
     * with `qs_` or `qsp_` (QS_ENGINE_COOKIE_PREFIXES), once a leading `__Host-` or `__Secure-` is set aside,
     * compared without case as qs_cookie_name_is_engine() compares, and for its reason.
     *
     * Asked where a cookie is NAMED, on every surface alike: the CSRF cookie of an API's auth
     * (ApiEndpointManager::validateAuth(), and `applyCsrf()` in qs.js, which reads a registry that arrived
     * by import or by hand), a cookie declared in the storage registry (validateStorageItem()). It is
     * narrower than qs_cookie_name_is_engine(), which decides what a server call may carry: there every
     * `__Host-` and `__Secure-` cookie of the installation's host stays home, while here those two prefixes
     * are an author's to use (`__Host-csrf` is their own server's cookie, a site's `__Secure-…` cookie
     * belongs in its registry). They are looked through, not reserved, because the installation's session
     * cookie is `__Host-qs_session` over HTTPS.
     */
    function qs_cookie_name_is_reserved(string $name): bool
    {
        $name = strtolower($name);
        foreach (QS_GUARDED_COOKIE_PREFIXES as $guard) {
            if (strncmp($name, $guard, strlen($guard)) === 0) {
                $name = substr($name, strlen($guard));
                break;
            }
        }
        foreach (QS_ENGINE_COOKIE_PREFIXES as $prefix) {
            if (strncmp($name, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('qs_api_jar_may_reach')) {
    /**
     * May a visitor's cookies go to this URL? Never over plain http from a page served over https, on any
     * surface: a browser would hold a `Secure` cookie back from that call, and a server cannot tell which ones are.
     *
     * Beyond that, a build's cookies are its own site's, and its API is usually a sibling of it (`www.` calling
     * `api.`), which nothing can tell from a stranger without a public suffix list, so there the registry decides.
     * Anywhere else they are the installation's and not the project's: the panel, every project at `/p/<id>/`
     * and whatever else lives on that host share them. So there they go only to the host of the page being
     * served. The port does not count, as it does not for a cookie.
     */
    function qs_api_jar_may_reach(string $apiHost, string $apiScheme): bool
    {
        if (strtolower($apiScheme) !== 'https') {
            require_once __DIR__ . '/oauthStateStore.php'; // _oauthIsHttps, the one scheme test
            if (_oauthIsHttps()) {
                return false;
            }
        }
        if (defined('QS_BUILD_VERSION')) {
            return true;
        }
        require_once __DIR__ . '/requestRuntime.php';
        $spelled = static fn(string $host): string => rtrim(strtolower(trim($host, '[]')), '.');
        $apiHost = $spelled($apiHost);
        return $apiHost !== '' && $apiHost === $spelled((string) preg_replace('/:\d+$/D', '', qs_request_host()));
    }
}

if (!function_exists('qs_api_forwarded_cookies')) {
    /**
     * The Cookie header a server call under `auth.type = cookie` sends, or null for none: the one place a
     * visitor's cookies leave the server. The engine's own never do, whatever a registry says, and
     * qs_api_jar_may_reach() decides whether the rest may go to this URL at all.
     *
     * The header is read as pairs: split at `;`, the spaces and tabs around a pair dropped, name and value
     * split at the first `=`. What cannot be read as one pair does not go out: no `=`, an empty name, a name
     * holding white space, a control character or a comma, and a line break or a NUL anywhere. A pair that
     * goes out goes as it came, a repeated name included: a browser sends one per path.
     *
     * @param mixed  $jar       The request's Cookie header.
     * @param string $apiHost   The host the call goes to.
     * @param string $apiScheme The scheme it goes over.
     */
    function qs_api_forwarded_cookies($jar, string $apiHost, string $apiScheme): ?string
    {
        if (!is_string($jar) || !qs_api_jar_may_reach($apiHost, $apiScheme)) {
            return null;
        }
        $kept = [];
        foreach (explode(';', $jar) as $piece) {
            $piece = trim($piece, " \t");
            $at = strpos($piece, '=');
            if (!$at || !qs_http_header_value_is_safe($piece)) {
                continue;
            }
            $name = substr($piece, 0, $at);
            if (preg_match('/[\x00-\x20\x7F,]/', $name) === 1 || qs_cookie_name_is_engine($name)) {
                continue;
            }
            // A server that receives two Cookie lines merges them with a comma, so what reads as one value
            // here can hold a second pair for a reader that also splits at commas.
            foreach (array_slice(explode(',', $piece), 1) as $part) {
                if (qs_cookie_name_is_engine(trim(explode('=', $part, 2)[0], " \t"))) {
                    continue 2;
                }
            }
            $kept[] = $piece;
        }
        return $kept === [] ? null : implode('; ', $kept);
    }
}

if (!function_exists('qs_api_effective_auth')) {
    /**
     * The one reading of an endpoint's `auth`: what a call to it carries, whichever runtime makes the
     * call. Absent (or an empty value, the storage convention's absent), `inherit` and `required`
     * carry the API's auth; `none` carries nothing; an auth object carries itself.
     *
     * @param mixed $apiAuth      The API's auth as stored: an object, or by import or by hand anything
     *                            else, which means nothing either.
     * @param mixed $endpointAuth The endpoint's `auth` as stored.
     * @return array|null The auth to apply; null for anything else, which no call goes out under.
     */
    function qs_api_effective_auth($apiAuth, $endpointAuth): ?array
    {
        if ($endpointAuth === null || $endpointAuth === '' || $endpointAuth === []
            || $endpointAuth === 'inherit' || $endpointAuth === 'required') {
            return is_array($apiAuth) ? $apiAuth : null;
        }
        if ($endpointAuth === 'none') {
            return ['type' => 'none'];
        }
        if (is_array($endpointAuth) && in_array($endpointAuth['type'] ?? null, QS_API_AUTH_TYPES, true)) {
            return $endpointAuth;
        }
        return null;
    }
}

if (!function_exists('qs_api_takes_key')) {
    /**
     * Does a call to this API carry an API key? When its own authentication is `apiKey`, or one of its
     * endpoints' is (qs_api_effective_auth()): what the project may save a key for (`setApiKey`), and what
     * the APIs page shows the two keys of.
     */
    function qs_api_takes_key(array $api): bool
    {
        $own = $api['auth'] ?? null;
        if (is_array($own) && ($own['type'] ?? null) === 'apiKey') {
            return true;
        }
        foreach (is_array($api['endpoints'] ?? null) ? $api['endpoints'] : [] as $endpoint) {
            if (is_array($endpoint) && (qs_api_effective_auth($own, $endpoint['auth'] ?? null)['type'] ?? null) === 'apiKey') {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('qs_api_header_map_problem')) {
    /**
     * What is wrong with an endpoint's `headers` map, or null. Checked where a registry is saved and
     * again where a request is built, because a registry also arrives by import or by hand. The words
     * never repeat a value, and repeat a name only once it is known to be a token.
     *
     * @param mixed $headers The map as stored.
     * @param array $auth    The auth the call goes out under (qs_api_effective_auth()): a map may not
     *                       set the header that carries its API key either.
     */
    function qs_api_header_map_problem($headers, array $auth): ?string
    {
        if ($headers === null || $headers === []) {
            return null;
        }
        if (!is_array($headers) || array_is_list($headers)) {
            return "An endpoint's headers are a map of header name to text value.";
        }
        $source = $auth['tokenSource'] ?? null;
        $keyHeader = ($auth['type'] ?? null) === 'apiKey' && is_string($source) && strpos($source, 'header:') === 0
            ? strtolower(substr($source, 7))
            : null;
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            if (!qs_http_header_name_is_token($name)) {
                return "An endpoint's header name is letters, digits and ! # $ % & ' * + - . ^ _ ` | ~ (RFC 7230).";
            }
            if (!is_string($value)) {
                return "The value of the header '$name' must be text.";
            }
            if (!qs_http_header_value_is_safe($value)) {
                return "The value of the header '$name' holds a line break or a NUL.";
            }
            if (in_array(strtolower($name), QS_API_RESERVED_HEADERS, true)) {
                return "An endpoint may not set the header '$name': the request sets it, or it carries a credential, which belongs in the API's auth.";
            }
            if (strtolower($name) === $keyHeader) {
                return "An endpoint may not set the header '$name': it carries this API's key.";
            }
            if ($keyHeader !== null && strtolower($name) === 'range') {
                return "An endpoint called with a key may not set the header '$name': a part of an answer can hold a part of the key.";
            }
        }
        return null;
    }
}

if (!function_exists('qs_api_count_sentence_keys')) {
    /**
     * Every key a count binding in sentence format names (`renderMode` count, `format`
     * sentence: its `zeroKey`, `oneKey` and `manyKey`), in a registry: THE ONE READER of
     * them. Each entry is one key at one place, in the registry's order (each API, each
     * endpoint, each binding, zero then one then many); a key left empty or not a text
     * names nothing. The page's sentences (qs_api_count_strings()), editApi's warnings
     * (ApiEndpointManager::countKeyWarnings()) and the keys a site uses
     * (qs_site_translation_keys()) read it.
     *
     * @param array $config a registry, as qs_api_load_config() answers it
     * @return list<array{key: string, api: string, endpoint: string, slot: string}>
     */
    function qs_api_count_sentence_keys(array $config): array
    {
        $out = [];
        foreach ((is_array($config['apis'] ?? null) ? $config['apis'] : []) as $apiId => $api) {
            foreach ((is_array($api) && is_array($api['endpoints'] ?? null) ? $api['endpoints'] : []) as $endpoint) {
                if (!is_array($endpoint)) {
                    continue;
                }
                foreach ((is_array($endpoint['responseBindings'] ?? null) ? $endpoint['responseBindings'] : []) as $binding) {
                    if (!is_array($binding)
                        || ($binding['renderMode'] ?? null) !== 'count'
                        || ($binding['format'] ?? null) !== 'sentence') {
                        continue;
                    }
                    foreach (['zeroKey' => 'zero', 'oneKey' => 'one', 'manyKey' => 'many'] as $field => $slot) {
                        $key = $binding[$field] ?? null;
                        if (is_string($key) && $key !== '') {
                            $out[] = ['key' => $key, 'api' => (string) $apiId,
                                'endpoint' => (string) ($endpoint['id'] ?? '?'), 'slot' => $slot];
                        }
                    }
                }
            }
        }
        return $out;
    }
}

if (!function_exists('qs_api_count_strings')) {
    /**
     * The count-sentence strings this project's bindings need, in THIS
     * request's language.
     *
     * A count binding in sentence format stores three translation KEYS
     * (`zeroKey` / `oneKey` / `manyKey`). The keys are language-independent and
     * belong in the compiled client config; the SENTENCES are not, and cannot
     * live there — `scripts/qs-api-config.js` is one file per project, so
     * whichever language last wrote it would be served to every visitor. A
     * bilingual site froze in one language, on the live surface and in a build
     * alike.
     *
     * So the page carries them. PHP already knows the language at render time,
     * resolves each key for it, and hands the result to `qs.js` as
     * `window.QS_COUNT_STRINGS` — the same shape as the seven other
     * `window.QS_*` blocks the runtime handoff emits. Nothing about the
     * mechanism is new; the strings simply moved from the static file to the
     * page, which is where per-language values already live.
     *
     * PROJECT-WIDE, not per-page. Which endpoints a page may call is not
     * statically known (an interaction chain, a state store and a resolver can
     * each reach one), and the table is three short strings per sentence
     * binding. Emitting the project's whole set costs bytes measured in
     * hundreds and removes the question.
     *
     * A key that does not resolve is still returned, carrying Translator's
     * `{translation missing: …}` marker — the author needs to see which key is
     * missing, and the alternative (omitting it) is indistinguishable at the
     * runtime from a stale artifact.
     *
     * @return array<string,string> key => sentence; empty when the project has
     *                              no count-sentence binding.
     */
    function qs_api_count_strings(?string $projectPath = null): array
    {
        $keys = [];
        foreach (qs_api_count_sentence_keys(qs_api_load_config($projectPath)) as $place) {
            $keys[$place['key']] = true;
        }
        if (empty($keys)) {
            return [];
        }

        // Lazily: a project with no sentence binding never loads the translator.
        require_once __DIR__ . '/../classes/Translator.php';
        // qs.js writes a sentence as text: a translation's markers are removed and its words kept.
        require_once __DIR__ . '/textMarkers.php';

        $out = [];
        foreach (array_keys($keys) as $key) {
            $out[$key] = qs_text_word_plain(Translator::translate((string) $key), (string) $key);
        }
        return $out;
    }
}

if (!function_exists('qs_api_substitute_path')) {
    /**
     * Put values into an endpoint path's `:placeholders`, and decide what an
     * OMITTED one leaves behind.
     *
     * ⚠ AN OMITTED OPTIONAL PARAMETER MUST PRODUCE A VALID REQUEST. All three
     * substitution sites used to leave `:name` in the URL when no value was
     * supplied — deliberately, so a missing value would "surface the omission".
     * That is defensible for a REQUIRED parameter and wrong for an optional
     * one: declaring a parameter optional and then omitting it sent the API the
     * literal string `:nameContains` as the filter value. Silently, and with a
     * 200 back, because most APIs treat an unknown filter value as a filter.
     *
     * The rule for an omitted optional placeholder:
     *
     *   - it occupies a whole path segment        → the segment is removed;
     *   - the segment BEFORE it is a literal that
     *     equals the parameter's name             → that segment goes too;
     *   - it is only part of a segment
     *     (`/file-:id.json`)                      → left literal, because
     *                                               removing part of a segment
     *                                               has no defensible meaning.
     *
     * The second rule is the key/value path-pair convention QuickSite's own
     * `TrimParameters` reads — `/endpoint.php/key1/value1/key2/value2`. Dropping
     * only the value there leaves a dangling `/nameContains/`, which most APIs
     * read as "this filter, empty" rather than "no filter". Dropping the pair is
     * what the author meant. It fires only when the label and the parameter name
     * MATCH, so `/users/:id/posts` loses `:id` and keeps `users` — narrow and
     * predictable beats clever.
     *
     * ⚠ REQUIRED-and-missing is NOT decided here. The three callers legitimately
     * differ — the test panel shows the literal so the omission is visible in the
     * response, `QS.fetch` rejects before issuing the request, and the server-side
     * resolver lets the upstream 404 speak. So the literal is left in place and
     * the name is REPORTED; the caller chooses.
     *
     * ⚠ `secure/src/runtime/qs.js` implements this same rule for the browser and
     * the two must not drift. It cannot call this — it is the other language.
     *
     * @param string $path       The endpoint's path, e.g. `/listFile.php/nameContains/:nameContains`.
     * @param array  $values     name => value. Empty string and null count as "not supplied".
     * @param array  $parameters The endpoint's declared `parameters` list. A
     *                           placeholder no entry declares is treated as
     *                           OPTIONAL, matching QS.fetch.
     * @return array{path: string, consumed: string[], missingRequired: string[]}
     */
    function qs_api_substitute_path(string $path, array $values, array $parameters = []): array
    {
        $required = [];
        foreach ($parameters as $def) {
            if (is_array($def) && isset($def['name']) && !empty($def['required'])) {
                $required[(string) $def['name']] = true;
            }
        }

        $supplied = static function ($name) use ($values) {
            return array_key_exists($name, $values)
                && $values[$name] !== null
                && $values[$name] !== '';
        };

        $consumed = [];
        $missingRequired = [];
        $segments = explode('/', $path);
        $out = [];

        foreach ($segments as $segment) {
            // A whole segment that is exactly one placeholder — the only shape
            // that can be dropped.
            if (preg_match('/^:([a-zA-Z_][a-zA-Z0-9_]*)$/', $segment, $m)) {
                $name = $m[1];
                if ($supplied($name)) {
                    $out[] = rawurlencode((string) $values[$name]);
                    $consumed[] = $name;
                } elseif (isset($required[$name])) {
                    $missingRequired[] = $name;
                    $out[] = $segment;               // left literal; caller decides
                } else {
                    // Optional and omitted: drop it, and the label before it
                    // when the two share a name (the key/value pair convention).
                    if (!empty($out) && end($out) === $name) {
                        array_pop($out);
                    }
                }
                continue;
            }

            // A placeholder embedded in a larger segment: substitute what we
            // have and leave the rest alone.
            $out[] = preg_replace_callback(
                '/:([a-zA-Z_][a-zA-Z0-9_]*)/',
                function ($m) use ($supplied, $values, $required, &$consumed, &$missingRequired) {
                    $name = $m[1];
                    if ($supplied($name)) {
                        $consumed[] = $name;
                        return rawurlencode((string) $values[$name]);
                    }
                    if (isset($required[$name])) {
                        $missingRequired[] = $name;
                    }
                    return $m[0];
                },
                $segment
            );
        }

        $result = implode('/', $out);
        // Dropping a trailing segment can leave `/listFile.php/` — tidy it, but
        // never reduce the path to nothing: a path of `/:only` with the value
        // omitted is still a request to the root, not a request with no path.
        if (strlen($result) > 1) {
            $result = rtrim($result, '/');
        }
        if ($result === '') {
            $result = '/';
        }

        return [
            'path'            => $result,
            'consumed'        => array_values(array_unique($consumed)),
            'missingRequired' => array_values(array_unique($missingRequired)),
        ];
    }
}

if (!function_exists('qs_api_client_origins')) {
    /**
     * The origins a page may legitimately call, for the surface-B CSP.
     *
     * `connect-src 'self'` blocked EVERY browser-side call to a registered
     * external API on `/p/<projectId>/` — which is the whole client-side half
     * of the API registry, unusable in exactly the place an author develops.
     * A built site sends no CSP at all, so the same page worked once deployed:
     * blocked in development, open in production, which is the worst way round.
     *
     * The registry already names every origin an author registered, so the
     * policy is derived rather than configured. Registering an API IS the act
     * of saying the site talks to it.
     *
     * Filtered the same way the compiled client config is: an API whose every
     * endpoint is server-only never reaches the browser, so its origin has no
     * business in `connect-src`. Both go through
     * qs_api_effective_callable_from(), so the allowlist and the config cannot
     * disagree about what the browser can reach.
     *
     * Only the ORIGIN is emitted (scheme://host[:port]) — a CSP source is not a
     * path matcher, and a baseUrl that does not parse to an http(s) origin is
     * skipped rather than guessed at, so a malformed value can never inject a
     * token into the header.
     *
     * @return string[] Distinct origins, no duplicates, possibly empty.
     */
    function qs_api_client_origins(?string $projectPath = null): array
    {
        $origins = [];
        foreach (qs_api_load_config($projectPath)['apis'] as $api) {
            if (!is_array($api)) {
                continue;
            }
            $reachable = false;
            foreach (($api['endpoints'] ?? []) as $endpoint) {
                if (is_array($endpoint)
                    && qs_api_effective_callable_from($api, $endpoint) !== 'server') {
                    $reachable = true;
                    break;
                }
            }
            if (!$reachable) {
                continue;
            }

            $parts = parse_url((string) ($api['baseUrl'] ?? ''));
            if (!is_array($parts)
                || !isset($parts['scheme'], $parts['host'])
                || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
                continue;
            }
            // Host and port only, and only from parse_url's own output — never
            // a substring of the author's string.
            if (!preg_match('/^[A-Za-z0-9._-]+$/D', $parts['host'])) {
                continue;
            }
            $origin = strtolower($parts['scheme']) . '://' . $parts['host'];
            if (isset($parts['port']) && is_int($parts['port'])) {
                $origin .= ':' . $parts['port'];
            }
            $origins[$origin] = true;
        }
        return array_keys($origins);
    }
}
