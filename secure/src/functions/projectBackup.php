<?php
/**
 * What a backup holds, and how a backup or a restore copies, removes and
 * measures it. backupProject, restoreBackup (and its pre-restore copy) and
 * listBackups read the one list below, so a backup and a restore always agree on
 * what a project is.
 *
 * A backup holds what an export carries: the project's settings and routes, its
 * config folder, its structures, translations, data, snippets and public files.
 * It never holds the project's name (`config/project.json`,
 * projectIdentity.php): a restore brings back the site, and the project keeps the
 * name it has. Nor does it say who may use the project: that is nowhere in its
 * folder, so a restore never changes it. Builds, exports and earlier backups are
 * never part of one.
 *
 * A backup keeps the project's keys (the files of QS_PROJECT_KEY_FILES in `data/`),
 * each readable by the server's own user only, as in the project; what an earlier version left
 * beside one, a lock and a temporary file, belongs to the project and is left out.
 *
 * A link is never followed (FileSystem.php): an item that is itself a link is
 * left out, as one inside an item is.
 */

require_once __DIR__ . '/FileSystem.php';      // qs_copy_tree, qs_delete_entry, qs_tree_measure
require_once __DIR__ . '/projectKeyFiles.php'; // qs_project_key_names_in, qs_project_key_files_protect

/** The top-level entries of a project a backup holds, in the order backups and restore responses list them. */
const QS_BACKUP_ITEMS = ['config.php', 'routes.php', 'config', 'templates', 'translate', 'data', 'snippets', 'public'];

/** The entries of `config/` a backup never holds and a restore never touches: the project's name. */
const QS_BACKUP_CONFIG_KEPT = ['project.json'];

/** Whether an item is in `$root` and is not a link: what a backup copies, or a restore brings back. */
function qs_backup_item_present(string $root, string $item): bool {
    $path = $root . '/' . $item;
    if (!file_exists($path) && !is_link($path)) {
        return false;
    }
    return !qs_delete_tree_leads_elsewhere($root, $item, $path);
}

/** The items present in `$root`, in QS_BACKUP_ITEMS order. */
function qs_backup_items_in(string $root): array {
    return array_values(array_filter(QS_BACKUP_ITEMS, fn(string $item): bool => qs_backup_item_present($root, $item)));
}

/**
 * Bytes a backup of `$root` holds, by the one measure (plain files; a link not
 * counted): `config/` without what it never holds.
 *
 * @param string[]|null $items Only these items (default: all of QS_BACKUP_ITEMS)
 */
function qs_backup_measure(string $root, ?array $items = null): int {
    $bytes = 0;
    foreach ($items ?? QS_BACKUP_ITEMS as $item) {
        if (!qs_backup_item_present($root, $item)) {
            continue;
        }
        $path = $root . '/' . $item;
        if (!is_dir($path)) {
            $bytes += (int) @filesize($path);
            continue;
        }
        $bytes += qs_tree_measure($path)['bytes'];
        if ($item === 'config') {
            foreach (QS_BACKUP_CONFIG_KEPT as $kept) {
                if (is_file("$path/$kept") && !is_link("$path/$kept")) {
                    $bytes -= (int) @filesize("$path/$kept");
                }
            }
        }
    }
    return max(0, $bytes);
}

/**
 * Copy one item from one project-shaped folder into another, keeping going past a
 * failure. It never writes through a link: an item that is a link where it would
 * land is not copied, and is named.
 *
 * @return array{ok: bool, files: int, failed: string[], unread: bool} `failed` names paths
 *         relative to the folders, starting with the item (at most 50).
 */
function qs_backup_copy_item(string $fromRoot, string $toRoot, string $item): array {
    $from = $fromRoot . '/' . $item;
    $to = $toRoot . '/' . $item;
    if ((file_exists($to) || is_link($to)) && qs_delete_tree_leads_elsewhere($toRoot, $item, $to)) {
        return ['ok' => false, 'files' => 0, 'failed' => [$item], 'unread' => false];
    }
    if (!is_dir($from)) {
        $unread = false;
        $ok = qs_copy_file($from, $to, $unread);
        return ['ok' => $ok, 'files' => $ok ? 1 : 0, 'failed' => $ok ? [] : [$item], 'unread' => $unread];
    }
    $leftOut = $item === 'config' ? QS_BACKUP_CONFIG_KEPT : ($item === 'data' ? qs_project_key_names_in($from, true) : []);
    $copy = qs_copy_tree($from, $to, $leftOut);
    if ($item === 'data') {
        // The key files a copy wrote are readable by the server's own user only, as
        // their writer leaves them: a backup, the copy kept before a restore and a restore.
        qs_project_key_files_protect($toRoot);
    }
    return [
        'ok' => $copy['ok'],
        'files' => $copy['files'],
        'unread' => $copy['unread'],
        'failed' => array_map(static fn(string $rel): string => $rel === '.' ? $item : $item . '/' . $rel, $copy['failed']),
    ];
}

/**
 * Copy everything a backup holds from `$from` (a project) into `$to` (a new
 * backup folder). Keeps going past a failure and names it.
 *
 * @return array{copied: string[], failed: string[], errors: string[]}
 *         `copied` and `failed` are items; `errors` says, per failed item, which
 *         paths could not be copied, relative to the project.
 */
function qs_backup_copy(string $from, string $to): array {
    $report = ['copied' => [], 'failed' => [], 'errors' => []];
    foreach (qs_backup_items_in($from) as $item) {
        $copy = qs_backup_copy_item($from, $to, $item);
        if ($copy['ok']) {
            $report['copied'][] = $item;
            continue;
        }
        if ($copy['unread']) {
            require_once __DIR__ . '/dataFolders.php';
            qs_data_folder_note('projects/' . basename($from));
        }
        $report['failed'][] = $item;
        $report['errors'][] = $copy['failed'] === [$item]
            ? "Could not copy $item"
            : "Could not copy all of $item: " . implode(', ', $copy['failed']);
    }
    return $report;
}

/**
 * Remove a project's current item before a restore brings the backup's back, by
 * the one delete's rules (a link removed and never followed, a read-only file
 * removed). `config/` keeps what a backup never holds: its other entries are
 * removed one by one, and a `config` that is a link is left alone and reported.
 *
 * @return array{ok: bool, survived: string[]} paths relative to the project
 */
function qs_backup_remove_item(string $projectPath, string $item): array {
    if ($item !== 'config') {
        $removal = qs_delete_entry($projectPath, $item);
        return ['ok' => $removal['ok'], 'survived' => $removal['survived']];
    }
    $config = $projectPath . '/config';
    if (!file_exists($config) && !is_link($config)) {
        return ['ok' => true, 'survived' => []];
    }
    if (!is_dir($config) || qs_delete_tree_leads_elsewhere($projectPath, 'config', $config)) {
        return ['ok' => false, 'survived' => ['config']];
    }
    $report = ['ok' => true, 'survived' => []];
    foreach (@scandir($config) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || in_array($entry, QS_BACKUP_CONFIG_KEPT, true)) {
            continue;
        }
        $removal = qs_delete_entry($config, $entry);
        if (!$removal['ok']) {
            $report['ok'] = false;
            foreach ($removal['survived'] as $rel) {
                $report['survived'][] = 'config/' . $rel;
            }
        }
    }
    return $report;
}

/**
 * The backups to remove once one more is made, so that `$maxBackups` holds: the
 * oldest, by their folders' modification time. Chosen before the new backup is
 * written, so the storage quota is checked against what the backup removes and a
 * new backup is never one of them. 0 keeps every backup.
 *
 * @return string[] backup names, oldest first
 */
function qs_backup_prune_plan(string $backupsDir, int $maxBackups): array {
    if ($maxBackups <= 0) {
        return [];
    }
    $created = [];
    foreach (glob($backupsDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $created[basename($dir)] = (int) @filemtime($dir);
    }
    asort($created);
    $excess = count($created) + 1 - $maxBackups;
    return $excess > 0 ? array_slice(array_keys($created), 0, $excess) : [];
}
