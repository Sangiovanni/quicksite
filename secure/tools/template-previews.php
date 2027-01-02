<?php
/**
 * template-previews.php — builds the previews the panel shows for the site templates of
 * Start from a template. One of the tools in this folder (see its README.md); the launcher,
 * tools.php, lists it by the three lines below.
 *
 * @qs-tool   template-previews
 * @qs-line   Build the site templates' previews that are stale or missing (--check: say which)
 * @qs-usage  [--all | --check]
 *
 *   php secure/tools/template-previews.php            build the previews that are stale or missing
 *   php secure/tools/template-previews.php --all      build every preview again
 *   php secure/tools/template-previews.php --check    build nothing: say which previews are stale, exit 1 if any is
 *
 * WHAT A PREVIEW IS. For each template of <secure>/admin/workflows/templates/, and for its
 * light theme and its dark theme when it has one: the pages the engine's own build answers
 * for that template with every one of its languages, kept as static files under the panel's
 * assets (template-previews/<template>/<theme>/). A page keeps its markup and its stylesheet;
 * its addresses are made relative, so the files work wherever the installation is mounted,
 * and the full address a build writes for a shared link (og:url) is left out, as a preview has
 * no address of its own; the files it loads as scripts are left out, and of its own scripts
 * only the theme switch's stay, with the page's words block when it holds the switch's labels
 * (the label a press shows is read from it). The project's own files it links (a template's photos) are
 * kept once for both themes, beside them, byte for byte. The panel shows a preview in a frame that is given no access to
 * the panel.
 *
 * A PAGE THAT NEEDS THE SITE'S RUNTIME. A preview carries no script of the site's, so a page
 * whose tags carry an attribute only the site's runtime serves (an event handler, a binding,
 * QS_TP_NEEDS_RUNTIME) is left out of the preview: the preview holds the template's other
 * pages, and a link to that one leads out of it, as below. The attribute is read in the
 * tags alone: a page whose text quotes one (a reference page showing code) is kept. A
 * template whose home page needs the runtime gets no preview. A preview then holds what its
 * visitor can reach: a page no kept page leads to, following the links from the home page,
 * is left out too (a page whose every link passes through a page left out).
 *
 * A LINK THAT LEADS OUT OF A PREVIEW. A preview holds its own pages and languages, as the
 * build wrote them, and nothing else. A link to anything else (a booking page, a call, a
 * letter, a page the preview does not hold) is switched off in the preview's copy: its
 * address becomes `#` and it is marked. A page that holds such a link keeps one script of
 * this tool's: a press on a marked link is stopped, and the page tells the panel's dialog
 * with one fixed message that carries nothing, so the dialog can say the link works on a
 * real site. The site a run makes keeps its links.
 *
 * WHY THIS IS A SCRIPT AND NOT A COMMAND. It rewrites files QuickSite itself ships, for
 * the whole installation: no project role can express that, as for the other tools here.
 * It is run by whoever changes a template or releases a version, from a shell.
 *
 * HOW IT WORKS. It touches no account and no project of this installation. It copies
 * the engine's own files to a temporary folder, serves that copy with PHP's built-in
 * server on a free local port, makes an account there for the run and signs in with
 * it, both through the copy's account door, runs each template on a project of that
 * copy as the panel runs it, builds it, serves the build the same way, fetches every
 * page, and removes the copy. The write rate is off in that copy, and nowhere else: its
 * one account runs every template, more commands than the default hour allows. It needs
 * PHP's command line alone.
 *
 * WHAT IT REFUSES. A template fits a phone, a tablet and a computer at QuickSite's two
 * limits, the panel's own: a media query that names a width is `(max-width: 64rem)` or
 * `(max-width: 40rem)`, written so; a stylesheet holds at most one block of each, the
 * tablet's first, and no plain rule after them (it would win over them). A template that
 * breaks it gets no preview, and --check names it. The stylesheet a template's run makes is
 * read by the same rule once the run is built (a command that wrote a block after the width
 * blocks shows there, never in the template's file): one that breaks it gets no preview
 * either, its old preview kept as it was. A query that names no width is not this rule's
 * (see docs/WORKFLOW_SYSTEM.md, Site templates). Nor is a template built whose run is refused, or
 * leaves a workflow out: its preview would show a site that no run makes.
 *
 * WHEN A PREVIEW IS STALE. Each preview records the hash of the template it was built
 * from and a fingerprint of the engine's files that built it (the engine's source folder,
 * every command, the workflows a template's run goes through, and this tool), and the hash of
 * each photo the template brings in. A preview whose template or one of its photos changed is
 * stale; so is one built by another engine, whatever the version number says. --check is what
 * a release runs.
 *
 * Exit codes: 0 = every preview is fresh (after building, or as checked); 1 = refused
 * to run, a build failed, --check found a stale preview, or a template breaks the rule
 * of the three views.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The engine folder is this script's parent, whatever setup renamed it to.
define('QS_TP_SECURE', str_replace('\\', '/', dirname(__DIR__)));
define('QS_TP_ROOT', dirname(QS_TP_SECURE));
/** Where an address leads: the engine's own rule, qs_address_form(). */
require_once QS_TP_SECURE . '/src/functions/siteSources.php';
/** What the deployer's tools share: qs_tool_own_clone_only(). */
require_once __DIR__ . '/lib/cli.php';
/** What a template photo's name is: templatePhoto's own rule, qs_is_template_photo_name(). */
require_once QS_TP_SECURE . '/src/functions/filePolicy.php';
/** The URL prefix every preview is built for, taken out of each page afterwards. */
const QS_TP_SPACE = 'qs-template-preview';
/** The project name written where a page names its project, in place of the run's own. */
const QS_TP_PROJECT = 'template-preview';
/** The row a template is run through, and the workflows that run goes through. */
const QS_TP_WORKFLOW = 'start-from-template';
const QS_TP_WORKFLOWS = ['start-from-template', 'fresh-start', 'setup-languages', 'update-lang-switch', 'setup-theme-switch'];
/** An attribute only the site's runtime serves, by its name: a page whose tags carry one is left out of the preview. */
const QS_TP_NEEDS_RUNTIME = '/\s(on[a-z]+|data-bind[a-z-]*|data-list-template|data-(?:state|storage|auth|consent)-[a-z-]+)=/i';
/** What marks a link of a preview page that leads out of the preview: its address is gone, and a press on it tells the panel's dialog. */
const QS_TP_OUTSIDE = 'data-preview-outside';
/**
 * The script a preview page keeps for those links, the tool's own: a press on one is stopped, and the page tells its parent
 * with one fixed message, { qsTemplatePreview: "outside-link" }, which carries no address and no text. The dialog that shows
 * the preview (core/template-picker.js, openPreview()) expects exactly that shape, from its own frame's window alone.
 */
const QS_TP_SCRIPT = '<script>document.addEventListener("click",function(e){var a=e.target&&e.target.closest?e.target.closest("a[' . QS_TP_OUTSIDE . ']"):null;'
    . 'if(!a)return;e.preventDefault();try{window.parent.postMessage({qsTemplatePreview:"outside-link"},"*");}catch(x){}},true);</script>';
/** The only widths a template's stylesheet names: QuickSite's two limits, a tablet up to 64rem and a phone up to 40rem, in this order. */
const QS_TP_TABLET = '(max-width: 64rem)';
const QS_TP_PHONE = '(max-width: 40rem)';

$args = array_slice($argv ?? [], 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "QuickSite — template previews\n\n"
       . '  php ' . basename(__FILE__) . "            build the previews that are stale or missing\n"
       . '  php ' . basename(__FILE__) . " --all      build every preview again\n"
       . '  php ' . basename(__FILE__) . " --check    build nothing: say which are stale, exit 1 if any is\n\n"
       . "Builds, for each site template, the pages the panel shows as its preview.\n"
       . "Touches no account and no project of this installation.\n";
    exit(0);
}
$unknown = array_diff($args, ['--all', '--check']);
if ($unknown !== []) {
    fwrite(STDERR, 'Unknown option: ' . implode(' ', $unknown) . " (see --help)\n");
    exit(1);
}
$all = in_array('--all', $args, true);
$checkOnly = in_array('--check', $args, true);
if (!$checkOnly) {
    // A build serves the engine on a port of this computer, as whoever runs this.
    qs_tool_own_clone_only(QS_TP_SECURE);
}

// ── The installation's layout ─────────────────────────────────────────────────

$conf = [];
foreach (@file(QS_TP_ROOT . '/.quicksite.conf', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m)) $conf[$m[1]] = trim($m[2]);
}
$publicName = ($conf['PUBLIC_FOLDER_NAME'] ?? '') !== '' ? $conf['PUBLIC_FOLDER_NAME'] : 'public';
$public = QS_TP_ROOT . '/' . $publicName;
if (!is_file($public . '/init.php') || !is_dir($public . '/admin/assets')) {
    fwrite(STDERR, "The public folder was not found beside the engine folder (looked for '$publicName', the name .quicksite.conf gives).\n");
    exit(1);
}
$templatesDir = QS_TP_SECURE . '/admin/workflows/templates';
$previewsDir = $public . '/admin/assets/template-previews';

// ── What is stale ─────────────────────────────────────────────────────────────

/** A file's text with one kind of line ending, so a checkout's endings do not change a hash. */
function qs_tp_text(string $file): string {
    return str_replace("\r\n", "\n", (string) file_get_contents($file));
}

/** The fingerprint of the engine's files that build a preview: their paths and their texts. */
function qs_tp_engine(): string {
    $files = [];
    // The engine's source, and every command: a template's run sends commands, and the build is one. The whole folder is
    // read, so a command a template comes to send later is covered with no edit here. And the example implementation of
    // the user interface, which every request of a run asks who calls.
    foreach ([QS_TP_SECURE . '/src', QS_TP_SECURE . '/management/command', QS_TP_SECURE . '/user-examples'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) $files[] = str_replace('\\', '/', $f->getPathname());
        }
    }
    foreach (QS_TP_WORKFLOWS as $id) $files[] = QS_TP_SECURE . '/admin/workflows/core/' . $id . '.json';
    $files[] = str_replace('\\', '/', __FILE__);
    sort($files);
    $h = hash_init('sha256');
    foreach ($files as $file) {
        hash_update($h, substr($file, strlen(QS_TP_SECURE)) . "\n" . hash('sha256', qs_tp_text($file)) . "\n");
    }
    return hash_final($h);
}

/**
 * The photos a template's steps bring in (uploadMedia's templatePhoto), by name, each with the hash of the file shipped in
 * the photos' folder ('' when it is missing): a photo that changes makes its template's preview stale.
 */
function qs_tp_photos(string $templateFile): array {
    $t = json_decode((string) @file_get_contents($templateFile), true);
    $photos = [];
    foreach ((array) ($t['steps'] ?? []) as $step) {
        if (!is_array($step) || ($step['command'] ?? null) !== 'uploadMedia') continue;
        $name = $step['params']['templatePhoto'] ?? null;
        if (!is_string($name) || !qs_is_template_photo_name($name)) continue;
        $file = QS_TP_SECURE . '/admin/workflows/templates/photos/' . $name;
        $photos[$name] = is_file($file) ? hash_file('sha256', $file) : '';
    }
    ksort($photos);
    return $photos;
}

/** Why a template's preview is stale, or null when it is fresh. */
function qs_tp_stale(string $id, string $templateFile, string $previewsDir, string $engine): ?string {
    $manifest = json_decode((string) @file_get_contents("$previewsDir/$id/preview.json"), true);
    if (!is_array($manifest)) return 'it has no preview';
    if (($manifest['template'] ?? null) !== hash('sha256', qs_tp_text($templateFile))) return 'its template changed';
    if (($manifest['engine'] ?? null) !== $engine) return 'it was built by another engine';
    if ((array) ($manifest['photos'] ?? []) !== qs_tp_photos($templateFile)) return 'a photo of it changed';
    foreach ((array) ($manifest['files'] ?? []) as $rel) {
        if (!is_string($rel) || !is_file("$previewsDir/$id/$rel")) return 'a file of it is missing';
    }
    return null;
}

/** Why one media query breaks the rule of the three views, or null: a query that names a width names one of the two, written so. */
function qs_tp_width_query(string $query): ?string {
    $query = preg_replace('/\s+/', ' ', trim($query));
    if (!preg_match('/(^|[^a-z-])((min|max)-)?(device-)?width\b/i', $query)) return null;
    return in_array($query, [QS_TP_TABLET, QS_TP_PHONE], true) ? null : "a width that is neither the tablet's nor the phone's: @media $query";
}

/**
 * Why a template breaks the rule of the three views, or null. Every text of the template file is read: a stylesheet it
 * sends (any text holding a media query), and the media query a step names for one rule (`mediaQuery`). In a stylesheet,
 * at most one block of each width, the tablet's first, and after the first of them only at-rules: a plain rule after them
 * would override them.
 */
function qs_tp_widths(array $template): ?string {
    $found = null;
    array_walk_recursive($template, static function ($value, $key) use (&$found): void {
        if ($found !== null || !is_string($value)) return;
        if ($key === 'mediaQuery') { $found = qs_tp_width_query($value); return; }
        if (stripos($value, '@media') === false) return;
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $value);
        preg_match_all('/@media\b([^{]*)\{/i', $css, $m, PREG_OFFSET_CAPTURE);
        $seen = [];
        foreach ($m[1] as $i => [$query, ]) {
            $query = preg_replace('/\s+/', ' ', trim($query));
            if (($why = qs_tp_width_query($query)) !== null) { $found = $why; return; }
            if (!in_array($query, [QS_TP_TABLET, QS_TP_PHONE], true)) continue;
            if (isset($seen[$query])) { $found = "a second block of @media $query"; return; }
            if ($query === QS_TP_TABLET && isset($seen[QS_TP_PHONE])) { $found = 'the phone block before the tablet block'; return; }
            $seen[$query] = $m[0][$i][1];
        }
        if ($seen === []) return;
        // From the first width block on, a rule at the top level is an at-rule: a plain rule there would win over the blocks.
        $depth = 0;
        $prelude = '';
        for ($at = min($seen), $n = strlen($css); $at < $n; $at++) {
            $c = $css[$at];
            if ($c === '{') {
                if ($depth === 0 && ($p = trim($prelude)) !== '' && $p[0] !== '@') { $found = "a rule after the width blocks: $p"; return; }
                $depth++;
                $prelude = '';
            } elseif ($c === '}') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0) {
                $prelude .= $c;
            }
        }
    });
    return $found;
}

$templates = [];
foreach (glob($templatesDir . '/*.json') ?: [] as $file) {
    $t = json_decode((string) file_get_contents($file), true);
    $id = basename($file, '.json');
    if (!is_array($t) || ($t['id'] ?? null) !== $id || !is_array($t['languages'] ?? null) || $t['languages'] === []) {
        echo "  skipped    $id: not a template\n";
        continue;
    }
    $templates[$id] = ['file' => $file, 'samples' => $t['previewSamples'] ?? [], 'languages' => array_values($t['languages']), 'dark' => !empty($t['data']['dark']), 'widths' => qs_tp_widths($t)];
}
ksort($templates);
$engine = qs_tp_engine();
$todo = [];
echo 'QuickSite template previews' . ($checkOnly ? ' (check)' : '') . "\n";
$refused = 0;
foreach ($templates as $id => $t) {
    if ($t['widths'] !== null) {
        printf("  %-10s %s: %s\n", 'refused', $id, $t['widths']);
        $refused++;
        continue;
    }
    $why = qs_tp_stale($id, $t['file'], $previewsDir, $engine);
    printf("  %-10s %s%s\n", $why === null ? 'fresh' : 'stale', $id, $why === null ? '' : ": $why");
    if ($why !== null || $all) $todo[$id] = $t;
}
// A preview whose template is gone is removed with the next build, and is stale until then.
$orphans = [];
foreach (glob($previewsDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!isset($templates[basename($dir)])) $orphans[] = basename($dir);
}
foreach ($orphans as $id) printf("  %-10s %s: its template is gone\n", 'stale', $id);

if ($checkOnly) {
    $stale = count(array_filter(array_keys($templates), static fn($id) => qs_tp_stale($id, $templates[$id]['file'], $previewsDir, $engine) !== null)) + count($orphans);
    if ($refused > 0) echo "$refused refused: a template's stylesheet names only QuickSite's two widths (see docs/WORKFLOW_SYSTEM.md, Site templates).\n";
    echo $stale === 0 ? "Every preview is fresh.\n" : "$stale stale: run this tool without --check, and keep what it writes.\n";
    exit($stale === 0 && $refused === 0 ? 0 : 1);
}
if ($todo === [] && $orphans === []) {
    echo $refused > 0 ? "Nothing to build; $refused refused.\n" : "Nothing to build.\n";
    exit($refused > 0 ? 1 : 0);
}

// ── The run ───────────────────────────────────────────────────────────────────

foreach (['proc_open', 'proc_terminate', 'stream_socket_server'] as $fn) {
    if (!function_exists($fn)) {
        fwrite(STDERR, "This tool starts PHP's built-in server: $fn() is not available in this PHP.\n");
        exit(1);
    }
}
if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "This tool reads its own local server: allow_url_fopen is off in this PHP (run it with -d allow_url_fopen=1).\n");
    exit(1);
}

function qs_tp_rmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function qs_tp_copy(string $from, string $to, array $skip = []): void {
    if (is_file($from)) {
        if (!is_dir(dirname($to))) mkdir(dirname($to), 0755, true);
        copy($from, $to);
        return;
    }
    if (!is_dir($from)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!$f->isFile()) continue;
        $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($from) + 1);
        foreach ($skip as $prefix) if (strpos($rel, $prefix) === 0) continue 2;
        if (!is_dir(dirname("$to/$rel"))) mkdir(dirname("$to/$rel"), 0755, true);
        copy($f->getPathname(), "$to/$rel");
    }
}

/** Install the sample provider into this tool's disposable build, before it serves a page. */
function qs_tp_samples(string $secure, array $samples): array {
    $sidecar = json_decode((string) @file_get_contents("$secure/data/route-resolvers.json"), true) ?? [];
    $missing = [];
    foreach ($sidecar as $route => $entry) {
        $slots = array_is_list($entry) ? $entry : [$entry];
        foreach ($slots as $index => $resolver) {
            if (($resolver['kind'] ?? 'data') !== 'data') {
                throw new RuntimeException("page $route uses an unsupported resolver kind");
            }
            if (!isset($samples[$route][$index])) $missing[$route] = true;
        }
    }
    foreach ($samples as $route => $answers) {
        if (!isset($sidecar[$route]) || !is_array($answers) || $answers === []) {
            throw new RuntimeException("sample for $route names no resolver slots");
        }
        $entry = $sidecar[$route];
        $slots = array_is_list($entry) ? $entry : [$entry];
        foreach ($answers as $index => $answer) {
            if (!isset($slots[$index]) || !is_array($answer) || $answer === [] || strlen(json_encode($answer, JSON_THROW_ON_ERROR)) > 16384) {
                throw new RuntimeException("sample for $route at slot $index must be a small JSON answer for an existing resolver");
            }
        }
    }
    if ($sidecar === []) return [];

    // Keep the ordinary input, projection and repeat paths. The two substitutions affect this scratch build alone.
    $runtime = "$secure/src/functions/resolverRuntime.php";
    $bind = <<<'PHP'
        $context['previewSamples'] = $GLOBALS['qs_tp_samples'][$routePath] ?? [];
        foreach ($resolverConfigs as $index => &$config) {
            if (!isset($context['previewSamples'][$index])) $config['onMiss'] = 'render-empty';
        }
        unset($config);
        $result = $resolver->resolveMany($resolverConfigs, $context);
PHP;
    $code = str_replace('        $result = $resolver->resolveMany($resolverConfigs, $context);', $bind,
        (string) file_get_contents($runtime), $changed);
    if ($changed !== 1 || file_put_contents($runtime, $code) === false) {
        throw new RuntimeException('the preview could not bind samples to routes');
    }
    $fetch = "$secure/src/functions/serverFetch.php";
    $signature = 'function serverFetchMulti(array $specs, array $context = []): array {';
    $provider = <<<'PHP'
    $answers = $context['previewSamples'];
    $results = [];
    foreach ($specs as $index => $spec) {
        if (!isset($answers[$index])) {
            $results[] = ['ok' => false, 'status' => 404, 'down' => true, 'error' => 'No sample'];
            continue;
        }
        $sample = $answers[$index];
        $budget = $context['answerBudget'] ?? null;
        $size = strlen(json_encode($sample, JSON_THROW_ON_ERROR));
        if ($budget !== null && !$budget->take($size, 0)) throw new RuntimeException('Preview answers exceed the page budget');
        $results[] = ['ok' => true, 'status' => 200, 'data' => $sample];
    }
    return $results;
}

function qs_tp_unused_server_fetch(array $specs, array $context): array {
PHP;
    $code = str_replace($signature, $signature . "
" . $provider, (string) file_get_contents($fetch), $changed);
    if ($changed !== 1 || file_put_contents($fetch, $code) === false) {
        throw new RuntimeException('the preview could not replace the real resolver fetch');
    }
    return array_keys($missing);
}

/** A local port nothing listens on. */
function qs_tp_port(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$s) throw new RuntimeException("no local port: $errstr");
    $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}

/**
 * PHP's built-in server on a folder, behind a router; returns the process. It runs with OPcache off, so it reads every
 * file as it is on disk: a run rewrites files and reads them back within the two seconds a cached file is trusted for,
 * and a cache shared between PHP processes would hand one build the files of the build before it.
 */
function qs_tp_serve(string $docroot, string $router, int $port, string $log) {
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'xdebug.mode=off', '-d', 'opcache.enable=0',
        '-d', 'error_log=', '-d', 'allow_url_fopen=0',
        '-d', 'disable_functions=curl_init,curl_multi_init,fsockopen,pfsockopen,stream_socket_client,gethostbyname,gethostbynamel,dns_get_record',
        '-S', "127.0.0.1:$port", '-t', $docroot, $router],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('the built-in server did not start');
    fclose($pipes[0]);
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.3);
        if ($s) { fclose($s); return $proc; }
        usleep(100000);
    }
    proc_terminate($proc);
    throw new RuntimeException('the built-in server did not answer');
}

function qs_tp_stop($proc): void {
    if (!is_resource($proc)) return;
    if (proc_get_status($proc)['running']) proc_terminate($proc);
    proc_close($proc);
    usleep(200000);
}

/** One request to a local server: [status, decoded JSON or null, body]. */
function qs_tp_http(int $port, string $method, string $uri, $body = null, string $token = ''): array {
    static $cookies = []; // the run's own session on its own copy, by port
    $headers = ['Host: 127.0.0.1:' . $port, 'Accept: application/json'];
    if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
    if (!empty($cookies[$port])) $headers[] = 'Cookie: ' . implode('; ', $cookies[$port]);
    $opts = ['method' => $method, 'ignore_errors' => true, 'timeout' => 300, 'follow_location' => 0];
    if ($body !== null) {
        $opts['content'] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    $opts['header'] = implode("\r\n", $headers);
    $text = (string) @file_get_contents("http://127.0.0.1:$port$uri", false, stream_context_create(['http' => $opts]));
    $status = 0;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int) $m[1];
        if (stripos($h, 'Set-Cookie:') === 0) {
            $pair = trim(explode(';', substr($h, 11))[0]);
            $cookies[$port][explode('=', $pair)[0]] = $pair;
        }
    }
    $json = json_decode($text, true);
    return [$status, is_array($json) ? $json : null, $text];
}

/** The address a link of a built page points at, from the folder of the page that holds it; null for one left as it is. */
function qs_tp_relative(string $target, array $langs, array $pages, string $up, array &$assets): ?string {
    $prefix = '/' . QS_TP_SPACE . '/';
    if (strpos($target, $prefix) !== 0) return null;
    $rest = substr($target, strlen($prefix));
    $hash = '';
    if (($at = strpos($rest, '#')) !== false) { $hash = substr($rest, $at); $rest = substr($rest, 0, $at); }
    $rest = preg_replace('/\?.*$/', '', $rest);
    if (preg_match('/\.[A-Za-z0-9]{2,5}$/', $rest)) {
        // A file the page links: kept beside the pages, at its own place. A project's own file (a template's photo) is the
        // same in every theme, so it is kept once, beside the themes.
        $assets[$rest] = true;
        return (strpos($rest, 'assets/') === 0 ? $up . '../' : $up) . $rest . $hash;
    }
    $parts = $rest === '' ? [] : explode('/', trim($rest, '/'));
    $lang = '';
    if ($langs !== [] && $parts !== [] && in_array($parts[0], $langs, true)) $lang = array_shift($parts) . '/';
    elseif ($langs !== []) $lang = $langs[0] . '/';
    $page = $parts === [] ? 'home' : implode('/', $parts);
    if (!in_array($page, $pages, true)) return '#';
    return $up . $lang . $page . '.html' . $hash;
}

/**
 * The first attribute of a page's tags that only the site's runtime serves (QS_TP_NEEDS_RUNTIME), or null. Each tag is
 * read with its quoted values emptied, so an attribute is found by its name alone: a page's text, or a value that quotes
 * code, is not read.
 */
function qs_tp_needs_runtime(string $html): ?string {
    preg_match_all('#<[A-Za-z][^>]*>#', $html, $tags);
    foreach ($tags[0] as $tag) {
        $names = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $tag);
        if (preg_match(QS_TP_NEEDS_RUNTIME, $names, $m)) return strtolower($m[1]);
    }
    return null;
}

/**
 * The page a link of a built page leads to, as qs_tp_relative() reads the address (the preview's URL space, a language
 * first when the template has several, the home page for none), or null for an address that is no page of the site (a
 * file, another host, a call).
 */
function qs_tp_page_of(string $target, array $langs): ?string {
    $prefix = '/' . QS_TP_SPACE . '/';
    if (strpos($target, $prefix) !== 0) return null;
    $rest = preg_replace('/[?#].*$/', '', substr($target, strlen($prefix)));
    if (preg_match('/\.[A-Za-z0-9]{2,5}$/', $rest)) return null;
    $parts = $rest === '' ? [] : explode('/', trim($rest, '/'));
    if ($langs !== [] && $parts !== [] && in_array($parts[0], $langs, true)) array_shift($parts);
    return $parts === [] ? 'home' : implode('/', $parts);
}

/**
 * The pages a visitor of a preview reaches from its home page by its links, among $pages: each page's links read in every
 * language (a page reached in one language is kept in all).
 */
function qs_tp_reachable(array $fetched, array $pages, array $langs): array {
    $links = [];
    foreach ($fetched as $byPage) {
        foreach ($byPage as $page => $html) {
            if (!in_array($page, $pages, true)) continue;
            preg_match_all('/\bhref="([^"]*)"/', $html, $m);
            foreach ($m[1] as $href) {
                $to = qs_tp_page_of(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $langs);
                if ($to !== null && in_array($to, $pages, true)) $links[$page][$to] = true;
            }
        }
    }
    $reached = ['home' => true];
    $queue = ['home'];
    while ($queue !== []) {
        foreach (array_keys($links[array_shift($queue)] ?? []) as $to) {
            if (!isset($reached[$to])) {
                $reached[$to] = true;
                $queue[] = $to;
            }
        }
    }
    return array_values(array_filter($pages, static fn($p) => isset($reached[$p])));
}

/**
 * Whether a link's address, as a preview keeps it, leads out of the preview, asked of the engine's rule (qs_address_form()):
 * one qs_tp_relative() left as it is whose form is absolute, scheme or root (a web address, a call, a letter, a path of the
 * site's host), or the `#` it gives a page the preview does not hold. The preview's own pages and languages, as the build
 * wrote them, are the only list.
 */
function qs_tp_leads_out(string $href): bool {
    return $href === '#' || in_array(qs_address_form($href)['form'], ['absolute', 'scheme', 'root'], true);
}

/**
 * A page's links, as a preview keeps them: one that leads out of the preview is switched off (its address becomes `#`) and
 * marked with QS_TP_OUTSIDE, in the preview's copy alone. Returns how many were marked.
 */
function qs_tp_outside(string &$html): int {
    $marked = 0;
    $html = (string) preg_replace_callback('#<a\b[^>]*>#i', static function (array $m) use (&$marked): string {
        if (!preg_match('/\bhref="([^"]*)"/', $m[0], $h)) return $m[0];
        if (!qs_tp_leads_out(html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) return $m[0];
        $marked++;
        return str_replace($h[0], 'href="#" ' . QS_TP_OUTSIDE, $m[0]);
    }, $html);
    return $marked;
}

/** A built page as a preview keeps it: relative addresses, no loaded script, the theme switch's own scripts and words only, its outside links switched off. */
function qs_tp_page(string $html, string $projectId, array $langs, array $pages, string $up, array &$assets, bool &$scripts): string {
    $html = preg_replace('#<script\b[^>]*\bsrc="[^"]*"[^>]*>\s*</script>#i', '', $html);
    $html = preg_replace_callback('#<script\b[^>]*>(.*?)</script>#is', static function (array $m) use (&$scripts): string {
        // The page's words block (window.QS_VISITOR_WORDS) holds the switch's labels when the switch is wired: kept with it.
        $switchWords = strncmp($m[1], 'window.QS_VISITOR_WORDS=', 24) === 0 && strpos($m[1], '"themeSwitch"') !== false;
        if (!$switchWords && strpos($m[1], 'data-theme') === false) return '';
        $scripts = true;
        return $m[0];
    }, $html);
    $html = str_replace($projectId, QS_TP_PROJECT, $html);
    // Every attribute that names one address: a link, a file (a video's poster too), a form's target
    $html = preg_replace_callback('/\b(href|src|action|poster)="([^"]*)"/', static function (array $m) use ($langs, $pages, $up, &$assets): string {
        $to = qs_tp_relative(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $langs, $pages, $up, $assets);
        return $to === null ? $m[0] : $m[1] . '="' . htmlspecialchars($to, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
    }, $html);
    // A preview has no address of its own: the full address a build writes for a shared link names the server this tool
    // fetched the page from, which is gone once the tool ends and differs from one build to the next. Its line is left out.
    $html = preg_replace('#^[ \t]*<meta\s+property="og:url"\s[^>]*>[ \t]*\r?\n#mi', '', $html);
    $html = preg_replace('#<meta\s+property="og:url"\s[^>]*>#i', '', $html);
    // A link that leads out of the preview goes nowhere here; a press on it is stopped and the page tells the panel's dialog,
    // with one fixed message that carries nothing (QS_TP_SCRIPT). The page keeps that script only when it holds such a link.
    if (qs_tp_outside($html) > 0) {
        $at = strripos($html, '</body>');
        if ($at !== false) {
            $html = substr($html, 0, $at) . QS_TP_SCRIPT . "\n" . substr($html, $at);
            $scripts = true;
        }
    }
    // Lines that end with spaces only differ from one build to the next by nothing a browser shows.
    return rtrim(preg_replace('/[ \t]+\n/', "\n", str_replace("\r\n", "\n", $html))) . "\n";
}

$temp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/qs-template-previews-' . bin2hex(random_bytes(6));
$panel = null;
$site = null;
$failed = false;
try {
    // The engine's own files, and nothing an installation adds: no account, no project but the starter, no setting.
    $secureName = basename(QS_TP_SECURE);
    foreach (['init.php', '.htaccess', 'admin', 'management', 'p'] as $entry) {
        qs_tp_copy("$public/$entry", "$temp/$publicName/$entry", ['assets/template-previews/']);
    }
    foreach (['admin', 'src', 'snippets', 'user-examples'] as $entry) qs_tp_copy(QS_TP_SECURE . "/$entry", "$temp/$secureName/$entry", ['config/']);
    qs_tp_copy(QS_TP_SECURE . '/management', "$temp/$secureName/management", ['config/']);
    foreach (glob(QS_TP_SECURE . '/management/config/*') ?: [] as $f) {
        $base = basename($f);
        if (preg_match('/\.example$/', $base) || in_array($base, ['categories.php', 'assetCategories.php'], true)) {
            qs_tp_copy($f, "$temp/$secureName/management/config/$base");
        }
    }
    // One account runs every template here, and all of them together pass the default write rate (1,000 commands an hour):
    // the rate is off in this copy alone. Every other limit keeps its default, as quota.php names this key alone.
    file_put_contents("$temp/$secureName/management/config/quota.php", "<?php\nreturn ['write_rate' => []];\n");
    // The starter's keys, should this installation hold some, stay where they are: a preview calls nothing.
    require_once QS_TP_SECURE . '/src/functions/projectKeyFiles.php';
    qs_tp_copy(QS_TP_SECURE . '/projects/quicksite', "$temp/$secureName/projects/quicksite",
        ['backups/', 'qs_build/', ...array_map(static fn (string $name): string => "data/$name", qs_project_key_names_in(QS_TP_SECURE . '/projects/quicksite/data'))]);
    foreach (['.quicksite.conf', 'VERSION', 'LICENSE'] as $entry) qs_tp_copy(QS_TP_ROOT . "/$entry", "$temp/$entry");
    foreach (['logs', 'cache'] as $dir) @mkdir("$temp/$secureName/$dir", 0755, true);

    // What the web server's rules do for the panel, for PHP's built-in server.
    file_put_contents("$temp/offline.php", <<<'PHP'
<?php
function qs_tp_real_fetch(): never {
    file_put_contents(__DIR__ . '/real-fetch', 'attempted');
    throw new RuntimeException('A template preview attempted a real fetch');
}
function curl_init(...$args) { qs_tp_real_fetch(); }
function curl_multi_init(...$args) { qs_tp_real_fetch(); }
function fsockopen(...$args) { qs_tp_real_fetch(); }
function pfsockopen(...$args) { qs_tp_real_fetch(); }
function stream_socket_client(...$args) { qs_tp_real_fetch(); }
function gethostbyname(...$args) { qs_tp_real_fetch(); }
function gethostbynamel(...$args) { qs_tp_real_fetch(); }
function dns_get_record(...$args) { qs_tp_real_fetch(); }
set_error_handler(static function (int $level, string $message): bool {
    if (str_contains($message, 'wrapper is disabled in the server configuration')) qs_tp_real_fetch();
    return false;
});
PHP);
    $router = "$temp/router.php";
    file_put_contents($router, <<<'PHP'
<?php
require __DIR__ . '/offline.php';
$docroot = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($docroot . rawurldecode($path))) return false;
foreach (['/admin/api/', '/admin/', '/management/', '/p/'] as $prefix) {
    if (strpos($path . '/', $prefix) === 0) {
        $script = $prefix . 'index.php';
        $_SERVER['SCRIPT_NAME'] = $script;
        $_SERVER['SCRIPT_FILENAME'] = $docroot . $script;
        $_SERVER['PHP_SELF'] = $script;
        chdir(dirname($docroot . $script));
        require $docroot . $script;
        return true;
    }
}
return false;
PHP);
    $panelPort = qs_tp_port();
    $panel = qs_tp_serve("$temp/$publicName", $router, $panelPort, "$temp/panel.log");
    // An account for this run alone, made and signed in through the account door of the copy, which runs the shipped
    // example of the user interface with its shipped settings (no deployer's implementation or settings is copied): the
    // copy has no account, so its first run is open, and the key it asks for is read from the file the door names. The
    // password is drawn here, used once, and goes with the copy; the username is the one the copy assigns.
    [$st, $json] = qs_tp_http($panelPort, 'POST', '/management/account/setupKey', (object) []);
    $keyFile = (string) ($json['data']['file'] ?? '');
    if ($st !== 200 || $keyFile === '' || strpos($keyFile, '..') !== false) throw new RuntimeException("the copy wrote no setup key ($st)");
    $key = trim((string) @file_get_contents("$temp/$secureName/$keyFile"));
    $password = bin2hex(random_bytes(16));
    [$st, $json] = qs_tp_http($panelPort, 'POST', '/management/account/firstRun', ['key' => $key, 'display_name' => 'Template previews', 'password' => $password]);
    $login = (string) ($json['data']['login'] ?? '');
    if ($st !== 201 || $login === '') throw new RuntimeException("the copy refused the run's account ($st)");
    [$st, $json] = qs_tp_http($panelPort, 'POST', '/management/account/signIn', ['login' => $login, 'password' => $password]);
    $token = (string) ($json['data']['token'] ?? '');
    if ($st !== 200 || $token === '') throw new RuntimeException("the copy refused the run's sign-in ($st)");

    foreach ($orphans as $id) {
        qs_tp_rmdir("$previewsDir/$id");
        echo "  removed    $id\n";
    }
    foreach ($todo as $id => $t) {
        $written = [];
        $missingSamples = [];
        $scripts = false;
        $work = "$temp/out/$id";
        foreach ($t['dark'] ? ['light', 'dark'] : ['light'] as $theme) {
            [$st, $json, $raw] = qs_tp_http($panelPort, 'POST', '/management/createProject', ['name' => "Preview $id $theme", 'language' => 'en', 'switch_to' => true], $token);
            $pid = (string) ($json['data']['project_id'] ?? $json['data']['id'] ?? $json['data']['project'] ?? '');
            if ($pid === '') throw new RuntimeException("$id: no project for its run ($st)");
            $several = count($t['languages']) > 1;
            $params = ['template' => $id, 'language' => $t['languages'][0], 'multilingual' => $several,
                'languages' => $several ? $t['languages'] : [], 'darkMode' => $t['dark']];
            // The run, as the panel's runner sends it: the plan, then each phase resolved when it is reached, each step in order.
            [$st, $json] = qs_tp_http($panelPort, 'POST', "/admin/api/p/$pid/workflow-generate-steps", ['workflowId' => QS_TP_WORKFLOW, 'params' => $params], $token);
            $phases = $json['data']['phases'] ?? null;
            if ($st !== 200 || !is_array($phases) || $phases === []) throw new RuntimeException("$id: its run could not be planned ($st): " . ($json['error'] ?? ''));
            if (($json['data']['leftOut'] ?? []) !== []) throw new RuntimeException("$id: its run leaves workflows out: " . json_encode($json['data']['leftOut'], JSON_UNESCAPED_SLASHES));
            $steps = 0;
            foreach ($phases as $i => $entry) {
                if (!empty($entry['ai'])) throw new RuntimeException("$id: its run asks a model, which this tool never answers");
                [$st, $json] = qs_tp_http($panelPort, 'POST', "/admin/api/p/$pid/workflow-generate-steps", ['workflowId' => QS_TP_WORKFLOW, 'params' => $params, 'phase' => $i], $token);
                if ($st !== 200) throw new RuntimeException("$id: a phase of its run could not be resolved ($st): " . ($json['error'] ?? ''));
                foreach (($json['data']['phase']['steps'] ?? []) as $step) {
                    $method = strtoupper((string) ($step['method'] ?? 'POST'));
                    $stepParams = is_array($step['params'] ?? null) ? $step['params'] : [];
                    $uri = "/management/p/$pid/" . $step['command'] . ($method === 'GET' && $stepParams ? '?' . http_build_query($stepParams) : '');
                    [$st, , $raw] = qs_tp_http($panelPort, $method, $uri, $method === 'GET' ? null : ($stepParams ?: (object) []), $token);
                    $steps++;
                    if ($st < 200 || $st >= 300) throw new RuntimeException("$id: its step {$step['command']} failed ($st): " . substr($raw, 0, 200));
                }
            }
            // Each preview opens in its own theme, the one thing this tool sets that a run does not: the dark one in the dark
            // theme, and the light one in the light theme, which a site that follows the visitor's system would otherwise
            // not be on a dark system.
            if ($t['dark']) {
                [$st] = qs_tp_http($panelPort, 'POST', "/management/p/$pid/setThemeMode", ['default' => $theme], $token);
                if ($st !== 200) throw new RuntimeException("$id: its $theme theme could not be made the first ($st)");
            }
            [$st, $json, $raw] = qs_tp_http($panelPort, 'POST', "/management/p/$pid/build", ['name' => 'preview', 'space' => QS_TP_SPACE], $token);
            if ($st !== 201) throw new RuntimeException("$id: its build failed ($st): " . substr($raw, 0, 200));
            $build = "$temp/$secureName/projects/$pid/qs_build/preview";
            // The stylesheet the run made, read by the rule the template's own texts are read by: a command that wrote
            // a block after the width blocks shows here, never in the template's file. No preview for it.
            $sheetWhy = qs_tp_widths(['css' => (string) @file_get_contents("$build/public/" . QS_TP_SPACE . '/style/style.css')]);
            if ($sheetWhy !== null) {
                printf("  %-10s %s: the stylesheet its run made: %s\n", 'refused', $id, $sheetWhy);
                $refused++;
                continue 2;
            }
            $manifest = json_decode((string) file_get_contents("$build/build_manifest.json"), true);
            $langs = !empty($manifest['multilingual']) ? array_values((array) $manifest['languages']) : [];
            // The template's own order of languages, whatever order the project holds them in.
            if ($langs !== []) $langs = array_values(array_intersect($t['languages'], $langs));
            $pages = array_values(array_filter((array) $manifest['compiled_pages'], static fn($p) => $p !== '404'));
            $buildPublic = "$build/public";
            if (!is_array($t['samples'])) throw new RuntimeException("$id: previewSamples must map routes to answers");
            $missingSamples = array_unique(array_merge($missingSamples, qs_tp_samples("$build/secure", $t['samples'])));
            // A router of its own for each build: no build's server is started on a file another build's server ran.
            $siteRouter = "$temp/site-router-$pid.php";
            file_put_contents($siteRouter, '<?php require __DIR__ . "/offline.php"; $p = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
                . ' if ($p !== "/" && is_file($_SERVER["DOCUMENT_ROOT"] . rawurldecode($p))) return false;'
                . ' $GLOBALS["qs_tp_samples"] = ' . var_export($t['samples'], true) . '; require ' . var_export("$buildPublic/" . QS_TP_SPACE . '/index.php', true) . ';');
            $sitePort = qs_tp_port();
            $siteLog = "$temp/site-$pid.log";
            $site = qs_tp_serve($buildPublic, $siteRouter, $sitePort, $siteLog);
            $assets = [];
            $count = 0;
            // Every page fetched first: a page that needs the site's runtime in any language is left out of the preview
            // before any page is written, so every link to it is marked as leading out of the preview.
            $fetched = [];
            $runtime = [];
            foreach ($langs !== [] ? $langs : [''] as $lang) {
                foreach ($pages as $page) {
                    $uri = '/' . QS_TP_SPACE . ($lang !== '' ? "/$lang" : '') . ($page === 'home' ? '/' : "/$page");
                    [$st, , $html] = qs_tp_http($sitePort, 'GET', $uri);
                    if (is_file("$temp/real-fetch")) throw new RuntimeException("$id: a real fetch was attempted");
                    if ($st !== 200 || stripos($html, '<html') === false) throw new RuntimeException("$id: its built page $uri did not answer ($st)");
                    if (($attr = qs_tp_needs_runtime($html)) !== null) $runtime[$page] ??= $attr;
                    $fetched[$lang][$page] = $html;
                }
            }
            qs_tp_stop($site);
            $site = null;
            foreach (file($siteLog, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_contains($line, '[repeat] ') && str_contains($line, ': cannot draw ')) {
                    throw new RuntimeException("$id: a sample does not satisfy its page: $line");
                }
            }
            if (isset($runtime['home'])) {
                throw new RuntimeException("$id: its home page carries {$runtime['home']}, which needs the site's runtime: a preview does not carry it");
            }
            $left = array_keys($runtime);
            $pages = array_values(array_diff($pages, $left));
            // What a visitor of the preview can reach from its home page: a page only a left-out page leads to goes too.
            $reachable = qs_tp_reachable($fetched, $pages, $langs);
            $unreached = array_values(array_diff($pages, $reachable));
            $pages = $reachable;
            foreach ($fetched as $lang => $byPage) {
                foreach ($pages as $page) {
                    $rel = "$theme/" . ($lang !== '' ? "$lang/" : '') . "$page.html";
                    $up = str_repeat('../', substr_count($rel, '/') - 1);
                    if (!is_dir(dirname("$work/$rel"))) mkdir(dirname("$work/$rel"), 0755, true);
                    file_put_contents("$work/$rel", qs_tp_page($byPage[$page], $pid, $langs, $pages, $up, $assets, $scripts));
                    $written[] = $rel;
                    $count++;
                }
            }
            foreach (array_keys($assets) as $rel) {
                $from = "$buildPublic/" . QS_TP_SPACE . "/$rel";
                if (strpos($rel, '..') !== false || !is_file($from)) continue;
                // A project's own file once for every theme, any other (the stylesheet) once per theme.
                $to = strpos($rel, 'assets/') === 0 ? $rel : "$theme/$rel";
                // Text with one kind of line ending; anything else (a photo) byte for byte, as a line ending's bytes may
                // stand anywhere in a compressed image.
                $bytes = preg_match('/\.(?:css|js|json|svg|txt|html?)$/i', $rel) ? qs_tp_text($from) : (string) file_get_contents($from);
                if (is_file("$work/$to") && file_get_contents("$work/$to") !== $bytes) {
                    throw new RuntimeException("$id: $rel is not the same in its two themes");
                }
                if (!is_dir(dirname("$work/$to"))) mkdir(dirname("$work/$to"), 0755, true);
                file_put_contents("$work/$to", $bytes);
                if (!in_array($to, $written, true)) $written[] = $to;
            }
            printf("  built      %s, %s: %d steps, %d pages%s%s\n", $id, $theme, $steps, $count, $langs !== [] ? ' in ' . implode(', ', $langs) : '',
                ($left !== [] ? '; left out, as they need the site\'s runtime: ' . implode(', ', $left) : '')
                . ($unreached !== [] ? '; left out, as no kept page leads to them: ' . count($unreached) . ' pages' : ''));
        }
        sort($written);
        $preview = [
            'template' => hash('sha256', qs_tp_text($t['file'])),
            'engine' => $engine,
            'themes' => $t['dark'] ? ['light', 'dark'] : ['light'],
            'languages' => count($t['languages']) > 1 ? $t['languages'] : [],
            'pages' => $pages,
            // The pages left out: each needs the site's runtime (QS_TP_NEEDS_RUNTIME); a link to one leads out of the preview.
            'left' => $left,
            // The pages left out as no kept page leads to them, following the links from the home page.
            'unreached' => $unreached,
            // Whether a page kept a script (the theme switch's): the frame that shows the preview lets scripts run only then.
            'scripts' => $scripts,
            'photos' => qs_tp_photos($t['file']),
            'files' => $written,
        ];
        $missingSamples = array_values(array_intersect($pages, $missingSamples));
        if ($missingSamples !== []) {
            $preview['missingSamples'] = $missingSamples;
            echo "  no sample  $id: " . implode(', ', $missingSamples) . "\n";
        }
        file_put_contents("$work/preview.json", json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        // The whole preview replaced at once: a file a template no longer builds does not stay.
        qs_tp_rmdir("$previewsDir/$id");
        qs_tp_copy($work, "$previewsDir/$id");
    }
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, '  FAILED     ' . $e->getMessage() . "\n");
    foreach (['panel.log', 'site.log'] as $log) {
        $tail = array_slice(@file("$temp/$log", FILE_IGNORE_NEW_LINES) ?: [], -5);
        foreach ($tail as $line) fwrite(STDERR, "             $log: $line\n");
    }
} finally {
    qs_tp_stop($site);
    qs_tp_stop($panel);
    qs_tp_rmdir($temp);
}
if ($failed) {
    echo "No preview was replaced by a build that failed.\n";
    exit(1);
}
$stale = 0;
foreach ($templates as $id => $t) if (qs_tp_stale($id, $t['file'], $previewsDir, $engine) !== null) $stale++;
if ($refused > 0) echo "$refused refused: no preview built for it.\n";
echo $stale === 0 ? "Every preview is fresh.\n" : "$stale still stale.\n";
exit($stale === 0 && $refused === 0 ? 0 : 1);
