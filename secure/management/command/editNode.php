<?php
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php'; // qs_translation_write_empty_words

/**
 * editNode - Edits an existing node in a structure
 * 
 * @method POST
 * @url /management/p/<projectId>/editNode
 * @auth required
 * @permission content.write
 * 
 * Modifies an existing node:
 * - Change tag type (with mandatory params validation)
 * - Add/update specific params
 * - Remove specific params (can't remove mandatory!)
 * - Change textKey reference (edge case)
 * 
 * NOTE: Does NOT edit translation values (use setTranslationKeys for that)
 * NOTE: Cannot edit component nodes (use editComponentToNode for that)
 */

// =============================================================================
// TAG CONSTANTS — now centralized in TagRegistry.php
// =============================================================================

// =============================================================================
// HELPER FUNCTIONS (for auto textKey generation)
// =============================================================================

function generateUniqueTextKey(array $structure, string $prefix): string {
    $translationFile = PROJECT_PATH . '/translate/default.json';
    $existingKeys = [];
    
    if (file_exists($translationFile)) {
        $content = @file_get_contents($translationFile);
        if ($content !== false) {
            $translations = json_decode($content, true);
            if (is_array($translations)) {
                $existingKeys = flattenTranslationKeys_editNode($translations);
            }
        }
    }
    
    // A number held as a group counts as taken too (duplicateNode's `<prefix>.itemN.alt`): the new
    // word must not land where a group of words is.
    $pattern = '/^' . preg_quote($prefix, '/') . '\.item(\d+)(?:\.|$)/D';
    $maxN = 0;
    foreach ($existingKeys as $key) {
        if (preg_match($pattern, $key, $matches)) {
            $maxN = max($maxN, (int)$matches[1]);
        }
    }
    
    return $prefix . '.item' . ($maxN + 1);
}

function flattenTranslationKeys_editNode(array $arr, string $prefix = ''): array {
    $keys = [];
    foreach ($arr as $key => $value) {
        $fullKey = $prefix === '' ? $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $keys = array_merge($keys, flattenTranslationKeys_editNode($value, $fullKey));
        } else {
            $keys[] = $fullKey;
        }
    }
    return $keys;
}

// =============================================================================
// MAIN COMMAND FUNCTION
// =============================================================================

function __command_editNode(array $params = [], array $urlParams = []): ApiResponse {
    // Required parameters
    if (!isset($params['type'])) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameter: type')
            ->withErrors([['field' => 'type', 'reason' => 'missing']]);
    }
    if (!isset($params['nodeId'])) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameter: nodeId')
            ->withErrors([['field' => 'nodeId', 'reason' => 'missing']]);
    }
    
    // Each value of its kind, before any of them is read.
    $refusal = qs_param_type_refusal($params, ['tag', 'textKey'], ['addParams'])
        ?? qs_one_value_refusal($params['addParams'] ?? [], 'addParams');
    if ($refusal !== null) {
        return $refusal;
    }
    if (!is_array($params['removeParams'] ?? [])) {
        return qs_type_refusal('removeParams', 'array');
    }
    foreach ($params['removeParams'] ?? [] as $i => $attribute) {
        if (!is_string($attribute) && !is_int($attribute)) {
            return qs_type_refusal("removeParams[{$i}]");
        }
    }

    $type = $params['type'];
    $name = $params['name'] ?? null;
    $nodeId = $params['nodeId'];
    
    // Optional edit parameters
    $newTag = $params['tag'] ?? null;
    $addParams = $params['addParams'] ?? [];
    $removeParams = $params['removeParams'] ?? [];
    $newTextKey = $params['textKey'] ?? null;
    
    // Reserved params (translatable attributes) are dropped before any check, except a
    // translation-key param the node's tag declares (an iframe's title). With no new tag named,
    // one some tag declares waits until the node's tag is known (below).
    if (is_array($addParams)) {
        $addParams = TagRegistry::withoutReservedParams(is_string($newTag) ? $newTag : null, $addParams);
    }
    
    // SECURITY: Validate no reserved data-qs-* attributes in addParams
    // These are auto-generated by QuickSite for Visual Editor functionality
    $reservedQsParam = findReservedQsParam($addParams);
    if ($reservedQsParam !== null) {
        return ApiResponse::create(400, 'validation.reserved_attribute')
            ->withMessage("Cannot use reserved attribute '{$reservedQsParam}'. Attributes starting with 'data-qs-' are reserved for QuickSite. Use a different prefix like 'data-custom-' or 'data-app-'.")
            ->withErrors([['field' => 'addParams.' . $reservedQsParam, 'reason' => 'reserved_attribute']]);
    }

    // SECURITY: reject a malformed attribute
    // NAME, a raw on* handler, and a dangerous URL scheme on write — the
    // renderer and the compiler enforce the same at render/build time
    // (reject-on-store companion).
    $unsafeParam = firstUnsafeParam($addParams);
    if ($unsafeParam !== null) {
        return ApiResponse::create(400, 'validation.unsafe_param')
            ->withMessage($unsafeParam)
            ->withErrors([['field' => 'addParams', 'reason' => 'unsafe_value']]);
    }

    // Reject empty-value addParams entries — defence in depth for the
    // "client cleared a value but kept the key in addParams" bug class.
    // Empty values are ambiguous: do you mean "set to empty string" or
    // did the client serializer glitch? Either way, the explicit
    // removeParams field is the right surface for "drop this key".
    // Mirrors the client-side `_collectEditFormParams` convention
    // (empty value = ignore the row).
    $emptyValueParams = [];
    foreach ($addParams as $key => $value) {
        if ($value === '' || $value === null) {
            $emptyValueParams[] = $key;
        }
    }
    if (!empty($emptyValueParams)) {
        $errs = array_map(function ($k) {
            return ['field' => 'addParams.' . $k, 'reason' => 'empty_value'];
        }, $emptyValueParams);
        return ApiResponse::create(400, 'validation.empty_value')
            ->withMessage(
                "Empty values are not allowed in addParams. To remove a param, "
                . "use removeParams instead. Empty keys: "
                . implode(', ', $emptyValueParams)
            )
            ->withErrors($errs);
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
    
    // Validate new tag if provided
    if ($newTag !== null && TagRegistry::isBlocked($newTag)) {
        return ApiResponse::create(400, 'validation.blocked_tag')
            ->withMessage("Tag '{$newTag}' is blocked for security reasons.")
            ->withErrors([['field' => 'tag', 'value' => $newTag]]);
    }
    if ($newTag !== null && !TagRegistry::isAllowed($newTag)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid tag '{$newTag}'.")
            ->withErrors([['field' => 'tag', 'value' => $newTag]]);
    }
    
    // Load structure file
    if ($type === 'page') {
        // The one page-name rule every command shares (qs_page_name_refusal()).
        $refusal = qs_page_name_refusal($name);
        if ($refusal !== null) {
            return $refusal;
        }
        $json_file = resolvePageJsonPath($name);
        if ($json_file === null) {
            return ApiResponse::create(404, 'route.not_found')
                ->withMessage("Page '{$name}' does not exist");
        }
    } elseif ($type === 'component') {
        // The one component-name rule every command shares (qs_component_name_refusal()).
        $refusal = qs_component_name_refusal($name);
        if ($refusal !== null) {
            return $refusal;
        }
        $json_file = PROJECT_PATH . '/templates/model/json/components/' . $name . '.json';
    } else {
        // A menu and a footer have no name: one sent with them is not read.
        $json_file = PROJECT_PATH . '/templates/model/json/' . $type . '.json';
        $name = null;
    }
    
    if (!file_exists($json_file)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Structure file not found");
    }
    
    $content = @file_get_contents($json_file);
    if ($content === false) {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage("Failed to read structure file");
    }
    
    $structure = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Invalid JSON: " . json_last_error_msg());
    }
    
    // Find the target node
    $targetNode = NodeNavigator::getNode($structure, $nodeId);
    if ($targetNode === null) {
        return ApiResponse::create(404, 'node.not_found')
            ->withMessage("Node not found at: {$nodeId}");
    }
    
    // Cannot edit component nodes with this command
    if (isset($targetNode['component'])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Cannot edit component nodes with editNode. Use editComponentToNode instead.");
    }
    
    // Cannot edit pure text nodes (nodes with only textKey)
    if (isset($targetNode['textKey']) && !isset($targetNode['tag'])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Cannot edit text-only nodes. Use setTranslationKeys to change text.");
    }
    
    // Must be a tag node
    if (!isset($targetNode['tag'])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Node is not a tag node.");
    }
    
    $currentTag = $targetNode['tag'];
    $finalTag = $newTag ?? $currentTag;

    // The tag the node ends with is known: a reserved param it does not declare goes too.
    if (is_array($addParams)) {
        $addParams = TagRegistry::withoutReservedParams($finalTag, $addParams);
    }
    
    // Build the new params
    $currentParams = $targetNode['params'] ?? [];
    $finalParams = $currentParams;
    
    // If changing tag, auto-remove params that were mandatory for the OLD tag
    // but are not relevant to the NEW tag (e.g., src/alt when changing img→div);
    // a group the old tag needed one of (a <source>'s src or srcset) counts whole
    if ($newTag !== null && $newTag !== $currentTag) {
        $oldMandatory = TagRegistry::neededParams((string) $currentTag);
        $newMandatory = TagRegistry::neededParams((string) $newTag);
        foreach ($oldMandatory as $oldParam) {
            // Remove old mandatory params if they're not mandatory for new tag
            // and were not explicitly added by the user
            if (!in_array($oldParam, $newMandatory, true) && !isset($addParams[$oldParam])) {
                unset($finalParams[$oldParam]);
            }
        }
    }
    
    // Add/update params
    foreach ($addParams as $key => $value) {
        $finalParams[$key] = $value;
    }

    // Tag defaults — applied ONLY when the tag actually changes. Turning
    // a node into a <video> should give a working player for the same reason
    // creating one does. Applying them on every edit would instead re-add a
    // `controls` the author had just removed, which is the opposite of a
    // default.
    if ($newTag !== null && $newTag !== $currentTag) {
        foreach (TagRegistry::defaultParamsFor($finalTag, $finalParams) as $defName => $defValue) {
            $finalParams[$defName] = $defValue;
        }
    }
    
    // SECURITY: Strip sandbox attribute on embed tags — system enforces its own at render time
    IframeSandbox::sanitizeNodeParams($finalTag, $finalParams);
    
    // Remove params (but validate mandatory ones first)
    $mandatoryForTag = TagRegistry::MANDATORY_PARAMS[$finalTag] ?? [];
    $cannotRemove = [];
    foreach ($removeParams as $param) {
        if (in_array($param, $mandatoryForTag, true)) {
            $cannotRemove[] = $param;
        } else {
            unset($finalParams[$param]);
        }
    }
    // Nor the last param of a group the tag needs one of (a <source>'s src or srcset)
    foreach (TagRegistry::missingOneOf((string) $finalTag, $finalParams) as $group) {
        foreach ($group as $param) {
            if (in_array($param, $removeParams, true)) {
                $cannotRemove[] = $param;
            }
        }
    }

    if (!empty($cannotRemove)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Cannot remove mandatory params for <{$finalTag}>: " . implode(', ', $cannotRemove))
            ->withErrors([['field' => 'removeParams', 'cannotRemove' => $cannotRemove, 'tag' => $finalTag]]);
    }

    // A video or an audio names its file by src or by its <source> children (TagRegistry::FILE_PARAM_OR_CHILDREN): an
    // edit that takes src from one holding no <source> would leave it naming no file. One being built, with neither
    // yet, takes any other edit.
    $fileRule = TagRegistry::FILE_PARAM_OR_CHILDREN[$finalTag] ?? null;
    if ($fileRule !== null && isset($currentParams[$fileRule['param']]) && $currentParams[$fileRule['param']] !== ''
        && !TagRegistry::namesItsFile((string) $finalTag, $finalParams, $targetNode['children'] ?? [])) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Cannot remove {$fileRule['param']} from <{$finalTag}>: it holds no <{$fileRule['child']}>, so it would name no file")
            ->withErrors([['field' => 'removeParams', 'cannotRemove' => [$fileRule['param']], 'tag' => $finalTag, 'reason' => 'names_no_file']]);
    }
    
    // Validate mandatory params exist for the final tag
    $missingMandatory = [];
    foreach ($mandatoryForTag as $required) {
        if (!isset($finalParams[$required]) || $finalParams[$required] === '') {
            $missingMandatory[] = $required;
        }
    }
    
    if (!empty($missingMandatory)) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("Tag <{$finalTag}> requires params: " . implode(', ', $mandatoryForTag) . ". Missing: " . implode(', ', $missingMandatory))
            ->withErrors([['field' => 'params', 'missing' => $missingMandatory, 'tag' => $finalTag]]);
    }

    // A tag that needs one param of a group (a <source>: src or srcset, TagRegistry::MANDATORY_ONE_OF)
    $missingGroups = TagRegistry::missingOneOf((string) $finalTag, $finalParams);
    if ($missingGroups !== []) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("Tag <{$finalTag}> requires one of: " . implode(', ', $missingGroups[0]))
            ->withErrors([['field' => 'params', 'missing' => $missingGroups[0], 'oneOf' => true, 'tag' => $finalTag]]);
    }

    // No auto-generated alt translation key. `alt` is an OPTIONAL
    // translation-key param (TagRegistry::TRANSLATION_KEY_PARAMS) the author
    // picks in the editor, and it arrives in addParams like any other.
    // Generating one here would invent a key the author never chose, create an
    // empty translation entry for it, and disagree with addNode. One attribute,
    // one behaviour, and the author is the one who decides it.

    // Apply changes to the node
    $nodeIndices = array_map('intval', explode('.', $nodeId));
    $editResult = editNodeInStructure($structure, $nodeIndices, $finalTag, $finalParams, $newTextKey, $currentTag, $type, $name);
    
    if (!$editResult['success']) {
        return ApiResponse::create(400, 'operation.failed')
            ->withMessage("Failed to edit node: " . $editResult['error']);
    }
    
    $structure = $editResult['structure'];
    
    // SECURITY: depth-check the RESULT of the edit.
    if (!qs_structure_depth_ok($structure)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Structure too deeply nested (max 50 levels)")
            ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
    }

    // The whole structure this command is about to write, every node of it —
    // the edited node's final params included, which is where a second
    // spelling of an existing name would land.
    $unsafeStructureParam = qs_structure_write_error($structure, $type, $name);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // The size check on the structure before anything is written (qs_small_write_refusal).
    $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $refusal = qs_small_write_refusal([$json_file => qs_json_size($structure, $jsonFlags)]);
    if ($refusal !== null) {
        return $refusal;
    }
    // A generated text key gets an empty word in the default language, through the shared
    // writer, before the structure is written: a refused word leaves the structure as it was.
    if (!empty($editResult['textKeyGenerated'])) {
        $emptyWords = qs_translation_write_empty_words([(string) $editResult['textKey']]);
        if ($emptyWords['refused'] !== null) {
            return qs_translation_write_refusal_response($emptyWords['refused']);
        }
    }

    // Write back; a failed write takes back the word written above.
    if (!qs_json_write($json_file, $structure, $jsonFlags, LOCK_EX)) {
        qs_small_write_rollback(qs_small_write_journal());
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write structure file");
    }
    
    // Render HTML for live DOM update
    $renderedHtml = '';
    $reloadPreview = $type === 'page' && NodeNavigator::touchesRepeat($structure, $nodeId);
    if (!$reloadPreview) {
        try {
            // Build structure name for data-qs-struct attribute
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

            $renderedHtml = $renderer->renderNodeAtPath($structure, $nodeId, $structureName);
        } catch (Exception $e) {
            // Non-fatal - we can still return success without rendered HTML
            error_log("editNode: Failed to render node HTML: " . $e->getMessage());
        }
    }
    
    // Build response
    $responseData = [
        'type' => $type,
        'name' => $name,
        'nodeId' => $nodeId,
        'file' => $json_file,
        'reloadPreview' => $reloadPreview,
        'html' => $renderedHtml
    ];
    
    $changes = [];
    if ($newTag !== null && $newTag !== $currentTag) {
        $changes['tag'] = ['from' => $currentTag, 'to' => $newTag];
    }
    if (!empty($addParams)) {
        $changes['addedParams'] = array_keys($addParams);
    }
    if (!empty($removeParams)) {
        $changes['removedParams'] = array_diff($removeParams, $cannotRemove);
    }
    if ($newTextKey !== null) {
        $changes['textKey'] = $newTextKey;
    }
    
    // Include textKey generation info if applicable
    if (!empty($editResult['textKeyGenerated'])) {
        $responseData['textKeyGenerated'] = true;
        $responseData['textKey'] = $editResult['textKey'];
        $responseData['translationCreated'] = true;
    }
    
    if (!empty($changes)) {
        $responseData['changes'] = $changes;
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Node edited successfully')
        ->withData($responseData);
}

// =============================================================================
// STRUCTURE MANIPULATION
// =============================================================================

function editNodeInStructure(array $structure, array $nodeIndices, string $tag, array $params, ?string $textKey, string $currentTag = '', string $type = '', ?string $name = null): array {
    if (empty($nodeIndices)) {
        return ['success' => false, 'error' => 'Empty node indices'];
    }
    
    $ref = &$structure;
    
    // Detect if root is an array of nodes (page) or single object (component)
    // For components, the root is an object with 'tag' key, so we navigate through children
    $isRootObject = isset($structure['tag']);
    
    // Navigate to the node
    for ($i = 0; $i < count($nodeIndices); $i++) {
        $index = $nodeIndices[$i];
        
        // For root object (component), first index accesses children directly
        if ($isRootObject && $i === 0) {
            if (!isset($ref['children'][$index])) {
                return ['success' => false, 'error' => "Node not found at index {$index}"];
            }
            if ($i < count($nodeIndices) - 1) {
                // Not at the target yet, go to children of this node
                $ref = &$ref['children'][$index];
                if (!isset($ref['children'])) {
                    return ['success' => false, 'error' => 'Path interrupted: no children array'];
                }
                $ref = &$ref['children'];
            } else {
                // At the target node
                $ref = &$ref['children'][$index];
            }
        } else {
            // Standard array navigation
            if (!isset($ref[$index])) {
                return ['success' => false, 'error' => "Node not found at index {$index}"];
            }
            
            if ($i < count($nodeIndices) - 1) {
                // Not at the target yet, go to children
                $ref = &$ref[$index];
                if (!isset($ref['children'])) {
                    return ['success' => false, 'error' => 'Path interrupted: no children array'];
                }
                $ref = &$ref['children'];
            } else {
                // At the target node
                $ref = &$ref[$index];
            }
        }
    }
    
    // Apply changes
    $ref['tag'] = $tag;
    
    if (!empty($params)) {
        $ref['params'] = $params;
    } else {
        unset($ref['params']);
    }
    
    // Handle textKey change
    if ($textKey !== null) {
        // Find first textKey child and update it
        if (isset($ref['children']) && is_array($ref['children'])) {
            $found = false;
            foreach ($ref['children'] as &$child) {
                if (isset($child['textKey']) && !isset($child['tag']) && !isset($child['component'])) {
                    $child['textKey'] = $textKey;
                    $found = true;
                    break;
                }
            }
            // If no textKey child found and tag is a container, add one
            if (!$found && TagRegistry::isContainer($tag)) {
                array_unshift($ref['children'], ['textKey' => $textKey]);
            }
        } elseif (TagRegistry::isContainer($tag)) {
            // No children array, create one with textKey
            $ref['children'] = [['textKey' => $textKey]];
        }
    }
    
    // If changing to self-closing tag, remove children
    if (TagRegistry::isSelfClosing($tag)) {
        unset($ref['children']);
    }
    // If changing FROM self-closing TO container tag, auto-generate textKey
    elseif (TagRegistry::isSelfClosing($currentTag) && 
            TagRegistry::isContainer($tag) && 
            !isset($ref['children'])) {
        // Generate a textKey like addNode does
        $prefix = $name ?: $type;
        $generatedTextKey = generateUniqueTextKey($structure, $prefix);
        $ref['children'] = [['textKey' => $generatedTextKey]];
        
        // Its empty word is written by the command, in the default language through the
        // shared writer (qs_translation_write_empty_words()), before the structure.
        return ['success' => true, 'structure' => $structure, 'textKeyGenerated' => true, 'textKey' => $generatedTextKey];
    }
    
    return ['success' => true, 'structure' => $structure];
}

// =============================================================================
// DIRECT EXECUTION
// =============================================================================

if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_editNode($trimParams->params(), $trimParams->additionalParams())->send();
}
