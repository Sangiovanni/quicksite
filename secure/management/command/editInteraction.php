<?php
/**
 * editInteraction - Edit an existing interaction on a node
 * 
 * @method PUT
 * @url /management/editInteraction
 * @auth required
 * @permission interaction.write
 * 
 * Replaces an interaction at a specific index within an event.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';

// Include shared interaction helpers
require_once SECURE_FOLDER_PATH . '/src/functions/interactionHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_editInteraction(array $params = [], array $urlParams = []): ApiResponse {
    // ==========================================================================
    // PARAMETER VALIDATION
    // ==========================================================================
    
    $required = ['structType', 'nodeId', 'event', 'index', 'function'];
    $missing = [];
    
    foreach ($required as $field) {
        if (!isset($params[$field])) {
            $missing[] = $field;
        }
    }
    
    if (!empty($missing)) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameters: ' . implode(', ', $missing))
            ->withErrors(array_map(fn($f) => ['field' => $f, 'reason' => 'missing'], $missing));
    }
    
    // Each value of its kind, before any of them is read.
    $refusal = interactionTypeRefusal($params, ['structType', 'nodeId', 'event', 'function', 'newEvent']);
    if ($refusal !== null) {
        return $refusal;
    }
    
    $structType = $params['structType'];
    $nodeId = $params['nodeId'];
    $event = $params['event'];
    $index = (int) $params['index'];
    $function = $params['function'];
    $functionParams = $params['params'] ?? [];
    $newEvent = $params['newEvent'] ?? null;
    
    // Validate structType
    $allowedTypes = ['menu', 'footer', 'page', 'component'];
    if (!in_array($structType, $allowedTypes, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage('Invalid structType. Must be one of: ' . implode(', ', $allowedTypes))
            ->withErrors([['field' => 'structType', 'value' => $structType, 'allowed' => $allowedTypes]]);
    }
    
    // Validate index is non-negative
    if ($index < 0) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage('Index must be a non-negative integer')
            ->withErrors([['field' => 'index', 'value' => $index]]);
    }
    
    // Validate event is a valid event attribute
    $allEvents = array_merge(UNIVERSAL_EVENTS, array_merge(...array_values(TAG_SPECIFIC_EVENTS)));
    if (!in_array($event, $allEvents, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid event: {$event}")
            ->withErrors([['field' => 'event', 'value' => $event]]);
    }
    
    // Validate newEvent if provided
    if ($newEvent !== null && $newEvent !== $event) {
        if (!in_array($newEvent, $allEvents, true)) {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage("Invalid newEvent: {$newEvent}")
                ->withErrors([['field' => 'newEvent', 'value' => $newEvent]]);
        }
    }
    
    // Validate function name
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $function)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid function name format')
            ->withErrors([['field' => 'function', 'value' => $function]]);
    }
    
    // Ensure params is array
    if (!is_array($functionParams)) {
        $functionParams = [$functionParams];
    }

    // ==========================================================================
    // DETERMINE PAGE/COMPONENT NAME
    // ==========================================================================
    // Done BEFORE arg validation so the validator can be passed pageName
    // for inputType-aware checks (today: routeParam).

    $pageName = null;

    if ($structType === 'page' || $structType === 'component') {
        // pageName is required for page/component types
        if (!isset($params['pageName']) || $params['pageName'] === '') {
            return ApiResponse::create(400, 'validation.required')
                ->withMessage("Missing required parameter: pageName (required for structType='{$structType}')")
                ->withErrors([['field' => 'pageName', 'reason' => 'required for page/component types']]);
        }

        $pageName = $params['pageName'];

        // The one page-name rule and the one component-name rule every command shares.
        $refusal = $structType === 'page'
            ? qs_page_name_refusal($pageName, 'pageName')
            : qs_component_name_refusal($pageName, 'pageName');
        if ($refusal !== null) {
            return $refusal;
        }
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
    
    // ==========================================================================
    // LOAD STRUCTURE FILE
    // ==========================================================================
    
    if ($structType === 'page') {
        $jsonFile = resolvePageJsonPath($pageName);
        if ($jsonFile === null) {
            return ApiResponse::create(404, 'file.not_found')
                ->withMessage("Structure file not found for page '{$pageName}'");
        }
    } elseif ($structType === 'component') {
        $jsonFile = PROJECT_PATH . '/templates/model/json/components/' . $pageName . '.json';
    } else {
        $jsonFile = PROJECT_PATH . '/templates/model/json/' . $structType . '.json';
    }
    
    if (!file_exists($jsonFile)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage('Structure file not found');
    }
    
    $jsonContent = @file_get_contents($jsonFile);
    if ($jsonContent === false) {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage('Failed to read structure file');
    }
    
    $structure = json_decode($jsonContent, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage('Invalid JSON in structure file: ' . json_last_error_msg());
    }
    
    // ==========================================================================
    // FIND NODE
    // ==========================================================================
    
    $node = NodeNavigator::getNode($structure, $nodeId);
    
    if ($node === null) {
        return ApiResponse::create(404, 'node.not_found')
            ->withMessage("Node not found: {$nodeId}");
    }

    // Interactions can only live on a tag node. textKey nodes have no
    // params slot in the renderer (renderTextNode ignores them).
    if (!isset($node['tag']) && isset($node['textKey'])) {
        return ApiResponse::create(422, 'node.invalid_target')
            ->withMessage('Interactions must be attached to a tag node, not a text node. Select the parent element and try again.')
            ->withData(['nodeId' => $nodeId, 'nodeType' => 'textKey']);
    }

    // ==========================================================================
    // PARSE AND UPDATE INTERACTIONS
    // ==========================================================================
    
    $currentValue = $node['params'][$event] ?? '';
    
    if (empty($currentValue)) {
        return ApiResponse::create(404, 'interaction.not_found')
            ->withMessage("No interactions found on event '{$event}'");
    }
    
    // Parse existing interactions
    $existingInteractions = parseCallSyntax($currentValue);
    
    if ($index >= count($existingInteractions)) {
        return ApiResponse::create(404, 'interaction.not_found')
            ->withMessage("Interaction at index {$index} not found. Event has " . count($existingInteractions) . " interactions.")
            ->withData(['maxIndex' => count($existingInteractions) - 1]);
    }
    
    // Generate new call syntax
    $newCallSyntax = generateCallSyntax($function, $functionParams);
    $oldCallSyntax = $existingInteractions[$index]['raw'];
    
    // Check if event is being changed
    if ($newEvent !== null && $newEvent !== $event) {
        // Remove interaction from old event
        array_splice($existingInteractions, $index, 1);
        
        if (count($existingInteractions) === 0) {
            // No more interactions on old event, remove the param
            unset($node['params'][$event]);
        } else {
            // Rebuild old event value without the removed interaction
            $node['params'][$event] = implode(' ', array_map(fn($i) => $i['raw'], $existingInteractions));
        }
        
        // Add interaction to new event
        $existingNewValue = $node['params'][$newEvent] ?? '';
        if (!empty($existingNewValue)) {
            $node['params'][$newEvent] = $existingNewValue . ' ' . $newCallSyntax;
        } else {
            $node['params'][$newEvent] = $newCallSyntax;
        }
    } else {
        // Same event - replace the interaction at index
        $existingInteractions[$index] = [
            'function' => $function,
            'params' => $functionParams,
            'raw' => $newCallSyntax
        ];
        
        // Rebuild event value
        $newValue = implode(' ', array_map(fn($i) => $i['raw'], $existingInteractions));
        
        // Update node params
        $node['params'][$event] = $newValue;
    }
    
    // Update structure
    $updateResult = NodeNavigator::updateNode($structure, $nodeId, $node);
    
    if (!$updateResult['success']) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage('Failed to update node: ' . ($updateResult['error'] ?? 'Unknown error'));
    }
    
    // ==========================================================================
    // SAVE STRUCTURE FILE
    // ==========================================================================
    
    $updatedStructure = $updateResult['structure'];

    // The whole structure about to be written, every node of it.
    $unsafeStructureParam = qs_structure_write_error($updatedStructure, $structType, $pageName);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // The size check (qs_small_write_refusal): the structure's cap, and growth
    // while the owner is over quota.
    $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $refusal = qs_small_write_refusal([$jsonFile => qs_json_size($updatedStructure, $jsonFlags)]);
    if ($refusal !== null) {
        return $refusal;
    }
    if (!qs_json_write($jsonFile, $updatedStructure, $jsonFlags, LOCK_EX)) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to save structure file');
    }
    
    // NOTE: No PHP rebuild needed - system uses JSON directly for development
    // PHP files are only rebuilt during 'build' command for production
    
    $responseData = [
        'event' => ($newEvent !== null && $newEvent !== $event) ? $newEvent : $event,
        'index' => $index,
        'oldInteraction' => $oldCallSyntax,
        'newInteraction' => [
            'function' => $function,
            'params' => $functionParams,
            'raw' => $newCallSyntax
        ]
    ];
    
    if ($newEvent !== null && $newEvent !== $event) {
        $responseData['eventChanged'] = true;
        $responseData['oldEvent'] = $event;
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Interaction updated successfully')
        ->withData($responseData);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParametersManagement = new TrimParametersManagement();
    __command_editInteraction($trimParametersManagement->params(), [])->send();
}
