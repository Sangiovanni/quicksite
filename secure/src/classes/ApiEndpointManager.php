<?php
require_once __DIR__ . '/../functions/jsonIo.php'; // qs_json_write
require_once __DIR__ . '/../functions/projectLanguage.php';
require_once __DIR__ . '/../functions/apiRegistry.php';   // the READ half, shared with a build
/**
 * ApiEndpointManager
 * 
 * Manages external API endpoint definitions for the project.
 * Handles reading/writing endpoint configurations to JSON.
 * 
 * Storage: secure/projects/{project}/data/api-endpoints.json (per-project)
 * 
 * Structure:
 * {
 *   "version": "1.0",
 *   "apis": {
 *     "api-id": {
 *       "name": "API Display Name",
 *       "baseUrl": "https://api.example.com",
 *       "auth": { "type": "bearer", "tokenSource": "localStorage:token" },
 *       "endpoints": [
 *         { "id": "endpoint-id", "name": "...", "path": "/...", "method": "POST", ... }
 *       ]
 *     }
 *   }
 * }
 */

class ApiEndpointManager {
    
    /** @var string Path to api-endpoints.json config */
    private string $configPath;

    /** @var string The project directory both data/ and translate/ hang off */
    private string $basePath;
    
    /** @var array Valid HTTP methods */
    private array $validMethods = QS_API_METHODS;
    
    /** @var array Valid auth types (one list, QS_API_AUTH_TYPES) */
    // 'cookie' = browser-managed session cookie (Pattern X). The
    // server's Set-Cookie does everything; runtime just adds
    // `credentials: 'include'` to fetch options. No tokenSource needed.
    private array $validAuthTypes = QS_API_AUTH_TYPES;

    /** @var array Valid `callableFrom` values. */
    // The marker declares whether an endpoint can be invoked from
    // the client (browser via QS.fetch), the server (PHP via the
    // data resolver), or both.
    // When absent on an endpoint, the effective value is auto-derived
    // from the auth type by deriveCallableFrom() below.
    public const VALID_CALLABLE_FROM = ['client', 'server', 'both'];

    /**
     * Auto-derive callableFrom from an auth type.
     *
     * Rationale: most auth shapes carry no server-side secret —
     * bearer tokens live in client storage, cookies are
     * browser-managed, basic auth credentials usually come from a
     * client form, none means no secrets at all. Those default to
     * 'both'. apiKey is the one shape that implies a server-side
     * secret (the project keeps the key for one server, apiKeys.php,
     * and never in client config); it defaults to 'server' only.
     *
     * Explicit `callableFrom` on the endpoint always wins over this
     * derived value (see effectiveCallableFrom() below). Use this
     * helper only when the endpoint has no explicit value.
     *
     * By design: DESIGN_DECISIONS.md "`callableFrom` auto-derive from auth type".
     */
    public static function deriveCallableFrom(string $authType): string {
        // One definition, in apiRegistry.php — a build carries that file and
        // not this class, and the two must not drift on what may be called
        // from a server.
        return qs_api_derive_callable_from($authType);
    }

    /**
     * Resolve the effective callableFrom for an endpoint, taking
     * into account: (a) the endpoint's explicit value if set,
     * (b) the endpoint's own auth override if present, (c) the
     * parent API's auth type as the fallback.
     *
     * Returns one of 'client' | 'server' | 'both'.
     */
    public static function effectiveCallableFrom(array $api, array $endpoint): string {
        // One definition, in apiRegistry.php (see deriveCallableFrom above).
        return qs_api_effective_callable_from($api, $endpoint);
    }
    
    /**
     * Constructor
     * @param string|null $projectPath Optional project path override
     */
    public function __construct(?string $projectPath = null) {
        if ($projectPath !== null) {
            $basePath = $projectPath;
        } elseif (defined('PROJECT_PATH')) {
            $basePath = PROJECT_PATH;
        } else {
            // A project's file has no place outside a project: nothing is ever written beside the engine's own.
            throw new LogicException('ApiEndpointManager needs a project');
        }
        
        $this->basePath   = $basePath;
        $this->configPath = $basePath . '/data/api-endpoints.json';
        
        // Ensure data directory exists
        $dataDir = dirname($this->configPath);
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }
        
        // Initialize empty config if it doesn't exist
        if (!file_exists($this->configPath)) {
            $this->initializeConfig();
        }
    }
    
    /**
     * Initialize an empty config file
     * @return bool
     */
    private function initializeConfig(): bool {
        $data = [
            'version' => '1.0',
            'updated' => date('Y-m-d H:i:s'),
            'apis' => new \stdClass() // Empty object, not array
        ];
        
        return $this->saveConfig($data, true);
    }
    
    /**
     * Load the full config
     * @return array
     */
    public function loadConfig(): array {
        // One reader, in apiRegistry.php, which a build carries and this class
        // does not travel with.
        return qs_api_load_config(dirname(dirname($this->configPath)));
    }
    
    /**
     * Save the config
     * @param array $data Full config data
     * @param bool $empty the empty config of a project that has none, which a read makes too: never put over a file that is there by now
     * @return bool
     */
    private function saveConfig(array $data, bool $empty = false): bool {
        $data['updated'] = date('Y-m-d H:i:s');
        
        // If apis is empty array, convert to stdClass for pretty JSON output
        if (isset($data['apis']) && is_array($data['apis']) && empty($data['apis'])) {
            $data['apis'] = new \stdClass();
        }
        
        // The size check (qs_small_write_guard): false when refused, and the
        // command answers qs_small_write_refused().
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
        if (!qs_small_write_guard($this->configPath, qs_json_size($data, $flags))) {
            return false;
        }
        if ($empty) {
            return qs_make_file($this->configPath, (string) qs_json_file_bytes($data, $flags));
        }
        return qs_json_write($this->configPath, $data, $flags);
    }
    
    /**
     * Get the config path
     * @return string
     */
    public function getConfigPath(): string {
        return $this->configPath;
    }
    
    // =========================================================================
    //                           API CRUD
    // =========================================================================
    
    /**
     * List all APIs
     * @return array Array of API definitions with their endpoints
     */
    public function listApis(): array {
        $config = $this->loadConfig();
        return $config['apis'] ?? [];
    }
    
    /**
     * Get a specific API by ID
     * @param string $apiId
     * @return array|null
     */
    public function getApi(string $apiId): ?array {
        return qs_api_get($apiId, dirname(dirname($this->configPath)));
    }
    
    /**
     * Check if an API exists
     * @param string $apiId
     * @return bool
     */
    public function apiExists(string $apiId): bool {
        return $this->getApi($apiId) !== null;
    }
    
    /**
     * Add a new API
     * @param string $apiId Unique identifier
     * @param string $name Display name
     * @param string $baseUrl Base URL for all endpoints
     * @param mixed $auth Authentication config (optional): an object, or nothing
     * @param mixed $description Optional description: a text
     * @return array Result with success/error
     */
    public function addApi(string $apiId, string $name, string $baseUrl, $auth = [], $description = ''): array {
        $shape = $this->shapeProblem(['description' => $description, 'auth' => $auth]);
        if ($shape !== null) {
            return ['success' => false, 'error' => $shape];
        }
        // Validate apiId format (alphanumeric, dashes, underscores)
        if (!preg_match('/^[a-z0-9][a-z0-9\-_]*$/iD', $apiId)) {
            return [
                'success' => false,
                'error' => 'Invalid API ID format. Use alphanumeric characters, dashes, and underscores. Must start with alphanumeric.'
            ];
        }
        
        // Check for duplicates
        if ($this->apiExists($apiId)) {
            return [
                'success' => false,
                'error' => "API '$apiId' already exists"
            ];
        }
        
        // Validate baseUrl — strip trailing slash/backslash first so Windows-
        // style paste like "http://test.api\\" round-trips cleanly.
        $baseUrl = rtrim($baseUrl, "/\\");
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            return [
                'success' => false,
                'error' => 'Invalid base URL format'
            ];
        }

        // Validate auth if provided
        if (!empty($auth)) {
            $authValidation = $this->validateAuth($auth);
            if (!$authValidation['valid']) {
                return [
                    'success' => false,
                    'error' => $authValidation['error']
                ];
            }
        } else {
            $auth = ['type' => 'none'];
        }

        // Build API definition. Of the auth object, the keys a runtime reads and no other
        // (qs_api_auth_known()): the registry is exported and its auth is written into the
        // page's script, so a key an author added beside them is not kept.
        $apiDef = [
            'name' => $name,
            'description' => $description,
            'baseUrl' => $baseUrl,
            'auth' => qs_api_auth_known($auth),
            'endpoints' => [],
            'created' => date('Y-m-d H:i:s')
        ];
        
        // Save
        $config = $this->loadConfig();
        $config['apis'][$apiId] = $apiDef;
        
        if (!$this->saveConfig($config)) {
            return [
                'success' => false,
                'error' => 'Failed to save configuration',
                'saveFailed' => true
            ];
        }
        
        return [
            'success' => true,
            'apiId' => $apiId,
            'api' => $apiDef
        ];
    }
    
    /**
     * Edit an existing API
     * @param string $apiId API to edit
     * @param array $updates Fields to update (name, baseUrl, auth, description, endpoints)
     * @return array Result
     */
    public function editApi(string $apiId, array $updates): array {
        $config = $this->loadConfig();
        
        if (!isset($config['apis'][$apiId])) {
            return [
                'success' => false,
                'error' => "API '$apiId' not found"
            ];
        }
        
        $api = $config['apis'][$apiId];

        $shape = $this->shapeProblem($updates);
        if ($shape !== null) {
            return ['success' => false, 'error' => $shape];
        }

        // Tracks an endpoint id rename (['from'=>.., 'to'=>..]) so the caller
        // can run the reference cascade (interactions + page events). null
        // when no rename happened this call.
        $renamed = null;
        // The endpoints a full replacement left out, for the same cascade.
        $removedEndpoints = [];

        // Update allowed fields
        if (isset($updates['name'])) {
            $api['name'] = $updates['name'];
        }
        
        if (isset($updates['description'])) {
            $api['description'] = $updates['description'];
        }
        
        if (isset($updates['baseUrl'])) {
            // Strip trailing slash/backslash before validation — same rule as addApi.
            $newBase = rtrim($updates['baseUrl'], "/\\");
            if (!filter_var($newBase, FILTER_VALIDATE_URL)) {
                return [
                    'success' => false,
                    'error' => 'Invalid base URL format'
                ];
            }
            $api['baseUrl'] = $newBase;
        }
        
        if (isset($updates['auth'])) {
            $authValidation = $this->validateAuth($updates['auth']);
            if (!$authValidation['valid']) {
                return [
                    'success' => false,
                    'error' => $authValidation['error']
                ];
            }
            $api['auth'] = qs_api_auth_known($updates['auth']);
        }
        
        // Handle endpoints updates (full replacement or individual operations)
        if (isset($updates['endpoints'])) {
            // Full replacement - validate all endpoints, and change nothing unless all pass
            if (!is_array($updates['endpoints'])) {
                return ['success' => false, 'error' => 'endpoints must be a list of endpoints'];
            }
            $replacement = [];
            foreach ($updates['endpoints'] as $endpoint) {
                if (!is_array($endpoint)) {
                    return ['success' => false, 'error' => 'endpoints must be a list of endpoints'];
                }
                $endpoint = $this->normalizeEndpointOptionalFields($endpoint);
                $validation = $this->validateEndpoint($endpoint, $api['auth'] ?? []);
                if (!$validation['valid']) {
                    return [
                        'success' => false,
                        'error' => "Invalid endpoint '" . (is_string($endpoint['id'] ?? null) ? $endpoint['id'] : '') . "': " . $validation['error']
                    ];
                }
                if (isset($replacement[$endpoint['id']])) {
                    return ['success' => false, 'error' => "Endpoint ID '{$endpoint['id']}' appears twice"];
                }
                $endpoint['created'] = $endpoint['created'] ?? date('Y-m-d H:i:s');
                $replacement[$endpoint['id']] = $endpoint;
            }
            // Whatever the replacement leaves out goes as a deleted endpoint does: the
            // command clears what referred to it.
            $removedEndpoints = array_values(array_diff(array_column($api['endpoints'] ?? [], 'id'), array_map('strval', array_keys($replacement))));
            $api['endpoints'] = array_values($replacement);
        }

        // Handle single endpoint add
        if (isset($updates['addEndpoint'])) {
            $endpoint = $this->normalizeEndpointOptionalFields($updates['addEndpoint']);
            $validation = $this->validateEndpoint($endpoint, $api['auth'] ?? []);
            if (!$validation['valid']) {
                return [
                    'success' => false,
                    'error' => "Invalid endpoint: " . $validation['error']
                ];
            }
            
            // Check for duplicate endpoint ID
            foreach ($api['endpoints'] as $existing) {
                if ($existing['id'] === $endpoint['id']) {
                    return [
                        'success' => false,
                        'error' => "Endpoint ID '{$endpoint['id']}' already exists in this API"
                    ];
                }
            }
            
            $endpoint['created'] = date('Y-m-d H:i:s');
            $api['endpoints'][] = $endpoint;
        }
        
        // Handle single endpoint edit
        if (isset($updates['editEndpoint'])) {
            $endpointId = $updates['editEndpoint']['id'] ?? null;
            $endpointUpdates = $updates['editEndpoint']['updates'] ?? [];
            
            if (!$endpointId) {
                return [
                    'success' => false,
                    'error' => 'Endpoint ID required for editEndpoint'
                ];
            }
            
            $found = false;
            foreach ($api['endpoints'] as $idx => $existing) {
                if ($existing['id'] === $endpointId) {
                    // Merge updates over the existing endpoint — this keeps
                    // UNMANAGED fields (headers, responseBindings, queryParams,
                    // created) intact — then drop any MANAGED field the editor
                    // cleared (sent as an empty value).
                    $merged = array_merge($existing, $endpointUpdates);
                    $merged = $this->normalizeEndpointOptionalFields($merged);
                    $merged['updated'] = date('Y-m-d H:i:s');

                    // Validate the result
                    $validation = $this->validateEndpoint($merged, $api['auth'] ?? []);
                    if (!$validation['valid']) {
                        return [
                            'success' => false,
                            'error' => "Invalid endpoint after update: " . $validation['error']
                        ];
                    }

                    $api['endpoints'][$idx] = $merged;
                    $found = true;
                    break;
                }
            }
            
            if (!$found) {
                return [
                    'success' => false,
                    'error' => "Endpoint '$endpointId' not found"
                ];
            }
        }
        
        // Handle endpoint deletion
        if (isset($updates['deleteEndpoint'])) {
            $endpointId = $updates['deleteEndpoint'];
            $found = false;
            
            $api['endpoints'] = array_values(array_filter($api['endpoints'], function($ep) use ($endpointId, &$found) {
                if ($ep['id'] === $endpointId) {
                    $found = true;
                    return false;
                }
                return true;
            }));
            
            if (!$found) {
                return [
                    'success' => false,
                    'error' => "Endpoint '$endpointId' not found"
                ];
            }
        }
        
        // Handle endpoint rename (id change). Atomic + in-place: preserves all
        // fields (managed overlaid from the form, unmanaged kept via merge),
        // validates the new id, and guards against collisions. External
        // references (interactions / page events) are re-pointed by the
        // editApi command after save; refreshEndpoint refs (which live in this
        // same config file) are rewritten just below.
        if (isset($updates['renameEndpoint'])) {
            $fromId = $updates['renameEndpoint']['from'] ?? null;
            $toId = $updates['renameEndpoint']['to'] ?? null;
            $endpointUpdates = $updates['renameEndpoint']['updates'] ?? [];

            if (!$fromId || !$toId) {
                return ['success' => false, 'error' => 'renameEndpoint requires "from" and "to"'];
            }
            if (!preg_match('/^[a-z0-9][a-z0-9\-_]*$/iD', $toId)) {
                return ['success' => false, 'error' => 'Invalid endpoint ID format. Use alphanumeric, dashes, underscores.'];
            }
            if ($toId !== $fromId) {
                foreach ($api['endpoints'] as $ep) {
                    if ($ep['id'] === $toId) {
                        return ['success' => false, 'error' => "Endpoint ID '$toId' already exists in this API"];
                    }
                }
            }

            $found = false;
            foreach ($api['endpoints'] as $idx => $existing) {
                if ($existing['id'] === $fromId) {
                    $merged = array_merge($existing, $endpointUpdates);
                    $merged['id'] = $toId; // the new id always wins
                    $merged = $this->normalizeEndpointOptionalFields($merged);
                    $merged['updated'] = date('Y-m-d H:i:s');

                    $validation = $this->validateEndpoint($merged, $api['auth'] ?? []);
                    if (!$validation['valid']) {
                        return ['success' => false, 'error' => "Invalid endpoint after rename: " . $validation['error']];
                    }

                    $api['endpoints'][$idx] = $merged;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return ['success' => false, 'error' => "Endpoint '$fromId' not found"];
            }
            $renamed = ['from' => $fromId, 'to' => $toId];
        }

        $api['updated'] = date('Y-m-d H:i:s');
        $config['apis'][$apiId] = $api;

        // Re-point refreshEndpoint references (Tier 2 auth config) that pointed
        // at the renamed endpoint, across every API in the registry.
        if ($renamed && $renamed['from'] !== $renamed['to']) {
            $oldRef = '@' . $apiId . '/' . $renamed['from'];
            $newRef = '@' . $apiId . '/' . $renamed['to'];
            foreach ($config['apis'] as $aid => $aDef) {
                if (($aDef['auth']['refreshEndpoint'] ?? null) === $oldRef) {
                    $config['apis'][$aid]['auth']['refreshEndpoint'] = $newRef;
                }
            }
        }

        if (!$this->saveConfig($config)) {
            return [
                'success' => false,
                'error' => 'Failed to save configuration',
                'saveFailed' => true
            ];
        }

        return [
            'success' => true,
            'apiId' => $apiId,
            'api' => $api,
            'renamed' => $renamed,
            'removedEndpoints' => $removedEndpoints
        ];
    }
    
    /**
     * Delete an API and all its endpoints
     * @param string $apiId
     * @return array Result
     */
    public function deleteApi(string $apiId): array {
        $config = $this->loadConfig();
        
        if (!isset($config['apis'][$apiId])) {
            return [
                'success' => false,
                'error' => "API '$apiId' not found"
            ];
        }
        
        $deletedApi = $config['apis'][$apiId];
        $endpointCount = count($deletedApi['endpoints'] ?? []);
        
        unset($config['apis'][$apiId]);
        
        if (!$this->saveConfig($config)) {
            return [
                'success' => false,
                'error' => 'Failed to save configuration',
                'saveFailed' => true
            ];
        }
        
        return [
            'success' => true,
            'apiId' => $apiId,
            'deletedEndpoints' => $endpointCount
        ];
    }
    
    // =========================================================================
    //                        ENDPOINT QUERIES
    // =========================================================================
    
    /**
     * List all endpoints (optionally filtered by API)
     * @param string|null $apiId Filter by API, or null for all
     * @return array
     */
    public function listEndpoints(?string $apiId = null): array {
        $config = $this->loadConfig();
        $result = [];
        
        foreach ($config['apis'] as $aid => $api) {
            $aid = (string) $aid; // digits alone are a number once PHP has them as a key
            if ($apiId !== null && $aid !== $apiId) {
                continue;
            }
            
            foreach ($api['endpoints'] as $endpoint) {
                $result[] = array_merge($endpoint, [
                    'apiId' => $aid,
                    'apiName' => $api['name'],
                    'fullUrl' => $api['baseUrl'] . $endpoint['path']
                ]);
            }
        }
        
        return $result;
    }
    
    /**
     * Get a specific endpoint by ID
     * @param string $endpointId
     * @param string|null $apiId Optional API filter (faster lookup)
     * @return array|null Endpoint with apiId added, or null
     */
    public function getEndpoint(string $endpointId, ?string $apiId = null): ?array {
        return qs_api_get_endpoint($endpointId, $apiId, dirname(dirname($this->configPath)));
    }
    
    /**
     * Find endpoints by ID (could be duplicates across APIs)
     * @param string $endpointId
     * @return array All matching endpoints
     */
    public function findEndpoints(string $endpointId): array {
        $config = $this->loadConfig();
        $results = [];
        
        foreach ($config['apis'] as $aid => $api) {
            foreach ($api['endpoints'] as $endpoint) {
                if ($endpoint['id'] === $endpointId) {
                    $results[] = array_merge($endpoint, [
                        'apiId' => (string) $aid,
                        'apiName' => $api['name'],
                        'baseUrl' => $api['baseUrl'],
                        'fullUrl' => $api['baseUrl'] . $endpoint['path']
                    ]);
                }
            }
        }
        
        return $results;
    }
    
    // =========================================================================
    //                          VALIDATION
    // =========================================================================
    
    /**
     * The first field sent in another shape than the one it is read in, as a sentence, or null.
     * Asked before anything is read out of them: a list where a text is meant is the sender's
     * mistake, and says so, rather than an error of the server's.
     */
    private function shapeProblem(array $fields): ?string {
        $texts = static fn (array $of, array $names): ?string => array_values(array_filter($names,
            static fn (string $name): bool => isset($of[$name]) && !is_string($of[$name])))[0] ?? null;
        $wrong = $texts($fields, ['name', 'description', 'baseUrl', 'deleteEndpoint']);
        if ($wrong !== null) {
            return "'$wrong' must be text";
        }
        foreach (['auth', 'addEndpoint', 'editEndpoint', 'renameEndpoint'] as $name) {
            if (isset($fields[$name]) && !is_array($fields[$name])) {
                return "'$name' must be an object";
            }
        }
        foreach (['editEndpoint' => ['id'], 'renameEndpoint' => ['from', 'to']] as $name => $inside) {
            $wrong = $texts($fields[$name] ?? [], $inside);
            if ($wrong !== null) {
                return "'$name.$wrong' must be text";
            }
            if (isset($fields[$name]['updates']) && !is_array($fields[$name]['updates'])) {
                return "'$name.updates' must be an object";
            }
        }
        return null;
    }

    /**
     * Validate auth configuration
     *
     * ⚠ This is the AUTHOR'S API's auth, never QuickSite's own session.
     *
     * @param array $auth
     * @return array ['valid' => bool, 'error' => string|null]
     */
    private function validateAuth(array $auth): array {
        $type = $auth['type'] ?? null;

        if (!is_string($type) || !in_array($type, $this->validAuthTypes, true)) {
            return [
                'valid' => false,
                'error' => 'Invalid auth type. Must be one of: ' . implode(', ', $this->validAuthTypes)
            ];
        }

        // Where a type takes its token from (QS_API_TOKEN_LOCATIONS): a pair nothing
        // reads is refused, or it would save and send nothing, silently. 'cookie'
        // delegates to the browser and 'none' is obvious: neither takes a source.
        $locations = QS_API_TOKEN_LOCATIONS[$type] ?? [];
        if ($locations === [] && !empty($auth['tokenSource'])) {
            return [
                'valid' => false,
                'error' => "Auth type '$type' takes no tokenSource"
            ];
        }
        if ($locations !== [] && empty($auth['tokenSource'])) {
            return [
                'valid' => false,
                'error' => "Auth type '$type' requires tokenSource"
            ];
        }

        // Validate tokenSource format (prefix:key)
        if ($locations !== []) {
            $parts = is_string($auth['tokenSource']) ? explode(':', $auth['tokenSource'], 2) : [];

            if (count($parts) !== 2 || !in_array($parts[0], $locations, true) || $parts[1] === '') {
                return [
                    'valid' => false,
                    'error' => "Invalid tokenSource for auth type '$type'. Use: " . implode(' or ', array_map(
                        static fn(string $l): string => $l === 'header' ? 'header:headerName' : "$l:key",
                        $locations
                    ))
                ];
            }
            // A header name is sent verbatim in a request header, so it is held to
            // RFC 7230's token rule.
            if ($parts[0] === 'header' && !qs_http_header_name_is_token($parts[1])) {
                return [
                    'valid' => false,
                    'error' => "Invalid tokenSource header name. A header name is letters, digits and ! # $ % & ' * + - . ^ _ ` | ~ (RFC 7230), e.g. header:X-API-Key"
                ];
            }
        }

        // CSRF double-submit (optional, cookie auth only). The author's server
        // sets a readable cookie; every request echoes it back in a header.
        // Restricted to 'cookie' because that is the only auth shape where the
        // browser sends a credential the page did not choose — the other types
        // put the credential in a header the caller controls, which a
        // cross-site page cannot forge in the first place.
        if (isset($auth['csrf']) && $auth['csrf'] !== null && $auth['csrf'] !== []) {
            if ($type !== 'cookie') {
                return [
                    'valid' => false,
                    'error' => "CSRF config is only supported for auth type 'cookie'"
                ];
            }
            if (!is_array($auth['csrf'])) {
                return [
                    'valid' => false,
                    'error' => 'Invalid csrf config. Use: {"from": "cookie:NAME", "to": "header:NAME"}'
                ];
            }
            $from = $auth['csrf']['from'] ?? '';
            $to   = $auth['csrf']['to']   ?? '';
            // A header name is echoed verbatim into a request header, so it is
            // held to RFC 7230's token grammar — a name carrying CR, LF or a
            // colon is a header-splitting payload, not a typo.
            if (!is_string($from) || !preg_match('/^cookie:[^\s;,=]+$/D', $from)
                || !is_string($to) || strpos($to, 'header:') !== 0 || !qs_http_header_name_is_token(substr($to, 7))) {
                return [
                    'valid' => false,
                    'error' => 'Invalid csrf config. Use: {"from": "cookie:XSRF-TOKEN", "to": "header:X-XSRF-TOKEN"}'
                ];
            }
            // This is the author's server's cookie, read by the name it was set under. A name
            // QuickSite's own cookies take (qs_cookie_name_is_reserved(): qs_ and qsp_, in any
            // letter case) is the engine's, and none is a CSRF token.
            if (qs_cookie_name_is_reserved(substr($from, 7))) {
                return [
                    'valid' => false,
                    'error' => 'Invalid csrf config: a cookie whose name starts with qs_ or qsp_ belongs to the engine.'
                ];
            }
        }

        // Refresh-token config (Tier 2). All four primary fields move
        // together — partial config is rejected so the runtime never
        // sees a half-wired refresh path. responseRefreshTokenPath is
        // truly optional (only set when the endpoint rotates).
        $refreshKeys = ['refreshEndpoint', 'refreshTokenSource', 'refreshTokenBodyField', 'responseTokenPath'];
        $refreshSet = array_filter($refreshKeys, fn($k) => !empty($auth[$k]));
        if (!empty($refreshSet)) {
            if ($type !== 'bearer') {
                return [
                    'valid' => false,
                    'error' => "Refresh config is only supported for auth type 'bearer'"
                ];
            }
            $missing = array_diff($refreshKeys, $refreshSet);
            if (!empty($missing)) {
                return [
                    'valid' => false,
                    'error' => 'Refresh config requires all of: ' . implode(', ', $refreshKeys) . '. Missing: ' . implode(', ', $missing)
                ];
            }
            if (!is_string($auth['refreshEndpoint']) || !preg_match('/^@[a-zA-Z0-9_-]+\/[a-zA-Z0-9_-]+$/D', $auth['refreshEndpoint'])) {
                return [
                    'valid' => false,
                    'error' => "Invalid refreshEndpoint format. Use: @apiId/endpointId"
                ];
            }
            // Refresh token storage: restricted to browser stores. 'header'
            // is for sent-on-every-request keys, not stored values.
            $refreshStoragePrefixes = ['localStorage', 'sessionStorage'];
            $rParts = is_string($auth['refreshTokenSource']) ? explode(':', $auth['refreshTokenSource'], 2) : [];
            if (count($rParts) !== 2 || !in_array($rParts[0], $refreshStoragePrefixes, true) || $rParts[1] === '') {
                return [
                    'valid' => false,
                    'error' => 'Invalid refreshTokenSource format. Use: localStorage:key or sessionStorage:key'
                ];
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Drop managed optional endpoint fields whose value is empty.
     *
     * The admin editor fully controls these fields and submits an empty
     * value ('' / [] / {}) to mean "cleared". Our storage convention is
     * "absent = default/none", so an empty value removes the key rather
     * than persisting an empty stub. Crucially this lets editEndpoint's
     * array_merge keep UNMANAGED fields (headers, responseBindings,
     * queryParams, created) while still allowing the editor to clear the
     * managed ones — previously impossible, since merge can't delete keys
     * and the frontend dropped empties as `undefined` (so a cleared
     * description / schema / endpoint-auth silently kept its old value).
     *
     * @param array $endpoint
     * @return array
     */
    private function normalizeEndpointOptionalFields(array $endpoint): array {
        // 'callableFrom' is managed (cleared via empty string in the
        // form to mean "go back to auto-derive"). Same handling as
        // other managed-optional fields.
        $managedOptional = ['description', 'auth', 'parameters', 'requestSchema', 'responseSchema', 'callableFrom'];
        foreach ($managedOptional as $field) {
            if (array_key_exists($field, $endpoint) && $this->isEmptyEndpointValue($endpoint[$field])) {
                unset($endpoint[$field]);
            }
        }
        // An endpoint's own auth object keeps the keys a runtime reads and no other, as the
        // API's does (qs_api_auth_known()).
        if (isset($endpoint['auth']) && is_array($endpoint['auth'])) {
            $endpoint['auth'] = qs_api_auth_known($endpoint['auth']);
        }
        return $endpoint;
    }

    /**
     * @param mixed $value
     * @return bool True when null, '', or an empty array/object.
     */
    private function isEmptyEndpointValue($value): bool {
        if ($value === null || $value === '') {
            return true;
        }
        if (is_array($value) && count($value) === 0) {
            return true;
        }
        return false;
    }

    /**
     * Validate endpoint definition
     * @param array $endpoint
     * @param mixed $apiAuth The auth of the API it belongs to, which its `headers` are checked against
     * @return array ['valid' => bool, 'error' => string|null]
     */
    private function validateEndpoint(array $endpoint, $apiAuth = []): array {
        // Required fields, each a text
        foreach (['id', 'name', 'path', 'method', 'description'] as $field) {
            if (isset($endpoint[$field]) && !is_string($endpoint[$field])) {
                return ['valid' => false, 'error' => "Endpoint $field must be text"];
            }
        }
        if (($endpoint['id'] ?? null) === '0') {
            return ['valid' => false, 'error' => 'Endpoint ID cannot be 0'];
        }
        if (empty($endpoint['id'])) {
            return ['valid' => false, 'error' => 'Endpoint ID is required'];
        }
        
        if (!preg_match('/^[a-z0-9][a-z0-9\-_]*$/iD', $endpoint['id'])) {
            return [
                'valid' => false,
                'error' => 'Invalid endpoint ID format. Use alphanumeric, dashes, underscores.'
            ];
        }
        
        if (empty($endpoint['name'])) {
            return ['valid' => false, 'error' => 'Endpoint name is required'];
        }
        
        if (empty($endpoint['path'])) {
            return ['valid' => false, 'error' => 'Endpoint path is required'];
        }
        
        // Path must start with /
        if (!is_string($endpoint['path']) || $endpoint['path'][0] !== '/') {
            return ['valid' => false, 'error' => 'Endpoint path must start with /'];
        }

        // ...and hold only what a URL's path and query may hold (RFC 3986), and
        // what the placeholder substitution (qs_api_substitute_path) expects: no
        // whitespace or control character, which it would carry into the URL, and
        // anything else outside the set written as a %XX escape.
        if (!preg_match('~^/(?:[A-Za-z0-9\-._\~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*$~D', $endpoint['path'])) {
            return ['valid' => false, 'error' => "Endpoint path may hold only letters, digits, - . _ ~ ! $ & ' ( ) * + , ; = : @ / ? and %XX escapes"];
        }
        
        if (empty($endpoint['method'])) {
            return ['valid' => false, 'error' => 'Endpoint method is required'];
        }
        
        $method = strtoupper($endpoint['method']);
        if (!in_array($method, $this->validMethods)) {
            return [
                'valid' => false,
                'error' => 'Invalid method. Must be one of: ' . implode(', ', $this->validMethods)
            ];
        }

        // Validate callableFrom — optional; when
        // present, must be one of client/server/both. Absent = auto-
        // derived at read time from auth type.
        if (isset($endpoint['callableFrom'])
            && !in_array($endpoint['callableFrom'], self::VALID_CALLABLE_FROM, true)) {
            return [
                'valid' => false,
                'error' => 'Invalid callableFrom. Must be one of: ' . implode(', ', self::VALID_CALLABLE_FROM) . ' (or omit for auto-derive).'
            ];
        }

        // Validate `auth`: optional; a word (QS_API_ENDPOINT_AUTH_WORDS) or an auth object.
        // Anything else would go out meaning nothing.
        $endpointAuth = $endpoint['auth'] ?? null;
        if (is_array($endpointAuth) && $endpointAuth !== []) {
            $authValidation = $this->validateAuth($endpointAuth);
            if (!$authValidation['valid']) {
                return ['valid' => false, 'error' => 'Invalid endpoint auth: ' . $authValidation['error']];
            }
        } elseif ($endpointAuth !== null && $endpointAuth !== '' && $endpointAuth !== []
            && !in_array($endpointAuth, QS_API_ENDPOINT_AUTH_WORDS, true)) {
            return [
                'valid' => false,
                'error' => 'Invalid endpoint auth. Must be one of: ' . implode(', ', QS_API_ENDPOINT_AUTH_WORDS) . ', or an auth object (or omit to inherit).'
            ];
        }

        // Validate `headers`: this writer is checked here, and every other way a registry
        // arrives where a request is built.
        $headerProblem = qs_api_header_map_problem(
            $endpoint['headers'] ?? null,
            qs_api_effective_auth($apiAuth, $endpointAuth) ?? []
        );
        if ($headerProblem !== null) {
            return ['valid' => false, 'error' => $headerProblem];
        }

        $bindingProblem = $this->responseBindingProblem($endpoint['responseBindings'] ?? null);
        if ($bindingProblem !== null) {
            return ['valid' => false, 'error' => $bindingProblem];
        }

        // Validate `parameters` shape + cross-check against :placeholders in path
        $paramValidation = $this->validateParameters($endpoint);
        if (!$paramValidation['valid']) {
            return $paramValidation;
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * The first response binding whose `attribute` a binding may not write, as an
     * author reads it, or null. Every write of an endpoint is validated here, so
     * this is every write of its bindings that goes through this class.
     *
     * A scalar binding (no renderMode, or one qs.js does not read as a list or a
     * count) sets its `attribute` in the browser with a value from the response:
     * the name is held to what an author could write in a page, by the binding
     * rule (qs_binding_attribute_refusal(), the runtime's verdict). Its selector
     * can reach any element of the page, so no tag is known here: an iframe's
     * `src`, and a meta's `content` and `http-equiv`, stay the runtime's to
     * refuse. Like `headers`, the field is otherwise
     * kept as it is sent.
     *
     * @param mixed $bindings the endpoint's `responseBindings`
     */
    private function responseBindingProblem($bindings): ?string {
        if (!is_array($bindings)) {
            return null;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
        foreach (array_values($bindings) as $i => $binding) {
            if (!is_array($binding) || in_array($binding['renderMode'] ?? null, ['list', 'componentList', 'count'], true)) {
                continue;
            }
            // What qs.js reads as no attribute: the binding writes text instead.
            $attribute = $binding['attribute'] ?? null;
            if ($attribute === null || $attribute === '' || $attribute === false || $attribute === 0 || $attribute === 0.0) {
                continue;
            }
            $which = 'Response binding ' . ($i + 1);
            if (!is_string($attribute)) {
                return "{$which}: its attribute must be text, the name of an attribute such as src or href.";
            }
            $refusal = qs_binding_attribute_refusal($attribute);
            if ($refusal !== null) {
                return "{$which} cannot write the attribute '{$attribute}': {$refusal}";
            }
        }
        return null;
    }

    /**
     * Validate the optional `parameters` array on an endpoint and ensure
     * every :placeholder in `path` is declared.
     *
     * Each parameter is { name, type?, required?, description? } where:
     *  - name: required, must match /^[a-zA-Z][a-zA-Z0-9_]*$/
     *  - type: optional, one of string|number|integer|boolean
     *  - required, description: optional, free-form (boolean / string)
     *
     * Path placeholders use the `:name` syntax. Every placeholder must
     * appear in `parameters`, otherwise the user has a hole in their
     * runtime URL builder.
     *
     * @param array $endpoint
     * @return array ['valid' => bool, 'error' => string|null]
     */
    private function validateParameters(array $endpoint): array {
        $declared = [];
        $validTypes = ['string', 'number', 'integer', 'boolean'];

        if (isset($endpoint['parameters'])) {
            if (!is_array($endpoint['parameters'])) {
                return ['valid' => false, 'error' => "'parameters' must be an array"];
            }
            foreach ($endpoint['parameters'] as $idx => $p) {
                if (!is_array($p)) {
                    return ['valid' => false, 'error' => "Parameter at index $idx must be an object"];
                }
                $name = $p['name'] ?? '';
                if (!is_string($name) || $name === '') {
                    return ['valid' => false, 'error' => "Parameter at index $idx is missing 'name'"];
                }
                if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $name)) {
                    return [
                        'valid' => false,
                        'error' => "Invalid parameter name '$name'. Use letters, digits, underscores; must start with a letter."
                    ];
                }
                if (in_array($name, $declared, true)) {
                    return ['valid' => false, 'error' => "Duplicate parameter name '$name'"];
                }
                if (isset($p['type']) && !in_array($p['type'], $validTypes, true)) {
                    return [
                        'valid' => false,
                        'error' => "Invalid type '{$p['type']}' for parameter '$name'. Must be one of: " . implode(', ', $validTypes)
                    ];
                }
                $declared[] = $name;
            }
        }

        // Every :placeholder in path must be declared
        if (preg_match_all('/:([a-zA-Z][a-zA-Z0-9_]*)/', $endpoint['path'], $matches)) {
            foreach ($matches[1] as $placeholder) {
                if (!in_array($placeholder, $declared, true)) {
                    return [
                        'valid' => false,
                        'error' => "Path placeholder ':$placeholder' is not declared in 'parameters'. Add a parameter named '$placeholder' to use it in the path."
                    ];
                }
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Get valid HTTP methods
     * @return array
     */
    public function getValidMethods(): array {
        return $this->validMethods;
    }
    
    /**
     * Every count-sentence translation key that does not resolve, and where.
     *
     * Sangio's rule, applied at the one moment it can still help: nothing
     * happens silently. A count binding names three translation keys, and a key
     * that resolves nowhere renders the literal `{translation missing: …}` on
     * the visitor's page — the feature looks broken rather than misconfigured,
     * and the author finds out from the live site.
     *
     * A WARNING, NOT A REFUSAL. Authoring order is legitimately
     * binding-then-key as often as the reverse, and a save that is refused
     * because a key does not exist yet would be worse than the silence it
     * replaces.
     *
     * Checked against EVERY language the project declares, because that is
     * where the interesting miss lives: a key added in `en` and forgotten in
     * `fr` looks perfectly fine until someone visits `/fr/`.
     *
     * @return array<int,array{api:string,endpoint:string,slot:string,key:string,missingIn:string[]}>
     */
    public function countKeyWarnings(): array {
        $config = $this->loadConfig();

        $used = [];   // key => [ [api, endpoint, slot], ... ]  (qs_api_count_sentence_keys(), the one reader)
        foreach (qs_api_count_sentence_keys($config) as $place) {
            $used[$place['key']][] = [$place['api'], $place['endpoint'], $place['slot']];
        }
        if (empty($used)) {
            return [];
        }

        $tables = $this->translationTables();
        $out = [];
        foreach ($used as $key => $sites) {
            $missingIn = [];
            foreach ($tables as $lang => $table) {
                if (!self::keyResolves($table, (string) $key)) {
                    $missingIn[] = $lang;
                }
            }
            if (empty($missingIn)) {
                continue;
            }
            foreach ($sites as $site) {
                $out[] = [
                    'api'       => $site[0],
                    'endpoint'  => $site[1],
                    'slot'      => $site[2],
                    'key'       => (string) $key,
                    'missingIn' => $missingIn,
                ];
            }
        }
        return $out;
    }

    /**
     * This project's translation tables, keyed by language code.
     *
     * Falls back to `default.json` under the code `default`, which is the file
     * a mono-language project actually serves.
     *
     * @return array<string,array>
     */
    private function translationTables(): array {
        $dir = $this->basePath . '/translate';
        $langs = qs_project_languages();
        if (empty($langs)) {
            $langs = ['default'];
        }

        $tables = [];
        foreach ($langs as $lang) {
            $file = $dir . '/' . $lang . '.json';
            if (!is_file($file)) {
                $file = $dir . '/default.json';
            }
            $decoded = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
            $tables[$lang] = is_array($decoded) ? $decoded : [];
        }
        return $tables;
    }

    /**
     * Whether a dot-path names a usable string in one translation table.
     *
     * Same three rejections Translator::translate() makes at render time —
     * absent, non-scalar (a branch, not a leaf) and empty — so the warning
     * agrees with what the visitor would actually see.
     */
    private static function keyResolves(array $table, string $key): bool {
        $current = $table;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($current) || !isset($current[$segment])) {
                return false;
            }
            $current = $current[$segment];
        }
        return is_scalar($current) && (string) $current !== '';
    }

    /**
     * Get valid auth types
     * @return array
     */
    public function getValidAuthTypes(): array {
        return $this->validAuthTypes;
    }
    
    /**
     * Compile API config to JavaScript
     * 
     * Generates a JS file that exposes API configs as window.QS_API_ENDPOINTS
     * This is used during build to create the runtime config.
     * 
     * @return string JavaScript code
     */
    public function compileToJs(): string {
        $config = $this->loadConfig();
        
        // If no APIs defined, return minimal config
        if (empty($config['apis'])) {
            return "/**\n * QuickSite API Endpoints (qs-api-config.js)\n * No APIs configured.\n */\nwindow.QS_API_ENDPOINTS = {};\n";
        }
        
        // Build the config object for JS
        // Only include necessary runtime fields (exclude sensitive data)
        $jsConfig = [];
        
        foreach ($config['apis'] as $apiId => $api) {
            $apiEndpoints = [];

            // Convert endpoints to keyed object for quick lookup
            if (!empty($api['endpoints'])) {
                foreach ($api['endpoints'] as $endpoint) {
                    $endpointId = $endpoint['id'] ?? null;
                    if (!$endpointId) continue;

                    // callableFrom filter. Endpoints
                    // whose effective callableFrom is 'server' never reach
                    // the client config (would either leak a secret-keyed
                    // endpoint's path OR mislead QS.fetch into thinking
                    // the endpoint is callable from the browser). The data
                    // resolver reads the raw config server-side and respects
                    // the same marker — so server-only endpoints stay reachable
                    // server-side without ever appearing here.
                    if (self::effectiveCallableFrom($api, $endpoint) === 'server') {
                        continue;
                    }

                    $apiEndpoints[$endpointId] = [
                        'id' => $endpointId,
                        'name' => $endpoint['name'] ?? $endpointId,
                        'path' => $endpoint['path'] ?? '/',
                        'method' => $endpoint['method'] ?? 'GET',
                        'description' => $endpoint['description'] ?? ''
                    ];

                    // An endpoint whose own `auth` differs from its API's carries it, so the
                    // browser sends what the server sends. A value that means nothing sends
                    // nothing here, as the server refuses to call it.
                    // Of each auth object, only the keys a runtime reads go into this script
                    // (qs_api_auth_known()): any visitor reads it, and a registry that arrived by
                    // import or by hand may hold others.
                    $apiAuthHere = qs_api_auth_known($api['auth'] ?? ['type' => 'none']);
                    $ownAuth = qs_api_auth_known(qs_api_effective_auth($api['auth'] ?? ['type' => 'none'], $endpoint['auth'] ?? null) ?? ['type' => 'none']);
                    if ($ownAuth !== $apiAuthHere) {
                        $apiEndpoints[$endpointId]['auth'] = $ownAuth;
                    }

                    // Include schema if defined (for visual editor hints)
                    if (!empty($endpoint['requestSchema'])) {
                        $apiEndpoints[$endpointId]['requestSchema'] = $endpoint['requestSchema'];
                    }
                    if (!empty($endpoint['responseSchema'])) {
                        $apiEndpoints[$endpointId]['responseSchema'] = $endpoint['responseSchema'];
                    }
                    // Response bindings, verbatim — including a count-sentence
                    // binding's zeroKey / oneKey / manyKey.
                    //
                    // ⚠ NOTHING LANGUAGE-DEPENDENT MAY BE RESOLVED HERE. This
                    // file is written once per project, not once per language,
                    // so a string resolved at compile time is served to every
                    // visitor in whatever language happened to be loaded when
                    // the write ran. The keys stay keys; the page resolves them
                    // for its own language and hands the sentences over as
                    // window.QS_COUNT_STRINGS (qs_api_count_strings() in
                    // apiRegistry.php, emitted by runtimeHandoff.php).
                    if (!empty($endpoint['responseBindings'])) {
                        $apiEndpoints[$endpointId]['responseBindings'] = $endpoint['responseBindings'];
                    }
                    // Include parameters so QS.fetch can substitute :placeholders
                    // and route remaining params to query string (Step 2 wiring).
                    if (!empty($endpoint['parameters'])) {
                        $apiEndpoints[$endpointId]['parameters'] = $endpoint['parameters'];
                    }
                }
            }

            // If EVERY endpoint of this API is server-only, the API's
            // auth config + baseUrl have no client-side purpose and
            // shouldn't be emitted. Skip the API entry entirely.
            if (empty($apiEndpoints)) {
                continue;
            }

            $jsConfig[$apiId] = [
                'name' => $api['name'] ?? $apiId,
                'baseUrl' => $api['baseUrl'] ?? '',
                'auth' => qs_api_auth_known($api['auth'] ?? ['type' => 'none']),
                'endpoints' => $apiEndpoints
            ];
        }

        // If every API ended up filtered (all endpoints server-only),
        // emit the same "{}" shape the no-APIs-configured early-return
        // above uses — empty PHP array would JSON-encode as "[]"
        // (an empty array literal), which is technically valid JS but
        // breaks the contract clients rely on
        // (window.QS_API_ENDPOINTS is always an object keyed by apiId).
        if (empty($jsConfig)) {
            return "/**\n * QuickSite API Endpoints (qs-api-config.js)\n * All endpoints are server-only (callableFrom='server'). No client-side config.\n */\nwindow.QS_API_ENDPOINTS = {};\n";
        }

        $jsonConfig = json_encode($jsConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        
        $js = "/**\n";
        $js .= " * QuickSite API Endpoints (qs-api-config.js)\n";
        $js .= " * Auto-generated during build - DO NOT EDIT\n";
        $js .= " * Generated: " . date('Y-m-d H:i:s') . "\n";
        $js .= " */\n";
        $js .= "window.QS_API_ENDPOINTS = " . $jsonConfig . ";\n";

        return $js;
    }

    // No transformBindingsForCompile(): resolving a count-sentence binding's
    // translation keys into zeroStr / oneStr / manyStr and deleting the keys at
    // COMPILE time would write them into a file that has no language. See the
    // note at the responseBindings passthrough above.

    /**
     * Write compiled JS to a file
     * 
     * @param string $outputPath Full path to output file
     * @return bool Success
     */
    public function writeCompiledJs(string $outputPath): bool {
        $js = $this->compileToJs();
        $dir = dirname($outputPath);
        
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        
        return qs_write_file_whole($outputPath, $js, false);
    }
}
