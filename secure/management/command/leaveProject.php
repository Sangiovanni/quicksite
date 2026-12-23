<?php
/**
 * leaveProject Command
 *
 * Takes the caller out of a project they belong to. Its owner can't leave: they
 * hand it on first (transferOwnership), or delete it.
 *
 * A project that isn't there answers as one they don't belong to.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method DELETE
 * @route /management/leaveProject
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param string $project The project's id, with or without its `#` (required)
 *
 * @return ApiResponse the project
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
function __command_leaveProject(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('leaveProject', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_leaveProject($trimParams->params(), $trimParams->additionalParams())->send();
}
