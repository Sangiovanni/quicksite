<?php
/**
 * requestToJoin Command
 *
 * Asks to join a project that is open to it (setJoinPolicy), for the lowest role:
 * approveJoinRequest gives it, or another.
 *
 * A project that isn't there answers as one that is closed. After a refusal or a
 * removal, its notice is dismissed first (dismissNotice).
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/requestToJoin
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param string $project The project's id, with or without its `#` (required)
 * @param string $note    Why (required, 500 characters kept)
 *
 * @return ApiResponse the project, the role asked for, the day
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
function __command_requestToJoin(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('requestToJoin', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_requestToJoin($trimParams->params(), $trimParams->additionalParams())->send();
}
