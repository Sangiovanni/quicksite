<?php
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * addNode - Adds a new HTML tag node to a structure
 * 
 * @method POST
 * @url /management/addNode
 * @auth required
 * @permission content.write
 * 
 * Inserts a new tag node at a specified position with:
 * - Tag-specific mandatory parameters (href for <a>, src/alt for <img>, etc.)
 * - Auto-generated textKey for content (creates empty translation entry)
 * - Smart handling of position "inside" (moves existing text children)
 * 
 * NOTE: For components, use addComponentToNode command instead.
 */

// =============================================================================
// TAG CLASSIFICATION CONSTANTS — sourced from TagRegistry
// =============================================================================

// =============================================================================
// HELPER FUNCTIONS
// =============================================================================

function findDirectTextKeyChildren(array $children): array {
    $indices = [];
    foreach ($children as $index => $child) {
        if (isset($child['textKey']) && !isset($child['tag']) && !isset($child['component'])) {
            $indices[] = $index;
        }
    }
    return $indices;
}

// =============================================================================
// MAIN COMMAND FUNCTION
// =============================================================================

function __command_addNode(array $params = [], array $urlParams = []): ApiResponse {
    // Required parameters
    if (!isset($params['type'])) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameter: type')
            ->withErrors([['field' => 'type', 'reason' => 'missing']]);
    }
    if (!isset($params['targetNodeId'])) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameter: targetNodeId')
            ->withErrors([['field' => 'targetNodeId', 'reason' => 'missing']]);
    }
    // nodeKind selects what we're adding: a tag element (default) or a bare
    // text node ({textKey: ...}). Text nodes get their textKey from
    // textValue (raw → "__RAW__"+value, key → generated key + value written
    // as the translation), and skip the tag-required check below.
    $nodeKind = $params['nodeKind'] ?? 'tag';
    if (!in_array($nodeKind, ['tag', 'text'], true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid nodeKind. Must be 'tag' or 'text'")
            ->withErrors([['field' => 'nodeKind', 'value' => $nodeKind, 'allowed' => ['tag', 'text']]]);
    }
    if ($nodeKind === 'tag' && !isset($params['tag'])) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("tag is required for nodeKind='tag'. For components use addComponentToNode; for bare text nodes set nodeKind='text' + textValue.")
            ->withErrors([['field' => 'tag', 'reason' => 'missing']]);
    }

    // Each value of its kind, before any of them is read.
    $refusal = qs_param_type_refusal($params, ['tag', 'textKey', 'textValue'], ['params'])
        ?? qs_one_value_refusal($params['params'] ?? [], 'params');
    if ($refusal !== null) {
        return $refusal;
    }

    $type = $params['type'];
    $name = $params['name'] ?? null;
    $targetNodeId = $params['targetNodeId'];
    $position = $params['position'] ?? 'after';
    $tag = $params['tag'] ?? '';
    $nodeParams = $params['params'] ?? [];

    $textKey = $params['textKey'] ?? null;
    // Text-node mode params (only used when nodeKind === 'text'). When
    // textRaw is false, the textKey is provided by the client (the text-key
    // picker handles key creation + translation write itself).
    $textValue = isset($params['textValue']) ? (string) $params['textValue'] : '';
    $refusal = qs_param_type_refusal($params, [], [], ['textRaw']);
    if ($refusal !== null) {
        return $refusal;
    }
    $textRaw = qs_param_yes($params, 'textRaw');
    
    // Reserved params (translatable attributes) are dropped, except a translation-key param
    // the tag declares (an iframe's title): TagRegistry::withoutReservedParams().
    if (is_array($nodeParams)) {
        $nodeParams = TagRegistry::withoutReservedParams($tag, $nodeParams);
    }
    
    // SECURITY: Validate no reserved data-qs-* attributes
    // These are auto-generated by QuickSite for Visual Editor functionality
    $reservedQsParam = findReservedQsParam($nodeParams);
    if ($reservedQsParam !== null) {
        return ApiResponse::create(400, 'validation.reserved_attribute')
            ->withMessage("Cannot use reserved attribute '{$reservedQsParam}'. Attributes starting with 'data-qs-' are reserved for QuickSite. Use a different prefix like 'data-custom-' or 'data-app-'.")
            ->withErrors([['field' => 'params.' . $reservedQsParam, 'reason' => 'reserved_attribute']]);
    }
    
    // SECURITY: Strip sandbox attribute on embed tags — system enforces its own at render time
    IframeSandbox::sanitizeNodeParams($tag, $nodeParams);

    // SECURITY: reject a malformed attribute
    // NAME, a raw on* handler, and a dangerous URL scheme on write — the
    // renderer and the compiler enforce the same at render/build time; this is
    // the reject-on-store companion so stored JSON stays clean.
    $unsafeParam = firstUnsafeParam($nodeParams);
    if ($unsafeParam !== null) {
        return ApiResponse::create(400, 'validation.unsafe_param')
            ->withMessage($unsafeParam)
            ->withErrors([['field' => 'params', 'reason' => 'unsafe_value']]);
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
    
    // Handle special 'root' targetNodeId (add child to structure root)
    $isRootTarget = ($targetNodeId === 'root');
    if ($isRootTarget) {
        // Force position to 'inside' when targeting root
        $position = 'inside';
    } elseif (!RegexPatterns::match('node_id', $targetNodeId)) {
        // Validate node ID format
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid targetNodeId format. Use dot notation like '0.2.1' or 'root'")
            ->withErrors([RegexPatterns::validationError('node_id', 'targetNodeId', $targetNodeId)]);
    }
    
    // Validate position: inside puts the node first in the target, inside-end last (the
    // editor's Text tab adds there, so a sentence grows in the order it is written).
    if (!in_array($position, ['before', 'after', 'inside', 'inside-end'], true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid position. Must be 'before', 'after', 'inside' or 'inside-end'")
            ->withErrors([['field' => 'position', 'value' => $position]]);
    }
    
    // Validate tag — security check first (only for tag nodes; text nodes
    // have no tag). MANDATORY_PARAMS / DEFAULT_PARAMS / input-wizard below
    // are tag-keyed and naturally skip when $tag is empty.
    if ($nodeKind === 'tag') {
        if (TagRegistry::isBlocked($tag)) {
            return ApiResponse::create(400, 'validation.blocked_tag')
                ->withMessage("Tag '{$tag}' is blocked for security reasons.")
                ->withErrors([['field' => 'tag', 'value' => $tag]]);
        }
        if (!TagRegistry::isAllowed($tag)) {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage("Invalid tag '{$tag}'.")
                ->withErrors([['field' => 'tag', 'value' => $tag]]);
        }
    }
    
    // Validate mandatory params for tag
    if (isset(TagRegistry::MANDATORY_PARAMS[$tag])) {
        $missing = [];
        foreach (TagRegistry::MANDATORY_PARAMS[$tag] as $requiredParam) {
            if (!isset($nodeParams[$requiredParam]) || $nodeParams[$requiredParam] === '') {
                $missing[] = $requiredParam;
            }
        }
        if (!empty($missing)) {
            return ApiResponse::create(400, 'validation.required')
                ->withMessage("Tag <{$tag}> requires params: " . implode(', ', TagRegistry::MANDATORY_PARAMS[$tag]))
                ->withErrors([['field' => 'params', 'missing' => $missing, 'tag' => $tag]]);
        }
    }

    // A tag that needs one param of a group (a <source>: src or srcset, TagRegistry::MANDATORY_ONE_OF)
    $missingGroups = is_string($tag) ? TagRegistry::missingOneOf($tag, is_array($nodeParams) ? $nodeParams : []) : [];
    if ($missingGroups !== []) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("Tag <{$tag}> requires one of: " . implode(', ', $missingGroups[0]))
            ->withErrors([['field' => 'params', 'missing' => $missingGroups[0], 'oneOf' => true, 'tag' => $tag]]);
    }
    
    // No `alt = ''` placeholder. `alt` is an OPTIONAL translation-key param
    // (TagRegistry::TRANSLATION_KEY_PARAMS), chosen by the author through the
    // editor's key picker and passed in `params` like any other. A literal empty
    // string written here, while editNode generates a translation key for the
    // same attribute, would give one attribute two meanings, neither of them
    // asked for. Nothing is invented on the author's behalf: no alt chosen means
    // no alt attribute.

    // Tag defaults: params a new node needs to be USABLE, as opposed to
    // valid. <video src="…"> is valid HTML and renders as a blank rectangle
    // with no play button; <audio src="…"> renders as nothing at all. Merged
    // only where the author supplied nothing, so this never overrides a choice.
    foreach (TagRegistry::defaultParamsFor($tag, $nodeParams) as $defaultName => $defaultValue) {
        $nodeParams[$defaultName] = $defaultValue;
    }

    // <input> wizard: require `name` for any input
    // type that participates in form submission. Submit/reset/button
    // are user-action triggers; hidden values are programmatic — all
    // four are exempt.
    if ($tag === 'input') {
        $inputType = $nodeParams['type'] ?? '';
        $exemptTypes = ['submit', 'reset', 'button', 'hidden'];
        if (!in_array($inputType, $exemptTypes, true)
            && (!isset($nodeParams['name']) || trim((string)$nodeParams['name']) === '')) {
            return ApiResponse::create(400, 'validation.required')
                ->withMessage("Input of type '{$inputType}' requires a 'name' attribute to be submitted with the form.")
                ->withErrors([[
                    'field' => 'params.name',
                    'reason' => 'required_for_input_type',
                    'tag' => 'input',
                    'type' => $inputType,
                ]]);
        }
    }

    // (Removed) auto-generated textKey on add. Tag elements come in empty;
    // an explicit params.textKey is still honoured as a tag child below. The
    // dedicated Text-node mode (nodeKind === 'text') handles text inserts.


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
    
    // Verify target node exists
    if ($isRootTarget) {
        // Root target = the structure itself
        $targetNode = $structure;
    } else {
        $targetNode = NodeNavigator::getNode($structure, $targetNodeId);
        if ($targetNode === null) {
            return ApiResponse::create(404, 'node.not_found')
                ->withMessage("Target node not found at: {$targetNodeId}");
        }
    }
    
    // Check if we'll be moving existing textKey children (for "inside" position).
    // Only applies to tag/container inserts — irrelevant when inserting a bare
    // text node (the new node has no children to move into).
    // A component's plain root takes its elements as a page does, side by side: its text stays where it is.
    $movedTextKeys = [];
    $willMoveTextKeys = false;
    $besideText = $isRootTarget && $type === 'component' && NodeNavigator::isPlainRoot($structure);
    if ($nodeKind !== 'text' && $position === 'inside' && !$besideText && isset($targetNode['children']) && is_array($targetNode['children'])) {
        $movedTextKeys = findDirectTextKeyChildren($targetNode['children']);
        $willMoveTextKeys = !empty($movedTextKeys);
    }
    
    // Build new node — tag element (default) or bare text node.
    if ($nodeKind === 'text') {
        if ($textRaw) {
            // Raw literal — no translation entry, the value lives in the key.
            $finalTextKey = '__RAW__' . $textValue;
        } else {
            // Translation key — the client picks or creates it via the
            // text-key picker (which calls setTranslationKeys itself to write
            // the value). We just receive the chosen textKey and insert it;
            // no server-side key-gen / translation write is needed.
            $clientTextKey = isset($params['textKey']) ? (string) $params['textKey'] : '';
            if ($clientTextKey === '') {
                return ApiResponse::create(400, 'validation.required')
                    ->withMessage("textKey is required for nodeKind='text' when textRaw is false (provided by the text-key picker on the client).")
                    ->withErrors([['field' => 'textKey', 'reason' => 'missing_for_text_key']]);
            }
            $finalTextKey = $clientTextKey;
        }
        $newNode = ['textKey' => $finalTextKey];
    } else {
        $newNode = ['tag' => $tag];
        if (!empty($nodeParams)) $newNode['params'] = $nodeParams;

        // For container tags, initialize children array. If textKey is set,
        // add it as a child node (NOT at same level as tag), unless we're
        // moving existing textKey children.
        if (TagRegistry::isContainer($tag)) {
            $newNode['children'] = [];
            if (!empty($textKey) && !$willMoveTextKeys) {
                $newNode['children'][] = ['textKey' => $textKey];
            }
        }
    }
    
    // Insert node
    if ($isRootTarget) {
        // A list root takes the node as its first entry, a node root as its first
        // child (NodeNavigator::insertAtRoot, the rule every root insert shares).
        $insertResult = NodeNavigator::insertAtRoot($structure, $newNode, $movedTextKeys, $type === 'component');
    } else {
        // Before / after / inside the target (NodeNavigator::insertAt, the rule every
        // positional insert shares); inside, the target's text children move into the
        // new node first.
        $insertResult = NodeNavigator::insertAt($structure, $targetNodeId, $newNode, $position, $movedTextKeys);
    }
    
    if (!$insertResult['success']) {
        return ApiResponse::create(400, 'operation.failed')
            ->withMessage("Failed to insert node: " . $insertResult['error']);
    }
    
    $structure = $insertResult['structure'];
    $newNodeId = $insertResult['newNodeId'];
    
    // SECURITY: depth-check the RESULT, not the request — one node per
    // request means a request-side check never fires while the page still walks
    // past the limit.
    if (!qs_structure_depth_ok($structure)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Structure too deeply nested (max 50 levels)")
            ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
    }

    // The whole structure this command is about to write, every node of it.
    $unsafeStructureParam = qs_structure_write_error($structure, $type, $name);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Write back, unless the structure would pass its size cap or grow while the
    // owner is over quota (qs_small_write_refusal)
    $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $refusal = qs_small_write_refusal([$json_file => qs_json_size($structure, $jsonFlags)]);
    if ($refusal !== null) {
        return $refusal;
    }
    if (!qs_json_write($json_file, $structure, $jsonFlags, LOCK_EX)) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write structure file");
    }
    
    // Render HTML for live DOM update
    $renderedHtml = '';
    $reloadPreview = $type === 'page' && NodeNavigator::touchesRepeat($structure, $newNodeId);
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

            $renderedHtml = $renderer->renderNodeAtPath($structure, $newNodeId, $structureName);
        } catch (Exception $e) {
            // Non-fatal - we can still return success without rendered HTML
            error_log("Failed to render node HTML: " . $e->getMessage());
        }
    }
    
    // Response
    $responseData = [
        'type' => $type,
        'name' => $name,
        'newNodeId' => $newNodeId,
        'newNode' => $newNode,
        'position' => $position,
        'targetNodeId' => $targetNodeId,
        'file' => $json_file,
        'reloadPreview' => $reloadPreview,
        'html' => $renderedHtml
    ];
    
    // (No alt-key block here, and none in editNode either. `alt` is
    // an optional translation-key param the author picks; no command invents
    // one, so neither has a key to report.)

    if ($willMoveTextKeys) {
        $responseData['movedTextKeyChildren'] = count($movedTextKeys);
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Node added successfully')
        ->withData($responseData);
}

// =============================================================================
// DIRECT EXECUTION
// =============================================================================

if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_addNode($trimParams->params(), $trimParams->additionalParams())->send();
}
