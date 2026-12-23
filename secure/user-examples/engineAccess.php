<?php
/**
 * What the engine itself still reads of the example's data.
 *
 * A project's bytes are charged to its owner. The storage total and the quota
 * reach the example's data through the functions here, to read alone, and reach
 * nothing else of it: nothing of an account is among them.
 *
 *   the memberships  loadProjectMembers() to qs_quota_storage_owner(): a
 *                    project's roster and the projects a person owns, to read
 *                    alone.
 *   the roles        isOwnerRole(): which role is the owner's. What somebody
 *                    may run is never asked here: that is allowed()'s answer.
 *
 * The member commands go nowhere near them: what they do is answered by the
 * user interface itself (UserMemberships), as what is about a person alone is
 * at the account door (UserAccounts).
 *
 * The data is the example's: when a deployer's own implementation is in place,
 * these functions read the example's files all the same, which then hold
 * nobody, unless files of the example's were left there.
 *
 * The last function alone reads the shipped roles file, for `help`, which says
 * what it holds.
 */

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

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
