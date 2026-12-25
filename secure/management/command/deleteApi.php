<?php
/**
 * deleteApi - Remove an API group and all its endpoints
 * 
 * @method DELETE
 * @url /management/deleteApi/{apiId}
 * @auth required
 * @permission api.manage
 * 
 * URL Parameters:
 *     apiId - The API group to delete
 * 
 * Deletes an API group and all endpoints within it, then the keys the project
 * saved for it (apiKeys.php) and the answers its pages kept from it.
 * This action cannot be undone.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ApiEndpointManager.php';
require_once SECURE_FOLDER_PATH . '/src/functions/cascadeCleanupHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
require_once SECURE_FOLDER_PATH . '/src/functions/resolverCache.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Command function for internal execution
 * 
 * @param array $params Body parameters (unused)
 * @param array $urlParams URL segments - [0] = apiId
 * @return ApiResponse
 */
function __command_deleteApi(array $params = [], array $urlParams = []): ApiResponse {
    // This command only removes content: neither the size cap nor the over-quota rule
    // refuses its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
    qs_small_write_removal_only();

    $apiId = $urlParams[0] ?? $params['apiId'] ?? null;
    
    if (!$apiId || !is_string($apiId)) {
        return ApiResponse::create(400, 'api.error.missing_parameter')
            ->withMessage('Missing API ID. Use: DELETE /management/p/<projectId>/deleteApi/{apiId}');
    }
    
    $manager = new ApiEndpointManager();
    $result = $manager->deleteApi($apiId);
    // The registry's size check refused the save (qs_small_write_guard).
    if (empty($result['success']) && qs_small_write_refused() !== null) {
        return qs_small_write_refused();
    }
    
    if (!empty($result['saveFailed'])) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('The API registry could not be saved. Nothing was removed.');
    }

    if (!$result['success']) {
        return ApiResponse::create(404, 'api.error.invalid_parameter')
            ->withMessage($result['error']);
    }
    
    // Regenerate qs-api-config.js into the project's OWN public/ (+ base mirror when
    // editing the reserved base) so /p/<id>/ serves it — projectPublicArtifacts.php.
    require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
    qs_emit_api_config($manager);
    
    // Its keys go once the registry is saved: an API that could not be deleted keeps them.
    $keysLeft = qs_api_key_forget($apiId, QS_PROJECT_KEY_SETS, $keysRemoved);
    // A file that cannot be read does not say whether it holds a key of this API.
    $keysWhy = in_array($keysLeft, ['closed', 'not_json'], true) ? $keysLeft : null;
    $keysLeft = $keysLeft !== '';
    $resolverCacheCleared = clearResolverCacheForApi($apiId);

    // Cascade cleanup: remove orphaned references to this API
    $pageEventsCleanup = cleanPageEventsForApiEndpoint($apiId);
    $interactionsCleanup = cleanInteractionsForApiEndpoint($apiId);
    
    // A structure file the write gate refused keeps its reference; say so.
    $message = "API '$apiId' deleted successfully";
    if (!empty($interactionsCleanup['refusedFiles'])) {
        $message .= ' — ' . count($interactionsCleanup['refusedFiles'])
            . ' structure file(s) were left unchanged because an attribute in them fails the write check'
            . ' (see cascadeCleanup.refusedFiles)';
    }
    if ($keysWhy !== null) {
        $message .= ' — ' . lcfirst(qs_project_key_file_problem(QS_API_KEY_FILE, $keysWhy))
            . ', so whether a key saved for it is still there is not known';
    } elseif ($keysLeft) {
        $message .= " — the keys saved for it could not be removed: this project's data/" . QS_API_KEY_FILE
            . ' could not be changed. Remove them with setApiKey and clear';
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage($message)
        ->withData([
            'apiId' => $result['apiId'],
            'deletedEndpoints' => $result['deletedEndpoints'],
            // The saved keys that went with it, of those this caller is told of, and whether any could not: null when
            // the file of keys cannot be read, which keys_unreadable says.
            'keysRemoved' => $keysLeft ? [] : array_values(array_intersect(qs_caller_api_key_sets(), $keysRemoved)),
            'keysNotRemoved' => $keysWhy !== null ? null : $keysLeft,
            'resolverCacheCleared' => $resolverCacheCleared,
            'cascadeCleanup' => [
                'pageEventsRemoved' => count($pageEventsCleanup['removedCalls']),
                'interactionsRemoved' => count($interactionsCleanup['removedInteractions']),
                'modifiedFiles' => $interactionsCleanup['modifiedFiles'],
                'refusedFiles' => $interactionsCleanup['refusedFiles']
            ]
        ] + qs_project_keys_unreadable($keysWhy));
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_deleteApi($trimParams->params(), $trimParams->additionalParams())->send();
}
