<?php
/**
 * previewPass.php — how a project's host knows who reads its pages, where the installation declares its hosts
 * (previewHosts.php): a ticket, then a pass.
 *
 * The panel's session is a cookie of the panel's host, which no other host receives. So the engine carries what the user
 * interface answered there to one project's host, for a short time:
 *
 *   A TICKET is made at the panel's host, for somebody identify() has just named and a project of theirs. It opens nothing. It
 *   serves once, within a minute, at that project's host alone, and a tab's, which travels in an address, in the browser that
 *   began the way alone (qs_ask_begin()). There it becomes
 *   A PASS, a cookie of that host: it opens that one project's pages and files, to read, until it ends. Whose project it is is
 *   asked of the user interface at every request (surfaceB.php), so a pass never outlives a removal from the project.
 *
 * A pass lasts `pass_minutes` (hosts.php), and never past the end of the session it came from, as identify() told it. Each is one
 * of two KINDS, written in it: `tab`, for a page opened in a tab; `editor`, for the panel's own request and the frame it shows.
 *
 * WHAT IS KEPT is a small file each, in <secure>/tmp/preview-passes/, and never the ticket's or the pass's own value:
 *
 *   t-<SHA-256 of the value>.json                a ticket; a tab's holds the digest its browser answers for
 *   p-<person>-<SHA-256 of the value>.json       a pass
 *   e-<person>                                   when that person's passes were last ended (qs_passes_end())
 *   w-<random>                                   a file being written, or a ticket being spent
 *
 * <person> is the first 16 characters of the SHA-256 of their user id: it finds their passes at once, and no name in the folder
 * holds a user id. A pass's value begins with it, so that its file is opened by its name, at every request, without a look at
 * the folder. Reading the folder grants nothing. A file that cannot be read, or is not of its shape, opens nothing and is removed.
 *
 * Nothing here asks who somebody is, nor decides whose a project is: it keeps what the engine has just been told.
 */

declare(strict_types=1);

require_once __DIR__ . '/previewHosts.php';
require_once __DIR__ . '/jsonIo.php'; // qs_json_file_bytes

/** Where they are kept, from the secure folder. */
const QS_PASS_FOLDER = 'tmp/preview-passes';

/** The kinds, each with the bare name of its cookie. */
const QS_PASS_COOKIES = ['tab' => 'qs_preview', 'editor' => 'qs_preview_e'];

/** How long a ticket may wait to be spent, in seconds. */
const QS_TICKET_SECONDS = 60;

/**
 * The cookie a project's host gives a browser it sends to the panel for a ticket: its bare name, which ends with the start of its
 * value's digest, so that tabs opened at once have one each; and how long it is kept, in seconds, a sign-in on the way included.
 * One that has gone meanwhile costs the way a second time, unseen. The most of them one browser holds: a way begun and never ended
 * leaves its own, and a web server refuses a request whose cookies are too long.
 */
const QS_ASK_COOKIE = 'qs_preview_ask_';
const QS_ASK_SECONDS = 600;
const QS_ASK_MOST = 10;

/** The most tickets and the most passes one person holds: one more, and the oldest goes. */
const QS_TICKETS_EACH = 20;
const QS_PASSES_EACH = 50;

/** One spent ticket in this many also sweeps the folder, and the most files such a sweep removes. */
const QS_PASS_SWEEP_ONE_IN = 20;
const QS_PASS_SWEEP_MOST = 500;

/**
 * How long a file of no pass and no ticket stays, in seconds: one a stopped request left half written, and the mark of an
 * ending, which matters to the requests that were under way with it.
 */
const QS_PASS_LEFTOVER_SECONDS = 300;

/** How many times a file is asked for again that Windows lets nobody move or remove while another request reads it, and the wait between, in microseconds. */
const QS_PASS_TRIES = 20;
const QS_PASS_TRY_WAIT = 5000;

/**
 * Says in PHP's error log that the folder cannot be used, and what repairs it, as for every data folder (dataFolders.php): loaded
 * for that alone, since each file of a page comes through here.
 */
function qs_pass_folder_note(): void
{
    require_once __DIR__ . '/dataFolders.php';
    qs_data_folder_note(QS_PASS_FOLDER);
}

/** The folder, made when it is not there; null when it cannot be, which the log then says. */
function qs_pass_folder(): ?string
{
    $folder = SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER;
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
        qs_pass_folder_note();
        return null;
    }
    return $folder;
}

/** What stands for a person in a file's name: the start of a hash of their user id. */
function qs_pass_person(string $userId): string
{
    return substr(hash('sha256', $userId), 0, 16);
}

/**
 * Write a file whole, so that whoever reads the folder meanwhile sees it as it is or not at all; false when it cannot be, which
 * the log then says.
 *
 * @param array<string, mixed> $holds
 */
function qs_pass_write(string $folder, string $name, #[\SensitiveParameter] array $holds): bool
{
    $written = $folder . '/w-' . bin2hex(random_bytes(16));
    $bytes = qs_json_file_bytes($holds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($bytes !== null && @file_put_contents($written, $bytes) === strlen($bytes) && @rename($written, $folder . '/' . $name)) {
        return true;
    }
    @unlink($written);
    qs_pass_folder_note();
    return false;
}

/**
 * What a ticket's or a pass's file holds, or null when it is not there, cannot be read or is not of its shape; such a file is
 * removed.
 *
 * @param bool $pass a pass's file, which also says when it ends
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser?: string|null, ends?: int}|null
 *         recognized: when the request that made the ticket began, before the user interface named them;
 *         browser: a tab's ticket's digest (qs_ask_begin()), null in the editor's
 */
function qs_pass_file(string $file, bool $pass): ?array
{
    $text = @file_get_contents($file);
    if ($text === false) {
        return null;
    }
    $holds = json_decode($text, true);
    $whole = is_array($holds)
        && array_diff_key($holds, ['user_id' => 1, 'project' => 1, 'kind' => 1, 'recognized' => 1, 'made' => 1, 'session_ends' => 1] + ($pass ? ['ends' => 1] : ['browser' => 1])) === []
        && is_string($holds['user_id'] ?? null) && $holds['user_id'] !== ''
        && is_string($holds['project'] ?? null) && $holds['project'] !== ''
        && is_string($holds['kind'] ?? null) && isset(QS_PASS_COOKIES[$holds['kind']])
        && (is_float($holds['recognized'] ?? null) || is_int($holds['recognized'] ?? null))
        && is_int($holds['made'] ?? null)
        && array_key_exists('session_ends', $holds) && ($holds['session_ends'] === null || is_int($holds['session_ends']))
        && ($pass ? is_int($holds['ends'] ?? null)
            : array_key_exists('browser', $holds) && ($holds['kind'] === 'tab' ? is_string($holds['browser']) && preg_match('/^[0-9a-f]{64}\z/', $holds['browser']) === 1 : $holds['browser'] === null));
    if (!$whole) {
        @unlink($file);
        return null;
    }
    $holds['recognized'] = (float) $holds['recognized'];
    return $holds;
}

/** Whether a person's passes were ended (qs_passes_end()) since a moment: what was recognized before it counts no more. */
function qs_pass_ended_since(string $folder, string $userId, float $since): bool
{
    $ended = @file_get_contents($folder . '/e-' . qs_pass_person($userId));
    return $ended !== false && (float) $ended >= $since;
}

/**
 * Make a ticket to a project's preview for the caller, and return its value: what the browser carries to the project's host.
 * Null when it cannot be written, or when the caller has signed out meanwhile.
 *
 * The caller is one the user interface named in this very request, on the panel's host: a caller known by a pass makes none, and an
 * agent (qs_caller_agent()) none either, since a pass holds a user id alone and would open the project as its person. That
 * the project is among theirs is the caller's code to have asked (qs_caller_projects()).
 *
 * @param string      $kind    `tab` or `editor`
 * @param string|null $browser a tab's alone: the digest the project's host gave the panel for the browser that asked (qs_ask_begin())
 */
function qs_ticket_make(\QuickSite\Caller $caller, string $project, string $kind, ?string $browser = null): ?string
{
    if ($caller->userId === null || $caller->byPass || $caller->agent !== null || !isset(QS_PASS_COOKIES[$kind]) || ($kind === 'tab') !== ($browser !== null)) {
        throw new \LogicException('A ticket is made for somebody the user interface has just named, and for no agent of theirs, of one of its kinds, a tab\'s for one browser.');
    }
    $folder = qs_pass_folder();
    if ($folder === null) {
        return null;
    }
    $now = time();
    $recognized = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $now);

    // Theirs, the oldest first; every ticket past its time goes on the way.
    $theirs = [];
    foreach (qs_pass_names($folder, 't-') as $name) {
        $held = qs_pass_file($folder . '/' . $name, false);
        if ($held === null) {
            continue;
        }
        if ($held['made'] + QS_TICKET_SECONDS < $now) {
            @unlink($folder . '/' . $name);
        } elseif ($held['user_id'] === $caller->userId) {
            $theirs[$name] = $held['recognized'];
        }
    }
    qs_pass_keep($folder, $theirs, QS_TICKETS_EACH - 1);

    $value = bin2hex(random_bytes(32));
    $name = 't-' . hash('sha256', $value) . '.json';
    $written = qs_pass_write($folder, $name, ['user_id' => $caller->userId, 'project' => $project, 'kind' => $kind, 'recognized' => $recognized, 'made' => $now,
        // Null: the implementation cannot tell, or sets no limit. The pass then lasts its own time.
        'session_ends' => $caller->endsIn === null ? null : $now + $caller->endsIn, 'browser' => $browser]);
    if (!$written) {
        return null;
    }
    // A sign-out that ran beside this request has looked at the folder already: its mark says so.
    if (qs_pass_ended_since($folder, $caller->userId, $recognized)) {
        @unlink($folder . '/' . $name);
        return null;
    }
    return $value;
}

/**
 * Spend a ticket: what it holds, once, or null when the value names no ticket, or one past its time, of another project, of
 * the other kind, or asked for by another browser than the one that brings it. Whatever the answer, a ticket presented is gone.
 *
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser: string|null}|null
 */
function qs_ticket_spend(#[\SensitiveParameter] mixed $value, string $project, string $kind): ?array
{
    $folder = SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER;
    if (!is_string($value) || preg_match('/^[0-9a-f]{64}\z/', $value) !== 1) {
        return null;
    }
    // Whoever renames the file has the ticket: of two requests at once, one. A file that another request reads just now may
    // not be moved on Windows: asked again, while it is there.
    $file = $folder . '/t-' . hash('sha256', $value) . '.json';
    $mine = $folder . '/w-' . bin2hex(random_bytes(16));
    for ($try = 0; !($taken = @rename($file, $mine)) && $try < QS_PASS_TRIES; $try++) {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            break;
        }
        usleep(QS_PASS_TRY_WAIT);
    }
    if (!$taken) {
        return null;
    }
    $ticket = qs_pass_file($mine, false);
    @unlink($mine);
    if (random_int(1, QS_PASS_SWEEP_ONE_IN) === 1) {
        qs_passes_sweep(false, QS_PASS_SWEEP_MOST);
    }
    return $ticket !== null && $ticket['project'] === $project && $ticket['kind'] === $kind && $ticket['made'] + QS_TICKET_SECONDS >= time()
        && ($ticket['browser'] === null || qs_ask_answered($ticket['browser'])) ? $ticket : null;
}

/**
 * Make the pass a spent ticket gives: its value, for the cookie, and how many seconds it lasts. Null when it cannot be written,
 * when the session it came from has ended, or when the person has signed out since the ticket was made.
 *
 * @param array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser: string|null} $ticket what qs_ticket_spend() answered
 * @return array{value: string, seconds: int}|null
 */
function qs_pass_make(#[\SensitiveParameter] array $ticket): ?array
{
    $folder = qs_pass_folder();
    if ($folder === null) {
        return null;
    }
    $now = time();
    $ends = min($now + 60 * (qs_hosts()['pass_minutes'] ?? QS_PASS_MINUTES), $ticket['session_ends'] ?? PHP_INT_MAX);
    if ($ends <= $now) {
        return null;
    }
    $person = qs_pass_person($ticket['user_id']);
    $theirs = [];
    foreach (qs_pass_names($folder, "p-$person-") as $name) {
        $held = qs_pass_file($folder . '/' . $name, true);
        if ($held === null) {
            continue;
        }
        if ($held['ends'] <= $now) {
            @unlink($folder . '/' . $name);
        } else {
            $theirs[$name] = $held['recognized'];
        }
    }
    qs_pass_keep($folder, $theirs, QS_PASSES_EACH - 1);

    $value = $person . bin2hex(random_bytes(32));
    $name = "p-$person-" . hash('sha256', $value) . '.json';
    if (!qs_pass_write($folder, $name, array_replace(array_diff_key($ticket, ['browser' => 1]), ['made' => $now, 'ends' => $ends]))) {
        return null;
    }
    if (qs_pass_ended_since($folder, $ticket['user_id'], $ticket['recognized'])) {
        @unlink($folder . '/' . $name);
        return null;
    }
    return ['value' => $value, 'seconds' => $ends - $now];
}

/**
 * The pass a value names, for a project and of a kind, while it lasts; null otherwise. A value that names a pass of another
 * project, or of the other kind, is nothing here, and that pass is left as it is.
 *
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, ends: int, name: string}|null
 *         name: its file's, in the folder
 */
function qs_pass_read(#[\SensitiveParameter] mixed $value, string $project, string $kind): ?array
{
    if (!is_string($value) || preg_match('/^[0-9a-f]{80}\z/', $value) !== 1) {
        return null;
    }
    $name = 'p-' . substr($value, 0, 16) . '-' . hash('sha256', $value) . '.json';
    $file = SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER . '/' . $name;
    $pass = is_file($file) ? qs_pass_file($file, true) : null;
    if ($pass === null || $pass['project'] !== $project || $pass['kind'] !== $kind) {
        return null;
    }
    if ($pass['ends'] <= time()) {
        @unlink($file);
        return null;
    }
    return $pass + ['name' => $name];
}

/** Take one pass away (qs_pass_read()): its project is no longer its person's. */
function qs_pass_remove(array $pass): void
{
    @unlink(SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER . '/' . $pass['name']);
}

/**
 * End every pass of a person, and every ticket of theirs not spent yet: they have signed out, or changed their password
 * (accountDoor.php). A browser where they are still signed in takes another, unseen. A request under way that had
 * recognized them before this makes no more, whichever of the two finishes first (qs_pass_ended_since()): so the folder is made
 * for the mark when no ticket ever was, since such a request may be about to make the first.
 *
 * A person deleted is ended here too (qs_person_gone()). The mark stays then as well: it holds a time, under the start of a hash.
 *
 * What cannot be taken away, in a folder the server closed, is said in the log: it opens its project until its own time is over.
 */
function qs_passes_end(string $userId): void
{
    $folder = qs_pass_folder();
    if ($folder === null) {
        // Nothing is there, and no ticket can be made; or tmp/ cannot be searched, and what is in it opens nothing until it can.
        if (is_dir(SECURE_FOLDER_PATH . '/tmp') && !is_dir(SECURE_FOLDER_PATH . '/tmp/.')) {
            error_log('QuickSite: somebody signed out, changed their password or was deleted while what opens their previews could not be looked at: once the folder is open again, it opens them until its own time is over.');
        }
        return;
    }
    $person = qs_pass_person($userId);
    // The mark first, then the look at the folder: what is written after the look meets the mark.
    $marked = $folder . '/w-' . bin2hex(random_bytes(16));
    if (@file_put_contents($marked, sprintf('%.6F', microtime(true))) === false || !@rename($marked, $folder . '/e-' . $person)) {
        @unlink($marked);
        qs_pass_folder_note();
    }
    $theirs = qs_pass_names($folder, "p-$person-");
    foreach (qs_pass_names($folder, 't-') as $name) {
        if ((qs_pass_file($folder . '/' . $name, false)['user_id'] ?? null) === $userId) {
            $theirs[] = $name;
        }
    }
    // All of them at each try, so that a folder nothing can be taken from costs the wait of one file.
    for ($try = 0; $theirs !== [] && $try <= QS_PASS_TRIES; $try++) {
        if ($try > 0) {
            usleep(QS_PASS_TRY_WAIT);
        }
        foreach ($theirs as $at => $name) {
            clearstatcache(true, $folder . '/' . $name);
            if (@unlink($folder . '/' . $name) || !file_exists($folder . '/' . $name)) {
                unset($theirs[$at]);
            }
        }
    }
    if ($theirs !== []) {
        qs_pass_folder_note();
        error_log('QuickSite: somebody signed out, changed their password or was deleted, and ' . count($theirs) . ' of what opens their previews could not be taken away: each opens one project until its own time is over.');
    }
}

/**
 * Whether the folder holds a pass or a ticket of a person, past its time or not; true when it cannot be looked at, or one of its tickets cannot be read. It
 * changes nothing: a file that is not of its shape is left where it is, and is nobody's.
 */
function qs_passes_kept(string $userId): bool
{
    require_once __DIR__ . '/dataFolders.php';
    $folder = SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER;
    if (!qs_data_folder_is_open(QS_PASS_FOLDER, false) || (is_dir($folder) && !is_readable($folder))) {
        return true;
    }
    if (!is_dir($folder)) {
        return false;
    }
    if (qs_pass_names($folder, 'p-' . qs_pass_person($userId) . '-') !== []) {
        return true;
    }
    foreach (qs_pass_names($folder, 't-') as $name) {
        $text = @file_get_contents($folder . '/' . $name);
        if ($text === false && is_file($folder . '/' . $name)) {
            return true;
        }
        $holds = json_decode((string) $text, true);
        if (is_array($holds) && ($holds['user_id'] ?? null) === $userId) {
            return true;
        }
    }
    return false;
}

/**
 * Remove what is past its time from the folder: tickets, passes, and what no request finished. Each file is judged by what it
 * holds; one that is not of its shape goes.
 *
 * @param bool $dryRun only count
 * @param int  $most   how many it removes at most
 * @return array{held: int, removed: int, left: int} held: the tickets and passes there; left: what should have gone and could not
 */
function qs_passes_sweep(bool $dryRun = false, int $most = PHP_INT_MAX): array
{
    $folder = SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER;
    $count = ['held' => 0, 'removed' => 0, 'left' => 0];
    $now = time();
    foreach (is_dir($folder) ? qs_pass_names($folder, '') : [] as $name) {
        $file = $folder . '/' . $name;
        $kind = substr($name, 0, 2);
        if ($kind === 't-' || $kind === 'p-') {
            $count['held']++;
            if ($dryRun) {
                $text = json_decode((string) @file_get_contents($file), true);
                $ends = $kind === 'p-' ? ($text['ends'] ?? 0) : ($text['made'] ?? 0) + QS_TICKET_SECONDS;
            } else {
                $holds = qs_pass_file($file, $kind === 'p-');
                $ends = $holds === null ? 0 : ($holds['ends'] ?? $holds['made'] + QS_TICKET_SECONDS);
            }
        } else {
            $ends = (int) @filemtime($file) + QS_PASS_LEFTOVER_SECONDS;
        }
        if ($ends > $now) {
            continue;
        }
        if ($count['removed'] >= $most) {
            break;
        }
        if ($dryRun || @unlink($file) || !file_exists($file)) {
            $count['removed']++;
        } else {
            $count['left']++;
        }
    }
    return $count;
}

/**
 * The names of the folder's files that begin so, in their order, those the engine gives alone.
 *
 * @return list<string>
 */
function qs_pass_names(string $folder, string $start): array
{
    return array_values(array_filter(
        @scandir($folder) ?: [],
        static fn (string $name): bool => str_starts_with($name, $start) && preg_match('/^(t-[0-9a-f]{64}\.json|p-[0-9a-f]{16}-[0-9a-f]{64}\.json|e-[0-9a-f]{16}|w-[0-9a-f]{32})\z/', $name) === 1
    ));
}

/**
 * Leave so many of a person's files, the latest: the others go.
 *
 * @param array<string, float> $theirs name => when it was made
 */
function qs_pass_keep(string $folder, array $theirs, int $most): void
{
    asort($theirs);
    foreach (array_slice(array_keys($theirs), 0, max(0, count($theirs) - $most)) as $name) {
        @unlink($folder . '/' . $name);
    }
}

/**
 * Whether a cookie marked `Secure` is kept by the browser that receives this answer: over HTTPS, and on a computer's own names
 * (`localhost`, a name that ends in `.localhost`, a loopback address), which browsers trust over plain HTTP too. On any other
 * plain HTTP name a browser drops such a cookie without a word.
 */
function qs_secure_cookie_here(): bool
{
    if (qs_request_is_https()) {
        return true;
    }
    $name = (string) preg_replace('/:\d+\z/', '', qs_request_host());
    return $name === 'localhost' || str_ends_with($name, '.localhost') || $name === '[::1]' || preg_match('/^127(\.\d{1,3}){3}\z/', $name) === 1;
}

/**
 * The name of a kind's cookie on this host: with the `__Host-` prefix wherever a `Secure` cookie can be, so that no other name
 * of the domain can write one there.
 */
function qs_pass_cookie_name(string $kind): string
{
    return (qs_secure_cookie_here() ? '__Host-' : '') . QS_PASS_COOKIES[$kind];
}

/**
 * The value of the Set-Cookie line that gives a browser its pass, or takes it back (a value of '' and no second).
 *
 * The editor's is read inside a frame of the panel's page. Where the two hosts are of two domains, a browser gives a frame no cookie but one marked
 * `SameSite=None; Secure; Partitioned`: kept for that host as the panel's page shows it, and for nothing else. Where no `Secure`
 * cookie can be, `SameSite=Lax` reaches the frame between names of one domain alone. The tab's is the host's own, `SameSite=Lax`.
 *
 * Written here and not by setcookie(), which knows no `Partitioned` on every PHP this runs on.
 */
function qs_pass_cookie_line(string $kind, #[\SensitiveParameter] string $value, int $seconds): string
{
    $secure = qs_secure_cookie_here();
    return qs_pass_cookie_name($kind) . '=' . $value . '; Max-Age=' . $seconds . '; Path=/; HttpOnly'
        . ($secure ? '; Secure' : '') . ($secure && $kind === 'editor' ? '; SameSite=None; Partitioned' : '; SameSite=Lax');
}

/** The name of the cookie that answers for a digest (qs_ask_begin()), with the prefix a pass's has. */
function qs_ask_cookie_name(string $digest): string
{
    return (qs_secure_cookie_here() ? '__Host-' : '') . QS_ASK_COOKIE . substr($digest, 0, 8);
}

/** The value of the Set-Cookie line that gives a browser what answers for a digest, or takes it back (a value of '' and no second). */
function qs_ask_cookie_line(string $digest, #[\SensitiveParameter] string $value, int $seconds): string
{
    return qs_ask_cookie_name($digest) . '=' . $value . '; Max-Age=' . $seconds . '; Path=/; HttpOnly' . (qs_secure_cookie_here() ? '; Secure' : '') . '; SameSite=Lax';
}

/**
 * Begin a tab's way to the panel, at a project's host: a cookie of this host, whose value this browser alone will hold, and the
 * digest of that value, which goes to the panel and into the ticket.
 *
 * It ties a ticket to the browser that began the way, and not to a person: the digest travels in an address too, and an address
 * is anybody's to write. So the wall, against whoever wrote the link that is followed, is that a ticket is spent at the gate
 * before anything is shown (qs_surface_b_host_gate()). This cookie is a second one, against everybody else who reads the address
 * a ticket comes back in, since an address is seen in more places than one. That redirect is never loosened on its account.
 *
 * A browser that holds as many as it may gives them all back as it begins one more.
 *
 * @return array{digest: string, lines: list<string>} lines: the Set-Cookie lines' values
 */
function qs_ask_begin(): array
{
    $value = bin2hex(random_bytes(32));
    $digest = hash('sha256', $value);
    $start = qs_ask_cookie_name('');
    $back = [];
    foreach (qs_cookies_sent() as [$name]) {
        if (str_starts_with($name, $start) && preg_match('/^[0-9a-f]{8}\z/', $end = substr($name, strlen($start))) === 1) {
            $back[$name] = qs_ask_cookie_line($end, '', 0);
        }
    }
    return ['digest' => $digest, 'lines' => [...(count($back) >= QS_ASK_MOST ? array_values($back) : []), qs_ask_cookie_line($digest, $value, QS_ASK_SECONDS)]];
}

/** Whether the browser of this request is the one a digest was given for. */
function qs_ask_answered(string $digest): bool
{
    foreach (qs_cookies_sent() as [$name, $value]) {
        if ($name === qs_ask_cookie_name($digest) && hash_equals($digest, hash('sha256', $value))) {
            return true;
        }
    }
    return false;
}

/**
 * The cookies this request carries, each as it came: two of one name are two, where PHP keeps the first alone.
 *
 * @return list<array{0: string, 1: string}> name, value
 */
function qs_cookies_sent(): array
{
    $sent = $_SERVER['HTTP_COOKIE'] ?? '';
    return array_map(static function (string $pair): array {
        [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
        return [trim($name, " \t"), trim($value, " \t")];
    }, explode(';', is_string($sent) ? $sent : ''));
}

/**
 * Every pass this request carries, as its cookies hold them: each value sent under the two names, and not the first of a name
 * alone, since a page can write a cookie of the same name for the domain it shares with others, which the browser may send before.
 *
 * @return list<array{kind: string, value: string}>
 */
function qs_pass_cookies(): array
{
    $names = [];
    foreach (array_keys(QS_PASS_COOKIES) as $kind) {
        $names[qs_pass_cookie_name($kind)] = $kind;
    }
    $found = [];
    foreach (qs_cookies_sent() as [$name, $value]) {
        $kind = $names[$name] ?? null;
        if ($kind !== null && count($found) < QS_PASSES_EACH) {
            $found[] = ['kind' => $kind, 'value' => $value];
        }
    }
    return $found;
}
