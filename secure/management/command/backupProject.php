<?php
/**
 * Backup Project Command
 * 
 * Creates a timestamped backup of the current (or specified) project.
 * Backups are stored in the project's backups/ folder as folder copies of what
 * projectBackup.php says a backup holds.
 * 
 * This is for INTERNAL backups (same server, instant restore).
 * For external sharing, use exportProject instead.
 * 
 * @method POST
 * @route /management/backupProject
 * @auth required
 * @param string $name Optional echo of the project id in the URL
 * @param int $max_backups Optional - maximum backups to keep (default: 5, 0 = unlimited)
 * @return ApiResponse Backup info with path, size, and backup count
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_format_size
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // qs_delete_tree, getDirectorySize, qs_tree_measure
require_once SECURE_FOLDER_PATH . '/src/functions/projectBackup.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLock.php'; // qs_project_backup_begin, qs_project_lock, qs_restore_rename
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php'; // qs_space_changed
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_backupProject(array $params = [], array $urlParams = []): ApiResponse {
    // Get parameters
    $maxBackups = qs_param_count($params, 'max_backups', 5);
    if ($maxBackups === null) {
        return qs_type_refusal('max_backups', 'integer');
    }

    // CONTAINMENT (confused deputy): the target is BOUND to the URL
    // marker (PROJECT_NAME, authorized by the dispatcher — project.data —
    // before this runs). A body `name` that disagrees is refused; body is optional
    // (advisory). You cannot back up a project you did not target/authorize.
    $bound = qs_bind_marker_project($params, 'backupProject', ['name']);
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    // Reject a traversal payload before the backup source/dest path is built
    // The active-project fallback is trusted.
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

    $backupsDir = $projectPath . '/backups';

    // The older backups this one replaces, so that max_backups holds once it is
    // made. Chosen now, so the quota is checked against what the backup removes.
    $toPrune = qs_backup_prune_plan($backupsDir, $maxBackups);

    // The storage question, before anything is written: what the backup copies, less
    // the older backups it removes. The shipped user interface keeps storage figures
    // even without a ceiling, so it always asks for these sizes.
    if (qs_storage_kept()) {
        $freed = 0;
        foreach ($toPrune as $old) {
            $freed += getDirectorySize($backupsDir . '/' . $old);
        }
        $refusal = qs_storage_refusal($projectName, qs_backup_measure($projectPath), ['kind' => 'backup', 'freed' => $freed]);
        if ($refusal !== null) {
            return $refusal;
        }
    }

    // Create backups folder if doesn't exist
    if (!is_dir($backupsDir)) {
        if (!mkdir($backupsDir, 0755, true)) {
            return ApiResponse::create(500, 'backup.folder_create_failed')
                ->withMessage('Failed to create backups directory');
        }
    }

    // Generate backup name with timestamp
    $timestamp = date('Y-m-d_H-i-s');
    $backupName = $timestamp;

    // Said before the first byte: a backup cut short is measured too.
    qs_space_changed($projectName);

    // Made aside, in the project's own folder for it, and put among the backups once it is whole: one that
    // is stopped in the middle is in no list and in no size, restores nothing, and goes with the next
    // backup or restore.
    $aside = qs_project_backup_begin((string) $projectName, $backupName);
    if ($aside === null) {
        return ApiResponse::create(500, 'backup.create_failed')
            ->withMessage('Failed to create backup directory');
    }

    // The project's own public/ is the live one it serves from, so style edits and
    // asset uploads land there directly and are part of what is copied.
    $copy = qs_backup_copy($projectPath, $aside);

    // A backup that is not whole is not kept: restoring it would replace each item
    // of the project with a partial copy. No older backup is removed for it.
    if ($copy['copied'] === [] || $copy['failed'] !== []) {
        $removal = qs_delete_tree($aside);
        @rmdir(dirname($aside));
        $closing = 'Nothing was kept and no older backup was removed. The project itself is untouched; '
            . 'fix the cause (most often a file held open by another process, or a permission the web '
            . 'server does not have) and back it up again.'
            . ($removal['ok'] ? '' : ' The incomplete copy could not be fully removed: it is in no list of backups, and the next one removes it.');
        $data = [
            'project' => $projectName,
            'failed_items' => $copy['failed'],
            'errors' => $copy['errors'],
            'project_intact' => true,
            'backup_kept' => false,
            'leftover' => $removal['ok'] ? null : QS_BACKUP_FOLDER . '/' . basename($aside),
        ];
        if ($copy['copied'] === []) {
            return ApiResponse::create(500, 'backup.no_files_copied')
                ->withMessage('Failed to create backup - no files copied. ' . $closing)
                ->withData($data);
        }
        return ApiResponse::create(500, 'backup.incomplete')
            ->withMessage("Backup $backupName could not be made completely: " . implode(', ', $copy['failed'])
                . ' could not be copied. ' . $closing)
            ->withData($data);
    }

    // Its own name, by one rename. Windows refuses it while another program reads a file there, a virus scan most often:
    // it is tried again for some seconds.
    clearstatcache(true);
    if (is_dir($backupsDir . '/' . $backupName)) {
        $backupName .= '_' . uniqid();
    }
    $backupPath = $backupsDir . '/' . $backupName;
    if (!qs_backup_into_list($aside, $backupsDir, $backupName, QS_BACKUP_NAME_WAIT)) {
        qs_delete_tree($aside);
        @rmdir(dirname($aside));
        return ApiResponse::create(500, 'backup.create_failed')
            ->withMessage('The backup was copied, and could not be put in the list: most often another program holds one of its files open. '
                . 'Nothing was kept and no older backup was removed. The project itself is untouched; back it up again.');
    }

    // It is there still where it had to be copied to another disk.
    qs_delete_tree($aside);
    @rmdir(dirname($aside));

    // Calculate backup size
    $measure = qs_tree_measure($backupPath);

    // Remove the older backups chosen above. One that cannot be fully removed does
    // not make this backup fail: it is whole, and the answer names the other.
    $deletedBackups = [];
    $pruneFailed = [];
    // No restore reads an older backup meanwhile: this command holds the copies' lock. Another backup or a deletion may be
    // removing it: it goes while this command holds the project (projectLock.php), and stays, named in the answer, for the
    // next backup to remove when the project can't be held or had to be waited for.
    $left = $toPrune !== [] && (qs_project_lock((string) $projectName) !== 'held' || qs_project_lock_held()['waited']);
    // One that another backup removed meanwhile is neither removed here nor left.
    clearstatcache();
    $toPrune = array_values(array_filter($toPrune, static fn (string $old): bool => is_dir($backupsDir . '/' . $old)));
    if ($left) {
        [$toPrune, $pruneFailed] = [[], $toPrune];
    }
    foreach ($toPrune as $oldBackup) {
        // The project may have been restored from it a moment ago.
        qs_restore_let_go((string) $projectName, (string) $oldBackup);
        if (qs_delete_tree($backupsDir . '/' . $oldBackup)['ok']) {
            $deletedBackups[] = $oldBackup;
        } else {
            $pruneFailed[] = $oldBackup;
        }
    }

    return ApiResponse::create(200, 'backup.created')
        ->withMessage("Backup created successfully: $backupName"
            . ($pruneFailed === [] ? '' : ($left
                ? '. Another change to this project was being made, so an older backup was left: ' . implode(', ', $pruneFailed)
                    . '; the next backup removes it'
                : '. An older backup could not be fully removed: ' . implode(', ', $pruneFailed)
                    . '; delete it from the backup list')))
        ->withData([
            'project' => $projectName,
            'backup' => [
                'name' => $backupName,
                'path' => $backupPath,
                'size' => $measure['bytes'],
                'size_formatted' => qs_format_size((int) $measure['bytes']),
                'files' => $measure['files'],
                'items' => $copy['copied'],
                'created' => $timestamp
            ],
            'total_backups' => count(glob($backupsDir . '/*', GLOB_ONLYDIR) ?: []),
            'max_backups' => $maxBackups,
            'deleted_old_backups' => $deletedBackups,
            'prune_failed' => $pruneFailed,
            'errors' => []
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_backupProject($trimParams->params(), $trimParams->additionalParams())->send();
}
