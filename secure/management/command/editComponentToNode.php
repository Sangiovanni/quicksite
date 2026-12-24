<?php
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * editComponentToNode - Edit a component instance's data bindings
 * 
 * @method POST
 * @url /management/editComponentToNode
 * @auth required
 * @permission content.write
 * 
 * Edits the data bindings of an existing component node.
 * 
 * Rules:
 * - Can only edit component nodes (nodes with 'component' key)
 * - Can change param-type variables freely (href, src, etc.)
 * - Cannot change textKey-type variable references (use setTranslationKeys)
 * - Validates variable names exist in component definition
 * 
 * Parameters:
 * - type: 'menu', 'footer', 'page', 'component'
 * - name: structure name (required for type=page/component)
 * - nodeId: the component node to edit
 * - data: updated variable bindings (param-type variables only)
 */

/**
 * Command function for internal execution via CommandRunner
 */
function __command_editComponentToNode(array $params = [], array $urlParams = []): ApiResponse {
    // Required fields validation
    $required = ['type', 'nodeId'];
    foreach ($required as $field) {
        if (!isset($params[$field]) || $params[$field] === '') {
            return ApiResponse::create(400, 'validation.required')
                ->withMessage("Missing required parameter: {$field}")
                ->withErrors([['field' => $field, 'reason' => 'missing']]);
        }
    }
    
    $type = $params['type'];
    $name = $params['name'] ?? null;
    $nodeId = $params['nodeId'];
    $userData = $params['data'] ?? [];
    if (!is_array($userData)) {
        return ApiResponse::create(400, 'validation.invalid_type')->withMessage('Component data must be an object.');
    }
    
    // Validate structure type
    $allowed_types = ['menu', 'footer', 'page', 'component'];
    if (!in_array($type, $allowed_types, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid type. Must be one of: " . implode(', ', $allowed_types))
            ->withErrors([['field' => 'type', 'value' => $type, 'allowed' => $allowed_types]]);
    }
    
    if (($type === 'page' || $type === 'component') && ($name === null || $name === '')) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("Missing required parameter: name (required when type is {$type})")
            ->withErrors([['field' => 'name', 'reason' => "required for type={$type}"]]);
    }
    
    // Validate node ID format
    if (!RegexPatterns::match('node_id', $nodeId)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid nodeId format. Use dot notation like '0.2.1'")
            ->withErrors([RegexPatterns::validationError('node_id', 'nodeId', $nodeId)]);
    }
    
    // Build JSON file path
    if ($type === 'page') {
        // The one page-name rule every command shares (qs_page_name_refusal()).
        $refusal = qs_page_name_refusal($name);
        if ($refusal !== null) {
            return $refusal;
        }
        $jsonPath = resolvePageJsonPath($name);
        if ($jsonPath === null) {
            return ApiResponse::create(404, 'error.notFound')
                ->withMessage("Page '{$name}' does not exist");
        }
    } elseif ($type === 'component') {
        // The one component-name rule every command shares (qs_component_name_refusal()).
        $refusal = qs_component_name_refusal($name);
        if ($refusal !== null) {
            return $refusal;
        }
        $jsonPath = PROJECT_PATH . '/templates/model/json/components/' . $name . '.json';
    } else {
        // A menu and a footer have no name: one sent with them is not read.
        $jsonPath = PROJECT_PATH . '/templates/model/json/' . $type . '.json';
        $name = null;
    }
    
    if (!file_exists($jsonPath)) {
        return ApiResponse::create(404, 'error.notFound')
            ->withMessage("Structure file not found for type={$type}" . ($name ? ", name={$name}" : ""));
    }
    
    // Load structure
    $content = file_get_contents($jsonPath);
    $structure = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'error.invalidJson')
            ->withMessage("Structure file has invalid JSON");
    }
    
    // Find target node
    $targetNode = NodeNavigator::getNode($structure, $nodeId);
    
    if ($targetNode === null) {
        return ApiResponse::create(404, 'error.notFound')
            ->withMessage("Node not found: {$nodeId}")
            ->withErrors([['field' => 'nodeId', 'reason' => 'not_found', 'value' => $nodeId]]);
    }
    
    // Verify it's a component node
    if (!isset($targetNode['component'])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Node is not a component node. Use editNode for tag nodes.")
            ->withErrors([['field' => 'nodeId', 'reason' => 'not_component_node', 'value' => $nodeId]]);
    }
    
    $componentName = $targetNode['component'];
    $currentData = $targetNode['data'] ?? [];
    
    // Load component definition to get variable types
    // This reference comes from the STORED node, not the
    // request, so it is jailed by the shared resolver.
    $componentPath = qs_resolve_component_path($componentName, PROJECT_PATH . '/templates/model/json/components');
    if ($componentPath === null) {
        return ApiResponse::create(404, 'error.notFound')
            ->withMessage("Component definition not found: {$componentName}");
    }
    
    $componentContent = file_get_contents($componentPath);
    $componentStructure = json_decode($componentContent, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'error.invalidJson')
            ->withMessage("Component has invalid JSON: " . json_last_error_msg());
    }
    
    // Extract variables from component definition
    $variables = [];
    qs_component_variables($componentStructure, $variables);
    
    require_once SECURE_FOLDER_PATH . '/src/functions/repeatPolicy.php';
    $enumSources = [];
    $enums = $componentStructure['__enums__'] ?? [];
    foreach (is_array($enums) ? $enums : [] as $enum) {
        if (is_array($enum) && is_string($enum['source'] ?? null)) {
            $enumSources[$enum['source']] = true;
        }
    }

    // Validate user data before checking the prospective page.
    $errors = [];
    $updatedData = $currentData;
    $changedVariables = [];
    
    foreach ($userData as $varName => $value) {
        $oldValue = $currentData[$varName] ?? null;
        $rowValue = is_string($value) && qs_repeat_token_error($value, [], false) !== null;
        $oldRowValue = is_string($oldValue) && qs_repeat_token_error($oldValue, [], false) !== null;
        $enumSource = isset($enumSources[$varName]) && ($rowValue || $oldRowValue);
        if (!isset($variables[$varName]) && !$enumSource) {
            $errors[] = [
                'field' => "data.{$varName}",
                'reason' => 'unknown_variable',
                'message' => "Variable '{$varName}' does not exist in component '{$componentName}'"
            ];
            continue;
        }
        
        $varInfo = $variables[$varName] ?? ['type' => 'param'];
        
        if ($varInfo['type'] === 'textKey' && !$rowValue && !$enumSource) {
            $errors[] = [
                'field' => "data.{$varName}",
                'reason' => 'textKey_not_editable',
                'message' => "Variable '{$varName}' is a text key. Use setTranslationKeys to edit translation values."
            ];
            continue;
        }
        
        if ($oldValue !== $value) {
            $updatedData[$varName] = $value;
            $changedVariables[] = [
                'name' => $varName,
                'type' => $varInfo['type'],
                'oldValue' => $oldValue,
                'newValue' => $value
            ];
        }
    }
    
    // If there are errors, return them
    if (!empty($errors)) {
        return ApiResponse::create(400, 'validation.failed')
            ->withMessage("Some variables could not be updated")
            ->withErrors($errors);
    }
    
    // If nothing changed, return early
    if (empty($changedVariables)) {
        return ApiResponse::create(200, 'operation.success')
            ->withMessage("No changes made - all values unchanged")
            ->withData([
                'nodeId' => $nodeId,
                'component' => $componentName,
                'changes' => []
            ]);
    }
    
    // Update the node in structure
    $updatedNode = $targetNode;
    if (!empty($updatedData)) {
        $updatedNode['data'] = $updatedData;
    } else {
        unset($updatedNode['data']);
    }
    
    $updateResult = NodeNavigator::updateNode($structure, $nodeId, $updatedNode);
    
    if (!$updateResult['success']) {
        return ApiResponse::create(500, 'error.internal')
            ->withMessage("Failed to update node: " . ($updateResult['error'] ?? 'unknown error'));
    }
    
    $updatedStructure = $updateResult['structure'];
    
    // SECURITY: depth-check the RESULT of the component edit.
    if (!qs_structure_depth_ok($updatedStructure)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Structure too deeply nested (max 50 levels)")
            ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
    }

    // The whole structure about to be written, every node of it.
    $unsafeStructureParam = qs_structure_write_error($updatedStructure, $type, $name);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Save structure, unless it would pass its size cap or grow while the owner
    // is over quota (qs_small_write_refusal)
    $jsonOptions = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $refusal = qs_small_write_refusal([$jsonPath => qs_json_size($updatedStructure, $jsonOptions)]);
    if ($refusal !== null) {
        return $refusal;
    }
    if (!qs_json_write($jsonPath, $updatedStructure, $jsonOptions)) {
        return ApiResponse::create(500, 'error.fileWrite')
            ->withMessage("Failed to save structure file");
    }
    
    // Render the updated component to HTML for live DOM update
    $renderedHtml = null;
    $reloadPreview = $type === 'page' && NodeNavigator::touchesRepeat($updatedStructure, $nodeId);
    if (!$reloadPreview) {
        try {
            // Determine structure name for editor mode
            if ($type === 'page') {
                $structureName = 'page-' . $name;
            } elseif ($type === 'component' && $name) {
                $structureName = 'component-' . $name;
            } else {
                $structureName = $type;
            }

            // Create renderer with editor mode enabled
            $lang = qs_project_default_language();
            $translator = new Translator($lang);
            $renderer = new JsonToHtmlRenderer($translator, ['editorMode' => true]);

            $renderedHtml = $renderer->renderNodeAtPath($updatedStructure, $nodeId, $structureName);
        } catch (Exception $e) {
            // Non-fatal - we can still return success without rendered HTML
            error_log("Failed to render component HTML: " . $e->getMessage());
        }
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage("Component '{$componentName}' updated successfully")
        ->withData([
            'nodeId' => $nodeId,
            'component' => $componentName,
            'data' => $updatedData,
            'changes' => $changedVariables,
            'variables' => qs_component_variable_answer($variables),
            'reloadPreview' => $reloadPreview,
            'html' => $renderedHtml
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_editComponentToNode($trimParams->params(), $trimParams->additionalParams())->send();
}
