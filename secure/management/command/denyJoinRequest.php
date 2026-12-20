<?php
/**
 * denyJoinRequest Command
 *
 * Authority's "no" on a `direction:'request'` entry. The note is MANDATORY —
 * a refusal always carries its reason (by design).
 *
 * Rank rule — identical to approveJoinRequest and cancelInvitation's
 * no-carve-out discipline: the denier must outrank the requested role
 * (canManageRole). Nobody may veto what they could not grant — an admin
 * cannot kill a proposal-for-admin before the owner sees it.
 *
 * Who is told what:
 *   - SELF-REQUEST: the requester asked and gets answered — a `refused` notice,
 *     with the reason, which they can dismiss. It names the project by its id:
 *     a requester never learns a project's name.
 *   - SPONSORED PROPOSAL: the target was NEVER TOLD of it — denying it must not
 *     tell them of anything, a fortiori "must never read as refusal". The entry
 *     is simply removed. The SPONSOR gets no notice either; the reason is in the
 *     command history.
 *
 * @method POST
 * @route /management/p/<projectId>/denyJoinRequest
 * @auth required (project.members)
 *
 * @param string $user_id Requester/proposed account's user id (required)
 * @param string $note    Why the request is refused (required, 500 chars)
 *
 * @return ApiResponse Denial result
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Command function for internal execution or direct PHP call
 *
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_denyJoinRequest(array $params = [], array $urlParams = []): ApiResponse {
    // Project containment: marker-only targeting.
    if (!defined('PROJECT_NAME') || PROJECT_NAME === '') {
        return ApiResponse::create(400, 'project.required')
            ->withMessage('This command is project-scoped. Target a project with /management/p/<projectId>/denyJoinRequest');
    }
    $project = PROJECT_NAME;

    $actorId = qs_caller_id();
    if ($actorId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage('Authentication required');
    }

    $targetId = trim((string)($params['user_id'] ?? ''));
    // The note-encoding guard, shared with every roster writer.
    if (qs_note_encoding_invalid($params['note'] ?? null)) {
        return ApiResponse::create(400, 'validation.unencodable')
            ->withMessage('The note is not valid UTF-8 text')
            ->withErrors(['note' => 'Must be valid UTF-8 text']);
    }
    $note     = qs_clean_note($params['note'] ?? null);
    if ($targetId === '' || $note === null) {
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage('user_id and note are required — a refusal always carries its reason')
            ->withErrors([
                'user_id' => $targetId === '' ? 'Required field' : null,
                'note'    => $note === null ? 'Required field' : null,
            ]);
    }

    $today = date('Y-m-d');
    $error = null;
    $failure = null;
    $wasSelf = false;
    $written = qs_members_mutate($project, function (array &$m) use ($actorId, $targetId, &$error, &$wasSelf) {
        $inv = $m['invitations'][$targetId] ?? null;
        if (!is_array($inv) || (($inv['direction'] ?? 'invite') !== 'request')) {
            $error = 'request.not_found';
            return false;
        }
        $actorRole = $m['members'][$actorId]['role'] ?? null;
        if ($actorRole === null || !canManageRole($actorRole, (string)($inv['role'] ?? ''))) {
            $error = 'authz.insufficient_rank';
            return false;
        }
        $wasSelf = (($inv['by'] ?? null) === $targetId);
        unset($m['invitations'][$targetId]);
        return true;
    }, $failure);

    if ($error === 'request.not_found') {
        return ApiResponse::create(404, 'request.not_found')
            ->withMessage('No pending join request or proposal for this user');
    }
    if ($error === 'authz.insufficient_rank') {
        return ApiResponse::create(403, 'authz.insufficient_rank')
            ->withMessage('You can only deny requests for roles of strictly lower rank than your own');
    }
    if ($written !== true) {
        [$status, $code, $message] = qs_members_failure_http($failure);
        return ApiResponse::create($status, $code)->withMessage($message);
    }

    if ($wasSelf) {
        // The requester is told, and cannot ask again before they dismiss it. By the
        // project's id, never its name: they are not a member.
        qs_membership_notice($targetId, $project, 'refused', ['name' => $project, 'at' => $today, 'note' => $note]);
    }
    // A sponsored proposal: the target was told of nothing, and still isn't.

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Join request denied')
        ->withData([
            'project' => $project,
            'user_id' => $targetId,
            'denied'  => true,
        ]);
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_denyJoinRequest($trimParams->params(), $trimParams->additionalParams())->send();
}
