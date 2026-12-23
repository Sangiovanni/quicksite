<?php
/**
 * What the engine's own people functions still read and change of the example's
 * data.
 *
 * The panel keeps a person's contacts; a project's bytes are charged to its
 * owner. They reach the example's data through the functions here, and reach
 * nothing else of it:
 *
 *   the accounts     loadUsersConfig(), qs_user_record(), qs_users_mutate(): a
 *                    record holds the account's display name and status, to
 *                    read, and the contacts kept beside it, to read and change.
 *                    It never holds a username, a password's hash or a
 *                    generation, and a change made through here can neither
 *                    make nor remove an account, nor touch its name or status.
 *   the memberships  loadProjectMembers() to qs_quota_storage_owner(): a
 *                    project's roster and the projects a person owns, to read
 *                    alone.
 *   the roles        isOwnerRole(): which role is the owner's. What somebody
 *                    may run is never asked here: that is allowed()'s answer.
 *
 * The member commands go nowhere near them: what they do is answered by the
 * user interface itself (UserMemberships).
 *
 * The data is the example's: when a deployer's own implementation is in place,
 * these functions read the example's files all the same, which then hold
 * nobody.
 *
 * The last function alone reads the shipped roles file, for `help`, which says
 * what it holds.
 */

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

if (!function_exists('qs_example_account_view')) {
    /**
     * An account as the engine's people functions see it: its display name, its status, and the fields kept beside it.
     *
     * @param array<string, mixed> $account an account of the example's file
     * @return array<string, mixed>
     */
    function qs_example_account_view(array $account): array
    {
        return ['name' => $account['display_name'], 'status' => $account['status']] + $account['extra'];
    }
}

if (!function_exists('qs_example_accounts')) {
    /**
     * The example's accounts, in the installation's own data folder.
     */
    function qs_example_accounts(): \QuickSite\UserExamples\Accounts
    {
        \QuickSite\UserExamples\Files::within(dirname(__DIR__));
        return \QuickSite\UserExamples\Accounts::at(dirname(__DIR__) . '/data/user-examples');
    }
}

if (!function_exists('loadUsersConfig')) {
    /**
     * Every account, by its user id, each as qs_example_account_view() shows it: read from the accounts' file at
     * each call, never kept from an earlier one.
     *
     * @return array{users: array<string, array<string, mixed>>}
     */
    function loadUsersConfig(): array
    {
        $users = [];
        foreach (qs_example_accounts()->fresh() as $account) {
            $users[$account['user_id']] = qs_example_account_view($account);
        }
        return ['users' => $users];
    }
}

if (!function_exists('qs_user_record')) {
    /**
     * One account by its user id, as qs_example_account_view() shows it, or null when no account has it.
     *
     * Read from the accounts' file at each call, never kept: a request that lasts sees what another request wrote
     * meanwhile, and a function that calls this while it holds the accounts' lock reads what the lock holds.
     */
    function qs_user_record(string $userId): ?array
    {
        if ($userId === '') {
            return null;
        }
        foreach (qs_example_accounts()->fresh() as $account) {
            if ($account['user_id'] === $userId) {
                return qs_example_account_view($account);
            }
        }
        return null;
    }
}

if (!function_exists('qs_users_mutate')) {
    /**
     * Changes what is kept beside the accounts, under the accounts' lock.
     *
     * The function given receives `['users' => [user id => record]]` by
     * reference, each record as qs_example_account_view() shows it, read
     * under the lock. Returning false writes nothing. Otherwise what each
     * record holds beside the account's own fields is written back; a name
     * or a status it changed is not, and a function that added or removed
     * a record is refused: nothing is written, and PHP's error log says so.
     *
     * @param callable $fn function(array &$cfg): mixed
     * @return mixed what the function returned, or false when it declined, was refused, or the file could not be written
     */
    function qs_users_mutate(callable $fn)
    {
        try {
            return qs_example_accounts()->change(static function (array $accounts) use ($fn): array {
                $cfg = ['users' => []];
                foreach ($accounts as $account) {
                    $cfg['users'][$account['user_id']] = qs_example_account_view($account);
                }
                $result = $fn($cfg);
                if ($result === false) {
                    return [null, false];
                }
                $users = is_array($cfg['users'] ?? null) ? $cfg['users'] : [];
                if (count($users) !== count($accounts)) {
                    error_log('QuickSite: a change of what is kept beside the accounts added or removed one: nothing was written.');
                    return [null, false];
                }
                foreach ($accounts as $index => $account) {
                    $record = $users[$account['user_id']] ?? null;
                    if (!is_array($record)) {
                        error_log('QuickSite: a change of what is kept beside the accounts added or removed one: nothing was written.');
                        return [null, false];
                    }
                    unset($record['name'], $record['status'], $record['username'], $record['password_hash'], $record['session_generation']);
                    $accounts[$index]['extra'] = $record;
                }
                return [$accounts, $result];
            });
        } catch (\RuntimeException) {
            // Said in PHP's error log by the example, naming the file.
            return false;
        }
    }
}

if (!function_exists('qs_example_memberships')) {
    /**
     * Who belongs to each project, as the example keeps it in the installation's own data folder: the object its implementation uses.
     */
    function qs_example_memberships(): \QuickSite\UserExamples\Memberships
    {
        \QuickSite\UserExamples\Files::within(dirname(__DIR__));
        return \QuickSite\UserExamples\Memberships::at(dirname(__DIR__) . '/data/user-examples');
    }
}

if (!function_exists('qs_example_asked')) {
    /**
     * Runs a question about a person's own side; one that can't be answered, their file being wrong, ends the request with the crash answer, as any question of the user interface does: it is never taken for an empty answer.
     *
     * @template T
     * @param callable(\QuickSite\UserExamples\Memberships): T $question
     * @return T
     */
    function qs_example_asked(callable $question): mixed
    {
        try {
            return $question(qs_example_memberships());
        } catch (\RuntimeException $fault) {
            qs_user_crash($fault, qs_user_crash_shape());
        }
    }
}

if (!function_exists('loadProjectMembers')) {
    /**
     * A project's roster: `owner`, `members` with each one's role, `invitations`, `join_policy`; no member for a project that has none, and for one whose roster is wrong, which PHP's error log names: it is shown as nobody's.
     *
     * @return array<string, mixed>
     */
    function loadProjectMembers(string $project): array
    {
        try {
            return qs_example_memberships()->roster($project) ?? ['members' => []];
        } catch (\QuickSite\UserExamples\MembershipsFault) {
            return ['members' => []];
        }
    }
}

if (!function_exists('qs_owned_projects')) {
    /**
     * The projects a person owns, sorted: whom a project's bytes are charged to is its owner.
     *
     * @return list<string> the ids of projects that exist
     */
    function qs_owned_projects(string $userId): array
    {
        if ($userId === '') {
            return [];
        }
        $owned = [];
        foreach (qs_example_asked(static fn (\QuickSite\UserExamples\Memberships $memberships): array => $memberships->person($userId))['projects'] as $project => $standing) {
            if ($standing['status'] === 'member' && isOwnerRole($standing['role'] ?? null) && is_dir(SECURE_FOLDER_PATH . '/projects/' . $project)) {
                $owned[] = (string) $project;
            }
        }
        sort($owned);
        return $owned;
    }
}

if (!function_exists('qs_quota_storage_owner')) {
    /**
     * The account a write into an existing project is charged to: the project's owner, because that is whose disk grows, not the caller, or any member who may write could push an owner past their quota while spending none of their own. The caller for a project nobody owns, so that a limit always holds somebody.
     */
    function qs_quota_storage_owner(string $project, string $callerId): string
    {
        $owner = (string) (loadProjectMembers($project)['owner'] ?? '');
        return $owner !== '' ? $owner : $callerId;
    }
}

if (!function_exists('isOwnerRole')) {
    /**
     * Whether a role, as a roster or a request names it, is the one a project's owner holds.
     */
    function isOwnerRole(mixed $role): bool
    {
        return $role === \QuickSite\UserExamples\Roles::OWNER;
    }
}

if (!function_exists('qs_example_shipped_roles')) {
    /**
     * What the example's roles grant as shipped, the same on every installation: signed_in, then each role, the lowest first, with its categories, or '*' for every one. A deployer's own file is never read here.
     *
     * @return array<string, list<string>|string>
     */
    function qs_example_shipped_roles(): array
    {
        \QuickSite\UserExamples\Files::within(dirname(__DIR__));
        return \QuickSite\UserExamples\Roles::read(__DIR__ . '/' . \QuickSite\UserExamples\Roles::SHIPPED, null)->lists();
    }
}
