<?php
/**
 * Account self-service — the caller's own login, their own footprint.
 *
 * NOT commands. The command surface is a CLI for DEVELOPING A PROJECT; managing
 * the account you sign in with is not project development, so it lives here and
 * is served by /admin/self.
 *
 * Four operations: changing the password, deleting the account, and reading the
 * account's space usage and its permissions. The check before they run is that
 * the caller is authenticated, which qs_admin_json_boot() establishes; every
 * other check is inside the function body.
 *
 * The two credential operations carry their own defences, in the function body:
 * the login backoff (qs_login_throttle_*) and the current-password re-check, so a
 * stolen session token cannot change a password or delete an account on its own.
 *
 * Must be required AFTER init.php — it depends on SECURE_FOLDER_PATH.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
// Account self-service is served from /admin/self and never touches the command
// dispatcher, so nothing else would record these acts. See securityLog.php.
require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';
// Every answer here is said in the panel's words (answers.account), in the
// language of the panel that asked (qs_admin_json_boot()).
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

/**
 * Change the authenticated caller's password.
 *
 * Requires the CURRENT password — a stolen access token alone must not be
 * enough to take the account over — and is throttled per user with the login
 * backoff. It does answer a wrong current password as such, so whoever holds a
 * session can test password guesses here, but only at the login throttle's rate
 * and on the account's own count: five failures lock its sign-in too.
 *
 * On success every OTHER session family of the user is revoked (containment: a
 * password change is the "I suspect theft" action); the session performing the
 * change survives.
 *
 * @param array $params current_password, new_password
 * @return ApiResponse
 */
function qs_account_change_password(array $params): ApiResponse {
    $current = (string)($params['current_password'] ?? '');
    $new = (string)($params['new_password'] ?? '');
    if ($current === '' || $new === '') {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage(__admin('answers.account.passwordFieldsRequired'))
            ->withData(['required' => ['current_password', 'new_password']]);
    }

    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }
    $user = qs_user_record($userId);
    if ($user === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }

    $hash = $user['password_hash'] ?? null;
    if (!is_string($hash) || $hash === '') {
        return ApiResponse::create(400, 'auth.externally_managed')
            ->withMessage(__admin('answers.account.externallyManaged'));
    }

    $minLength = qs_registration_config()['min_password_length'];
    if (mb_strlen($new) < $minLength) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage(__admin('answers.account.passwordTooShort'))
            ->withErrors(['new_password' => __admin('answers.account.minimumLength', ['length' => $minLength])])
            ->withData(['min_length' => $minLength]);
    }

    // Same brute-force backoff as login, keyed on the same credential target:
    // admitted and counted before the check, cleared by a success. The refusal
    // that starts a wait carries it, as the next attempt's 429 would.
    $throttleKey = is_string($user['username'] ?? null) && $user['username'] !== '' ? $user['username'] : $userId;
    $wait = qs_login_throttle_admit($throttleKey, $starts);
    if ($wait > 0) {
        return ApiResponse::create(429, 'auth.throttled')
            ->withMessage(__admin('answers.account.tooManyAttempts'))
            ->withData(['retry_after' => $wait]);
    }

    if (!password_verify($current, $hash)) {
        $refusal = ApiResponse::create(401, 'auth.invalid_credentials')
            ->withMessage(__admin('answers.account.currentPasswordWrong'));
        return $starts > 0 ? $refusal->withData(['retry_after' => $starts]) : $refusal;
    }
    qs_login_throttle_clear($throttleKey);

    $newHash = qs_password_hash($new);
    $written = qs_users_mutate(function (array &$cfg) use ($userId, $newHash) {
        if (!isset($cfg['users'][$userId])) {
            return false;
        }
        $cfg['users'][$userId]['password_hash'] = $newHash;
        return true;
    });
    if ($written !== true) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage(__admin('answers.account.passwordNotSaved'));
    }

    // Containment: bump the generation so every session of this user stops
    // being accepted, then re-stamp THIS one so the caller stays signed in.
    $generation = qs_user_bump_generation($userId);
    if ($generation === null) {
        // The password IS changed; only the containment step failed. Say so
        // rather than reporting a clean success the user would misread.
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage(__admin('answers.account.sessionsNotEnded'));
    }
    qs_session_restamp($generation);

    qs_security_log(QS_SEC_PASSWORD_CHANGED, ['other_sessions_ended' => true], $userId);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.account.passwordChanged'))
        ->withData(['other_sessions_ended' => true]);
}

/**
 * Permanently delete the authenticated caller's own account.
 *
 * There is no admin lane: QuickSite has no global tier — every authority is
 * per-project — so no principal is entitled to delete someone else's account.
 * Per-project eviction is the removeMember command; the operator lane is
 * users.php itself. This acts ONLY on the caller's own account.
 *
 * Requires the current password (a stolen access token must not be enough to
 * erase an account) on the same throttle as login, plus an explicit confirm.
 *
 * AND THE USERNAME, typed by the owner and checked HERE. It is the deletion's
 * typed confirmation — the one string only the owner has in mind — and the page
 * no longer holds it (My account never shows the private username), so the page
 * cannot check it and the server does. It is checked together with the password
 * and a wrong one of either is refused identically, after the bcrypt has run:
 * this endpoint never says which half was wrong, so it cannot confirm a password
 * guess for someone who holds a session but not the username. That is a
 * property of this endpoint only — the password change above answers a wrong
 * current password as such, on the same throttle. Both count against the login
 * throttle, keyed on the account itself.
 *
 * SOLE OWNERSHIP IS REFUSED. Deleting a project's only owner leaves it
 * unownable AND undeletable forever: transferOwnership requires the caller to
 * BE the in-lock owner, and project.delete / project.ownership are owner-only,
 * so no surviving member can ever satisfy the gate again. The caller must
 * transferOwnership or deleteProject first — each keeping its own confirm and
 * its own cascade rather than hiding N site deletions behind one call.
 *
 * Cascade order is safety-ordered: refuse on sole ownership -> clear the
 * members.json footprint -> delete the users.php record -> revoke every
 * session family. The authority record dies only once the footprint is clean,
 * and a cascade failure aborts BEFORE the account is touched.
 *
 * @param array $params current_password, username, confirm
 * @return ApiResponse
 */
function qs_account_delete(array $params): ApiResponse {
    $current = (string)($params['current_password'] ?? '');
    $typed   = strtolower(trim((string)($params['username'] ?? '')));
    $confirm = filter_var($params['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $missing = [];
    if ($current === '') {
        $missing['current_password'] = __admin('answers.common.requiredField');
    }
    if ($typed === '') {
        $missing['username'] = __admin('answers.common.requiredField');
    }
    if ($missing !== []) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage(__admin('answers.account.deleteFieldsRequired'))
            ->withErrors($missing);
    }
    if (!$confirm) {
        return ApiResponse::create(400, 'validation.confirmation_required')
            ->withMessage(__admin('answers.account.deletionNotConfirmed'))
            ->withErrors(['confirm' => __admin('answers.account.setConfirm')])
            ->withData(['warning' => __admin('answers.account.deletionWarning')]);
    }

    $userId = qs_caller_id();
    if ($userId === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }
    $user = qs_user_record($userId);
    if ($user === null) {
        return ApiResponse::create(401, 'auth.required')
            ->withMessage(__admin('answers.common.authRequired'));
    }

    // Externally-managed accounts (password_hash null) cannot re-authenticate;
    // their embedding platform owns their lifecycle. Same refusal as the
    // password change.
    $hash = $user['password_hash'] ?? null;
    if (!is_string($hash) || $hash === '') {
        return ApiResponse::create(400, 'auth.externally_managed')
            ->withMessage(__admin('answers.account.externallyManaged'));
    }

    // Same brute-force backoff as login / the password change, keyed the same way:
    // admitted and counted before the check, cleared by a success. The refusal
    // that starts a wait carries it, decided at admission: the same for a wrong
    // password and a wrong username.
    $throttleKey = is_string($user['username'] ?? null) && $user['username'] !== '' ? $user['username'] : $userId;
    $wait = qs_login_throttle_admit($throttleKey, $starts);
    if ($wait > 0) {
        return ApiResponse::create(429, 'auth.throttled')
            ->withMessage(__admin('answers.account.tooManyAttempts'))
            ->withData(['retry_after' => $wait]);
    }
    // Both halves are evaluated before either decides, and answered as one (see
    // the docblock). An account without a username has nothing to type, so it
    // can never match — it fails closed rather than skipping the check.
    $passwordOk = password_verify($current, $hash);
    $stored     = strtolower(trim((string)($user['username'] ?? '')));
    $usernameOk = $stored !== '' && hash_equals($stored, $typed);
    if (!$passwordOk || !$usernameOk) {
        $refusal = ApiResponse::create(401, 'auth.invalid_credentials')
            ->withMessage(__admin('answers.account.credentialsWrong'));
        return $starts > 0 ? $refusal->withData(['retry_after' => $starts]) : $refusal;
    }
    qs_login_throttle_clear($throttleKey);

    // ---------------------------------------------------------------- scan
    // One pass over every project: what do I own, and where am I listed?
    $owned   = [];
    $touch   = []; // project ids carrying a members/invitation entry keyed by me
    foreach (glob(SECURE_FOLDER_PATH . '/projects/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $projectId = basename($dir);
        $m = loadProjectMembers($projectId);
        if (($m['owner'] ?? null) === $userId) {
            $owned[] = [
                'project'      => $projectId,
                'name'         => qs_project_display_name($projectId),
                'member_count' => count($m['members'] ?? []),
            ];
            continue; // an owned project is a blocker, not a cascade target
        }
        if (isset($m['members'][$userId]) || isset($m['invitations'][$userId])) {
            $touch[] = $projectId;
        }
    }

    // Sole ownership blocks the deletion — see above for why orphaning is not
    // survivable. The caller owns these, so naming them leaks nothing.
    if (!empty($owned)) {
        return ApiResponse::create(409, 'account.sole_owner')
            ->withMessage(__adminCount('answers.account.stillOwner', count($owned)))
            ->withData([
                'owned_projects' => $owned,
                'hint'           => __admin('answers.account.stillOwnerHint'),
            ]);
    }

    // ------------------------------------------------------------- cascade
    // Remove every members.json entry KEYED BY my user id — my membership, an
    // invitation addressed to me, my own join request, and a proposal someone
    // filed about me. What is deliberately NOT touched: `by` / `sponsor`
    // references to me inside entries about OTHER people — deleting those
    // would destroy a third party's pending invitation. Those references
    // degrade to {user_id, name:null} via qs_public_user_ref, and the shipped
    // accept/approve-time re-validation voids anything that depended on my
    // standing.
    //
    // A cascade failure ABORTS before the account record is touched: a
    // half-deleted state (record gone, membership left behind) is worse than
    // a clean refusal the caller can retry.
    $memberships = 0;
    $invitations = 0;
    foreach ($touch as $projectId) {
        $removedMember = false;
        $removedInvite = false;
        $failure = null;
        $written = qs_members_mutate($projectId, function (array &$m) use ($userId, &$removedMember, &$removedInvite) {
            if (isset($m['members'][$userId])) {
                unset($m['members'][$userId]);
                $removedMember = true;
            }
            if (isset($m['invitations'][$userId])) {
                unset($m['invitations'][$userId]);
                $removedInvite = true;
            }
            return ($removedMember || $removedInvite) ? true : false;
        }, $failure);

        if ($written !== true) {
            if ($failure === null) {
                continue; // nothing to remove after all (raced) — not an error
            }
            error_log("account delete: cascade aborted on '{$projectId}' for '{$userId}' — {$failure}");
            return ApiResponse::create(500, 'members.integrity')
                ->withMessage(__admin('answers.account.detachFailed'))
                ->withData(['project' => $projectId, 'reason' => $failure]);
        }
        if ($removedMember) { $memberships++; }
        if ($removedInvite) { $invitations++; }
    }

    // ------------------------------------------------------------- the record
    // Footprint is clean; drop the identity. The users.php `projects` status
    // mirror (including any tombstones) dies with the record, and in the same
    // write the account leaves every other account's contact list
    // (contacts.php): a list that is never checked against the accounts when
    // it is read stays true because the one way an account goes takes it out.
    $deleted = qs_users_mutate(function (array &$cfg) use ($userId) {
        if (!isset($cfg['users'][$userId])) {
            return false;
        }
        unset($cfg['users'][$userId]);
        foreach ($cfg['users'] as $otherId => $other) {
            if (is_array($other) && is_array($other['contacts'] ?? null) && array_key_exists($userId, $other['contacts'])) {
                unset($cfg['users'][$otherId]['contacts'][$userId]);
            }
        }
        return true;
    });
    if ($deleted !== true) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage(__admin('answers.account.recordNotDeleted'));
    }

    // Every session of this account is already dead: the record is gone, so no
    // session resolves to a user any more (the panel must not keep rendering
    // pages for a deleted account). This one is destroyed outright so the
    // browser is not left holding a cookie for a session that cannot work.
    // Written before the session is destroyed. The account record is already
    // gone, so this entry is the only remaining trace that it ever existed —
    // which is exactly why it is worth writing.
    qs_security_log(QS_SEC_ACCOUNT_DELETED, [
        'memberships_removed' => $memberships,
        'invitations_removed' => $invitations,
    ], $userId);

    qs_session_destroy();

    return ApiResponse::create(200, 'resource.deleted')
        ->withMessage(__admin('answers.account.deleted'))
        ->withData([
            'deleted'              => true,
            'memberships_removed'  => $memberships,
            'invitations_removed'  => $invitations,
            'sessions_ended'       => true,
        ]);
}

/**
 * Disk footprint of the projects the CALLER OWNS.
 *
 * Answers "how much space do my projects use", aggregated across every project
 * where the caller's role is `owner`, plus a per-project breakdown.
 *
 * The OUTPUT is what is filtered: ownership is resolved per project from the
 * authoritative members.json, so the response can only ever describe projects
 * the caller owns. A caller who owns nothing gets an empty, zeroed report —
 * never a hint that other projects exist. This is deliberately NOT an
 * installation-wide enumeration; no project the caller has no relationship with
 * is named, counted, or implied.
 *
 * Sizes come from a short-lived shared cache (see spaceUsage.php). The project
 * SET is never cached, so ownership changes land immediately; only byte counts
 * can age, and `refresh=true` forces a re-walk.
 *
 * @param array $params refresh (optional)
 * @return ApiResponse
 */
function qs_account_space_usage(array $params): ApiResponse {
    require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
    require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';   // qs_quota_config

    $params  = array_merge($_GET, $params);
    $refresh = filter_var($params['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);

    // No resolvable caller → empty report, fail-closed. Mirrors listProjects.
    $userId = (string) qs_caller_id();

    $owned = $userId !== '' ? qs_owned_projects($userId) : [];

    // A deleted project must not leave a measurement behind until its TTL lapses.
    qs_prune_space_cache();

    $projects   = [];
    $totContent = 0;
    $totBackups = 0;
    $totExports = 0;
    $totBuilds  = 0;
    $anyStale   = false;

    foreach ($owned as $project) {
        $space = qs_project_space($project, $refresh);

        $totContent += (int)$space['content'];
        $totBackups += (int)$space['backups']['size'];
        $totExports += (int)$space['exports']['size'];
        $totBuilds  += (int)$space['builds']['size'];
        if (!empty($space['cached'])) {
            $anyStale = true;
        }

        $projects[] = [
            'project'        => $project,
            'name'           => qs_project_display_name($project),
            'total'          => (int)$space['total'],
            'total_formatted'=> qs_format_size((int)$space['total']),
            'content'        => (int)$space['content'],
            'backups'        => [
                'size'           => (int)$space['backups']['size'],
                'size_formatted' => qs_format_size((int)$space['backups']['size']),
                'count'          => (int)$space['backups']['count'],
            ],
            'exports'        => [
                'size'           => (int)$space['exports']['size'],
                'size_formatted' => qs_format_size((int)$space['exports']['size']),
                'count'          => (int)$space['exports']['count'],
            ],
            'builds'         => [
                'size'           => (int)$space['builds']['size'],
                'size_formatted' => qs_format_size((int)$space['builds']['size']),
            ],
            'measured_at'    => (int)$space['measured_at'],
        ];
    }

    // Largest first — the point of the panel is "what is eating my space".
    usort($projects, fn($a, $b) => $b['total'] <=> $a['total']);

    // Personal snippets live outside every project; they are this account's bytes
    // and count in its total — the same figure the quota reads (qs_quota_usage).
    $totSnippets = qs_personal_snippets_space($userId);

    $grand = $totContent + $totBackups + $totExports + $totBuilds + $totSnippets;

    // Same ceiling qs_quota_check_storage enforces, read from the same config, so
    // the figure on the dashboard and the number in a refusal cannot disagree.
    $quotaLimit = (int) (qs_quota_config()['max_total_bytes'] ?? 0);
    $quotaFree  = $quotaLimit > 0 ? max(0, $quotaLimit - $grand) : 0;

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.account.spaceUsageRetrieved'))
        ->withData([
            'total' => [
                'size'           => $grand,
                'size_formatted' => qs_format_size($grand),
            ],
            // One entry per segment of My total space's stacked bar on the
            // dashboard, each with its size and that size as read.
            'by_category' => [
                'content' => ['size' => $totContent, 'size_formatted' => qs_format_size($totContent)],
                'backups' => ['size' => $totBackups, 'size_formatted' => qs_format_size($totBackups)],
                'builds'  => ['size' => $totBuilds,  'size_formatted' => qs_format_size($totBuilds)],
                'exports' => ['size' => $totExports, 'size_formatted' => qs_format_size($totExports)],
                'snippets' => ['size' => $totSnippets, 'size_formatted' => qs_format_size($totSnippets)],
            ],
            // The ceiling this account is measured against, and what is left of
            // it. `configured` is false on an install with no quota.php — the
            // default — where there is no remaining figure to state at all, and
            // the dashboard hides the row rather than inventing one.
            'quota' => [
                'configured'      => $quotaLimit > 0,
                'limit'           => $quotaLimit,
                'limit_formatted' => $quotaLimit > 0 ? qs_format_size($quotaLimit) : null,
                'free'            => $quotaFree,
                'free_formatted'  => $quotaLimit > 0 ? qs_format_size($quotaFree) : null,
                'over'            => $quotaLimit > 0 && $grand > $quotaLimit,
            ],
            'projects'      => $projects,
            'project_count' => count($projects),
            'cache'         => [
                'ttl'      => QS_SPACE_CACHE_TTL,
                'from_cache' => $anyStale,
                'refreshed'  => $refresh,
            ],
        ]);
}

/**
 * The caller's effective role and the commands it grants.
 *
 * The panel filters its own chrome with this — every `data-requires-command`
 * element and every `canRun()` gate reads the list this returns.
 *
 * The caller is already resolved by the shared gate, so unlike the command this
 * replaces there is no second bearer-token validation here: the gate exits 401
 * before this runs, which is the same refusal one step earlier.
 *
 * @param string $userId The authenticated caller's user id (from qs_admin_json_boot)
 * @return ApiResponse
 */
function qs_account_permissions(string $userId): ApiResponse {
    // Role + commands for the user's selected project.
    $permissions = getTokenPermissions($userId);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.account.permissionsRetrieved'))
        ->withData([
            'token_name'    => qs_public_user_ref($userId)['name'] ?? __admin('nav.unknownUser'),
            'role'          => $permissions['role'],
            'commands'      => $permissions['commands'],
            'command_count' => count($permissions['commands']),
        ]);
}

/**
 * Whether the account holds a password of its own: users.php `password_hash`,
 * a non-empty string. An externally-managed account holds none, and neither
 * the password change nor the deletion above can run for it.
 *
 * It is what the Account page asks before it draws those two forms, so that
 * no template holds a hash.
 *
 * @param string $userId The account's id; an id no account has holds no password
 * @return bool
 */
function qs_account_has_password(string $userId): bool {
    $hash = qs_user_record($userId)['password_hash'] ?? null;
    return is_string($hash) && $hash !== '';
}
