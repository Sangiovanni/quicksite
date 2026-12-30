<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
/**
 * cloneProject Command
 * 
 * Duplicates an existing project as a new one: a new id, always drawn
 * (qs_project_id_claim()), and the name the caller gives.
 * Copies the project's files as they are, except what belongs to the source:
 * its backups, its build and its saved exports, and its keys: OAuth's (the
 * clone's addresses differ, so its sign-in needs keys registered for them) and
 * its APIs' (a key is a project's own). The answer names the providers and the
 * APIs whose keys must be entered again. Optionally switches to the new project.
 * 
 * @method POST
 * @route /management/p/<projectId>/cloneProject
 * @auth required
 * @permission project.data
 * 
 * @param string $source Source project id (optional echo of the URL marker)
 * @param string $name The clone's name (optional, default: the source's name)
 * @param bool $switch_to Switch to the cloned project after creation (optional, default: false)
 *                        Not followed for an agent (qs_switch_to_asked()).
 * 
 * @return ApiResponse Clone result
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // qs_copy_tree, qs_delete_tree_rollback, qs_tree_measure
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php'; // qs_space_changed
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectKeyFiles.php'; // qs_project_key_names_in
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php'; // qs_caller_may
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_cloneProject(array $params = [], array $urlParams = []): ApiResponse {
    // CONTAINMENT (confused deputy): the clone SOURCE is BOUND to the
    // URL marker (PROJECT_NAME, authorized by the dispatcher — project.data
    // on the source — before this runs). A body `source` that disagrees is refused;
    // it is optional. You cannot clone FROM a project you did not target/authorize.
    $bound = qs_bind_marker_project($params, 'cloneProject', ['source']);
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $sourceProject = $bound['project'];

    // A clone is a new project, whose owner the cloner becomes: it takes the right to create one, beside
    // project.data in the source. Asked before anything is read or copied.
    if (!qs_caller_may(QS_COMMANDS_ASK_BESIDES['cloneProject'])) {
        return ApiResponse::create(403, 'auth.forbidden')
            ->withMessage('Insufficient permissions for this command: a clone is a new project, and you may not create one')
            ->withData(['command' => 'cloneProject']);
    }

    // Reject a traversal payload in the source name before the recursive copy
    // reads from it.
    if (!is_valid_project_name($sourceProject)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid source project name')
            ->withErrors(['source' => 'Only letters, numbers, dash, underscore; must start with a letter']);
    }

    // The clone's name: the one sent, else the source's (its name, else its id).
    // The clone's id is drawn below, never taken from the request.
    $problem = qs_project_name_problem($params['name'] ?? qs_project_display_name($sourceProject), $cloneName);
    if ($problem !== null) {
        return qs_project_name_refusal($problem);
    }

    $switchTo = qs_switch_to_asked($params);
    
    // Check source project exists
    $sourcePath = SECURE_FOLDER_PATH . '/projects/' . $sourceProject;
    
    if (!is_dir($sourcePath)) {
        return ApiResponse::create(404, 'resource.not_found')
            ->withMessage("Source project '$sourceProject' not found")
            ->withData(['searched_path' => QS_PATH_SECURE . '/projects/' . $sourceProject]);
    }
    
    // Every structure the clone would carry — pages, components, menu, footer,
    // consent layer, snippets — is checked before the target exists: a refused
    // clone creates nothing.
    $unsafeStructureParam = qs_first_unsafe_param_in_tree($sourcePath);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // What a clone never carries: the source's backups, build and saved exports (they belong to
    // the source), and its files of keys (QS_PROJECT_KEY_FILES). A build and a
    // saved export hold the keys too, so leaving them is also what keeps the keys from travelling.
    $notCarried = ['backups', 'exports', 'qs_build', ...QS_PROJECT_WRITE_SIDECARS, ...qs_project_creation_marks($sourcePath)];
    $keyFiles = qs_project_key_names_in($sourcePath . '/data');

    // The storage question, before the clone exists: a clone is a new project, so its
    // bytes are whoever makes it's, as an import's are.
    if (qs_storage_kept()) {
        $incoming = getDirectorySize($sourcePath, $notCarried);
        foreach ($keyFiles as $keyFile) {
            $incoming -= (int) @filesize($sourcePath . '/data/' . $keyFile);
        }
        $incoming = max(0, $incoming);
        $refusal = qs_storage_refusal(null, $incoming, ['kind' => 'clone']);
        if ($refusal !== null) {
            return $refusal;
        }
    }

    // The providers and the APIs whose keys stay behind, read before anything is copied: the clone's
    // answer names them, so the clone's owner knows it needs keys of its own.
    require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
    require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
    $keysNotCopied = array_map('strval', array_keys(qs_oauth_keys_read($oauthWhy)));
    $apiKeysNotCopied = array_map('strval', array_keys(qs_api_keys_read($apiWhy) ?? []));
    $keysWhy = $oauthWhy ?? $apiWhy;

    // A new id, drawn, its folder created exclusively; then the recursive copy
    // into it: everything but what a clone never carries, and data/ without the
    // files of keys, so the keys are never written into the clone at all. A data/
    // that is a link is left out, as the copy leaves out every link.
    $newName = qs_project_id_claim();
    if ($newName === null) {
        return ApiResponse::create(500, 'server.operation_failed')
            ->withMessage('Failed to clone project files');
    }
    $targetPath = SECURE_FOLDER_PATH . '/projects/' . $newName;
    $finishCreation = qs_project_creation_guard($targetPath);
    $copied = qs_copy_tree($sourcePath, $targetPath, array_merge($notCarried, ['data']))['ok'];
    if ($copied && is_dir($sourcePath . '/data') && !qs_delete_tree_leads_elsewhere($sourcePath, 'data', $sourcePath . '/data')) {
        $copied = qs_copy_tree($sourcePath . '/data', $targetPath . '/data', $keyFiles, 'qs_project_key_names_in')['ok'];
    }
    if (!$copied) {
        qs_delete_tree_rollback($targetPath, 'cloneProject');
        return ApiResponse::create(500, 'server.operation_failed')
            ->withMessage('Failed to clone project files');
    }
    
    require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';
    $policyRefusal = rebindCopiedCookiePolicy($targetPath, $sourceProject, $newName);
    if ($policyRefusal !== null) {
        qs_delete_tree_rollback($targetPath, 'cloneProject');
        return $policyRefusal;
    }

    // The clone's name, in its own file. The site itself is copied as it is: its
    // config.php and its translations (site.name, the text visitors read) are
    // the source's, for the clone's owner to change.
    if (!qs_project_name_write($targetPath, $cloneName)) {
        qs_delete_tree_rollback($targetPath, 'cloneProject');
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the clone\'s name');
    }

    // A clone says nothing of who belongs to its source: that is nowhere in a project's
    // folder. The user interface is told of a new project, whose creator the cloner is,
    // as createProject tells it: last, and the folder goes should that fault.
    $clonerId = qs_caller_id();
    if ($clonerId === null) {
        qs_delete_tree_rollback($targetPath, 'cloneProject');
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to initialise cloned project membership');
    }
    $finishCreation();
    qs_user_tell(
        static fn (\QuickSite\People $people) => $people->projectCreated($newName, $clonerId),
        static function () use ($targetPath): void {
            qs_delete_tree_rollback($targetPath, 'cloneProject');
        }
    );

    // Its size is told once the request ends; a measure left under the same id is not this project's.
    qs_space_changed($newName);

    // Count cloned files for the response
    $fileCount = qs_tree_measure($targetPath, qs_project_creation_marks($targetPath))['files'];

    $result = [
        'project' => $newName,
        'name' => $cloneName,
        'source' => $sourceProject,
        'path' => QS_PATH_SECURE . '/projects/' . $newName,
        'files_copied' => $fileCount,
        'cloned' => true,
        'owner_user_id' => $clonerId,
        'switched_to' => false,
        // The providers the source had OAuth keys for, none of them copied: [] when it had none, null when they
        // could not be read, which keys_unreadable says.
        'oauth_keys_not_copied' => $oauthWhy === null ? $keysNotCopied : null,
        // The APIs the source had keys for, the same.
        'api_keys_not_copied' => $apiWhy === null ? $apiKeysNotCopied : null,
    ] + qs_project_keys_unreadable($keysWhy);
    
    // With switch_to, the project the cloner edits in the panel becomes the clone, and
    // nobody else's, as in createProject.
    if ($switchTo) {
        qs_user_ask(static fn (\QuickSite\People $people) => $people->selectProject($clonerId, $newName));
        $result['switched_to'] = true;
    }

    return ApiResponse::create(201, 'resource.created')
        ->withMessage("Project '" . qs_project_label($sourceProject) . "' cloned to '$cloneName #$newName' successfully"
            . ($keysNotCopied !== []
                ? '. Its OAuth keys were not copied: create keys for ' . implode(', ', $keysNotCopied)
                    . ' on the clone\'s OAuth providers page, for the clone\'s own addresses.'
                : '')
            . ($apiKeysNotCopied !== []
                ? ($keysNotCopied === [] ? '.' : '') . ' Its API keys were not copied: enter the keys of ' . implode(', ', $apiKeysNotCopied)
                    . ' on the clone\'s APIs page.'
                : '')
            . ($keysWhy !== null
                ? ($keysNotCopied === [] && $apiKeysNotCopied === [] ? '.' : '') . ' Keys were left behind that this answer cannot name: '
                    . lcfirst(qs_project_key_file_problem($oauthWhy !== null ? QS_OAUTH_KEY_FILE : QS_API_KEY_FILE, $keysWhy)) . '.'
                : ''))
        ->withData($result);
}

// Direct execution block
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_cloneProject($trimParams->params(), $trimParams->additionalParams())->send();
}
