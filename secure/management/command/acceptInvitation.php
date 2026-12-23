<?php
/**
 * acceptInvitation Command
 *
 * Accepts an invitation: the caller belongs to the project from then on, with the
 * role it offered. The offer is checked again at that moment: whoever made it
 * must still be able to, or it is void, and taken away.
 *
 * A project that isn't there answers as one that invited nobody.
 *
 * The rules above are the shipped user interface's: a deployer's own may have
 * others.
 *
 * @method POST
 * @route /management/acceptInvitation
 * @auth required (memberships.own: anybody signed in, about their own memberships)
 *
 * @param string $project The project's id, with or without its `#` (required)
 *
 * @return ApiResponse the project, the role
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
function __command_acceptInvitation(array $params = [], array $urlParams = []): ApiResponse {
    return qs_member_verb('acceptInvitation', $params);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_acceptInvitation($trimParams->params(), $trimParams->additionalParams())->send();
}
