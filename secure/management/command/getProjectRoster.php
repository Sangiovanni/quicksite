<?php
/**
 * getProjectRoster Command
 *
 * The reduced roster of the TARGET project: active members only —
 * {user_id, name, role, rank, is_owner}, rank-descending.
 * The pending invitations/requests block is deliberately ABSENT: adjudication
 * data is listMembers' to answer (category project.members). This command has a
 * category of its own, project.roster, so that "who is on this project with me"
 * can be granted without it.
 *
 * PRIVACY: users are referenced as {user_id, name} — the public
 * display name and the opaque id. The PRIVATE username never appears here.
 *
 * @method GET
 * @route /management/p/<projectId>/getProjectRoster
 * @auth required (project.roster)
 *
 * @return ApiResponse members[] + member_count
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Command function for internal execution or direct PHP call
 *
 * @param array $params Body parameters (unused)
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_getProjectRoster(array $params = [], array $urlParams = []): ApiResponse {
    // Project containment: the target project is EXCLUSIVELY the authorized URL
    // marker (PROJECT_NAME, bound by the dispatcher after the category +
    // membership check). No marker → nothing was authorized.
    if (!defined('PROJECT_NAME') || PROJECT_NAME === '') {
        return ApiResponse::create(400, 'project.required')
            ->withMessage('This command is project-scoped. Target a project with /management/p/<projectId>/getProjectRoster');
    }
    $project = PROJECT_NAME;

    $data = loadProjectMembers($project);

    // Everybody the answer names is asked about at once.
    $named = [];
    foreach (($data['members'] ?? []) as $userId => $entry) {
        $named[] = (string)$userId;
    }
    qs_person_names($named);

    $members = [];
    foreach (($data['members'] ?? []) as $userId => $entry) {
        $role = is_array($entry) ? ($entry['role'] ?? null) : null;
        $ref = qs_person_ref((string)$userId);
        $members[] = [
            'user_id'  => (string)$userId,
            'name'     => $ref['name'],
            'role'     => $role,
            'rank'     => roleRank($role),
            'is_owner' => isOwnerRole($role),
        ];
    }
    usort($members, function ($a, $b) {
        if ($a['rank'] !== $b['rank']) {
            return $b['rank'] <=> $a['rank']; // rank-descending
        }
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Roster listed successfully')
        ->withData([
            'project'      => $project,
            'members'      => $members,
            'member_count' => count($members),
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_getProjectRoster($trimParams->params(), $trimParams->additionalParams())->send();
}
