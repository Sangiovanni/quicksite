<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * listApiEndpoints - List all API endpoints
 * 
 * @method GET
 * @url /management/listApiEndpoints
 * @url /management/listApiEndpoints/{apiId}
 * @auth required
 * @permission config.read
 * 
 * URL Parameters (optional):
 *     apiId - Filter endpoints by API group
 * 
 * Returns all registered API endpoints, grouped by API.
 * If apiId is provided, only returns endpoints for that API.
 *
 * Each API carries `keys`: whether a call to it sends an API key, and which of the
 * project's keys are saved for it and for which server (qs_api_keys_state()). Never a
 * key. The build key's state is told only to somebody who may set the project's API
 * keys, which `can_set_keys` says of this caller. When the file of keys cannot be read,
 * `keys_unreadable` says why, and no key is said to be saved or not.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ApiEndpointManager.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';

/**
 * Command function for internal execution
 * 
 * @param array $params Body parameters (unused)
 * @param array $urlParams URL segments - [0] = apiId (optional)
 * @return ApiResponse
 */
function __command_listApiEndpoints(array $params = [], array $urlParams = []): ApiResponse {
    // A non-string apiId would reach isset($apis[$apiId]) — "Cannot access offset of
    // type array". Both sources are normalised to string-or-null.
    $apiId = is_string($urlParams[0] ?? null) ? $urlParams[0] : qs_param_string($params, 'apiId');
    
    $manager = new ApiEndpointManager();
    
    // Get APIs
    $apis = $manager->listApis();
    
    // Filter by apiId if provided
    if ($apiId !== null) {
        if (!isset($apis[$apiId])) {
            return ApiResponse::create(404, 'api.error.not_found')
                ->withMessage("API '$apiId' not found");
        }
        $apis = [$apiId => $apis[$apiId]];
    }
    
    // Build response
    $keys = qs_api_keys_read($why);
    $keySets = qs_caller_api_key_sets();
    $apiList = [];
    $totalEndpoints = 0;
    $endpointsByMethod = [
        'GET' => 0,
        'POST' => 0,
        'PUT' => 0,
        'PATCH' => 0,
        'DELETE' => 0
    ];
    
    foreach ($apis as $aid => $api) {
        $endpointList = [];
        foreach ($api['endpoints'] as $endpoint) {
            $method = strtoupper($endpoint['method']);
            $endpointList[] = [
                'id' => $endpoint['id'],
                'name' => $endpoint['name'],
                'path' => $endpoint['path'],
                'method' => $method,
                'fullUrl' => $api['baseUrl'] . $endpoint['path'],
                'description' => $endpoint['description'] ?? null,
                'auth' => $endpoint['auth'] ?? null,
                'parameters' => $endpoint['parameters'] ?? [],
                'requestSchema' => $endpoint['requestSchema'] ?? null,
                'responseSchema' => $endpoint['responseSchema'] ?? null,
                'responseBindings' => $endpoint['responseBindings'] ?? [],
                'hasResponseBindings' => !empty($endpoint['responseBindings']),
                // Surface the effective callableFrom
                // (raw OR auto-derived from auth type) so
                // admin pickers like the resolver modal can filter out
                // endpoints they can't call. Computing the effective
                // value here means callers don't need to replicate the
                // auth-type → callableFrom auto-derive logic.
                'callableFrom' => ApiEndpointManager::effectiveCallableFrom($api, $endpoint),
            ];
            $totalEndpoints++;
            if (isset($endpointsByMethod[$method])) {
                $endpointsByMethod[$method]++;
            }
        }
        
        $apiList[] = [
            'apiId' => (string) $aid,
            'name' => $api['name'],
            'description' => $api['description'] ?? null,
            'baseUrl' => $api['baseUrl'],
            'auth' => $api['auth'] ?? ['type' => 'none'],
            'keys' => qs_api_keys_state((string) $aid, $api, $keys, $keySets),
            'endpointCount' => count($api['endpoints']),
            'endpoints' => $endpointList,
            'created' => $api['created'] ?? null,
            'updated' => $api['updated'] ?? null
        ];
    }
    
    // Sort APIs by name
    usort($apiList, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage($apiId 
            ? "Endpoints for API '$apiId' listed successfully" 
            : 'All API endpoints listed successfully')
        ->withData([
            'apis' => $apiList,
            'apiCount' => count($apiList),
            'totalEndpoints' => $totalEndpoints,
            'byMethod' => $endpointsByMethod,
            'can_set_keys' => qs_caller_may_set_api_keys()
        ] + qs_project_keys_unreadable($why));
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_listApiEndpoints($trimParams->params(), $trimParams->additionalParams())->send();
}
