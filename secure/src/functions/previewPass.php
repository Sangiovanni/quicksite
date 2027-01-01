<?php
/**
 * previewPass.php — how a project's host knows who reads its pages, where the installation declares its hosts
 * (previewHosts.php): a ticket, then a pass. And how an agent, a program that calls for a person, reads the pages of its projects,
 * on every installation.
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
 * of three KINDS, written in it: `tab`, for a page opened in a tab; `editor`, for the panel's own request and the frame it shows;
 * `agent`, for an agent.
 *
 * AN AGENT'S (qs_preview_link()). Its token goes in no address and in no browser, and no page is served to it. So it asks a
 * command for a link, an address that holds a ticket of its kind, and whoever opens the link first, within its minute, has the
 * pass: the engine cannot tell whose program or browser that is, and ties the ticket to none. What bounds it:
 *
 *   - the ticket and the pass hold the agent's id beside its person's, and one of this kind that holds none is nobody's: the
 *     caller they make is that agent (QuickSite\Caller), so whose the project is is asked for the two of them, at every request.
 *     The agent ended, or the project no longer its own or its person's, the next request is refused;
 *   - they hold a digest of the credential the link was asked with too, and open nothing once the agent has called with another
 *     (qs_agent_passes_follow()): it may go on under its id with a new one, the former taken back;
 *   - it opens the project's pages and files, to read, and no address of the editor's (surfaceB.php);
 *   - an agent's tickets and passes are counted apart, each agent's own: it never takes one of its person's away;
 *   - on an installation of one address its cookie goes to that project's addresses alone, and it speaks only where the user
 *     interface recognized nobody.
 *
 * WHAT IS KEPT is a small file each, in <secure>/tmp/preview-passes/, and never the ticket's or the pass's own value:
 *
 *   t-<SHA-256 of the value>.json                a ticket; a tab's holds the digest its browser answers for
 *   p-<person>-<SHA-256 of the value>.json       a pass
 *   e-<person>                                   when that person's own passes were last ended (qs_passes_end())
 *   a-<person>-<agent>                           the same, of one of their agents
 *   c-<person>-<agent>.json                      a digest of the credential that agent last called with, and when it came with it first
 *   .lock                                        held while one of these is noted (qs_agent_passes_follow())
 *   w-<random>                                   a file being written, or a ticket being spent
 *
 * <person> is the first 16 characters of the SHA-256 of their user id, <agent> of the agent's: it finds their passes at once, and no
 * name in the folder holds an id. A pass's value begins with the person's, so that its file is opened by its name, at every request,
 * without a look at the folder. Reading the folder grants nothing. A file that cannot be read, or is not of its shape, opens nothing
 * and is removed.
 *
 * Nothing here asks who somebody is, nor decides whose a project is: it keeps what the engine has just been told.
 */

declare(strict_types=1);

require_once __DIR__ . '/previewHosts.php';
require_once __DIR__ . '/jsonIo.php'; // qs_json_file_bytes

/** Where they are kept, from the secure folder. */
const QS_PASS_FOLDER = 'tmp/preview-passes';

/** The kinds, each with the bare name of its cookie. */
const QS_PASS_COOKIES = ['tab' => 'qs_preview', 'editor' => 'qs_preview_e', 'agent' => 'qs_preview_a'];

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

/** The same, of one agent: counted apart from its person's, and from every other agent's. */
const QS_AGENT_TICKETS_EACH = 5;
const QS_AGENT_PASSES_EACH = 10;

/** One spent ticket in this many also sweeps the folder, and the most files such a sweep removes. */
const QS_PASS_SWEEP_ONE_IN = 20;
const QS_PASS_SWEEP_MOST = 500;

/**
 * How long a file of no pass and no ticket stays, in seconds: one a stopped request left half written, and the mark of an
 * ending, which matters to the requests that were under way with it.
 */
const QS_PASS_LEFTOVER_SECONDS = 300;

/**
 * How long what is asked with an agent's credential may be open, in seconds, whatever `pass_minutes` says. A credential noted longer ago
 * than this is noted again at a call, and one noted twice as long ago is past its time, as is the mark of its end.
 */
const QS_PASS_CREDENTIAL_SECONDS = 60 * QS_PASS_MINUTES_MAX + QS_TICKET_SECONDS;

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

/** What stands for a person in a file's name: the start of a hash of their user id. An agent's id is written the same way. */
function qs_pass_person(string $userId): string
{
    return substr(hash('sha256', $userId), 0, 16);
}

/** The name of the file that says when somebody's passes were last ended: a person's own, or those of one of their agents. */
function qs_pass_mark(string $userId, ?string $agent): string
{
    return $agent === null ? 'e-' . qs_pass_person($userId) : 'a-' . qs_pass_person($userId) . '-' . qs_pass_person($agent);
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
    if ($bytes !== null && @file_put_contents($written, $bytes) === strlen($bytes) && qs_pass_put($written, $folder . '/' . $name)) {
        return true;
    }
    @unlink($written);
    qs_pass_folder_note();
    return false;
}

/** Put a file written whole at its name, over the one that stands there; false when it cannot be. Windows lets nobody replace one that another request reads just now: tried again. */
function qs_pass_put(string $written, string $file): bool
{
    for ($try = 0; !($put = @rename($written, $file)) && $try < QS_PASS_TRIES; $try++) {
        usleep(QS_PASS_TRY_WAIT);
    }
    return $put;
}

/**
 * Do what must be done of the folder by one request at a time (`.lock`), and answer what it answers; null when no turn can be had.
 *
 * @param \Closure(): mixed $do which asks for no other turn
 */
function qs_pass_in_turn(string $folder, \Closure $do): mixed
{
    $turn = @fopen($folder . '/.lock', 'c');
    if ($turn === false || !flock($turn, LOCK_EX)) {
        return null;
    }
    try {
        return $do();
    } finally {
        flock($turn, LOCK_UN);
        fclose($turn);
    }
}

/**
 * What a ticket's or a pass's file holds, or null when it is not there, cannot be read or is not of its shape; such a file is
 * removed.
 *
 * An agent's id, with the digest of its credential, is there for its kind and for no other: a file of that kind without them is not of
 * its shape, nor is another's with one of them.
 *
 * @param bool $pass a pass's file, which also says when it ends
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser?: string|null, ends?: int, agent?: string, credential?: string}|null
 *         recognized: when the request that made the ticket began, before the user interface named them;
 *         browser: a tab's ticket's digest (qs_ask_begin()), null in the others'; agent, credential: the agent's id, and the digest of
 *         the credential it asked with (qs_agent_credential()), in its kind's alone
 */
function qs_pass_file(string $file, bool $pass): ?array
{
    $text = @file_get_contents($file);
    if ($text === false) {
        return null;
    }
    $holds = json_decode($text, true);
    $agents = is_array($holds) && ($holds['kind'] ?? null) === 'agent';
    $whole = is_array($holds)
        && array_diff_key($holds, ['user_id' => 1, 'project' => 1, 'kind' => 1, 'recognized' => 1, 'made' => 1, 'session_ends' => 1] + ($pass ? ['ends' => 1] : ['browser' => 1]) + ($agents ? ['agent' => 1, 'credential' => 1] : [])) === []
        && is_string($holds['user_id'] ?? null) && $holds['user_id'] !== ''
        && is_string($holds['project'] ?? null) && $holds['project'] !== ''
        && is_string($holds['kind'] ?? null) && isset(QS_PASS_COOKIES[$holds['kind']])
        && (is_float($holds['recognized'] ?? null) || is_int($holds['recognized'] ?? null))
        && is_int($holds['made'] ?? null)
        && (!$agents || (is_string($holds['agent'] ?? null) && $holds['agent'] !== ''))
        && (!$agents || (is_string($holds['credential'] ?? null) && preg_match('/^[0-9a-f]{64}\z/', $holds['credential']) === 1))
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

/**
 * What a small file of the folder holds; null when it is not there, false when it is and cannot be read. Where a file opens and its
 * reading fails, PHP answers an empty text: one that has a size was not read.
 */
function qs_pass_text(string $file): string|null|false
{
    $text = @file_get_contents($file);
    if ($text !== false && $text !== '') {
        return $text;
    }
    clearstatcache(true, $file);
    return file_exists($file) ? ($text === '' && @filesize($file) === 0 ? '' : false) : null;
}

/** Whether a person's own passes, or one of their agents', were ended (qs_passes_end()) since a moment: what was recognized before it counts no more. */
function qs_pass_ended_since(string $folder, string $userId, float $since, ?string $agent = null): bool
{
    $ended = qs_pass_text($folder . '/' . qs_pass_mark($userId, $agent));
    if ($ended === false && $agent !== null) {
        // An agent's that is there and cannot be read may be a later one: the log says which folder to repair.
        qs_pass_folder_note();
        return true;
    }
    return is_string($ended) && (float) $ended >= $since;
}

/** The name of the file that says which credential an agent last called with. */
function qs_pass_credential_file(string $userId, string $agent): string
{
    return 'c-' . qs_pass_person($userId) . '-' . qs_pass_person($agent) . '.json';
}

/**
 * What stands for the credential an agent's request came with: a digest, with the agent's id, of what its Authorization header holds
 * after the scheme. The same credential reads the same in every request, however the header is spaced; an implementation that knows its
 * agents by something else than this header gives one word for all of them.
 */
function qs_agent_credential(\QuickSite\Caller $caller): string
{
    $sent = trim($caller->userRequest->headers['authorization'] ?? '');
    return hash('sha256', $caller->agent['id'] . "\n" . (string) preg_replace('/^\S+\s+/', '', $sent));
}

/**
 * What is noted of the credential an agent last called with: its digest, and when the request that noted it began. Null when nothing is,
 * or nothing of its shape; false when it is there and cannot be read. What the agent had opened opens in neither case.
 *
 * @return array{credential: string, at: float}|null|false
 */
function qs_agent_credential_noted(string $userId, string $agent): array|null|false
{
    $text = qs_pass_text(SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER . '/' . qs_pass_credential_file($userId, $agent));
    if (!is_string($text)) {
        return $text;
    }
    $noted = json_decode($text, true);
    [$credential, $at] = [$noted['credential'] ?? null, $noted['at'] ?? null];
    return is_string($credential) && (is_float($at) || is_int($at)) ? ['credential' => $credential, 'at' => (float) $at] : null;
}

/** Whether a credential, by its digest, is the one its agent last called with. */
function qs_agent_credential_stands(string $userId, string $agent, #[\SensitiveParameter] string $credential): bool
{
    $noted = qs_agent_credential_noted($userId, $agent);
    return is_array($noted) && $noted['credential'] === $credential;
}

/**
 * An agent calls, by a request the user interface has just named it in: the credential it comes with is noted, where another was or none.
 * What was asked with another opens nothing from then on (qs_pass_by_last_credential()).
 *
 * The engine knows an agent by its id, and an agent may go on under its id with another credential, the former one dead: what the former
 * one opened would then be read on, by whoever held it, since the agent has its projects again. An implementation says so as it
 * happens (qs_agent_previews_end()); where it says nothing, this sees it, at the first request the new credential makes.
 *
 * A request of the former one may still be under way, and come here last. So a note says when its request began, and one is made at a
 * time: the later request stays, whichever writes last, since whoever was recognized by the former credential began before anybody had
 * the next.
 *
 * It costs one look at a small file at each request of an agent's. One is written at its first, at its first with another credential, and
 * once more where it was written so long ago that it would come to its time before what this request may ask for.
 */
function qs_agent_passes_follow(\QuickSite\Caller $caller): void
{
    [$userId, $agent, $mine] = [$caller->userId, $caller->agent['id'], qs_agent_credential($caller)];
    $name = qs_pass_credential_file($userId, $agent);
    if (qs_agent_credential_stands($userId, $agent, $mine) && (int) @filemtime(SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER . '/' . $name) + QS_PASS_CREDENTIAL_SECONDS > time()) {
        return;
    }
    $folder = qs_pass_folder();
    if ($folder === null) {
        return;
    }
    $done = qs_pass_in_turn($folder, static function () use ($folder, $userId, $agent, $mine, $name): bool {
        $began = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $noted = qs_agent_credential_noted($userId, $agent);
        // A moment ahead of now was written before the clock was set back, and stops nobody.
        $late = is_array($noted) && $noted['at'] > $began && $noted['at'] <= microtime(true);
        // What is there and cannot be read may be a later call's.
        return $noted !== false && ($late || qs_pass_ended_since($folder, $userId, $began, $agent) || qs_pass_write($folder, $name, ['credential' => $mine, 'at' => $began]));
    });
    if ($done === true) {
        qs_passes_sweep(false, QS_PASS_SWEEP_MOST);
        return;
    }
    // No link is made then, and the log says which folder to repair.
    qs_pass_folder_note();
    $noted = qs_agent_credential_noted($userId, $agent);
    if (is_array($noted) && $noted['credential'] !== $mine) {
        error_log('QuickSite: an agent came with another access, and what the former one had opened could not be closed: each opens one project until its own time is over.');
    }
}

/**
 * Whether a ticket or a pass was asked with the credential its agent last called with; a person's holds none, and is not concerned. Null
 * when that cannot be told, nothing being noted or read just now: it opens nothing then either, and may open again.
 *
 * @param array<string, mixed> $held of its shape (qs_pass_file())
 */
function qs_pass_by_last_credential(#[\SensitiveParameter] array $held): ?bool
{
    if ($held['kind'] !== 'agent') {
        return true;
    }
    $noted = qs_agent_credential_noted($held['user_id'], $held['agent']);
    return is_array($noted) ? $noted['credential'] === $held['credential'] : null;
}

/**
 * Whom a ticket or a pass stands for, as QuickSite\Caller takes it (fromPass(), takePass()): the person, and the agent that reads for
 * them, null when they read themselves; null for nobody. The one place where the kind and the agent's id are read together: an
 * agent's with no id is nobody's, never its person's.
 *
 * @param array<string, mixed>|null $held what qs_ticket_spend() or qs_pass_read() answered
 * @return array{user_id: string, agent: string|null}|null
 */
function qs_pass_holder(#[\SensitiveParameter] ?array $held): ?array
{
    if ($held === null || ($held['kind'] === 'agent') !== isset($held['agent'])) {
        return null;
    }
    return ['user_id' => $held['user_id'], 'agent' => $held['agent'] ?? null];
}

/**
 * Make a ticket to a project's preview for the caller, and return its value: what the browser carries to the project's host.
 * Null when it cannot be written, or when the caller has signed out meanwhile, or the credential their agent called with was taken back.
 *
 * The caller is one the user interface named in this very request, on the panel's host: a caller known by a pass makes none. An
 * agent (qs_caller_agent()) makes one of its own kind and no other, which holds its id, and a person none of that kind: a ticket
 * of another kind holds a user id alone, and would open the project to the agent as to its person. That the project is among
 * theirs is the caller's code to have asked (qs_caller_projects()).
 *
 * @param string      $kind    one of QS_PASS_COOKIES
 * @param string|null $browser a tab's alone: the digest the project's host gave the panel for the browser that asked (qs_ask_begin())
 */
function qs_ticket_make(\QuickSite\Caller $caller, string $project, string $kind, ?string $browser = null): ?string
{
    $agent = $caller->agent['id'] ?? null;
    if ($caller->userId === null || $caller->byPass || !isset(QS_PASS_COOKIES[$kind]) || ($kind === 'agent') !== ($agent !== null) || ($kind === 'tab') !== ($browser !== null)) {
        throw new \LogicException('A ticket is made for somebody the user interface has just named, of one of its kinds: an agent\'s for an agent, and nothing else for it; a tab\'s for one browser.');
    }
    // The credential an agent asks with was noted as its request began, or the log said why not (qs_agent_passes_follow()). Where it is
    // noted no more, another has called since, or its access was taken back: it is given none, and nothing of the folder is touched.
    if ($agent !== null && !qs_agent_credential_stands($caller->userId, $agent, qs_agent_credential($caller))) {
        return null;
    }
    $folder = qs_pass_folder();
    if ($folder === null) {
        return null;
    }
    $now = time();
    $recognized = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $now);

    // Theirs, the oldest first, an agent's own when it asks; every ticket past its time goes on the way.
    $theirs = [];
    foreach (qs_pass_names($folder, 't-') as $name) {
        $held = qs_pass_file($folder . '/' . $name, false);
        if ($held === null) {
            continue;
        }
        if ($held['made'] + QS_TICKET_SECONDS < $now) {
            @unlink($folder . '/' . $name);
        } elseif ($held['user_id'] === $caller->userId && ($held['agent'] ?? null) === $agent) {
            $theirs[$name] = $held['recognized'];
        }
    }
    qs_pass_keep($folder, $theirs, ($agent === null ? QS_TICKETS_EACH : QS_AGENT_TICKETS_EACH) - 1);

    $value = bin2hex(random_bytes(32));
    $name = 't-' . hash('sha256', $value) . '.json';
    $written = qs_pass_write($folder, $name, ['user_id' => $caller->userId, 'project' => $project, 'kind' => $kind, 'recognized' => $recognized, 'made' => $now,
        // Null: the implementation cannot tell, or sets no limit. The pass then lasts its own time.
        'session_ends' => $caller->endsIn === null ? null : $now + $caller->endsIn, 'browser' => $browser] + ($agent === null ? [] : ['agent' => $agent, 'credential' => qs_agent_credential($caller)]));
    if (!$written) {
        return null;
    }
    // A sign-out that ran beside this request has looked at the folder already: its mark says so. So has an agent's end.
    if (qs_pass_ended_since($folder, $caller->userId, $recognized, $agent)) {
        @unlink($folder . '/' . $name);
        return null;
    }
    return $value;
}

/**
 * The address an agent opens to look at a page of a project as it is now: it works once, within a minute, for whoever opens it
 * first, and then opens the project's pages and files to them for a while. What the command getPreviewLink answers.
 *
 * It holds a ticket (qs_ticket_make()), the first and only thing of its query, and never the agent's token. Whoever has it has what it
 * opens: it is said in the answer to the agent, and nowhere else.
 *
 * That the project is the agent's and its person's is the command's gate's to have asked, and it is asked again as the address is opened.
 *
 * @param string $path the page's path under the project's address, as an address holds it, each segment encoded, with no slash first: '' for the first page
 * @return array{address: string, opens_within: int, lasts: int}|array{refused: string}
 *         opens_within: how long it waits, in seconds; lasts: how long it then opens the project, at most;
 *         refused: `no_host` when the project can have no host of its own where the installation declares them, so that its pages are shown nowhere;
 *         `not_kept` when the ticket cannot be written, which PHP's error log then says, or the agent has ended meanwhile
 */
function qs_preview_link(\QuickSite\Caller $caller, string $project, string $path = ''): array
{
    // In the characters a browser sends, and with no part a browser would step out of the project by, as a tab's address (AdminRouter::openPreview()).
    if (preg_match('#^(?:[!-~]*)\z#', $path) !== 1 || strpbrk($path, '?#\\') !== false || str_starts_with($path, '/') || preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|\z)#i', $path) === 1) {
        throw new \LogicException('A preview\'s link is composed for a page\'s path under its project, as an address holds it.');
    }
    if (!qs_project_has_host($project)) {
        return ['refused' => 'no_host'];
    }
    $ticket = qs_ticket_make($caller, $project, 'agent');
    if ($ticket === null) {
        return ['refused' => 'not_kept'];
    }
    return ['address' => qs_project_base($project) . '/p/' . $project . '/' . $path . '?_qs_ticket=' . $ticket, 'opens_within' => QS_TICKET_SECONDS, 'lasts' => min(qs_pass_seconds(), $caller->endsIn ?? PHP_INT_MAX)];
}

/** How long a pass lasts, in seconds, when the session it comes from lasts longer. */
function qs_pass_seconds(): int
{
    return 60 * (qs_hosts()['pass_minutes'] ?? QS_PASS_MINUTES);
}

/**
 * Spend a ticket: what it holds, once, or null when the value names no ticket, or one past its time, of another project, of
 * none of the kinds, asked for by another browser than the one that brings it, or by an agent that has called with another
 * credential since. Whatever the answer, a ticket presented is gone:
 * so a value is brought here once, with every kind that may come in where it was found, and its own kind is read in the answer.
 *
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser: string|null, agent?: string, credential?: string}|null
 */
function qs_ticket_spend(#[\SensitiveParameter] mixed $value, string $project, string ...$kinds): ?array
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
    return $ticket !== null && $ticket['project'] === $project && in_array($ticket['kind'], $kinds, true) && $ticket['made'] + QS_TICKET_SECONDS >= time()
        && ($ticket['browser'] === null || qs_ask_answered($ticket['browser'])) && qs_pass_by_last_credential($ticket) === true ? $ticket : null;
}

/**
 * Make the pass a spent ticket gives: its value, for the cookie, and how many seconds it lasts. Null when it cannot be written,
 * when the session it came from has ended, or when the person has signed out, or their agent ended, since the ticket was made.
 *
 * @param array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, browser: string|null, agent?: string, credential?: string} $ticket what qs_ticket_spend() answered
 * @return array{value: string, seconds: int}|null
 */
function qs_pass_make(#[\SensitiveParameter] array $ticket): ?array
{
    $folder = qs_pass_folder();
    if ($folder === null) {
        return null;
    }
    $now = time();
    $ends = min($now + qs_pass_seconds(), $ticket['session_ends'] ?? PHP_INT_MAX);
    if ($ends <= $now) {
        return null;
    }
    $agent = $ticket['agent'] ?? null;
    $person = qs_pass_person($ticket['user_id']);
    $theirs = [];
    foreach (qs_pass_names($folder, "p-$person-") as $name) {
        $held = qs_pass_file($folder . '/' . $name, true);
        if ($held === null) {
            continue;
        }
        if ($held['ends'] <= $now) {
            @unlink($folder . '/' . $name);
        } elseif (($held['agent'] ?? null) === $agent) {
            $theirs[$name] = $held['recognized'];
        }
    }
    qs_pass_keep($folder, $theirs, ($agent === null ? QS_PASSES_EACH : QS_AGENT_PASSES_EACH) - 1);

    $value = $person . bin2hex(random_bytes(32));
    $name = "p-$person-" . hash('sha256', $value) . '.json';
    if (!qs_pass_write($folder, $name, array_replace(array_diff_key($ticket, ['browser' => 1]), ['made' => $now, 'ends' => $ends]))) {
        return null;
    }
    if (qs_pass_ended_since($folder, $ticket['user_id'], $ticket['recognized'], $agent)) {
        @unlink($folder . '/' . $name);
        return null;
    }
    return ['value' => $value, 'seconds' => $ends - $now];
}

/**
 * The pass a value names, for a project and of a kind, while it lasts, and an agent's while the agent calls with the credential it was
 * asked with: past either, it is removed. Null otherwise. A value that names a pass of another project, or of another kind, is nothing
 * here, and that pass is left as it is.
 *
 * @return array{user_id: string, project: string, kind: string, recognized: float, made: int, session_ends: int|null, ends: int, name: string, agent?: string, credential?: string}|null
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
    $last = qs_pass_by_last_credential($pass);
    if ($pass['ends'] <= time() || $last === false) {
        @unlink($file);
        return null;
    }
    return $last === true ? $pass + ['name' => $name] : null;
}

/** Take one pass away (qs_pass_read()): its project is no longer its person's, or its agent's. */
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
 * Their agents' stay: an agent is no session of the person's, and what it opened ends with it, which is asked at every request. Those
 * of one agent are ended here when it is named: its credential was taken back, and its id goes on (qs_agent_previews_end()).
 *
 * A person deleted is ended here too (qs_person_gone()), their agents' with their own. Where the installation declares its hosts the
 * mark stays then as well: it holds a time, under the start of a hash.
 *
 * What cannot be taken away, in a folder the server closed, is said in the log: it opens its project until its own time is over.
 *
 * @param string|null $agent one of their agents, by its id: what it opened, and nothing else
 * @param bool        $whole a person deleted: what each of their agents opened too
 */
function qs_passes_end(string $userId, ?string $agent = null, bool $whole = false): void
{
    $who = $agent === null ? 'somebody signed out, changed their password or was deleted' : 'an agent\'s access was taken back';
    $folder = qs_pass_folder();
    if ($folder === null) {
        // Nothing is there, and no ticket can be made; or tmp/ cannot be searched, and what is in it opens nothing until it can.
        if (is_dir(SECURE_FOLDER_PATH . '/tmp') && !is_dir(SECURE_FOLDER_PATH . '/tmp/.')) {
            error_log('QuickSite: ' . $who . ' while what opens their previews could not be looked at: once the folder is open again, it opens them until its own time is over.');
        }
        return;
    }
    // The mark first, then the look at the folder: what is written after the look meets the mark. On an installation of one address
    // nobody has a ticket or a pass of their own to end, and a person who is gone leaves no mark there. An agent's is written in its turn:
    // a sweep that has judged the one before it takes it away by its name.
    $marked = $folder . '/w-' . bin2hex(random_bytes(16));
    $mark = static fn (): bool => @file_put_contents($marked, sprintf('%.6F', microtime(true))) !== false && qs_pass_put($marked, $folder . '/' . qs_pass_mark($userId, $agent));
    if ($agent !== null ? !(qs_pass_in_turn($folder, $mark) ?? $mark()) : qs_hosts() !== null && !$mark()) {
        @unlink($marked);
        qs_pass_folder_note();
    }
    $theirs = [];
    foreach (['p-' . qs_pass_person($userId) . '-', 't-'] as $start) {
        foreach (qs_pass_names($folder, $start) as $name) {
            $held = qs_pass_file($folder . '/' . $name, $start !== 't-');
            // A pass that cannot be read just now is one of theirs all the same, by its name.
            if ($held === null ? $start !== 't-' : $held['user_id'] === $userId && ($whole || ($held['agent'] ?? null) === $agent)) {
                $theirs[] = $name;
            }
        }
    }
    // What is noted of an agent's credential goes with what was asked with it.
    foreach (qs_pass_names($folder, 'c-' . qs_pass_person($userId) . '-') as $name) {
        if ($whole || ($agent !== null && $name === qs_pass_credential_file($userId, $agent))) {
            $theirs[] = $name;
        }
    }
    if ($whole) {
        array_push($theirs, ...qs_pass_names($folder, 'a-' . qs_pass_person($userId) . '-'));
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
        error_log('QuickSite: ' . $who . ', and ' . count($theirs) . ' of what opens their previews could not be taken away: each opens one project until its own time is over.');
    }
}

/**
 * Whether the folder holds a pass or a ticket of a person or of an agent of theirs, past its time or not; true when it cannot be looked at, or one of its tickets cannot be read. It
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
    // A pass; or what is noted of an agent of theirs, the credential it last called with and the mark of an end.
    foreach (['p-', 'c-', 'a-'] as $start) {
        if (qs_pass_names($folder, $start . qs_pass_person($userId) . '-') !== []) {
            return true;
        }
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
        $noted = $kind === 'c-' || $kind === 'a-';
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
            $ends = (int) @filemtime($file) + ($noted ? 2 * QS_PASS_CREDENTIAL_SECONDS : QS_PASS_LEFTOVER_SECONDS);
        }
        if ($ends > $now) {
            continue;
        }
        if ($count['removed'] >= $most) {
            break;
        }
        // What is noted of an agent may be written again as this looks: judged once more in its turn, and taken away there.
        $gone = !$noted || $dryRun ? $dryRun || @unlink($file) || !file_exists($file) : qs_pass_in_turn($folder, static function () use ($file, $now): ?bool {
            clearstatcache(true, $file);
            return (int) @filemtime($file) + 2 * QS_PASS_CREDENTIAL_SECONDS > $now ? null : @unlink($file) || !file_exists($file);
        });
        if ($gone === null) {
            continue;
        }
        if ($gone) {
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
        static fn (string $name): bool => str_starts_with($name, $start) && preg_match('/^(t-[0-9a-f]{64}\.json|p-[0-9a-f]{16}-[0-9a-f]{64}\.json|e-[0-9a-f]{16}|a-[0-9a-f]{16}-[0-9a-f]{16}|c-[0-9a-f]{16}-[0-9a-f]{16}\.json|w-[0-9a-f]{32})\z/', $name) === 1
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
 * of the domain can write one there. On an installation of one address, an agent's alone is used, for some of the host's addresses
 * (qs_pass_cookie_path()), and that prefix is for a cookie of them all: it has none.
 */
function qs_pass_cookie_name(string $kind): string
{
    return (qs_hosts() !== null && qs_pass_cookie_secure($kind) ? '__Host-' : '') . QS_PASS_COOKIES[$kind];
}

/**
 * Whether a kind's cookie is marked `Secure` here: wherever a browser keeps one marked so (qs_secure_cookie_here()); an agent's, over
 * HTTPS alone. A program that keeps cookies as well as a browser holds it, and most send none marked so over plain HTTP, on a
 * computer's own names either: the pass would be lost there, for a mark that protects nothing.
 */
function qs_pass_cookie_secure(string $kind): bool
{
    return $kind === 'agent' ? qs_request_is_https() : qs_secure_cookie_here();
}

/**
 * The addresses a browser sends a pass's cookie to: a project's own host whole, which answers for that project alone; on an
 * installation of one address, the project's own addresses, so that neither the panel, nor a command, nor another project gets it.
 */
function qs_pass_cookie_path(string $project): string
{
    return qs_hosts() !== null ? '/' : (PUBLIC_FOLDER_SPACE === '' ? '' : '/' . PUBLIC_FOLDER_SPACE) . '/p/' . $project;
}

/**
 * The value of the Set-Cookie line that gives a browser its pass, or takes it back (a value of '' and no second).
 *
 * The editor's is read inside a frame of the panel's page. Where the two hosts are of two domains, a browser gives a frame no cookie but one marked
 * `SameSite=None; Secure; Partitioned`: kept for that host as the panel's page shows it, and for nothing else. Where no `Secure`
 * cookie can be, `SameSite=Lax` reaches the frame between names of one domain alone. The tab's is the host's own, `SameSite=Lax`,
 * and so is an agent's, a page opened by its address too.
 *
 * Written here and not by setcookie(), which knows no `Partitioned` on every PHP this runs on.
 */
function qs_pass_cookie_line(string $kind, #[\SensitiveParameter] string $value, int $seconds, string $path = '/'): string
{
    $secure = qs_pass_cookie_secure($kind);
    return qs_pass_cookie_name($kind) . '=' . $value . '; Max-Age=' . $seconds . '; Path=' . $path . '; HttpOnly'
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
 * Every pass of these kinds this request carries, as its cookies hold them: each value sent under their names, and not the first of a name
 * alone, since a page can write a cookie of the same name for the domain it shares with others, which the browser may send before.
 *
 * @return list<array{kind: string, value: string}>
 */
function qs_pass_cookies(string ...$kinds): array
{
    $names = [];
    foreach ($kinds as $kind) {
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
