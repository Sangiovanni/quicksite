<?php
/**
 * deletePageEvent - Delete a page-level event interaction
 * 
 * Remove an interaction from body/document-level events by event name and index.
 * 
 * @method DELETE
 * @url /management/deletePageEvent
 * @auth required
 * @permission interaction.write
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/interactionHelpers.php'; // interactionTypeRefusal
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * @param array $params Body parameters: pageName, event, index
 * @param array $urlParams (unused)
 * @return ApiResponse
 */
function __command_deletePageEvent(array $params = [], array $urlParams = []): ApiResponse {
    // This command only removes content: neither the size cap nor the over-quota rule
    // refuses its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
    qs_small_write_removal_only();

    // Validate required fields
    $required = ['pageName', 'event', 'index'];
    $missing = [];
    foreach ($required as $field) {
        if (!isset($params[$field])) {
            $missing[] = $field;
        }
    }
    if (!empty($missing)) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameters: ' . implode(', ', $missing));
    }
    
    // Each value of its kind, before any of them is read.
    $refusal = interactionTypeRefusal($params, ['pageName', 'event']);
    if ($refusal !== null) {
        return $refusal;
    }
    
    $pageName = (string) $params['pageName'];
    $event = $params['event'];
    $index = (int)$params['index'];
    
    // Load existing page events
    $eventsFile = PROJECT_PATH . '/data/page-events.json';
    
    if (!file_exists($eventsFile)) {
        return ApiResponse::create(404, 'data.not_found')
            ->withMessage('No page events found');
    }
    
    $content = @file_get_contents($eventsFile);
    $allEvents = json_decode($content, true) ?: [];
    // An event is kept under its page's own name; one an older version kept under a name with a slash too many goes by that one.
    $pageName = isset($allEvents[$pageName]) ? $pageName : qs_page_key($pageName);
    
    // Check page and event exist
    if (!isset($allEvents[$pageName][$event]) || !is_array($allEvents[$pageName][$event])) {
        return ApiResponse::create(404, 'data.not_found')
            ->withMessage("No events found for page '{$pageName}' event '{$event}'");
    }
    
    // Check index is valid
    if ($index < 0 || $index >= count($allEvents[$pageName][$event])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid index: {$index}");
    }
    
    // Remove the interaction
    $removed = $allEvents[$pageName][$event][$index];
    array_splice($allEvents[$pageName][$event], $index, 1);
    
    // Clean up empty arrays
    if (empty($allEvents[$pageName][$event])) {
        unset($allEvents[$pageName][$event]);
    }
    if (empty($allEvents[$pageName])) {
        unset($allEvents[$pageName]);
    }
    
    // The size check (qs_small_write_refusal): a removal, so it never refuses (marked above).
    $refusal = qs_small_write_refusal([$eventsFile => qs_json_size($allEvents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]);
    if ($refusal !== null) {
        return $refusal;
    }

    // Save
    if (!qs_json_write($eventsFile, $allEvents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to save page events');
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Page event deleted successfully')
        ->withData([
            'pageName' => $pageName,
            'event' => $event,
            'index' => $index,
            'removed' => $removed
        ]);
}

// Direct API call handler
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_deletePageEvent($trimParams->params(), $trimParams->additionalParams())->send();
}
