<?php
require_once __DIR__ . '/utilsManagement.php'; // qs_json_write
/**
 * Owner space usage — per-project disk measurement + a TTL cache.
 *
 * Backs GET /admin/api/space-usage (qs_owner_space_report()): "how much disk do the
 * projects I OWN consume", so an owner sees their whole footprint without the
 * report ever naming a project they have no relationship with.
 *
 * ── Two rules make the cache safe ────────────────────────────────────────────
 *
 * 1. **The project SET is never cached.** `qs_owned_projects()` is asked on
 *    every call. Resolving the set costs a small read; only the
 *    recursive directory walk is expensive, and only that is cached. So creating,
 *    deleting, importing or transferring a project is reflected IMMEDIATELY, and a
 *    stale entry can only ever make a byte count slightly old — never show you a
 *    project you no longer own, nor hide one you just gained.
 *
 * 2. **Entries are keyed by PROJECT, not by user.** A project's size is the same
 *    number for everyone, so one shared entry serves whoever asks
 *    (maximal hit rate, no per-user fan-out). The file is server-side only and each
 *    request reads entries solely for projects the caller owns.
 *
 * Staleness escape hatch: the report accepts `refresh=1`, which bypasses
 * and rewrites the entries — that is what the dashboard's refresh control calls
 * after you delete a backup and want the number to move now.
 */

require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // getDirectorySize

/**
 * Seconds a measured project size stays fresh.
 *
 * Deliberately a constant rather than a config key: the value only trades "how old
 * may a byte count be" against "how often do we walk the disk", and `refresh=1`
 * already covers the impatient case. If this ever needs to differ per install, it
 * should become a real config knob rather than being edited here.
 */
const QS_SPACE_CACHE_TTL = 300;

/** Where measured sizes live — mirrors the resolver cache convention. */
function qs_space_cache_path(): string {
    return SECURE_FOLDER_PATH . '/cache/space';
}

/**
 * Recursive byte total for a directory (0 when absent), by the one measure every
 * command uses (FileSystem.php): plain files only, a link neither followed nor
 * counted, an unreadable folder skipped. The quota charges what a copy would copy.
 */
function qs_dir_size(string $path): int {
    return getDirectorySize($path);
}

/** Count of immediate entries matching a glob (0 when absent). */
function qs_count_glob(string $pattern): int {
    return count(glob($pattern) ?: []);
}

/**
 * Bytes of one account's personal snippets. They live outside every project, so
 * no project's measurement holds them; the account's storage figure (the space
 * report, the quota) adds them. Measured on every call: a few small files, not
 * worth a cache entry that could go stale.
 */
function qs_personal_snippets_space(string $userId): int {
    require_once __DIR__ . '/SnippetManagement.php';   // getPersonalSnippetsPath: the one rule for the folder
    $dir = $userId === '' ? null : getPersonalSnippetsPath($userId);
    return $dir === null ? 0 : qs_dir_size($dir);
}

/**
 * Measure ONE project. Never returns names of anything inside it — sizes and
 * counts only. (Backup names are not disclosed by the project-scoped report
 * either; an aggregate is not the place to introduce them.)
 *
 * @param string $project Validated project id
 * @return array{total:int,content:int,backups:array,exports:array,builds:array}
 */
function qs_measure_project(string $project): array {
    $dir     = SECURE_FOLDER_PATH . '/projects/' . $project;
    $total   = getDirectorySize($dir, QS_PROJECT_WRITE_SIDECARS);
    $backups = qs_dir_size($dir . '/backups');
    $exports = qs_dir_size($dir . '/exports');
    $builds  = qs_dir_size($dir . '/qs_build');

    return [
        'total'   => $total,
        // What is left once the regenerable artifacts are set aside.
        'content' => max(0, $total - $backups - $exports - $builds),
        'backups' => ['size' => $backups, 'count' => qs_count_glob($dir . '/backups/*')],
        'exports' => ['size' => $exports, 'count' => qs_count_glob($dir . '/exports/*.zip')],
        'builds'  => ['size' => $builds],
    ];
}

/**
 * Measured size for a project, from cache when fresh.
 *
 * Best-effort like the resolver cache: any filesystem failure degrades to a live
 * measurement rather than an error — a slow answer beats a wrong one.
 *
 * @param string $project Validated project id
 * @param bool   $refresh Bypass and rewrite the entry
 * @return array The measurement, plus 'cached' + 'measured_at'
 */
function qs_project_space(string $project, bool $refresh = false): array {
    $file = qs_space_cache_path() . '/' . $project . '.json';

    if (!$refresh && is_file($file)) {
        $raw = @file_get_contents($file);
        $state = qs_space_cache_entry_state($raw, time());
        if ($state === 'fresh') {
            $entry = json_decode($raw, true);
            return $entry['space'] + ['cached' => true, 'measured_at' => (int)($entry['stored_at'] ?? 0)];
        }
        if ($state === 'expired') {
            @unlink($file); // lazy delete on expired read
        }
    }

    $space = qs_measure_project($project);
    $now   = time();

    $dir = qs_space_cache_path();
    if (is_dir($dir) || (@mkdir($dir, 0755, true) || is_dir($dir))) {
        $written = qs_json_write($file, [
            'project'    => $project,
            'stored_at'  => $now,
            'expires_at' => $now + QS_SPACE_CACHE_TTL,
            'space'      => $space,
        ], JSON_UNESCAPED_SLASHES, LOCK_EX);
        if (!$written) {
            error_log('[space-cache] write failed: ' . $file);
        }
    } else {
        error_log('[space-cache] mkdir failed: ' . $dir);
    }

    return $space + ['cached' => false, 'measured_at' => $now];
}

/**
 * Drop ONE project's measurement, so the next read re-walks it.
 *
 * Called by every write the storage quota is checked for — an upload, a
 * backup, a restore, a clone, a build, a saved export — after it writes, and
 * by deleting a backup. The check itself measures the project it writes to
 * afresh (quota.php); this keeps the owner's OTHER projects exact too, and makes
 * the space overview move at once. Invalidating costs one directory walk on the
 * next read, and only when something actually changed, so reads keep hitting
 * the cache.
 *
 * A shrink elsewhere (a deleted export, build or project) still ages out on the
 * TTL, which leaves a total stale-HIGH: a quota briefly stricter than reality,
 * never looser. The account space report's refresh flag (`refresh=1`) is the
 * user-facing escape hatch for that.
 */
function qs_invalidate_space_cache(string $project): void {
    if ($project === '') {
        return;
    }
    @unlink(qs_space_cache_path() . '/' . $project . '.json');
}

/**
 * Drop cache entries for projects that no longer exist, so a deleted project
 * cannot leave a measurement lying around until its TTL lapses.
 */
function qs_prune_space_cache(): void {
    foreach (glob(qs_space_cache_path() . '/*.json') ?: [] as $file) {
        if (qs_space_cache_project_gone(basename($file, '.json'))) {
            @unlink($file);
        }
    }
}

/**
 * THE judge of one measurement, from what reading its file gave ($raw, false when
 * it could not be read): 'unreadable'; 'malformed' (empty, or not an entry with
 * its expires_at and space); 'expired' (its expires_at is past); else 'fresh',
 * the only one qs_project_space() answers from. The operator's `cache-prune`
 * removes an expired entry, and the entry of a project that is gone, whatever
 * it holds.
 */
function qs_space_cache_entry_state($raw, int $now): string {
    if (!is_string($raw)) {
        return 'unreadable';
    }
    $entry = $raw === '' ? null : json_decode($raw, true);
    if (!is_array($entry) || !isset($entry['expires_at'], $entry['space'])) {
        return 'malformed';
    }
    return (int)$entry['expires_at'] >= $now ? 'fresh' : 'expired';
}

/** Whether the project a measurement is named after has no folder any more. */
function qs_space_cache_project_gone(string $project): bool {
    return !is_dir(SECURE_FOLDER_PATH . '/projects/' . $project);
}

// qs_format_size() lives in utilsManagement.php (required at the top of this
// file): uploadLimits.php calls it too, and it was never specific to space
// measurement. A second copy is how duplicate formatBytes() helpers come about.

/**
 * What the projects a person OWNS take on the disk, all together and one by one,
 * against their quota: the panel's storage total (My total space on the
 * dashboard, the Builds page).
 *
 * The OUTPUT is what is filtered: the projects measured are those the person
 * owns (qs_owned_projects()), so the report can only ever describe projects of
 * theirs. Somebody who owns nothing gets a report with no project,
 * their personal snippets alone in its total, never a hint that other projects
 * exist. This is deliberately NOT an installation-wide
 * enumeration; no project the person has no relationship with is named, counted,
 * or implied.
 *
 * Sizes come from the shared cache above. The project SET is never cached, so
 * ownership changes land immediately; only byte counts can age, and $refresh
 * forces a re-walk.
 *
 * @return array<string, mixed>
 */
function qs_owner_space_report(string $userId, bool $refresh = false): array {
    require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';   // qs_quota_config

    // No resolvable caller → empty report, fail-closed. Mirrors listProjects.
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

    return [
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
    ];
}
