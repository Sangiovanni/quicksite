<?php
/**
 * duplicateNode - Duplicate a node with new translation keys
 * 
 * @method POST
 * @url /management/duplicateNode
 * @auth required
 * @permission content.write
 * 
 * Creates a deep copy of a node and all its children, generating new
 * translation keys for all textKey and translatable attributes (alt, title, etc).
 * Optionally copies translation values from the source to the new keys. A raw
 * value (`__RAW__`) is copied as it is: it is no key.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php'; // writeTranslationsToFile, qs_translation_write_empty_words

/**
 * Get all existing translation keys from default.json
 */
function getExistingTranslationKeys(): array {
    $translationFile = PROJECT_PATH . '/translate/default.json';
    if (!file_exists($translationFile)) {
        return [];
    }
    
    $content = @file_get_contents($translationFile);
    if ($content === false) {
        return [];
    }
    
    $translations = json_decode($content, true);
    if (!is_array($translations)) {
        return [];
    }
    
    return flattenKeysRecursive($translations);
}

/**
 * Flatten nested array keys into dot notation
 */
function flattenKeysRecursive(array $arr, string $prefix = ''): array {
    $keys = [];
    foreach ($arr as $key => $value) {
        $fullKey = $prefix === '' ? $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $keys = array_merge($keys, flattenKeysRecursive($value, $fullKey));
        } else {
            $keys[] = $fullKey;
        }
    }
    return $keys;
}

/**
 * Generate a new unique text key based on prefix
 */
function generateNextTextKey(string $prefix, array &$existingKeys): string {
    // A number held as a group counts as taken too (a copied attribute's `<prefix>.itemN.alt`):
    // the next word must not land where a group of words is.
    $pattern = '/^' . preg_quote($prefix, '/') . '\.item(\d+)(?:\.|$)/D';
    $maxN = 0;
    
    foreach ($existingKeys as $key) {
        if (preg_match($pattern, $key, $matches)) {
            $maxN = max($maxN, (int)$matches[1]);
        }
    }
    
    $newKey = $prefix . '.item' . ($maxN + 1);
    // Add to existing keys to prevent collision in same batch
    $existingKeys[] = $newKey;
    
    return $newKey;
}

/**
 * The copies' words, written through the shared translation writer (its clash check, its size check, its copy
 * into default.json) once the structure has passed its checks and before it is written. With copyTranslations,
 * each new key takes the original's word in every project language that holds one, read where that language's
 * pages read it (qs_translation_write_languages()), the default language first; a new key the default language
 * holds no word for gets an empty one there, so default.json, which the next numbers are read from, holds every
 * key this command makes. Without copyTranslations, an empty word in the default language, as editNode and
 * addComponentToNode give theirs.
 *
 * @param list<array{0: string, 1: string}> $pairs each original key and the key of its copy, in order
 * @return ApiResponse|null the refusal to answer (every word written taken back), or null once every word is written
 */
function duplicateNodeWriteWords(array $pairs, bool $copyValues): ?ApiResponse {
    if ($pairs === []) {
        return null;
    }
    if (!$copyValues) {
        $empty = qs_translation_write_empty_words(array_map(static fn(array $pair) => $pair[1], $pairs));
        return $empty['refused'] !== null ? qs_translation_write_refusal_response($empty['refused']) : null;
    }
    $default = qs_project_default_language();
    foreach (qs_translation_write_languages() as ['lang' => $lang, 'source' => $source]) {
        $flat = [];
        foreach ($pairs as [$oldKey, $newKey]) {
            $word = translationGetKey($source, $oldKey);
            if ($word !== null) {
                $flat[$newKey] = $word;
            } elseif ($lang === $default) {
                $flat[$newKey] = '';
            }
        }
        if ($flat === []) {
            continue;
        }
        $written = writeTranslationsToFile($lang, convertDotNotationToNested($flat), false);
        if (!$written['ok']) {
            return qs_translation_write_refusal_response($written);
        }
    }
    return null;
}

/**
 * Write a duplicate, for both of its paths (a node, a component's root): the copies' words first
 * (duplicateNodeWriteWords(): a refusal leaves every file as it was), then the structure under the size
 * check (qs_small_write_guard), whose refusal takes the words back too, as a failed structure write does.
 *
 * @return ApiResponse|null the answer when something was refused or failed (every file as it was), or null once written
 */
function duplicateNodeWrite(string $jsonFile, string $jsonContent, array $pairs, bool $copyValues): ?ApiResponse {
    $wordsRefused = duplicateNodeWriteWords($pairs, $copyValues);
    if ($wordsRefused !== null) {
        return $wordsRefused;
    }
    if (!qs_small_write_guard($jsonFile, strlen($jsonContent))) {
        return qs_small_write_refused();
    }
    if (file_put_contents($jsonFile, $jsonContent, LOCK_EX) === false) {
        qs_small_write_rollback(qs_small_write_journal());
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write structure file');
    }
    return null;
}

/**
 * Recursively process a node and replace translation keys
 * 
 * @param array $node The node to process
 * @param string $prefix The key prefix for this structure
 * @param array &$existingKeys Reference to existing keys (updated as new keys are created)
 * @param array &$keyMappings Track old->new key mappings for reporting
 * @param array &$pairs Every original key and its copy's key, in order (duplicateNodeWriteWords() writes their words)
 * @return array The processed node with new keys
 */
function processNodeTranslationKeys(
    array $node,
    string $prefix,
    array &$existingKeys,
    array &$keyMappings,
    array &$pairs
): array {
    // Process textKey. A raw or literal text is copied as written: no key is made for it
    // and nothing is translated (qs_is_literal_text()).
    if (isset($node['textKey']) && is_string($node['textKey']) && !qs_is_literal_text($node['textKey'])) {
        $oldKey = $node['textKey'];
        $newKey = generateNextTextKey($prefix, $existingKeys);
        $node['textKey'] = $newKey;
        $pairs[] = [$oldKey, $newKey];
        $keyMappings[$oldKey] = $newKey;
    }
    
    // Process translatable attributes in params: each gets a new key, numbered in the order of
    // TagRegistry's list
    if (isset($node['params']) && is_array($node['params'])) {
        foreach (TagRegistry::TRANSLATABLE_ATTRIBUTES as $attr) {
            if (isset($node['params'][$attr]) && is_string($node['params'][$attr])
                && !qs_is_literal_text($node['params'][$attr])
                && !str_contains($node['params'][$attr], '{{row:')) {
                $oldKey = $node['params'][$attr];
                // Only process if it looks like a translation key (has dots, not a URL)
                if (strpos($oldKey, '.') !== false && !preg_match('/^https?:/', $oldKey)) {
                    $newKey = generateNextTextKey($prefix, $existingKeys);
                    // Append .alt/.title/etc suffix for alt-type keys
                    $newKey .= '.' . $attr;
                    $existingKeys[] = $newKey; // Also track the suffixed key
                    $node['params'][$attr] = $newKey;
                    $pairs[] = [$oldKey, $newKey];
                    $keyMappings[$oldKey] = $newKey;
                }
            }
        }
    }
    
    // Recursively process children
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $i => $child) {
            if (is_array($child)) {
                $node['children'][$i] = processNodeTranslationKeys(
                    $child, $prefix, $existingKeys, $keyMappings, $pairs
                );
            }
        }
    }
    
    return $node;
}

/**
 * Command function for duplicateNode
 * 
 * @param array $params Body parameters: type, name?, nodeId, copyTranslations?
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_duplicateNode(array $params = [], array $urlParams = []): ApiResponse {
    // Validate required parameters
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
    
    $type = $params['type'];
    $name = $params['name'] ?? null;
    $nodeId = $params['nodeId'];
    $refusal = qs_param_type_refusal($params, [], [], ['copyTranslations']);
    if ($refusal !== null) {
        return $refusal;
    }
    $copyTranslations = qs_param_yes($params, 'copyTranslations', true);
    
    // Validate type
    $allowed_types = ['menu', 'footer', 'page', 'component'];
    if (!in_array($type, $allowed_types, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid type. Must be one of: " . implode(', ', $allowed_types))
            ->withErrors([['field' => 'type', 'value' => $type, 'allowed' => $allowed_types]]);
    }
    
    // Name required for page/component
    if (($type === 'page' || $type === 'component') && ($name === null || $name === '')) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("Missing required parameter: name (required when type is {$type})")
            ->withErrors([['field' => 'name', 'reason' => "required for type={$type}"]]);
    }
    
    // Handle special 'root' nodeId
    $isRootTarget = ($nodeId === 'root');
    if ($isRootTarget) {
        if ($type !== 'component') {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage('Root duplication is only supported for components');
        }
    } elseif (!RegexPatterns::match('node_id', $nodeId)) {
        // Validate node ID format
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid nodeId format. Use dot notation like '0.2.1'")
            ->withErrors([RegexPatterns::validationError('node_id', 'nodeId', $nodeId)]);
    }
    
    // Build file path: a page by the one page-name rule, a component by the one
    // component-name rule.
    if ($type === 'page') {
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
    
    // Read existing structure
    if (!file_exists($json_file)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Structure file not found")
            ->withData(['file' => $json_file]);
    }
    
    $content = @file_get_contents($json_file);
    if ($content === false) {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage("Failed to read structure file");
    }
    
    $structure = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Invalid JSON in structure file: " . json_last_error_msg());
    }
    
    // Handle root duplication for components: duplicate all children
    if ($isRootTarget) {
        $children = $structure['children'] ?? [];
        if (empty($children)) {
            return ApiResponse::create(400, 'operation.failed')
                ->withMessage('Component root has no children to duplicate');
        }
        
        // Determine key prefix
        $keyPrefix = 'component.' . $name;
        $existingKeys = getExistingTranslationKeys();
        $totalKeyMappings = [];
        $pairs = [];
        $clonedChildren = [];
        
        foreach ($children as $child) {
            $cloned = json_decode(json_encode($child), true);
            if (is_array($cloned)) {
                removeNodeIdFields($cloned);
                $keyMappings = [];
                $processed = processNodeTranslationKeys($cloned, $keyPrefix, $existingKeys, $keyMappings, $pairs);
                $clonedChildren[] = $processed;
                $totalKeyMappings = array_merge($totalKeyMappings, $keyMappings);
                // Update existing keys with newly created ones to avoid conflicts
                foreach ($keyMappings as $old => $new) {
                    $existingKeys[] = $new;
                }
            }
        }
        
        // Append cloned children to structure
        $firstNewIndex = count($structure['children']);
        foreach ($clonedChildren as $clonedChild) {
            $structure['children'][] = $clonedChild;
        }
        
        // SECURITY: depth-check the RESULT of the duplicate.
        if (!qs_structure_depth_ok($structure)) {
            return ApiResponse::create(400, 'validation.invalid_format')
                ->withMessage('Structure too deeply nested (max 50 levels)')
                ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
        }

        // The whole structure about to be written, every node of it.
        $unsafeStructureParam = qs_structure_write_error($structure, 'component', $name);
        if ($unsafeStructureParam !== null) {
            return qs_unsafe_structure_param_response($unsafeStructureParam);
        }

        // Write back
        $json_content = json_encode($structure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json_content === false) {
            return ApiResponse::create(500, 'server.internal_error')
                ->withMessage('Failed to encode structure to JSON');
        }
        $failed = duplicateNodeWrite($json_file, $json_content, $pairs, (bool) $copyTranslations);
        if ($failed !== null) {
            return $failed;
        }
        
        $newNodeId = (string)$firstNewIndex;
        
        return ApiResponse::create(200, 'operation.success')
            ->withMessage('Component children duplicated successfully')
            ->withData([
                'type' => $type,
                'name' => $name,
                'sourceNodeId' => 'root',
                'newNodeId' => $newNodeId,
                'translationKeysMapped' => count($totalKeyMappings),
                'keyMappings' => $totalKeyMappings,
                'translationsCopied' => $copyTranslations,
                'html' => '' // Full reload needed for root duplication
            ]);
    }
    
    // Get the source node
    $sourceNode = NodeNavigator::getNode($structure, $nodeId);
    if ($sourceNode === null) {
        return ApiResponse::create(404, 'node.not_found')
            ->withMessage("Node not found at: {$nodeId}")
            ->withErrors([['field' => 'nodeId', 'value' => $nodeId]]);
    }
    
    // Deep clone the node
    $clonedNode = json_decode(json_encode($sourceNode), true);
    
    // Remove _nodeId fields if present
    removeNodeIdFields($clonedNode);
    
    // Determine key prefix based on structure type
    if (($type === 'page' || $type === 'component') && $name) {
        $keyPrefix = $type === 'component' ? 'component.' . $name : $name;
    } else {
        $keyPrefix = $type;
    }
    
    // Get existing keys and process the cloned node
    $existingKeys = getExistingTranslationKeys();
    $keyMappings = [];
    $pairs = [];

    $processedNode = processNodeTranslationKeys(
        $clonedNode,
        $keyPrefix,
        $existingKeys,
        $keyMappings,
        $pairs
    );
    
    // Insert the processed node after the source (NodeNavigator::insertAt, the rule
    // every positional insert shares)
    $insertResult = NodeNavigator::insertAt($structure, (string) $nodeId, $processedNode, 'after');
    
    if (!$insertResult['success']) {
        return ApiResponse::create(400, 'operation.failed')
            ->withMessage("Failed to insert duplicated node: " . ($insertResult['error'] ?? 'Unknown error'));
    }
    
    // SECURITY: depth-check the RESULT of the duplicate.
    if (!qs_structure_depth_ok($insertResult['structure'])) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Structure too deeply nested (max 50 levels)")
            ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
    }

    // The whole structure about to be written, every node of it.
    $unsafeStructureParam = qs_structure_write_error($insertResult['structure'], $type, $name);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Write back to file
    $json_content = json_encode($insertResult['structure'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json_content === false) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Failed to encode structure to JSON");
    }

    $failed = duplicateNodeWrite($json_file, $json_content, $pairs, (bool) $copyTranslations);
    if ($failed !== null) {
        return $failed;
    }
    
    $newNodeId = $insertResult['newNodeId'];
    
    // Render HTML for live DOM update
    $renderedHtml = '';
    $reloadPreview = $type === 'page' && NodeNavigator::touchesRepeat($insertResult['structure'], $newNodeId);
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

            $renderedHtml = $renderer->renderNodeAtPath($insertResult['structure'], $newNodeId, $structureName);
        } catch (Exception $e) {
            // Non-fatal - we can still return success without rendered HTML
            error_log("Failed to render duplicated node HTML: " . $e->getMessage());
        }
    }
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Node duplicated successfully')
        ->withData([
            'type' => $type,
            'name' => $name,
            'sourceNodeId' => $nodeId,
            'newNodeId' => $newNodeId,
            'translationKeysMapped' => count($keyMappings),
            'keyMappings' => $keyMappings,
            'translationsCopied' => $copyTranslations,
            'reloadPreview' => $reloadPreview,
            'html' => $renderedHtml
        ]);
}

/**
 * Recursively remove _nodeId fields from a node structure
 */
function removeNodeIdFields(array &$node): void {
    unset($node['_nodeId']);
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as &$child) {
            if (is_array($child)) {
                removeNodeIdFields($child);
            }
        }
    }
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    $params = $trimParametersManagement->params();
    __command_duplicateNode($params, [])->send();
}
