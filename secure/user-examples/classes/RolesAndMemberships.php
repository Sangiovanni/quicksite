<?php
/**
 * The example's second part: which commands a person may run, their
 * projects, and the one they selected.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\UserAccess;
use RuntimeException;

/**
 * Answers which commands a person may run from the role they hold in a project and the categories that role grants, and which projects they belong to.
 *
 * What each role grants is read from the roles' files (Roles), once per
 * request. Who belongs to a project is the engine's own to keep, in each
 * project's roster and beside each account, and is read there. A command that
 * concerns no project is asked of no role: the files say what everyone signed
 * in may run.
 *
 * It is built with a function that answers the role a person holds in a
 * project, and one that tells whether a user id is an account's: the
 * installation's own by default. Building it reads no file.
 */
final class RolesAndMemberships implements UserAccess
{
    private readonly Closure $role;

    private readonly Closure $isAccount;

    private readonly string $shippedRoles;

    private readonly string $deployerRoles;

    /** The roles and what each grants, read once per request. */
    private ?Roles $roles = null;

    /**
     * @param (Closure(string, string): ?string)|null $role the role a person holds in a project, by their user id and its id, or null: its roster's by default
     * @param (Closure(string): bool)|null $isAccount tells whether a user id is an account's: the example's own accounts by default
     * @param string|null $secure the secure folder: the installation's by default
     * @param string|null $shippedRoles the shipped roles file: the example's own by default
     * @param string|null $deployerRoles the deployer's roles file: <secure>/user/settings/roles.php by default
     */
    public function __construct(
        ?Closure $role = null,
        ?Closure $isAccount = null,
        ?string $secure = null,
        ?string $shippedRoles = null,
        ?string $deployerRoles = null,
    ) {
        $secure = rtrim(str_replace('\\', '/', $secure ?? dirname(__DIR__, 2)), '/');
        Files::within($secure);
        $this->role = $role ?? \getUserRoleForProject(...);
        $this->isAccount = $isAccount ?? static fn (string $userId): bool => \qs_example_accounts()->find($userId) !== null;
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
        $role = ($this->role)($userId, $project);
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

    public function projectCreated(string $project, string $userId): void
    {
        // The command that creates a project writes its roster, with its
        // creator as the owner, and the creator's own entry: nothing is kept
        // a second time here.
    }

    public function projectDeleted(string $project): void
    {
        // The command that deletes a project removes its roster with its
        // folder and tells its members: nothing is held here to forget.
    }

    public function projects(string $userId): array
    {
        $ids = [];
        foreach (\getUserProjectIds($userId) as $id) {
            // A folder under an id the one id rule refuses is nobody's project.
            if (\is_valid_project_name((string) $id)) {
                $ids[] = (string) $id;
            }
        }
        $selected = \qs_user_record($userId)['selected_project'] ?? null;
        return ['projects' => $ids, 'selected' => is_string($selected) && in_array($selected, $ids, true) ? $selected : null];
    }

    public function selectProject(string $userId, string $project): void
    {
        // The one writer of a person's selected project, which also repairs
        // their entry for the project it opens.
        require_once dirname(__DIR__, 2) . '/src/classes/ApiResponse.php';
        require_once dirname(__DIR__, 2) . '/admin/functions/panelState.php';
        if (\qs_admin_set_selected_project($userId, $project)->getStatus() >= 300) {
            throw new RuntimeException('the selected project could not be saved');
        }
    }

    /**
     * Returns the projects a person owns, each with its id, its name and how many members it has: what blocks the deletion of their account.
     *
     * A project has one owner, and only its owner may transfer or delete it:
     * a project whose owner's account is gone could never be owned or deleted
     * again. So the person transfers or deletes each first.
     *
     * @return list<array{project: string, name: string, member_count: int}>
     */
    public function owned(string $userId): array
    {
        require_once dirname(__DIR__, 2) . '/src/functions/projectIdentity.php';
        $owned = [];
        foreach ($this->projectIds() as $project) {
            $roster = \loadProjectMembers($project);
            if (($roster['owner'] ?? null) === $userId) {
                $owned[] = ['project' => $project, 'name' => \qs_project_display_name($project), 'member_count' => count($roster['members'] ?? [])];
            }
        }
        return $owned;
    }

    /**
     * Takes a person out of every project's roster, before their account goes: their membership, an invitation addressed to them, their own request to join; returns how many of each went, and the reason of the first roster that could not be written, or null.
     *
     * What names them inside an entry about someone else, as the one who
     * invited or proposed, is left: removing it would destroy a third
     * person's pending invitation. A roster that can't be written stops the
     * pass there: an account half taken out is worse than a deletion refused
     * and tried again.
     *
     * @return array{failure: string|null, memberships: int, invitations: int}
     */
    public function forget(string $userId): array
    {
        $memberships = 0;
        $invitations = 0;
        foreach ($this->projectIds() as $project) {
            $roster = \loadProjectMembers($project);
            if (!isset($roster['members'][$userId]) && !isset($roster['invitations'][$userId])) {
                continue;
            }
            $member = false;
            $invited = false;
            $failure = null;
            $written = \qs_members_mutate($project, static function (array &$held) use ($userId, &$member, &$invited) {
                if (isset($held['members'][$userId])) {
                    unset($held['members'][$userId]);
                    $member = true;
                }
                if (isset($held['invitations'][$userId])) {
                    unset($held['invitations'][$userId]);
                    $invited = true;
                }
                return $member || $invited;
            }, $failure);
            if ($written !== true) {
                if ($failure === null) {
                    // Nothing was left to take out after all: another request did it meanwhile.
                    continue;
                }
                error_log('QuickSite, the example of the user interface: a person could not be taken out of the project ' . $project . ' (' . $failure . '): their account is not deleted.');
                return ['failure' => (string) $failure, 'memberships' => $memberships, 'invitations' => $invitations];
            }
            $memberships += $member ? 1 : 0;
            $invitations += $invited ? 1 : 0;
        }
        return ['failure' => null, 'memberships' => $memberships, 'invitations' => $invitations];
    }

    /**
     * Returns the id of every project's folder.
     *
     * @return list<string>
     */
    private function projectIds(): array
    {
        $ids = [];
        foreach (glob(dirname(__DIR__, 2) . '/projects/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $ids[] = basename($folder);
        }
        return $ids;
    }
}
