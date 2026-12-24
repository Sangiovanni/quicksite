<?php
/**
 * addPageEvent - Add a page-level event interaction
 * 
 * Add an interaction ({{call:...}}) to body/document-level events
 * like onload, onresize, or onscroll for a specific page.
 * 
 * @method POST
 * @url /management/addPageEvent
 * @auth required
 * @permission interaction.write
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';

// Include shared interaction helpers
require_once SECURE_FOLDER_PATH . '/src/functions/interactionHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * @param array $params Body parameters: pageName, event, function, params[]
 * @param array $urlParams (unused)
 * @return ApiResponse
 */
function __command_addPageEvent(array $params = [], array $urlParams = []): ApiResponse {
    // Validate required fields
    $required = ['pageName', 'event', 'function'];
    $missing = [];
    foreach ($required as $field) {
        if (!isset($params[$field]) || $params[$field] === '') {
            $missing[] = $field;
        }
    }
    if (!empty($missing)) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameters: ' . implode(', ', $missing));
    }
    
    // Each value of its kind, before any of them is read.
    $refusal = interactionTypeRefusal($params, ['pageName', 'event', 'function']);
    if ($refusal !== null) {
        return $refusal;
    }
    
    $pageName = $params['pageName'];
    $event = $params['event'];
    $function = $params['function'];
    $functionParams = $params['params'] ?? [];
    
    // The one page-name rule every command shares (qs_page_name_refusal()): a route of the
    // project or a special page.
    $refusal = qs_page_name_refusal($pageName, 'pageName');
    if ($refusal !== null) {
        return $refusal;
    }
    $pageName = qs_page_key((string) $pageName);
    
    // Validate event is a valid page-level event
    $allowedEvents = ['onload', 'onresize', 'onscroll'];
    if (!in_array($event, $allowedEvents, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid page event: {$event}. Allowed: " . implode(', ', $allowedEvents));
    }
    
    // Validate function name
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $function)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid function name format');
    }
    
    // Ensure params is array
    if (!is_array($functionParams)) {
        $functionParams = [$functionParams];
    }

    // ==========================================================================
    // PER-VERB ARG VALIDATION
    // ==========================================================================
    // Defense-in-depth — symmetric with addInteraction. See
    // interactionHelpers.php validateInteractionArgs() for rationale.
    // pageName enables inputType=routeParam validation.
    $argErrors = validateInteractionArgs($function, $functionParams, $pageName);
    if (!empty($argErrors)) {
        $reason = $argErrors[0]['reason'] ?? '';
        $unknownVerb = $reason === 'unknown_verb';
        return ApiResponse::create($unknownVerb ? 422 : 400, $unknownVerb ? 'validation.unknown_verb' : 'validation.required')
            ->withMessage($unknownVerb
                ? "Unknown verb: {$function}"
                : 'One or more parameters failed validation.')
            ->withErrors($argErrors);
    }

    // Generate call syntax
    $callSyntax = generateCallSyntax($function, $functionParams);
    
    // Load existing page events
    $eventsFile = PROJECT_PATH . '/data/page-events.json';
    $allEvents = [];
    
    if (file_exists($eventsFile)) {
        $content = @file_get_contents($eventsFile);
        if ($content !== false) {
            $allEvents = json_decode($content, true) ?: [];
        }
    }
    
    // Initialize page and event arrays if needed
    if (!isset($allEvents[$pageName])) {
        $allEvents[$pageName] = [];
    }
    if (!isset($allEvents[$pageName][$event])) {
        $allEvents[$pageName][$event] = [];
    }
    
    // Add the interaction
    $allEvents[$pageName][$event][] = $callSyntax;

    // The size check (qs_small_write_refusal): the settings cap, and growth
    // while the owner is over quota.
    $refusal = qs_small_write_refusal([$eventsFile => qs_json_size($allEvents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]);
    if ($refusal !== null) {
        return $refusal;
    }

    // Save
    $dataDir = PROJECT_PATH . '/data';
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0755, true);
    }
    
    if (!qs_json_write($eventsFile, $allEvents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to save page events');
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Page event added successfully')
        ->withData([
            'pageName' => $pageName,
            'event' => $event,
            'callSyntax' => $callSyntax,
            'index' => count($allEvents[$pageName][$event]) - 1
        ]);
}

// Direct API call handler
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_addPageEvent($trimParams->params(), $trimParams->additionalParams())->send();
}
