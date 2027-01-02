<?php
/**
 * How a restore takes a project's place at once, and the door whoever reads a project goes through.
 *
 * A restore brings back up to eight entries of a project. It copies them aside first, where nobody reads, then puts them
 * in the place of the current ones by renames, some milliseconds in all. Several renames are no single step: so whoever
 * reads a project holds its DOOR, shared, and a restore holds it alone for that moment. A page, a command that reads and
 * the panel meet the project as it was before, or as it is after.
 *
 * THE DOOR is a lock in <secure>/tmp/, as the project's own (projectLock.php, which says the order of the two and of the
 * copies'). It is taken where a request is given its project (qs_load_project_context()), and let go with the request, or
 * before what lasts: a file being sent, another server, the wait for the project's lock.
 *
 * WHAT STANDS ASIDE is in QS_RESTORE_FOLDER, at the project's top: on the same disk, so that a rename is one, and under a
 * name that no size, copy or archive of the project takes (QS_PROJECT_WRITE_SIDECARS, FileSystem.php).
 *
 *   <token>/new/    the entries the restore brings, copied from the backup
 *   <token>/old/    the entries they take the place of; and a copy of config.php and routes.php, which are never missing
 *   <token>.json    the files it brings, each with its inode and its date
 *   out.json        the swap is under way, and what was set aside goes back
 *   in.json         the same, once all is aside: what was brought in goes out again first
 *   done.json       the restored project stands
 *
 * The three last are ONE file, which takes another name: a step that needs no room on the disk.
 *
 * STOPPED ANYWHERE, IT LEAVES A WHOLE PROJECT. Whoever comes to the door looks at that name behind it. `out` or `in`
 * while nobody holds the project's lock: the restore is dead, and whoever found it puts the former project back, then
 * goes in. Nobody ever mends a swap without holding that lock: it is the one proof that its restore is not at work.
 *
 * A POWER CUT. What was there before is on the disk; what was just copied may not be, for the half minute a system takes
 * to write it. Having it written first would take longer than the whole restore, while the edits wait. So `done` keeps the
 * mark of the boot it was written in: somebody who comes after another boot compares what was brought in with the backup,
 * and copies again what is torn (qs_restore_verify()). A backup that is removed meanwhile is let go first
 * (qs_restore_let_go()).
 */

declare(strict_types=1);

require_once __DIR__ . '/LockManagement.php'; // lockFilePath()
require_once __DIR__ . '/FileSystem.php';     // qs_copy_file, qs_delete_tree, qs_delete_entry

/** A project's own folder for what a restore prepares and sets aside. */
const QS_RESTORE_FOLDER = '.restore';

/** The two files of a project that are replaced by one rename, and never missing: others look for them without the door. */
const QS_RESTORE_SINGLE = ['config.php', 'routes.php'];

/** Seconds whoever reads a project waits at its door. A swap takes some milliseconds; what lasts longer could not be mended. */
const QS_DOOR_WAIT = 10;

/** Seconds a restore waits for those who are reading, most often a page that waits for its data: new ones wait behind it. */
const QS_RESTORE_DOOR_WAIT = 5;

/** Seconds a rename that Windows refuses is tried again for, in one swap; and in the way back, which is worth more patience. */
const QS_RESTORE_RENAME_WAIT = 1.0;
const QS_RESTORE_BACK_WAIT = 3.0;

/** Seconds after which what a restore copied is on the disk, whatever the system. */
const QS_RESTORE_SETTLED = 120;

/** Bytes up to which a file is compared whole with its backup's, after another start of the system (qs_restore_same_file()). */
const QS_RESTORE_WHOLE_LOOK = 1 << 20;

// ============================================================================
// The door
// ============================================================================

/**
 * The door this request holds, or null. One project a request.
 *
 * @return array{project: string, lock: resource}|null
 */
function &qs_project_door_held(): ?array
{
    static $held = null;
    return $held;
}

/** Go through a project's door, and hold it, shared; answered here, and the request ended, when a swap cut short can't be mended. */
function qs_project_door(string $project): void
{
    if (qs_project_door_enter($project)) {
        return;
    }
    $said = qs_restore_unfinished_said();
    header('Retry-After: ' . QS_DOOR_WAIT);
    if (defined('ROUTES_MANAGEMENT')) {
        require_once __DIR__ . '/../classes/ApiResponse.php';
        ApiResponse::create(503, 'project.restore_unfinished')->withMessage($said)->withData(['retry_after' => QS_DOOR_WAIT])->send();
    }
    http_response_code(503);
    header('Cache-Control: no-store');
    if (defined('QS_API_ARM_COMMANDS')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => $said, 'code' => 'project.restore_unfinished'], JSON_UNESCAPED_SLASHES);
    } else {
        require_once __DIR__ . '/errorHygiene.php';
        header('Content-Type: text/html; charset=utf-8');
        echo qs_fatal_html_page(null, $said);
    }
    exit;
}

/** What is said where a project can't be shown, a swap having stopped halfway and its files being refused since. */
function qs_restore_unfinished_said(): string
{
    return 'A restore of this project was cut short, and its files could not be put back yet: most often another program holds one of them open. '
        . 'Nothing is lost, and it is tried again each time somebody asks. Try again in a moment.';
}

/**
 * The door held, shared, and a whole project behind it; false when that can't be.
 *
 * Where no lock can be made, <secure>/tmp/ being closed to PHP, no restore can be made either: one goes in without.
 */
function qs_project_door_enter(string $project): bool
{
    $held = &qs_project_door_held();
    if ($held !== null && $held['project'] === $project) {
        return true;
    }
    $folder = SECURE_FOLDER_PATH . '/projects/' . $project . '/' . QS_RESTORE_FOLDER;
    $lock = qs_project_door_open($project);
    if ($lock === false) {
        return !qs_restore_unfinished($folder);
    }
    for ($start = hrtime(true); ; clearstatcache(true)) {
        if ((hrtime(true) - $start) / 1e9 > QS_DOOR_WAIT) {
            fclose($lock);
            return false;
        }
        // Looked at before the door is asked for, so that those who wait never keep a restore out of it; and behind it, where it no longer changes.
        if (qs_restore_unfinished($folder)) {
            $mended = qs_restore_mend($project);
            if ($mended === true) {
                continue;
            }
            // Refused, it is for longer than an instant; its restore at work, for an instant.
            $mended === null || usleep(200000);
        } elseif (flock($lock, LOCK_SH | LOCK_NB)) {
            clearstatcache();
            if (!qs_restore_unfinished($folder, $state)) {
                break;
            }
            flock($lock, LOCK_UN);
            continue;
        }
        usleep(random_int(1000, 4000));
    }
    if ($state !== false) {
        qs_restore_sweep($folder, $state, qs_restore_holds_project($project));
    }
    $held = ['project' => $project, 'lock' => $lock];
    // A request that ends holds it no longer than that: not while its answer is on its way, nor while the project is measured.
    static $ends = false;
    $ends || register_shutdown_function(qs_project_door_leave(...));
    $ends = true;
    return true;
}

/** Let the door go, when this request holds it: before a file is sent, another server is asked, or the project's lock is waited for. */
function qs_project_door_leave(): void
{
    $held = &qs_project_door_held();
    if ($held !== null) {
        qs_project_door_close($held['project'], $held['lock']);
        $held = null;
    }
}

/** Whether a project is gone for good: neither its folder is there, nor the one a deletion sets aside, which it may put back. */
function qs_project_gone_for_good(string $project): bool
{
    require_once __DIR__ . '/projectIdentity.php'; // qs_project_removing_path()
    clearstatcache(true);
    return !is_dir(SECURE_FOLDER_PATH . '/projects/' . $project) && !is_dir(qs_project_removing_path($project));
}

/** Let a door's lock go, and its file with it when the project is gone for good: taken away while the project may come back, it would leave those inside on a door that nobody sees. */
function qs_project_door_close(string $project, mixed $lock): void
{
    if (!is_dir(SECURE_FOLDER_PATH . '/projects/' . $project) && qs_project_gone_for_good($project)) {
        @unlink(lockFilePath('project_door_' . $project));
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

/** What $read answers, the door of a project held meanwhile: for whoever looks at another project than the one the request was given. */
function qs_project_through_door(string $project, callable $read): mixed
{
    $held = &qs_project_door_held();
    if ($held !== null && $held['project'] === $project) {
        return $read();
    }
    $own = $held;
    $held = null;
    qs_project_door_enter($project);
    try {
        return $read();
    } finally {
        qs_project_door_leave();
        $held = $own;
    }
}

/** The file of a project's door, open, or false. It is empty, stays for the next one, and goes with its project (qs_project_lock_forget()). */
function qs_project_door_open(string $project): mixed
{
    $path = lockFilePath('project_door_' . $project);
    $lock = is_link($path) ? false : @fopen($path, 'c');
    if ($lock === false && !is_dir(dirname($path)) && @mkdir(dirname($path), 0700, true)) {
        $lock = @fopen($path, 'c');
    }
    return $lock;
}

/**
 * The door held alone, once those inside have left; null after $wait seconds, false when its file can't be made or opened. ⚠ Only for whoever holds the project's lock.
 *
 * @return resource|false|null
 */
function qs_project_door_alone(string $project, float $wait): mixed
{
    qs_project_door_leave();
    $lock = qs_project_door_open($project);
    $start = hrtime(true);
    while ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
        if ((hrtime(true) - $start) / 1e9 > $wait) {
            fclose($lock);
            return null;
        }
        usleep(random_int(500, 2000));
    }
    return $lock;
}

// ============================================================================
// The state
// ============================================================================

/** Whether a swap was begun and not ended there, or the system started again since one ended. $state: what the folder says, null when nothing, false when there is no folder. */
function qs_restore_unfinished(string $folder, array|null|false &$state = false): bool
{
    // The project's own folder alone: what a link in its place leads to says nothing of this project (is_link() knows no junction).
    $state = is_dir($folder) && !qs_delete_tree_leads_elsewhere(dirname($folder), QS_RESTORE_FOLDER, $folder) ? qs_restore_state($folder) : false;
    // One that says `done` and can't be read keeps nobody out: the project is the restored one. Nor does one this request has looked at already, whatever it could do about it.
    return is_array($state) && !($state['word'] === 'done' && (!$state['read'] || qs_restore_same_boot($state) || qs_restore_looked($folder) || qs_restore_looked_lately($folder)));
}

/**
 * Whether somebody compared the project with its backup less than a minute ago, since the system started, and left files that could not be copied again: one a minute tries, and the others go in.
 *
 * It is the date of the word, which needs no room on the disk.
 */
function qs_restore_looked_lately(string $folder): bool
{
    clearstatcache(true, "$folder/done.json");
    $at = (int) @filemtime("$folder/done.json");
    return $at > time() - hrtime(true) / 1e9 && abs(time() - $at) < 60;
}

/** Whether this request has compared a restored project with its backup. */
function qs_restore_looked(string $folder, bool $yes = false): bool
{
    static $looked = [];
    if ($yes) {
        $looked[$folder] = true;
    }
    return isset($looked[$folder]);
}

/**
 * What a restore left said in its folder, `out` and `in` before `done`, which an earlier restore may have left; null when nothing is.
 *
 * ⚠ A word that is there and can't be read says `read` false, and nothing else: the list of what was moved is not known then, which is not that nothing was.
 *
 * @return array{word: string, read: bool, token: string, backup: string, former: list<string>, brought: list<string>, single: array<string, bool>, mark: string|int, from: int, at: int}|null
 */
function qs_restore_state(string $folder): ?array
{
    if (is_link($folder)) {
        return null;
    }
    foreach (['out', 'in', 'done'] as $word) {
        if (is_file("$folder/$word.json")) {
            $state = qs_restore_read("$folder/$word.json");
            return ['word' => $word, 'read' => $state !== null] + ($state ?? []) + ['token' => '', 'backup' => '', 'former' => [], 'brought' => [], 'single' => [], 'mark' => '', 'from' => 0, 'at' => 0];
        }
    }
    return null;
}

/** A state as it was written, or null when it can't be read whole. */
function qs_restore_read(string $file): ?array
{
    $state = json_decode((string) @file_get_contents($file), true);
    if (!is_array($state) || !is_string($state['token'] ?? null) || !is_array($state['former'] ?? null) || !is_array($state['brought'] ?? null) || !is_array($state['single'] ?? null)) {
        return null;
    }
    $state['former'] = array_map(rawurldecode(...), $state['former']);
    $state['brought'] = array_map(rawurldecode(...), $state['brought']);
    return $state;
}

/** The files a restore brought, by their path in the project: the inode and the date of each. Null when its list can't be read. */
function qs_restore_files(string $list): ?array
{
    $files = json_decode((string) @file_get_contents($list), true);
    return is_array($files) ? array_combine(array_map(static fn (int|string $name): string => rawurldecode((string) $name), array_keys($files)), $files) : null;
}

/** A name as JSON can hold it, whatever its bytes are: a file put in by hand need not be named in UTF-8. */
function qs_restore_name(string $name): string
{
    return str_replace('%2F', '/', rawurlencode($name));
}

/** What tells this start of the system from another: the one Linux gives it, else the moment it began, by the clock. */
function qs_restore_boot(): string|int
{
    $id = PHP_OS_FAMILY === 'Linux' ? trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id')) : '';
    return $id !== '' ? $id : (int) round(microtime(true) - hrtime(true) / 1e9);
}

/** Whether a state was written since the system started. A clock that is set says no for nothing, and some files are compared. */
function qs_restore_same_boot(array $state): bool
{
    $boot = qs_restore_boot();
    return is_int($boot) && is_int($state['mark']) ? abs($boot - $state['mark']) <= 5 : $boot === $state['mark'];
}

/** Whether this request holds the project's lock. */
function qs_restore_holds_project(string $project): bool
{
    return function_exists('qs_project_lock_held') && (qs_project_lock_held()['project'] ?? null) === $project;
}

/**
 * Remove what a restore left aside, once it is of no more use: all of it by whoever holds the project's lock, nobody preparing one then; by anybody else the word alone, and its list, so that a later start of the system finds nothing to compare.
 */
function qs_restore_sweep(string $folder, ?array $state, bool $holds): void
{
    // After another start of the system the word stays until every file was looked at, and copied again where it had to be.
    if ($state !== null && ($state['word'] !== 'done' || !$state['read'] || !qs_restore_same_boot($state) || abs(time() - (int) $state['at']) <= QS_RESTORE_SETTLED)) {
        return;
    }
    if ($holds) {
        qs_restore_clear($folder, null);
        @rmdir($folder);
    } elseif ($state !== null) {
        @unlink("$folder/done.json");
        $state['token'] === '' || @unlink($folder . '/' . $state['token'] . '.json');
        @rmdir($folder);
    }
}

// ============================================================================
// A restore: its files aside, then the swap
// ============================================================================

/**
 * A folder of its own for a restore, by its path; null when none can be made. What earlier ones left goes, but what says that the last one is not on the disk yet.
 *
 * ⚠ Whoever calls it holds the copies' lock and the project's.
 */
function qs_restore_begin(string $project): ?string
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = $root . '/' . QS_RESTORE_FOLDER;
    @mkdir($folder, 0700);
    clearstatcache(true);
    if (!is_dir($folder) || qs_delete_tree_leads_elsewhere($root, QS_RESTORE_FOLDER, $folder)) {
        error_log('QuickSite: the restore of ' . $project . ' could make no folder ' . QS_RESTORE_FOLDER . ' in the project, or something else stands there: a link or a file is to be removed by hand.');
        return null;
    }
    $state = qs_restore_state($folder);
    if ($state !== null && $state['word'] !== 'done') {
        return null;
    }
    qs_restore_clear($folder, $state['token'] ?? null);
    $mine = $folder . '/' . bin2hex(random_bytes(6));
    return @mkdir($mine, 0700) && @mkdir("$mine/new", 0700) && @mkdir("$mine/old", 0700) ? $mine : null;
}

/**
 * Copy what a backup brings into a restore's own folder, and say what the swap will move. Nothing of the project changes.
 *
 * $mine: the folder qs_restore_begin() made. It keeps going past a failure, and names each item that is not whole.
 *
 * @param string[] $items what the backup holds (qs_backup_items_in())
 * @return array{files: int, failed: string[], errors: string[]}
 */
function qs_restore_prepare(string $project, string $mine, string $backupPath, array $items): array
{
    require_once __DIR__ . '/projectBackup.php'; // qs_backup_copy_item(), QS_BACKUP_CONFIG_KEPT
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $report = ['files' => 0, 'failed' => [], 'errors' => []];
    $entries = $single = [];
    $from = time();
    $mounts = qs_restore_mounts($root);
    $disk = @stat($mine)['dev'] ?? null;
    foreach ($items as $item) {
        $fault = null;
        $elsewhere = null;
        foreach ($mounts ?? [] as $mount) {
            $elsewhere ??= $mount === $item || str_starts_with($mount, "$item/") ? $mount : null;
        }
        if ($mounts === null && ($found = qs_restore_on_another_disk("$root/$item", $disk)) !== null) {
            $elsewhere = substr($found, strlen($root) + 1);
        }
        if ($elsewhere !== null) {
            $fault = "Could not replace $item: $elsewhere is mounted from another disk, or from another folder of the server. Unmount it, restore, then copy what was restored there into it before you mount it again";
        } elseif (in_array($item, QS_RESTORE_SINGLE, true)) {
            $single[$item] = file_exists("$root/$item") || is_link("$root/$item");
            $fault = qs_restore_prepare_single("$backupPath/$item", "$root/$item", "$mine/new/$item", "$mine/old/$item") ? null : "Could not restore $item";
            $report['files'] += $fault === null ? 1 : 0;
        } else {
            $copy = qs_backup_copy_item($backupPath, "$mine/new", $item);
            $report['files'] += $copy['files'];
            if (!$copy['ok']) {
                $fault = $copy['failed'] === [$item] ? "Could not restore $item" : "Could not restore all of $item: " . implode(', ', $copy['failed']);
            } elseif ($item !== 'config' || (!file_exists("$root/config") && !is_link("$root/config"))) {
                $entries[] = $item;
            } elseif (!is_dir("$root/config") || !is_dir("$mine/new/config") || qs_delete_tree_leads_elsewhere($root, 'config', "$root/config") || !@mkdir("$mine/old/config", 0700)) {
                // It keeps the project's name, and a link is not followed.
                $fault = 'Could not replace the current config before restoring it: config';
            } else {
                $there = array_merge(@scandir("$root/config") ?: [], @scandir("$mine/new/config") ?: []);
                foreach (array_diff(array_unique($there), ['.', '..'], QS_BACKUP_CONFIG_KEPT) as $name) {
                    $entries[] = "config/$name";
                }
            }
        }
        if ($fault !== null) {
            $report['failed'][] = $item;
            $report['errors'][] = $fault;
        }
    }
    if ($report['failed'] !== []) {
        return $report;
    }

    // The list, then the state, each on the disk before a word of it counts.
    $files = [];
    qs_restore_list("$mine/new", '', $files);
    $there = static fn (string $in): array => array_map(qs_restore_name(...), array_values(array_filter($entries, static fn (string $entry): bool => file_exists("$in/$entry") || is_link("$in/$entry"))));
    $state = ['token' => basename($mine), 'backup' => basename($backupPath), 'former' => $there($root), 'brought' => $there("$mine/new"), 'single' => $single, 'mark' => qs_restore_boot(), 'from' => $from, 'at' => time()];
    if (!qs_restore_write("$mine.json", $files) || !qs_restore_write("$mine/state.json", $state)) {
        $report['failed'] = $items;
        $report['errors'][] = 'Could not write beside the files to restore';
    }
    return $report;
}

/** One of the two files that are replaced by one rename: the backup's, ready with the mode of the one it replaces, and a copy of that one to go back to. */
function qs_restore_prepare_single(string $from, string $current, string $new, string $old): bool
{
    $unread = false;
    if (!is_file($from) || !qs_copy_file($from, $new, $unread)) {
        return false;
    }
    if (is_link($current)) {
        return @symlink((string) @readlink($current), $old);
    }
    if (!file_exists($current)) {
        return true;
    }
    if (!qs_copy_file($current, $old, $unread)) {
        return false;
    }
    // The way back is on the disk before it may be needed: nothing looks at it again after a power cut. Before its mode, which may be read-only.
    qs_restore_flush_file($old);
    $mode = PHP_OS_FAMILY === 'Windows' ? false : @fileperms($current);
    if ($mode !== false) {
        @chmod($new, $mode & 07777);
        @chmod($old, $mode & 07777);
    }
    return true;
}

/**
 * What is mounted inside a folder, by its path in it: another disk, or another folder of the same one, which no number of a disk tells. Null where the system does not say, [] on Windows, where such a folder is a link.
 *
 * It can't be moved at once, and would be carried away with the folder above it.
 *
 * @return list<string>|null
 */
function qs_restore_mounts(string $folder): ?array
{
    if (PHP_OS_FAMILY === 'Windows') {
        return [];
    }
    static $points = null;
    $points ??= @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES) ?: [];
    $real = realpath($folder);
    if ($points === [] || $real === false) {
        return null;
    }
    $found = [];
    foreach ($points as $line) {
        // Its fifth word, a space or a backslash in it written as three digits.
        $point = preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr((int) octdec($m[1])), explode(' ', $line)[4] ?? '');
        if (str_starts_with((string) $point, $real . '/')) {
            $found[] = substr((string) $point, strlen($real) + 1);
        }
    }
    return $found;
}

/** The same, asked of each folder by the number of its disk, where the system does not say what is mounted: the first one of an entry, itself included, that stands on another disk than $disk, or null. */
function qs_restore_on_another_disk(string $path, ?int $disk): ?string
{
    if (is_link($path) || !is_dir($path)) {
        return null;
    }
    if ((@stat($path)['dev'] ?? null) !== $disk) {
        return $path;
    }
    foreach (PHP_OS_FAMILY === 'Windows' ? [] : (@scandir($path) ?: []) as $name) {
        $found = $name === '.' || $name === '..' ? null : qs_restore_on_another_disk("$path/$name", $disk);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

/** The files under a folder, by their path in it: the inode and the date of each. */
function qs_restore_list(string $folder, string $rel, array &$files): void
{
    foreach (@scandir($folder . '/' . $rel) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $rel === '' ? $name : $rel . '/' . $name;
        if (is_dir("$folder/$path")) {
            qs_restore_list($folder, $path, $files);
        } elseif (($is = @stat("$folder/$path")) !== false) {
            $files[qs_restore_name($path)] = [$is['ino'], $is['mtime']];
        }
    }
}

/**
 * Put what was prepared in the place of the project's current entries, while nobody reads; or leave the project as it was.
 *
 * ⚠ Whoever calls it holds the copies' lock and the project's.
 *
 * @return array{ok: bool, why: string|null, entry: string|null} why: `read`, those inside did not leave; `lock`, the door could not be made; `refused`, the
 *         system would not move `entry`; `gone`, the project was deleted meanwhile; `cut`, it could not be put back either,
 *         and whoever comes to the door next tries again
 */
function qs_restore_swap(string $project, string $mine): array
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = dirname($mine);
    $no = static fn (string $why, ?string $entry = null): array => ['ok' => false, 'why' => is_dir($folder) ? $why : 'gone', 'entry' => $entry];
    $until = hrtime(true) + (int) (QS_RESTORE_RENAME_WAIT * 1e9);
    $state = qs_restore_read("$mine/state.json");
    // From here on whoever comes to the door waits; those inside finish.
    if ($state === null || !qs_restore_rename("$mine/state.json", "$folder/out.json", $until)) {
        return $no('refused', QS_RESTORE_FOLDER);
    }
    qs_restore_flush_folder($folder);
    $door = qs_project_door_alone($project, QS_RESTORE_DOOR_WAIT);
    if (!is_resource($door)) {
        // Nobody is held at a door that isn't there: a restore is not made without one.
        @unlink("$folder/out.json");
        return $no($door === null ? 'read' : 'lock');
    }

    $until = hrtime(true) + (int) (QS_RESTORE_RENAME_WAIT * 1e9);
    $stuck = null;
    $move = static function (array $entries, string $from, string $to) use ($until, &$stuck): bool {
        foreach ($entries as $entry) {
            $at = null;
            if (!qs_restore_move("$from/$entry", "$to/$entry", $until, null, $at)) {
                // By its path in the project, whichever of the two places it is in.
                $stuck = $at !== null && str_starts_with($at, "$from/") ? substr($at, strlen($from) + 1) : $entry;
                return false;
            }
        }
        return true;
    };
    $ok = $move($state['former'], $root, "$mine/old")
        && qs_restore_rename("$folder/out.json", "$folder/in.json", $until)
        && $move($state['brought'], "$mine/new", $root)
        && $move(array_keys($state['single']), "$mine/new", $root)
        && qs_restore_rename("$folder/in.json", "$folder/done.json", $until);
    // Back by what this request knows, whether or not the word can be read again.
    $back = $ok || qs_restore_roll_back($root, ['word' => is_file("$folder/in.json") ? 'in' : 'out', 'read' => true] + $state);
    if ($ok) {
        qs_restore_tell_opcache($root, array_keys(qs_restore_files("$mine.json") ?? []));
    }
    clearstatcache(true);
    qs_project_door_close($project, $door);
    if ($ok) {
        qs_restore_flush_folder($folder);
        return ['ok' => true, 'why' => null, 'entry' => null];
    }
    return $no($back ? 'refused' : 'cut', $stuck);
}

/** Remove a restore's own folder, once it is over: the former files, or those it did not bring. Its word and its list stay when it restored, and no other's. */
function qs_restore_end(string $mine, bool $restored): void
{
    qs_delete_tree($mine);
    if ($restored) {
        qs_restore_clear(dirname($mine), basename($mine));
        return;
    }
    @unlink("$mine.json");
    @rmdir(dirname($mine));
}

/** Whether a name in `.restore/` is one that a restore gives: a word, its own folder, or the list of its files. Anything else there is somebody's, and is left. */
function qs_restore_gives(string $name): bool
{
    return preg_match('/^(?:(?:out|in|done)\.json|again|[0-9a-f]{12}(?:\.json)?)$/D', $name) === 1;
}

/** Remove all that restores left aside, and nothing else that stands there, but the word of the one that stands, and its list: $token, null for none. */
function qs_restore_clear(string $folder, ?string $token): void
{
    foreach (@scandir($folder) ?: [] as $name) {
        if (qs_restore_gives($name) && ($token === null || !in_array($name, ['done.json', "$token.json"], true))) {
            qs_delete_entry($folder, $name);
        }
    }
}

/**
 * Put the former project back, from wherever a swap stopped. Asked again after another stop, it goes on from there. False when an entry would not move: the state stays, and with it the next try.
 *
 * ⚠ Whoever calls it holds the project's lock, and the door alone.
 */
function qs_restore_roll_back(string $root, ?array $state): bool
{
    if ($state === null || $state['word'] === 'done') {
        return true;
    }
    if (!$state['read']) {
        return false;
    }
    $folder = $root . '/' . QS_RESTORE_FOLDER;
    $mine = $folder . '/' . $state['token'];
    $until = hrtime(true) + (int) (QS_RESTORE_BACK_WAIT * 1e9);
    if ($state['word'] === 'in') {
        // All that stands at these names was brought in: the former entries were aside, every one, before the first came.
        foreach ($state['brought'] as $entry) {
            if (!qs_restore_move("$root/$entry", "$mine/new/$entry", $until, $folder)) {
                return false;
            }
        }
        if (!qs_restore_rename("$folder/in.json", "$folder/out.json", $until)) {
            return false;
        }
    }
    foreach ($state['former'] as $entry) {
        if (!qs_restore_move("$mine/old/$entry", "$root/$entry", $until, $folder)) {
            return false;
        }
    }
    foreach ($state['single'] as $file => $had) {
        // Still among the new ones, it took nobody's place: the one there is the former, which another program may be holding.
        if (is_file("$mine/new/$file")) {
            continue;
        }
        if ($had ? !qs_restore_move("$mine/old/$file", "$root/$file", $until, $folder) : is_file("$root/$file") && !@unlink("$root/$file")) {
            return false;
        }
    }
    qs_restore_tell_opcache($root, array_keys($state['single']));
    clearstatcache(true);
    return @unlink("$folder/out.json");
}

/**
 * Move an entry to where it goes, whole. What stands there is joined, folder by folder.
 *
 * $again, the restore's folder: some of it may have been moved before a stop, or all of it: one that is no more where it was is then where it goes, and is looked for there. Never taken for granted: a deletion sets a whole project aside for a moment, and may put it back.
 *
 * $stuck: OUT, what would not move.
 *
 * Windows refuses a folder while a file in it is open, and lets that very file be renamed, its reader going on: so a folder refused goes entry by entry.
 */
function qs_restore_move(string $from, string $to, int $until, ?string $again = null, ?string &$stuck = null): bool
{
    clearstatcache(true);
    if (!file_exists($from) && !is_link($from)) {
        if ($again !== null && (file_exists($to) || is_link($to) || qs_restore_taken_away($from, $to, $again))) {
            return true;
        }
        $stuck ??= $from;
        return false;
    }
    $folder = is_dir($from) && !qs_delete_tree_leads_elsewhere(dirname($from), basename($from), $from);
    if (!$folder) {
        if (!qs_restore_rename($from, $to, $until)) {
            $stuck ??= $from;
            return false;
        }
        return true;
    }
    if (!file_exists($to) && !is_link($to) && qs_restore_rename($from, $to, min($until, hrtime(true) + 50_000_000))) {
        return true;
    }
    // A container's disk refuses a folder of its image, and lets its files be renamed. Where the system does not say what is mounted here, a file could be copied from one disk to another: none is moved.
    $names = PHP_OS_FAMILY === 'Windows' || qs_restore_mounts(dirname($from)) !== null ? @scandir($from) : false;
    if ($names === false || (!is_dir($to) && !@mkdir($to, (int) @fileperms($from) & 0777))) {
        $stuck ??= $from;
        return false;
    }
    foreach ($names as $name) {
        if ($name !== '.' && $name !== '..' && !qs_restore_move("$from/$name", "$to/$name", $until, null, $stuck)) {
            return false;
        }
    }
    // One that stays, a program listing it or a disk of its own beginning there, is empty: what comes in its place joins it.
    if (!@rmdir($from)) {
        usleep(5000);
        @rmdir($from);
    }
    return true;
}

/** What a backup is called in the list's own folder while it is copied there, from another disk. No list takes a name that begins with a dot. */
const QS_BACKUP_ARRIVING = '.making-';

/**
 * Put a backup that was made aside among the project's, under its name: whole, or not at all.
 *
 * One rename, as a rule. Where the backups stand on a disk of their own, which a rename does not reach, it is copied there under a name no list takes, then named. What a stop leaves there goes with the next backup or restore (qs_project_unfinished_backups_remove()).
 *
 * $wait: the seconds a rename that Windows refuses is tried again for, while another program reads one of its files.
 */
function qs_backup_into_list(string $aside, string $backupsDir, string $name, float $wait = QS_RESTORE_BACK_WAIT): bool
{
    $until = hrtime(true) + (int) ($wait * 1e9);
    if (qs_restore_rename($aside, "$backupsDir/$name", $until)) {
        return true;
    }
    if ((@stat($aside)['dev'] ?? null) === (@stat($backupsDir)['dev'] ?? null) && !in_array('backups', qs_restore_mounts(dirname($backupsDir)) ?? [], true)) {
        return false;
    }
    require_once __DIR__ . '/projectKeyFiles.php'; // qs_project_key_files_protect()
    $there = $backupsDir . '/' . QS_BACKUP_ARRIVING . $name;
    $whole = @mkdir($there, 0700) && qs_copy_tree($aside, $there)['ok'];
    qs_project_key_files_protect($there);
    // Some disks keep no modes, and refuse to be asked for one.
    @chmod($there, 0755);
    if ($whole && qs_restore_rename($there, "$backupsDir/$name", hrtime(true) + (int) ($wait * 1e9))) {
        return true;
    }
    qs_delete_tree($there);
    return false;
}

/** Whether an entry is in neither place while the project is there: somebody took it away by hand. Looked at twice, a moment apart, since a whole project set aside by a deletion comes back at once. */
function qs_restore_taken_away(string $from, string $to, string $folder): bool
{
    for ($look = 0; $look < 2; $look++) {
        $look === 0 || usleep(20000);
        clearstatcache(true);
        if (file_exists($from) || is_link($from) || file_exists($to) || is_link($to) || !is_dir($folder)) {
            return false;
        }
    }
    error_log('QuickSite: a restore is undone, and ' . basename($to) . ' is there no more: it was removed meanwhile, and not by QuickSite.');
    return true;
}

/**
 * One rename, tried again until $until where the system refuses it: a virus scan, a listing. Linux refuses for good.
 *
 * ⚠ Never from one disk to another, where PHP copies the file and then removes it: stopped in between, that leaves a piece of one.
 */
function qs_restore_rename(string $from, string $to, int $until): bool
{
    clearstatcache(true);
    // Of folders alone: a container's disk may give a file another number than the folder it is in.
    if ((@stat(is_dir($from) && !is_link($from) ? $from : dirname($from))['dev'] ?? null) !== (@stat(dirname($to))['dev'] ?? false)) {
        return false;
    }
    while (!@rename($from, $to)) {
        if (PHP_OS_FAMILY !== 'Windows' || hrtime(true) >= $until) {
            return false;
        }
        usleep(random_int(500, 2000));
        clearstatcache(true);
    }
    return true;
}

/** A small file of a restore, whole and on the disk before its name counts. */
function qs_restore_write(string $path, array $what): bool
{
    $text = json_encode($what, JSON_UNESCAPED_SLASHES);
    $handle = $text === false ? false : @fopen($path, 'xb');
    if ($handle === false) {
        return false;
    }
    $whole = @fwrite($handle, $text) === strlen($text) && @fflush($handle);
    @fsync($handle);
    fclose($handle);
    return $whole;
}

/** Have a folder's names on the disk, where the system lets a folder be opened: Linux. */
function qs_restore_flush_folder(string $folder): void
{
    $handle = PHP_OS_FAMILY === 'Windows' ? false : @fopen($folder, 'r');
    if ($handle !== false) {
        @fsync($handle);
        fclose($handle);
    }
}

/** OPcache may keep what a PHP file said for some seconds, or for good: it is told of each one that changed. */
function qs_restore_tell_opcache(string $root, array $files): void
{
    require_once __DIR__ . '/opcacheHygiene.php';
    foreach ($files as $file) {
        if (str_ends_with((string) $file, '.php')) {
            qs_opcache_invalidate("$root/$file");
        }
    }
}

// ============================================================================
// What a stop left
// ============================================================================

/** Mend what a restore that died left, or what a power cut did to a restored project: true once it is. Null when somebody holds the project, its restore most often; false when it can't be mended now. */
function qs_restore_mend(string $project): ?bool
{
    static $said = false;
    $lock = null;
    if (!qs_restore_holds_project($project)) {
        // Nobody holds the project: whoever was at the swap is dead. Asked for once, and never waited for here.
        require_once __DIR__ . '/quota.php';   // qs_rate_lock_is_current()
        $path = lockFilePath('project_' . $project);
        $lock = is_link($path) ? false : @fopen($path, 'c');
        if ($lock === false) {
            return false;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB) || !qs_rate_lock_is_current($lock, $path)) {
            fclose($lock);
            return null;
        }
    }
    // Ended by PHP's time limit, it would be begun again by each who comes.
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    $door = qs_project_door_alone($project, 1.0);
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $mended = false;
    if (is_resource($door)) {
        clearstatcache(true);
        if (!qs_restore_unfinished($root . '/' . QS_RESTORE_FOLDER, $state)) {
            $mended = true;
        } elseif ($state['word'] === 'done') {
            qs_restore_verify($project, $state);
            $mended = true;
        } else {
            $mended = qs_restore_roll_back($root, $state);
            // Once a request, however often it tries.
            ($said && !$mended) || error_log("QuickSite: a restore of the project '{$project}' was cut short: " . ($mended
                ? 'the project is as it was before it.'
                : 'its files can not all be put back yet, and nobody reads the project meanwhile. What holds one of them: another program, or a right PHP does not have in the project\'s folder.'));
        }
        qs_project_door_close($project, $door);
    }
    $said = $said || !$mended;
    if ($lock !== null) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit((int) ini_get('max_execution_time'));
    }
    return $mended;
}

/**
 * Compare what a restore brought in with its backup, after another start of the system, and copy again what is torn.
 *
 * A file is the one brought in while it has its inode, and a date of when the files were copied. Any other was put there since, by an edit or by hand, whatever its date, and is left.
 */
function qs_restore_verify(string $project, array $state): void
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = $root . '/' . QS_RESTORE_FOLDER;
    $backup = $root . '/backups/' . $state['backup'];
    $files = qs_restore_files($folder . '/' . $state['token'] . '.json');
    $again = $lost = [];
    // The former files, when the system stopped before they were removed: they are of no more use, and may be what fills the disk.
    if (preg_match('/^[0-9a-f]+$/D', $state['token']) === 1) {
        qs_delete_entry($folder, $state['token']);
    }
    if ($files === null && is_file($folder . '/' . $state['token'] . '.json')) {
        // Its list is there and can't be read for now: nothing is known, and the next one who comes looks.
        qs_restore_looked($folder, true);
        return;
    }
    $later = false;
    if ($state['backup'] === '' || !is_array($files) || !is_dir($backup)) {
        $lost[] = 'its list or its backup is not there';
        $files = [];
    }
    foreach ($files as $file => $was) {
        $is = @stat("$root/$file");
        if ($is === false || $is['ino'] !== $was[0] || $is['mtime'] > $was[1] || $is['mtime'] < $state['from'] - 2 || qs_restore_same_file("$root/$file", "$backup/$file")) {
            continue;
        }
        $unread = false;
        $ready = "$folder/again";
        @unlink($ready);
        $whole = qs_copy_file("$backup/$file", $ready, $unread) && qs_restore_same_file($ready, "$backup/$file");
        if ($whole) {
            @chmod($ready, (int) $is['mode'] & 0777);
            qs_restore_flush_file($ready);
        }
        // A piece of it, the disk being full, takes nobody's place.
        if ($whole && qs_restore_rename($ready, "$root/$file", hrtime(true) + (int) (QS_RESTORE_RENAME_WAIT * 1e9))) {
            $again[] = $file;
        } else {
            @unlink($ready);
            $lost[] = $file;
            // One the backup no longer holds will never be copied again.
            $later = $later || is_file("$backup/$file");
        }
    }
    qs_restore_tell_opcache($root, $again);
    if ($again !== [] || $lost !== []) {
        error_log("QuickSite: the system stopped soon after a restore of the project '{$project}': " . count($again) . ' file(s) copied again from its backup'
            . ($lost === [] ? '.' : ', and not: ' . implode(', ', array_slice($lost, 0, 20)) . '. Restore it again, or look at these.'));
    }
    // Nobody is kept out of a restored project, whatever could be done. A file that could not be copied again is tried by the next one who comes.
    qs_restore_looked($folder, true);
    if ($later) {
        @touch("$folder/done.json");
        return;
    }
    // Looked at once: the mark is this start's from now on. Where it can't be written, the disk being full, the word goes.
    unset($state['word'], $state['read']);
    $state['former'] = array_map(qs_restore_name(...), $state['former']);
    $state['brought'] = array_map(qs_restore_name(...), $state['brought']);
    @unlink("$folder/again");
    if (!qs_restore_write("$folder/again", ['mark' => qs_restore_boot()] + $state)
        || !qs_restore_rename("$folder/again", "$folder/done.json", hrtime(true) + (int) (QS_RESTORE_RENAME_WAIT * 1e9))) {
        @unlink("$folder/again");
        @unlink("$folder/done.json");
    }
}

/**
 * Whether a file holds the bytes it was copied from, as far as a power cut can tell: one that had not reached the disk whole is shorter, or ends in nothing. So a large one is compared by its size, its end and sixteen places on the way, and a project of gigabytes is looked at in seconds. One that can't be read is not the same.
 */
function qs_restore_same_file(string $one, string $other): bool
{
    $size = @filesize($one);
    if ($size === false || $size !== @filesize($other)) {
        return false;
    }
    if ($size <= QS_RESTORE_WHOLE_LOOK) {
        return ($sum = @md5_file($one)) !== false && $sum === @md5_file($other);
    }
    $a = @fopen($one, 'rb');
    $b = @fopen($other, 'rb');
    $same = $a !== false && $b !== false;
    for ($i = 0; $same && $i <= 16; $i++) {
        $at = $i === 16 ? $size - 65536 : intdiv($size, 16) * $i;
        $same = fseek($a, $at) === 0 && fseek($b, $at) === 0 && ($read = fread($a, $i === 16 ? 65536 : 4096)) !== false && $read === fread($b, $i === 16 ? 65536 : 4096);
    }
    $a === false || fclose($a);
    $b === false || fclose($b);
    return $same;
}

/** Have a file's bytes on the disk. */
function qs_restore_flush_file(string $path): void
{
    $handle = @fopen($path, 'r+b');
    if ($handle !== false) {
        @fsync($handle);
        fclose($handle);
    }
}

/**
 * Before a backup is removed: when the project was restored from it a moment ago, have the restored files on the disk, since nothing could mend them after. Else nothing.
 */
function qs_restore_let_go(string $project, string $backup): void
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = $root . '/' . QS_RESTORE_FOLDER;
    $state = is_dir($folder) && !qs_delete_tree_leads_elsewhere($root, QS_RESTORE_FOLDER, $folder) ? qs_restore_state($folder) : null;
    if ($state === null || $state['word'] !== 'done' || $state['backup'] !== $backup) {
        return;
    }
    if (abs(time() - (int) $state['at']) <= QS_RESTORE_SETTLED) {
        foreach (qs_restore_files($folder . '/' . $state['token'] . '.json') ?? [] as $file => $was) {
            if (@fileinode("$root/$file") === $was[0]) {
                qs_restore_flush_file("$root/$file");
            }
        }
    }
    @unlink("$folder/done.json");
    @unlink($folder . '/' . $state['token'] . '.json');
    @rmdir($folder);
}
