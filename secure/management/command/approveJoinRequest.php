<?php
/**
 * approveJoinRequest Command
 *
 * Says yes to a request to join, or to a member's proposal. The caller may give
 * another role than the one asked for; either way it is strictly below their
 * own.
 *
 * A person who asked belongs to the project at once, and is left a notice with
 * the role given. A person who was proposed is sent an invitation, which they
 * answer. A request whose account is gone, or a proposal whose author left the
 * project, is taken away and refused.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/approveJoinRequest
 * @auth required (project.members)
 *
 * @param string $user_id The person's user id (required)
 * @param string $role    The role to give (optional; the one asked for without it)
 *
 * @return ApiResponse the person, the role given, whether they joined or were invited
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
function __command_approveJoinRequest(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('approveJoinRequest', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_approveJoinRequest($trimParams->params(), $trimParams->additionalParams())->send();
}
