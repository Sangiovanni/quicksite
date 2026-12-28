<?php
/**
 * resolverHelpers.php — Sidecar storage + validation for per-route
 * data resolvers.
 *
 * Storage shape:
 *   secure/projects/<project>/data/route-resolvers.json
 *
 *   {
 *       "<routePath>": {                      // routes.php-style path
 *           "endpoint": "@apiId/endpointId",  // required
 *           "inputs":   {"<name>": "<source spec>"},  // optional
 *           "expose":   {"<varName>": "<dot.path>"},  // optional
 *           "delivery": "server",             // optional, defaults to browser
 *           "cacheTTL": 300,                  // optional, seconds
 *           "onMiss":   "render-empty"        // optional
 *       }
 *   }
 *
 * Why sidecar (vs co-locating in routes.php):
 *   routes.php today is a nested array of route-segment KEYS — leaves
 *   are empty arrays. Adding per-route metadata would either require
 *   reserving special keys (e.g. '__meta') which breaks the tree-walk
 *   in routeExists and the matcher, OR migrating the whole shape to a
 *   richer record form. The sidecar keeps routes.php untouched and
 *   keeps the resolver concern isolated. Migration to inline records
 *   stays available as a refactor.
 *
 * Source-spec convention for inputs:
 *   "param:<name>"   → URL path param from QS.routeParams
 *   "query:<name>"   → URL query string param
 *   "session:<name>" → accepted; always reads as nothing, as a resolver
 *                      is given no session
 *   "<literal>"      → bare literal value (no recognised prefix)
 *
 * Dot-path convention for expose:
 *   "data.product.name" walks $response['data']['product']['name'].
 *   Empty string ('') exposes the whole response as the variable.
 *   Missing path resolves to null at render time (the renderer's
 *   variable substitution treats null/missing identically).
 */

require_once __DIR__ . '/../classes/ApiEndpointManager.php';
// The sidecar READ half, shared with a production build (which carries that
// file and not this one). Every reader below delegates to it.
require_once __DIR__ . '/resolverRegistry.php';

function getResolverSidecarPath(?string $projectPath = null): string {
    return qs_resolver_sidecar_path($projectPath);
}

/**
 * Load all resolvers for the active project. Empty array when the
 * sidecar file doesn't exist or is unreadable (route-resolvers are
 * fully optional — most routes don't have one).
 *
 * $projectPath (optional) targets another project's sidecar — used by the
 * admin preview page, whose EDITED project can differ from the served one
 * that the global PROJECT_PATH constant is bound to. Default = active project.
 */
function loadResolversSidecar(?string $projectPath = null): array {
    return qs_resolvers_load_sidecar($projectPath);
}

function saveResolversSidecar(array $resolvers): bool {
    $path = getResolverSidecarPath();
    // The size check (qs_small_write_guard): false when refused, and the command
    // answers qs_small_write_refused().
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
    require_once __DIR__ . '/quota.php';
    if (!qs_small_write_guard($path, empty($resolvers) ? 3 : qs_json_size($resolvers, $flags))) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0755, true)) {
            return false;
        }
    }
    // PHP can't distinguish empty-list `[]` from empty-object `{}` at
    // the encoding layer (json_encode of either emits `[]`). The
    // sidecar is semantically a route-keyed object — write `{}` when
    // empty so the on-disk file looks right to humans reading it.
    // (JSON_FORCE_OBJECT is NOT a fix — it'd also clobber the inner
    // array-shape resolver lists, turning [config0, config1] into
    // {"0": config0, "1": config1}.)
    if (empty($resolvers)) {
        // Literal — no encode involved, so qs_json_write has nothing to guard.
        return qs_write_file_whole($path, "{}\n");
    }
    return qs_json_write($path, $resolvers, $flags);
}

/**
 * Sidecar storage supports BOTH shapes per
 * route (backward-compat with single-resolver entries):
 *
 *   - SCALAR (associative array, has 'endpoint' key directly):
 *       {"products/:slug": {"endpoint": "...", "inputs": {...}, ...}}
 *     Single-resolver route. Written when a route has exactly ONE
 *     resolver. Backward-compat — existing single-resolver sidecars
 *     keep their on-disk shape.
 *
 *   - ARRAY (sequential numeric-indexed array of associative configs):
 *       {"book/:id": [{"endpoint": "...", ...}, {"endpoint": "...", ...}]}
 *     Multi-resolver route. Written when a route has >1 resolver.
 *     Fires in parallel via curl_multi_*; exposed vars go into a flat
 *     namespace AND namespaced-by-index ($r0, $r1, ...) — collision
 *     in the flat namespace is rejected at save time.
 *
 * Detection: a SCALAR entry has 'endpoint' as a top-level key (the
 * required resolver field). An ARRAY entry is a sequential 0-indexed
 * array of objects. `_normalizeResolverEntry` consolidates both into
 * an internal array-of-configs representation that downstream code
 * (DataResolver, validators) works on uniformly.
 */

/**
 * True when $arr is a NON-EMPTY sequential 0-indexed list.
 *
 * NOT array_is_list(): array_is_list([]) is TRUE and this deliberately answers
 * FALSE, because an empty sidecar entry means "no resolver", not "an empty list
 * of resolvers". Keep them distinct: swapping this for array_is_list would make
 * an empty entry take the array-shape branch.
 */
function _isResolverArrayShape(array $arr): bool {
    return qs_resolver_is_array_shape($arr);
}

/**
 * Normalise a sidecar entry (either scalar or array shape) to the
 * internal array-of-configs representation. Empty array for malformed
 * input; downstream code treats empty as "no resolver."
 */
function _normalizeResolverEntry($entry): array {
    return qs_resolver_normalize_entry($entry);
}

/**
 * Get all resolvers for a route as an array. Empty array when none.
 *
 * This is the canonical accessor for downstream code (DataResolver,
 * renderer, hydration handoff) — both single- and multi-resolver
 * routes look identical from the caller's perspective. Older callers
 * still use getResolverForRoute (backward-compat wrapper below).
 */
function getResolversForRoute(string $routePath): array {
    return qs_resolvers_for_route($routePath);
}

/**
 * Set or clear ALL resolvers for a route. Pass $configs = null OR
 * empty array to clear. Otherwise pass an array of resolver configs:
 *
 *   - 1 element → written as SCALAR shape on disk (backward-compat
 *     single-resolver readers keep working)
 *   - 2+ elements → written as ARRAY shape on disk
 *
 * Idempotent: clearing a route that has no resolver is a no-op
 * success. Caller must run validateResolverConfigs first — this
 * function does not re-validate, it just writes.
 */
function setResolversForRoute(string $routePath, ?array $configs): bool {
    $all = loadResolversSidecar();
    if ($configs === null || empty($configs)) {
        if (!array_key_exists($routePath, $all)) {
            return true; // already absent — nothing to do
        }
        unset($all[$routePath]);
    } else {
        // Storage shape (by design):
        //   scalar when single resolver (back-compat with single-resolver readers)
        //   array  when multiple resolvers
        $list = array_values($configs);
        $all[$routePath] = count($list) === 1 ? $list[0] : $list;
    }
    return saveResolversSidecar($all);
}

/**
 * Backward-compat single-resolver accessor — returns the FIRST
 * resolver of the route (or null when none). Used by existing
 * callsites (deleteRoute.php) until they migrate to getResolversForRoute.
 *
 * Multi-resolver routes silently return only the first entry through
 * this function — that's the price of keeping the existing contract.
 * Callers that need ALL resolvers MUST switch to getResolversForRoute.
 *
 * @deprecated prefer getResolversForRoute. Kept for
 *             backward compatibility with single-resolver callers; removed in
 *             a future cleanup once all callsites migrate.
 */
function getResolverForRoute(string $routePath): ?array {
    $configs = getResolversForRoute($routePath);
    return empty($configs) ? null : $configs[0];
}

function deleteResolverForRoute(string $routePath): bool {
    return setResolversForRoute($routePath, null);
}

/**
 * Per-request stash of resolved template variables.
 *
 * Populated by public/index.php after firing DataResolver for the matched
 * route. Read by JsonToHtmlRenderer's {{resolved:NAME}} substitution and
 * by any per-page bootstrap that wants $resolved in PHP scope.
 *
 * Globals scope is intentional — the request lifecycle is process-local,
 * the stash never crosses requests, and a global avoids forcing every
 * caller to pass the array through 3+ layers of constructor options.
 */
function setResolvedVars(array $vars): void {
    qs_set_resolved_vars($vars);
}
function getResolvedVars(): array {
    return qs_get_resolved_vars();
}

/**
 * Generate sample default values for a resolver's
 * `expose` mapping, derived from the endpoint's responseSchema.
 *
 * The editor's emulation panel uses these as initial input values when
 * no per-page emulation has been saved yet — so authors opening a
 * resolver-bound page for the first time see meaningful placeholders
 * shaped like the real data instead of empty inputs.
 *
 * Without a responseSchema on the endpoint, returns an empty array
 * (panel falls back to empty inputs + placeholder text in the field
 * UI). Schemas are JSON-Schema-shaped per the api-endpoints.json
 * convention (`type`, `properties`, optional `format`).
 *
 * @param array $resolverConfig A single resolver block: requires
 *                              'endpoint' + 'expose'.
 * @param ApiEndpointManager|null $apiManager Optional injection point.
 * @return array<string, mixed> Map of expose var name → sample value.
 *                              Type-aware: strings/numbers/booleans
 *                              come back as primitives; arrays/objects
 *                              come back as empty containers.
 */
function getResolverDefaultsForRoute(array $resolverConfig, ?ApiEndpointManager $apiManager = null, ?array &$fields = null): array {
    $defaults = [];
    $endpointRef = $resolverConfig['endpoint'] ?? '';
    $expose = $resolverConfig['expose'] ?? [];
    if (!is_string($endpointRef) || $endpointRef === '' || empty($expose) || !is_array($expose)) {
        return $defaults;
    }

    $apiManager = $apiManager ?? new ApiEndpointManager();
    $ref = ltrim($endpointRef, '@');
    $apiId = null;
    $endpointId = $ref;
    if (strpos($ref, '/') !== false) {
        [$apiId, $endpointId] = explode('/', $ref, 2);
    }
    $endpoint = $apiManager->getEndpoint($endpointId, $apiId);
    if ($endpoint === null || empty($endpoint['responseSchema']) || !is_array($endpoint['responseSchema'])) {
        return $defaults;
    }

    $schema = $endpoint['responseSchema'];
    foreach ($expose as $varName => $dotPath) {
        if (!is_string($varName) || !is_string($dotPath)) continue;
        $node = _schemaAtPath($schema, $dotPath);
        $defaults[$varName] = _sampleValueFromSchemaNode($node, $varName);
        if ($fields !== null && is_array($node)) {
            $fields[$varName] = qs_repeat_schema_fields($node);
        }
    }
    return $defaults;
}

/** An empty path selects the whole reply. */
function _schemaAtPath(array $rootSchema, string $dotPath) {
    $cursor = $rootSchema;
    if ($dotPath !== '') {
        foreach (explode('.', $dotPath) as $segment) {
            if (!is_array($cursor)) return null;
            // JSON-Schema convention: properties.<name> for object members.
            if (isset($cursor['properties']) && is_array($cursor['properties'])
                && isset($cursor['properties'][$segment])) {
                $cursor = $cursor['properties'][$segment];
                continue;
            }
            // Array items step: 'items.0' or just `items` for the
            // element shape (we don't model index-stepping fully).
            if ($segment === 'items' && isset($cursor['items']) && is_array($cursor['items'])) {
                $cursor = $cursor['items'];
                continue;
            }
            // Path doesn't exist in schema → no default for this var.
            return null;
        }
    }
    return $cursor;
}

/** How many names the description of one exposed value offers, the first in its own order. Any other field is typed. */
const QS_REPEAT_SCHEMA_NAMES = 500;

// A null step enters a collection. Only property names reach the picker.
function qs_repeat_schema_fields(array $schema, array $prefix = [], array &$paths = [], int &$left = QS_REPEAT_SCHEMA_NAMES): array {
    foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $child) {
        if ($left < 1) return $paths;
        $left--;
        $path = [...$prefix, (string) $name];
        $paths[] = $path;
        if (is_array($child)) {
            qs_repeat_schema_fields($child, $path, $paths, $left);
        }
    }
    $entry = $schema['items'] ?? $schema['additionalProperties'] ?? null;
    if (is_array($entry)) {
        $paths[] = [...$prefix, null];
        qs_repeat_schema_fields($entry, [...$prefix, null], $paths, $left);
    }
    return $paths;
}

/**
 * Generate a representative sample for one JSON-Schema node.
 */
function _sampleValueFromSchemaNode($schema, string $varName) {
    if (!is_array($schema)) return null;
    $type = $schema['type'] ?? 'string';
    if (is_array($type)) {
        // type can be a list like ['string', 'null'] — take the first
        // non-null type for the sample.
        foreach ($type as $t) {
            if ($t !== 'null') { $type = $t; break; }
        }
        if (is_array($type)) $type = 'string';
    }
    switch ($type) {
        case 'string':
            $format = $schema['format'] ?? '';
            if ($format === 'email') return 'sample@example.com';
            if ($format === 'date') return '2026-01-01';
            if ($format === 'date-time') return '2026-01-01T00:00:00Z';
            if ($format === 'uri' || $format === 'url') return 'https://example.com';
            // Use enum's first value when one is declared.
            if (isset($schema['enum']) && is_array($schema['enum']) && !empty($schema['enum'])) {
                return (string) $schema['enum'][0];
            }
            return 'sample-' . $varName;
        case 'integer':
        case 'number':
            return 1;
        case 'boolean':
            return true;
        case 'array':
            return [];
        case 'object':
            return new stdClass();
        case 'null':
            return null;
        default:
            return 'sample-' . $varName;
    }
}

/** Import checks delivery before the project's endpoint registry exists. */
function qs_resolver_delivery_error(array $config): ?array {
    if (!array_key_exists('delivery', $config)) {
        return null;
    }
    $kind = $config['kind'] ?? 'data';
    if ($kind !== 'data') {
        return [
            'field'  => 'resolver.delivery',
            'reason' => 'inapplicable_for_kind',
            'kind'   => $kind,
            'hint'   => 'Field "delivery" applies only to data resolvers (kind=data).',
        ];
    }
    if (!in_array($config['delivery'], ['server', 'browser'], true)) {
        return [
            'field'    => 'resolver.delivery',
            'reason'   => 'invalid_value',
            'expected' => 'server or browser',
            'hint'     => 'Use "server" to keep exposed values on the server or "browser" to share them with the browser.',
        ];
    }

    return null;
}

/**
 * Validate a resolver config block. Returns array of error entries
 * (empty when valid) shaped like {field, reason, hint?}.
 *
 * Required: endpoint (string, must exist in registry, callableFrom !== 'client')
 * Optional: inputs (object<string,string>), expose (object<string,string>),
 *           delivery (server or browser), cacheTTL (non-negative integer), onMiss (string).
 *
 * The validator is conservative — it won't catch every misuse (e.g. a
 * dot-path that walks into a primitive at runtime), but it rejects
 * shape mistakes loudly at write time so the resolver itself can keep
 * its runtime path tight.
 */
/**
 * Allowed resolver kinds: data-fetch resolvers (the implicit default) and
 * side-effect kinds (oauth-start, oauth-callback, oauth-logout) that
 * short-circuit the render with a redirect + optional session cookie. Future
 * side-effect kinds (e.g. 'redirect') extend this list + the dispatcher
 * in public/index.php.
 */
const RESOLVER_ALLOWED_KINDS = ['data', 'oauth-start', 'oauth-callback', 'oauth-logout'];

function validateResolverConfig(array $config, ?ApiEndpointManager $apiManager = null): array {
    $errors = [];

    // Kind dispatch. Default 'data' preserves backward-compat with
    // configs that predate the kind field (no kind field = data resolver).
    $kind = $config['kind'] ?? 'data';
    if (!is_string($kind) || $kind === '') {
        return [[
            'field'    => 'resolver.kind',
            'reason'   => 'invalid_type',
            'expected' => 'string',
        ]];
    }
    if (!in_array($kind, RESOLVER_ALLOWED_KINDS, true)) {
        return [[
            'field'    => 'resolver.kind',
            'reason'   => 'invalid_value',
            'value'    => $kind,
            'expected' => 'one of: ' . implode(', ', RESOLVER_ALLOWED_KINDS),
        ]];
    }

    $deliveryError = qs_resolver_delivery_error($config);
    if ($deliveryError !== null) {
        $errors[] = $deliveryError;
    }

    // OAuth kinds use a completely different schema (provider, no
    // endpoint/inputs/expose/cacheTTL/onMiss). Validate + early-return.
    if ($kind === 'oauth-start' || $kind === 'oauth-callback' || $kind === 'oauth-logout') {
        // provider — REQUIRED on oauth-start / oauth-callback (must be the
        // id of a provider the installation offers, or a {:routeParam}
        // placeholder so one resolver on
        // /auth/oauth/:provider/callback covers every provider).
        // OPTIONAL on oauth-logout (handler auto-detects from the cookie's
        // session record; when present, the value acts as a sanity check —
        // mismatch is logged but doesn't block the logout).
        $providerRequired = ($kind !== 'oauth-logout');
        $providerMissing = !isset($config['provider']) || !is_string($config['provider']) || $config['provider'] === '';

        if ($providerRequired && $providerMissing) {
            $errors[] = [
                'field'  => 'resolver.provider',
                'reason' => 'required',
                'hint'   => 'oauth-start and oauth-callback require the id of a provider the installation offers (e.g. "google", "github"; listOAuthProviders lists them), or a {:routeParam} placeholder. oauth-logout reads the provider from the active session and the field is optional there.',
            ];
        } elseif (!$providerMissing) {
            $provider = $config['provider'];
            $isPlaceholder = (bool) preg_match('/^\{:\w+\}$/D', $provider);
            if (!$isPlaceholder) {
                // Literal provider — the installation's list must offer it.
                // A project cannot define a provider of its own; the operator
                // adds one by editing the list (oauthProviderHelpers.php).
                require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
                if (qs_oauth_provider($provider) === null) {
                    $errors[] = [
                        'field'  => 'resolver.provider',
                        'reason' => 'unknown_provider',
                        'value'  => $provider,
                        'hint'   => 'The installation does not offer this provider: it is not in <secure>/management/config/oauth-providers.json (the operator adds providers by editing that file; listOAuthProviders lists the ones offered), or use a {:routeParam} placeholder to read it from the URL.',
                    ];
                }
            }
        }

        // callback_url — optional, string. Applies ONLY to oauth-start
        // (it sets the redirect_uri sent to the provider). The
        // oauth-callback route IS the callback URL; oauth-logout doesn't
        // need one (uses its own returnTo concept). {:routeParam}
        // placeholders are allowed and resolved by the dispatcher before
        // handleStart() is invoked. Omitted on oauth-start ⇒ handler
        // defaults to /auth/oauth/<provider>/callback.
        if (array_key_exists('callback_url', $config)) {
            if ($kind !== 'oauth-start') {
                $errors[] = [
                    'field'  => 'resolver.callback_url',
                    'reason' => 'inapplicable_for_kind',
                    'kind'   => $kind,
                    'hint'   => 'callback_url applies only to oauth-start (it sets the redirect_uri sent to the provider). oauth-callback IS the callback URL; oauth-logout uses returnTo instead.',
                ];
            } elseif (!is_string($config['callback_url']) || $config['callback_url'] === '') {
                $errors[] = [
                    'field'  => 'resolver.callback_url',
                    'reason' => 'invalid_type',
                    'hint'   => 'callback_url must be a non-empty string (e.g., "/auth/oauth/{:provider}/callback" or "/auth/google/callback"). Omit to use the default /auth/oauth/<provider>/callback.',
                ];
            }
        }

        // Reject fields that belong to the data-resolver schema — author
        // likely mixed shapes by mistake; explicit error beats silent
        // ignore so they fix the config rather than expect both to work.
        foreach (['endpoint', 'buildEndpoint', 'inputs', 'expose', 'cacheTTL', 'onMiss'] as $dataField) {
            if (isset($config[$dataField])) {
                $errors[] = [
                    'field'  => 'resolver.' . $dataField,
                    'reason' => 'inapplicable_for_kind',
                    'kind'   => $kind,
                    'hint'   => 'Field "' . $dataField . '" applies only to data resolvers (kind=data). OAuth kinds: oauth-start uses "kind" + "provider" + optional "callback_url"; oauth-callback uses "kind" + "provider"; oauth-logout uses "kind" + optional "provider" (sanity check; auto-detected from session if omitted).',
                ];
            }
        }

        return $errors;
    }

    // ── kind == 'data' → existing data-resolver validation below ──


    // endpoint — required, string, must exist in registry, server-callable.
    if (!isset($config['endpoint']) || !is_string($config['endpoint']) || $config['endpoint'] === '') {
        $errors[] = [
            'field'  => 'resolver.endpoint',
            'reason' => 'required',
            'hint'   => 'Provide an @apiId/endpointId reference from the API registry.',
        ];
    } elseif ($config['endpoint'] === QS_INSTALLATION_HELP) {
        if (array_diff(array_keys((array) ($config['inputs'] ?? [])), ['command'])) {
            $errors[] = [
                'field' => 'resolver.inputs',
                'reason' => 'invalid_value',
                'hint' => 'Installation help accepts only the optional command input.',
            ];
        }
    } else {
        $apiManager ??= new ApiEndpointManager();
        $ref = ltrim($config['endpoint'], '@');
        $apiId = null;
        $endpointId = $ref;
        if (strpos($ref, '/') !== false) {
            [$apiId, $endpointId] = explode('/', $ref, 2);
        }
        $endpoint = $apiManager->getEndpoint($endpointId, $apiId);
        if ($endpoint === null) {
            $errors[] = [
                'field'  => 'resolver.endpoint',
                'reason' => 'not_in_registry',
                'value'  => $config['endpoint'],
                'hint'   => 'Register the endpoint at /admin/apis first.',
            ];
        } else {
            $api = $apiManager->getApi($endpoint['apiId']);
            if ($api !== null) {
                $callableFrom = ApiEndpointManager::effectiveCallableFrom($api, $endpoint);
                if ($callableFrom === 'client') {
                    $errors[] = [
                        'field'        => 'resolver.endpoint',
                        'reason'       => 'client_only',
                        'value'        => $config['endpoint'],
                        'callableFrom' => 'client',
                        'hint'         => "Endpoint is marked callableFrom='client' and cannot be called server-side. Change it to 'server' or 'both' in /admin/apis.",
                    ];
                }
            }
        }
    }

    if (array_key_exists('buildEndpoint', $config)) {
        $buildRef = $config['buildEndpoint'];
        $endpoint = null;
        $api = null;
        if (is_string($buildRef) && preg_match('~^@([a-zA-Z0-9_-]+)/([a-zA-Z0-9_-]+)$~D', $buildRef, $match)) {
            $apiManager ??= new ApiEndpointManager();
            $api = $apiManager->getApi($match[1]);
            $endpoint = $apiManager->getEndpoint($match[2], $match[1]);
        }
        if (($config['endpoint'] ?? null) !== QS_INSTALLATION_HELP
            || $api === null || $endpoint === null || !qs_is_remote_help_endpoint($api, $endpoint)
        ) {
            $errors[] = [
                'field' => 'resolver.buildEndpoint',
                'reason' => 'invalid_value',
                'hint' => 'For installation help, use an anonymous server-callable HTTPS GET endpoint.',
            ];
        }
    }

    // inputs — optional object<string,string>.
    if (array_key_exists('inputs', $config)) {
        if (!is_array($config['inputs'])) {
            $errors[] = [
                'field'    => 'resolver.inputs',
                'reason'   => 'invalid_type',
                'expected' => 'object',
            ];
        } else {
            foreach ($config['inputs'] as $name => $sourceSpec) {
                if (!is_string($name) || $name === '') {
                    $errors[] = [
                        'field'  => 'resolver.inputs',
                        'reason' => 'invalid_key',
                        'hint'   => 'Input names must be non-empty strings.',
                    ];
                    continue;
                }
                // Character validation. Input names
                // map to endpoint param keys (URL/query/body); hyphens
                // ARE allowed (kebab-case APIs like `api-key`,
                // `content-type` are common). Special chars (quotes,
                // spaces, dots, etc.) break URL encoding semantics or
                // create JSON-escape oddness — block them.
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_\-]*$/D', $name)) {
                    $errors[] = [
                        'field'  => 'resolver.inputs',
                        'reason' => 'invalid_name_chars',
                        'value'  => $name,
                        'hint'   => 'Input names must start with a letter or underscore and use only letters, digits, underscores, or hyphens.',
                    ];
                    continue;
                }
                if (!is_string($sourceSpec)) {
                    $errors[] = [
                        'field'    => "resolver.inputs.{$name}",
                        'reason'   => 'invalid_type',
                        'expected' => 'string',
                        'hint'     => "Use a source spec like 'param:slug' / 'query:lang', or a bare literal.",
                    ];
                    continue;
                }
                // Server backstop — empty + malformed
                // source specs. The admin UI blocks these at form-fill
                // time, but direct POST callers (curl, scripts) need
                // the same protection so a malformed config can't slip
                // into the sidecar.
                //
                // Source-spec semantics (inputs ONLY — expose's empty
                // dot-path means "whole response" and is legitimate):
                //   - empty                : meaningless ('' as a literal
                //     value is ~never intentional; "default to empty"
                //     is better expressed as not declaring the input)
                //   - 'param:' / 'query:' /
                //     'session:' (no payload): missing the value after
                //     the colon — author started typing then stopped
                if ($sourceSpec === '') {
                    $errors[] = [
                        'field'  => "resolver.inputs.{$name}",
                        'reason' => 'empty_value',
                        'hint'   => 'Source spec cannot be empty. Use param:<segment>, query:<key>, or a literal value.',
                    ];
                    continue;
                }
                if (str_ends_with($sourceSpec, ':') && isset(QS_RESOLVER_INPUT_SOURCES[substr($sourceSpec, 0, -1)])) {
                    $errors[] = [
                        'field'  => "resolver.inputs.{$name}",
                        'reason' => 'malformed_spec',
                        'value'  => $sourceSpec,
                        'hint'   => "Source spec '{$sourceSpec}' is missing the value after the colon. Use e.g. 'param:slug' / 'query:lang'.",
                    ];
                }
            }
        }
    }

    // expose — optional object<string,string>.
    if (array_key_exists('expose', $config)) {
        if (!is_array($config['expose'])) {
            $errors[] = [
                'field'    => 'resolver.expose',
                'reason'   => 'invalid_type',
                'expected' => 'object',
            ];
        } else {
            foreach ($config['expose'] as $name => $path) {
                if (!is_string($name) || $name === '') {
                    $errors[] = [
                        'field'  => 'resolver.expose',
                        'reason' => 'invalid_key',
                        'hint'   => 'Template variable names must be non-empty strings.',
                    ];
                    continue;
                }
                // Character validation. Expose names
                // become $<name> PHP template variables — anything that
                // isn't a valid PHP identifier silently breaks the
                // template at render time. STRICT rule: letters, digits,
                // underscores only, must start with letter or underscore.
                // Hyphens are NOT allowed here (would break PHP var
                // syntax) even though they're allowed in input names.
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
                    $errors[] = [
                        'field'  => 'resolver.expose',
                        'reason' => 'invalid_name_chars',
                        'value'  => $name,
                        'hint'   => 'Template variable names must start with a letter or underscore and use only letters, digits, and underscores (becomes a $variable in the template — must be a valid PHP identifier).',
                    ];
                    continue;
                }
                if (!is_string($path)) {
                    $errors[] = [
                        'field'    => "resolver.expose.{$name}",
                        'reason'   => 'invalid_type',
                        'expected' => 'string',
                        'hint'     => "Use a dot-path like 'data.product.name', or '' for the whole response.",
                    ];
                }
            }
        }
    }

    // cacheTTL — optional non-negative integer (serverFetch caches; just validate shape).
    if (array_key_exists('cacheTTL', $config)) {
        if (!is_int($config['cacheTTL']) || $config['cacheTTL'] < 0) {
            $errors[] = [
                'field'    => 'resolver.cacheTTL',
                'reason'   => 'invalid_value',
                'expected' => 'non-negative integer (seconds)',
            ];
        }
    }

    // onMiss — optional enum, held to a
    // strict allowed list so typos like 'render-empy' are caught at
    // save time instead of silently falling through to default at
    // request time. Future onMiss values (e.g. 'redirect:<url>') are
    // reserved for later — when added, extend
    // ALLOWED_ONMISS here AND the dropdown in sitemap.js's
    // _renderResolverOnMissSection.
    $ALLOWED_ONMISS = ['render-empty'];
    if (array_key_exists('onMiss', $config)) {
        if (!is_string($config['onMiss']) || $config['onMiss'] === '') {
            $errors[] = [
                'field'    => 'resolver.onMiss',
                'reason'   => 'invalid_type',
                'expected' => "string (e.g. 'render-empty')",
            ];
        } elseif (!in_array($config['onMiss'], $ALLOWED_ONMISS, true)) {
            $errors[] = [
                'field'    => 'resolver.onMiss',
                'reason'   => 'invalid_value',
                'value'    => $config['onMiss'],
                'expected' => 'one of: ' . implode(', ', $ALLOWED_ONMISS),
                'hint'     => "Currently only 'render-empty' is supported. Future values (e.g. 'redirect:<url>') reserved per the design doc.",
            ];
        }
    }

    return $errors;
}

/**
 * Multi-resolver validator. Walks an array of
 * resolver configs, runs validateResolverConfig on each (collecting
 * per-config errors with the array index baked into the field path),
 * then runs the collision check: expose key names must be unique
 * across all resolvers in the array (by design: flat-namespace
 * collisions are rejected at
 * save time, authors disambiguate by renaming OR by using the
 * always-available $r0/$r1 namespaced form in the template).
 *
 * Single-resolver routes use the same function with a 1-element array
 * — the collision check is a no-op on length 1.
 *
 * @param array $configs Array of resolver config blocks.
 * @param ApiEndpointManager|null $apiManager Optional injection point.
 * @return array<array> Error entries — same shape as validateResolverConfig
 *                       returns (field/reason/hint/value), plus a
 *                       `resolverIndex` field on per-config errors so the
 *                       caller can highlight the right entry in the UI.
 */
function validateResolverConfigs(array $configs, ?ApiEndpointManager $apiManager = null): array {
    $errors = [];
    if (empty($configs)) return $errors;

    // Phase 1 — per-config validation. Each config gets the full
    // validateResolverConfig pass; errors get re-pathed with the
    // array index so the caller can map them back to a specific
    // resolver slot in the form.
    foreach ($configs as $idx => $config) {
        if (!is_array($config)) {
            $errors[] = [
                'field'         => "resolver[{$idx}]",
                'reason'        => 'invalid_type',
                'expected'      => 'object',
                'resolverIndex' => $idx,
            ];
            continue;
        }
        $perConfigErrors = validateResolverConfig($config, $apiManager);
        foreach ($perConfigErrors as $err) {
            if (isset($err['field']) && is_string($err['field'])) {
                // Rewrite 'resolver.x.y' → 'resolver[N].x.y' so the
                // index is explicit in error reporting.
                if (strpos($err['field'], 'resolver.') === 0) {
                    $err['field'] = 'resolver[' . $idx . '].' . substr($err['field'], 9);
                } elseif ($err['field'] === 'resolver') {
                    $err['field'] = 'resolver[' . $idx . ']';
                }
            }
            $err['resolverIndex'] = $idx;
            $errors[] = $err;
        }
    }

    // Phase 2 — all-same-kind check. Mixing data +
    // side-effect resolvers on one route is incoherent: side-effect kinds
    // (oauth-start, oauth-callback, oauth-logout) short-circuit the render
    // with a 302; data resolvers expect the render to proceed with their exposed
    // vars. Reject mixed routes — author splits into separate routes.
    $kinds = [];
    foreach ($configs as $config) {
        if (is_array($config)) {
            $kinds[] = $config['kind'] ?? 'data';
        }
    }
    $uniqueKinds = array_values(array_unique($kinds));
    if (count($uniqueKinds) > 1) {
        $errors[] = [
            'field'  => 'resolver',
            'reason' => 'mixed_kinds',
            'kinds'  => $uniqueKinds,
            'hint'   => 'A single route cannot mix resolver kinds — side-effect kinds (oauth-start, oauth-callback, oauth-logout) short-circuit the render, data resolvers feed it. Split into separate routes (one route per kind).',
        ];
    }

    // Phase 3 — flat-namespace collision detection (data resolvers only).
    // By design: when two data
    // resolvers in the same route expose a key with the same name, the
    // save is rejected. Authors can give each value its own expose name.
    // The namespaced form uses the same expose names.
    // Skip for non-data kinds — OAuth resolvers have
    // no expose field.
    $isAllData = (count($uniqueKinds) === 1 && $uniqueKinds[0] === 'data');
    if ($isAllData) {
        $exposeKeyToResolverIndex = [];
        foreach ($configs as $idx => $config) {
            if (!is_array($config)) continue;
            $expose = $config['expose'] ?? [];
            if (!is_array($expose)) continue;
            foreach ($expose as $name => $path) {
                if (!is_string($name) || $name === '') continue;
                if (isset($exposeKeyToResolverIndex[$name])) {
                    $otherIdx = $exposeKeyToResolverIndex[$name];
                    $errors[] = [
                        'field'         => "resolver[{$idx}].expose.{$name}",
                        'reason'        => 'collision',
                        'value'         => $name,
                        'collidesWith'  => "resolver[{$otherIdx}].expose.{$name}",
                        'resolverIndex' => $idx,
                        'hint'          => "Two resolvers expose '{$name}' to the flat template namespace. Rename one (e.g. {$name}Alt). The namespaced form uses the same expose names.",
                    ];
                } else {
                    $exposeKeyToResolverIndex[$name] = $idx;
                }
            }
        }
    }

    return $errors;
}
