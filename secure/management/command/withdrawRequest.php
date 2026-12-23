<?php
/**
 * withdrawRequest Command
 *
 * Takes back what the caller asked for and nobody has answered yet: their own
 * request to join or, with a user id, their proposal of that person. Nobody is
 * left a notice.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method DELETE
 * @route /management/withdrawRequest
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param string $project The project's id, with or without its `#` (required)
 * @param string $user_id The person the caller had proposed (optional; their own request without it)
 *
 * @return ApiResponse the project, the person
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
function __command_withdrawRequest(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('withdrawRequest', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_withdrawRequest($trimParams->params(), $trimParams->additionalParams())->send();
}
