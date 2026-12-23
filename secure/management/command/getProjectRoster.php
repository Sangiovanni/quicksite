<?php
/**
 * getProjectRoster Command
 *
 * Who belongs to the project, the highest role first: what every member may
 * read of the others. Nothing here says who waits: that is listMembers' to
 * answer, in a category of its own.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method GET
 * @route /management/p/<projectId>/getProjectRoster
 * @auth required (project.roster)
 *
 * @param int    $start How many members to skip (optional)
 * @param int    $limit The most members to answer (optional; all of them without it)
 *
 * @return ApiResponse members[], their count, join_policy, roles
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
function __command_getProjectRoster(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('getProjectRoster', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_getProjectRoster($trimParams->params(), $trimParams->additionalParams())->send();
}
