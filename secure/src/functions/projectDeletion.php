<?php
/**
 * How projects are deleted, wherever that is decided: the command deleteProject,
 * and an implementation of the user interface that deletes a person with the
 * projects they own (QuickSite\UserAccess, projectDeleted()).
 *
 * IT DECIDES NOTHING ABOUT WHO MAY. Whoever calls qs_projects_delete() has
 * decided it: the command, once the user interface has allowed it to the caller
 * and they have confirmed it; an implementation, by its own rules. No address
 * reaches this file by itself.
 *
 * It never answers a request and never ends one, so that code which answers for
 * itself may call it: what went wrong is in what it returns.
 *
 * PRE-INIT SAFE: it needs SECURE_FOLDER_PATH and nothing else of init.php, as an
 * operation at the account door does.
 */

declare(strict_types=1);

require_once __DIR__ . '/projectIdentity.php';   // qs_project_removing_path(), qs_project_name_in(), is_valid_project_name()
require_once __DIR__ . '/userInterface.php';

/**
 * Deletes projects for good, and tells the user interface that each is gone.
 *
 * In four steps, so that a project is never left half there:
 *
 *   1. each folder is set aside, by one rename: from there on no address and no
 *      command reaches it. When one can't be, a file of it being open in another
 *      program, those set aside before it come back under their names, and
 *      nothing was deleted: `busy`
 *   2. the user interface is told of each: membership('deleteProject'), where it
 *      keeps members and somebody deletes, then projectDeleted(); and the
 *      security trail has a line. When the user interface throws, that project
 *      and those after it come back whole: `failed`. Those told before are gone,
 *      and their files go
 *   3. `$then` is called, once the last of them is told: it is where an
 *      implementation does what must not wait for the files, as removing the
 *      person who owned them, and lets its locks go. It receives true when every
 *      project is gone, false when it stopped at one. What it throws goes
 *      through, once the files are gone
 *   4. their files go, with what is kept about them elsewhere: the size
 *      measured, what their pages kept of their sources, their command log. What
 *      the disk won't let go is named, and those projects are gone all the same
 *
 * One deletion of a project at a time: another one of it, sent at the same
 * moment, waits about a second for the first, then is `busy`. So is one of more
 * projects than a process may keep files open for, some hundreds, which PHP's
 * error log says: delete them in several calls.
 *
 * An id without a project's shape is a mistake of the caller's, a project's name
 * for one: `refused`, and nothing was done. One of a project's shape that no
 * folder has is in `unknown`, and the user interface is told of it all the same:
 * nothing is left of it here, whoever asks a second time included.
 *
 * A folder set aside by a deletion that was cut short is taken where it is, so
 * that asking again finishes it; it is left there when this one stops too. A
 * request at work in a project may make its folder again under its name: what it
 * wrote there goes, when the project comes back or when it goes. It never leaves
 * a config.php, which every project has: a folder that holds one counts as a
 * whole project, one that somebody put there by hand, and is never removed in
 * the place of another. Beside one set aside, it is `busy`, and nothing was
 * deleted.
 *
 * A folder that could not be put back is whole, and in `aside`: nobody reaches it
 * until it is renamed by hand, which PHP's error log says, or deleted.
 *
 * ⚠ It calls the implementation while the caller may be the implementation
 * itself. A lock held by the caller that membership() or projectDeleted() would
 * wait for is never let go: hold none, or have them know that it is held.
 *
 * @param list<string>                $projects  the projects' ids
 * @param string|null                 $deletedBy the user id of who deletes them, for what the projects' people are told; null when nobody recognized does
 * @param (callable(bool): void)|null $then      what the caller does between the last project told and the first file removed
 * @return array{
 *     outcome: 'deleted'|'busy'|'failed'|'refused',
 *     project: string|null,
 *     fault: \Throwable|null,
 *     deleted: array<string, array{files: int, directories: int, survived: list<string>, log_files: int}>,
 *     unknown: list<string>,
 *     aside: list<string>
 * } project: the one that stopped it; fault: what the user interface threw, which PHP's error log names; deleted: by id, how much went, and by its path from the project's folder what could not (50 names at most)
 */
function qs_projects_delete(array $projects, ?string $deletedBy = null, ?callable $then = null): array
{
    $answer = ['outcome' => 'deleted', 'project' => null, 'fault' => null, 'deleted' => [], 'unknown' => [], 'aside' => []];
    $projects = array_values(array_unique(array_map(strval(...), $projects)));
    foreach ($projects as $project) {
        if (!is_valid_project_name($project)) {
            error_log('QuickSite: projects were to be deleted, and one was named by what is no project\'s id: nothing was deleted.');
            return ['outcome' => 'refused', 'project' => $project] + $answer;
        }
    }
    // Cut short by PHP's time limit, it would leave a project out of its place, or files, that nobody is told of: a file in use
    // is waited for, and a folder of many takes a while.
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    ignore_user_abort(true);
    $locks = [];
    try {
        $stopped = qs_project_deletion_locks($projects, $locks);
        if ($stopped === null) {
            return qs_projects_delete_locked($projects, $deletedBy, $then, $answer);
        }
    } finally {
        foreach ($locks as $project => $lock) {
            qs_project_deletion_unlock($project, $lock);
        }
    }
    // Said once the locks are let go: with no file left to open, the log could not be written either.
    error_log("QuickSite: the project '{$stopped}' was to be deleted" . (count($projects) > 1 ? ', one of ' . count($projects) . ' at once' : '') . ', and nothing was: another deletion of it is under way, or no file can be made in the folder that holds the projects, or this server lets a process open no more files (ulimit -n), and fewer have to be deleted at once.');
    return ['outcome' => 'busy', 'project' => $stopped] + $answer;
}

/** The four steps of qs_projects_delete(), its ids checked and the deletion of each held by this process: what it returns. */
function qs_projects_delete_locked(array $projects, ?string $deletedBy, ?callable $then, array $answer): array
{
    // 1. Each set aside. $aside: the id => where its folder is; $mine: those this call renamed, which it can put back.
    $aside = [];
    $mine = [];
    foreach ($projects as $project) {
        $hidden = qs_project_removing_path($project);
        switch (qs_project_set_aside($project, $hidden)) {
            case 'aside':
                $aside[$project] = $mine[$project] = $hidden;
                break;
            case 'was_aside':
                $aside[$project] = $hidden;
                break;
            case 'unknown':
                error_log("QuickSite: the project '{$project}' was to be deleted, and no folder has this id.");
                $answer['unknown'][] = $project;
                break;
            default:
                return ['outcome' => 'busy', 'project' => $project, 'aside' => qs_projects_put_back($mine)] + $answer;
        }
    }

    // 2. The user interface is told of each.
    require_once __DIR__ . '/securityLog.php';
    // Those told gone, each with where its folder is, null for one that no folder had.
    $gone = [];
    foreach ([...array_keys($aside), ...$answer['unknown']] as $project) {
        try {
            $people = \QuickSite\Caller::current()?->people ?? qs_people();
            if ($deletedBy !== null) {
                // The name goes with the folder: whoever keeps members is handed it now, with who deletes. The answer decides nothing.
                $name = isset($aside[$project]) ? qs_project_name_in($aside[$project]) : null;
                $people->membership('deleteProject', ['project_name' => $name ?? $project], $deletedBy, $project);
            }
            $people->projectDeleted($project);
        } catch (\Throwable $fault) {
            error_log('QuickSite: ' . qs_user_fault_line($fault));
            $answer = ['outcome' => 'failed', 'project' => $project, 'fault' => $fault, 'aside' => qs_projects_put_back(array_diff_key($mine, $gone))] + $answer;
            break;
        }
        // Said before its files go, and whatever becomes of the rest: the project's own history goes with it.
        qs_security_log(QS_SEC_PROJECT_DELETED, ['project' => $project], $deletedBy);
        $gone[$project] = $aside[$project] ?? null;
    }

    // 3. What must not wait for the files; 4. the files, whatever came of it.
    try {
        if ($then !== null) {
            $then($answer['outcome'] === 'deleted');
        }
    } finally {
        foreach ($gone as $project => $hidden) {
            if ($hidden !== null) {
                $answer['deleted'][$project] = qs_project_remove_files($project, $hidden);
            } elseif (!file_exists(SECURE_FOLDER_PATH . '/projects/' . $project)) {
                // Where the disk doesn't tell capitals apart, a folder there is the project of another spelling, and what is kept is that one's.
                qs_project_remove_kept($project);
            }
        }
        // Looked at once all are gone, so that the last to write is met too.
        foreach (array_keys(array_filter($gone, is_string(...))) as $project) {
            if (!qs_project_remove_remade($project)) {
                error_log("QuickSite: the project '{$project}' is deleted, and projects/{$project} is there still: what a request under way wrote since, which could not all be removed, or, with a config.php in it, a project put there by hand, which was left. Look at it, and remove it by hand unless it is to stay.");
            }
        }
        // The file its commands wait on, unless one of them is at work still: that one takes it as it ends.
        require_once __DIR__ . '/projectLock.php';
        array_map(qs_project_lock_forget(...), array_map(strval(...), array_keys($gone)));
    }
    return $answer;
}

/** How many files a deletion needs to open beside its locks, one after the other or a few at once: what qs_project_deletion_locks() makes sure of. */
const QS_PROJECT_DELETION_FILES = 32;

/**
 * Takes the lock of each project's deletion into $locks, by its id: null once all are held, or the project it stopped at, the locks it took being the caller's to let go.
 *
 * A lock is a file kept open, and a process may keep so many: one project too
 * many is met here, before anything has moved, and not halfway. In the order of
 * their ids, so that of two calls that share projects one goes through.
 *
 * @param list<string> $projects
 * @param array<string, resource> $locks
 */
function qs_project_deletion_locks(array $projects, array &$locks): ?string
{
    require_once __DIR__ . '/dataFolders.php';
    if ($projects === [] || (!file_exists(SECURE_FOLDER_PATH . '/projects') && qs_data_folder_is_open('projects', false))) {
        // No folder holds a project here: there is none to set aside, and nowhere to keep a lock.
        return null;
    }
    sort($projects, SORT_STRING);
    foreach ($projects as $project) {
        $lock = qs_project_deletion_lock($project);
        if ($lock === null) {
            return $project;
        }
        $locks[$project] = $lock;
    }
    $room = [];
    while (count($room) < QS_PROJECT_DELETION_FILES && ($file = @fopen(__FILE__, 'r')) !== false) {
        $room[] = $file;
    }
    array_map(fclose(...), $room);
    return count($room) < QS_PROJECT_DELETION_FILES ? $project : null;
}

/**
 * Takes the lock of a project's deletion, which one process holds from before the folder is set aside until its files are gone, or it is back under its name; null when another holds it, waited for about a second, or when it can't be made.
 *
 * A folder found aside once it is held was left by a deletion cut short, a
 * process that ends letting its locks go; without it, two deletions of one
 * project at once undo each other, the one putting back the folder that the
 * other has taken for its own. The lock is a file beside the folder set aside,
 * and goes with the deletion.
 *
 * @return resource|null
 */
function qs_project_deletion_lock(string $project): mixed
{
    require_once __DIR__ . '/quota.php';   // qs_rate_lock_is_current(): whether a lock is still the file at its path
    $path = qs_project_removing_path($project) . '.lock';
    for ($try = 0; $try < 6; $try++) {
        $try === 0 || usleep(200000);
        $lock = @fopen($path, 'c');
        if ($lock !== false) {
            if (flock($lock, LOCK_EX | LOCK_NB) && qs_rate_lock_is_current($lock, $path)) {
                return $lock;
            }
            fclose($lock);
        }
    }
    return null;
}

/**
 * Lets the lock of a project's deletion go, its file first: whoever waits for it finds that it is no longer the one at its path, and opens another.
 *
 * @param resource $lock
 */
function qs_project_deletion_unlock(string $project, mixed $lock): void
{
    @unlink(qs_project_removing_path($project) . '.lock');
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * Sets a project's folder aside, under the name nothing reaches: 'aside'; 'was_aside' for one that is there already; 'unknown' for an id no folder has; 'busy' when it can't be, or when whether it is there can't be told.
 *
 * With one aside already, what stands under its name is what a request under
 * way wrote since, and the project is the one aside; unless it is a whole
 * project too, and which one is meant is for whoever runs the server to say:
 * 'busy'. A file open in another program for an instant (a virus scan, a page
 * being sent) is waited for, about a second in all.
 */
function qs_project_set_aside(string $project, string $hidden): string
{
    require_once __DIR__ . '/dataFolders.php';
    if (!qs_data_folder_is_open('projects', false)) {
        // What can't be looked at is never taken for what isn't there.
        error_log("QuickSite: the project '{$project}' was to be deleted, and the folder that holds the projects can't be searched: nothing of it was deleted.");
        return 'busy';
    }
    $folder = SECURE_FOLDER_PATH . '/projects/' . $project;
    // Where the disk doesn't tell capitals apart, a folder of another spelling is another project's.
    $there = static function (string $path): bool {
        $name = is_dir($path) ? basename((string) realpath($path)) : null;
        return $name !== null && ($name === basename($path) || strcasecmp($name, basename($path)) !== 0);
    };
    clearstatcache(true);
    if ($there($hidden)) {
        if ($there($folder) && qs_project_is_whole($folder)) {
            error_log("QuickSite: the project '{$project}' was to be deleted, and is there twice: projects/{$project} and " . QS_PROJECT_REMOVING_PREFIX . "{$project} beside it, which a deletion cut short left. Nothing was deleted: look at the two, and remove by hand the one that is not to stay.");
            return 'busy';
        }
        return 'was_aside';
    }
    if (!$there($folder)) {
        return 'unknown';
    }
    for ($try = 0; $try < 6; $try++) {
        $try === 0 || usleep(200000);
        if (@rename($folder, $hidden)) {
            return 'aside';
        }
    }
    error_log("QuickSite: the project '{$project}' could not be hidden at {$hidden}, so nothing of it was deleted: " . (error_get_last()['message'] ?? 'no reason given'));
    return 'busy';
}

/**
 * Puts projects set aside back under their names, whole, and returns those that could not be, which PHP's error log says.
 *
 * What a request under way made under one of these names meanwhile is no
 * project, and goes first: a folder can't be renamed over another that holds a
 * file. A whole project there stays, and the one aside too.
 *
 * @param array<string, string> $aside each project's id => where its folder is
 * @return list<string>
 */
function qs_projects_put_back(array $aside): array
{
    require_once __DIR__ . '/spaceUsage.php';
    $left = [];
    foreach ($aside as $project => $hidden) {
        // A measure taken while the folder was away holds nothing of it.
        qs_space_changed($project);
        $back = false;
        for ($try = 0; !$back && $try < 6; $try++) {
            $try === 0 || usleep(200000);
            clearstatcache();
            if (!is_dir($hidden)) {
                // Taken away by hand since: there is nothing to put back.
                continue 2;
            }
            qs_project_remove_remade($project);
            $back = @rename($hidden, SECURE_FOLDER_PATH . '/projects/' . $project);
        }
        if (!$back) {
            $left[] = $project;
            error_log("QuickSite: the project '{$project}' is whole, and could not be put back from {$hidden}: rename it by hand.");
        }
    }
    return $left;
}

/** Whether a folder is a whole project's, and not what a request under way wrote under the name of one set aside: every project has a config.php, and only a project made or brought in whole is given one. */
function qs_project_is_whole(string $folder): bool
{
    return file_exists($folder . '/config.php') || is_link($folder . '/config.php');
}

/** Removes what stands under the name of a project whose folder is aside or gone: a request that was at work in it wrote it since. A whole project is left. Whether nothing is there any more. */
function qs_project_remove_remade(string $project): bool
{
    require_once __DIR__ . '/FileSystem.php';   // qs_delete_tree()
    $folder = SECURE_FOLDER_PATH . '/projects/' . $project;
    clearstatcache();
    if (!is_dir($folder)) {
        return true;
    }
    return !qs_project_is_whole($folder) && (qs_delete_tree($folder)['ok'] || !file_exists($folder));
}

/**
 * Removes the files of a project that is gone for everybody, and what is kept about it elsewhere.
 *
 * @return array{files: int, directories: int, survived: list<string>, log_files: int}
 */
function qs_project_remove_files(string $project, string $hidden): array
{
    require_once __DIR__ . '/FileSystem.php';           // qs_delete_tree()

    // What can't be removed now is bytes left on the disk, for whoever runs the server: what is there still, a file held
    // open for an instant being gone since.
    $removal = qs_delete_tree($hidden);
    clearstatcache();
    $survived = array_values(array_filter($removal['survived'], static fn (string $path): bool => file_exists($hidden . '/' . $path) || is_link($hidden . '/' . $path)));
    if ($survived !== []) {
        error_log("QuickSite: the project '{$project}' is deleted, and " . count($survived) . " path(s) of it could not be removed from {$hidden}");
    }

    return [
        'files' => $removal['files'],
        'directories' => $removal['dirs'],
        'survived' => $survived,
        'log_files' => qs_project_remove_kept($project),
    ];
}

/** Removes what is kept about a project outside its folder, once it is gone for everybody. How many files its command log had. */
function qs_project_remove_kept(string $project): int
{
    require_once __DIR__ . '/FileSystem.php';           // qs_delete_tree()
    require_once __DIR__ . '/spaceUsage.php';           // qs_space_forget()
    require_once __DIR__ . '/resolverCache.php';        // qs_resolver_cache_root()
    require_once __DIR__ . '/LoggingManagement.php';    // qs_log_dir()

    // The kept measure: a project made or imported later under the same id measures itself.
    qs_space_forget($project);
    // What its pages kept of their sources, in a folder of the project's own.
    qs_delete_tree(qs_resolver_cache_root() . '/' . $project);
    // Its command log, which stands outside the project's folder so that no archive carries it: a project made later
    // under the same id would inherit this one's history.
    $log = qs_log_dir($project);
    return $log === null ? 0 : qs_delete_tree($log)['files'];
}
