<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * deleteSnippet - Delete a project snippet
 * 
 * @method DELETE
 * @url /management/deleteSnippet
 * @auth required
 * @permission content.write
 * @param string $id Required - Snippet ID to delete
 * @param string $project Optional echo of the project id in the URL
 * 
 * Deletes the matching project snippet or, when the project has none, the caller’s personal snippet.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/SnippetManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_deleteSnippet(array $params = [], array $urlParams = []): ApiResponse {
    // qs_param_string: an ARRAY here would reach a string-typed sink as a TypeError.
    $snippetId = qs_param_string($params, 'id');

    // CONTAINMENT: the project DELETED FROM is BOUND to the URL marker the
    // dispatcher authorized; a body `project` is an optional echo that must match
    // (never a free choice of delete target, nor a fall back to an
    // installation-wide default project).
    $bound = qs_bind_marker_project($params, 'deleteSnippet');
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    if (!$snippetId) {
        return ApiResponse::create(400, 'snippets.id_required')
            ->withMessage('Snippet ID is required');
    }
    
    $result = deleteProjectSnippet($snippetId, $projectName);
    if ($result['source'] === 'core') {
        return ApiResponse::create(403, 'snippets.cannot_delete_core')
            ->withMessage('Cannot delete core snippets. Use duplicateSnippet to create an editable copy.');
    }

    // Found, and not removed: its folder is closed to PHP, the project's or the caller's own library.
    // Not found, where that library cannot be searched: nobody knows whether it is there.
    if (!$result['success']) {
        require_once SECURE_FOLDER_PATH . '/src/functions/dataFolders.php';
        if ($result['source'] !== null) {
            return ($result['source'] === 'personal' ? qs_data_folders_refusal(['snippets/custom']) : qs_project_folder_refusal($projectName))
                ?? ApiResponse::create(500, 'server.delete_failed')->withMessage($result['error']);
        }
        $refusal = qs_data_folder_is_open('snippets/custom', false) ? null : qs_data_folders_refusal(['snippets/custom']);
        if ($refusal !== null) {
            return $refusal;
        }
    }

    if (!$result['success']) {
        return ApiResponse::create(404, 'snippets.not_found')
            ->withMessage($result['error']);
    }
    
    return ApiResponse::create(200, 'snippets.delete_success')
        ->withMessage('Snippet deleted: ' . $snippetId)
        ->withData([
            'id' => $snippetId,
            'project' => $projectName
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_deleteSnippet($trimParams->params(), $trimParams->additionalParams())->send();
}
