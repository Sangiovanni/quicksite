<?php

// Define the project CONSTANTS
if (!defined('PUBLIC_FOLDER_ROOT')) {
    define('PUBLIC_FOLDER_ROOT',  $_SERVER['DOCUMENT_ROOT']);
}

if(!defined('PUBLIC_FOLDER_NAME')){
    define('PUBLIC_FOLDER_NAME', 'public');
}

if(!defined('SECURE_FOLDER_NAME')){
    define('SECURE_FOLDER_NAME', 'secure');
}

if(!defined('PUBLIC_FOLDER_SPACE')){
    define('PUBLIC_FOLDER_SPACE', '');
}

// PUBLIC_CONTENT_PATH is deliberately NOT defined here. It is RENDER-SCOPED — the style/,
// assets/ and scripts/ of ONE project — and every project serves from its own public/, so
// there is no installation-wide value it could sensibly take. It is bound beside
// PROJECT_PATH by qs_load_project_context(), which every entry point calls with the project
// the request actually targets (secure/src/functions/projectContext.php).

// ADMIN_ASSET_ROOT = where the admin panel's OWN chrome assets live (public/admin/assets/…).
// Deliberately SEPARATE from the render-scoped PUBLIC_CONTENT_PATH. The panel filemtime()s
// its own JS/CSS for cache-busting; those assets sit at the web root (public/admin/assets/) —
// always, regardless of the content space AND regardless of which project the panel edits.
// The panel binds the project it EDITS, so PUBLIC_CONTENT_PATH is that project's own public/
// and would be the wrong place to look for the panel's own chrome.
// Always the DOCUMENT_ROOT (public/), never space-prefixed.
if (!defined('ADMIN_ASSET_ROOT')) {
    define('ADMIN_ASSET_ROOT', PUBLIC_FOLDER_ROOT);
}

if(!defined('SERVER_ROOT')){
    // Remove only the rightmost occurrence of PUBLIC_FOLDER_NAME from path
    // This prevents issues when folder name appears multiple times in path
    // e.g., C:/wamp64/www/mysite/www -> C:/wamp64/www/mysite/ (not C:/wamp64//mysite/)
    $folderPattern = '/' . preg_quote(PUBLIC_FOLDER_NAME, '/') . '[\\\\\\/]?$/';
    define('SERVER_ROOT', rtrim(preg_replace($folderPattern, '', PUBLIC_FOLDER_ROOT), '/\\'));
}

if (!defined('SECURE_FOLDER_PATH')) {
    // SECURE_FOLDER_PATH = engine files (admin, management, src)
    define('SECURE_FOLDER_PATH', SERVER_ROOT . DIRECTORY_SEPARATOR . SECURE_FOLDER_NAME);
}

// ============================================================================
// SAFETY CHECK: Verify SECURE_FOLDER_PATH exists
// ============================================================================
// If the user renamed public/ without updating PUBLIC_FOLDER_NAME,
// SERVER_ROOT will be wrong and SECURE_FOLDER_PATH won't exist.
if (!is_dir(SECURE_FOLDER_PATH)) {
    http_response_code(500);
    $detectedRoot = htmlspecialchars(PUBLIC_FOLDER_ROOT);
    $computedSecure = htmlspecialchars(SECURE_FOLDER_PATH);
    $publicName = htmlspecialchars(PUBLIC_FOLDER_NAME);
    // The folder is renameable (setup.sh / setup.bat offer it), so the prose
    // below names the one this installation actually looks for rather than the
    // default. Saying "secure/" to somebody whose folder is called something
    // else sends them looking for a directory that does not exist.
    $secureName = htmlspecialchars(SECURE_FOLDER_NAME) . '/';
    $actualFolder = basename(PUBLIC_FOLDER_ROOT);
    die(
        '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' .
        '<meta name="viewport" content="width=device-width, initial-scale=1.0">' .
        '<title>QuickSite - Configuration Error</title>' .
        '<style>' .
        'body{font-family:system-ui,-apple-system,sans-serif;max-width:720px;margin:60px auto;line-height:1.6;padding:0 20px;color:#333;background:#fafafa}' .
        'h1{color:#c62828;margin-bottom:0.3em}' .
        '.subtitle{color:#666;margin-top:0}' .
        'code{background:#e8eaf0;padding:2px 6px;border-radius:3px;font-size:0.9em}' .
        'pre{background:#1e1e2e;color:#cdd6f4;padding:16px 20px;border-radius:8px;overflow-x:auto;font-size:0.88em;line-height:1.5}' .
        '.fix{margin:20px 0;padding:16px 20px;background:#fff;border-left:4px solid #4caf50;border-radius:4px;box-shadow:0 1px 3px rgba(0,0,0,0.08)}' .
        '.fix h3{margin-top:0;color:#2e7d32}' .
        '.diag{margin:20px 0;padding:14px 18px;background:#fff3e0;border-left:4px solid #ff9800;border-radius:4px}' .
        '.diag strong{color:#e65100}' .
        'hr{border:none;border-top:1px solid #ddd;margin:30px 0}' .
        'small{color:#888}' .
        '</style></head><body>' .
        '<h1>QuickSite &mdash; Configuration Error</h1>' .
        '<p class="subtitle">The <code>' . $secureName . '</code> folder could not be found.</p>' .

        '<div class="diag">' .
        '<strong>What happened:</strong>' .
        '<p style="margin-bottom:0.5em">QuickSite uses <code>PUBLIC_FOLDER_NAME</code> to find the project root. ' .
        'It strips that name from the document root path to locate the sibling <code>' . $secureName . '</code> folder.</p>' .
        '<ul style="margin-bottom:0">' .
        '<li>Your document root is: <code>' . $detectedRoot . '</code></li>' .
        '<li><code>PUBLIC_FOLDER_NAME</code> is set to: <code>' . $publicName . '</code></li>' .
        '<li>Your actual folder name is: <code>' . htmlspecialchars($actualFolder) . '</code></li>' .
        '</ul>' .
        '<p style="margin-top:0.8em">Because <code>' . $publicName . '</code> does not match <code>' . htmlspecialchars($actualFolder) . '</code>, ' .
        'QuickSite cannot find its way back to the project root and looks for <code>' . $secureName . '</code> in the wrong place: ' .
        '<code>' . $computedSecure . '</code></p>' .
        '</div>' .

        '<div class="fix"><h3>How to fix</h3>' .
        '<p>Open <code>' . htmlspecialchars($actualFolder) . '/init.php</code> and change line 9:</p>' .
        '<pre>define(\'PUBLIC_FOLDER_NAME\', \'' . $publicName . '\');  // wrong' . "\n" .
        '// change to:' . "\n" .
        'define(\'PUBLIC_FOLDER_NAME\', \'' . htmlspecialchars($actualFolder) . '\');  // correct</pre>' .
        '<p>Then refresh this page.</p></div>' .

        '<div class="fix"><h3>Alternatively, use the setup script</h3>' .
        '<p>The setup scripts handle this automatically:</p>' .
        '<pre># Linux / macOS' . "\n" .
        './setup.sh ' . htmlspecialchars($actualFolder) . "\n\n" .
        '# Windows' . "\n" .
        'setup.bat ' . htmlspecialchars($actualFolder) . '</pre></div>' .

        '<hr><p><small>Once fixed, refresh this page: nothing else is needed.</small></p>' .
        '</body></html>'
    );
}

// ============================================================================
// THE ROUTES CHECK: does the route of this entry point answer?
// ============================================================================
// One fixed answer, the same on every installation and on every server, sent
// below, before anything else runs, and writing nothing. A GET of
//
//     <URL space><namespace>qs_routes_check      e.g. /admin/api/qs_routes_check
//
// that reached THAT namespace's own entry point is answered 204 with the header
// X-QuickSite-Routes: 1. The panel's routes page asks it for each namespace, from
// the browser (AdminRouter::dispatch(), on nginx): a route missing from the
// server block sends such a request to nginx's own 404, or to another entry
// point, and neither answers this. Which entry point received the request is
// told by the script the server handed PHP, compared from its end, so a document
// root reached through a link reads the same.
//
// The name carries an underscore: no project id, no panel page and no command can
// have it, so no address of a site or of the API is ever taken by the check.
//
// The same address under a stylesheet's name (QS_ROUTES_CHECK_FILE) is answered the
// same way. The page asks it under /p/: a project's stylesheets, scripts and
// pictures are served through PHP, and a server block that answers such files
// itself (a hosting panel's second block) never sends that request here.
if (!defined('QS_ROUTES_CHECK_SEGMENT')) {
    define('QS_ROUTES_CHECK_SEGMENT', 'qs_routes_check');
    define('QS_ROUTES_CHECK_FILE', QS_ROUTES_CHECK_SEGMENT . '.css');
    define('QS_ROUTES_CHECK_HEADER', 'X-QuickSite-Routes');
}
$__qsRoutesCheck = (static function (): bool {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (!is_string($path)) {
        return false;
    }
    $tail = '/' . QS_ROUTES_CHECK_SEGMENT;
    if (!str_ends_with($path, $tail)) {
        $tail = '/' . QS_ROUTES_CHECK_FILE;
        if (!str_ends_with($path, $tail)) {
            return false;
        }
    }
    // "/admin/api", with the URL space before it when there is one.
    $asked = substr($path, 0, -strlen($tail));
    $entry = dirname(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));
    return $asked !== '' && str_ends_with($entry, $asked);
})();

// ============================================================================
// THE HOSTS: does this host answer this address?
// ============================================================================
// Where the installation declares its hosts (management/config/hosts.php), a
// project's pages answer on that project's own host and nowhere else, the panel,
// the commands and the account door on the panel's host and nowhere else. Every
// entry point passes here, before anything of the request is read or anybody
// asked: what is refused writes nothing. With no such file, this does nothing.
// ============================================================================
require_once SECURE_FOLDER_PATH . '/src/functions/previewHosts.php';
qs_hosts_bind($__qsRoutesCheck);

// ============================================================================
// HTTPS ONLY: where the deployment declares QS_HTTPS_ONLY, a request that did not
// arrive over HTTPS is turned away before anything else runs (httpsOnly.php): a GET or
// HEAD redirected to https, any other method refused. Every entry point passes here,
// /p/ included, and a refused request writes nothing.
// ============================================================================
require_once SECURE_FOLDER_PATH . '/src/functions/httpsOnly.php';
qs_https_only_enforce();

// The routes check's answer. On a project's host it also says that the panel's
// pages may read it: the editor asks it there, to tell a name that does not answer
// from a browser that does not recognize its reader. It carries nothing else.
if ($__qsRoutesCheck) {
    header(QS_ROUTES_CHECK_HEADER . ': 1');
    header('Cache-Control: no-store');
    if (qs_at_project_host()) {
        header('Access-Control-Allow-Origin: ' . qs_panel_origin());
        header('Access-Control-Expose-Headers: ' . QS_ROUTES_CHECK_HEADER);
    }
    http_response_code(204);
    exit;
}
unset($__qsRoutesCheck);

// ============================================================================
// SURFACE B: the /p/<projectId>/ gate
// ============================================================================
// Runs HERE, and only for the /p/ entry point. Here because SECURE_FOLDER_PATH is
// resolved by now — so surfaceB.php is found whatever the folders were renamed to, and
// however deep a URL space nests the install — while BASE_URL is not derived until far
// below, and the gate defines its own project-scoped BASE_URL that must win. A REFUSED
// request writes nothing: this file holds constant definitions, one is_dir() check, the
// hosts read and held to, the HTTPS-only refusal and the routes check's answer, and none
// of them writes. The engine writes in its data folders alone: neither the public folder
// nor the settings' is one.
//
// The guard is the ENTRY POINT, never the URL: '/management/p/<projectId>/<command>' also
// carries a '/p/' segment, and gating on that would refuse every project-scoped API call.
if (defined('QS_SURFACE_B_ENTRY')) {
    // Fatal hygiene, registered BEFORE the gate runs. The other three
    // dispatchers register their own shape at the top of their own entry file;
    // surface B could not, because public/p/index.php cannot name secure/ until
    // this file has resolved SECURE_FOLDER_PATH. So it registers here, at the
    // first line of surface B that is allowed to load engine code — which also
    // puts the membership gate itself inside the handler's reach.
    //
    // Without it, a fatal anywhere in a project render answered HTTP 200 with
    // PHP's own error text in the body — absolute server path included — to
    // whoever asked, and the only surface facing anonymous internet visitors
    // was the only one that did. HTML shape: a rendered site cannot answer with
    // a JSON envelope.
    //
    // Two separate defects, closed by the same call: the status (200 → 500),
    // which is wrong on every deployment regardless of php.ini, and the
    // disclosure, which qs_register_fatal_handler() also closes by forcing
    // display_errors off on a production install.
    require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php';
    qs_register_fatal_handler(QS_FATAL_SHAPE_HTML);

    require_once SECURE_FOLDER_PATH . '/src/functions/surfaceB.php';
    qs_surface_b_maybe_handle();
}

// ============================================================================
// PROJECT CONTEXT - bound per request, by whoever knows the project
// ============================================================================
// There is no installation-wide "current project". Nothing here reads a pointer:
// each entry point calls qs_load_project_context() itself with the project the
// request actually targets, AFTER shape-checking it (is_valid_project_name) and
// checking membership.
//
//   - public/p/index.php           the project peeled from /p/<projectId>/
//   - public/management/index.php  the projectId peeled from the URL marker
//   - public/admin/api/index.php   the projectId peeled from the URL marker
//   - public/admin/index.php       the caller's own EDITED project (the one they selected)
//
// This file only makes the loader reachable from all four.
require_once SECURE_FOLDER_PATH . '/src/functions/projectContext.php';

// BASE_URL = where this INSTALL (panel + management API) is. Derived
// through qs_request_origin() — validated Host, optional QS_TRUSTED_HOSTS pin, the
// scheme of qs_request_is_https() (a proxy's X-Forwarded-Proto only under
// QS_HTTPS_ONLY) — never the raw attacker-controllable header. The PUBLIC base a rendered project's links
// compose against is a SEPARATE render-scoped value (renderBootstrap.php).
if (!defined('BASE_URL')) {
    $origin = qs_request_origin();
    if (PUBLIC_FOLDER_SPACE !== '') {
        define('BASE_URL', $origin . '/' . PUBLIC_FOLDER_SPACE . '/');
    } else {
        define('BASE_URL', $origin . '/');
    }
}

// ============================================================================
// GLOBAL TEMPLATE HELPERS
// ============================================================================
// Function-definition-only files that templates may call without an
// explicit require. The file uses function_exists guards so dispatch-
// path code can also require_once it without double-declare; loading
// here just makes the helpers reachable from any page template.
//
// isOAuthLoggedIn() / getOAuthUser() — templates
// use these for "Sign in" vs "Welcome, <name>" conditional renders.
require_once SECURE_FOLDER_PATH . '/src/functions/oauthStateStore.php';

// ============================================================================
// SECURITY HEADERS - Applied to all PHP-served responses
// ============================================================================
header('X-Content-Type-Options: nosniff');
qs_send_framing(); // X-Frame-Options, or on a project's host the policy that names the panel beside it
