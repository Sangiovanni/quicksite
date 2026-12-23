<?php
/**
 * transferOwnership Command
 *
 * Makes a member the project's owner, and gives the caller, who owned it,
 * another role: one change, both or neither. The new owner is already a member,
 * and their account still exists. They are left a notice, with who handed the
 * project over.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/transferOwnership
 * @auth required (project.ownership)
 *
 * @param string $user_id        The new owner's user id (required; a member)
 * @param bool   $confirm        Must be true (required)
 * @param string $old_owner_role The role the caller keeps (optional; the highest below the owner's without it)
 *
 * @return ApiResponse both people, the role kept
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
function __command_transferOwnership(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('transferOwnership', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_transferOwnership($trimParams->params(), $trimParams->additionalParams())->send();
}
