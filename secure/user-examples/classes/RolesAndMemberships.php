<?php
/**
 * The example's second part: which commands a person may run, their
 * projects, and the one they selected.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\UserAccess;
use RuntimeException;

/**
 * Answers which commands a person may run from the role they hold in a project and the categories that role grants, and which projects they belong to.
 *
 * It answers from the engine's own functions: each project's roster, the
 * roles file, and the account's own entries. A global command that any
 * signed-in account may run needs no grant, so the engine never asks about
 * one; a project's command is granted by the person's role in that project.
 */
final class RolesAndMemberships implements UserAccess
{
    public function allowed(string $userId, ?string $project, array $commands): array
    {
        $allowed = [];
        foreach (array_keys($commands) as $command) {
            if (\hasPermission($userId, (string) $command, $project)) {
                $allowed[] = (string) $command;
            }
        }
        return $allowed;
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
