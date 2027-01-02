<?php
/**
 * The one lock of a project: two commands that change it at the same moment are made
 * one after the other, so that what each answered as saved is there.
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
 * ITS ORDER WITH THE OTHERS: it comes first. A command takes the small locks of the
 * write rate, of the sizes, of the logs and of the user interface while it holds this
 * one. ⚠ Whoever holds one of the user interface's never asks for this one and waits:
 * an account's deletion holds the accounts' and the rosters' while it deletes projects.
 *
 * IT ENDS with the answer: let go just before that is sent, so that a slow caller, the
 * history's line or the walk that measures the project keep nobody waiting. What a
 * refused command takes back is taken back before. A process that dies lets it go.
 *
 * What it does not see: a change made from a page that somebody else has changed since
 * it was opened. That one is sent later, not at the same moment.
 */

declare(strict_types=1);

require_once __DIR__ . '/LockManagement.php'; // lockFilePath()
require_once __DIR__ . '/quota.php';          // qs_write_rate_counts(), qs_rate_lock_is_current()
require_once __DIR__ . '/../classes/ApiResponse.php';

/** Seconds a command waits for its turn before it is refused. */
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
 *     exportProject, backupProject, cloneProject; a backup takes the lock at its end,
 *     for the moment it removes an older one, which a restore may be reading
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
    switch (qs_project_lock($project)) {
        case 'held':
            // Asked before the wait, and again after it: somebody taken out of the project meanwhile changes nothing there.
            if (($lasted || qs_project_lock_held()['waited']) && !qs_caller_may($command, $project, true)) {
                sendForbiddenResponse($command);
            }
            return;
        case 'gone':
            // Deleted while this one waited: what is answered for a project that isn't there.
            sendForbiddenResponse($command);
            // no break: that one has answered
        case 'busy':
            header('Retry-After: ' . QS_PROJECT_LOCK_WAIT);
            ApiResponse::create(409, 'project.being_changed')
                ->withMessage('Another change to this project was still being saved after ' . QS_PROJECT_LOCK_WAIT
                    . ' seconds, so this one was not made: nothing was changed. Try again in a moment.')
                ->withData(['retry_after' => QS_PROJECT_LOCK_WAIT])
                ->send();
            // no break: that one has answered
        default:
            ApiResponse::create(500, 'server.lock_failed')
                ->withMessage('The server could not hold this project for the change, so it was not made: nothing was changed.')
                ->send();
    }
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
 *
 * It is asked for again and again rather than waited for in the system, which knows no
 * end to such a wait.
 */
function qs_project_lock(string $project): string
{
    $held = &qs_project_lock_held();
    if ($held !== null) {
        return 'held';
    }
    $path = lockFilePath('project_' . $project);
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0700, true);
    }
    $start = hrtime(true);
    $lock = false;
    for ($waited = 0; ; $waited = (hrtime(true) - $start) / 1e9) {
        // A link at its name would make, or lock, a file elsewhere.
        $lock = $lock ?: (is_link($path) ? false : @fopen($path, 'c'));
        if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB, $others)) {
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
                . ', so a change to a project was refused: the account PHP runs as must be able to write in <secure>/tmp/, on a disk that keeps locks.');
            return 'failed';
        }
        if ($waited > QS_PROJECT_LOCK_WAIT) {
            fclose($lock);
            return 'busy';
        }
        usleep(random_int(2000, 8000));
    }
    $held = ['project' => $project, 'lock' => $lock, 'path' => $path, 'waited' => $waited > 0];
    if (!qs_project_is_there($project)) {
        qs_project_unlock();
        return 'gone';
    }
    // On Windows the wait counts in the time PHP gives a request: the command has all of it still.
    if ($waited > 1 && function_exists('set_time_limit')) {
        @set_time_limit((int) ini_get('max_execution_time'));
    }
    return 'held';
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
    if ($held === null) {
        return;
    }
    if (!qs_project_is_there($held['project'])) {
        @unlink($held['path']);
    }
    flock($held['lock'], LOCK_UN);
    fclose($held['lock']);
    $held = null;
}

/** Remove the lock's file of a project that is deleted, unless somebody holds it: that one does it as it ends. It never waits. */
function qs_project_lock_forget(string $project): void
{
    $path = lockFilePath('project_' . $project);
    $lock = is_file($path) && !is_link($path) ? @fopen($path, 'c') : false;
    if ($lock === false) {
        return;
    }
    if (flock($lock, LOCK_EX | LOCK_NB) && qs_rate_lock_is_current($lock, $path)) {
        @unlink($path);
    }
    fclose($lock);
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
