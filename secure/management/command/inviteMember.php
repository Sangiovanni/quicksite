<?php
/**
 * inviteMember Command
 *
 * Offers somebody a place in the project. They belong to it once they accept
 * (acceptInvitation): an invitation that waits gives access to nothing.
 *
 * The person is named by their user id alone, found from their display name at
 * the account door (findPeople) where the installation offers it, or given by
 * them. The role offered is strictly below the caller's own,
 * as they hold it when the invitation is written; the owner's moves by
 * transferOwnership.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/inviteMember
 * @auth required (project.members)
 *
 * @param string $user_id The person's user id (required)
 * @param string $role    The role offered (required)
 * @param string $note    A word to the person (optional, 500 characters kept)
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
function __command_inviteMember(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('inviteMember', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_inviteMember($trimParams->params(), $trimParams->additionalParams())->send();
}
