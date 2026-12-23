<?php
/**
 * listMembers Command
 *
 * Who belongs to the project, the highest role first, and who waits: the
 * invitations sent, the requests to join and the members' proposals.
 *
 * Each row says what the caller may do to it by the rules of rank (`may`), and
 * the answer which roles they may give, propose and keep (`roles`), so that a
 * page compares no role itself. A person is named by their user id and their
 * display name, never by the name they sign in with.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method GET
 * @route /management/p/<projectId>/listMembers
 * @auth required (project.members)
 *
 * @param int    $start How many rows of each list to skip (optional)
 * @param int    $limit The most rows of each list to answer (optional; all of them without it)
 *
 * @return ApiResponse owner_user_id, members[], invitations[], the counts of both, join_policy, roles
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
function __command_listMembers(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('listMembers', $params, defined('PROJECT_NAME') ? PROJECT_NAME : null);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_listMembers($trimParams->params(), $trimParams->additionalParams())->send();
}
