<?php
/**
 * listMyProposals Command
 *
 * The proposals the caller made that still wait, in the projects they belong to:
 * for somebody's validation, or, once validated, for the person's answer. One
 * that was refused is told by a notice (listMyInvitations).
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method GET
 * @route /management/listMyProposals
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param int    $start How many rows of each list to skip (optional)
 * @param int    $limit The most rows of each list to answer (optional; all of them without it)
 *
 * @return ApiResponse proposals[], proposal_count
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
function __command_listMyProposals(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('listMyProposals', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_listMyProposals($trimParams->params(), $trimParams->additionalParams())->send();
}
