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
}
