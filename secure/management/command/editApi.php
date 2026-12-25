<?php
/**
 * editApi - Modify an existing API group or its endpoints
 * 
 * @method POST
 * @url /management/editApi
 * @auth required
 * @permission api.manage
 * 
 * Body (JSON): {
 *     "apiId": "main-backend",           // Required: API to edit
 *     
 *     // API-level updates (all optional):
 *     "name": "New API Name",
 *     "baseUrl": "https://new-api.example.com",
 *     "description": "Updated description",
 *     "auth": { "type": "bearer", "tokenSource": "localStorage:newToken" },
 *     
 *     // Endpoint operations (use ONE of these):
 *     "endpoints": [...],                // Full replacement of all endpoints
 *     "addEndpoint": { ... },            // Add a single endpoint
 *     "editEndpoint": { "id": "...", "updates": {...} },  // Edit endpoint (same id)
 *     "renameEndpoint": { "from": "...", "to": "...", "updates": {...} },  // Rename id + re-point references
 *     "deleteEndpoint": "endpoint-id"    // Delete endpoint by ID
 * }
 * 
 * Endpoint object structure:
 * {
 *     "id": "contact-submit",            // Required: Unique within API
 *     "name": "Submit Contact Form",     // Required: Display name
 *     "path": "/contact",                // Required: Path (appended to baseUrl)
 *     "method": "POST",                  // Required: GET, POST, PUT, PATCH, DELETE
 *     "description": "...",              // Optional
 *     "headers": { "X-Custom": "value" }, // Optional: Extra headers
 *     "requestSchema": { ... },          // Optional: Expected request body schema
 *     "responseSchema": { ... },         // Optional: Expected response schema
 *     "queryParams": [ ... ],            // Optional: For GET requests
 *     "responseBindings": [ ... ]        // Optional: DOM update mappings
 * }
 *
 * A response binding that writes an attribute names one an author could write
 * on a page: an event handler, srcdoc, a name starting data-consent- or a
 * malformed name is refused (400), by the rule qs.js holds every binding to in
 * the browser (qs_binding_attribute_refusal(), through ApiEndpointManager).
 *
 * Response data carries `countKeyWarnings`: every count-sentence binding whose
 * translation key resolves in no (or not every) project language, with the
 * languages named. Advisory — the edit is saved either way.
 *
 * And `keysForAnotherAddress`: when `baseUrl` changed, the saved keys of this API
 * (`preview`, `build`) that are for the server it had before. They are kept, and not
 * sent to the new one (apiKeys.php): each is saved again for it, with setApiKey.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ApiEndpointManager.php';
require_once SECURE_FOLDER_PATH . '/src/classes/EnumSyncHelper.php';
require_once SECURE_FOLDER_PATH . '/src/functions/cascadeCleanupHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Command function for internal execution
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_editApi(array $params = [], array $urlParams = []): ApiResponse {
    $apiId = $params['apiId'] ?? null;
    
    if (!$apiId || !is_string($apiId)) {
        return ApiResponse::create(400, 'api.error.missing_parameter')
            ->withMessage('Missing or invalid "apiId" parameter');
    }
    
    // Build updates array from params
    $updates = [];
    
    // API-level fields
    $apiFields = ['name', 'baseUrl', 'description', 'auth'];
    foreach ($apiFields as $field) {
        if (isset($params[$field])) {
            $updates[$field] = $params[$field];
        }
    }
    
    // Endpoint operations
    if (isset($params['endpoints'])) {
        $updates['endpoints'] = $params['endpoints'];
    }
    if (isset($params['addEndpoint'])) {
        $updates['addEndpoint'] = $params['addEndpoint'];
    }
    if (isset($params['editEndpoint'])) {
        $updates['editEndpoint'] = $params['editEndpoint'];
    }
    if (isset($params['deleteEndpoint'])) {
        $updates['deleteEndpoint'] = $params['deleteEndpoint'];
    }
    if (isset($params['renameEndpoint'])) {
        $updates['renameEndpoint'] = $params['renameEndpoint'];
    }

    if (empty($updates)) {
        return ApiResponse::create(400, 'api.error.missing_parameter')
            ->withMessage('No updates provided. Specify at least one field to update.');
    }
    
    $manager = new ApiEndpointManager();
    $result = $manager->editApi($apiId, $updates);
    // The registry's size check refused the save (qs_small_write_guard).
    if (empty($result['success']) && qs_small_write_refused() !== null) {
        return qs_small_write_refused();
    }
    
    if (!empty($result['saveFailed'])) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('The API registry could not be saved. Nothing was changed.');
    }

    if (!$result['success']) {
        $code = strpos($result['error'], 'not found') !== false ? 404 : 400;
        return ApiResponse::create($code, 'api.error.invalid_parameter')
            ->withMessage($result['error']);
    }
    
    // Regenerate qs-api-config.js into the project's OWN public/ (+ base mirror when
    // editing the reserved base) so /p/<id>/ serves it — projectPublicArtifacts.php.
    require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
    qs_emit_api_config($manager);

    // Keep qs-enums.js in sync with the new endpoint shape — bindings on
    // a freshly-edited endpoint might reference enums that weren't in
    // the registry yet, and bindings that were removed should drop
    // their unreferenced entries. The sync is forgiving: missing
    // references become warnings (QS.enum falls back gracefully) so a
    // bad binding doesn't block the save.
    $enumSync = qs_emit_enums();

    // Auto-clear the project's kept answers of
    // this API (by design). Any cached
    // response was issued against the previous endpoint config; the
    // config just changed, so honour-the-edit means dropping stale
    // entries. Common case: author tweaked the endpoint URL or response
    // shape and wonders why the page still shows old data — this clears
    // that confusion at the source.
    //
    // Best-effort: a filesystem failure (full disk, permission denied)
    // gets logged but doesn't 500 the edit. The next edit / housekeeping
    // sweep will retry, and stale entries naturally expire at their TTL
    // anyway.
    require_once SECURE_FOLDER_PATH . '/src/functions/resolverCache.php';
    $resolverCacheCleared = clearResolverCacheForApi($apiId);

    // Cascade cleanup when an endpoint was deleted, by name or by a full
    // replacement that left it out
    $cascadeCleanup = null;
    $deletedEndpoints = $result['removedEndpoints'] ?? [];
    if (isset($updates['deleteEndpoint'])) {
        $deletedEndpoints[] = $updates['deleteEndpoint'];
    }
    foreach ($deletedEndpoints as $deletedEndpointId) {
        $pageEventsCleanup = cleanPageEventsForApiEndpoint($apiId, $deletedEndpointId);
        $interactionsCleanup = cleanInteractionsForApiEndpoint($apiId, $deletedEndpointId);
        $cascadeCleanup = [
            'pageEventsRemoved' => ($cascadeCleanup['pageEventsRemoved'] ?? 0) + count($pageEventsCleanup['removedCalls']),
            'interactionsRemoved' => ($cascadeCleanup['interactionsRemoved'] ?? 0) + count($interactionsCleanup['removedInteractions']),
            'modifiedFiles' => array_values(array_unique(array_merge($cascadeCleanup['modifiedFiles'] ?? [], $interactionsCleanup['modifiedFiles']))),
            'refusedFiles' => array_values(array_unique(array_merge($cascadeCleanup['refusedFiles'] ?? [], $interactionsCleanup['refusedFiles'])))
        ];
    }

    // Cascade rename when an endpoint id changed — re-point references
    // (interactions + page events) from the old id to the new one instead of
    // dropping them. refreshEndpoint refs were already rewritten in-config by
    // ApiEndpointManager::editApi.
    $cascadeRename = null;
    if (!empty($result['renamed'])) {
        $from = $result['renamed']['from'];
        $to = $result['renamed']['to'];
        $pageEventsRename = renamePageEventsForApiEndpoint($apiId, $from, $to);
        $interactionsRename = renameInteractionsForApiEndpoint($apiId, $from, $to);
        $cascadeRename = [
            'from' => $from,
            'to' => $to,
            'pageEventsUpdated' => count($pageEventsRename['renamedCalls']),
            'interactionsUpdated' => count($interactionsRename['renamedInteractions']),
            'modifiedFiles' => $interactionsRename['modifiedFiles'],
            'refusedFiles' => $interactionsRename['refusedFiles']
        ];
    }
    
    // Count-sentence bindings name translation keys. A key that resolves in no
    // language renders `{translation missing: …}` on the visitor's page, so the
    // save says so now rather than letting the author find out from the live
    // site. A warning, never a refusal — authoring the binding before the key
    // is a normal order to work in.
    $countKeyWarnings = $manager->countKeyWarnings();

    // A key is saved for the server of the address the API had that day: moved to another server,
    // the API is called without it until it is saved again.
    $keysForAnotherAddress = [];
    $keysWhy = null;
    if (isset($updates['baseUrl'])) {
        $held = qs_api_keys_read($keysWhy)[$apiId] ?? [];
        $origin = qs_api_own_origin($result['api']);
        foreach (qs_caller_api_key_sets() as $set) {
            if (($held[$set]['key'] ?? null) !== null && $held[$set]['origin'] !== $origin) {
                $keysForAnotherAddress[] = $set;
            }
        }
    }

    $responseData = [
        'apiId' => $result['apiId'],
        'api' => $result['api'],
        'endpointCount' => count($result['api']['endpoints'] ?? []),
        'countKeyWarnings' => $countKeyWarnings,
        'enumSync' => [
            'written' => $enumSync['written'] ?? false,
            'count' => $enumSync['count'] ?? 0,
            'warnings' => $enumSync['warnings'] ?? [],
        ],
        'resolverCacheCleared' => $resolverCacheCleared,
        'keysForAnotherAddress' => $keysForAnotherAddress,
    ] + qs_project_keys_unreadable($keysWhy);
    if ($cascadeCleanup) {
        $responseData['cascadeCleanup'] = $cascadeCleanup;
    }
    if ($cascadeRename) {
        $responseData['cascadeRename'] = $cascadeRename;
    }
    
    $message = "API '$apiId' updated successfully";
    if (!empty($countKeyWarnings)) {
        $message .= ' — ' . count($countKeyWarnings)
            . ' count-sentence translation key(s) do not resolve in every language';
    }
    if ($keysForAnotherAddress !== []) {
        $message .= ' — its ' . implode(' and ', $keysForAnotherAddress) . ' key(s) were saved for the address it had before, '
            . 'and are not sent to this one: save them again with setApiKey';
    }
    if ($keysWhy !== null) {
        $message .= ' — ' . lcfirst(qs_project_key_file_problem(QS_API_KEY_FILE, $keysWhy))
            . ', so whether a key was saved for the address it had before is not known';
    }
    // A structure file the write gate refused keeps its old reference; say so.
    $refusedFiles = array_merge($cascadeCleanup['refusedFiles'] ?? [], $cascadeRename['refusedFiles'] ?? []);
    if (!empty($refusedFiles)) {
        $message .= ' — ' . count($refusedFiles)
            . ' structure file(s) were left unchanged because an attribute in them fails the write check'
            . ' (see cascadeCleanup / cascadeRename refusedFiles)';
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage($message)
        ->withData($responseData);
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_editApi($trimParams->params(), $trimParams->additionalParams())->send();
}
