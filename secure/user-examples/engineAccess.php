<?php
/**
 * What the engine's own people functions read and change of an account.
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
