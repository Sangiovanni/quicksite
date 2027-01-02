<?php
/**
 * Restore Backup Command
 * 
 * Restores a project from a specific backup, whole or not at all: the files are
 * prepared aside, then take the place of the current ones at once, while nobody
 * reads the project (projectRestore.php). A snapshot of the current state is taken
 * first only when asked (create_backup), and the backup is deleted once it is
 * restored only when asked (delete_backup).
 * 
 * @method POST
 * @route /management/restoreBackup
 * @auth required
 * @param string $backup Required - backup name (timestamp folder)
 * @param bool $create_backup Optional - snapshot the current state first (default false)
 * @param bool $delete_backup Optional - delete the backup once it is restored (default false)
 * @param string $name Optional echo of the project id in the URL
 * @return ApiResponse Restore result info
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // qs_delete_tree, getDirectorySize
require_once SECURE_FOLDER_PATH . '/src/functions/projectBackup.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectRestore.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLock.php'; // qs_project_unlock, qs_project_is_there
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php'; // qs_space_changed
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_format_size

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_restoreBackup(array $params = [], array $urlParams = []): ApiResponse {
    // Get parameters
    $backupName = $params['backup'] ?? null;

    if (!$backupName) {
        return ApiResponse::create(400, 'backup.name_required')
            ->withMessage('Backup name is required');
    }

    // CONTAINMENT (confused deputy): the restore target is BOUND to
    // the URL marker (PROJECT_NAME, authorized by the dispatcher — project.data).
    // A body `name` that disagrees is refused; body is optional. You
    // cannot overwrite a project you did not target/authorize.
    $bound = qs_bind_marker_project($params, 'restoreBackup', ['name']);
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    // Reject traversal payloads before the backup source + project dest paths are
    // built. The active-project fallback is trusted.
    if (!is_valid_backup_name((string)$backupName)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid backup name')
            ->withErrors([['field' => 'backup', 'reason' => 'invalid_format']]);
    }
    if (!is_valid_project_name((string)$projectName)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid project name')
            ->withErrors([['field' => 'name', 'reason' => 'invalid_format']]);
    }

    // Validate project exists
    $projectsDir = SECURE_FOLDER_PATH . '/projects';
    $projectPath = $projectsDir . '/' . $projectName;

    if (!is_dir($projectPath)) {
        return ApiResponse::create(404, 'project.not_found')
            ->withMessage('Project not found: ' . $projectName);
    }

    // Validate backup exists
    $backupsDir = $projectPath . '/backups';
    $backupPath = $backupsDir . '/' . $backupName;

    if (!is_dir($backupPath)) {
        return ApiResponse::create(404, 'backup.not_found')
            ->withMessage('Backup not found: ' . $backupName);
    }

    // Every structure the restore would bring back is checked before anything
    // is touched, the optional pre-restore backup included: a refused restore
    // leaves the project exactly as it was.
    $unsafeStructureParam = qs_first_unsafe_param_in_tree($backupPath);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Two optional booleans: a snapshot of the current state first, and deleting
    // the backup once it is restored.
    $flag = static function ($value): bool {
        return is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (bool) $value;
    };
    $createBackup = $flag($params['create_backup'] ?? false);
    $deleteBackup = $flag($params['delete_backup'] ?? false);

    // What the backup brings back: only the items it holds replace the project's.
    $items = qs_backup_items_in($backupPath);

    // The storage question, before anything is touched: what comes back and the
    // snapshot, less what they replace and, when asked, the backup itself. A
    // restore that does not fit is refused, and the refusal names both ways out.
    $files = $currentFiles = 0;
    $incoming = qs_backup_measure($backupPath, $items, $files) + ($createBackup ? qs_backup_measure($projectPath, null, $currentFiles) : 0);
    if (qs_storage_kept()) {
        $freed = qs_backup_measure($projectPath, $items) + ($deleteBackup ? getDirectorySize($backupPath) : 0);
        $refusal = qs_storage_refusal($projectName, $incoming, ['kind' => 'restore', 'freed' => $freed]);
        if ($refusal !== null) {
            return $refusal;
        }
    }

    // The files to restore stand beside the current ones until they take their place:
    // the disk has room for them, or nothing is begun. Nobody is charged for it.
    $needed = $incoming + 4096 * ($files + $currentFiles);
    $room = function_exists('disk_free_space') ? @disk_free_space($projectPath) : false;
    if ($room !== false && $room < $needed) {
        return ApiResponse::create(507, 'restore.no_room')
            ->withMessage('The server\'s disk has no room to prepare this restore: the files are copied beside the current ones before they take their place, which needs '
                . qs_format_size($needed) . '. Nothing was changed.')
            ->withData(['needed' => $needed]);
    }

    // A restore never changes its backup, so a failed one can be run again once its
    // cause is fixed. Every failure answer says so.
    $retry = 'The backup itself is untouched; fix the cause (most often a file held open by another process, '
        . 'or a permission the web server does not have) and restore it again.';

    $preRestoreName = null;
    $preRestoreItems = [];
    $nothing = static function (array $failed, array $errors) use (&$preRestoreName, $retry): ApiResponse {
        return ApiResponse::create(500, 'restore.no_files_restored')
            ->withMessage('Failed to restore backup - no files restored. The project is as it was. ' . $retry)
            ->withData([
                'errors' => $errors,
                'failed_items' => $failed,
                'project_intact' => true,
                'backup_intact' => true,
                'backup_deleted' => false,
                'pre_restore_backup' => $preRestoreName
            ]);
    };

    // The project is held (projectLock.php) from before the copy of the current state until the restored files are in
    // their place: a change sent meanwhile waits, then applies to the restored project. Who reads it goes on.

    // Cut short by PHP's time limit, or by a caller who leaves, it would only have to be begun again.
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    ignore_user_abort(true);

    // Said before the first byte: a restore cut short is measured too.
    qs_space_changed($projectName);

    $mine = qs_restore_begin($projectName);
    if ($mine === null) {
        return $nothing($items, ['Could not make a folder in the project to prepare the files']);
    }
    // Deleted meanwhile: what is answered for a project that isn't there, and nothing of it is made again.
    $gone = static function () use ($projectPath): ApiResponse {
        @rmdir($projectPath);
        return qs_forbidden_answer('restoreBackup');
    };

    if ($createBackup) {
        // The snapshot is the user's way back: a restore that cannot make it whole
        // does not go on, and leaves nothing of it behind. Made aside, it is a backup
        // once it is whole, and never before.
        $preRestoreName = 'pre-restore_' . date('Y-m-d_H-i-s');
        if (file_exists($backupsDir . '/' . $preRestoreName)) {
            $preRestoreName .= '_' . uniqid();
        }
        $aside = $mine . '/snapshot';
        $snapshot = @mkdir($aside, 0755) ? qs_backup_copy($projectPath, $aside) : null;
        if ($snapshot === null || ($snapshot['failed'] === []
            && !qs_backup_into_list($aside, $backupsDir, $preRestoreName))) {
            qs_restore_end($mine, false);
            return qs_project_is_there($projectName) ? ApiResponse::create(500, 'backup.prerestore_failed')
                ->withMessage('Failed to create pre-restore backup') : $gone();
        }
        if ($snapshot['failed'] !== []) {
            qs_restore_end($mine, false);
            if (!qs_project_is_there($projectName)) {
                return $gone();
            }
            return ApiResponse::create(500, 'backup.prerestore_failed')
                ->withMessage('The copy of the current state could not be made completely: '
                    . implode(', ', $snapshot['failed']) . ' could not be copied, so nothing was restored. '
                    . 'The project is untouched. ' . $retry)
                ->withData([
                    'failed_items' => $snapshot['failed'],
                    'errors' => $snapshot['errors'],
                    'project_intact' => true,
                    'backup_intact' => true
                ]);
        }
        $preRestoreItems = $snapshot['copied'];
    }

    // Everything the backup brings, aside first. An item that cannot be copied whole
    // stops it there; each one that cannot is named.
    $ready = qs_restore_prepare($projectName, $mine, $backupPath, $items);
    if ($ready['failed'] !== [] || $ready['files'] === 0) {
        qs_restore_end($mine, false);
        return qs_project_is_there($projectName) ? $nothing($ready['failed'] ?: $items, $ready['errors']) : $gone();
    }

    // Then all of it at once, or nothing.
    $swap = qs_restore_swap($projectName, $mine);
    if (!$swap['ok']) {
        if ($swap['why'] === 'cut') {
            header('Retry-After: ' . QS_DOOR_WAIT);
            return ApiResponse::create(503, 'project.restore_unfinished')
                ->withMessage(qs_restore_unfinished_said())
                ->withData(['retry_after' => QS_DOOR_WAIT]);
        }
        // Set aside by a deletion in the middle: what the swap left is its own way back, if the project comes back.
        if ($swap['why'] === 'gone') {
            return qs_forbidden_answer('restoreBackup');
        }
        qs_restore_end($mine, false);
        if ($swap['why'] === 'read') {
            header('Retry-After: ' . QS_RESTORE_DOOR_WAIT);
            return ApiResponse::create(409, 'project.being_changed')
                ->withMessage('A page or a command was still reading this project after ' . QS_RESTORE_DOOR_WAIT
                    . ' seconds, so nothing was restored: the project is as it was. Try again in a moment.')
                ->withData(['retry_after' => QS_RESTORE_DOOR_WAIT, 'busy_with' => 'read', 'pre_restore_backup' => $preRestoreName]);
        }
        if ($swap['why'] === 'lock') {
            return ApiResponse::create(500, 'server.lock_failed')
                ->withMessage('The server could not hold this project for the change, so it was not made: nothing was changed.');
        }
        return $nothing([explode('/', (string) $swap['entry'])[0]], ['Could not replace ' . $swap['entry'] . ': another program holds it open, or PHP may not move it']);
    }

    // The restored project stands: whoever waited for it goes on, while the former files
    // are removed.
    qs_project_unlock();
    qs_restore_end($mine, true);

    // The backup goes only now, when asked, and once what it gave is on the disk.
    $backupDeleted = false;
    $deleteNote = '';
    if ($deleteBackup) {
        qs_restore_let_go($projectName, (string) $backupName);
        $backupDeleted = qs_delete_tree($backupPath)['ok'];
        $deleteNote = $backupDeleted
            ? '. The backup was deleted'
            : '. The backup could not be fully deleted; delete it from the backup list';
    }

    return ApiResponse::create(200, 'restore.success')
        ->withMessage("Backup restored successfully: $backupName" . $deleteNote)
        ->withData([
            'project' => $projectName,
            'restored_backup' => $backupName,
            'pre_restore_backup' => $preRestoreName,
            'restored_items' => $items,
            'pre_restore_items' => $preRestoreItems,
            'backup_deleted' => $backupDeleted,
            'errors' => []
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_restoreBackup($trimParams->params(), $trimParams->additionalParams())->send();
}
