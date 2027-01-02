<?php
/**
 * testApiEndpoint - Test an external API endpoint with sample data
 * 
 * @method POST
 * @url /management/testApiEndpoint
 * @auth required
 * @permission api.manage
 * 
 * Body (JSON): {
 *     "endpointId": "contact-submit",    // Required: Endpoint to test
 *     "apiId": "main-backend",           // Optional: API filter (required if duplicate IDs exist)
 *     "testData": { ... },               // Optional: Request body for POST/PUT/PATCH
 *     "queryParams": { ... },            // Optional: Query parameters for GET
 *     "headers": { ... },                // Optional: Additional headers
 *     "authToken": "...",                // Optional: the credential of this test alone
 *     "origin": "https://api.example.com", // Optional: the address an API key typed as authToken is for
 *     "timeout": 30                      // Optional: Request timeout in seconds, 1 to 60 (default: 30)
 * }
 * 
 * Makes an actual HTTP request to the external API endpoint.
 * Returns the response status, headers, and body. The request it reports shows the
 * credential it sent masked, and every extra header's value masked with it; the
 * response shows it masked too, where the server repeats it.
 *
 * AN ENDPOINT THAT ASKS FOR AN API KEY is called with the key a real call sends: the
 * project's preview key, read by the same function, so for the server it was saved for
 * and no other (qs_api_key_for()); `authToken` takes its place for one test, and goes to
 * the server its sender names in `origin`, else to that of the API's address, and to no
 * other. With neither, nothing is sent and the answer says why. Whoever may test an API so uses a
 * key they cannot read: a page's resolver already does, for whoever may write one, and
 * what is asked of that server is the registry's to say either way.
 *
 * `authToken`, `headers` and `testData` are secret parameters (secretParameters.php):
 * they are read from the body alone, a request that carries one in its address is
 * refused before this command runs, and the command log records none of them.
 * 
 * ⚠️ Security: This endpoint makes server-side requests to external URLs.
 * Only registered endpoints can be tested - no arbitrary URLs allowed.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ApiEndpointManager.php';
require_once SECURE_FOLDER_PATH . '/src/classes/OutboundUrlPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';

/** The longest a test call may wait, in seconds. The help entry states the value. */
const QS_API_TEST_TIMEOUT_MAX = 60;

/**
 * Command function for internal execution
 *
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_testApiEndpoint(#[\SensitiveParameter] array $params = [], array $urlParams = []): ApiResponse {
    $endpointId = $params['endpointId'] ?? null;
    $apiId = $params['apiId'] ?? null;
    $testData = $params['testData'] ?? null;
    $queryParams = $params['queryParams'] ?? [];
    $pathParams = $params['pathParams'] ?? [];  // Step 1: substitute :placeholders
    $extraHeaders = $params['headers'] ?? [];
    $authToken = $params['authToken'] ?? null;
    $timeout = $params['timeout'] ?? 30;
    
    if (!$endpointId || !is_string($endpointId)) {
        return ApiResponse::create(400, 'api.error.missing_parameter')
            ->withMessage('Missing "endpointId" parameter');
    }
    if ($apiId !== null && !is_string($apiId)) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage('apiId must be text: the id of an API.');
    }
    if (!is_array($queryParams) || !is_array($pathParams)) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage('queryParams and pathParams are objects: a value by its name.');
    }

    // Curl reads a timeout of 0 as no limit at all, and (int) reads text as 0, so anything
    // but a whole number in range is refused before anything is sent.
    if (!(is_int($timeout) || (is_string($timeout) && ctype_digit($timeout)))
        || (int) $timeout < 1 || (int) $timeout > QS_API_TEST_TIMEOUT_MAX) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage('timeout is a whole number of seconds from 1 to ' . QS_API_TEST_TIMEOUT_MAX . '.');
    }
    
    // Get endpoint from registry
    $manager = new ApiEndpointManager();
    $endpoint = $manager->getEndpoint($endpointId, $apiId);
    
    if (!$endpoint) {
        $msg = $apiId 
            ? "Endpoint '$endpointId' not found in API '$apiId'"
            : "Endpoint '$endpointId' not found";
        return ApiResponse::create(404, 'api.error.not_found')
            ->withMessage($msg);
    }
    
    // Check for duplicates
    if (!$apiId) {
        $duplicates = $manager->findEndpoints($endpointId);
        if (count($duplicates) > 1) {
            return ApiResponse::create(400, 'api.error.invalid_parameter')
                ->withMessage("Endpoint ID '$endpointId' exists in multiple APIs. Specify 'apiId' parameter.")
                ->withData([
                    'duplicateApis' => array_map(fn($e) => $e['apiId'], $duplicates)
                ]);
        }
    }
    
    // Build URL — substitute :placeholders from pathParams first.
    //
    // Shared with QS.fetch and the server-side resolver through
    // qs_api_substitute_path(): an omitted OPTIONAL placeholder is removed
    // (with its label, for the key/value path-pair convention) so the request
    // is valid, while a REQUIRED one is left literal here on purpose — this is
    // a test panel, and seeing `:nameContains` in the URL it reports is how the
    // omission surfaces. The names are reported alongside, so the response says
    // it rather than only showing it.
    if (!qs_api_path_ok($endpoint['path'] ?? null)) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage("Endpoint '$endpointId' is not called: its path must begin with a slash.");
    }
    $substitution = qs_api_substitute_path(
        (string) ($endpoint['path'] ?? ''),
        $pathParams,
        $endpoint['parameters'] ?? []
    );
    $url = rtrim((string) ($endpoint['baseUrl'] ?? ''), '/') . $substitution['path'];
    $missingRequiredPathParams = $substitution['missingRequired'];

    // Add query params for GET requests
    if (!empty($queryParams)) {
        $url .= (strpos($url, '?') !== false ? '&' : '?') . http_build_query($queryParams);
    }

    // SSRF guard: the endpoint baseUrl + path/query params
    // are author-controlled, so validate the FINAL url before fetching — block
    // non-http(s) schemes and loopback/private/metadata addresses, and pin the
    // resolved IP so DNS can't rebind. Redirects are not followed (below).
    $ssrf = OutboundUrlPolicy::check($url);
    if (!$ssrf['ok']) {
        return ApiResponse::create(400, 'api.error.blocked_url')
            ->withMessage('Endpoint URL blocked by SSRF policy: ' . $ssrf['error'])
            ->withData(['url' => $url]);
    }

    // Build headers
    $headers = [];
    // The same headers as the answer reports them: a credential is masked, because the
    // answer goes on to a screen and into whatever a client keeps of it.
    $maskedHeaders = [];
    
    // Add Content-Type for requests with body
    $method = qs_api_method($endpoint['method'] ?? null);
    if ($method === null) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage("Endpoint '$endpointId' is not called: its method is none of " . implode(', ', QS_API_METHODS) . '.');
    }
    if (in_array($method, ['POST', 'PUT', 'PATCH']) && $testData !== null) {
        $headers['Content-Type'] = 'application/json';
    }
    
    // What this endpoint's own `auth` means, as a real call reads it.
    $auth = qs_api_effective_auth(($endpoint['apiAuth'] ?? []) ?: ['type' => 'none'], $endpoint['auth'] ?? null);
    if ($auth === null) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage("Invalid auth on endpoint '$endpointId': it is inherit, none, required or an auth object.");
    }

    // The credential of this test: the one typed for it, else, for an API key, the project's own.
    $authType = $auth['type'] ?? 'none';
    // Every value below is sent verbatim, so it is checked as a real call checks it.
    if ($authType !== 'none' && $authToken && (!is_string($authToken) || !qs_http_header_value_is_safe($authToken))) {
        return ApiResponse::create(400, 'api.error.invalid_parameter')
            ->withMessage('authToken must be text with no line break or NUL.');
    }
    // What was sent as a credential, header value whole: an answer that repeats it is masked.
    $credential = null;
    // Where the API key of this test came from: 'typed' or 'stored'.
    $keyFrom = null;
    if ($authType === 'apiKey') {
        $tokenSource = $auth['tokenSource'] ?? null;
        $headerName = is_string($tokenSource) && strpos($tokenSource, 'header:') === 0 ? substr($tokenSource, 7) : '';
        if (!qs_http_header_name_is_token($headerName)) {
            return ApiResponse::create(400, 'api.error.invalid_parameter')
                ->withMessage("Invalid header name in the tokenSource of API '{$endpoint['apiId']}': it is header:<name>.");
        }
        $keyFrom = $authToken ? 'typed' : 'stored';
        $credential = $authToken ?: null;
        if ($credential !== null) {
            // The server a typed key is for: the one its sender names, the page's, else the API's own.
            $for = isset($params['origin']) ? (is_string($params['origin']) ? qs_url_origin($params['origin']) : null) : qs_api_own_origin($endpoint);
            $origin = qs_url_origin($url);
            $problem = qs_api_key_origin_problem($origin) ?? ($origin === $for ? null : 'address_changed');
            if ($problem !== null) {
                return ApiResponse::create(400, 'api.error.no_key')
                    ->withMessage(($problem === 'address_changed'
                        ? "The key typed for this test is for " . ($for ?? 'an address that names no server plainly') . ", and the test goes to $origin."
                        : ($origin === null ? 'The address of this test does not name one server plainly.' : "This test goes to $origin, which is not https: the key would travel in clear."))
                        . ' Nothing was sent.')
                    ->withData(['apiId' => $endpoint['apiId'], 'reason' => $problem, 'origin' => $origin, 'saved_for' => $for]);
            }
        } else {
            $found = qs_api_key_for((string) $endpoint['apiId'], $url);
            // A file of keys the server does not let PHP read is no fault of the key's.
            if (($found['code'] ?? null) === 'unreadable' && qs_api_keys_read($why) === null && $why === 'closed') {
                return qs_project_key_file_refusal(QS_API_KEY_FILE, $why);
            }
            if ($found['key'] === null) {
                return ApiResponse::create(400, 'api.error.no_key')
                    ->withMessage($found['error'] . ' Nothing was sent.')
                    ->withData([
                        'apiId' => $endpoint['apiId'],
                        'reason' => $found['code'],
                        'origin' => $found['origin'],
                        'saved_for' => $found['saved_for'],
                    ]);
            }
            $credential = $found['key'];
        }
        $headers[$headerName] = $credential;
        $maskedHeaders[$headerName] = '***';
    } elseif ($authType === 'bearer' && $authToken) {
        $credential = $headers['Authorization'] = 'Bearer ' . $authToken;
        $maskedHeaders['Authorization'] = 'Bearer ***';
    } elseif ($authType === 'basic' && $authToken) {
        $credential = $headers['Authorization'] = 'Basic ' . base64_encode($authToken);
        $maskedHeaders['Authorization'] = 'Basic ***';
    }
    // A bearer, basic or cookie endpoint with no token typed is called without one: its credential is
    // a visitor's, and the server's own refusal is what the author wants to see.

    // Add the endpoint's own headers and the request's, each held to the rule a real call is held to.
    // A header the request itself adds may carry a key (it is a secret parameter of this command,
    // secretParameters.php): the answer shows that it was sent, never what it held. The endpoint's
    // own headers are the registry's, which holds no credential, and are shown as they are.
    foreach ([[$endpoint['headers'] ?? null, false], [$extraHeaders, true]] as [$map, $fromRequest]) {
        $headerProblem = qs_api_header_map_problem($map, $auth);
        if ($headerProblem !== null) {
            return ApiResponse::create(400, 'api.error.invalid_parameter')
                ->withMessage($headerProblem);
        }
        foreach ($map ?? [] as $key => $value) {
            $headers[$key] = $value;
            if ($fromRequest) {
                $maskedHeaders[$key] = '***';
            }
        }
    }

    // Make the request
    $startTime = microtime(true);
    
    try {
        $ch = curl_init();
        
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // SSRF: never chase a redirect into an internal host
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => (int)$timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADER => true,
        ]);

        // Pin the validated IP so curl connects to exactly what was checked.
        if (!empty($ssrf['resolve'])) {
            curl_setopt($ch, CURLOPT_RESOLVE, $ssrf['resolve']);
        }

        // Set headers
        if (!empty($headers)) {
            $headerLines = [];
            foreach ($headers as $key => $value) {
                $headerLines[] = "$key: $value";
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        }
        
        // Set body for POST/PUT/PATCH
        if (in_array($method, ['POST', 'PUT', 'PATCH']) && $testData !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($testData));
        }
        
        qs_project_door_leave(); // projectRestore.php: a restore never waits for another server
        $response = curl_exec($ch);
        $endTime = microtime(true);
        $duration = round(($endTime - $startTime) * 1000); // ms
        
        if ($response === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $verifyResult = (int) curl_getinfo($ch, CURLINFO_SSL_VERIFYRESULT);
            curl_close($ch);
            // A certificate failure is said in the outbound policy's words (tlsFailure()): curl's
            // own text for a list of authorities it cannot read names that file on the server.
            $error = OutboundUrlPolicy::tlsFailure($errno, $error, $verifyResult, (string) $ssrf['host']) ?? $error;

            return ApiResponse::create(502, 'api.error.external_request_failed')
                ->withMessage("Request failed: $error")
                ->withData([
                    'endpoint' => [
                        'id' => $endpointId,
                        'apiId' => $endpoint['apiId'],
                        'method' => $method,
                        'url' => $url
                    ],
                    'error' => $error,
                    'duration_ms' => $duration
                ]);
        }
        
        // Parse response
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        
        $responseHeaders = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        
        curl_close($ch);
        
        // Parse response headers
        $headerLines = explode("\r\n", trim($responseHeaders));
        $parsedHeaders = [];
        foreach ($headerLines as $line) {
            if (strpos($line, ':') !== false) {
                list($key, $value) = explode(':', $line, 2);
                $parsedHeaders[trim($key)] = trim($value);
            }
        }
        
        // Try to decode JSON response
        $decodedBody = json_decode($responseBody, true);
        $isJson = (json_last_error() === JSON_ERROR_NONE);
        $body = $isJson ? $decodedBody : $responseBody;

        // A server that repeats the headers it received would show the credential: it is masked, in the
        // answer's headers and in its body, before the answer goes anywhere.
        if ($credential !== null) {
            $parsedHeaders = qs_api_key_masked($parsedHeaders, $credential);
            $body = qs_api_key_masked($body, $credential);
        }
        
        // Determine success based on HTTP code
        $isSuccess = $httpCode >= 200 && $httpCode < 300;
        
        return ApiResponse::create(
            $isSuccess ? 200 : 200, // Always return 200 for test results
            $isSuccess ? 'operation.success' : 'operation.warning'
        )
            ->withMessage($isSuccess 
                ? "Endpoint test successful (HTTP $httpCode)" 
                : "Endpoint returned HTTP $httpCode")
            ->withData([
                'endpoint' => [
                    'id' => $endpointId,
                    'apiId' => $endpoint['apiId'],
                    'name' => $endpoint['name'],
                    'method' => $method,
                    'url' => $url
                ],
                'request' => [
                    'method' => $method,
                    'url' => $url,
                    'headers' => array_replace($headers, $maskedHeaders),
                    'body' => $testData
                ] + ($keyFrom === null ? [] : ['key' => $keyFrom]),
                'response' => [
                    'status' => $httpCode,
                    'headers' => $parsedHeaders,
                    'body' => $body,
                    'isJson' => $isJson,
                    'bodyLength' => strlen($responseBody)
                ],
                'timing' => [
                    'duration_ms' => $duration
                ],
                'success' => $isSuccess
            ]);
            
    } catch (Exception $e) {
        // What PHP itself wrote goes to the error log; the answer says it only on a development
        // installation (qs_safe_error_message()).
        require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php';
        return ApiResponse::create(500, 'api.error.internal_error')
            ->withMessage('Error testing endpoint: ' . qs_safe_error_message($e, 'testApiEndpoint'));
    }
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_testApiEndpoint($trimParams->params(), $trimParams->additionalParams())->send();
}
