<?php

require_once __DIR__ . '/utilsManagement.php'; // qs_format_size
require_once __DIR__ . '/spaceUsage.php';      // qs_project_space, qs_space_writes
require_once __DIR__ . '/userInterface.php';
require_once __DIR__ . '/jsonIo.php';          // qs_replace_file()

/**
 * What a write is held to: how much disk the person charged for it may hold,
 * which the user interface answers; how large one small file may grow, and how
 * often a person may add, which this file holds to.
 *
 * ── WHY THIS EXISTS ──────────────────────────────────────────────────────────
 *
 * Creating a project is asked of the user interface, which as shipped grants it
 * to anybody signed in, and uploading into it is then its owner's. Without a
 * ceiling, an ordinary signed-in user can fill the disk of a shared install —
 * not by exploiting anything, just by using the product as designed.
 *
 * ── THE STORAGE: ASKED, NEVER DECIDED HERE ───────────────────────────────────
 *
 * The engine measures; whom a project's bytes are charged to and how much that
 * person may hold are the user interface's alone (QuickSite\UserStorage). ONE
 * function asks it, for every write: qs_storage_refusal(). It hands over who
 * calls, the project the bytes land in and how many there are, follows the
 * answer, and says a refusal in the words of that kind of write, with the figures
 * the answer lets this caller read and without any when it gives none. No owner,
 * no role and no count of somebody's projects is known here. An implementation
 * that keeps no storage has no limit: nothing is asked.
 *
 * It is asked by every write that adds a copy's worth of bytes: an upload, an
 * import, a backup, a restore, a clone, a build and a saved export. Each passes
 * its own kind, so the refusal names the write and the way out. A new project is
 * refused to somebody already over their total: what it writes is a few
 * kilobytes, so it is their standing, not its size, that decides.
 *
 * ── SMALL WRITES ─────────────────────────────────────────────────────────────
 *
 * The edits an author makes all day — a structure, the stylesheet, a translation
 * file, the routes, a snippet, a settings file — add a few bytes each, too few to
 * measure the disk for. They are bounded three other ways:
 *
 *   1. A size cap per kind of file (`max_file_bytes`), checked on the bytes about
 *      to be written. Over it the write is refused (413) and nothing is written.
 *   2. While the person charged is already over their total, a write that makes
 *      its files bigger is refused (507); one that keeps their size or shrinks
 *      them passes, so they can clean up. The question carries no size, and a
 *      write that takes somebody from under their total to a few bytes over it
 *      passes: the limit is soft, and whoever sets it keeps a margin.
 *   3. A rate of commands per account (`write_rate`), checked by the management
 *      dispatcher before a command runs (429). Every command but a read counts.
 *      What an agent sends counts there as its person's, and stops, before that, at
 *      the number its person gave it (403), counted in the same change.
 *
 * Nothing caps how many pages, components or snippets an account makes: the file
 * caps and the storage already bound them. Every command that writes such a file
 * calls qs_small_write_refusal() before its first write.
 *
 * ── DEFAULTS ─────────────────────────────────────────────────────────────────
 *
 * With no `secure/management/config/quota.php`, the upload rate is OFF: an
 * existing install must not start refusing uploads because it was updated. The
 * file caps and the write rate are ON, at values measured on real projects and
 * real editing sessions with a wide margin, so that no real session meets them;
 * each is the deployer's to change, and 0 (or an empty `write_rate`) turns it
 * off. The deployer copies the shipped `.example` and sets numbers that suit
 * their server — the same shape (and the same fail-safe posture on a malformed
 * file) as `import-policy.php`. The storage is no key of that file: the shipped
 * user interface's settings hold it (`storage_bytes`, in accounts.php), one
 * figure for everybody and none as shipped, and a deployer's own implementation
 * keeps whatever it keeps.
 *
 * Note the asymmetry with `filePolicy.php`, and that it is intentional: a
 * malformed import policy falls back to the SAFE built-in allowlists, because
 * the safe answer there is "refuse more". Here the safe answer is "refuse
 * nothing more than the defaults do" — a typo in a quota file must not lock
 * every author out of their own site. Both fail towards not breaking the
 * install; that just points in opposite directions for a deny-list and an
 * allow-budget.
 *
 * ── WHOSE BYTES, AND WHOSE RATE ──────────────────────────────────────────────
 *
 * Bytes are attributed to the project they land in, and QuickSite records no
 * per-file uploader. So the question names the CALLER and the project, and never
 * who is charged: a member's upload into somebody else's project is charged to
 * whoever that project is charged to, as the user interface says, and spends
 * nothing of the member's own. A write into no project yet (a clone, an import, a
 * new project) and a person's own snippets are the caller's. The rates below are
 * the opposite case: they bound what one actor does, so they are the caller's
 * wherever the bytes land.
 *
 * ── STALENESS, AND WHY IT IS SAFE ────────────────────────────────────────────
 *
 * A project's last measure is kept (`spaceUsage.php`), and a limit read from a
 * figure under the disk's would be a limit a burst walks straight through. So
 * growth is never read from an old figure:
 *
 *   1. The project a write with a size lands in is MEASURED AFRESH when the user
 *      interface asks for its size to answer (qs_project_size()), as the shipped
 *      one does where there is a limit: the figure that decides is the disk's,
 *      whatever any earlier write did. Nobody asks where there is none, and no
 *      folder is walked before the write.
 *   2. Every command that adds or frees a copy's worth of bytes has its project
 *      measured again as its request ends; an upload and a small edit, whose bytes
 *      are known, add them to the measure kept. The user interface is told either way:
 *      the other projects' figures hold what was added to them, and an implementation
 *      that keeps figures of its own answers from what it was told last.
 *
 * What can still age errs on the strict side: a small edit that SHRINKS a file
 * leaves a figure over the disk's until the next measure. What the engine derives
 * from an edit (a page's wrapper, a generated script), and a file a removal saves
 * larger, are counted at that measure too, five minutes of editing later at most:
 * the few bytes the margin above is for. The dashboard's refresh control measures
 * every project again.
 */

/**
 * The cap per kind of small file when quota.php names none, in bytes. Each is
 * several times the largest real file of its kind; `stylesheet` is also the most
 * the CSS parser reads back (CSS_MAX_BYTES), which no setting can raise.
 */
const QS_FILE_CAP_DEFAULTS = [
    'page'        => 2 * 1024 * 1024,
    'structure'   => 256 * 1024,
    'stylesheet'  => 512 * 1024,
    'translation' => 2 * 1024 * 1024,
    'routes'      => 128 * 1024,
    'snippet'     => 512 * 1024,
    'settings'    => 1024 * 1024,
];

/** The key a quota.php of before may still hold: the storage total, which the user interface keeps now. */
const QS_QUOTA_MOVED_KEY = 'max_total_bytes';

/** The write rate when quota.php names none: one window of an hour. */
const QS_WRITE_RATE_DEFAULT = [['max_commands' => 1000, 'period_seconds' => 3600]];

/** How long the panel's batch runner waits for a window to free before it stops, by default. */
const QS_WRITE_RATE_WAIT_DEFAULT = 60;

/**
 * The effective quota: the defaults, overridden by the optional config file.
 *
 * The upload rate is "0 = unlimited", matching how PHP itself reads
 * `post_max_size`. A file cap of 0 turns that cap off; a write rate with no
 * window turns the rate off.
 *
 * @return array{rate_max_uploads:int, rate_period:int,
 *               max_file_bytes:array<string,int>, write_rate:list<array{max_commands:int, period_seconds:int}>,
 *               write_rate_wait:int, max_kept_answers:int, configured:bool}
 */
function qs_quota_config(): array
{
    static $quota = null;
    if ($quota !== null) {
        return $quota;
    }

    require_once __DIR__ . '/resolverCache.php'; // QS_RESOLVER_ANSWERS_MAX
    $quota = [
        'rate_max_uploads' => 0,
        'rate_period'      => 3600,
        'max_file_bytes'   => QS_FILE_CAP_DEFAULTS,
        'write_rate'       => QS_WRITE_RATE_DEFAULT,
        'write_rate_wait'  => QS_WRITE_RATE_WAIT_DEFAULT,
        'max_kept_answers' => QS_RESOLVER_ANSWERS_MAX,
        // Lets a caller distinguish "no file" from "a file that sets no limits".
        // Nothing enforces on it; the panel and the probes read it.
        'configured'       => false,
    ];

    $override = SECURE_FOLDER_PATH . '/management/config/quota.php';
    if (!is_file($override)) {
        return $quota;
    }

    // A syntax error is a ParseError, which `@` cannot suppress — without this
    // catch a deployer's typo would take every upload down with a 500. Same
    // guard, same reason, as filePolicy.php.
    $configured = null;
    try {
        $configured = require $override;
    } catch (Throwable $e) {
        error_log('quota: ignoring malformed quota.php (' . $e->getMessage() . '); the defaults are in force');
        return $quota;
    }
    if (!is_array($configured)) {
        error_log('quota: quota.php did not return an array; the defaults are in force');
        return $quota;
    }

    $quota['configured'] = true;

    // The storage total is no longer this file's: a figure left here limits nobody,
    // and is said, never dropped without a word. 0 was no limit, and loses nothing.
    if (!in_array($configured[QS_QUOTA_MOVED_KEY] ?? 0, [0, null, false], true)) {
        error_log('quota: ' . QS_QUOTA_MOVED_KEY . ' is no longer read from quota.php and limits nobody: how much a person may hold '
            . 'is the user interface\'s. For the one shipped, set storage_bytes in <secure>/user/settings/accounts.php, '
            . 'then take ' . QS_QUOTA_MOVED_KEY . ' out of quota.php');
    }

    // Read defensively: for the upload rate, a non-int, a negative, or a missing
    // key all mean "leave it unlimited" rather than "refuse everything".
    $rate = is_array($configured['upload_rate'] ?? null) ? $configured['upload_rate'] : [];

    $maxUploads = $rate['max_uploads'] ?? null;
    if (is_int($maxUploads) && $maxUploads > 0) {
        $quota['rate_max_uploads'] = $maxUploads;
    }

    // The period only matters when the count does; a nonsensical period with a
    // real count would otherwise silently produce a window of 0 seconds, which
    // is a limit that never fires.
    $period = $rate['period_seconds'] ?? null;
    if (is_int($period) && $period > 0) {
        $quota['rate_period'] = $period;
    }

    // File caps: a kind left out keeps its default; a value that is not a
    // non-negative integer keeps it too, and says so in the log.
    if (array_key_exists('max_file_bytes', $configured)) {
        $caps = $configured['max_file_bytes'];
        if (!is_array($caps)) {
            error_log('quota: max_file_bytes is not an array; the default caps are in force');
            $caps = [];
        }
        foreach ($caps as $kind => $bytes) {
            if (!isset(QS_FILE_CAP_DEFAULTS[$kind])) {
                error_log('quota: max_file_bytes names no kind "' . $kind . '"; ignored');
                continue;
            }
            if (!is_int($bytes) || $bytes < 0) {
                error_log('quota: max_file_bytes.' . $kind . ' is not a whole number of bytes; its default is in force');
                continue;
            }
            $quota['max_file_bytes'][$kind] = $bytes;
        }
    }

    // The write rate: its numbered entries are the windows, `wait_seconds` the
    // batch runner's patience. Present with no valid window means OFF.
    if (array_key_exists('write_rate', $configured)) {
        $writeRate = $configured['write_rate'];
        $quota['write_rate'] = [];
        if (!is_array($writeRate)) {
            if ($writeRate !== 0 && $writeRate !== false && $writeRate !== null) {
                error_log('quota: write_rate is not an array; the write rate is off');
            }
            $writeRate = [];
        }
        foreach ($writeRate as $key => $window) {
            if (!is_int($key)) {
                continue;
            }
            $max = is_array($window) ? ($window['max_commands'] ?? null) : null;
            $len = is_array($window) ? ($window['period_seconds'] ?? null) : null;
            if (!is_int($max) || $max <= 0 || !is_int($len) || $len <= 0) {
                error_log('quota: write_rate entry ' . $key . ' needs a positive max_commands and period_seconds; ignored');
                continue;
            }
            // A window is known by its period (its counter, its header name): two
            // windows of one period are one, the stricter.
            if (isset($quota['write_rate'][$len])) {
                error_log('quota: two write_rate windows of ' . $len . ' seconds; the stricter is in force');
                $max = min($max, $quota['write_rate'][$len]['max_commands']);
            }
            $quota['write_rate'][$len] = ['max_commands' => $max, 'period_seconds' => $len];
        }
        $quota['write_rate'] = array_values($quota['write_rate']);
        $wait = $writeRate['wait_seconds'] ?? null;
        if (is_int($wait) && $wait >= 0) {
            $quota['write_rate_wait'] = $wait;
        } elseif ($wait !== null) {
            error_log('quota: write_rate.wait_seconds is not a whole number of seconds; its default is in force');
        }
    }

    // How many answers one project keeps (qs_resolver_cache_limit()): 0 turns the limit off, and
    // what is no whole number leaves the default in force.
    if (array_key_exists('max_kept_answers', $configured)) {
        $kept = $configured['max_kept_answers'];
        if (is_int($kept) && $kept >= 0) {
            $quota['max_kept_answers'] = $kept;
        } else {
            error_log('quota: max_kept_answers is not a whole number; its default is in force');
        }
    }

    return $quota;
}

/**
 * THE question before a write that adds bytes: may the person charged for them hold that many more? Null to go on; otherwise the refusal the command answers, once it has undone what it did.
 *
 * It asks the user interface alone (UserStorage::mayGrow()), for the caller.
 * Null as well, and nothing asked, where nobody was recognized (an operator's
 * tool) and from an implementation that keeps no storage.
 *
 * `$write` describes the write; every key is optional:
 *   - `kind` — `upload` (the default; an import shares its words), `backup`,
 *     `restore`, `clone`, `build`, `export`, `create` (a new project, asked with
 *     nothing incoming) or `edit` (qs_small_write_growth_refusal()): the refusal
 *     names the write and says what to do.
 *   - `freed` — bytes the same write removes: the older backups max_backups
 *     prunes, the archive the five-export limit drops, what a restore replaces.
 *     Only the net growth is asked about. Such a write passes the total only while
 *     it runs, because it makes its copy before it removes what the copy replaces.
 *   - `landed` — the bytes are already on disk in the project (a build is asked
 *     about once it is made): the project is measured with them, and the question
 *     is whether the person is over.
 *
 * Nothing is measured before the question. A project the bytes land in is measured
 * afresh if the user interface asks for its size to answer, never read from a figure
 * of before (see STALENESS above). A build alone is measured first, and the user
 * interface told: its bytes are on the disk, and the question is about a figure that
 * holds them. An `edit` needs no fresh size, and is asked about only while the
 * request has no yes for that project yet: a command that writes ten files, or lists
 * the file it has just stored, asks once.
 *
 * A fault of the user interface is answered as a refusal too, which is the crash
 * answer (qs_user_crash_refusal()): a command asks late, a build made or a file
 * written, and ending the request there would leave that half on the disk.
 *
 * @param string|null $project  the project the bytes land in; null for the caller's own snippets, and for a project about to be made
 * @param int         $incoming what the write brings in; for an `edit`, by how much its files grow
 * @param array{kind?:string, freed?:int, landed?:bool} $write
 */
function qs_storage_refusal(?string $project, int $incoming, array $write = []): ?ApiResponse
{
    static $asked = [];
    $callerId = qs_caller_id();
    if ($callerId === null || !qs_storage_kept()) {
        return null;
    }
    $project  = $project === '' ? null : $project;
    $kind     = (string) ($write['kind'] ?? 'upload');
    $edit     = $kind === 'edit';
    $incoming = max(0, $incoming);
    $freed    = max(0, (int) ($write['freed'] ?? 0));
    $landed   = !empty($write['landed']);
    if ($edit && isset($asked[$project ?? ''])) {
        return null;
    }
    $onDisk = null;
    if ($landed && $project !== null) {
        $space  = qs_project_space($project, true);
        $onDisk = (int) $space['total'];
        if ($space['overtaken'] && $space['unread'] === null) {
            qs_space_tell($project, $onDisk);    // the question is about a figure that holds them, whoever writes beside
        }
    }

    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    $afresh = &qs_space_afresh();
    $afresh = $edit || $project === null ? null : ['project' => $project, 'total' => $onDisk];
    try {
        $people = \QuickSite\Caller::current()->people;
        $answer = $people->mayGrow($callerId, $project, $edit || $landed ? 0 : max(0, $incoming - $freed));
    } catch (\Throwable $fault) {
        return qs_user_crash_refusal($fault);
    } finally {
        $afresh = null;
    }
    if ($answer === null || $answer['allowed']) {
        $asked[$project ?? ''] = true;
        return null;
    }

    [$message, $data] = qs_storage_refusal_words($kind, $project, $answer['figure'], $incoming, $freed, $landed);
    return ApiResponse::create(507, 'quota.storage_exceeded')->withMessage($message)->withData($data);
}

/**
 * What a refused write reads: the figures of the person charged, when the user interface lets this caller read them, what this write adds, and what to do for its kind; the outcome alone when it does not.
 *
 * @param array{total: int|null, used: list<array{label: string, amount: int}>}|null $figure
 * @return array{0: string, 1: array<string, mixed>} the sentence, and the answer's data
 */
function qs_storage_refusal_words(string $kind, ?string $project, ?array $figure, int $incoming, int $freed, bool $landed): array
{
    $adds = $kind === 'edit'
        ? ['growth_bytes' => $incoming, 'growth_human' => qs_format_size($incoming)]
        : ['incoming_bytes' => $incoming, 'incoming_human' => qs_format_size($incoming)];

    // No figure, or a refusal that no total explains: the outcome, and nothing of
    // whoever is charged. Their total counts projects this caller may not be a
    // member of and cannot otherwise see.
    if ($figure === null || $figure['total'] === null) {
        return $project === null
            ? [qs_storage_own_message($kind), $adds]
            : [qs_storage_scoped_message($kind), $adds + ['owner_scoped' => true]];
    }

    $total = $figure['total'];
    $used  = qs_storage_used($figure);
    if ($landed) {
        $used = max(0, $used - $incoming);
    }
    $data = ['used_bytes' => $used, 'used_human' => qs_format_size($used)] + $adds
        + ['quota_bytes' => $total, 'quota_human' => qs_format_size($total)];
    if ($kind !== 'edit') {
        $remaining = max(0, $total - $used);
        $data += ['remaining_bytes' => $remaining, 'remaining_human' => qs_format_size($remaining)];
        if ($freed > 0) {
            $net   = max(0, $incoming - $freed);
            $data += ['freed_bytes' => $freed, 'freed_human' => qs_format_size($freed),
                      'net_bytes' => $net, 'net_human' => qs_format_size($net)];
        }
    }
    // Other apps count against the same total: each is named with what it holds.
    $others = array_slice($figure['used'], 1);
    if ($others !== []) {
        $data['used_by'] = array_map(static fn (array $entry): array => [
            'label' => $entry['label'], 'bytes' => $entry['amount'], 'human' => qs_format_size($entry['amount']),
        ], $figure['used']);
    }
    return [qs_storage_figures_message($kind, $used, $total, $incoming, $freed, $others), $data];
}

/**
 * The refusal somebody reads who may read the figures: what is used, what this write adds, and what to do for this kind of write.
 *
 * @param list<array{label: string, amount: int}> $others what other apps hold of the same total
 */
function qs_storage_figures_message(string $kind, int $used, int $total, int $incoming, int $freed, array $others): string
{
    $held = $others === [] ? '' : ' (' . implode(', ', array_map(
        static fn (array $entry): string => qs_format_size($entry['amount']) . ' of it by ' . $entry['label'], $others)) . ')';
    if ($kind === 'create') {
        return 'Your projects already use ' . qs_format_size($used) . $held . ' of your ' . qs_format_size($total)
            . ' storage quota, so no new project can be created. Delete backups, exports or unused projects '
            . 'to free space first.';
    }
    if ($kind === 'edit') {
        return 'Your projects use ' . qs_format_size($used) . $held . ' of your ' . qs_format_size($total)
            . ' storage quota, so a change that makes a file larger cannot be saved; this one adds '
            . qs_format_size($incoming) . '. A change that keeps a file\'s size or makes it smaller is still saved. '
            . 'Delete backups, exports or unused projects to free space.';
    }
    [$opening, $adds, $advice] = match ($kind) {
        'backup'  => ['This backup', 'this backup adds',
                      'Delete an older backup first (or exports or unused projects), then back up again.'],
        'restore' => ['This restore', 'restoring this backup adds',
                      'Free space first by deleting older backups, exports or unused projects, or restore it with '
                      . '"Delete this backup once it is restored" (delete_backup), which frees the space the backup itself takes.'],
        'clone'   => ['This clone', 'the copy adds',
                      'Delete backups, exports or unused projects to free space first.'],
        'build'   => ['This build', 'the build adds',
                      'The build was removed. Delete backups, exports or unused projects to free space, then build again.'],
        'export'  => ['Saving this export', 'the archive adds',
                      'The archive was not kept. Download the export without saving it, or free space first.'],
        default   => ['This', 'this upload adds',
                      'Delete backups, exports or unused projects to free space first.'],
    };
    $amount = $freed > 0
        ? qs_format_size(max(0, $incoming - $freed)) . ' (it writes ' . qs_format_size($incoming)
            . ' and removes ' . qs_format_size($freed) . ')'
        : qs_format_size($incoming);
    $remaining = max(0, $total - $used);

    return $opening . ' would put your projects over your storage quota. They currently use '
        . qs_format_size($used) . $held . ' of ' . qs_format_size($total)
        . ', and ' . $adds . ' ' . $amount . '. '
        . ($remaining > 0
            ? 'You have ' . qs_format_size($remaining) . ' left. '
            : 'You have no room left. ')
        . $advice;
}

/**
 * The refusal of a write into a project, for somebody who may not read the figures of whoever it is charged to: the outcome alone.
 */
function qs_storage_scoped_message(string $kind): string
{
    return match ($kind) {
        'backup'  => 'The owner of this project has no storage space left for this backup. '
                     . 'Ask them to delete an older backup or free space.',
        'restore' => 'The owner of this project has no storage space left for this restore. Ask them to free '
                     . 'space, or restore it with "Delete this backup once it is restored" (delete_backup).',
        'build'   => 'The owner of this project has no storage space left for this build, so it was removed. '
                     . 'Ask them to free space.',
        'export'  => 'The owner of this project has no storage space left to keep this export, so it was not '
                     . 'kept. Download the export without saving it, or ask them to free space.',
        'edit'    => 'The owner of this project has no storage space left, so a change that makes a file larger '
                     . 'cannot be saved (one that keeps a file\'s size or makes it smaller still is). Ask them to free space.',
        default   => 'The owner of this project has no storage space left, so nothing '
                     . 'more can be added to it. Ask them to free space.',
    };
}

/**
 * The refusal of a write that is the caller's own, when the user interface gives no figure with it: a clone, an import or a new project, and their own snippets.
 */
function qs_storage_own_message(string $kind): string
{
    return match ($kind) {
        'clone'  => 'You have no storage space left for this clone. Free space first.',
        'create' => 'You have no storage space left, so no new project can be created. Free space first.',
        'edit'   => 'You have no storage space left, so a change that makes a file larger cannot be saved '
                    . '(one that keeps a file\'s size or makes it smaller still is). Free space first.',
        default  => 'You have no storage space left for this. Free space first.',
    };
}

// ============================================================================
// Small writes — the cap per kind of file, and growth while over the ceiling
// ============================================================================

/**
 * The kind of a small file, from where it lives: `page`, `structure`,
 * `stylesheet`, `translation`, `routes`, `snippet` or `settings`. A project file
 * no other kind claims is `settings`, the general cap. A file the engine derives
 * from another (a page's PHP wrapper, a generated script, the sitemap) or an
 * uploaded asset has no kind and no cap — its source is capped — and neither has
 * a path outside every project and the personal snippets (null).
 */
function qs_small_file_kind(string $path): ?string
{
    $rel = qs_small_file_relative($path);
    if ($rel === null) {
        return null;
    }
    if ($rel['personal']) {
        return 'snippet';
    }
    $p = $rel['path'];
    if (strpos($p, 'templates/pages/') === 0 || (strpos($p, 'public/') === 0 && $p !== 'public/style/style.css')) {
        return null;
    }
    if (preg_match('#^templates/model/json/pages/.+\.json$#', $p)) {
        return 'page';
    }
    if (preg_match('#^templates/model/json/(menu|footer|consent-[a-z]+)\.json$#', $p)
        || preg_match('#^templates/model/json/components/[^/]+\.json$#', $p)) {
        return 'structure';
    }
    if ($p === 'public/style/style.css') {
        return 'stylesheet';
    }
    if (preg_match('#^translate/[^/]+\.json$#', $p)) {
        return 'translation';
    }
    if ($p === 'routes.php') {
        return 'routes';
    }
    if (preg_match('#^snippets/.+\.json$#', $p)) {
        return 'snippet';
    }
    return 'settings';
}

/**
 * Where a small file sits: its project and its path inside it, or — for a
 * personal snippet — its person's folder (getPersonalSnippetsPath(), named by
 * a hash of their id) and its path inside it.
 *
 * @return array{project:?string, folder:?string, path:string, personal:bool}|null
 */
function qs_small_file_relative(string $path): ?array
{
    $norm   = str_replace('\\', '/', $path);
    $secure = rtrim(str_replace('\\', '/', SECURE_FOLDER_PATH), '/');
    if (strpos($norm, $secure . '/snippets/custom/') === 0) {
        $rest = substr($norm, strlen($secure . '/snippets/custom/'));
        $cut  = strpos($rest, '/');
        if ($cut === false) {
            return null;
        }
        return ['project' => null, 'folder' => substr($rest, 0, $cut), 'path' => substr($rest, $cut + 1), 'personal' => true];
    }
    if (strpos($norm, $secure . '/projects/') !== 0) {
        return null;
    }
    $rest = substr($norm, strlen($secure . '/projects/'));
    $cut  = strpos($rest, '/');
    if ($cut === false) {
        return null;
    }
    return ['project' => substr($rest, 0, $cut), 'folder' => null, 'path' => substr($rest, $cut + 1), 'personal' => false];
}

/**
 * The cap in force for a kind (0 = none). The stylesheet's can only go down
 * from what the CSS parser reads back: a sheet larger than CSS_MAX_BYTES would
 * break every command that parses it.
 */
function qs_small_file_cap(string $kind): int
{
    $cap = (int)(qs_quota_config()['max_file_bytes'][$kind] ?? 0);
    if ($kind === 'stylesheet') {
        require_once __DIR__ . '/utilsStyleManagement.php';   // CSS_MAX_BYTES
        return $cap > 0 ? min($cap, CSS_MAX_BYTES) : CSS_MAX_BYTES;
    }
    return $cap;
}

/** How a refusal names a kind of file. */
function qs_small_file_label(string $kind): string
{
    return [
        'page'        => 'a page structure',
        'structure'   => 'a menu, footer, component or consent-layer structure',
        'stylesheet'  => 'the stylesheet',
        'translation' => 'a translation file',
        'routes'      => 'the routes file',
        'snippet'     => 'a snippet',
        'settings'    => 'a project settings file',
    ][$kind] ?? 'a file';
}

/**
 * THE check a command runs before it writes small files. Given every file the
 * command is about to write and the exact number of bytes it will write there
 * (null: the file is removed), it answers the refusal, or null to go on:
 *
 *   1. a file over the cap for its kind, and larger than it is now → 413
 *      `validation.size_limit_exceeded` (a file over a cap lowered after it was
 *      written may still shrink);
 *   2. the files growing in total while the person charged for them is already
 *      over their total, as the user interface says → 507
 *      `quota.storage_exceeded`. A write that keeps their size or shrinks them
 *      passes, so anybody can always clean up.
 *
 * A command that only removes content is refused by neither, even when its
 * re-save makes a file larger (qs_small_write_removal_only()).
 *
 * Called once, with ALL the command's files, before the first of them is
 * written — so a refused command has written nothing. Files the engine derives
 * from these (generated scripts, page wrappers, the sitemap) follow their source
 * and are not passed.
 *
 * A command whose writes happen inside shared helpers, each reading what the one
 * before wrote, cannot list them up front: those helpers use
 * qs_small_write_guard() instead, the same two checks made write by write.
 *
 * @param array<string, int|null> $writes absolute path => bytes about to be written
 */
function qs_small_write_refusal(array $writes): ?ApiResponse
{
    // A command that only removes content is never refused (qs_small_write_removal_only()).
    if (qs_small_write_journal()['removal']) {
        foreach (array_keys($writes) as $path) {
            qs_small_write_said(qs_small_file_relative((string) $path));
        }
        return null;
    }

    // One entry per file: a path may reach here spelled two ways (a live and a
    // project copy that are the same file, a separator of each kind), and a file
    // counted twice would double its growth.
    $unique = [];
    foreach ($writes as $path => $bytes) {
        $unique[str_replace('\\', '/', (string)$path)] = $bytes;
    }

    $growth = 0;
    $where  = null;
    foreach ($unique as $path => $bytes) {
        $current = qs_small_file_size($path);
        $refusal = qs_small_write_cap_refusal($path, $bytes, $current);
        if ($refusal !== null) {
            return $refusal;
        }
        $growth += ($bytes ?? 0) - $current;
        $where ??= qs_small_file_relative($path);
    }
    $refusal = qs_small_write_growth_refusal($growth, $where);
    if ($refusal === null) {
        qs_small_write_said($where, $growth);
    }
    return $refusal;
}

/** Say that small files are about to be written, before the first of them, for what is kept and told of sizes (spaceUsage.php): of a project, by how much they grow when it is known; or a person's own snippets. */
function qs_small_write_said(?array $where, int $growth = 0): void
{
    if ($where === null) {
        return;
    }
    $where['personal'] ? qs_space_person_changed((string) qs_caller_id()) : qs_space_writes((string) $where['project'], $growth);
}

/** A file's size on disk now (0 when it does not exist). */
function qs_small_file_size(string $path): int
{
    clearstatcache(true, $path);
    return is_file($path) ? (int)filesize($path) : 0;
}

/** The cap check for one file: the 413 to answer, or null. */
function qs_small_write_cap_refusal(string $path, ?int $bytes, int $current): ?ApiResponse
{
    if ($bytes === null) {
        return null;
    }
    $kind = qs_small_file_kind($path);
    if ($kind === null) {
        return null;
    }
    $cap = qs_small_file_cap($kind);
    // A file already over its cap (the cap was lowered after it was written) may
    // still shrink or keep its size: refusing that would freeze it.
    if ($cap <= 0 || $bytes <= $cap || $bytes <= $current) {
        return null;
    }
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    $rel = qs_small_file_relative($path);
    return ApiResponse::create(413, 'validation.size_limit_exceeded')
        ->withMessage('This change would make ' . qs_small_file_label($kind) . ' ' . qs_format_size($bytes)
            . ', over the ' . qs_format_size($cap) . ' this server allows for it. Nothing was saved.')
        ->withData([
            'kind'      => $kind,
            'file'      => $rel['path'] ?? '',
            'bytes'     => $bytes,
            'max_bytes' => $cap,
            'max_human' => qs_format_size($cap),
            'setting'   => 'max_file_bytes.' . $kind,
        ]);
}

/**
 * The storage question for a small write whose files grow by $growth, once it has passed the caps: the 507, or null. The growth it lets through joins the project's kept measure as the request ends, and is told (qs_space_writes()), unless the journal counts it (qs_small_write_guard()).
 */
function qs_small_write_growth_refusal(int $growth, ?array $where): ?ApiResponse
{
    if ($growth <= 0 || $where === null) {
        return null;
    }
    // A personal snippet is written by its own person alone, in their own folder (getPersonalSnippetsPath() of the
    // caller): it is the caller's, and no project's.
    return qs_storage_refusal($where['personal'] ? null : (string)$where['project'], $growth, ['kind' => 'edit']);
}

/**
 * The write-by-write form of the check, for a command whose files are written by
 * shared helpers (a registry, then translations, then a generated page): each
 * helper calls it just before it writes a file, with the bytes it is about to
 * write (null: it removes the file).
 *
 * The command's guarded files form one journal: the first time a file is guarded
 * its bytes are kept. The cap is checked on this file; the growth is the net
 * growth of every file guarded so far against what they held before the
 * command. On a refusal every guarded file is put back as it was (removed when
 * it did not exist, with any folder the command made for it), the refusal is
 * kept for qs_small_write_refused(), and false is returned: the helper writes
 * nothing and reports failure, and the command answers the refusal.
 *
 * Generated files a chain writes (a page wrapper beside a page) are guarded too,
 * so a refusal takes them back; they have no kind, so no cap.
 */
function qs_small_write_guard(string $path, ?int $bytes): bool
{
    $journal = &qs_small_write_journal();
    if ($journal['refused'] !== null) {
        return false;   // the command was refused already: nothing more is written
    }
    $norm = str_replace('\\', '/', $path);
    if ($journal['removal']) {
        qs_small_write_said(qs_small_file_relative($norm));
        return true;    // a command that only removes content (qs_small_write_removal_only())
    }
    if (!array_key_exists($norm, $journal['files'])) {
        $journal['files'][$norm] = is_file($norm) ? (string)@file_get_contents($norm) : null;
        // The folders this write will create, deepest last, so a refusal can take
        // back an empty folder the command made.
        $missing = [];
        for ($dir = dirname($norm); $dir !== '' && $dir !== '.' && !is_dir($dir); $dir = dirname($dir)) {
            $missing[] = $dir;
            if (dirname($dir) === $dir) {
                break;
            }
        }
        foreach (array_reverse($missing) as $dir) {
            $journal['dirs'][] = $dir;
        }
    }

    $refusal = qs_small_write_cap_refusal($norm, $bytes, qs_small_file_size($norm));
    $where   = qs_small_file_relative($norm);
    if ($refusal === null) {
        $growth = 0;
        foreach ($journal['files'] as $file => $before) {
            $after   = $file === $norm ? ($bytes ?? 0) : qs_small_file_size($file);
            $growth += $after - ($before === null ? 0 : strlen($before));
        }
        $refusal = qs_small_write_growth_refusal($growth, $where);
    }
    if ($refusal === null) {
        // How much they grew is read from the journal as the request ends (qs_small_write_grown()).
        qs_small_write_said($where);
        return true;
    }

    qs_small_write_rollback($journal);
    $journal['refused'] = $refusal;
    return false;
}

/** The refusal qs_small_write_guard() met during this command, or null. */
function qs_small_write_refused(): ?ApiResponse
{
    return qs_small_write_journal()['refused'];
}

/**
 * For a command that answers with ->send(): answer the refusal a guarded helper
 * met, if any (and stop there). Called after each step that writes through one.
 */
function qs_small_write_send_refusal(): void
{
    $refusal = qs_small_write_refused();
    if ($refusal !== null) {
        $refusal->send();
    }
}

/**
 * Keep a file's bytes in the command's journal without checking it: a file the
 * engine derives from a guarded one (the client route schema beside routes.php),
 * so a refusal puts it back byte for byte with its source. Called before it is
 * written.
 */
function qs_small_write_keep(string $path): void
{
    $journal = &qs_small_write_journal();
    $norm = str_replace('\\', '/', $path);
    if (!array_key_exists($norm, $journal['files'])) {
        $journal['files'][$norm] = is_file($norm) ? (string)@file_get_contents($norm) : null;
    }
}

/**
 * What to do, besides putting the guarded files back, when the command is
 * refused: undo what is not a file write (a rename). Registered by the helper
 * that did it.
 */
function qs_small_write_on_rollback(callable $undo): void
{
    $journal = &qs_small_write_journal();
    $journal['undo'][] = $undo;
}

/**
 * Mark the command being served as one that ONLY REMOVES content (a node, a rule, a key, a
 * route, a language, an asset…): from then on neither small-write check refuses its writes,
 * the size cap and the over-quota rule alike.
 *
 * A removal adds no content. It can still make a file larger: the engine saves JSON
 * indented, and an import keeps an archive's bytes, so a file stored compact grows when it is
 * re-saved without one of its nodes — several times larger, and past its cap when it was near
 * it. Refusing that would leave somebody over their storage total, or a file near its cap, with
 * nothing that frees space or shrinks a page. The file then follows the rule for a file over a
 * cap: it may shrink or keep its size until it is back under.
 *
 * The engine's rule, not a setting: no quota file changes it. Called first by every command
 * that only removes content, in its own file; a command that can also add content never
 * calls it.
 */
function qs_small_write_removal_only(): void
{
    $journal = &qs_small_write_journal();
    $journal['removal'] = true;
}

/**
 * By how much the journal's files have grown, for each project, as they are on the disk now: what a refused command put back counts for nothing.
 *
 * @return array<string, int>
 */
function qs_small_write_grown(): array
{
    $grown = [];
    foreach (qs_small_write_journal()['files'] as $file => $before) {
        $where = qs_small_file_relative((string) $file);
        if ($where !== null && !$where['personal']) {
            $project = (string) $where['project'];
            $grown[$project] = ($grown[$project] ?? 0) + qs_small_file_size((string) $file) - ($before === null ? 0 : strlen($before));
        }
    }
    return array_filter($grown, static fn (int $bytes): bool => $bytes > 0);
}

/** The command's journal of guarded files (one per request). */
function &qs_small_write_journal(): array
{
    static $journal = ['files' => [], 'dirs' => [], 'undo' => [], 'refused' => null, 'removal' => false];
    return $journal;
}

/**
 * Put every guarded file back as it was before the command (a removed one
 * re-created in its folder), remove the folders the command made, and re-derive
 * what was derived from them. A write is taken back when it was refused, or when
 * it failed (editAsset): in that case the file that cannot be restored may be
 * the one that could not be written.
 */
function qs_small_write_rollback(array $journal): void
{
    foreach ($journal['files'] as $file => $before) {
        if ($before === null) {
            if (is_file($file) && !@unlink($file)) {
                error_log('quota: could not remove ' . $file . ' while taking back a refused or failed write');
            }
            continue;
        }
        $writing = qs_writing_folder($file);
        if ($writing !== null && !is_dir(dirname($writing))) {
            // The project was deleted while the command was at work: nothing is made again under its name.
            continue;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0755, true);
        }
        $relative = qs_small_file_relative($file);
        $path = $relative === null || $relative['personal'] ? null : $relative['path'];
        $wholePhp = in_array($path, ['config.php', 'routes.php'], true);
        // The command still holds the project.
        $restored = match ($path) {
            'config.php' => qs_config_write($file, $before),
            'routes.php' => qs_write_php_file_atomically($file, $before),
            default => qs_write_file_whole($file, $before),
        };
        if (!$restored) {
            error_log('quota: could not restore ' . $file . ' while taking back a refused or failed write');
        }
        if (!$wholePhp && function_exists('qs_opcache_invalidate') && substr($file, -4) === '.php') {
            qs_opcache_invalidate($file);
        }
    }
    foreach (array_reverse($journal['dirs']) as $dir) {
        if (is_dir($dir) && count(scandir($dir) ?: []) === 2) {
            @rmdir($dir);
        }
    }
    foreach ($journal['undo'] as $undo) {
        $undo();
    }
}

// ============================================================================
// Rates — the upload rate and the write rate share ONE store and ONE window
// rule. The store is a small file per account, under a lock, replaced whole,
// named by sha256 of the user id (the raw id never appears on disk):
// one account never waits on another's lock, and a person deleted takes theirs
// with them (qs_person_gone()). Kept apart from the sign-in throttle (the user
// interface's) because it is a resource control, not an auth one, and its knobs
// live in quota.php.
//
// What one file holds, each member there once something was counted in it:
//   write    {"<period>": {start, count}}   the write rate, a counter a window
//   upload   {start, count}                 the upload rate
//   refused  {start, count}                 the lines written of the person's own
//                                           refused commands (qs_refused_line_place())
//   agents   {"<key>": {spent, at, refused, ended}}  what each agent of theirs
//            weighed since it began, when its entry was last written, its own
//            refused lines, and when it last ended
//            itself (qs_rate_agent_entry()). An agent has no file of its own: one
//            named by its id would outlive the person.
//
// A window OPENS at the account's first counted upload or command and lasts its
// period; once it is over the allowance is whole again, and the next counted one
// opens the next window. "1,000 per hour" therefore means an hour from when the
// account starts, not the clock's hour. Windows do not slide: a caller can spend
// a whole allowance at the end of one window and another at the start of the
// next; that is the accepted trade for a store that keeps no per-request history.
// ============================================================================

/** The folder that holds one rate file per account. */
function qs_rate_store_dir(): string
{
    return SECURE_FOLDER_PATH . '/cache/rate';
}

/** Hash a user id for the rate store. Ids never sit there in clear. */
function qs_quota_user_key(string $userId): string
{
    return hash('sha256', $userId);
}

/** One account's rate file, read without a lock (a stale read only errs by one). */
function qs_rate_store_read(string $userId): array
{
    $path = qs_rate_store_dir() . '/' . qs_quota_user_key($userId) . '.json';
    $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
    return is_array($data) ? $data : [];
}

/**
 * Change one account's rate file under its lock. $fn(array &$data): mixed; its
 * result is returned, or false when the store cannot be written — in which case
 * nothing is enforced rather than everything refused, but for an agent held to a
 * number (qs_write_rate_admit()).
 *
 * The operator's `cache-prune` removes a file whose windows are all over WITH its
 * lock, while it holds that lock (qs_rate_file_ended()). A writer that opened the
 * lock just before would then hold a file no longer at its path, beside a writer
 * that opens the new one: so once it holds its lock, a writer checks that the
 * lock is still the file at its path, and opens it again when not
 * (qs_rate_lock_is_current()).
 *
 * @param bool $wait false for a note nothing depends on (qs_rate_agent_end()): while another writer holds the lock it is
 *                   tried again a moment later, and then given up, so that the request never waits for it
 */
function qs_rate_store_mutate(string $userId, callable $fn, bool $wait = true)
{
    $dir = qs_rate_store_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log('quota: cannot create the rate store folder');
        return false;
    }
    $path = $dir . '/' . qs_quota_user_key($userId) . '.json';
    $lock = false;
    // A prune removes a lock at most once per file and run, so a second open is
    // enough but for a pathological store: past the tries, the write goes ahead as
    // before. On Windows a lock removed while held cannot be opened again until it
    // is let go, so a failed open is tried again too.
    for ($try = 0; $try < QS_RATE_LOCK_TRIES; $try++) {
        $last = $try === QS_RATE_LOCK_TRIES - 1;
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) {
            if ($last) {
                return false;
            }
            usleep(20000);
            continue;
        }
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);
            if ($last) {
                return false;
            }
            usleep(20000);
            continue;
        }
        if ($last || qs_rate_lock_is_current($lock, $path . '.lock')) {
            break;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    try {
        $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $result = $fn($data);

        // Encode checked separately from the write: `false . ''` writes an EMPTY
        // file, so a check on the write alone lets a failed encode truncate the
        // store. Integers only, so unreachable today — checked because a rate store
        // that silently emptied itself would disable the limit without a trace.
        // Counters: not flushed to the disk, since a power cut costs a few of them.
        $json = json_encode($data);
        return $json !== false && qs_replace_file($path, $json, null, false) ? $result : false;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** The names in the rate store that are one account's: its file, its lock, and what a writer that was stopped left half written. Null when the store cannot be looked at. */
function qs_rate_store_names(string $userId): ?array
{
    require_once __DIR__ . '/dataFolders.php';
    $dir = qs_rate_store_dir();
    if (!qs_data_folder_is_open('cache/rate', false)) {
        return null;
    }
    $names = is_dir($dir) ? @scandir($dir) : [];
    $file = qs_quota_user_key($userId) . '.json';
    return $names === false ? null : array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, $file)));
}

/**
 * Take a person's rates away, once they are gone: their file, then its lock, held
 * meanwhile, as the operator's `cache-prune` does. A writer that waited for that
 * lock opens another (qs_rate_store_mutate()), so what a request of theirs still
 * under way counts after this is there again: counters, which `cache-prune` takes
 * once their windows are over.
 */
function qs_rate_store_forget(string $userId): void
{
    if (!qs_rate_store_names($userId)) {
        return;
    }
    $path = qs_rate_store_dir() . '/' . qs_quota_user_key($userId) . '.json';
    $lock = @fopen($path . '.lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    foreach (qs_rate_store_names($userId) ?? [] as $name) {
        if ($name !== basename($path) . '.lock') {
            @unlink(qs_rate_store_dir() . '/' . $name);
        }
    }
    @unlink($path . '.lock');
    if ($lock !== false) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** How many times a writer opens its rate lock before it writes (qs_rate_store_mutate()). */
const QS_RATE_LOCK_TRIES = 3;

/**
 * Whether a held lock is still the file at its path: the same file on the same
 * device. A lock the operator's prune removed (or replaced) while this writer
 * waited for it is not, and the writer opens the one there now. Both PHP's on
 * Linux and on Windows know a file by its inode here.
 *
 * @param resource $handle the open, locked lock
 */
function qs_rate_lock_is_current($handle, string $path): bool
{
    clearstatcache(true, $path);
    $held = @fstat($handle);
    $there = @stat($path);
    return $held !== false && $there !== false
        && $held['ino'] === $there['ino'] && $held['dev'] === $there['dev'];
}

/** Whether a name in the rate store is an account's rate file: the hash of its id (qs_quota_user_key()) and `.json`. */
function qs_rate_store_file_is_ours(string $name): bool
{
    return (bool) preg_match('/^[0-9a-f]{64}\.json$/D', $name);
}

/**
 * The rate file a name in the store was being written for, by a writer that was stopped before it took its place; null for any other name.
 *
 * It is a leftover only to whoever holds that file's lock: until then its writer may still be at it.
 */
function qs_rate_store_leftover_of(string $name): ?string
{
    return preg_match('/^([0-9a-f]{64}\.json)\.(?:[0-9a-f]{16}\.tmp|tmp\d+)$/D', $name, $m) === 1 ? $m[1] : null;
}

/**
 * Whether the store ignores this rate file now, so the operator's `cache-prune`
 * may remove it with its lock: every counter in it is over by THE window rule
 * (qs_rate_window_state(); a counter in another form is no window), the upload
 * counter by the configured period, each write counter by its own, which is its
 * key, the refused lines' by theirs. An agent's entry keeps the file, whatever its
 * windows, until it is over itself (qs_rate_agent_ended()): what an agent has
 * spent is no window, and taking it away would give the number again. A file
 * holding anything else, or a write counter under a key that is no period, is not
 * the store's to judge, and stays.
 */
function qs_rate_file_ended(array $data, int $now): bool
{
    foreach ($data as $key => $value) {
        if ($key === 'upload' || $key === 'refused') {
            if (qs_rate_counter_open($value, $key === 'upload' ? qs_quota_config()['rate_period'] : QS_REFUSED_LINES_PERIOD, $now)) {
                return false;
            }
            continue;
        }
        if ($key === 'agents' && is_array($value)) {
            foreach ($value as $entry) {
                if (!qs_rate_agent_ended($entry, $now)) {
                    return false;
                }
            }
            continue;
        }
        if ($key !== 'write' || !is_array($value)) {
            return false;
        }
        foreach ($value as $period => $counter) {
            $period = (string) $period;
            if (!ctype_digit($period) || (int) $period <= 0 || qs_rate_counter_open($counter, (int) $period, $now)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Whether a stored counter ({start, count}) holds a window open now: it opened at
 * `start`, no later than now, and its period has not run out. Anything else (no
 * counter, a window that is over, a counter in another form) holds none.
 */
function qs_rate_counter_open($counter, int $period, int $now): bool
{
    $start = (is_array($counter) && is_int($counter['start'] ?? null)) ? $counter['start'] : null;
    return $start !== null && $start <= $now && $now < $start + $period;
}

/**
 * THE window rule, for the upload rate and the write rate alike: where one
 * window stands now, from its stored counter ({start, count}, or null).
 *
 * A window is open from `start` for $period seconds. When none is open (no
 * counter, a window that is over, or a counter in another form) the allowance
 * is whole and `start` is $now: the window the next counted one would open, so
 * a caller records {start, used + 1} either way.
 *
 * @return array{used:int, remaining:int, reset:int, resets_at:int, start:int}
 */
function qs_rate_window_state(?array $counter, int $max, int $period, int $now): array
{
    $open  = qs_rate_counter_open($counter, $period, $now);
    $used  = $open ? (int)($counter['count'] ?? 0) : 0;
    $start = $open ? $counter['start'] : $now;
    return [
        'used'      => $used,
        'remaining' => max(0, $max - $used),
        'reset'     => $start + $period - $now,
        'resets_at' => $start + $period,
        'start'     => $start,
    ];
}

/** The seconds an agent's entry is kept after it was last written: a session that long unused is over, whatever its implementation counts by. */
const QS_RATE_AGENT_KEPT = 400 * 86400;

/** The name an agent's entry stands under, in its person's rate file: 16 characters of its id's hash. Ids never sit there in clear. */
function qs_rate_agent_key(string $agentId): string
{
    return substr(hash('sha256', $agentId), 0, 16);
}

/**
 * An agent's entry in its person's rate data: what its commands weighed since it began, the counter of its refused lines, null before the first, and when it last ended itself, null when it never did (qs_rate_agent_end()).
 *
 * @return array{spent: int, refused: array|null, ended: int|null}
 */
function qs_rate_agent_entry(array $data, string $agentId): array
{
    $entry = $data['agents'][qs_rate_agent_key($agentId)] ?? null;
    return [
        'spent'   => is_int($entry['spent'] ?? null) ? $entry['spent'] : 0,
        'refused' => is_array($entry['refused'] ?? null) ? $entry['refused'] : null,
        'ended'   => is_int($entry['ended'] ?? null) ? $entry['ended'] : null,
    ];
}

/**
 * Writes an agent's entry in its person's rate data, dated now, and drops the ones that are over: a person's file never gathers every agent they ever had.
 *
 * @param array{spent: int, refused: array|null, ended: int|null} $entry as qs_rate_agent_entry() answers it
 */
function qs_rate_agent_write(array &$data, string $agentId, array $entry, int $now): void
{
    $agents = array_filter(is_array($data['agents'] ?? null) ? $data['agents'] : [],
        static fn($one) => !qs_rate_agent_ended($one, $now));
    $agents[qs_rate_agent_key($agentId)] = ['spent' => $entry['spent'], 'at' => $now]
        + ($entry['refused'] === null ? [] : ['refused' => $entry['refused']])
        + ($entry['ended'] === null ? [] : ['ended' => $entry['ended']]);
    $data['agents'] = $agents;
}

/**
 * Notes in its entry when an agent ended itself, so that the editor no longer says that it is at work (agentsAtWork.php): a change of its own later than that says it again.
 *
 * It decides nothing: whether an agent is one still is the user interface's to say. So nothing waits for it and nothing
 * fails with it: where it can't be written, the agent is at work until its two minutes are over. An agent with no entry has
 * been counted no change, and gets none.
 */
function qs_rate_agent_end(string $userId, string $agentId): void
{
    if (isset(qs_rate_store_read($userId)['agents'][qs_rate_agent_key($agentId)])) {
        qs_rate_store_mutate($userId, static function (array &$data) use ($agentId): bool {
            $now = time();
            qs_rate_agent_write($data, $agentId, ['ended' => $now] + qs_rate_agent_entry($data, $agentId), $now);
            return true;
        }, false);
    }
}

/**
 * Takes that note away when a change of the agent's is written after it with the same second, asked once its line is there: the log's times are whole seconds, so of that second they can't say which came last.
 *
 * It is the change that was under way as the agent ended. One with a later second needs nothing, and nothing is written for it.
 *
 * @param int $at the second its line holds
 */
function qs_rate_agent_goes_on(string $userId, string $agentId, int $at): void
{
    if (qs_rate_agent_entry(qs_rate_store_read($userId), $agentId)['ended'] !== $at) {
        return;
    }
    qs_rate_store_mutate($userId, static function (array &$data) use ($agentId, $at): bool {
        $entry = qs_rate_agent_entry($data, $agentId);
        if ($entry['ended'] === $at) {
            qs_rate_agent_write($data, $agentId, ['ended' => null] + $entry, time());
        }
        return true;
    }, false);
}

/** Whether an agent's entry is over: last written QS_RATE_AGENT_KEPT seconds ago or before. One in another form is not the store's to judge, and is not. */
function qs_rate_agent_ended($entry, int $now): bool
{
    return is_array($entry) && is_int($entry['at'] ?? null) && $now >= $entry['at'] + QS_RATE_AGENT_KEPT;
}

/** How many lines of refused commands the logs take for one caller in one window, and that window's seconds. */
const QS_REFUSED_LINES_MAX = 200;
const QS_REFUSED_LINES_PERIOD = 3600;

/**
 * Takes a place for the line of a refused command, asked just before it is written: `write`; `last`, for the line
 * that takes the window's last place and has to say that the following ones are not written; or `none`, and no line is.
 *
 * A program can be refused for ever, and each line stays: so many a window
 * (QS_REFUSED_LINES_MAX, QS_REFUSED_LINES_PERIOD), by THE window rule. A person's
 * places are counted at the top of their rate file, an agent's in its own entry
 * there, so that neither takes the other's; under that file's lock, so that two
 * refused at once take two places. Nothing else moves: a refused command spends
 * nothing of a window, nor of an agent's number.
 *
 * It is asked with the two ids the line will hold, and once a line. Nobody ('')
 * has no count, and a store that cannot be written counts nothing: `write`.
 *
 * @param string|null $agentId the agent's id, or null when a person calls
 */
function qs_refused_line_place(string $userId, ?string $agentId): string
{
    if ($userId === '') {
        return 'write';
    }
    $place = qs_rate_store_mutate($userId, static function (array &$data) use ($agentId): string {
        $now     = time();
        $entry   = $agentId === null ? null : qs_rate_agent_entry($data, $agentId);
        $counter = $entry === null ? (is_array($data['refused'] ?? null) ? $data['refused'] : null) : $entry['refused'];
        $state   = qs_rate_window_state($counter, QS_REFUSED_LINES_MAX, QS_REFUSED_LINES_PERIOD, $now);
        if ($state['remaining'] <= 0) {
            return 'none';
        }
        $counter = ['start' => $state['start'], 'count' => $state['used'] + 1];
        if ($entry === null) {
            $data['refused'] = $counter;
        } else {
            qs_rate_agent_write($data, $agentId, ['refused' => $counter] + $entry, $now);
        }
        return $state['remaining'] === 1 ? 'last' : 'write';
    });
    return is_string($place) ? $place : 'write';
}

/**
 * Takes the caller's place for one upload in their window, under the store's lock, so that uploads made at once each count: 0 when it is taken, or the seconds to wait when the window is full, nothing counted.
 *
 * The place is the upload's only once it has written: as the request ends, one
 * that did not say so (qs_quota_upload_keep()) gives its place back, whatever
 * ended it, since a refused upload has spent nothing.
 *
 * Nothing is taken while the upload rate is off, and a store that cannot be
 * written refuses nobody.
 */
function qs_quota_upload_admit(string $userId): int
{
    $quota = qs_quota_config();
    $max   = $quota['rate_max_uploads'];
    if ($max <= 0 || $userId === '') {
        return 0;
    }
    $period = $quota['rate_period'];
    $placed = qs_rate_store_mutate($userId, static function (array &$data) use ($max, $period): array {
        $state = qs_rate_window_state($data['upload'] ?? null, $max, $period, time());
        if ($state['remaining'] <= 0) {
            return ['wait' => max(1, $state['reset'])];
        }
        $data['upload'] = ['start' => $state['start'], 'count' => $state['used'] + 1];
        return ['wait' => 0, 'start' => $state['start']];
    });
    if (!is_array($placed) || $placed['wait'] > 0) {
        return is_array($placed) ? $placed['wait'] : 0;
    }
    $landed = &qs_quota_upload_landed();
    $landed = false;
    register_shutdown_function(static function () use ($userId, $placed): void {
        if (qs_quota_upload_landed() === false) {
            qs_rate_store_mutate($userId, static function (array &$data) use ($placed): bool {
                // The window the place was taken in, or nothing: a later window never held it.
                if (($data['upload']['start'] ?? null) === $placed['start'] && is_int($data['upload']['count'] ?? null)) {
                    if (--$data['upload']['count'] <= 0) {
                        unset($data['upload']);
                    }
                }
                return true;
            });
        }
    });
    return 0;
}

/** Whether the upload this request was admitted for has written: null while none was admitted. Said by qs_quota_upload_keep(). */
function &qs_quota_upload_landed(): ?bool
{
    static $landed = null;
    return $landed;
}

/** Say that the upload has written: its place in the window is spent. */
function qs_quota_upload_keep(): void
{
    $landed = &qs_quota_upload_landed();
    $landed = true;
}

/**
 * The sentence a caller gets when the rate limit refuses them.
 */
function qs_quota_rate_message(int $wait): string
{
    $quota = qs_quota_config();

    return 'You have reached the upload limit for this period ('
        . $quota['rate_max_uploads'] . ' per '
        . qs_quota_period_phrase($quota['rate_period'])
        . '). Try again in ' . $wait . ' second' . ($wait === 1 ? '' : 's') . '.';
}

/**
 * A period in words. Whole hours, minutes and days read as such; anything else
 * stays in seconds rather than being rounded into a number that is not the one
 * being enforced.
 */
function qs_quota_period_phrase(int $seconds): string
{
    if ($seconds % 86400 === 0) {
        $n = intdiv($seconds, 86400);
        return $n === 1 ? 'day' : $n . ' days';
    }
    if ($seconds % 3600 === 0) {
        $n = intdiv($seconds, 3600);
        return $n === 1 ? 'hour' : $n . ' hours';
    }
    if ($seconds % 60 === 0) {
        $n = intdiv($seconds, 60);
        return $n === 1 ? 'minute' : $n . ' minutes';
    }
    return $seconds . ' seconds';
}

// ============================================================================
// The write rate — every command but a read, counted per account by the
// management dispatcher before the command runs
// ============================================================================

/**
 * The commands the write rate never counts: every command of these categories,
 * and the reads that share a category with writes. Every other command counts,
 * so a new command counts until it is declared a read here. The public command,
 * help, is answered before authentication and never reaches the count; it needs
 * no entry. The panel's batch
 * runner receives this list (qs_write_rate_panel()), so it counts what the
 * server counts.
 */
const QS_WRITE_RATE_READ_CATEGORIES = ['content.read', 'config.read'];
const QS_WRITE_RATE_READ_COMMANDS = [
    'listBackups', 'downloadExport', 'downloadBuild', 'getCommandHistory', 'listMembers',
    'getProjectRoster', 'listProjects', 'getLanguageList', 'listSiteTemplates',
    'listMyMemberships', 'listMyInvitations', 'listMyProposals',
];

/** Every command the write rate never counts, sorted. */
function qs_write_rate_reads(): array
{
    static $reads = null;
    if ($reads !== null) {
        return $reads;
    }
    if (!function_exists('loadCategoriesConfig')) {
        require_once __DIR__ . '/AuthManagement.php';
    }
    $reads      = QS_WRITE_RATE_READ_COMMANDS;
    $categories = loadCategoriesConfig();
    foreach (QS_WRITE_RATE_READ_CATEGORIES as $category) {
        foreach (($categories[$category]['commands'] ?? []) as $command) {
            $reads[] = $command;
        }
    }
    $reads = array_values(array_unique($reads));
    sort($reads);
    return $reads;
}

/** Does this command count against the write rate? */
function qs_write_rate_counts(string $command): bool
{
    return !in_array($command, qs_write_rate_reads(), true);
}

/**
 * What a command weighs, and the one place that says it: 1 for each the write rate counts, 0 for a read.
 *
 * An account's windows and an agent's number are both counted by it, in one
 * unit, so that what is left of the one can be told from what is left of the other.
 */
function qs_command_weight(string $command): int
{
    return qs_write_rate_counts($command) ? 1 : 0;
}

/**
 * Every command of a project that weighs something, by its name, with its category's name: whoever may run none of them changes
 * nothing there.
 *
 * @return array<string, string>
 */
function qs_changing_commands(): array
{
    qs_write_rate_reads();      // it loads the categories
    $changing = [];
    foreach (loadCategoriesConfig() as $category => $definition) {
        foreach (($definition['scope'] ?? 'project') === 'global' ? [] : ($definition['commands'] ?? []) as $command) {
            if (qs_command_weight($command) > 0) {
                $changing[$command] = $category;
            }
        }
    }
    return $changing;
}

/**
 * Where each window of the write rate stands for one account — read only.
 * $data and $now let the admission compute it inside the store's lock.
 *
 * @return list<array{max_commands:int, period_seconds:int, used:int, remaining:int, reset:int, resets_at:int, start:int}>
 */
function qs_write_rate_status(string $userId, ?array $data = null, ?int $now = null): array
{
    $now  ??= time();
    $data ??= $userId === '' ? [] : qs_rate_store_read($userId);
    $out    = [];
    foreach (qs_quota_config()['write_rate'] as $w) {
        $state = qs_rate_window_state($data['write'][(string)$w['period_seconds']] ?? null,
            $w['max_commands'], $w['period_seconds'], $now);
        $out[] = ['max_commands' => $w['max_commands'], 'period_seconds' => $w['period_seconds']] + $state;
    }
    return $out;
}

/** A window as an answer or the panel states it: its size, what is left, when it frees. */
function qs_write_rate_public(array $status): array
{
    return array_map(static fn($s) => [
        'max_commands'   => $s['max_commands'],
        'period_seconds' => $s['period_seconds'],
        'remaining'      => $s['remaining'],
        'reset'          => $s['reset'],
        'resets_at'      => gmdate('c', $s['resets_at']),
    ], $status);
}

/**
 * What the panel needs on load: every window as it stands, the batch runner's
 * patience, and the commands that never count. No window = the rate is off and
 * the panel shows nothing.
 */
function qs_write_rate_panel(string $userId): array
{
    return [
        'windows'      => qs_write_rate_public(qs_write_rate_status($userId)),
        'wait_seconds' => qs_quota_config()['write_rate_wait'],
        'reads'        => qs_write_rate_reads(),
        // Names this account in the browser's own storage (the batch runner's
        // kept steps), without putting its id there.
        'account'      => substr(qs_quota_user_key($userId), 0, 16),
    ];
}

/**
 * How an agent stands against the number its person gave it: that number, what its commands weighed since it began, and what is left; no number, and nothing said to be left, when it has none. Read only: asking spends nothing.
 *
 * What was spent is counted whether there is a number or not, and is never taken
 * down: a number given later, raised or lowered finds the true total.
 *
 * @param array{id: string, name: string, budget: int|null} $agent as qs_caller_agent() answers it
 * @param array|null $data its person's rate data, or null to read them
 * @return array{budget: int|null, spent: int, left: int|null}
 */
function qs_agent_pace(string $userId, array $agent, ?array $data = null): array
{
    $spent = qs_rate_agent_entry($data ?? qs_rate_store_read($userId), $agent['id'])['spent'];
    return [
        'budget' => $agent['budget'],
        'spent'  => $spent,
        'left'   => $agent['budget'] === null ? null : max(0, $agent['budget'] - $spent),
    ];
}

/**
 * Admit one command against the caller's write rate, and an agent's against the
 * number its person gave it. The management dispatcher runs it once the caller is
 * authenticated and allowed the command, before the command runs:
 *
 *   - a read, or a caller with no id: null, nothing counted, no header. So is any
 *     command of a person's on an install with no window;
 *   - there is room: the command is counted in every window, and in the agent's
 *     entry when one calls (whatever it then answers), the RateLimit headers say
 *     what is left, null. An agent's answer says what it cost too (ApiResponse);
 *   - an agent has reached its number: nothing counted, the headers, and the 403,
 *     which no wait lifts, so it says none, whatever the windows hold;
 *   - a window is full: nothing counted, the headers, Retry-After, and the 429
 *     naming the window that frees last.
 *
 * The windows and the agent's entry are one change under one lock: a command
 * refused by either counts in neither, and commands sent at once never pass
 * either. Both are counted by what the command weighs (qs_command_weight()).
 *
 * A store that cannot be written enforces nothing rather than refusing everything,
 * but for an agent held to a number: its change is refused (500), or a full disk
 * would lift the number, and PHP's error log names the folder.
 *
 * @param array{id: string, name: string, budget: int|null}|null $agent as qs_caller_agent() answers it, null when a person calls
 */
function qs_write_rate_admit(string $userId, string $command, ?array $agent): ?ApiResponse
{
    $weight = qs_command_weight($command);
    if ($weight === 0 || $userId === '' || ($agent === null && qs_quota_config()['write_rate'] === [])) {
        return null;
    }
    $result = qs_rate_store_mutate($userId, static function (array &$data) use ($agent, $weight): array {
        $now    = time();
        $status = qs_write_rate_status('', $data, $now);
        $pace   = $agent === null ? null : qs_agent_pace('', $agent, $data);
        $spent  = $pace !== null && $pace['left'] !== null && $pace['left'] < $weight;
        $full   = array_values(array_filter($status, static fn($s) => $s['remaining'] < $weight));
        if ($spent || $full !== []) {
            return ['status' => $status, 'pace' => $pace, 'spent' => $spent, 'full' => $full];
        }
        foreach ($status as $s) {
            $data['write'][(string)$s['period_seconds']] = ['start' => $s['start'], 'count' => $s['used'] + $weight];
        }
        if ($agent !== null) {
            $entry = qs_rate_agent_entry($data, $agent['id']);
            qs_rate_agent_write($data, $agent['id'], ['spent' => $entry['spent'] + $weight] + $entry, $now);
        }
        return ['status' => qs_write_rate_status('', $data, $now), 'pace' => $agent === null ? null : qs_agent_pace('', $agent, $data),
            'spent' => false, 'full' => []];
    });
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    if (!is_array($result)) {
        // Nothing was counted. With a number that is a refusal, and of 0 the usual one: there is nothing to count.
        if (($agent['budget'] ?? null) === null) {
            return null;
        }
        if ($agent['budget'] > 0) {
            require_once __DIR__ . '/dataFolders.php';
            qs_data_folder_note('cache/rate');
            return ApiResponse::create(500, 'quota.agent_not_counted')
                ->withMessage('This change could not be counted against the number you were given, so it was not made: nothing was changed. '
                    . 'Tell the person you work for if it happens again.');
        }
        $result = ['status' => [], 'pace' => qs_agent_pace($userId, $agent), 'spent' => true, 'full' => []];
    }

    qs_write_rate_send_headers($result['status'], $result['pace']);
    if ($result['spent']) {
        return ApiResponse::create(403, 'quota.agent_budget_reached')
            ->withMessage(qs_agent_budget_message($result['pace']))
            ->withData($result['pace']);
    }
    if ($result['full'] === []) {
        if ($agent !== null) {
            ApiResponse::costs(qs_command_cost($weight, $result['status'], $result['pace']));
        }
        return null;
    }

    $full = $result['full'];
    usort($full, static fn($a, $b) => $b['reset'] <=> $a['reset']);
    $binding = $full[0];
    if (!headers_sent()) {
        header('Retry-After: ' . $binding['reset']);
    }
    return ApiResponse::create(429, 'quota.rate_limited')
        ->withMessage(qs_write_rate_message($binding))
        ->withData([
            'retry_after' => $binding['reset'],
            'resets_at'   => gmdate('c', $binding['resets_at']),
            'window'      => ['max_commands' => $binding['max_commands'], 'period_seconds' => $binding['period_seconds']],
            'windows'     => qs_write_rate_public($result['status']),
        ]);
}

/**
 * What a counted command cost an agent, for the `cost` of its answer (ApiResponse::costs()): the unit, what this one weighed, what it may still spend, and when more comes.
 *
 * `left` is the least of what its number leaves and what its person's windows
 * leave. `resets_in` is null while its number is the lesser, since no wait gives
 * more of it; else the seconds before the window that holds it is whole again.
 *
 * @param list<array{remaining: int, reset: int}> $status the windows, this command counted
 * @param array{left: int|null} $pace the agent's standing, this command counted
 * @return array{unit: string, spent: int, left: int|null, resets_in: int|null}
 */
function qs_command_cost(int $weight, array $status, array $pace): array
{
    // The window with the least left, and of two alike the one that frees last.
    usort($status, static fn($a, $b) => [$a['remaining'], $b['reset']] <=> [$b['remaining'], $a['reset']]);
    $window = $status[0] ?? null;
    if ($window !== null && $pace['left'] !== null && $pace['left'] <= $window['remaining']) {
        $window = null;
    }
    return [
        'unit'      => 'change',
        'spent'     => $weight,
        'left'      => $window === null ? $pace['left'] : $window['remaining'],
        'resets_in' => $window === null ? null : $window['reset'],
    ];
}

/** What an agent is told once its number is reached: to stop changing, and whom to ask. @param array{budget: int|null, spent: int} $pace */
function qs_agent_budget_message(array $pace): string
{
    $count = static fn(int $n): string => number_format($n) . ($n === 1 ? ' change' : ' changes');
    return ($pace['budget'] === 0
            ? 'You were given no change to make, so this one was not made: nothing was changed.'
            : 'You were given ' . $count((int)$pace['budget']) . ' to make and have made ' . number_format($pace['spent']) . ', so this one was not made: nothing was changed.')
        . ' Stop changing, and tell the person you work for: they alone can raise the number, and waiting does not. You may go on reading.';
}

/**
 * The allowance on a counted command's answer, in the two fields of the IETF
 * RateLimit header draft: `RateLimit-Policy` names each window ("3600";q=1000;
 * w=3600) and `RateLimit` says what is left of it and in how many seconds it
 * frees ("3600";r=937;t=1380). A window is named by its period. An agent held to
 * a number reads it first, under the name "agent", with no period and no time
 * ("agent";q=100, then "agent";r=63): it never frees by itself.
 *
 * @param array{budget: int|null, left: int|null}|null $pace the standing of the agent that calls, null when a person does
 */
function qs_write_rate_send_headers(array $status, ?array $pace = null): void
{
    $numbered = $pace !== null && $pace['budget'] !== null;
    if (($status === [] && !$numbered) || headers_sent()) {
        return;
    }
    $policy = $numbered ? ['"agent";q=' . $pace['budget']] : [];
    $left   = $numbered ? ['"agent";r=' . $pace['left']] : [];
    foreach ($status as $s) {
        $name     = '"' . $s['period_seconds'] . '"';
        $policy[] = $name . ';q=' . $s['max_commands'] . ';w=' . $s['period_seconds'];
        $left[]   = $name . ';r=' . $s['remaining'] . ';t=' . $s['reset'];
    }
    header('RateLimit-Policy: ' . implode(', ', $policy));
    header('RateLimit: ' . implode(', ', $left));
    // A caller on an allowed origin can read them only when they are exposed;
    // an origin that is not allowed never gets this far.
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        header('Access-Control-Expose-Headers: RateLimit, RateLimit-Policy, Retry-After', false);
    }
}

/** The sentence a caller gets when the write rate refuses them. */
function qs_write_rate_message(array $window): string
{
    $wait = (int)$window['reset'];
    $in   = $wait < 120
        ? $wait . ' second' . ($wait === 1 ? '' : 's')
        : (int)ceil($wait / 60) . ' minutes';
    return 'You have reached this server\'s limit of ' . number_format((int)$window['max_commands'])
        . ' changes per ' . qs_quota_period_phrase((int)$window['period_seconds'])
        . '. It frees at ' . gmdate('H:i:s', (int)$window['resets_at']) . ' UTC, in ' . $in . '.';
}
