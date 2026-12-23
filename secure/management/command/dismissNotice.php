<?php
/**
 * dismissNotice Command
 *
 * Takes away notices of the caller's own about a project: the one named, or every
 * one. Where they stand in the project never moves.
 *
 * Of refused proposals there is a notice for each person proposed: one is named
 * with that person's user id.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method DELETE
 * @route /management/dismissNotice
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param string $project The project's id, with or without its `#` (required)
 * @param string $notice  refused, removed, deleted, approved, role_changed or proposal_refused (optional; every one without it)
 * @param string $user_id The person proposed (with proposal_refused, required then)
 *
 * @return ApiResponse the project, the kinds of the notices taken away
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
function __command_dismissNotice(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('dismissNotice', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_dismissNotice($trimParams->params(), $trimParams->additionalParams())->send();
}
