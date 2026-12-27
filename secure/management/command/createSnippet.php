<?php
/**
 * createSnippet - Create a new project snippet
 * 
 * @method POST
 * @url /management/createSnippet
 * @auth required
 * @permission content.write
 * @param string $id Required - Unique snippet ID
 * @param string $name Required - Display name
 * @param string $category Optional - Category: one of qs_snippet_categories() (default other)
 * @param string $description Optional - Description text
 * @param object $structure Required - Structure JSON (like components)
 * @param object $translations Optional - Translation keys by language
 * @param string $project Optional echo of the project id in the URL
 * @param string $scope Optional - 'project' (default) or 'personal' (the caller's
 *               own library, reusable across THEIR projects). Any other value is
 *               refused, and so is 'personal' to an agent that calls for them.
 *
 * Creates a new snippet in the project's snippets folder, or in the caller's own
 * personal library when scope=personal.
 * User snippets cannot have CSS field (they use project styles).
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/SnippetManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_first_unrenderable_tag
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_createSnippet(array $params = [], array $urlParams = []): ApiResponse {
    $snippetId = $params['id'] ?? null;
    $name = $params['name'] ?? null;
    $category = $params['category'] ?? SNIPPET_DEFAULT_CATEGORY;
    $description = $params['description'] ?? '';
    $structure = $params['structure'] ?? null;
    $translations = $params['translations'] ?? [];
    // Each value of its kind, before any of them is read: the snippet is stored as it is sent.
    $words = ['translations' => $translations];
    foreach (is_array($translations) ? $translations : [] as $lang => $keys) {
        $words["translations.{$lang}"] = $keys;
    }
    $refusal = qs_param_type_refusal($params, ['id', 'name', 'description', 'project']) ?? qs_param_type_refusal($words, [], array_keys($words));
    if ($refusal !== null) {
        return $refusal;
    }
    // CONTAINMENT: the project WRITTEN TO is BOUND to the URL marker the
    // dispatcher authorized; a body `project` is an optional echo that must match.
    // (A body that selected the write target freely, falling back to an
    // installation-wide default project, would let an editor authorized on one
    // project plant, overwrite and delete snippets in a project they are not a
    // member of.)
    $bound = qs_bind_marker_project($params, 'createSnippet');
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    // Validate required fields
    if (!$snippetId) {
        return ApiResponse::create(400, 'snippets.id_required')
            ->withMessage('Snippet ID is required');
    }
    
    if (!$name && $name !== '0') {
        return ApiResponse::create(400, 'snippets.name_required')
            ->withMessage('Snippet name is required');
    }
    
    if (!$structure) {
        return ApiResponse::create(400, 'snippets.structure_required')
            ->withMessage('Snippet structure is required');
    }
    if (!is_array($structure)) {
        return qs_type_refusal('structure', 'object');
    }
    
    // Where the snippet is saved: the marker project's folder, or the caller's own
    // personal library. Any other value is refused rather than read as 'project': a
    // caller who meant its own library would otherwise publish the snippet to every
    // member of the project.
    $scopes = ['project', 'personal'];
    $scope = $params['scope'] ?? 'project';
    if (!in_array($scope, $scopes, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage('Invalid scope. Must be one of: ' . implode(', ', $scopes))
            ->withErrors([['field' => 'scope', 'value' => $scope, 'allowed' => $scopes]]);
    }
    $refusal = $scope === 'personal' ? qs_personal_snippets_agent_refusal('createSnippet') : null;
    if ($refusal !== null) {
        return $refusal;
    }
    
    // Validate ID format (alphanumeric, dashes, underscores)
    if (!qs_is_snippet_id((string) $snippetId)) {
        return ApiResponse::create(400, 'snippets.invalid_id')
            ->withMessage('Snippet ID must start with a letter and contain only letters, numbers, dashes, and underscores');
    }
    
    // One of the snippet categories (qs_snippet_categories()); an unknown one is refused, not
    // saved under another name.
    $categoryRefusal = qs_snippet_category_refusal($category);
    if ($categoryRefusal !== null) {
        return $categoryRefusal;
    }

    // SECURITY (the write side): the structure arrives verbatim
    // from the request, so this command is where a non-renderable tag can ENTER
    // stored data — and from here insertSnippet copies it into a page. Enforce the
    // same TagRegistry gate the renderer, the compiler and editStructure use. The
    // editor only ever emits allowlisted tags, so this refuses nothing a legitimate
    // snippet contains.
    $badTag = qs_first_unrenderable_tag($structure);
    if ($badTag !== null) {
        return ApiResponse::create(400, 'validation.blocked_tag')
            ->withMessage("Tag '{$badTag}' is not allowed (security restriction)")
            ->withErrors([['field' => 'structure', 'reason' => 'blocked_tag', 'value' => $badTag]]);
    }

    // The same gate for component REFERENCES. A snippet's tree
    // is copied into a page by insertSnippet, so a reference stored here is a
    // reference the readers will resolve later.
    $badRef = qs_first_invalid_component_reference($structure);
    if ($badRef !== null) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Component reference '{$badRef}' is not allowed (security restriction)")
            ->withErrors([qs_component_reference_error('structure', $badRef)]);
    }
    
    // And the attribute gate every structure writer applies: the author hears
    // about a bad attribute now, not when the snippet is inserted into a page.
    $unsafeStructureParam = qs_first_unsafe_structure_param($structure);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // (project already bound to the authorized marker above)
    
    // Check if snippet ID already exists in the project or in the caller's own
    // personal library. It is deliberately NOT checked against other users'
    // personal snippets: doing so would answer "does user X own a snippet called
    // Y" to anyone who can guess an id — an existence oracle.
    $existingSnippet = findSnippetInPath($snippetId, getProjectSnippetsPath($projectName), 'project');
    if ($existingSnippet === null) {
        $refusal = qs_personal_snippets_refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $personalSnippetsPath = getPersonalSnippetsPath();
        // Kept until this command returns: the same ID asked for from another project of theirs waits, then finds it taken.
        $library = $scope === 'personal' && $personalSnippetsPath !== null ? qs_personal_snippets_hold() : null;
        if ($library === null && $scope === 'personal' && $personalSnippetsPath !== null) {
            return ApiResponse::create(500, 'server.lock_failed')
                ->withMessage('The server could not hold your personal snippets for the change, so it was not made: nothing was changed.');
        }
        if ($personalSnippetsPath !== null) {
            $existingSnippet = findSnippetInPath($snippetId, $personalSnippetsPath, 'personal');
        }
    }
    if ($existingSnippet !== null) {
        return ApiResponse::create(409, 'snippets.already_exists')
            ->withMessage('A snippet with this ID already exists' . ($existingSnippet['source'] === 'personal' ? ' in your personal snippets' : ' in the project'));
    }
    
    // Build snippet data
    $snippetData = [
        'id' => $snippetId,
        'name' => $name,
        'category' => $category,
        'description' => $description,
        'structure' => $structure
    ];
    
    if (!empty($translations)) {
        $snippetData['translations'] = $translations;
    }
    
    // Extract CSS selectors and matching rules from project stylesheet
    $cssResult = extractSnippetCss($structure, $projectName);
    if (!empty($cssResult['selectors']['classes']) || !empty($cssResult['selectors']['ids'])) {
        $snippetData['selectors'] = $cssResult['selectors'];
    }
    if (!empty($cssResult['css'])) {
        $snippetData['css'] = $cssResult['css'];
    }
    
    // Save snippet
    $result = saveProjectSnippet($snippetData, $projectName, $scope);

    if (!$result['success']) {
        if (!empty($result['refused'])) {
            return qs_small_write_refused();
        }
        return ApiResponse::create(500, 'snippets.save_failed')
            ->withMessage($result['error']);
    }
    
    return ApiResponse::create(201, 'snippets.create_success')
        ->withMessage('Snippet created: ' . $name)
        ->withData([
            'id' => $snippetId,
            'name' => $name,
            'category' => $category,
            'path' => $result['path'],
            'project' => $projectName
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_createSnippet($trimParams->params(), $trimParams->additionalParams())->send();
}
