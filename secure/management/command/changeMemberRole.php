<?php
/**
 * changeMemberRole Command
 *
 * Gives a member another role. The one they hold and the new one are both
 * strictly below the caller's own. Nobody changes their own role, and the
 * owner's changes by transferOwnership alone. The member is left a notice, with
 * both roles and who changed it.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/changeMemberRole
 * @auth required (project.members)
 *
 * @param string $user_id The member's user id (required)
 * @param string $role    The new role (required)
 *
 * @return ApiResponse the person's id, the role, the one before, whether it changed
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/memberVerbs.php';

/**
 * Command function for internal execution or direct PHP call
 *
 * @param array $params What the request sent
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_changeMemberRole(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('changeMemberRole', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_changeMemberRole($trimParams->params(), $trimParams->additionalParams())->send();
}
