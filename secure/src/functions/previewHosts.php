<?php
/**
 * previewHosts.php — the hosts of an installation: which one a request is at, and which one each project's pages have.
 *
 * ONE FILE SAYS THEM, <secure>/management/config/hosts.php (its example, beside it, says what each key holds). With no such
 * file an installation has one address: the panel, the commands and every project's pages answer on the host each request
 * names, and nothing here changes anything. With one, a project's pages answer on that project's own host and nowhere else,
 * the panel and the commands on the panel's host and nowhere else (qs_hosts_bind()): a browser then keeps a project's page
 * apart from the panel, and from every other project's, as it keeps two sites apart.
 *
 * A FILE THAT IS THERE IS NEVER READ AS ABSENT. One that cannot be read, or that holds anything but what its example says,
 * stops every request, with one line in PHP's error log that names the file and the key, never the value: read as absent, a
 * typing error would put the panel and every project back on one address without a word.
 *
 * A HOST IS COMPARED ONCE NORMALIZED, the request's and the file's by one function (qs_host_normalized()). The request's is
 * its own Host header alone: no header about another host (X-Forwarded-Host and its kind) is read, and a Host that is no
 * host's name is nobody's. The name the web server would give in its place is not read either: it is often the panel's.
 *
 * PRE-INIT SAFE: it needs SECURE_FOLDER_PATH and nothing else of init.php, which calls it before anything of the request is
 * read. The file is the installation's: no command writes it, no archive holds it, and a build carries neither it nor this
 * file, so a built site answers on whatever host serves it.
 */

declare(strict_types=1);

require_once __DIR__ . '/requestRuntime.php';  // qs_request_is_https(), qs_https_only(), qs_request_origin()
require_once __DIR__ . '/opcacheHygiene.php';  // qs_opcache_invalidate()

/** How long a pass to a preview lasts, in minutes, when the file does not say, and the longest it may say. */
const QS_PASS_MINUTES = 15;
const QS_PASS_MINUTES_MAX = 60;

/** The length of an id the engine draws (projectIdentity.php): a pattern must leave room for one in its first label. */
const QS_HOST_ID_ROOM = 9;

/**
 * A host as it is compared, `name` or `name:port`: its letters in lower case, one dot at its end left out, and its port left
 * out when it is one an address does not show; null when the text is no host's name.
 *
 * @param mixed        $host    a Host header, or a value of the file
 * @param list<string> $unshown the ports left out: the usual one of the request's scheme, or for the file both, "80" and "443",
 *                              since it says a host as a browser's address bar shows it
 */
function qs_host_normalized(mixed $host, array $unshown): ?string
{
    if (!is_string($host) || strlen($host) > 260) { // a name of 253, its dot, a colon and a port
        return null;
    }
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    // A name, or an address in brackets, which has no dot at its end.
    if (preg_match('/^(?|(\[[0-9a-f:.]+\])|(' . $label . '(?:\.' . $label . ')*)\.?)(?::(\d{1,5}))?\z/i', $host, $read) !== 1) {
        return null;
    }
    $port = isset($read[2]) ? (string) (int) $read[2] : '';
    return strtolower($read[1]) . ($port === '' || in_array($port, $unshown, true) ? '' : ':' . $port);
}

/**
 * What stands in the star's place when a normalized host fits the projects' pattern, or null when it does not fit. Any host's
 * label fits, whether or not a project has it, and whether or not an id can be it.
 *
 * @param string $start what the pattern has before the star, '' for none
 * @param string $end   what it has after it: a dot, the rest of the name, the port when there is one
 */
function qs_host_label(string $host, string $start, string $end): ?string
{
    if (strlen($host) <= strlen($start) + strlen($end) || !str_starts_with($host, $start) || !str_ends_with($host, $end)) {
        return null;
    }
    $label = substr($host, strlen($start), -strlen($end));
    return preg_match('/^[a-z0-9-]+\z/', $label) === 1 ? $label : null;
}

/**
 * What the file returned, once checked: the hosts it says, or the key that is wrong and what that key must hold.
 *
 * The projects' pattern has one star, in the first part of the name and at that part's end: alone (`*.preview.example.com`),
 * or after a fixed start (`p-*.example.com`). It has the panel's port, and the panel's own host never fits it: the project
 * whose id would be that label would answer on the panel's host.
 *
 * @return array{hosts: array{panel: string, start: string, end: string, pass_minutes: int}}|array{key: string, must: string}
 */
function qs_hosts_checked(mixed $returned): array
{
    $wrong = static fn (string $key, string $must): array => ['key' => $key, 'must' => $must];
    $port = static fn (string $host): string => preg_match('/:(\d+)\z/', $host, $read) === 1 ? $read[1] : '';
    if (!is_array($returned)) {
        return $wrong('', 'the file returns an array, as its example does');
    }
    foreach (array_keys($returned) as $key) {
        if (!in_array($key, ['panel', 'projects', 'pass_minutes'], true)) {
            return $wrong(is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,40}\z/', $key) === 1 ? $key : '(one of no plain name)',
                'the file takes panel, projects and pass_minutes, and no other key');
        }
    }

    $panel = qs_host_normalized($returned['panel'] ?? null, ['80', '443']);
    if ($panel === null) {
        return $wrong('panel', 'it holds the panel\'s host as a browser\'s address bar shows it, with its port when it shows one, and nothing else of the address');
    }

    $pattern = $returned['projects'] ?? null;
    $read = [];
    // The rest of the name is a host's, and not an address: a name whose last part is a number is read as one, and has no names under it.
    $rest = is_string($pattern) && preg_match('/^((?:[a-z0-9][a-z0-9-]*)?)\*\.([^*]+)\z/i', $pattern, $read) === 1 ? qs_host_normalized($read[2], ['80', '443']) : null;
    if ($rest === null || $rest[0] === '[' || preg_match('/(^|\.)\d+(:\d+)?\z/', $rest) === 1 || strlen($read[1]) + QS_HOST_ID_ROOM > 63) {
        return $wrong('projects', 'it holds a project\'s host with one star in the place of the project\'s id, alone in the first part of the name or at that part\'s end, as *.preview.example.com or p-*.example.com');
    }
    [$start, $end] = [strtolower($read[1]), '.' . $rest];
    if ($port($panel) !== $port($end)) {
        return $wrong('projects', 'it has the same port as the panel\'s host');
    }
    if (qs_host_label($panel, $start, $end) !== null) {
        return $wrong('projects', 'the panel\'s own host is not one of the names it stands for');
    }

    $minutes = array_key_exists('pass_minutes', $returned) ? $returned['pass_minutes'] : QS_PASS_MINUTES;
    if (!is_int($minutes) || $minutes < 1 || $minutes > QS_PASS_MINUTES_MAX) {
        return $wrong('pass_minutes', 'it holds a whole number from 1 to ' . QS_PASS_MINUTES_MAX);
    }
    return ['hosts' => ['panel' => $panel, 'start' => $start, 'end' => $end, 'pass_minutes' => $minutes]];
}

/**
 * The hosts this installation declares, or null when it declares none; read once a request. A file that is there and wrong
 * ends the request (qs_hosts_stop()).
 *
 * @return array{panel: string, start: string, end: string, pass_minutes: int}|null the panel's host; what stands before and
 *         after a project's id in its own; how long a pass lasts
 */
function qs_hosts(): ?array
{
    static $hosts = false;
    if ($hosts !== false) {
        return $hosts;
    }
    $file = SECURE_FOLDER_PATH . '/management/config/hosts.php';
    if (!file_exists($file) && !is_link($file)) {
        // Surely absent only from a folder that can be searched, or whose own absence is as sure: anything else cannot be told.
        for ($folder = dirname($file); !is_dir($folder . '/.'); $folder = dirname($folder)) {
            if (file_exists($folder) || is_link($folder) || dirname($folder) === $folder) {
                qs_hosts_stop($file, '', 'whether the file is there cannot be told: PHP may not search the folder that holds it');
            }
        }
        return $hosts = null;
    }
    if (!is_file($file) || !is_readable($file)) {
        qs_hosts_stop($file, '', 'PHP cannot read it');
    }
    // What the operator last wrote is what counts, never what PHP compiled before.
    qs_opcache_invalidate($file);
    $returned = null;
    $brokenAt = null;
    ob_start(); // a file that is no PHP prints itself
    try {
        $returned = (static fn (): mixed => require $file)();
    } catch (\Throwable $fault) {
        $brokenAt = $fault->getLine(); // and never its message, which can hold a piece of the file
    } finally {
        ob_end_clean();
    }
    if ($brokenAt !== null) {
        qs_hosts_stop($file, '', 'it is no PHP that can run, see its line ' . $brokenAt);
    }
    $checked = qs_hosts_checked($returned);
    if (!isset($checked['hosts'])) {
        qs_hosts_stop($file, $checked['key'], $checked['must']);
    }
    return $hosts = $checked['hosts'];
}

/**
 * End the request because the file is there and wrong: the crash answer in the entry's own shape, and one line in PHP's error
 * log that names the file and the key and says what the key holds, never what was found there.
 */
function qs_hosts_stop(string $file, string $key, string $must): never
{
    require_once __DIR__ . '/errorHygiene.php';
    $line = $file . ' is wrong' . ($key === '' ? '' : ', at its key ' . $key) . ': ' . $must . '. Every request is stopped until it is corrected or removed.';
    error_log('QuickSite: ' . $line);
    // The entry is told by its folder, a name no installation changes.
    $shape = match (basename(dirname(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))))) {
        'management' => QS_FATAL_SHAPE_ENVELOPE,
        'api' => QS_FATAL_SHAPE_ERROR,
        default => QS_FATAL_SHAPE_HTML,
    };
    qs_fatal_respond($shape, 'hosts.php', $line, $file, 0);
    exit;
}

/**
 * Which of the installation's hosts a request is at: `panel`, the panel's; `project`, a project's, with what stands in the
 * star's place; `unknown`, neither.
 *
 * @param array{panel: string, start: string, end: string, pass_minutes: int} $hosts
 * @param mixed $sent  the request's own Host header, or null when it has none
 * @param bool  $https whether the request came over HTTPS, which says the port an address does not show
 * @return array{kind: string, host: string|null, project: string|null} host: the request's, normalized; null when it names none
 */
function qs_host_told(array $hosts, mixed $sent, bool $https): array
{
    $host = qs_host_normalized($sent, [$https ? '443' : '80']);
    if ($host === $hosts['panel']) {
        return ['kind' => 'panel', 'host' => $host, 'project' => null];
    }
    $label = $host === null ? null : qs_host_label($host, $hosts['start'], $hosts['end']);
    return ['kind' => $label === null ? 'unknown' : 'project', 'host' => $host, 'project' => $label];
}

/**
 * The host this request is at (qs_host_told()); its kind is `one` where the installation declares no host.
 *
 * @return array{kind: string, host: string|null, project: string|null}
 */
function qs_host_here(): array
{
    $hosts = qs_hosts();
    return $hosts === null
        ? ['kind' => 'one', 'host' => null, 'project' => null]
        : qs_host_told($hosts, $_SERVER['HTTP_HOST'] ?? null, qs_request_is_https());
}

/** Whether this request is at a project's own host: false everywhere where the installation declares none. */
function qs_at_project_host(): bool
{
    return qs_host_here()['kind'] === 'project';
}

/**
 * This request's host as the file says it, for qs_request_host(): the request's own when it is the panel's or a project's, else
 * the panel's, so that no address is composed with a host the file does not name; null where the installation declares none.
 */
function qs_hosts_request_host(): ?string
{
    $here = qs_host_here();
    return match ($here['kind']) {
        'one' => null,
        'unknown' => qs_hosts()['panel'],
        default => $here['host'],
    };
}

/** The scheme every host of the installation answers under: the request's, and https where the deployment serves nothing else. */
function qs_hosts_scheme(): string
{
    return qs_request_is_https() || qs_https_only() ? 'https://' : 'http://';
}

/**
 * The panel's origin, its scheme and its host, no slash at its end: the request's own where the installation declares no host.
 */
function qs_panel_origin(): string
{
    $hosts = qs_hosts();
    return $hosts === null ? qs_request_origin() : qs_hosts_scheme() . $hosts['panel'];
}

/**
 * Whether a project can have a host of its own: its id is a host's label as a host writes it, a lowercase letter first, then
 * lowercase letters, digits and hyphens, none at its end. Every id the engine draws is one; an id chosen for a folder made by
 * hand may not be. It is asked of the id's text alone, never of the disk: any id at all may be handed to it.
 *
 * Always true where the installation declares no host.
 */
function qs_project_has_host(string $id): bool
{
    $hosts = qs_hosts();
    return $hosts === null || (preg_match('/^[a-z](?:[a-z0-9-]{0,48}[a-z0-9])?\z/', $id) === 1 && strlen($hosts['start'] . $id) <= 63);
}

/**
 * The origin a project's pages answer on, its scheme and its host, no slash at its end: the project's own host, or the
 * request's where the installation declares no host.
 *
 * A project that can have no host (qs_project_has_host()) is answered to nobody: its address is then on the panel's host,
 * which refuses it.
 */
function qs_project_origin(string $id): string
{
    $hosts = qs_hosts();
    return $hosts === null || !qs_project_has_host($id) ? qs_panel_origin() : qs_hosts_scheme() . $hosts['start'] . $id . $hosts['end'];
}

/**
 * Where the installation answers for one project, no slash at its end: the project's origin and the URL space. `/p/<id>/` follows
 * it, for the site's pages. On one address it is where the installation itself is.
 */
function qs_project_base(string $id): string
{
    return qs_hosts() === null ? rtrim(BASE_URL, '/') : qs_project_origin($id) . (PUBLIC_FOLDER_SPACE === '' ? '' : '/' . PUBLIC_FOLDER_SPACE);
}

/**
 * The origin of the site this request is about, no slash at its end. A page is on its own site's; a command that answers about
 * a project's pages runs on the panel's host, and their origin is the project's.
 */
function qs_site_origin(): string
{
    $project = defined('PROJECT_NAME') ? (string) PROJECT_NAME : '';
    return qs_hosts() === null || qs_at_project_host() || $project === '' ? qs_request_origin() : qs_project_origin($project);
}

/**
 * Who may show this request's answer in a frame, as the policy's `frame-ancestors` says it: its own origin, and on a project's
 * host the panel's too, whose editor shows the project's pages.
 */
function qs_frame_ancestors(): string
{
    return "'self'" . (qs_at_project_host() ? ' ' . qs_panel_origin() : '');
}

/**
 * Send the headers that say which other pages may use this answer.
 *
 * In a frame: `X-Frame-Options` can name no other origin, so on a project's host, where it would refuse the panel's editor, the
 * policy says it alone; an answer that sends a policy of its own there names the same ancestors in it (qs_frame_ancestors()).
 *
 * In a page, as a picture, a stylesheet or a script: on a project's host, no page but the project's own. Between names of one
 * domain a browser sends the reader's cookie with what another project's page asks of this host, and the names alone would not
 * keep that page from drawing it.
 */
function qs_send_framing(): void
{
    if (!qs_at_project_host()) {
        header('X-Frame-Options: SAMEORIGIN');
        return;
    }
    header('Content-Security-Policy: frame-ancestors ' . qs_frame_ancestors());
    header('Cross-Origin-Resource-Policy: same-origin');
}

/**
 * Hold this request to its host: the one place that says what each host of the installation answers.
 *
 *   the panel's    the panel, its JSON endpoint, the commands and the account door. A GET or a HEAD of a project's page or file
 *                  is sent on to that project's host, its path and its query as they came
 *   a project's    the pages and the files of the project its name says, and nothing else
 *   any other      nothing, with one line in PHP's error log that names the host
 *
 * Whatever is refused gets the gate's own page (qs_sb_deny()), the same whatever the reason. The refusal comes before the
 * user interface is asked, before anything is written, and before the HTTPS-only redirect, so a request the installation has
 * no host for is sent nowhere. The redirect to a project's host is made for every id a host's label can be, whether or not a
 * project has it: what it answers tells nobody which ids are real.
 *
 * ⚠ AN ENTRY IS THE PANEL'S UNLESS ITS FILE SAYS IT IS THE PREVIEWS' (QS_SURFACE_B_ENTRY): one added under the public folder is
 * refused on every project's host by itself. A file the web server answers without PHP never comes here: the document root
 * is the same on every host.
 *
 * It does nothing where the installation declares no host, nor on the command line, which is no request.
 *
 * @param bool $routesCheck whether this is the routes check (init.php), whose fixed answer the panel asks of each of its own
 *                          namespaces, and of a project's host to know that its name answers
 */
function qs_hosts_bind(bool $routesCheck): void
{
    if (PHP_SAPI === 'cli' || qs_hosts() === null) {
        return;
    }
    $here = qs_host_here();
    $previews = defined('QS_SURFACE_B_ENTRY');
    if ($here['kind'] === 'panel' && (!$previews || $routesCheck)) {
        return;
    }
    require_once __DIR__ . '/surfaceB.php';
    $id = $previews ? (qs_surface_b_address()['id'] ?? null) : null;
    if ($here['kind'] === 'project' && $previews && ($routesCheck || $id === $here['project'])) {
        return;
    }
    if ($here['kind'] === 'panel' && $id !== null && qs_project_has_host($id) && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        $target = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if (str_starts_with($target, '/') && preg_match('/[\x00-\x20\x7f]/', $target) !== 1) {
            header('Cache-Control: no-store');
            header('Location: ' . qs_project_origin($id) . $target, true, 302);
            exit;
        }
    }
    if ($here['kind'] === 'unknown') {
        // A host that is there is written as it was read, in a name's own characters.
        error_log('QuickSite: a request was refused: ' . ($here['host'] === null ? 'its Host header is missing, or is no host\'s name' : 'its host, ' . $here['host'] . ', is neither the panel\'s nor a project\'s')
            . ', by <secure>/management/config/hosts.php.');
    }
    qs_sb_deny(404, 'This site is not available.');
}
