<?php
/**
 * What the engine's own people functions read and change of an account, and
 * the rules of the roles they still apply.
 *
 * The engine still keeps, beside each account, what is about a person in a
 * project and in the panel: their copy of their projects, the project they
 * selected, their stars, their menu mode, their contacts. Its roster,
 * panel-state, contacts and lookup functions reach those through the three
 * functions here, and reach nothing else: the record they are handed holds
 * the account's display name and status, to read, and those fields, to read
 * and change. It never holds a username, a password's hash or a generation,
 * and a change made through here can neither make nor remove an account, nor
 * touch its name or its status.
 *
 * The accounts are the example's: when a deployer's own implementation is in
 * place, these functions read the example's file all the same, which then
 * holds nobody.
 *
 * The member commands and the roster's own checks compare roles: who may give
 * which, and who manages whom. Those rules are the example's (Roles), and are
 * reached through the functions at the end of this file, which read no
 * roles' file: the six roles and their order are fixed. What somebody may run
 * is never asked here: that is allowed()'s answer. The last function alone
 * reads the shipped roles file, for `help`, which says what it holds.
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

if (!function_exists('isValidRole')) {
    /**
     * Whether a name is one of the roles a person may hold in a project.
     */
    function isValidRole(string $roleName): bool
    {
        return \QuickSite\UserExamples\Roles::rank($roleName) > 0;
    }
}

if (!function_exists('roleRank')) {
    /**
     * A role's rank: 1 for the lowest, one more for each role above it; 0 for what is no role, null included.
     */
    function roleRank(?string $roleName): int
    {
        return \QuickSite\UserExamples\Roles::rank($roleName);
    }
}

if (!function_exists('canManageRole')) {
    /**
     * Whether a person of one role may give another, and manage who holds it: only a role strictly below their own, never their own nor one above.
     *
     * The rule of rank alone: a member command that applies it runs only for
     * someone allowed to run that command.
     */
    function canManageRole(string $actorRole, string $targetRole): bool
    {
        return \QuickSite\UserExamples\Roles::outranks($actorRole, $targetRole);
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

if (!function_exists('ownerRole')) {
    /**
     * The role a project's creator gets, and a person it is transferred to.
     */
    function ownerRole(): string
    {
        return \QuickSite\UserExamples\Roles::OWNER;
    }
}

if (!function_exists('joinRequestRole')) {
    /**
     * The role a request to join a project asks for: the lowest.
     */
    function joinRequestRole(): string
    {
        return \QuickSite\UserExamples\Roles::lowest();
    }
}

if (!function_exists('formerOwnerRole')) {
    /**
     * The role a former owner keeps after a transfer that names none: the highest below the owner's.
     */
    function formerOwnerRole(): string
    {
        return \QuickSite\UserExamples\Roles::belowOwner();
    }
}

if (!function_exists('roleChoices')) {
    /**
     * The roles a person of one role may choose among for others, each list with the highest first: what the Members page offers.
     *
     *   grant    those they may give a member, invite with, or approve a request with: below their own
     *   propose  those they may propose somebody for: at most their own, and never the owner's
     *   keep     those a former owner may keep after a transfer: every one but the owner's, whoever asks
     *
     * For what is no role, null included, nothing to grant and nothing to propose.
     *
     * @return array{grant: list<string>, propose: list<string>, keep: list<string>}
     */
    function roleChoices(?string $roleName): array
    {
        $below = array_values(array_filter(
            array_reverse(\QuickSite\UserExamples\Roles::NAMES),
            static fn (string $role): bool => !isOwnerRole($role)
        ));
        return [
            'grant' => array_values(array_filter($below, static fn (string $role): bool => canManageRole((string) $roleName, $role))),
            'propose' => array_values(array_filter($below, static fn (string $role): bool => roleRank($role) <= roleRank($roleName))),
            'keep' => $below,
        ];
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
