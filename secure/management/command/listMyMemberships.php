<?php
/**
 * listMyMemberships Command
 *
 * The caller's own memberships: the projects they belong to with their role in
 * each, how much waits for them, and the projects where somebody waits for an
 * answer they may give.
 *
 * The projects themselves, their names and what they hold are listProjects'.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method GET
 * @route /management/listMyMemberships
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param int    $start How many rows of each list to skip (optional)
 * @param int    $limit The most rows of each list to answer (optional; all of them without it)
 *
 * @return ApiResponse memberships[], to_decide[], counts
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
function __command_listMyMemberships(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('listMyMemberships', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_listMyMemberships($trimParams->params(), $trimParams->additionalParams())->send();
}
