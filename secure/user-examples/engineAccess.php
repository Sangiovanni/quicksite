<?php
/**
 * What the engine's own people functions still read and change of the example's
 * data, and the rules of the roles they still apply.
 *
 * The panel's membership routes decide and write by themselves what a person
 * does about their own memberships; listProjects and the panel say somebody's
 * role; the panel keeps a person's contacts; a project's bytes are charged to
 * its owner. They reach the example's data through the functions here, and
 * reach nothing else of it:
 *
 *   the accounts     loadUsersConfig(), qs_user_record(), qs_users_mutate(): a
 *                    record holds the account's display name and status, to
 *                    read, and the contacts kept beside it, to read and change.
 *                    It never holds a username, a password's hash or a
 *                    generation, and a change made through here can neither
 *                    make nor remove an account, nor touch its name or status.
 *   the memberships  loadProjectMembers() to qs_quota_storage_owner(): a
 *                    project's roster, read and changed through its one writer;
 *                    what waits for a person and their notices.
 *   the roles        isValidRole() to joinRequestRole(): which names are roles,
 *                    and who may give which. They read no roles' file: the six
 *                    roles and their order are fixed. What somebody may run is
 *                    never asked here: that is allowed()'s answer.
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
     * A project's roster: `owner`, `members` with each one's role, `invitations`, `join_policy`; no member for a project that has none, and for one whose roster is wrong, which PHP's error log names: it is shown as nobody's, and never written over (qs_members_mutate()).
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

if (!function_exists('getUserRoleForProject')) {
    /**
     * The role a person holds in a project, from its roster, or null when they don't belong to it, or when the roster is wrong.
     */
    function getUserRoleForProject(string $userId, string $project): ?string
    {
        return loadProjectMembers($project)['members'][$userId]['role'] ?? null;
    }
}

if (!function_exists('qs_members_mutate')) {
    /**
     * Changes a project's roster, under its lock: the function given receives it by reference, as it is then.
     *
     * Returning false writes nothing. Otherwise the roster is written if it is
     * sound, and every person the change concerns is brought in line with it:
     * the function says nobody's name for that.
     *
     * @param callable $fn function(array &$roster): mixed
     * @param string|null $failure why nothing was written, when it was not the function's own choice: invalid_project, missing, corrupt, invariant, encode, lock or write
     * @return mixed what the function returned, or false when nothing was written
     */
    function qs_members_mutate(string $project, callable $fn, ?string &$failure = null)
    {
        $failure = null;
        if (!is_valid_project_name($project)) {
            $failure = 'invalid_project';
            return false;
        }
        try {
            return qs_example_memberships()->change($project, static function (array $roster) use ($fn): array {
                $result = $fn($roster);
                return [$result === false ? null : $roster, [], $result];
            });
        } catch (\QuickSite\UserExamples\MembershipsFault $fault) {
            $failure = match ($fault->kind) {
                \QuickSite\UserExamples\MembershipsFault::MISSING => 'missing',
                \QuickSite\UserExamples\MembershipsFault::WRONG => 'corrupt',
                \QuickSite\UserExamples\MembershipsFault::REFUSED => 'invariant',
                \QuickSite\UserExamples\MembershipsFault::ENCODING => 'encode',
                \QuickSite\UserExamples\MembershipsFault::LOCK => 'lock',
                default => 'write',
            };
        } catch (\RuntimeException) {
            // Said in PHP's error log by the example, naming the file.
            $failure = 'write';
        }
        return false;
    }
}

if (!function_exists('qs_members_failure_http')) {
    /**
     * The answer to a change of a roster that was not made (qs_members_mutate()'s $failure): its status, its code and its message.
     *
     * A route about the caller's own memberships answers a missing roster as it
     * answers "nothing here for you", before it asks this, and a wrong one too:
     * a project that doesn't exist is not told from one that holds nothing of
     * theirs.
     *
     * @return array{0: int, 1: string, 2: string}
     */
    function qs_members_failure_http(?string $failure): array
    {
        return match ($failure) {
            'invalid_project' => [400, 'project.invalid', 'Invalid project identifier'],
            'missing', 'corrupt', 'invariant' => [500, 'members.integrity', 'The project membership file is missing or unsound; refusing to operate on it'],
            // What was sent holds something JSON can't: the roster is as it was.
            'encode' => [400, 'validation.unencodable', 'A submitted value could not be stored; check the text encoding'],
            default => [500, 'server.file_write_failed', 'Failed to persist the membership change'],
        };
    }
}

if (!function_exists('qs_note_encoding_invalid')) {
    /**
     * Whether a note is a text that could not be stored, being no UTF-8: asked by whatever takes one, so that the refusal names the field.
     *
     * A value that is no text is not one: it counts as no note, which
     * qs_clean_note() answers. The two are told apart so that nobody is told
     * "required field" for a field they sent.
     */
    function qs_note_encoding_invalid($note): bool
    {
        return is_string($note) && $note !== '' && !mb_check_encoding($note, 'UTF-8');
    }
}

if (!function_exists('qs_clean_note')) {
    /**
     * A membership note as it is kept: trimmed, at most 500 characters, without control characters; null for an empty one, for what is no text, and for a text that is no UTF-8.
     */
    function qs_clean_note($note): ?string
    {
        if (!is_string($note)) {
            return null;
        }
        if ($note !== '' && !mb_check_encoding($note, 'UTF-8')) {
            return null;
        }
        $note = preg_replace('/[\x00-\x1F\x7F]/', '', mb_substr(trim($note), 0, 500));
        return ($note === '' || $note === null) ? null : $note;
    }
}

if (!function_exists('qs_membership_standing')) {
    /**
     * What waits for a person, by project: `projects`, where they stand in each, `member`, `invited` or `asked` (their own request to join), with the day; `notices`, those that wait in each, by kind, in the order they are shown.
     *
     * A notice edited by hand into something that can't be shown is left out.
     *
     * @return array{projects: array<string, array<string, string|null>>, notices: array<string, array<string, array<string, mixed>>>}
     */
    function qs_membership_standing(string $userId): array
    {
        $person = qs_example_asked(static fn (\QuickSite\UserExamples\Memberships $memberships): array => $memberships->person($userId));
        $sound = [
            \QuickSite\UserExamples\Memberships::APPROVED => static fn (array $notice): bool => true,
            \QuickSite\UserExamples\Memberships::ROLE_CHANGED => static fn (array $notice): bool => is_string($notice['from'] ?? null) && is_string($notice['to'] ?? null)
                && isValidRole($notice['from']) && isValidRole($notice['to']) && is_string($notice['by'] ?? null) && is_string($notice['at'] ?? null),
        ];
        $notices = [];
        foreach ($person['notices'] as $project => $held) {
            foreach ([...\QuickSite\UserExamples\Memberships::OUTSIDE, ...array_keys($sound)] as $kind) {
                $notice = is_array($held) ? $held[$kind] ?? null : null;
                if (is_array($notice) && (!isset($sound[$kind]) || $sound[$kind]($notice))) {
                    $notices[(string) $project][$kind] = $notice;
                }
            }
        }
        return ['projects' => $person['projects'], 'notices' => $notices];
    }
}

if (!function_exists('qs_membership_dismiss')) {
    /**
     * Takes a person's notices about a project away, the one named or, with none named, all of them, and returns their kinds; none when there is none to take away. Where they stand in the project never moves.
     *
     * @return list<string>
     * @throws \RuntimeException when it could not be written
     */
    function qs_membership_dismiss(string $userId, string $project, ?string $kind): array
    {
        return qs_example_memberships()->mine($userId, static function (array $person) use ($project, $kind): array {
            $held = is_array($person['notices'][$project] ?? null) ? $person['notices'][$project] : [];
            $gone = array_values(array_intersect(
                [...\QuickSite\UserExamples\Memberships::OUTSIDE, \QuickSite\UserExamples\Memberships::APPROVED, \QuickSite\UserExamples\Memberships::ROLE_CHANGED],
                $kind === null ? array_keys($held) : array_intersect([$kind], array_keys($held))
            ));
            if ($gone === []) {
                return [null, []];
            }
            $person['notices'][$project] = array_diff_key($held, array_flip($gone));
            if ($person['notices'][$project] === []) {
                unset($person['notices'][$project]);
            }
            return [$person, $gone];
        });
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

if (!function_exists('isValidRole')) {
    /**
     * Whether a name is one of the roles a person may hold in a project.
     */
    function isValidRole(string $roleName): bool
    {
        return \QuickSite\UserExamples\Roles::rank($roleName) > 0;
    }
}

if (!function_exists('canManageRole')) {
    /**
     * Whether a person of one role may give another, and manage who holds it: only a role strictly below their own, never their own nor one above.
     *
     * The rule of rank alone: it says nothing of what somebody may run.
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

if (!function_exists('joinRequestRole')) {
    /**
     * The role a request to join a project asks for: the lowest.
     */
    function joinRequestRole(): string
    {
        return \QuickSite\UserExamples\Roles::lowest();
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
