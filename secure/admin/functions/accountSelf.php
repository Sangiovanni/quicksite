<?php
/**
 * The account's own footprint and permissions, for the panel.
 *
 * NOT commands. The command surface is a CLI for DEVELOPING A PROJECT; what is
 * about the account you sign in with is not project development, so it lives
 * here and is served by /admin/self.
 *
 * Two readings: the account's space usage and its permissions. The check before
 * they run is that the caller is recognized, which qs_admin_json_boot()
 * establishes. Changing a password and deleting an account are operations of
 * the user interface, answered at the account door.
 *
 * Must be required AFTER init.php — it depends on SECURE_FOLDER_PATH.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
// Every answer here is said in the panel's words (answers.account), in the
// language of the panel that asked (qs_admin_json_boot()).
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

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
 * The caller's name, their role in the project they edit, and every command they may run there.
 *
 * The panel filters its own chrome with this — every `data-requires-command`
 * element and every `canRun()` gate reads the list this returns. The list is the
 * user interface's answer (qs_caller_allowed()), in the project the panel edits;
 * the role is the roster's word, for display alone.
 *
 * The caller is already resolved by the shared gate: it exits 401 before this runs.
 *
 * @param string $userId The authenticated caller's user id (from qs_admin_json_boot)
 * @return ApiResponse
 */
function qs_account_permissions(string $userId): ApiResponse {
    $project = resolveDefaultProject($userId);
    $commands = qs_caller_allowed(getAllCommands(), $project);
    sort($commands);

    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.account.permissionsRetrieved'))
        ->withData([
            'token_name'    => qs_person_ref($userId)['name'] ?? __admin('nav.unknownUser'),
            'role'          => $project === null ? null : getUserRoleForProject($userId, $project),
            'commands'      => $commands,
            'command_count' => count($commands),
        ]);
}
