<?php
/**
 * The example's second part: which commands a person may run, their
 * projects, the one they selected, the ones they starred, and what they chose
 * of the panel.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\UserAccess;
use QuickSite\UserPreferences;
use QuickSite\UserStars;
use RuntimeException;

/**
 * Answers which commands a person may run from the role they hold in a project and the categories that role grants, and which projects they belong to; keeps the project they selected, their stars and their preferences.
 *
 * What each role grants is read from the roles' files (Roles), once per
 * request. Who belongs to a project, with which role, is read from that
 * project's roster, and a person's projects from their own file (Memberships),
 * which keeps what is theirs alone beside them: the project they selected, the
 * projects they starred, and their preferences, short text under a short name.
 * None of these grants anything, and none is read by allowed().
 * A command that concerns no project is asked of no role: the files say what
 * everyone signed in may run.
 *
 * It is built with the memberships, a function that tells whether a user id is
 * an account's, and one that says a project's name, which is the engine's to
 * know. Building it reads no file.
 */
final class RolesAndMemberships implements UserAccess, UserStars, UserPreferences
{
    private readonly Memberships $memberships;

    private readonly Closure $isAccount;

    private readonly Closure $projectName;

    private readonly string $shippedRoles;

    private readonly string $deployerRoles;

    /** The roles and what each grants, read once per request. */
    private ?Roles $roles = null;

    /**
     * @param Memberships|null $memberships who belongs to each project: the example's data folder's by default
     * @param (Closure(string): bool)|null $isAccount tells whether a user id is an account's: the example's own accounts by default
     * @param (Closure(string): string)|null $projectName a project's name, by its id: the id itself by default
     * @param string|null $secure the secure folder: the installation's by default
     * @param string|null $shippedRoles the shipped roles file: the example's own by default
     * @param string|null $deployerRoles the deployer's roles file: <secure>/user/settings/roles.php by default
     */
    public function __construct(
        ?Memberships $memberships = null,
        ?Closure $isAccount = null,
        ?Closure $projectName = null,
        ?string $secure = null,
        ?string $shippedRoles = null,
        ?string $deployerRoles = null,
    ) {
        $secure = rtrim(str_replace('\\', '/', $secure ?? dirname(__DIR__, 2)), '/');
        Files::within($secure);
        $this->memberships = $memberships ?? Memberships::at($secure . '/data/user-examples');
        $this->isAccount = $isAccount ?? static fn (string $userId): bool => Accounts::at($secure . '/data/user-examples')->find($userId) !== null;
        $this->projectName = $projectName ?? static fn (string $project): string => $project;
        $this->shippedRoles = $shippedRoles ?? dirname(__DIR__) . '/' . Roles::SHIPPED;
        $this->deployerRoles = $deployerRoles ?? $secure . '/user/' . Roles::DEPLOYER;
    }

    /**
     * Returns which of the commands named a person may run: in a project, those of the categories their role there grants; with none, those of the categories everyone signed in is given, for an id an account holds.
     *
     * Asked about one command that concerns no project, alone, whose category
     * is given to nobody, it writes one line in PHP's error log, for whoever
     * runs the server: nobody can run that command. Asked about several, as a
     * page that lists them does, it writes nothing. The line holds nothing of
     * the caller. In a project no category is given to nobody: its owner has
     * them all.
     *
     * In a project whose roster is wrong nobody may run anything, its owner
     * included, as in a project that isn't there: what it says of anybody can't
     * be trusted, and a fault here would stop every page that also asks about
     * another project, and tell a stranger that this one exists. PHP's error
     * log names the file.
     *
     * @param array<string, string> $commands each command's name, with its category's name
     * @return list<string>
     * @throws RuntimeException when a roles file is wrong or can't be read, or the accounts can't be read
     */
    public function allowed(string $userId, ?string $project, array $commands): array
    {
        $roles = $this->roles();
        $allowed = [];
        if ($project === null) {
            $isAccount = ($this->isAccount)($userId);
            foreach ($commands as $command => $category) {
                if ($isAccount && $roles->signedIn($category)) {
                    $allowed[] = (string) $command;
                }
            }
            if (count($commands) === 1 && !$roles->signedIn(reset($commands))) {
                Files::say('the category ' . reset($commands) . ' is given to nobody by the roles\' files (the key ' . Roles::SIGNED_IN . '): nobody can run ' . key($commands) . '.');
            }
            return $allowed;
        }
        try {
            $role = $this->memberships->role($userId, $project);
        } catch (MembershipsFault) {
            $role = null;
        }
        if ($role !== null) {
            foreach ($commands as $command => $category) {
                if ($roles->grants($role, $category)) {
                    $allowed[] = (string) $command;
                }
            }
        }
        return $allowed;
    }

    /**
     * Reads the roles' files, once per request: a wrong one stops the call here, whatever is asked next.
     *
     * @throws RuntimeException when a file is wrong or can't be read
     */
    public function roles(): Roles
    {
        return $this->roles ??= Roles::read($this->shippedRoles, $this->deployerRoles);
    }

    /**
     * Makes the roster of a project just created, its creator the owner and the one member; stops the call on a project that has one already.
     *
     * @throws RuntimeException when it has one, or it can't be made
     */
    public function projectCreated(string $project, string $userId): void
    {
        $this->memberships->create($project, $userId);
    }

    /**
     * Forgets a project that is gone: its roster, and the project in the file of everybody it concerned, each left a notice but who deleted it.
     *
     * @throws RuntimeException when it could not be forgotten: nothing was changed
     */
    public function projectDeleted(string $project): void
    {
        $this->memberships->forget($project);
    }

    /**
     * Returns the projects a person belongs to, whatever their role, and the one they selected while it is among them: from their own file, no roster read.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function projects(string $userId): array
    {
        $ids = $this->memberships->belongsTo($userId);
        $selected = $this->memberships->person($userId)['selected'];
        return ['projects' => $ids, 'selected' => in_array($selected, $ids, true) ? $selected : null];
    }

    /**
     * Keeps the project a person selects, which the engine has found among theirs.
     *
     * @throws RuntimeException when it can't be written
     */
    public function selectProject(string $userId, string $project): void
    {
        $this->memberships->mine($userId, static fn (array $person): array => [array_replace($person, ['selected' => $project]), null]);
    }

    /**
     * Returns the projects a person starred, from their own file: a project they left or that is gone may be among them, which the engine drops.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function stars(string $userId): array
    {
        return $this->memberships->person($userId)['stars'];
    }

    /**
     * Stars one of a person's projects, last among their stars, or takes the star back; a star given twice is kept once.
     *
     * Every write keeps the stars of the projects they belong to alone: a star on a project they left goes then, so that it
     * does not come back with them if they are let in again.
     *
     * @throws RuntimeException when their file is wrong, or could not be written
     */
    public function starProject(string $userId, string $project, bool $starred): void
    {
        $this->memberships->mine($userId, static function (array $person) use ($project, $starred): array {
            $theirs = [];
            foreach ($person['projects'] as $id => $standing) {
                if (($standing['status'] ?? null) === 'member') {
                    $theirs[] = (string) $id;
                }
            }
            $stars = array_values(array_filter($person['stars'], static fn (string $id): bool => $id !== $project && in_array($id, $theirs, true)));
            if ($starred) {
                $stars[] = $project;
            }
            return [array_replace($person, ['stars' => $stars]), null];
        });
    }

    /**
     * Returns what a person chose, from their own file; a value kept under a name that is no preference's shape, a file edited by hand, is left out.
     *
     * @throws RuntimeException when their file is wrong or can't be read
     */
    public function preferences(string $userId): array
    {
        $chosen = [];
        foreach ($this->memberships->person($userId)['preferences'] as $name => $value) {
            $name = (string) $name;
            if (preg_match('/' . UserPreferences::NAME['pattern'] . '/', $name) === 1 && is_string($value)
                && preg_match('//u', $value) === 1 && mb_strlen($value, 'UTF-8') <= UserPreferences::VALUE['maxLength']) {
                $chosen[] = ['name' => $name, 'value' => $value];
            }
        }
        return $chosen;
    }

    /**
     * Keeps one value under a name for a person, in place of the one before.
     *
     * @throws RuntimeException when their file is wrong, or could not be written
     */
    public function setPreference(string $userId, string $name, string $value): void
    {
        $this->memberships->mine($userId, static fn (array $person): array => [
            array_replace($person, ['preferences' => [$name => $value] + $person['preferences']]),
            null,
        ]);
    }

    /**
     * Returns the projects a person owns, each with its id, its name and how many members it has: what blocks the deletion of their account.
     *
     * A project has one owner, and only its owner may transfer or delete it:
     * a project whose owner's account is gone could never be owned or deleted
     * again. So the person transfers or deletes each first.
     *
     * @return list<array{project: string, name: string, member_count: int}>
     * @throws RuntimeException when their file or one of these rosters is wrong or can't be read
     */
    public function owned(string $userId): array
    {
        $owned = [];
        foreach ($this->memberships->belongsTo($userId) as $project) {
            $roster = $this->memberships->roster($project);
            if (($roster['owner'] ?? null) === $userId) {
                $owned[] = ['project' => $project, 'name' => ($this->projectName)($project), 'member_count' => count($roster['members'])];
            }
        }
        return $owned;
    }

    /**
     * Takes a person out of every project's roster, before their account goes: their membership, an invitation addressed to them, their own request to join, a proposal about them; then forgets their own file. Returns how many of each went, and why the first roster that could not be changed was not, or null.
     *
     * Every roster is read: a proposal about a person is in no file of theirs.
     * What names them inside an entry about someone else, as the one who
     * invited or proposed, is left: removing it would destroy a third
     * person's pending invitation. A roster of theirs that can't be changed
     * stops the pass there: an account half taken out is worse than a deletion
     * refused and tried again. One that is wrong and is not theirs doesn't.
     *
     * @return array{failure: string|null, memberships: int, invitations: int}
     * @throws RuntimeException when their own file is wrong, or can't be removed
     */
    public function forget(string $userId): array
    {
        $memberships = 0;
        $invitations = 0;
        $theirs = $this->memberships->person($userId)['projects'];
        foreach ($this->memberships->projects() as $project) {
            try {
                $roster = $this->memberships->roster($project);
                if (!isset($roster['members'][$userId]) && !isset($roster['invitations'][$userId])) {
                    continue;
                }
                $went = $this->memberships->change($project, static function (array $roster) use ($userId): array {
                    $went = [isset($roster['members'][$userId]) ? 1 : 0, isset($roster['invitations'][$userId]) ? 1 : 0];
                    unset($roster['members'][$userId], $roster['invitations'][$userId]);
                    return [$went === [0, 0] ? null : $roster, [], $went];
                });
            } catch (MembershipsFault $fault) {
                if ($fault->kind === MembershipsFault::MISSING || ($fault->kind === MembershipsFault::WRONG && !isset($theirs[$project]))) {
                    continue;
                }
                Files::say('a person could not be taken out of the project ' . $project . ' (' . $fault->kind . '): their account is not deleted.');
                return ['failure' => $fault->kind, 'memberships' => $memberships, 'invitations' => $invitations];
            }
            $memberships += $went[0];
            $invitations += $went[1];
        }
        $this->memberships->forgetPerson($userId);
        return ['failure' => null, 'memberships' => $memberships, 'invitations' => $invitations];
    }
}
