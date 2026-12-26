<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * deleteProject Command
 * 
 * Deletes a project and all its files, or nothing of it.
 * Can be called via API or internally from admin panel.
 *
 * Three steps, so that a project is never left half there: its folder is
 * hidden, by one rename; the user interface is told that it is gone; its files
 * are removed. A folder that can't be hidden, one of its files being open in
 * another program, is refused (409 project.busy) with nothing changed.
 * 
 * WARNING: This operation is destructive and cannot be undone.
 * 
 * @method DELETE
 * @route /management/p/<projectId>/deleteProject
 * @auth required (project.delete)
 * 
 * @param string $name Project name (required)
 * @param bool $confirm Safety confirmation (required, must be true)
 *
 * @return ApiResponse Deletion result
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // qs_delete_tree
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_deleteProject(array $params = [], array $urlParams = []): ApiResponse {
    // Validate project name
    // qs_param_string: `?name[]=x` would reach trim() as a TypeError.
    $projectName = trim(qs_param_string($params, 'name', ''));

    // CONTAINMENT (confused deputy): a project-scoped command is
    // AUTHORIZED against the URL marker project (PROJECT_NAME, bound by the
    // dispatcher once the caller is granted project.delete in it). The destructive
    // target MUST be that same project — never a different one named only in
    // the request body. Bind the target to the authorized marker; a body
    // `name` that disagrees is refused outright (you cannot delete a project
    // you did not target/authorize).
    $bound = qs_bind_marker_project($params, 'deleteProject', ['name']);
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    // Reject a traversal payload before it reaches the delete sink.
    if (!is_valid_project_name($projectName)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid project name')
            ->withErrors(['name' => 'Only letters, numbers, dash, underscore; must start with a letter']);
    }

    // Safety confirmation
    $confirm = filter_var($params['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);
    
    if (!$confirm) {
        return ApiResponse::create(400, 'validation.confirmation_required')
            ->withMessage('Deletion must be confirmed')
            ->withErrors(['confirm' => 'Set confirm=true to proceed with deletion'])
            ->withData(['warning' => 'This will permanently delete all project files including templates, translations, and assets']);
    }
    
    // Check project exists
    $projectPath = SECURE_FOLDER_PATH . '/projects/' . $projectName;

    if (!is_dir($projectPath)) {
        return ApiResponse::create(404, 'resource.not_found')
            ->withMessage("Project '$projectName' not found")
            ->withData(['searched_path' => QS_PATH_SECURE . '/projects/' . $projectName]);
    }

    // No project is "the active one" installation-wide, so there is no
    // active-project guard and no `force` escape hatch for it. Deleting a project is gated
    // by ownership of THAT project (project.delete) and by confirm=true, nothing else.

    // Count what we're about to delete
    $stats = countProjectFiles($projectPath);

    // 1. Hidden, by one rename: whole or not at all. From here nothing reaches the
    // project, and nothing of it is lost yet. Windows refuses to rename a folder
    // while a file inside is open in any program; then nothing has happened.
    $hiddenPath = qs_project_removing_path($projectName);
    if (!hideProjectFolder($projectPath, $hiddenPath)) {
        error_log("deleteProject: '{$projectName}' could not be hidden at {$hiddenPath}, so nothing of it was deleted: "
            . (error_get_last()['message'] ?? 'no reason given'));
        return ApiResponse::create(409, 'project.busy')
            ->withMessage('The project is in use: one of its files is held open. Nothing was deleted. Try again in a moment.')
            ->withData([
                'project' => $projectName,
                'hint' => 'Close what uses the project, a preview, a download or a file open in another program, and run '
                    . 'deleteProject again. If it stays refused, the web server may not be allowed to write in the folder '
                    . 'that holds the projects.',
            ]);
    }

    // 2. The user interface is told: it forgets who belonged to the project, and lets
    // each of them know. One that keeps members is handed the project's name first,
    // and who deletes it: projectDeleted() says the id alone, and the name is gone with
    // the folder. What it answers to that decides nothing. Should either fault, the
    // folder is put back under its name, whole, and the request ends on the crash answer.
    $callerId = qs_caller_id();
    $displayName = qs_project_name_in($hiddenPath) ?? $projectName;
    qs_user_tell(
        static function (\QuickSite\People $people) use ($projectName, $displayName, $callerId): void {
            if ($callerId !== null) {
                $people->membership('deleteProject', ['project_name' => $displayName], $callerId, $projectName);
            }
            $people->projectDeleted($projectName);
        },
        static function () use ($projectPath, $hiddenPath, $projectName): void {
            // A measure taken while the folder was away holds nothing of it.
            require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
            qs_space_changed($projectName);
            if (!@rename($hiddenPath, $projectPath)) {
                error_log("deleteProject: '{$projectName}' is whole, and could not be put back from {$hiddenPath}: rename it by hand.");
            }
        }
    );

    // 3. The files. The project is gone for everybody: what can't be removed now is
    // bytes left on the disk, which the answer and PHP's error log name for whoever
    // runs the server.
    $removal = qs_delete_tree($hiddenPath);
    if (!$removal['ok']) {
        error_log("deleteProject: '{$projectName}' is deleted, and " . count($removal['survived'])
            . " path(s) of it could not be removed from {$hiddenPath}");
    }

    // The project's kept measure goes too: a project made or imported later under the
    // same id measures itself. The user interface was told of the deletion above.
    require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
    qs_space_forget($projectName);

    // So do the answers its pages kept from their sources, in a folder of the project's own.
    require_once SECURE_FOLDER_PATH . '/src/functions/resolverCache.php';
    qs_delete_tree(qs_resolver_cache_root() . '/' . $projectName);

    // Destroy this project's command log with it. The log lives in
    // secure/logs/p/<id>/ (deliberately OUTSIDE the project folder, so exports,
    // clones and backups never carry it): without this, a project made later
    // under the same id would inherit the audit trail of this one.
    require_once SECURE_FOLDER_PATH . '/src/functions/LoggingManagement.php';
    $logDir = qs_log_dir($projectName);
    $logsPurged = $logDir !== null ? qs_delete_tree($logDir)['files'] : 0;

    $result = [
        'project' => $projectName,
        'deleted' => true,
        'files_deleted' => $stats['files'],
        'directories_deleted' => $stats['directories'],
        'size_freed' => qs_format_size($stats['size']),
        'size_bytes' => $stats['size'],
        'log_files_purged' => $logsPurged
    ];
    if (!$removal['ok']) {
        $result['files_deleted'] = $removal['files'];
        $result['directories_deleted'] = $removal['dirs'];
        // Relative to the project, so they say which of its files and nothing of the server's folders.
        $result['survived'] = $removal['survived'];
        $result['hint'] = 'The project is deleted. These files of it could not be removed from the disk: whoever runs '
            . 'the server can remove the folder that holds them, named in the server\'s error log.';
    }

    return ApiResponse::create(200, 'resource.deleted')
        ->withMessage("Project '$projectName' deleted successfully")
        ->withData($result);
}

/**
 * Rename a project's folder to its hidden name. A file open in another program for an
 * instant (a virus scan, a page being sent) is waited for, about a second in all.
 */
function hideProjectFolder(string $projectPath, string $hiddenPath): bool {
    clearstatcache();
    if (file_exists($hiddenPath)) {
        return false;
    }
    for ($try = 0; $try < 6; $try++) {
        if ($try > 0) {
            usleep(200000);
        }
        if (@rename($projectPath, $hiddenPath)) {
            return true;
        }
    }
    return false;
}

/**
 * Count files, directories and total size in a directory
 * 
 * @param string $dir Directory path
 * @return array Stats array with files, directories, size
 */
function countProjectFiles(string $dir): array {
    $stats = ['files' => 0, 'directories' => 0, 'size' => 0];
    
    if (!is_dir($dir)) {
        return $stats;
    }
    
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            $stats['directories']++;
        } else {
            $stats['files']++;
            $stats['size'] += $item->getSize();
        }
    }
    
    // Count root directory
    $stats['directories']++;
    
    return $stats;
}


// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_deleteProject($trimParams->params(), $trimParams->additionalParams())->send();
}