<?php
/**
 * listMyInvitations Command
 *
 * What waits for the caller: the invitations they may answer, their own requests
 * to join, and their notices, what other people's decisions changed for them.
 *
 * A proposal somebody made about them is never listed: they are told nothing of
 * it until it is validated and becomes an invitation.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method GET
 * @route /management/listMyInvitations
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param int    $start How many rows of each list to skip (optional)
 * @param int    $limit The most rows of each list to answer (optional; all of them without it)
 *
 * @return ApiResponse invitations[], requests[], notices[], the counts of each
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
function __command_listMyInvitations(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('listMyInvitations', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_listMyInvitations($trimParams->params(), $trimParams->additionalParams())->send();
}
