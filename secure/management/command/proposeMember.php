<?php
/**
 * proposeMember Command
 *
 * Vouches for somebody, for a role at most the caller's own. The person is told
 * nothing until somebody who manages the members approves the proposal, which
 * makes it an invitation (approveJoinRequest). Whether the project takes
 * requests to join does not matter here: that closes the door somebody outside
 * knocks at, not a member's word.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/proposeMember
 * @auth required (project.propose)
 *
 * @param string $user_id The person's user id (required)
 * @param string $role    The role proposed (required)
 * @param string $note    Why this person (required, 500 characters kept)
 *
 * @return ApiResponse the person, the role, the day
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
function __command_proposeMember(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('proposeMember', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_proposeMember($trimParams->params(), $trimParams->additionalParams())->send();
}
