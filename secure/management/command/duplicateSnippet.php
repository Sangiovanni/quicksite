<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * duplicateSnippet - Duplicate a snippet to project snippets
 * 
 * @method POST
 * @url /management/duplicateSnippet
 * @auth required
 * @permission content.write
 * @param string $id Required - Source snippet ID to duplicate
 * @param string $newId Optional - New snippet ID (defaults to original-copy)
 * @param string $newName Optional - New display name (defaults to "Copy of [original]")
 * @param string $project Optional echo of the project id in the URL
 * 
 * Duplicates a snippet (usually core) to the project's snippets folder.
 * This is the only way to get an editable copy of core snippets.
 * CSS is NOT copied for user snippets - they should use project styles.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/SnippetManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_duplicateSnippet(array $params = [], array $urlParams = []): ApiResponse {
    // qs_param_string: an ARRAY here would reach a string-typed sink as a TypeError.
    $sourceId = qs_param_string($params, 'id');
    $newId = $params['newId'] ?? null;
    $newName = $params['newName'] ?? null;
    $refusal = qs_param_type_refusal($params, ['newId', 'newName', 'project']);
    if ($refusal !== null) {
        return $refusal;
    }
    // CONTAINMENT: both the source read and the duplicate WRITE are BOUND
    // to the URL marker the dispatcher authorized; a body `project` is an optional
    // echo that must match (never a free choice of target, nor a fall back to an
    // installation-wide default project).
    $bound = qs_bind_marker_project($params, 'duplicateSnippet');
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    if (!$sourceId) {
        return ApiResponse::create(400, 'snippets.id_required')
            ->withMessage('Source snippet ID is required');
    }

    // Get source snippet
    $sourceSnippet = getSnippetById($sourceId, $projectName);
    
    // The caller's own library is asked twice: for the source, and for the new id.
    $refusal = qs_personal_snippets_refusal();
    if ($refusal !== null) {
        return $refusal;
    }

    if ($sourceSnippet === null) {
        return ApiResponse::create(404, 'snippets.source_not_found')
            ->withMessage('Source snippet not found: ' . $sourceId);
    }
    
    // Generate new ID and name if not provided
    if (!$newId) {
        $newId = $sourceId . '-copy';
        // If that already exists, add number
        $counter = 2;
        while (findSnippetInPath($newId, getProjectSnippetsPath($projectName), 'project') !== null) {
            $newId = $sourceId . '-copy-' . $counter;
            $counter++;
        }
    }
    
    if (!$newName) {
        // A stored name that is no text (a snippet an archive brought) is not one to repeat: the id is.
        $newName = 'Copy of ' . (is_scalar($sourceSnippet['name'] ?? null) ? $sourceSnippet['name'] : $sourceId);
    }
    
    // Validate new ID format
    if (!qs_is_snippet_id((string) $newId)) {
        return ApiResponse::create(400, 'snippets.invalid_id')
            ->withMessage('New ID must start with a letter and contain only letters, numbers, dashes, and underscores');
    }
    
    // Check if new ID already exists in the project or in the caller's OWN
    // personal library (not one flat installation-wide directory, which would
    // make it an existence oracle over every user's snippets).
    $existing = findSnippetInPath($newId, getProjectSnippetsPath($projectName), 'project');
    if ($existing === null) {
        $personalSnippetsPath = getPersonalSnippetsPath();
        if ($personalSnippetsPath !== null) {
            $existing = findSnippetInPath($newId, $personalSnippetsPath, 'personal');
        }
    }
    if ($existing !== null) {
        return ApiResponse::create(409, 'snippets.already_exists')
            ->withMessage('A snippet with ID "' . $newId . '" already exists');
    }
    
    // The category is the folder the copy is written in, so it is one of QuickSite's: a stored
    // one that is not (a snippet an archive brought) takes the default.
    $category = $sourceSnippet['category'] ?? null;
    if (qs_snippet_category_refusal($category) !== null) {
        $category = SNIPPET_DEFAULT_CATEGORY;
    }

    // Build new snippet (copy structure and translations, re-extract CSS)
    $newSnippet = [
        'id' => $newId,
        'name' => $newName,
        'category' => $category,
        'description' => is_scalar($sourceSnippet['description'] ?? null) ? $sourceSnippet['description'] : '',
        'structure' => $sourceSnippet['structure']
    ];
    
    // Copy translations if present
    if (!empty($sourceSnippet['translations'])) {
        $newSnippet['translations'] = $sourceSnippet['translations'];
    }
    
    // Extract CSS selectors and matching rules from project stylesheet
    $cssResult = extractSnippetCss($sourceSnippet['structure'], $projectName);
    if (!empty($cssResult['selectors']['classes']) || !empty($cssResult['selectors']['ids'])) {
        $newSnippet['selectors'] = $cssResult['selectors'];
    }
    if (!empty($cssResult['css'])) {
        $newSnippet['css'] = $cssResult['css'];
    }
    
    // The copy is a new stored structure, so it is checked like any other write.
    $unsafeStructureParam = qs_first_unsafe_structure_param($newSnippet['structure']);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Save new snippet
    $result = saveProjectSnippet($newSnippet, $projectName);

    if (!$result['success']) {
        if (!empty($result['refused'])) {
            return qs_small_write_refused();
        }
        return ApiResponse::create(500, 'snippets.save_failed')
            ->withMessage($result['error']);
    }
    
    return ApiResponse::create(201, 'snippets.duplicate_success')
        ->withMessage('Snippet duplicated: ' . $newName)
        ->withData([
            'sourceId' => $sourceId,
            'newId' => $newId,
            'name' => $newName,
            'category' => $newSnippet['category'],
            'path' => $result['path'],
            'project' => $projectName,
            'note' => $sourceSnippet['source'] === 'core'
                ? 'Core snippet CSS not copied. Adapt classes to use your project styles.'
                : null
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_duplicateSnippet($trimParams->params(), $trimParams->additionalParams())->send();
}
