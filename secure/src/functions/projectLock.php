<?php
/**
 * The locks of a project, and their order. The first below, the project's own, is the one
 * that commands know: two that change a project at the same moment are made one after the
 * other, so that what each answered as saved is there.
 *
 * A command reads a file, changes it and writes it back, and most write several. Two
 * of them side by side would each read the same text, and the second to write would
 * undo the first. So a command that changes a project holds this lock from before it
 * reads anything of it, its settings and its routes included, to its last write; the
 * next one waits, a few hundredths of a second as a rule.
 *
 * ONE A PROJECT, never one a file: a command that writes three files would need three
 * locks, and an order between them that every new command would have to know. It is
 * taken in one place, the dispatcher (public/management/index.php); uploadMedia alone
 * takes it itself, once its file is here.
 *
 * WHO TAKES IT: every command of a project that is no read, by the write rate's own
 * list (qs_write_rate_counts()), but those named below. So a new command holds it
 * until somebody says otherwise here. A read never takes it and never waits: each file
 * is replaced whole (qs_write_file_whole(), jsonIo.php), so a read meets the old text
 * or the new one.
 *
 * THE THREE LOCKS OF A PROJECT, ALWAYS IN THIS ORDER. A restore replaces a whole project,
 * so it has two more, which keep it away from those who take the project's for nothing.
 * Each is an empty file in <secure>/tmp/. Nobody asks for one while holding a later one.
 *
 *   1. the copies'    .project_copies_<id>.lock   shared by the commands that copy a
 *                     project (QS_COMMANDS_THAT_COPY_A_PROJECT), alone for a restore;
 *                     from before anything is read to the answer. So a copy is the
 *                     project before a restore or the one after it, never files of both
 *   2. the project's  .project_<id>.lock          alone for whoever changes the project,
 *                     a restore among them, which lets it go as soon as the restored
 *                     project stands
 *   3. the door       .project_door_<id>.lock     shared by whoever reads the project;
 *                     alone for a restore, for the moment it takes the project's place
 *                     (projectRestore.php)
 *
 * ⚠ A request holds the door from the moment it is given its project. So whoever asks
 * for the project's lock after that, an upload or the end of a backup, lets the door go
 * first, or a restore, which waits for the door, and that one, which waits for the
 * restore, would wait for each other. And whoever holds the project goes through the door
 * before it does anything there: a restore that was cut short is mended behind it.
 * qs_project_lock() does both.
 *
 * THEIR ORDER WITH THE OTHERS: these three come first. A command takes the small locks of
 * the write rate, of the sizes, of the logs and of the user interface while it holds
 * them. ⚠ Whoever holds one of the user interface's never asks for these and waits: an
 * account's deletion holds the accounts' and the rosters' while it deletes projects.
 *
 * THEY END with the answer: let go just before that is sent, so that a slow caller, the
 * history's line or the walk that measures the project keep nobody waiting. What a
 * refused command takes back is taken back before. A process that dies lets them go.
 *
 * What it does not see: a change made from a page that somebody else has changed since
 * it was opened. That one is sent later, not at the same moment.
 */

declare(strict_types=1);

require_once __DIR__ . '/LockManagement.php'; // lockFilePath()
require_once __DIR__ . '/quota.php';          // qs_write_rate_counts(), qs_rate_lock_is_current()
require_once __DIR__ . '/projectRestore.php'; // qs_project_door(), qs_project_door_leave()
require_once __DIR__ . '/../classes/ApiResponse.php';

/** Seconds a command waits for its turn before it is refused: for another change, for a restore, or a restore for the copies being made. */
const QS_PROJECT_LOCK_WAIT = 10;

/**
 * Seconds a command waits for its caller's own snippets (qs_personal_snippets_hold(), SnippetManagement.php), which no
 * project's lock orders. It holds its project meanwhile, so it gives up long before whoever waits for that project does:
 * those edits are still made.
 */
const QS_PERSONAL_SNIPPETS_WAIT = 2;

/**
 * The commands of a project that are no read and don't hold its lock.
 *
 *   - they read the project, for long, and write a folder of their own: build,
 *     exportProject, backupProject, cloneProject, which hold the copies' lock in its
 *     place; a backup takes this one at its end, for the moment it removes an older
 *     backup, which another command may be removing
 *   - they remove a folder that no edit and no page reads: deleteBuild, clearExports
 *   - they write outside the project: cleanResolverCache, clearCommandHistory
 *   - they call another server, which may be this one and would then wait for itself:
 *     testApiEndpoint, and getRepeatEntry, which asks the source of a page's list
 *   - they write the user interface's files, under its own locks: the member commands
 *   - deleteProject waits for nobody: it sets the folder aside, and says that the
 *     project is in use when it can't
 *   - uploadMedia takes it itself: a file asked for by its link is waited for first,
 *     and the project may be measured whole before it is let in
 */
const QS_COMMANDS_WITHOUT_THE_PROJECT_LOCK = [
    'build', 'exportProject', 'backupProject', 'cloneProject',
    'deleteBuild', 'clearExports',
    'cleanResolverCache', 'clearCommandHistory',
    'testApiEndpoint', 'getRepeatEntry',
    'inviteMember', 'cancelInvitation', 'changeMemberRole', 'removeMember', 'approveJoinRequest', 'denyJoinRequest',
    'proposeMember', 'transferOwnership', 'setJoinPolicy',
    'deleteProject',
    'uploadMedia',
];

/** The commands that copy a project, or make a site of it: they read it for long, while its edits go on, and never while it is restored. */
const QS_COMMANDS_THAT_COPY_A_PROJECT = ['build', 'exportProject', 'backupProject', 'cloneProject'];

/**
 * A project's own folder for the backups that are being made, each under its name: no list, size, clone, export or build takes it (QS_PROJECT_WRITE_SIDECARS,
 * FileSystem.php), so one is a backup once it is whole, and never before. It is there while one is made, and not `.writing/`, which tells readers of a write of some milliseconds.
 *
 * ⚠ Its name is one that nobody gives a folder by hand: what is there under a backup's date is removed with the next one (qs_project_unfinished_backups_remove()), and somebody may keep a copy of a
 * backup, under its date, in a `.backup/` of their own.
 */
const QS_BACKUP_FOLDER = '.backup-in-progress';

/** How one that was stopped begins its name there, once it is known to be: whoever meets it removes it. */
const QS_BACKUP_STOPPED = 'stopped-';

/** Seconds a backup that is whole tries to take its place in the list, where Windows refuses it while another program reads one of its files: the edits go on meanwhile. */
const QS_BACKUP_NAME_WAIT = 10;

/**
 * Take the copies' lock of a project for a command that copies it or restores it, or answer why not and end the
 * request there: nothing was made. Any other command needs none. The dispatcher asks for it before the project's lock.
 */
function qs_project_copies_lock_or_answer(string $project, string $command): void
{
    $restores = $command === 'restoreBackup';
    if (!$restores && !in_array($command, QS_COMMANDS_THAT_COPY_A_PROJECT, true)) {
        return;
    }
    if ($restores || $command === 'backupProject') {
        qs_project_unfinished_backups_remove($project);
    }
    $got = qs_project_copies_lock($project, $restores);
    if ($got === 'busy') {
        qs_project_busy_answer($restores && !qs_project_copies_kept_out($project) ? 'copy' : 'restore');
    }
    // Where no lock can be made, no restore can be made either: a copy goes on without it, as a reader goes in without the door.
    if ($got === 'failed' && !$restores) {
        return;
    }
    qs_project_lock_answer($got, $project, $command, qs_project_copies_held()['waited'] ?? false);
}

/** Whether the dispatcher takes the project's lock for this command of a project. */
function qs_command_holds_project(string $command): bool
{
    return qs_write_rate_counts($command) && !in_array($command, QS_COMMANDS_WITHOUT_THE_PROJECT_LOCK, true);
}

/**
 * Take the lock of a project, or answer why not and end the request there: nothing was changed.
 *
 * Asked for again while it is held, it is held already.
 *
 * $lasted: the command has waited for something else since its caller's right to it was asked, a file fetched by its
 * link: the right is asked again, as after a wait for the project.
 */
function qs_project_lock_or_answer(string $project, string $command, bool $lasted = false): void
{
    $got = qs_project_lock($project);
    if ($got === 'busy') {
        qs_project_busy_answer(qs_project_being_restored($project) ? 'restore' : 'change');
    }
    qs_project_lock_answer($got, $project, $command, $lasted || (qs_project_lock_held()['waited'] ?? false));
}

/** What follows a lock asked for, but one that somebody else kept: nothing when it is held and the command may go on; else the answer, which ends the request. */
function qs_project_lock_answer(string $got, string $project, string $command, bool $waited): void
{
    if ($got === 'failed') {
        ApiResponse::create(500, 'server.lock_failed')
            ->withMessage('The server could not hold this project for the change, so it was not made: nothing was changed.')
            ->send();
    }
    // Gone: deleted while this one waited, and answered as a project that isn't there. Held after a wait: the right to it
    // was asked before, and is asked again, since somebody taken out of the project meanwhile changes nothing there.
    if ($got === 'gone' || ($waited && !qs_caller_may($command, $project, true))) {
        sendForbiddenResponse($command);
    }
}

/** What a project was still busy with when the wait ended, said: `change`, `restore` or `copy`. */
function qs_project_busy_answer(string $with): never
{
    header('Retry-After: ' . QS_PROJECT_LOCK_WAIT);
    ApiResponse::create(409, 'project.being_changed')
        ->withMessage(match ($with) {
            'restore' => 'This project was still being restored from a backup after ',
            'copy' => 'A backup, a clone, an export or a build of this project was still being made after ',
            default => 'Another change to this project was still being saved after ',
        } . QS_PROJECT_LOCK_WAIT . ' seconds, so this one was not made: nothing was changed. Try again in a moment.')
        ->withData(['retry_after' => QS_PROJECT_LOCK_WAIT, 'busy_with' => $with])
        ->send();
}

/**
 * Take the lock of a project, waited for QS_PROJECT_LOCK_WAIT seconds at most: 'held'; 'busy' when somebody else kept it; 'gone' when the project is no more there once it is held; 'failed' when it can't be made or locked, which PHP's error log says.
 *
 * It is an empty file in <secure>/tmp/, named by the project's id: in the project's
 * folder an open file would stop the folder from being renamed on Windows, and a copy
 * could carry it. Nobody reads it, since Windows closes a locked file to a reader. It
 * stays there for the next one, and goes with its project (qs_project_unlock(),
 * qs_project_lock_forget()): only whoever holds it removes it, and whoever waited for
 * it finds that it is no longer the file at its path, and opens the one there now.
 */
function qs_project_lock(string $project): string
{
    $held = &qs_project_lock_held();
    if ($held !== null) {
        return 'held';
    }
    // The door is let go before the wait, and gone through after it: this file's head says why.
    qs_project_door_leave();
    // A restore has one wait for its two locks, not two.
    $copies = qs_project_copies_held();
    $taken = qs_project_lock_take('project_' . $project, LOCK_EX, ($copies['alone'] ?? false) ? $copies['since'] : hrtime(true));
    if (is_string($taken)) {
        return $taken;
    }
    $held = ['project' => $project] + $taken;
    if (!qs_project_is_there($project)) {
        qs_project_unlock();
        return 'gone';
    }
    qs_project_door($project);
    return 'held';
}

/**
 * Take the copies' lock of a project, $alone for a restore, shared for a command that copies it: the answers are qs_project_lock()'s.
 *
 * ⚠ It comes before the project's lock and before the door: whoever holds one of those never asks for it.
 */
function qs_project_copies_lock(string $project, bool $alone): string
{
    $held = &qs_project_copies_held();
    if ($held !== null) {
        return 'held';
    }
    $since = hrtime(true);
    $taken = qs_project_lock_take('project_copies_' . $project, $alone ? LOCK_EX : LOCK_SH, $since);
    if (is_string($taken)) {
        return $taken;
    }
    $held = ['project' => $project, 'alone' => $alone, 'since' => $since] + $taken;
    if (!qs_project_is_there($project)) {
        qs_project_copies_unlock();
        return 'gone';
    }
    return 'held';
}

/**
 * Take one of a project's locks by its file's name, waited for QS_PROJECT_LOCK_WAIT seconds at most since $start: the lock, or 'busy' or 'failed'.
 *
 * It is asked for again and again rather than waited for in the system, which knows no end to such a wait.
 *
 * @param int $kind LOCK_EX, alone, or LOCK_SH, shared
 * @return array{lock: resource, path: string, waited: bool}|string
 */
function qs_project_lock_take(string $name, int $kind, int $start): array|string
{
    $path = lockFilePath($name);
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0700, true);
    }
    $own = hrtime(true);
    $lock = false;
    for ($waited = 0; ; $waited = (hrtime(true) - $own) / 1e9) {
        // A link at its name would make, or lock, a file elsewhere.
        $lock = $lock ?: (is_link($path) ? false : @fopen($path, 'c'));
        if ($lock !== false && flock($lock, $kind | LOCK_NB, $others)) {
            if (qs_rate_lock_is_current($lock, $path)) {
                break;
            }
            fclose($lock);
            $lock = false;
            continue;
        }
        // One being removed on Windows can't be opened for an instant.
        if ($lock === false ? $waited > 1 : !$others) {
            error_log('The lock ' . basename($path) . ' could not be ' . ($lock === false ? 'opened' : 'taken')
                . ', and nothing changes or restores a project without it: the account PHP runs as must be able to write in <secure>/tmp/, on a disk that keeps locks.');
            return 'failed';
        }
        if ((hrtime(true) - $start) / 1e9 > QS_PROJECT_LOCK_WAIT) {
            // The wait may have begun with another lock, and end before this one could be opened once.
            $lock === false || fclose($lock);
            return 'busy';
        }
        usleep(random_int(2000, 8000));
    }
    // On Windows the wait counts in the time PHP gives a request: the command has all of it still.
    if ($waited > 1 && function_exists('set_time_limit')) {
        @set_time_limit((int) ini_get('max_execution_time'));
    }
    return ['lock' => $lock, 'path' => $path, 'waited' => $waited > 0];
}

/**
 * Whether a restore of the project is what keeps others out of it: it alone holds the copies' lock alone, and it has begun to bring its files. One that waits for the project in its turn is not.
 *
 * Asked once, never waited for; of whoever holds that lock itself, no.
 */
function qs_project_being_restored(string $project): bool
{
    if (!qs_project_copies_kept_out($project)) {
        return false;
    }
    $folder = SECURE_FOLDER_PATH . '/projects/' . $project . '/' . QS_RESTORE_FOLDER;
    foreach (@scandir($folder) ?: [] as $name) {
        if ($name[0] !== '.' && is_dir($folder . '/' . $name)) {
            return true;
        }
    }
    return false;
}

/**
 * Remove what a backup that was stopped in the middle left: what has the shape of a name that a backup is given, and nothing else that stands there. One that is being made looks the same, and holds the copies' lock, which goes with
 * the process that held it: so it is done only while nobody holds that lock, which this one says by taking it alone for the moment, and is
 * else left for the next backup or restore. Never by an age: a large project is copied for as long as it takes.
 *
 * Under the lock it takes another name alone, and is removed after: nobody waits for that.
 */
function qs_project_unfinished_backups_remove(string $project): void
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = $root . '/' . QS_BACKUP_FOLDER;
    $list = $root . '/backups';
    // ⚠ The project's own folder alone: a link in its place leads to what is nobody's backup, and everything there would go.
    $own = is_dir($folder) && !qs_delete_tree_leads_elsewhere($root, QS_BACKUP_FOLDER, $folder);
    $named = static fn (string $place, string $begins, string $then): array => preg_grep('/^' . preg_quote($begins, '/') . $then . '$/D', @scandir($place) ?: []) ?: [];
    // A backup's name: its date, and thirteen signs more when another one had that date; and the sixteen signs of one that was stopped.
    $backup = '(?:pre-restore_)?\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d(?:_[0-9a-f]{13})?';
    $drawn = '[0-9a-f]{16}';
    // Those of the folder, and those that were on their way to a disk of their own, in the list's.
    $left = [...array_map(static fn (string $name): array => [$folder, $name, QS_BACKUP_STOPPED], $own ? $named($folder, '', $backup) : []),
        ...array_map(static fn (string $name): array => [$list, $name, '.' . QS_BACKUP_STOPPED], $named($list, QS_BACKUP_ARRIVING, $backup))];
    if ($left !== []) {
        $path = lockFilePath('project_copies_' . $project);
        $lock = is_link($path) ? false : @fopen($path, 'c');
        if ($lock !== false) {
            if (flock($lock, LOCK_EX | LOCK_NB) && qs_rate_lock_is_current($lock, $path)) {
                foreach ($left as [$place, $name, $stopped]) {
                    @rename($place . '/' . $name, $place . '/' . $stopped . bin2hex(random_bytes(8)));
                }
            }
            fclose($lock);
        }
    }
    foreach ($named($list, '.' . QS_BACKUP_STOPPED, $drawn) as $name) {
        qs_delete_entry($list, $name);
    }
    if ($own) {
        foreach ($named($folder, QS_BACKUP_STOPPED, $drawn) as $name) {
            qs_delete_entry($folder, $name);
        }
        @rmdir($folder);
    }
}

/**
 * Make the folder of a backup that begins, in the project's own for them: where it is, or null. $name is its name among the backups, another one when
 * that is taken, by a backup that is there or by one begun in the same second.
 */
function qs_project_backup_begin(string $project, string &$name): ?string
{
    $root = SECURE_FOLDER_PATH . '/projects/' . $project;
    $folder = $root . '/' . QS_BACKUP_FOLDER;
    $asked = $name;
    for ($try = 0; $try < 20; $try++) {
        // The folder goes with the last backup made in it, which may be at this instant: it is made again.
        $made = @mkdir($folder, 0700);
        clearstatcache(true);
        if (!$made && (!is_dir($root) || ((file_exists($folder) || is_link($folder)) && (!is_dir($folder) || qs_delete_tree_leads_elsewhere($root, QS_BACKUP_FOLDER, $folder))))) {
            return null;
        }
        if (!is_dir($root . '/backups/' . $name) && @mkdir($folder . '/' . $name, 0755)) {
            return $folder . '/' . $name;
        }
        if (is_dir($folder)) {
            $name = $asked . '_' . uniqid();
        }
    }
    return null;
}

/** Whether somebody else holds the copies' lock alone: a restore, at work or waiting for the project in its turn. Asked once, never waited for. */
function qs_project_copies_kept_out(string $project): bool
{
    $path = lockFilePath('project_copies_' . $project);
    $lock = qs_project_copies_held() === null && is_file($path) && !is_link($path) ? @fopen($path, 'c') : false;
    if ($lock === false) {
        return false;
    }
    $alone = !flock($lock, LOCK_SH | LOCK_NB, $others) && $others;
    fclose($lock);
    return $alone;
}

/** Whether a project is there: neither no folder, nor one a request at work made again while the project was deleted, which holds none of the two files every project has. */
function qs_project_is_there(string $project): bool
{
    clearstatcache();
    $folder = SECURE_FOLDER_PATH . '/projects/' . $project;
    return is_file($folder . '/config.php') || is_file($folder . '/routes.php');
}

/** Let the project's lock go, when this request holds it; its file goes too when the project has gone meanwhile. */
function qs_project_unlock(): void
{
    $held = &qs_project_lock_held();
    qs_project_lock_drop($held);
}

/** Let the copies' lock go, the same way: a command's answer does it, or whoever has copied all it needs and only sends it now. */
function qs_project_copies_unlock(): void
{
    $held = &qs_project_copies_held();
    qs_project_lock_drop($held);
}

/** Let go what this request holds of its project, the last taken first: as it answers, or before it sends a file. */
function qs_project_locks_end(): void
{
    qs_project_door_leave();
    qs_project_unlock();
    qs_project_copies_unlock();
}

/** Let one of the two go. Its file goes too when the project is gone for good: taken away while a deletion may put the project back, it would leave others at work on a lock that the next one does not see. */
function qs_project_lock_drop(?array &$held): void
{
    if ($held === null) {
        return;
    }
    if (qs_project_gone_for_good($held['project'])) {
        @unlink($held['path']);
    }
    flock($held['lock'], LOCK_UN);
    fclose($held['lock']);
    $held = null;
}

/** Remove the locks' files of a project that is deleted, each unless somebody holds it: that one does it as it ends. It never waits. */
function qs_project_lock_forget(string $project): void
{
    // The command that deletes its project came in by the door, and reads nothing there any more.
    if ((qs_project_door_held()['project'] ?? null) === $project) {
        qs_project_door_leave();
    }
    foreach (['project_copies_', 'project_', 'project_door_'] as $name) {
        $path = lockFilePath($name . $project);
        $lock = is_file($path) && !is_link($path) ? @fopen($path, 'c') : false;
        if ($lock === false) {
            continue;
        }
        if (flock($lock, LOCK_EX | LOCK_NB) && qs_rate_lock_is_current($lock, $path)) {
            @unlink($path);
        }
        fclose($lock);
    }
}

/**
 * The lock this request holds, or null.
 *
 * @return array{project: string, lock: resource, path: string, waited: bool}|null
 */
function &qs_project_lock_held(): ?array
{
    static $held = null;
    return $held;
}

/**
 * The copies' lock this request holds, or null. `since`: when it was asked for.
 *
 * @return array{project: string, alone: bool, since: int, lock: resource, path: string, waited: bool}|null
 */
function &qs_project_copies_held(): ?array
{
    static $held = null;
    return $held;
}
