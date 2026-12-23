<?php
/**
 * denyJoinRequest Command
 *
 * Says no to a request to join, or to a member's proposal, for a role strictly
 * below the caller's own: nobody refuses what they could not give.
 *
 * A person who asked is left a notice with the reason, by the project's id: they
 * were never shown its name. A person who was proposed was told of nothing, and
 * still isn't: whoever proposed them is left the notice, with the reason.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/denyJoinRequest
 * @auth required (project.members)
 *
 * @param string $user_id The person's user id (required)
 * @param string $note    The reason (required, 500 characters kept)
 *
 * @return ApiResponse the person's id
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
function __command_denyJoinRequest(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('denyJoinRequest', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_denyJoinRequest($trimParams->params(), $trimParams->additionalParams())->send();
}
