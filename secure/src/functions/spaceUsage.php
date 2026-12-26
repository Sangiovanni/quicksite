<?php
require_once __DIR__ . '/utilsManagement.php'; // qs_json_write
/**
 * What a project takes on the disk: the one measure of it, the last one kept,
 * and who is told.
 *
 * The engine measures, and knows nothing more: whom a project's bytes are
 * charged to, and how much that person may hold, are the user interface's
 * (QuickSite\UserStorage). What this file measures goes three ways:
 *
 *   - to the user interface when it asks (qs_project_size()), as the shipped one
 *     does to answer the question before a write (quota.php, qs_storage_refusal()):
 *     the project the write lands in is then measured afresh. One with no limit asks
 *     for nothing, and nothing is walked before the write;
 *   - to the user interface, told what a project holds once a command that wrote or
 *     moved something in it, or freed a copy's worth of it, has ended, or as a page
 *     measures it, and what a person's own snippets hold once a command changed them;
 *   - to the panel's My total space and Builds (qs_person_space_report()), a row
 *     for each project the user interface says is charged to the caller.
 *
 * ── The measure that is kept ─────────────────────────────────────────────────
 *
 * Walking a project's folder takes a moment, so its last measure is kept, one
 * small file a project (<secure>/cache/space/), and read for QS_SPACE_CACHE_TTL
 * seconds. Three rules hold a kept measure never under what is on the disk by
 * more than what the engine does not know of:
 *
 *   1. A command that adds a copy's worth of bytes says so BEFORE the first of them,
 *      one that frees some once it has (qs_space_changed()): the measure is taken out
 *      at once, and the project measured once, as the request ends. A command cut
 *      short at any moment leaves no figure under the disk's.
 *   2. An upload and a small edit know their bytes, and come in series: what they
 *      wrote is added to the measure (qs_space_wrote(), qs_space_writes()), and told
 *      with it, the last measure and what was written since. A shrink takes nothing
 *      off: the figure is over until the next measure, never under. The first of them
 *      after the measure's time has its project measured again as the request ends,
 *      one folder at most. Every one says so before it writes, one that makes its files
 *      smaller or moves one too: what is moved while a folder is read may be seen in
 *      neither place.
 *   3. The set of projects is never kept: the user interface is asked for it
 *      every time, so a project made, deleted or handed over is counted, or not,
 *      from then on.
 *
 * What a page served at /p/ generates again (a project's own scripts) is of no
 * command, and says nothing here: it follows its source, and counts at the next
 * measure.
 *
 * ── Several requests at once ─────────────────────────────────────────────────
 *
 * The file holds, beside the measure or without one, a turn and the writers. Every
 * write of a project raises the turn as it begins and as it ends, and is among its
 * writers in between. So, and by no clock:
 *
 *   - a measure is kept only when the turn is still the one it began at, and nobody
 *     is writing: what a folder held before somebody wrote in it is never taken for
 *     what it holds after;
 *   - what an upload took out goes back, with its bytes, only when nothing else
 *     happened in the project meanwhile; otherwise the project is measured;
 *   - a measure that was overtaken is not told either: whoever overtook it measures
 *     as its own request ends, and tells;
 *   - whoever wrote tells what it leaves as its request ends, a file only moved included:
 *     somebody may have measured in the middle of it, and told that.
 *
 * Whoever ends last finds nobody beside it, and keeps a whole measure. A writer killed
 * outright never ends: it is forgotten after QS_SPACE_WRITER_TTL, and until then the
 * project is measured for whoever asks, and no measure of it kept.
 *
 * A measure is keyed by PROJECT: its size is the same number for whoever asks.
 * The files are the server's alone, and a request reads those of the projects it
 * was answered.
 *
 * ── What cannot be read has no size ──────────────────────────────────────────
 *
 * A folder PHP's account cannot read would count for nothing, and a size without it
 * reads as one. So a project that holds such a folder, or a person's own snippets
 * where theirs is, has no figure: none is kept, none is told to the user interface,
 * the panel says that it was not measured, and PHP's error log names the folder.
 */

require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // getDirectorySize

/**
 * Seconds a kept measure answers a page, and a question that brings bytes.
 *
 * Deliberately a constant rather than a config key: the value only trades "how old
 * may a byte count be" against "how often do we walk the disk", and `refresh=1`
 * already covers the impatient case. If this ever needs to differ per install, it
 * should become a real config knob rather than being edited here.
 */
const QS_SPACE_CACHE_TTL = 300;

/** Seconds after which a write that never said it ended is taken for one that was killed. */
const QS_SPACE_WRITER_TTL = 600;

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
 * Bytes of one person's own snippets, or null when their folder cannot be read.
 * They live outside every project, so no project's measure holds them. Measured on
 * every call: a few small files, not worth a measure kept that could go old.
 */
function qs_personal_snippets_space(string $userId): ?int {
    require_once __DIR__ . '/SnippetManagement.php';   // getPersonalSnippetsPath: the one rule for the folder
    $dir = $userId === '' ? null : getPersonalSnippetsPath($userId);
    if ($dir === null) {
        return 0;
    }
    $measure = qs_personal_snippets_open($dir) ? qs_tree_measure($dir) : ['bytes' => 0, 'unread' => $dir];
    if ($measure['unread'] === null) {
        return $measure['bytes'];
    }
    qs_data_folder_note($measure['unread']);
    return null;
}

/**
 * Measure ONE project. Never returns names of anything inside it — sizes and
 * counts only. (Backup names are not disclosed by the project-scoped report
 * either; an aggregate is not the place to introduce them.)
 *
 * @param string $project Validated project id
 * @return array{total:int,content:int,backups:array,exports:array,builds:array,unread:string|null} `unread` names a folder of it that could not be read: the sizes are then those of the rest
 */
function qs_measure_project(string $project): array {
    $dir     = SECURE_FOLDER_PATH . '/projects/' . $project;
    ['bytes' => $total, 'unread' => $unread] = qs_tree_measure($dir, QS_PROJECT_WRITE_SIDECARS);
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
        'unread'  => $unread,
    ];
}

/**
 * What a project takes, from the measure kept while it is fresh, otherwise measured now, and the user interface told.
 *
 * Best-effort like the resolver cache: any filesystem failure degrades to a live
 * measurement rather than an error — a slow answer beats a wrong one.
 *
 * @param string $project Validated project id
 * @param bool   $refresh Measure it now, whatever is kept
 * @return array The measure (its total and its content with what small edits have added since), plus 'cached', whether it was taken before this request, and 'measured_at'. With an 'unread', the sizes are no project's: a part of it could not be read, and nobody was told
 */
function qs_project_space(string $project, bool $refresh = false): array {
    $kept = $refresh ? null : qs_space_kept($project);
    if ($kept !== null) {
        return $kept;
    }
    $space = qs_space_measure($project);
    if ($space['unread'] === null && !$space['overtaken']) {
        qs_space_tell($project, (int) $space['total']);
    }
    return $space;
}

/**
 * Tell the user interface what a project holds, the whole of it, where it keeps people's storage: a fault of its changes nothing here.
 *
 * Another request may have told a later figure while this one was telling: so the project's file is read once it is told, and what is there is told in its turn when it is another, the measure kept, or with none the last one seen (qs_space_measure()). Nothing there says that a write has begun or ended since, and that nobody has measured after it yet: that one tells as its request ends, later than here. So no folder is walked to tell, and nobody waits for one.
 *
 * Three things may leave an older figure told last, until the project's next notice: a writer killed outright between its bytes and its telling; a file that cannot be written, which orders nothing; a hundred writes, each overtaking this same telling, after which it stops.
 */
function qs_space_tell(string $project, int $bytes): void {
    if (!qs_storage_kept()) {
        return;
    }
    for ($try = 0; $try < 100; $try++) {
        qs_user_note(static fn (\QuickSite\People $people) => $people->projectHolds($project, $bytes));
        // Read under the lock: a file held by another request reads as an empty one on Windows.
        $now = null;
        qs_space_entry_change($project, static function (array $entry) use (&$now): ?array {
            $now = $entry;
            return null;
        });
        $latest = isset($now['space']) ? qs_space_entry_figures($now)['total'] : ($now['seen'] ?? null);
        if ($latest === null || $latest === $bytes) {
            return;
        }
        $bytes = $latest;
    }
}

/**
 * The measure kept of a project, as qs_project_space() answers it: null when there is none, or it is past its time and $anyAge is false. One in a file nobody can write is none: no write could take it out.
 */
function qs_space_kept(string $project, bool $anyAge = false): ?array {
    $file  = qs_space_cache_file($project);
    $raw   = @file_get_contents($file);
    $state = qs_space_cache_entry_state($raw, time());
    if ($state !== 'fresh' && !($anyAge && $state === 'expired')) {
        return null;
    }
    $entry = json_decode($raw, true);
    if (!is_int($entry['turn'] ?? null) || !is_writable($file)) {
        return null;
    }
    return qs_space_entry_figures($entry) + ['cached' => !qs_space_measured_now($project)];
}

/**
 * Measure a project now: what qs_project_space() answers, nobody told. It is kept from then on, unless a folder of it could not be read, somebody is writing in the project, or it was overtaken: a write of the project began or ended while its folders were read, which 'overtaken' says.
 *
 * While somebody is writing, its total alone is noted, as `seen`: never a size to answer from, since that writer's bytes may be missing from it, but what qs_space_tell(), its one reader, tells again when it finds that it told an older one. A write that begins or ends takes it out, as it does a measure.
 */
function qs_space_measure(string $project): array {
    $turn = null;
    qs_space_entry_change($project, static function (array $entry) use (&$turn): array {
        $turn = $entry['turn'];
        return $entry;      // written, so that a file just made holds the turn
    });
    $space = qs_measure_project($project);
    qs_space_measured_now($project, true);
    $now   = time();
    $overtaken = false;
    if ($space['unread'] !== null) {
        require_once __DIR__ . '/dataFolders.php';
        qs_data_folder_note($space['unread']);
    } else {
        qs_space_entry_change($project, static function (array $entry) use ($project, $space, $now, $turn, &$overtaken): ?array {
            $overtaken = $entry['turn'] !== $turn;
            if ($overtaken) {
                return null;
            }
            if ($entry['writers'] !== []) {
                return ['seen' => (int) $space['total']] + qs_space_entry_bare($entry);
            }
            return [
                'project'    => $project,
                'stored_at'  => $now,
                'expires_at' => $now + QS_SPACE_CACHE_TTL,
                'space'      => $space,
                'grown'      => 0,
            ] + qs_space_entry_bare($entry);
        });
    }

    return $space + ['cached' => false, 'measured_at' => $now, 'overtaken' => $overtaken];
}

/** Whether this request measured a project itself: what a page says of its figures' age, and why it does not walk twice. */
function qs_space_measured_now(string $project, bool $yes = false): bool {
    static $measured = [];
    if ($yes) {
        $measured[$project] = true;
    }
    return isset($measured[$project]);
}

/**
 * What a project takes, in one number, for the user interface to ask: the shipped one counts somebody's projects by it (<secure>/user-examples/classes/Implementation.php), and one that keeps figures of its own learns by it of a project it was never told of. 0 for a project that isn't there.
 *
 * A project never measured is walked, once: nothing measured is never read as
 * nothing held. While a write that brings bytes into a project is asked about,
 * that project is measured afresh whatever is kept (qs_space_afresh()). Who asks is
 * answered, and told nothing beside: projectHolds() isn't called from here, so an
 * implementation may ask in the middle of any of its answers.
 *
 * A project that cannot be read whole answers its last measure, however old, or what
 * could be read of it where there is none: a question needs a number.
 *
 * @param bool $lastKnown answer from the last measure whatever its age, and walk no folder while there is one: for a question asked before almost every edit
 */
function qs_project_size(string $project, bool $lastKnown = false): int {
    if (!is_valid_project_name($project) || qs_space_cache_project_gone($project)) {
        return 0;
    }
    $afresh = &qs_space_afresh();
    $fresh  = ($afresh['project'] ?? null) === $project;
    if ($fresh && $afresh['total'] !== null) {
        return $afresh['total'];
    }
    $space = $fresh ? null : (qs_space_kept($project, $lastKnown) ?? ($lastKnown ? qs_space_taken_out($project) : null));
    $space ??= qs_space_measure($project);
    if ($space['unread'] !== null) {
        $space = qs_space_kept($project, true) ?? $space;
    }
    if ($fresh) {
        $afresh['total'] = (int) $space['total'];     // once a question, however often it is asked for
    }
    return (int) $space['total'];
}

/** The measure this request took out of a project it is writing in, as it was then: the last size known, for a question it asks in the middle; null when it took none. */
function qs_space_taken_out(string $project): ?array {
    $entry = qs_space_pending()['writes'][$project]['aside'] ?? null;
    return $entry === null ? null : qs_space_entry_figures($entry) + ['cached' => true];
}

/**
 * The project a write being asked about brings bytes into (qs_storage_refusal()): its size is measured afresh if the user interface asks for it, and only then, unless `total` says it already. Null while nothing is asked.
 *
 * @return array{project: string, total: int|null}|null
 */
function &qs_space_afresh(): ?array {
    static $asked = null;
    return $asked;
}

/** The file that keeps a project's measure. */
function qs_space_cache_file(string $project): string {
    return qs_space_cache_path() . '/' . $project . '.json';
}

/** A kept measure as it is read: the total and the content hold what small edits have added since it was taken. */
function qs_space_entry_figures(array $entry): array {
    $space = $entry['space'];
    $grown = max(0, (int) ($entry['grown'] ?? 0));
    $space['total']   = (int) ($space['total'] ?? 0) + $grown;
    $space['content'] = (int) ($space['content'] ?? 0) + $grown;
    $space['unread']  = null;     // one that could not be read whole is never kept
    return $space + ['measured_at' => (int) ($entry['stored_at'] ?? 0)];
}

/** What a project's file holds with no measure, kept or seen: its turn, and who is writing. */
function qs_space_entry_bare(array $entry): array {
    return ['turn' => $entry['turn'], 'writers' => $entry['writers']];
}

/**
 * Change what a project's file holds under the file's own lock, so that nobody writes back what another request has just replaced: the measure when there is one, whatever its age, the turn, and the writers still waited for.
 *
 * A file that is new, or holds no turn, begins at one drawn at random: it is never taken for the file that was there before.
 *
 * @param callable(array): (array|null) $change receives it, and returns what to keep, or null to leave it
 * @return bool whether the file could be opened, and $change was called
 */
function qs_space_entry_change(string $project, callable $change): bool {
    $dir = qs_space_cache_path();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log('[space-cache] mkdir failed: ' . $dir);
        return false;
    }
    $file = qs_space_cache_file($project);
    $handle = @fopen($file, 'c+b');
    if ($handle === false) {
        error_log('[space-cache] write failed: ' . $file);
        return false;
    }
    if (!flock($handle, LOCK_EX)) {
        // A disk that keeps no lock keeps no measure either.
        fclose($handle);
        error_log('[space-cache] lock failed: ' . $file);
        return false;
    }
    $entry = json_decode((string) stream_get_contents($handle), true);
    if (!is_array($entry) || !is_int($entry['turn'] ?? null) || !is_array($entry['writers'] ?? null)) {
        $entry = ['turn' => random_int(1, 2 ** 48), 'writers' => []];
    }
    $now = time();
    $entry['writers'] = array_filter($entry['writers'], static fn ($since): bool => is_int($since) && abs($now - $since) < QS_SPACE_WRITER_TTL);
    $next = $change($entry);
    if ($next !== null) {
        $bytes = json_encode($next, JSON_UNESCAPED_SLASHES);
        if ($bytes === false || !rewind($handle) || !ftruncate($handle, 0) || fwrite($handle, $bytes) !== strlen($bytes)) {
            // Half a measure reads as none (qs_space_cache_entry_state()): the next reader walks.
            ftruncate($handle, 0);
            error_log('[space-cache] write failed: ' . $file);
        }
        fflush($handle);
    }
    flock($handle, LOCK_UN);
    fclose($handle);
    return true;
}

/** Whether the user interface keeps people's storage: without it nothing is told, and nothing measured to be told. */
function qs_storage_kept(): bool {
    return (bool) qs_user_ask(static fn (\QuickSite\People $people): bool => $people->keepsStorage());
}

/**
 * Say that a command adds or frees a copy's worth of bytes in a project: an upload,
 * a backup, a restore, a build, a saved export, a deletion of one of them, a project
 * just made. Its kept measure is taken out at once, so nobody reads it any more, and
 * the project is measured once as the request ends (qs_space_settle()), whatever the
 * command did after.
 *
 * Whoever adds bytes says it before the first of them, once the question has been
 * answered: cut short in the middle, it has said it already. One that then knows how
 * many it wrote says so too (qs_space_wrote()), and no folder is walked for it.
 */
function qs_space_changed(string $project): void {
    $pending = &qs_space_pending();
    if ($project === '') {
        return;
    }
    if (isset($pending['writes'][$project])) {
        // Among the writers already, by small edits whose bytes are known: this one's are not.
        $pending['writes'][$project]['wrote'] = false;
        return;
    }
    $write = ['id' => bin2hex(random_bytes(6)), 'aside' => null, 'turn' => null, 'wrote' => false];
    // Where the user interface keeps no storage nothing is measured, and no writer waited for: a file of another time goes.
    $said = qs_storage_kept() && qs_space_entry_change($project, static function (array $entry) use (&$write): array {
        $write['aside'] = isset($entry['space']) ? $entry : null;
        $write['turn']  = ++$entry['turn'];
        $entry['writers'][$write['id']] = time();
        return qs_space_entry_bare($entry);
    });
    if (!$said) {
        @unlink(qs_space_cache_file($project));
    }
    $pending['writes'][$project] = $write;
}

/**
 * Say that a command which said it was writing (qs_space_changed()) has written, and how many bytes: an upload, which comes in a series. As the request ends they join the measure it took out, which is kept again and told with them. When it had none, or anything else happened in the project meanwhile, the project is measured as for any other command.
 */
function qs_space_wrote(string $project, int $bytes): void {
    $pending = &qs_space_pending();
    if (isset($pending['writes'][$project])) {
        $pending['writes'][$project]['wrote'] = true;
        qs_space_edited($project, $bytes);
    }
}

/**
 * Say that a command is about to write small files of a project, or to move one, and by how much they grow when it is known already: they know their bytes as an upload does, and take the measure out and give it back the same way.
 */
function qs_space_writes(string $project, int $growth = 0): void {
    $pending = &qs_space_pending();
    if ($project !== '' && !isset($pending['writes'][$project])) {
        qs_space_changed($project);
        $pending['writes'][$project]['wrote'] = true;
    }
    qs_space_edited($project, $growth);
}

/** Drop the measure of a project that is gone: nothing is left to measure, and its deletion is told by projectDeleted(). */
function qs_space_forget(string $project): void {
    @unlink(qs_space_cache_file($project));
    $pending = &qs_space_pending();
    unset($pending['writes'][$project], $pending['edited'][$project]);
}

/**
 * Say that a command may have written in a project, and by how much it grew: as the request ends the growth joins the kept measure, and the user interface is told; or the project is measured again, when no measure is kept or it is past its time.
 */
function qs_space_edited(string $project, int $growth = 0): void {
    if ($project !== '') {
        $pending = &qs_space_pending();
        $pending['edited'][$project] = ($pending['edited'][$project] ?? 0) + max(0, $growth);
    }
}

/** Say that a command changed a person's own snippets: what they hold is told as the request ends. */
function qs_space_person_changed(string $userId): void {
    if ($userId !== '') {
        $pending = &qs_space_pending();
        $pending['people'][$userId] = true;
    }
}

/** What this request changed on the disk, settled once as it ends. */
function &qs_space_pending(): array {
    static $pending = null;
    if ($pending === null) {
        $pending = ['writes' => [], 'edited' => [], 'people' => []];
        register_shutdown_function('qs_space_settle');
    }
    return $pending;
}

/**
 * As the request ends: measure what its command changed, or add what it wrote to the measure kept, and tell the user interface. A command that ran others, or changed a project ten times, settles once; one that failed or was refused settles too, on what is then on the disk.
 */
function qs_space_settle(): void {
    $pending = &qs_space_pending();
    ['writes' => $writes, 'edited' => $edited, 'people' => $people] = $pending;
    foreach (function_exists('qs_small_write_grown') ? qs_small_write_grown() : [] as $project => $bytes) {
        $edited[$project] = ($edited[$project] ?? 0) + $bytes;
    }
    // What a later step of the request's end still changes (a build cut short, whose
    // folder goes then) is settled by a call of its own.
    $pending = null;
    if (($writes === [] && $edited === [] && $people === []) || !qs_storage_kept()) {
        return;
    }
    // The command may have used up its time: the walk has its own, or what it wrote would be told to nobody.
    if (function_exists('set_time_limit')) {
        @set_time_limit((int) ini_get('max_execution_time'));
    }
    foreach (array_keys($writes + $edited) as $project) {
        $project = (string) $project;
        if (qs_space_cache_project_gone($project)) {
            continue;
        }
        $growth = $edited[$project] ?? 0;
        $write  = $writes[$project] ?? null;
        if ($write === null && $growth === 0 && qs_space_kept($project) !== null) {
            continue;
        }
        // The last measure and what was written since: the whole size still, which the next measure corrects.
        $holds = null;
        ($write === null && $growth === 0) || qs_space_entry_change($project, static function (array $entry) use ($write, $growth, &$holds): array {
            $measure = $entry;
            if ($write !== null) {
                $measure = $write['wrote'] && $write['turn'] === $entry['turn'] ? $write['aside'] : null;
                unset($entry['writers'][$write['id']]);
            }
            $entry['turn']++;
            $entry = qs_space_entry_bare($entry);
            if (!isset($measure['space']) || (int) $measure['expires_at'] < time()) {
                return $entry;
            }
            $measure['grown'] = max(0, (int) ($measure['grown'] ?? 0)) + $growth;
            $holds = qs_space_entry_figures($measure)['total'];
            return $entry + $measure;
        });
        if ($holds === null) {
            qs_project_space($project, true);
        } else {
            // Told where nothing grew too: a page may have measured in the middle of what was written or moved.
            qs_space_tell($project, $holds);
        }
    }
    foreach (array_keys($people) as $userId) {
        $userId = (string) $userId;
        $bytes  = qs_personal_snippets_space($userId);
        if ($bytes === null) {
            continue;
        }
        qs_user_note(static fn (\QuickSite\People $people) => $people->personHolds($userId, $bytes));
    }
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
 * it could not be read): 'unreadable'; 'none' (a turn, and no measure for now);
 * 'malformed' (empty, or not an entry with its expires_at and space); 'expired'
 * (its expires_at is past); else 'fresh',
 * the only one qs_project_space() answers from. An expired one still answers
 * qs_project_size() where the last measure known is enough. The operator's `cache-prune`
 * removes an expired entry, and the entry of a project that is gone, whatever
 * it holds.
 */
function qs_space_cache_entry_state($raw, int $now): string {
    if (!is_string($raw)) {
        return 'unreadable';
    }
    $entry = $raw === '' ? null : json_decode($raw, true);
    if (is_array($entry) && is_int($entry['turn'] ?? null) && !isset($entry['space'])) {
        return 'none';
    }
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
 * What the projects charged to a person take on the disk, all together and one
 * by one, against their total: the panel's My total space (the dashboard) and the
 * space of its Builds page. Null while the user interface keeps no storage.
 *
 * The rows are the projects the user interface says are charged to them
 * (UserStorage::storage()), each measured here: the engine keeps no list of
 * somebody's projects and learns no owner, and a project it does not hold is left
 * out. Somebody charged nothing gets a report with no project, their own snippets
 * alone in it, never a hint that other projects exist.
 *
 * The figures against the total are the user interface's own, so that the page and
 * a refusal say the same: `total` is everything that counts, this installation's
 * and what other apps hold (`others`, none as shipped). They are asked for again
 * when a project was measured again here, which it was told of.
 *
 * What could not be read has no size here: null for a project's own sizes, whose
 * `unread` is then true, and for the snippets'.
 *
 * Sizes come from the measures kept, so only byte counts can age, and $refresh
 * walks every project again.
 *
 * @return array<string, mixed>|null
 */
function qs_person_space_report(string $userId, bool $refresh = false): ?array {
    $ask = static fn (): ?array => qs_user_ask(static fn (\QuickSite\People $people): ?array => $people->storage($userId));
    $figure = $ask();
    if ($figure === null) {
        return null;
    }

    // A deleted project must not leave a measurement behind until its TTL lapses.
    qs_prune_space_cache();

    $projects   = [];
    $totContent = 0;
    $totBackups = 0;
    $totExports = 0;
    $totBuilds  = 0;
    $anyStale   = false;
    $measured   = false;

    foreach ($figure['charged'] as $project) {
        if (!is_valid_project_name($project) || qs_space_cache_project_gone($project)) {
            continue;
        }
        // Counted already as the user interface answered: not walked a second time.
        $counted = qs_space_measured_now($project);
        $space   = qs_project_space($project, $refresh && !$counted);

        $measured = $measured || (!$counted && !$space['cached']);
        if ($space['unread'] !== null) {
            $projects[] = [
                'project' => $project,
                'name'    => qs_project_display_name($project),
                'total'   => null,
                'content' => null,
                'unread'  => true,
            ];
            continue;
        }

        $totContent += (int)$space['content'];
        $totBackups += (int)$space['backups']['size'];
        $totExports += (int)$space['exports']['size'];
        $totBuilds  += (int)$space['builds']['size'];
        $anyStale = $anyStale || $space['cached'];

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

    // Personal snippets live outside every project; they are this person's bytes
    // and count in their total. Null where they cannot be read.
    $totSnippets = qs_personal_snippets_space($userId);

    if ($measured) {
        $figure = $ask() ?? $figure;
    }
    $used  = qs_storage_used($figure);
    $limit = $figure['total'];
    $free  = $limit === null ? 0 : max(0, $limit - $used);

    return [
        'total' => [
            'size'           => $used,
            'size_formatted' => qs_format_size($used),
        ],
        // One entry per segment of My total space's stacked bar on the
        // dashboard, each with its size and that size as read.
        'by_category' => [
            'content' => ['size' => $totContent, 'size_formatted' => qs_format_size($totContent)],
            'backups' => ['size' => $totBackups, 'size_formatted' => qs_format_size($totBackups)],
            'builds'  => ['size' => $totBuilds,  'size_formatted' => qs_format_size($totBuilds)],
            'exports' => ['size' => $totExports, 'size_formatted' => qs_format_size($totExports)],
            'snippets' => ['size' => $totSnippets, 'size_formatted' => $totSnippets === null ? null : qs_format_size($totSnippets)],
        ],
        // What other apps hold against the same total, one entry each, named by the
        // user interface: a segment and a line of its own.
        'others' => array_map(static fn (array $entry): array => [
            'label'          => $entry['label'],
            'size'           => $entry['amount'],
            'size_formatted' => qs_format_size($entry['amount']),
        ], array_slice($figure['used'], 1)),
        // The total this person is held to, and what is left of it. `configured` is
        // false where they have no limit, as shipped: there is no remaining figure
        // to state at all, and the dashboard hides the row rather than inventing one.
        'quota' => [
            'configured'      => $limit !== null,
            'limit'           => $limit ?? 0,
            'limit_formatted' => $limit !== null ? qs_format_size($limit) : null,
            'free'            => $free,
            'free_formatted'  => $limit !== null ? qs_format_size($free) : null,
            'over'            => $limit !== null && $used > $limit,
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

/**
 * Everything that counts against a person's total, every app together, from the figure the user interface answered.
 *
 * @param array{used: list<array{label: string, amount: int}>} $figure
 */
function qs_storage_used(array $figure): int {
    $used = array_sum(array_column($figure['used'], 'amount'));
    return is_int($used) ? $used : PHP_INT_MAX;
}
