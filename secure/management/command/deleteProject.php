<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * deleteProject Command
 * 
 * Deletes a project and all its files, or nothing of it.
 * Can be called via API or internally from admin panel.
 *
 * The deletion itself is qs_projects_delete()'s (projectDeletion.php), which an
 * implementation of the user interface may call too: the project's folder is
 * hidden, by one rename; the user interface is told that it is gone; its files
 * are removed. A folder that can't be hidden, one of its files being open in
 * another program, is refused (409 project.busy) with nothing changed. What this
 * command adds is who may (project.delete, asked by the dispatcher), the
 * confirmation, and the answer.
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
require_once SECURE_FOLDER_PATH . '/src/functions/projectDeletion.php'; // qs_projects_delete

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

    $done = qs_projects_delete([$projectName], qs_caller_id());
    if ($done['outcome'] === 'busy') {
        return ApiResponse::create(409, 'project.busy')
            ->withMessage('The project is in use: one of its files is held open. Nothing was deleted. Try again in a moment.')
            ->withData([
                'project' => $projectName,
                'hint' => 'Close what uses the project, a preview, a download or a file open in another program, and run '
                    . 'deleteProject again. If it stays refused, the web server may not be allowed to write in the folder '
                    . 'that holds the projects.',
            ]);
    }
    if ($done['outcome'] === 'failed') {
        // The user interface faulted as it was told: the project is back under its name, whole.
        qs_user_crash($done['fault'], qs_user_crash_shape(), true);
    }
    $gone = $done['deleted'][$projectName] ?? null;
    if ($gone === null) {
        // Another deletion of it ended since the look above.
        return ApiResponse::create(404, 'resource.not_found')
            ->withMessage("Project '$projectName' not found")
            ->withData(['searched_path' => QS_PATH_SECURE . '/projects/' . $projectName]);
    }

    $result = [
        'project' => $projectName,
        'deleted' => true,
        'files_deleted' => $stats['files'],
        'directories_deleted' => $stats['directories'],
        'size_freed' => qs_format_size($stats['size']),
        'size_bytes' => $stats['size'],
        'log_files_purged' => $gone['log_files']
    ];
    if ($gone['survived'] !== []) {
        $result['files_deleted'] = $gone['files'];
        $result['directories_deleted'] = $gone['directories'];
        // Relative to the project, so they say which of its files and nothing of the server's folders.
        $result['survived'] = $gone['survived'];
        $result['hint'] = 'The project is deleted. These files of it could not be removed from the disk: whoever runs '
            . 'the server can remove the folder that holds them, named in the server\'s error log.';
    }

    return ApiResponse::create(200, 'resource.deleted')
        ->withMessage("Project '$projectName' deleted successfully")
        ->withData($result);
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
    
    // Not what a request writes at this moment, gone the next (jsonIo.php).
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                static fn (SplFileInfo $item): bool => $item->getFilename() !== QS_WRITING_FOLDER
            ),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
    } catch (UnexpectedValueException) {
        return $stats;
    }

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            $stats['directories']++;
        } else {
            // Another deletion can take a file after its name was listed.
            $bytes = @filesize($item->getPathname());
            if ($bytes !== false) {
                $stats['files']++;
                $stats['size'] += $bytes;
            }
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