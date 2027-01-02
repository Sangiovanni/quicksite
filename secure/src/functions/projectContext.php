<?php
/**
 * Project-context loader.
 *
 * Defines the per-request PROJECT_* / CONFIG / ROUTES constants for ONE project.
 * There is no installation-wide "current project": every entry point names the
 * project the request actually targets, and calls this with it.
 *
 *   - Renderer (`public/p/index.php`): the project peeled from `/p/<id>/`.
 *   - Management dispatcher + admin-api dispatcher: the per-request projectId
 *     peeled from the URL marker, AFTER it has been validated
 *     (is_valid_project_name) and membership-checked.
 *   - Admin panel: the caller's own EDITED project (the one they selected), non-strict
 *     so an account that is a member of nothing still boots into the empty state.
 *
 * Every define is `if (!defined())`-guarded, so the FIRST caller wins and a
 * second call is a no-op — a request loads exactly one project context.
 *
 * It goes through the project's door first (projectRestore.php): from here on no
 * restore changes the project under the request, and one cut short was mended.
 *
 * @param string $projectName  Project folder name under secure/projects/.
 *                             MUST already be validated by the caller when it
 *                             comes from request input (this function only
 *                             builds paths; it does not re-validate — that is the
 *                             dispatcher's job before membership is confirmed).
 * @param callable|null $onMissing A command can answer for a project deleted as it took its lock.
 * @param bool   $strict       true  → a missing config.php / routes.php is a
 *                                     fatal install error (die with a diagnostic
 *                                     page) — the served-site + project-command
 *                                     behaviour.
 *                             false → tolerate a missing/blank project: define
 *                                     safe empty CONFIG/ROUTES and return. Used
 *                                     for GLOBAL commands, which concern no
 *                                     project, and for the panel of somebody who
 *                                     belongs to none. Never dies, never leaks.
 */
function qs_load_project_context(string $projectName, bool $strict = true, ?callable $onMissing = null): void
{
    if ($projectName !== '') {
        require_once __DIR__ . '/projectRestore.php';
        qs_project_door($projectName);
    }

    if (!defined('PROJECT_PATH')) {
        define('PROJECT_PATH', SECURE_FOLDER_PATH . DIRECTORY_SEPARATOR . 'projects' . DIRECTORY_SEPARATOR . $projectName);
        define('PROJECT_NAME', $projectName);
    }

    // PUBLIC_CONTENT_PATH is bound HERE, with the project, and nowhere else.
    // Every project serves from its own public/; no project is privileged, so there is no
    // installation-wide value left to fall back to. Binding it beside PROJECT_PATH is what
    // let the three pre-init "override the base before init.php defines it" dances
    // (management dispatcher, admin-api dispatcher, surfaceB) be deleted outright — there
    // is no competing definition to pre-empt any more.
    // Skipped for a blank project name (the tolerant path below): a caller with no
    // resolvable project has no public dir, and no global command reads the constant.
    if (!defined('PUBLIC_CONTENT_PATH') && $projectName !== '') {
        define('PUBLIC_CONTENT_PATH', PROJECT_PATH . DIRECTORY_SEPARATOR . 'public');
    }

    // --- config.php -----------------------------------------------------------
    if (!defined('CONFIG_PATH')) {
        define('CONFIG_PATH', PROJECT_PATH . DIRECTORY_SEPARATOR . 'config.php');
    }
    if (!defined('CONFIG')) {
        $config = qs_project_file(CONFIG_PATH);
        if ($config === null) {
            if ($onMissing !== null) $onMissing();
            if (!$strict) {
                qs_define_empty_project_context();
                return;
            }
            http_response_code(500);
            qs_project_context_die('config.php', CONFIG_PATH, PROJECT_NAME);
        }
        define('CONFIG', $config);
    }

    // The switch is the language count (qs_project_is_multilingual()): two or more
    // languages, multilingual; one, one-language. A config.php that still holds a
    // MULTILINGUAL_SUPPORT key is not read.
    if (!defined('MULTILINGUAL_SUPPORT')) {
        define('MULTILINGUAL_SUPPORT', qs_project_is_multilingual(CONFIG));
    }

    // --- theme flags (safe fallbacks) ----------------------------------------
    if (!defined('THEME_MODE_ENABLED')) {
        define('THEME_MODE_ENABLED', CONFIG['THEME_MODE_ENABLED'] ?? false);
    }
    if (!defined('THEME_DEFAULT')) {
        define('THEME_DEFAULT', CONFIG['THEME_DEFAULT'] ?? 'light');
    }
    if (!defined('THEME_USER_TOGGLE_ENABLED')) {
        define('THEME_USER_TOGGLE_ENABLED', CONFIG['THEME_USER_TOGGLE_ENABLED'] ?? false);
    }

    // --- routes.php -----------------------------------------------------------
    if (!defined('ROUTES_PATH')) {
        define('ROUTES_PATH', PROJECT_PATH . DIRECTORY_SEPARATOR . 'routes.php');
    }
    if (!defined('ROUTES')) {
        $routes = qs_project_file(ROUTES_PATH);
        if ($routes === null) {
            if ($onMissing !== null) $onMissing();
            if (!$strict) {
                define('ROUTES', []);
                return;
            }
            http_response_code(500);
            qs_project_context_die('routes.php', ROUTES_PATH, PROJECT_NAME);
        }
        define('ROUTES', $routes);
    }
}

/** A deletion can take the folder between the check and the open. An error inside the file is its own. */
function qs_project_file(string $file)
{
    if (!is_file($file)) {
        return null;
    }
    try {
        return require $file;
    } catch (Error $error) {
        clearstatcache();
        if ($error->getFile() !== __FILE__ || is_file($file)) {
            throw $error;
        }
        return null;
    }
}

/**
 * The install-error page for a project that cannot be loaded. Never returns.
 *
 * Never the ABSOLUTE path of the missing file, nor SECURE_FOLDER_PATH: this is
 * reachable from the PUBLIC `/p/<id>/` renderer, so an anonymous visitor to a
 * half-deleted project would get the server's directory layout. The diagnosis
 * a deployer needs is which FILE is
 * missing from which PROJECT — the project id is already in the URL they typed,
 * and the file name is a fixed string — so the page keeps every bit of that and
 * drops only the part that was never actionable. The absolute path goes to the
 * error log, where the person who can act on it is already looking.
 *
 * In a development install the path is shown, because there the audience for
 * this page IS the person holding the filesystem.
 *
 * @param string $fileName Bare name of the missing file, e.g. 'config.php'.
 * @param string $absPath  Its absolute path — logged, shown only in development.
 * @param string $project  Project id (already caller-supplied via the URL).
 */
function qs_project_context_die(string $fileName, string $absPath, string $project): void
{
    require_once __DIR__ . '/environment.php';
    error_log("QuickSite: project '{$project}' is missing {$fileName} (expected at {$absPath})");

    $safeProject = htmlspecialchars($project, ENT_QUOTES, 'UTF-8');
    $safeFile    = htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');

    $page = '<h1>QuickSite Project Error</h1>'
          . '<p><strong>Project:</strong> <code>' . $safeProject . '</code></p>'
          . '<p><strong>Missing file:</strong> <code>' . $safeFile . '</code></p>'
          . '<p>The project <strong>' . $safeProject . '</strong> cannot be served because its '
          . '<code>' . $safeFile . '</code> is missing.</p>'
          . '<p><strong>Possible causes:</strong></p>'
          . '<ul>'
          . '<li>The project does not exist, or its folder is incomplete</li>'
          . '<li><code>' . $safeFile . '</code> was deleted or never written</li>'
          . '<li>The request names the wrong project id</li>'
          . '</ul>'
          . '<p>The full path has been written to the server error log.</p>';

    if (qs_is_development()) {
        $page .= '<hr><p><strong>Expected at:</strong> <code>'
               . htmlspecialchars($absPath, ENT_QUOTES, 'UTF-8')
               . '</code><br><small>Shown because this install is configured as '
               . '<code>development</code>.</small></p>';
    }

    die($page);
}

/**
 * qs_request_origin() and qs_request_host() now live in requestRuntime.php.
 *
 * They are request-shaped helpers, not project-context ones — they were only
 * here because this is where the first caller happened to be. Moving them out
 * is what lets a production build carry them: OAuth needs the validated host,
 * and this file (which resolves secure/projects/<id>/) cannot travel.
 */
require_once __DIR__ . '/requestRuntime.php';
require_once __DIR__ . '/projectLanguage.php';   // qs_project_is_multilingual(): MULTILINGUAL_SUPPORT
/**
 * Define safe, empty project-scoped constants for the tolerant (non-strict)
 * path — a GLOBAL command, which concerns no project, or the panel of somebody
 * who belongs to none. Nothing here is authoritative or leaks; it
 * exists only so shared code reading CONFIG/ROUTES/THEME_* does not fatal.
 */
function qs_define_empty_project_context(): void
{
    if (!defined('CONFIG'))                   define('CONFIG', []);
    if (!defined('MULTILINGUAL_SUPPORT'))     define('MULTILINGUAL_SUPPORT', false);
    if (!defined('THEME_MODE_ENABLED'))       define('THEME_MODE_ENABLED', false);
    if (!defined('THEME_DEFAULT'))            define('THEME_DEFAULT', 'light');
    if (!defined('THEME_USER_TOGGLE_ENABLED')) define('THEME_USER_TOGGLE_ENABLED', false);
    if (!defined('ROUTES_PATH'))              define('ROUTES_PATH', PROJECT_PATH . DIRECTORY_SEPARATOR . 'routes.php');
    if (!defined('ROUTES'))                   define('ROUTES', []);
}
