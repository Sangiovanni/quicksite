<?php
/**
 * setJoinPolicy Command
 *
 * Opens the project to requests to join, or closes it; a project is closed until
 * it is opened. Closing it leaves the requests that already wait, and never
 * stops an invitation or a proposal.
 *
 * Open, anybody signed in who knows the project's id may ask to join, and learns
 * by it that the project exists; closed, it answers them as a project that does
 * not exist.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/p/<projectId>/setJoinPolicy
 * @auth required (project.settings)
 *
 * @param string $policy open or closed (required)
 *
 * @return ApiResponse the policy, the one before, whether it changed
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
function __command_setJoinPolicy(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('setJoinPolicy', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_setJoinPolicy($trimParams->params(), $trimParams->additionalParams())->send();
}
