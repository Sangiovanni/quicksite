<?php
/**
 * Membership self-service — the caller's own project ACCESS.
 *
 * NOT commands. The command surface is a CLI for DEVELOPING A PROJECT; getting
 * into a project, or out of one, is not project development, so these live here
 * and are served by /admin/self.
 *
 * Eight operations: listing one's invitations, accepting or declining one,
 * leaving a project, dismissing a project notice, asking to join, withdrawing a
 * request, and listing one's proposals.
 *
 * AUTHORIZATION. An invitee or a petitioner is NOT a member, so no project gate
 * can stand in front of these: the one check before they run is that the caller
 * is authenticated, which qs_admin_json_boot() establishes with the session
 * cookie and the per-session token. Every real gate is inside the function body:
 * `project` is a validated DATA parameter, each operation touches only entries
 * keyed by or authored by the caller, accepting re-validates the invitation so a
 * grant from authority that has since gone is refused, and a project that does
 * not exist answers the same uniform 404 as "nothing here for you".
 *
 * Must be required AFTER init.php — it depends on SECURE_FOLDER_PATH.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
// Membership self-service is served from /admin/self and never touches the
// command dispatcher. The three calls below record the acts that CHANGE WHO CAN
// REACH A PROJECT; withdrawing a request, dismissing a notice and asking to join
// are queue management and grant nothing, so they are deliberately not recorded.
require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';
// Every answer here is said in the panel's words (answers.membership), in the
// language of the panel that asked (qs_admin_json_boot()).
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

/**
 * Shared preamble: the caller's id, plus an F1-validated `project` parameter.
 *
 * Six of the eight take exactly one required parameter and validate it exactly
 * the same way, so the check lives in one place rather than six.
 *
 * @param array $params Request body
 * @param string|null $project Set to the validated project id on success
 * @param string|null $userId Set to the caller's user id on success
 * @return ApiResponse|null The refusal to send, or null when both are resolved
 */
function qs_membership_resolve(array $params, ?string &$project, ?string &$userId): ?ApiResponse {
    // The id as a person typed it: a leading `#` is the way a project is shown.
    $project = qs_project_id_from_input((string)($params['project'] ?? ''));
    if ($project === '') {
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage(__admin('answers.common.projectRequired'))
            ->withErrors(['project' => __admin('answers.common.requiredField')]);
    }
    // The project-name shape check — the value becomes a directory selector downstream.
    if (!is_valid_project_name($project)) {
        return ApiResponse::create(400, 'project.invalid')
            ->withMessage(__admin('answers.common.invalidProject'));
    }

    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }
    return null;
}

/**
 * The refusal of a roster write that failed (qs_members_mutate()'s $failure): the
 * status and the code qs_members_failure_http() maps it to, said in the panel's
 * words for that code. The commands that call that function answer its own
 * English message; these routes are the panel's, so they answer in its language.
 * The match names every code the function returns.
 *
 * @param string|null $failure
 * @return ApiResponse
 */
function qs_membership_roster_failure(?string $failure): ApiResponse {
    [$status, $code] = qs_members_failure_http($failure);
    return ApiResponse::create($status, $code)->withMessage(match ($code) {
        'project.invalid'          => __admin('answers.common.invalidProject'),
        'members.integrity'        => __admin('answers.membership.rosterUnsound'),
        'validation.unencodable'   => __admin('answers.membership.valueUnencodable'),
        'server.file_write_failed' => __admin('answers.membership.changeNotSaved'),
    });
}

/**
 * The caller's membership INBOX: pending invitations, their own join requests,
 * and project notices — the terminal ones (refused / removed / deleted), the
 * approved one (their own join request accepted, with the role it gave) and the
 * role notice (someone else changed their role). A member entry can carry the
 * approved notice and the role notice at once: each is its own row.
 *
 * Reads the caller's OWN `projects` cache (cheap — no all-projects scan), then
 * hydrates each pending entry, and each member entry carrying a notice, from
 * that project's AUTHORITATIVE members.json: a stale mirror can
 * never misrepresent an offer or a membership, and drift self-corrects TOWARD
 * AUTHORITY by the shared repair rule (qs_membership_reconciled_entry(), as
 * reconcileMemberships and the dashboard's repair apply it) — a dangling pending
 * entry is pruned; a pending mirror whose authority already shows MEMBERSHIP is
 * upgraded to a member entry (restores picker visibility when an approve/accept
 * mirror write was lost); a mirror whose pending KIND disagrees with the
 * authority's direction is healed to the authority's side, keeping its own date;
 * a member entry's notice is listed only while the roster lists the caller as a
 * member, and goes with an entry the roster contradicts.
 * Sponsored proposals (`by` != me) are never mine to see: a drifted mirror
 * pointing at one is pruned, and the row is not listed. The heal writes the copy
 * only, never members.json, so it is no membership change (no token bump).
 *
 * @return ApiResponse invitations[] + requests[] + notices[]
 */
function qs_membership_list_invitations(): ApiResponse {
    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }

    $invitations = [];
    $requests = [];
    $notices = [];
    $prune = [];
    $heal = []; // projectId => replacement mirror entry (drift → authority)
    $today = date('Y-m-d');

    foreach ((qs_user_record($userId)['projects'] ?? []) as $projectId => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $projectId = (string)$projectId;
        $status = $entry['status'] ?? 'member';

        if ($status === 'pending_invite' || $status === 'pending_request') {
            // Defensive shape guard before the path read (cache keys are
            // server-written, but this file is hand-editable).
            if ($projectId === '' || strpbrk($projectId, "/\\") !== false || strpos($projectId, '..') !== false) {
                continue;
            }
            // Drift heals toward AUTHORITY by the shared repair rule, as the
            // dashboard's per-account repair applies it (qs_membership_sync_account()):
            // a project whose folder is gone takes the ask with it; a roster that
            // cannot be read leaves the entry alone and lists nothing; a readable one
            // gives the entry it mirrors, the entry's own date kept.
            if (!is_dir(SECURE_FOLDER_PATH . '/projects/' . $projectId)) {
                $prune[] = $projectId;
                continue;
            }
            $authority = loadProjectMembers($projectId);
            if (!qs_membership_roster_readable($authority)) {
                continue;
            }
            $desired = qs_membership_desired_statuses($authority)[$userId] ?? null;
            $want = qs_membership_reconciled_entry($entry, $desired, $today);
            if ($want === null) {
                $prune[] = $projectId; // withdrawn, denied, or a proposal that was never mine
                continue;
            }
            if ($want !== $entry) {
                $heal[$projectId] = $want;
            }
            // Already a member there (approve/accept landed but the mirror write
            // was lost): a membership is not an inbox item.
            if ($desired === 'member') {
                continue;
            }

            $inv = is_array($authority['invitations'][$userId] ?? null) ? $authority['invitations'][$userId] : [];

            if ($desired === 'pending_invite') {
                // An invitation is the authority's consent: the invitee sees
                // the project's name, read now.
                $row = [
                    'project'      => $projectId,
                    'project_name' => qs_project_display_name($projectId),
                    'role'         => $inv['role'] ?? null,
                    'invited_by'   => isset($inv['by']) ? (string)$inv['by'] : null,
                    'at'           => $inv['at'] ?? ($entry['at'] ?? null),
                ];
                if (isset($inv['sponsor']) && is_string($inv['sponsor'])) {
                    $row['sponsored_by'] = $inv['sponsor'];
                }
                if (isset($inv['note']) && is_string($inv['note']) && $inv['note'] !== '') {
                    $row['note'] = $inv['note'];
                }
                $invitations[] = $row;
            } else {
                // 'pending_request': my own join request (a sponsored proposal,
                // by != me, was never mine to see: the rule pruned it above).
                // Name privacy: the id the requester typed, never the project's
                // name — a requester is not a member.
                $row = [
                    'project'      => $projectId,
                    'project_name' => $projectId,
                    'role'         => $inv['role'] ?? null,
                    'at'           => $inv['at'] ?? ($entry['at'] ?? null),
                ];
                if (isset($inv['note']) && is_string($inv['note']) && $inv['note'] !== '') {
                    $row['note'] = $inv['note'];
                }
                $requests[] = $row;
            }
        } elseif (in_array($status, QS_MEMBERSHIP_NOTICES, true)) {
            // A notice keeps the name it was written with (the project may be
            // gone, or no longer the caller's to read).
            $row = [
                'project'      => $projectId,
                'project_name' => $entry['name'] ?? $projectId,
                'status'       => $status,
                'at'           => $entry['at'] ?? null,
            ];
            if (isset($entry['note']) && is_string($entry['note']) && $entry['note'] !== '') {
                $row['note'] = $entry['note'];
            }
            $notices[] = $row;
        } elseif (qs_membership_has_approved_notice($entry) || qs_membership_role_change($entry) !== null) {
            // A member entry's notices: the caller's own join request, accepted,
            // and their role changed by someone else. Listed only while the
            // roster lists them as a member: then the project's name is theirs
            // to read, so it is read now, as for any membership.
            if ($projectId === '' || strpbrk($projectId, "/\\") !== false || strpos($projectId, '..') !== false) {
                continue;
            }
            if (!is_dir(SECURE_FOLDER_PATH . '/projects/' . $projectId)) {
                $prune[] = $projectId;
                continue;
            }
            $authority = loadProjectMembers($projectId);
            if (!qs_membership_roster_readable($authority)) {
                continue;
            }
            $desired = qs_membership_desired_statuses($authority)[$userId] ?? null;
            $want = qs_membership_reconciled_entry($entry, $desired, $today);
            if ($want === null) {
                $prune[] = $projectId; // the roster no longer lists them
                continue;
            }
            if ($want !== $entry) {
                $heal[$projectId] = $want;
            }
            // One row per notice the entry carries, each naming the project.
            $project = ['project' => $projectId, 'project_name' => qs_project_display_name($projectId)];
            if (qs_membership_has_approved_notice($want)) {
                // The role the approval gave; null for an entry that names none.
                $notices[] = $project + [
                    'status' => QS_MEMBERSHIP_APPROVED,
                    'role'   => qs_membership_approved_role($want),
                    'at'     => $entry['created'] ?? null,
                ];
            }
            $change = qs_membership_role_change($want);
            if ($change !== null) {
                $notices[] = $project + [
                    'status' => QS_MEMBERSHIP_ROLE_CHANGED,
                    'from'   => $change['from'],
                    'to'     => $change['to'],
                    'by'     => $change['by'],
                    'at'     => $change['at'],
                ];
            }
        }
        // Any other member entry is not an inbox item.
    }

    // The rows hold a user id for each person they name: who invited, who
    // proposed, who changed a role. Everybody is asked about at once, then each
    // id gives way to the person's reference, by the name the roster shows.
    qs_person_names(array_filter([
        ...array_column($invitations, 'invited_by'),
        ...array_column($invitations, 'sponsored_by'),
        ...array_column($notices, 'by'),
    ], 'is_string'));
    foreach ($invitations as $i => $row) {
        foreach (['invited_by', 'sponsored_by'] as $field) {
            if (isset($row[$field])) {
                $invitations[$i][$field] = qs_person_ref($row[$field]);
            }
        }
    }
    foreach ($notices as $i => $row) {
        if (isset($row['by'])) {
            $notices[$i]['by'] = qs_person_ref($row['by']);
        }
    }

    // Self-heal: prunes + drift-heals in ONE cache write. Secondary write —
    // silent on failure (ruled), the next listing simply retries.
    if ($prune !== [] || $heal !== []) {
        $healed = qs_users_mutate(function (array &$cfg) use ($userId, $prune, $heal) {
            if (!isset($cfg['users'][$userId])) {
                return false;
            }
            foreach ($prune as $projectId) {
                unset($cfg['users'][$userId]['projects'][$projectId]);
            }
            foreach ($heal as $projectId => $entry) {
                $cfg['users'][$userId]['projects'][$projectId] = $entry;
            }
            return true;
        });
        if ($healed !== true) {
            error_log("membership inbox: self-heal write failed for '{$userId}'");
        }
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.invitationsListed'))
        ->withData([
            'invitations'      => $invitations,
            'requests'         => $requests,
            'notices'          => $notices,
            'invitation_count' => count($invitations),
            'request_count'    => count($requests),
            'notice_count'     => count($notices),
        ]);
}

/**
 * Consent step: turn the caller's OWN pending invitation into membership.
 *
 * The grant materializes ONLY here — and only after ACCEPT-TIME RE-VALIDATION:
 * the inviter must STILL be a member whose rank outranks the offered role. A
 * demoted/removed inviter's invitation is VOID — it is pruned and refused
 * (grants never materialize on dead authority).
 *
 * Enumeration posture: a nonexistent project and an existing project with no
 * invitation for the caller return the SAME 404 — this is no project-existence
 * oracle.
 *
 * @param array $params project
 * @return ApiResponse
 */
function qs_membership_accept(array $params): ApiResponse {
    $project = null; $userId = null;
    if ($refusal = qs_membership_resolve($params, $project, $userId)) {
        return $refusal;
    }

    $error = null;
    $failure = null;
    $joinedRole = null;
    $written = qs_members_mutate($project, function (array &$m) use ($userId, &$error, &$joinedRole) {
        // Defensive: already a member (unreachable while the invariant holds —
        // invitations ∩ members = ∅). Prune any stale invitation and succeed.
        if (isset($m['members'][$userId])) {
            $joinedRole = $m['members'][$userId]['role'] ?? null;
            $error = 'already_member';
            if (isset($m['invitations'][$userId])) {
                unset($m['invitations'][$userId]);
                return true; // write the prune
            }
            return false; // nothing to write
        }

        $inv = $m['invitations'][$userId] ?? null;
        if (!is_array($inv) || (($inv['direction'] ?? 'invite') !== 'invite')) {
            $error = 'invitation.not_found';
            return false;
        }

        // ACCEPT-TIME RE-VALIDATION: authority is re-checked at
        // materialization, in-lock, against the CURRENT members block.
        $offeredRole = $inv['role'] ?? null;
        $inviter     = $inv['by'] ?? null;
        $inviterRole = is_string($inviter) ? ($m['members'][$inviter]['role'] ?? null) : null;
        if (!is_string($offeredRole) || $inviterRole === null || !canManageRole($inviterRole, $offeredRole)) {
            unset($m['invitations'][$userId]); // dead authority → the offer is void
            $error = 'invitation.void';
            return true; // write the prune
        }

        unset($m['invitations'][$userId]);
        $m['members'][$userId] = ['role' => $offeredRole];
        $joinedRole = $offeredRole;
        return true;
    }, $failure);

    // Uniform not-found: a nonexistent project ('missing'/'invalid_project')
    // answers exactly like "no invitation here" — no existence oracle.
    if ($failure === 'missing' || $failure === 'invalid_project' || $error === 'invitation.not_found') {
        return ApiResponse::create(404, 'invitation.not_found')
            ->withMessage(__admin('answers.membership.noInvitation'));
    }
    if ($error === 'invitation.void') {
        // Mirror prune is best-effort; the authority prune already committed.
        if (!qs_membership_cache_set($userId, $project, null)) {
            error_log("membership accept: void-prune mirror removal failed for '{$userId}' on '{$project}'");
        }
        return ApiResponse::create(409, 'invitation.void')
            ->withMessage(__admin('answers.membership.invitationVoid'));
    }
    if ($error === 'already_member') {
        return ApiResponse::create(200, 'operation.success')
            ->withMessage(__admin('answers.membership.alreadyMember'))
            ->withData([
                'project'        => $project,
                'role'           => $joinedRole,
                'joined'         => true,
                'already_member' => true,
            ]);
    }
    if ($written !== true) {
        return qs_membership_roster_failure($failure);
    }

    // Status mirror: the caller is now a real member.
    $mirror = qs_membership_mirror_entry('member', date('Y-m-d'));
    if (!qs_membership_cache_set($userId, $project, $mirror)) {
        error_log("membership accept: cache mirror write failed for '{$userId}' on '{$project}'");
    }

    qs_security_log(QS_SEC_MEMBERSHIP, ['action' => 'accepted_invitation', 'project' => $project], $userId);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.invitationAccepted'))
        ->withData([
            'project' => $project,
            'role'    => $joinedRole,
            'joined'  => true,
        ]);
}

/**
 * The consent model's "no": removes the caller's OWN pending invitation.
 *
 * Self-initiated → plain removal everywhere, NO tombstone; the inviter simply
 * sees the invitation gone from listMembers. Same uniform 404 as accept — a
 * nonexistent project is indistinguishable from "no invitation for you".
 *
 * @param array $params project
 * @return ApiResponse
 */
function qs_membership_decline(array $params): ApiResponse {
    $project = null; $userId = null;
    if ($refusal = qs_membership_resolve($params, $project, $userId)) {
        return $refusal;
    }

    $error = null;
    $failure = null;
    $written = qs_members_mutate($project, function (array &$m) use ($userId, &$error) {
        $inv = $m['invitations'][$userId] ?? null;
        if (!is_array($inv) || (($inv['direction'] ?? 'invite') !== 'invite')) {
            $error = 'invitation.not_found';
            return false;
        }
        unset($m['invitations'][$userId]);
        return true;
    }, $failure);

    if ($failure === 'missing' || $failure === 'invalid_project' || $error === 'invitation.not_found') {
        return ApiResponse::create(404, 'invitation.not_found')
            ->withMessage(__admin('answers.membership.noInvitation'));
    }
    if ($written !== true) {
        return qs_membership_roster_failure($failure);
    }

    // Mirror: plain removal — declining is the caller's own decision.
    if (!qs_membership_cache_set($userId, $project, null)) {
        error_log("membership decline: cache mirror removal failed for '{$userId}' on '{$project}'");
    }

    qs_security_log(QS_SEC_MEMBERSHIP, ['action' => 'declined_invitation', 'project' => $project], $userId);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.invitationDeclined'))
        ->withData([
            'project'  => $project,
            'declined' => true,
        ]);
}

/**
 * Self-service exit: removes the CALLER's own membership.
 *
 * Self-initiated → plain removal everywhere, NO tombstone. The owner cannot
 * leave — a project must never go ownerless (last-owner invariant):
 * transferOwnership first, or deleteProject. A uniform 404 keeps nonexistent
 * projects indistinguishable from "not a member".
 *
 * @param array $params project
 * @return ApiResponse
 */
function qs_membership_leave(array $params): ApiResponse {
    $project = null; $userId = null;
    if ($refusal = qs_membership_resolve($params, $project, $userId)) {
        return $refusal;
    }

    $error = null;
    $failure = null;
    $written = qs_members_mutate($project, function (array &$m) use ($userId, &$error) {
        $entry = $m['members'][$userId] ?? null;
        if (!is_array($entry)) {
            $error = 'member.not_found';
            return false;
        }
        if (isOwnerRole($entry['role'] ?? null)) {
            $error = 'member.owner_immutable';
            return false;
        }
        unset($m['members'][$userId]);
        return true;
    }, $failure);

    if ($failure === 'missing' || $failure === 'invalid_project' || $error === 'member.not_found') {
        return ApiResponse::create(404, 'member.not_found')
            ->withMessage(__admin('answers.common.notMember'));
    }
    if ($error === 'member.owner_immutable') {
        return ApiResponse::create(400, 'member.owner_immutable')
            ->withMessage(__admin('answers.membership.ownerCannotLeave'));
    }
    if ($written !== true) {
        return qs_membership_roster_failure($failure);
    }

    // Mirror: plain removal — leaving is the caller's own decision.
    if (!qs_membership_cache_set($userId, $project, null)) {
        error_log("membership leave: cache mirror removal failed for '{$userId}' on '{$project}'");
    }

    qs_security_log(QS_SEC_MEMBERSHIP, ['action' => 'left_project', 'project' => $project], $userId);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.leftProject'))
        ->withData([
            'project' => $project,
            'left'    => true,
        ]);
}

/**
 * Clear a notice from the CALLER's own `projects` cache — the "OK, seen it" for
 * the notices the inbox surfaces. A terminal notice (refused | removed |
 * deleted) is the whole entry, and goes. The approved notice and the role notice
 * are marks on a live member entry, and can wait side by side: the mark goes, the
 * approved one with the role it names, and the membership stays exactly as it was.
 *
 * `notice` (optional) names the one to clear: refused, removed, deleted,
 * approved or role_changed. Without it, every notice the project holds for the
 * caller goes. Naming one the project does not hold answers 404.
 *
 * LIVE states are never dismissable: a membership is ended by leaving the
 * project, a pending invitation by declining it. So a member entry without a
 * mark, and every pending entry, is refused, and no dismissal can end one.
 *
 * Pure cache operation: no members.json involved (for a 'deleted' notice the
 * project — and its members.json — no longer exists; that is the point). The
 * project id is shape-checked only, never existence-checked.
 *
 * @param array $params project, notice (optional)
 * @return ApiResponse
 */
function qs_membership_dismiss_notice(array $params): ApiResponse {
    $project = null; $userId = null;
    if ($refusal = qs_membership_resolve($params, $project, $userId)) {
        return $refusal;
    }
    $kind = $params['notice'] ?? null;
    $kinds = array_merge(QS_MEMBERSHIP_NOTICES, [QS_MEMBERSHIP_APPROVED, QS_MEMBERSHIP_ROLE_CHANGED]);
    if ($kind !== null && (!is_string($kind) || !in_array($kind, $kinds, true))) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage(__admin('answers.membership.noticeKinds', ['kinds' => implode(', ', $kinds)]))
            ->withErrors(['notice' => __admin('answers.membership.unknownNotice')]);
    }

    $error = null;
    $status = null;
    $cleared = [];
    $written = qs_users_mutate(function (array &$cfg) use ($userId, $project, $kind, &$error, &$status, &$cleared) {
        $entry = $cfg['users'][$userId]['projects'][$project] ?? null;
        if (!is_array($entry)) {
            $error = 'notice.not_found';
            return false;
        }
        $status = $entry['status'] ?? 'member';
        if (in_array($status, QS_MEMBERSHIP_NOTICES, true)) {
            if ($kind !== null && $kind !== $status) {
                $error = 'notice.not_found';
                return false;
            }
            unset($cfg['users'][$userId]['projects'][$project]);
            $cleared = [$status];
            return true;
        }
        // A member entry's marks: each notice kind and the fields that hold it.
        $marks = [];
        if (qs_membership_has_approved_notice($entry)) {
            $marks[QS_MEMBERSHIP_APPROVED] = ['notice', 'approved_role'];
        }
        if (qs_membership_role_change($entry) !== null) {
            $marks[QS_MEMBERSHIP_ROLE_CHANGED] = ['role_change'];
        }
        if ($marks === []) {
            $error = 'notice.not_dismissable';
            return false;
        }
        if ($kind !== null) {
            if (!isset($marks[$kind])) {
                $error = 'notice.not_found';
                return false;
            }
            $marks = [$kind => $marks[$kind]];
        }
        foreach (array_merge(...array_values($marks)) as $field) {
            unset($cfg['users'][$userId]['projects'][$project][$field]);
        }
        $cleared = array_keys($marks);
        return true;
    });

    if ($error === 'notice.not_found') {
        return ApiResponse::create(404, 'notice.not_found')
            ->withMessage(__admin('answers.membership.noNotice'));
    }
    if ($error === 'notice.not_dismissable') {
        return ApiResponse::create(400, 'notice.not_dismissable')
            ->withMessage(__admin('answers.membership.notDismissable'))
            ->withData(['status' => $status]);
    }
    if ($written !== true) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage(__admin('answers.membership.dismissalNotSaved'));
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.noticeDismissed'))
        ->withData([
            'project'   => $project,
            'dismissed' => true,
            'notices'   => $cleared,
        ]);
}

/**
 * The self-service "knock": an authenticated non-member asks to join a project.
 *
 * The ask lands in the project's members.json `invitations` block as
 * `direction:'request'` with `by` = the caller (self-authored) — structurally
 * unable to grant anything until it is approved (approveJoinRequest, category
 * project.members). The note is MANDATORY: a request always carries its
 * reason. The requested role is FIXED at the lowest (joinRequestRole()):
 * petitioners don't set terms — the note says what they want, approval
 * materializes that role unless it names another, and changeMemberRole handles
 * upgrades.
 *
 * Enumeration posture (by join_policy):
 *   closed  → 404 join.unavailable, IDENTICAL to a nonexistent project
 *             (no existence oracle).
 *   open    → 201; the owner OPTED into knockability-by-id. The
 *             caller's inbox shows the PROJECT ID, never the
 *             project's name — a knock may confirm existence, not the
 *             name.
 * The project is the id as typed, with or without a leading `#`.
 * Self-knowledge is never an oracle: already-member → 409; my own pending
 * invite/request → 409. A SPONSORED proposal about the caller is NOT
 * self-knowledge (they were never engaged): it is treated as absent — uniform
 * 404 where the lane is closed, and the caller's own explicit ask OVERWRITES it
 * where the lane is open (their consent supersedes the sponsor's vouch).
 *
 * Re-request gate: while a `refused` or `removed` tombstone for this project
 * stands in the caller's own cache, a new request is refused (409
 * request.notice_pending) until it is dismissed — an acknowledgment gate,
 * reading only the caller's own data.
 *
 * @param array $params project, note
 * @return ApiResponse
 */
function qs_membership_request_join(array $params): ApiResponse {
    $project = qs_project_id_from_input((string)($params['project'] ?? ''));
    // Refuse an unstorable note HERE, naming the field, rather than letting it
    // reach the roster writer (which refuses it too, as a backstop).
    if (qs_note_encoding_invalid($params['note'] ?? null)) {
        return ApiResponse::create(400, 'validation.unencodable')
            ->withMessage(__admin('answers.membership.noteNotUtf8'))
            ->withErrors(['note' => __admin('answers.membership.mustBeUtf8')]);
    }
    $note = qs_clean_note($params['note'] ?? null);

    if ($project === '' || $note === null) {
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage(__admin('answers.membership.requestFieldsRequired'))
            ->withErrors([
                'project' => $project === '' ? __admin('answers.common.requiredField') : null,
                'note'    => $note === null ? __admin('answers.common.requiredField') : null,
            ]);
    }
    // The project-name shape check — the value becomes a directory selector downstream.
    if (!is_valid_project_name($project)) {
        return ApiResponse::create(400, 'project.invalid')
            ->withMessage(__admin('answers.common.invalidProject'));
    }

    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }

    // Acknowledgment gate (own cache only — no oracle): a standing refused/
    // removed tombstone for this project must be dismissed before re-asking.
    $ownEntry = qs_user_record($userId)['projects'][$project] ?? null;
    $ownStatus = is_array($ownEntry) ? ($ownEntry['status'] ?? 'member') : null;
    if ($ownStatus === 'refused' || $ownStatus === 'removed') {
        return ApiResponse::create(409, 'request.notice_pending')
            ->withMessage(__admin('answers.membership.noticeWaiting'));
    }

    $today = date('Y-m-d');
    $error = null;
    $failure = null;
    $written = qs_members_mutate($project, function (array &$m) use ($userId, $note, $today, &$error) {
        // Self-knowledge branches (each reveals only what the caller's own
        // membership/inbox already shows).
        if (isset($m['members'][$userId])) {
            $error = 'member.already_exists';
            return false;
        }
        $inv = $m['invitations'][$userId] ?? null;
        if (is_array($inv)) {
            $direction = $inv['direction'] ?? 'invite';
            if ($direction === 'invite') {
                $error = 'invitation.already_pending';
                return false;
            }
            if (($inv['by'] ?? null) === $userId) {
                $error = 'request.already_pending';
                return false;
            }
            // Sponsored proposal about the caller: NOT self-knowledge — fall
            // through to the lane gate as if absent; an explicit self-ask
            // overwrites it where the lane is open.
        }

        // The lane gate (in-lock — a concurrent setJoinPolicy cannot be outrun).
        $policy = $m['join_policy'] ?? 'closed';
        if ($policy !== 'open') {
            $error = 'unavailable';
            return false;
        }

        if (!isset($m['invitations']) || !is_array($m['invitations'])) {
            $m['invitations'] = [];
        }
        $m['invitations'][$userId] = [
            'role'      => joinRequestRole(),
            'direction' => 'request',
            'by'        => $userId,
            'at'        => $today,
            'note'      => $note,
        ];
        return true;
    }, $failure);

    // Uniform not-found: a nonexistent project answers EXACTLY like a
    // project whose request lane is closed — no existence oracle.
    if ($failure === 'missing' || $failure === 'invalid_project' || $error === 'unavailable') {
        return ApiResponse::create(404, 'join.unavailable')
            ->withMessage(__admin('answers.membership.joinUnavailable'));
    }
    if ($error === 'member.already_exists') {
        return ApiResponse::create(409, 'member.already_exists')
            ->withMessage(__admin('answers.membership.alreadyMember'));
    }
    if ($error === 'invitation.already_pending') {
        return ApiResponse::create(409, 'invitation.already_pending')
            ->withMessage(__admin('answers.membership.invitationWaiting'));
    }
    if ($error === 'request.already_pending') {
        return ApiResponse::create(409, 'request.already_pending')
            ->withMessage(__admin('answers.membership.requestWaiting'));
    }
    if ($written !== true) {
        return qs_membership_roster_failure($failure);
    }

    // Status mirror (secondary write, silent-failure by ruling). No name: the
    // inbox shows the id the requester typed.
    $mirror = qs_membership_mirror_entry('pending_request', $today);
    if (!qs_membership_cache_set($userId, $project, $mirror)) {
        error_log("membership request: cache mirror write failed for '{$userId}' on '{$project}'");
    }

    return ApiResponse::create(201, 'resource.created')
        ->withMessage(__admin('answers.membership.requestSent'))
        ->withData([
            'project'   => $project,
            'role'      => joinRequestRole(),
            'requested' => true,
            'at'        => $today,
        ]);
}

/**
 * Withdraw a `direction:'request'` entry the CALLER AUTHORED (`by` = caller).
 *
 * Without user_id it targets the caller's own join request; with user_id it
 * targets a proposal the caller sponsored (proposeMember). Self-initiated →
 * plain removal everywhere, NO tombstone.
 *
 * Privacy: the `by === caller` rule doubles as the containment gate — a user
 * probing for a sponsored proposal ABOUT them (by != them, never engaged) gets
 * the same uniform 404 as "nothing there", and a nonexistent project is
 * indistinguishable from "no request of yours".
 *
 * @param array $params project, user_id (optional)
 * @return ApiResponse
 */
function qs_membership_withdraw_request(array $params): ApiResponse {
    $project = null; $userId = null;
    if ($refusal = qs_membership_resolve($params, $project, $userId)) {
        return $refusal;
    }

    $targetId = trim((string)($params['user_id'] ?? ''));
    if ($targetId === '') {
        $targetId = $userId; // my own join request
    }

    $error = null;
    $failure = null;
    $written = qs_members_mutate($project, function (array &$m) use ($userId, $targetId, &$error) {
        $inv = $m['invitations'][$targetId] ?? null;
        if (!is_array($inv)
            || (($inv['direction'] ?? 'invite') !== 'request')
            || (($inv['by'] ?? null) !== $userId)) {
            $error = 'request.not_found';
            return false;
        }
        unset($m['invitations'][$targetId]);
        return true;
    }, $failure);

    if ($failure === 'missing' || $failure === 'invalid_project' || $error === 'request.not_found') {
        return ApiResponse::create(404, 'request.not_found')
            ->withMessage(__admin('answers.membership.noRequest'));
    }
    if ($written !== true) {
        return qs_membership_roster_failure($failure);
    }

    // Mirror: my own request had a pending_request entry in MY cache — plain
    // removal (self-initiated). A sponsored proposal never engaged its target:
    // no cache entry exists anywhere, nothing to touch.
    if ($targetId === $userId) {
        if (!qs_membership_cache_set($userId, $project, null)) {
            error_log("membership withdraw: cache mirror removal failed for '{$userId}' on '{$project}'");
        }
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.requestWithdrawn'))
        ->withData([
            'project'   => $project,
            'user_id'   => $targetId,
            'withdrawn' => true,
        ]);
}

/**
 * The sponsor's view of their OWN outgoing proposals (proposeMember).
 *
 * For each project the caller is a MEMBER of: the pending direction:'request'
 * entries the caller authored about someone else ('pending_validation'), plus
 * the proposals already approved into a real invitation that
 * still awaits the person's answer ('awaiting_answer' — sponsor kept as
 * attribution). A proposal that is neither listed as pending nor as awaiting was
 * adjudicated (denied, or answered by the person) — refusal reasons are NOT
 * delivered to sponsors.
 *
 * Read-only: scans ONLY projects where the caller's membership is REAL
 * (getUserProjectIds — authority-checked), reading each project's members.json
 * directly. No cache writes (proposals are mirrored nowhere by design).
 *
 * PRIVACY: proposed users are {user_id, name} public references — the PRIVATE
 * username never appears. Project names are read from each project: the caller is a member
 * of every project listed, so the display name is theirs to see.
 *
 * @return ApiResponse proposals[] + proposal_count
 */
function qs_membership_list_proposals(): ApiResponse {
    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }

    $proposals = [];

    foreach (getUserProjectIds($userId) as $projectId) {
        $authority = loadProjectMembers($projectId);
        foreach (($authority['invitations'] ?? []) as $targetId => $inv) {
            if (!is_array($inv)) {
                continue;
            }
            $targetId = (string)$targetId;
            if ($targetId === $userId) {
                continue; // my own ask is the inbox's business, never a proposal
            }
            $direction = $inv['direction'] ?? 'invite';

            if ($direction === 'request' && (($inv['by'] ?? null) === $userId)) {
                $status = 'pending_validation'; // awaiting approve/denyJoinRequest
            } elseif ($direction === 'invite' && (($inv['sponsor'] ?? null) === $userId)) {
                $status = 'awaiting_answer'; // approved → invitation, person hasn't answered
            } else {
                continue;
            }

            $row = [
                'project'      => $projectId,
                'project_name' => qs_project_display_name($projectId),
                'user'         => $targetId,
                'role'         => $inv['role'] ?? null,
                'status'       => $status,
                'at'           => $inv['at'] ?? null,
            ];
            if (isset($inv['note']) && is_string($inv['note']) && $inv['note'] !== '') {
                $row['note'] = $inv['note'];
            }
            $proposals[] = $row;
        }
    }

    // Everybody proposed is asked about at once, then each user id gives way to
    // the person's reference.
    qs_person_names(array_column($proposals, 'user'));
    foreach ($proposals as $i => $row) {
        $proposals[$i]['user'] = qs_person_ref($row['user']);
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.membership.proposalsListed'))
        ->withData([
            'proposals'      => $proposals,
            'proposal_count' => count($proposals),
        ]);
}
