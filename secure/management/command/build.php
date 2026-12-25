<?php
/**
 * Build Command - Creates production-ready deployments
 * 
 * Parameters:
 * - name (optional): Custom build folder name. If omitted, auto-generates build_YYYYMMDD_HHMMSS.
 * - public (optional): Custom public folder name/path (max 5 levels, e.g., 'www/v1/public')
 * - secure (optional): Custom secure folder name (max 5 levels, e.g., 'backend')
 * - space (optional): URL path prefix - creates subdirectory inside public folder (max 5 levels, e.g., '' or 'space')
 *                     When set, all public files are placed in: {public}/{space}/
 *                     This allows multiple sub-websites on the same domain (e.g., http://site.com/space/en/)
 * - include_secrets (optional, default false): carry the project's real secrets, its OAuth client secrets
 *                     and the API keys its pages use (only for someone who may set each kind it holds:
 *                     qs_include_secrets_refusal()). Without it a placeholder stands for each, which the
 *                     built site reads as not set.
 *
 * Output: secure/projects/<id>/qs_build/<name>/ — outside the project's public/,
 * so no URL reaches it. Retention is N = 1: a project holds one build, a second
 * build is refused, and a FAILED build removes its own partial directory.
 * No zip is stored; downloadBuild archives the folder on demand and streams it.
 *
 * The site it produces is self-contained: a front controller copied from
 * src/runtime/site/index.php, parameterised by one generated data file beside
 * it, plus the pre-compiled pages and the small runtime that renders them. A
 * build that cannot answer a request is discarded rather than reported as a
 * success (see the servability gate near the end).
 *
 * Security:
 * - File locking prevents concurrent builds
 * - Public and secure folders must have different root directories
 * - Build size must not exceed MAX_BUILD_SIZE_MB
 */
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToPhpCompiler.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php'; // qs_safe_copy
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php';
require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/LockManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/buildSiteRuntime.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php'; // qs_invalidate_space_cache
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

// Get optional parameters for renaming folders in build
// Defaults are standard names (public/secure/''), NOT the QuickSite installation's own folder names
$params = $trimParametersManagement->params();
$buildPublicName = $params['public'] ?? 'public';
$buildSecureName = $params['secure'] ?? 'secure';
$buildPublicSpace = $params['space'] ?? '';
$buildCustomName = $params['name'] ?? '';

// Whether the build carries the project's real secrets (see the OAuth step and the API keys' after it).
// Off by default: the build then writes a placeholder for each. Only someone who may set the keys may
// ask, so a secret leaves the installation only through someone who could have entered it.
$buildIncludesSecrets = filter_var($params['include_secrets'] ?? false, FILTER_VALIDATE_BOOLEAN);
if ($buildIncludesSecrets) {
    qs_include_secrets_refusal('build')?->send();
}
// The kinds of key it may carry are the caller's own: a key of another kind that somebody else saves
// while the build is made is left out of it, as one nobody asked for.
$buildSecretKinds = $buildIncludesSecrets ? qs_caller_key_kinds() : [];

// Validate optional custom build name. An empty text is a field left empty; any other shape is refused.
if ($buildCustomName !== '') {
    if (!is_string($buildCustomName)) {
        qs_type_refusal('name')->send();
    }
    if (strlen($buildCustomName) > 100) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('name must be 100 characters or less')
            ->withErrors([['field' => 'name', 'max_length' => 100, 'actual_length' => strlen($buildCustomName)]])
            ->send();
    }
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $buildCustomName)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('name must contain only letters, numbers, hyphens, underscores and dots (must start with alphanumeric)')
            ->withErrors([['field' => 'name', 'value' => $buildCustomName, 'allowed' => 'a-z, A-Z, 0-9, -, _, . (start with alphanumeric)']])
            ->send();
    }
}

// Validate public folder name parameter.
// `isset`, not `!empty`: an explicit `public: ''` (or `'0'`) is a value the
// caller chose, and `!empty` would skip BOTH this format check and the
// containment guard below, reaching the build with an empty name — the same
// hole as `public: '.'` spelled differently.
if (isset($params['public'])) {
    // Type validation
    if (!is_string($params['public'])) {
        qs_type_refusal('public')->send();
    }
    
    // Path validation (max 5 levels like movePublicRoot)
    if (!is_valid_relative_path($buildPublicName, 255, 5, false)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid public folder name (max 5 levels deep, e.g., 'app/v1/public')")
            ->withErrors([
                ['field' => 'public', 'value' => $buildPublicName],
                ['constraints' => [
                    'max_length' => 255,
                    'max_depth' => 5,
                    'allowed_chars' => 'a-z, A-Z, 0-9, hyphen, underscore, forward slash',
                    'empty_allowed' => false
                ]]
            ])
            ->send();
    }
}

// Validate secure folder name parameter. `isset`, not `!empty` — see the
// public block above.
if (isset($params['secure'])) {
    // Type validation
    if (!is_string($params['secure'])) {
        qs_type_refusal('secure')->send();
    }
    
    // Path validation (max 5 levels deep, like public folder)
    if (!is_valid_relative_path($buildSecureName, 255, 5, false)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid secure folder name (max 5 levels deep, e.g., 'app' or 'backend/core')")
            ->withErrors([
                ['field' => 'secure', 'value' => $buildSecureName],
                ['constraints' => [
                    'max_length' => 255,
                    'max_depth' => 5,
                    'allowed_chars' => 'a-z, A-Z, 0-9, hyphen, underscore, forward slash',
                    'empty_allowed' => false
                ]]
            ])
            ->send();
    }
}

// Validate space parameter (PUBLIC_FOLDER_SPACE - URL path prefix); an empty text is a field left empty
if (isset($params['space']) && $params['space'] !== '') {
    // Type validation
    if (!is_string($params['space'])) {
        qs_type_refusal('space')->send();
    }
    
    // Path validation (max 5 levels, can be empty)
    if (!is_valid_relative_path($buildPublicSpace, 255, 5, true)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid space parameter (subdirectory for public files, max 5 levels, e.g., '' or 'space/v1')")
            ->withErrors([
                ['field' => 'space', 'value' => $buildPublicSpace],
                ['constraints' => [
                    'max_length' => 255,
                    'max_depth' => 5,
                    'allowed_chars' => 'a-z, A-Z, 0-9, hyphen, underscore, forward slash',
                    'empty_allowed' => true,
                    'note' => 'Creates subdirectory inside public folder where all public files are placed (e.g., "space" creates {public}/space/index.php)'
                ]]
            ])
            ->send();
    }
}

// Security validation: the secure folder must not end up inside the public one.
//
// Comparing only the FIRST PATH SEGMENT of each name answers a different
// question from the one the explanation below asks: `public='.'` passes it —
// and `.` makes the public content path the build ROOT, so the whole secure
// folder would become a child of the deployed document root, which is exactly
// what that explanation promises cannot happen.
// qs_build_paths_conflict() answers the real question (containment) and keeps
// the shared-root rule the example_invalid below documents.
// Unconditional: the names always have values (the defaults), the default pair
// passes, and gating this on "was a parameter supplied" is what let an explicit
// empty name through.
{
    $publicRoot = explode('/', $buildPublicName)[0];
    $secureRoot = explode('/', $buildSecureName)[0];
    $pathConflict = qs_build_paths_conflict($buildPublicName, $buildSecureName);

    if ($pathConflict !== null) {
        ApiResponse::create(400, 'validation.shared_parent_folder')
            ->withMessage('Public and secure folders cannot share the same root directory for security reasons')
            ->withData([
                'public_root' => $publicRoot,
                'secure_root' => $secureRoot,
                'conflict' => $pathConflict,
'explanation' => 'If both folders share a parent, the secure folder could be accessible from the public web space through path traversal',
                'example_valid' => [
                    'public' => 'www/assets',
                    'secure' => 'backend/core'
                ],
                'example_invalid' => [
                    'public' => 'app/public',
                    'secure' => 'app/secure'
                ]
            ])
            ->send();
    }
}

// Validate source folders exist before starting build
if (!is_dir(PUBLIC_FOLDER_ROOT)) {
    ApiResponse::create(500, 'server.internal_error')
        ->withMessage('Source public folder does not exist')
        ->withData(['path' => PUBLIC_FOLDER_ROOT])
        ->send();
}

if (!is_dir(SECURE_FOLDER_PATH)) {
    ApiResponse::create(500, 'server.internal_error')
        ->withMessage('Source secure folder does not exist')
        ->withData(['path' => SECURE_FOLDER_PATH])
        ->send();
}

// Define build path before locking (so we can scope the lock to this build).
// qs_build_root() — secure/projects/<id>/qs_build/, OUTSIDE the served public/.
$buildPath = qs_build_root();
$timestamp = date('Ymd_His');
/** The answer to a build asked for while the project has one. Ends the request. */
function refuse_existing_build(string $existingBuild): void {
    // A finished build that carries the project's real keys is not this caller's to clear when
    // they may not set each kind it holds: the way forward below would only be refused.
    $beyond = qs_build_is_complete($existingBuild) ? qs_key_kinds_not_callers(qs_build_secret_kinds($existingBuild)) : [];
    if ($beyond !== []) {
        ApiResponse::create(409, 'conflict.already_exists')
            ->withMessage('This project already has a build that carries its real ' . qs_key_kinds_named($beyond)
                . '. Only someone who may set them can delete it: ask them before building again.')
            ->withData([
                'existing_build' => $existingBuild,
                'complete'       => true,
                'kinds'          => $beyond,
                'hint'           => 'Only someone who may set each kind of key a build carries may download it or delete it.',
            ])
            ->send();
    }
    ApiResponse::create(409, 'conflict.already_exists')
        ->withMessage('This project already has a build. Delete it before building again.')
        ->withData([
            'existing_build' => $existingBuild,
            'complete'       => qs_build_is_complete($existingBuild),
            'hint'           => 'Download it first with downloadBuild if you want to keep a copy, then remove it with deleteBuild and run build again.',
            'next_steps'     => ['download' => 'downloadBuild', 'delete' => 'deleteBuild']
        ])
        ->send();
}
// Retention is N = 1: a project holds ONE build, and a second build is REFUSED
// rather than overwriting it. Refused HERE — before the lock, before any
// directory is created — so a build that was never going to be allowed to
// replace the existing one never touches it.
$existingBuild = qs_build_current();
if ($existingBuild !== null) {
    refuse_existing_build($existingBuild);
}
// The auto name is second-resolution: mkdir'd with no existence check, two
// builds inside the same second would make the second one answer 500
// server.directory_create_failed on an operation that is perfectly legitimate.
// Disambiguate with a suffix instead. At N = 1 the refusal above already
// guarantees an empty qs_build/, so this loop is belt and braces against a
// stray same-second directory.
if ($buildCustomName !== '') {
    $buildFolderName = $buildCustomName;
} else {
    $buildFolderName = 'build_' . $timestamp;
    for ($suffix = 2; $suffix <= 100 && is_dir($buildPath . '/' . $buildFolderName); $suffix++) {
        $buildFolderName = 'build_' . $timestamp . '_' . $suffix;
    }
}
$buildFullPath = $buildPath . '/' . $buildFolderName;

// A site whose pages need a key is never built without it in silence: a file of keys that cannot be
// read is told now, before anything is made. A project whose pages need none is built as it is.
require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
$signInRoutes = array_intersect(array_map('strval', array_column(qs_oauth_project_routes(), 'route')), qs_project_pages());
qs_project_keys_refusal([...($signInRoutes !== [] ? [QS_OAUTH_KEY_FILE] : []), ...(qs_api_keyed_by_pages() !== [] ? [QS_API_KEY_FILE] : [])])?->send();

// Every drawing is cleaned on its way into the build: a project that holds one waits for what cleans it.
$noDom = qs_extension_refusal('dom');
if ($noDom !== null && (qs_publish_holds_drawing(PUBLIC_CONTENT_PATH . '/style') || qs_publish_holds_drawing(PUBLIC_CONTENT_PATH . '/assets'))) {
    $noDom->send();
}

// === CRITICAL SECTION: Use file lock to prevent concurrent builds ===
// The lock is the project's, because a project holds one build: scoped to the build's
// name, two requests under two names could both pass the refusal above before either
// made its folder, and both land. Another project builds at the same time.
$lockId = 'build_' . PROJECT_NAME;
$lock = acquireLock($lockId);

if (!$lock) {
    ApiResponse::create(409, 'conflict.operation_in_progress')
        ->withMessage('Another build of this project is already in progress. Please wait and try again.')
        ->withData(['buildName' => $buildFolderName])
        ->send();
}

// Asked again under the lock: a request that passed the refusal above just before
// another one finished would otherwise land a second build beside it.
$existingBuild = qs_build_current();
if ($existingBuild !== null) {
    release_build_lock();
    refuse_existing_build($existingBuild);
}

// Release the lock. SUCCESS PATH ONLY — a failed build must call
// abort_build() instead, which also removes the partial directory.
//
// This function used to be named for a cleanup it did not do: its comment said
// "release lock and cleanup on error" and its body released the lock and
// nothing else. Of ~30 failure exits exactly one (the size-limit breach) also
// deleted the directory, so every other failure left a partial build on disk
// forever — quota-counted, and indistinguishable from a good build. Under N = 1
// that partial would BLOCK the next build, which is what makes the cleanup
// below load-bearing rather than tidy-up.
function release_build_lock() {
    global $lock;
    if ($lock) {
        releaseLock($lock);
    }
}

/**
 * Take the completion marker off a build folder that is about to be removed.
 *
 * The manifest goes first and on its own: one file's removal succeeds where a
 * whole tree's may not, and a folder left behind without it reads incomplete
 * (qs_build_is_complete()), so it is never downloaded as a build.
 */
function build_unmark_complete(string $buildFolder): void {
    $manifest = $buildFolder . '/build_manifest.json';
    if (is_file($manifest) || is_link($manifest)) {
        @unlink($manifest);
    }
}

/**
 * Abandon a build in progress: release the lock, then remove everything this
 * run created, and answer.
 *
 * The partial must not survive. If the removal itself fails we say so in the
 * response AND leave the build without a manifest: build_manifest.json is
 * written after the build's last check, and removed here before anything else,
 * so "no manifest" is the durable incomplete marker that getBuild reports and
 * that the next build's refusal message carries.
 *
 * @param ApiResponse $response The refusal to send once the disk is clean.
 */
function abort_build(ApiResponse $response) {
    global $buildFullPath;

    // This removal is the one that answers: the shutdown hook armed below stands down.
    $GLOBALS['__qs_build_partial'] = null;
    release_build_lock();

    $removed = null;
    if (isset($buildFullPath) && $buildFullPath !== '' && is_dir($buildFullPath)) {
        build_unmark_complete($buildFullPath);
        $removed = deleteDirectory($buildFullPath) && !is_dir($buildFullPath);
    }
    // What the build wrote, and removed, is measured again at the next read.
    qs_invalidate_space_cache((string) PROJECT_NAME);

    // withData() REPLACES; merge so the caller's own diagnosis survives.
    if ($removed === false) {
        // The warning says what is on disk: a manifest that could not be removed either
        // leaves a folder that reads as complete, and the caller is told it is not.
        $stillMarked = is_file($buildFullPath . '/build_manifest.json');
        $response->withData(array_merge($response->getData() ?? [], [
            'partial_build_removed' => false,
            'warning'               => $stillMarked
                ? 'The incomplete build directory could not be removed, and neither could its build_manifest.json: getBuild reports it as complete, and it is not. Remove it with deleteBuild before building again.'
                : 'The incomplete build directory could not be removed. It carries no build_manifest.json, so getBuild reports it as incomplete; remove it with deleteBuild before building again.'
        ]));
    } elseif ($removed === true) {
        $response->withData(array_merge($response->getData() ?? [], [
            'partial_build_removed' => true
        ]));
    }

    $response->send();
}

// Step 1: Create/clear build directory
if (!file_exists($buildPath)) {
    if (!mkdir($buildPath, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create build directory")
        );
    }
}

// There is no per-name "already exists" check here. At N = 1 the retention
// refusal above has already established that qs_build/ holds no build at all,
// and a refusal here would be the one call site where the cleanup below could
// delete a GOOD build rather than a partial. The one refusal, asked twice, is
// raised before anything is created.

// Create build folder
if (!mkdir($buildFullPath, 0755, true)) {
    abort_build(
        ApiResponse::create(500, 'server.directory_create_failed')
            ->withMessage("Failed to create timestamped build folder")
    );
}

// From here until the build passes its last check, a request that ends any other
// way than through abort_build() — a fatal error, the time or the memory limit —
// still releases the lock and removes what it built, as abort_build() does. A
// partial would otherwise stay in qs_build/, holding the OAuth secret when the
// build was asked to carry it. The manifest is written after the last check and
// the hook disarmed right after that write; what the hook removes it unmarks
// first, so a partial it could not remove never reads as a complete build that
// downloadBuild hands out.
$GLOBALS['__qs_build_partial'] = $buildFullPath;
register_shutdown_function(static function (): void {
    $partial = $GLOBALS['__qs_build_partial'] ?? null;
    if (!is_string($partial) || $partial === '') {
        return;
    }
    release_build_lock();
    if (is_dir($partial)) {
        build_unmark_complete($partial);
        deleteDirectory($partial);
    }
    qs_invalidate_space_cache((string) PROJECT_NAME);
});

// Create build directory structure using configured names
// If space parameter is provided, public files go inside space subdirectory (like movePublicRoot)
$publicBasePath = $buildFullPath . '/' . $buildPublicName;
$publicContentPath = $buildPublicSpace !== '' 
    ? $publicBasePath . '/' . $buildPublicSpace 
    : $publicBasePath;

$directories = [
    $buildFullPath . '/' . $buildPublicName,
    $publicContentPath,
    $publicContentPath . '/style',
    $publicContentPath . '/assets',
    $buildFullPath . '/' . $buildSecureName,
    $buildFullPath . '/' . $buildSecureName . '/src',
    $buildFullPath . '/' . $buildSecureName . '/src/classes',
    $buildFullPath . '/' . $buildSecureName . '/src/functions',
    $buildFullPath . '/' . $buildSecureName . '/templates',
    $buildFullPath . '/' . $buildSecureName . '/templates/pages',
    $buildFullPath . '/' . $buildSecureName . '/translate'
];

foreach ($directories as $dir) {
    if (!file_exists($dir) && !mkdir($dir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create directory: {$dir}")
        );
    }
}

// Step 2: Emit the entry point
//
// A build's entry point is COPIED from src/runtime/site/index.php and
// PARAMETERISED WITH DATA — one small generated file beside it holding the
// project id, the folder names and the URL space.
//
// It used to be copied from the project's own public/ and then rewritten with
// four preg_replace calls. No project has ever held an index.php or an init.php
// there, so the file_exists() guard skipped both silently and the build emitted
// no entry point at all while answering 201; the block those patches targeted
// had also been moved into qs_load_project_context(), so all four matched
// nothing. There was no source to copy and no block to patch, because a
// QuickSite INSTALL has no root entry point either — its web root is
// deliberately free so the engine never squats the domain. A built site is the
// opposite case: it is the whole site at its root, and every request must
// funnel into it. That entry point is now a real file in the repository, which
// is what lets it be linted, grepped and opened rather than existing only
// inside a build nobody served.
$entryPointSource = qs_site_runtime_source();
if (!is_file($entryPointSource)) {
    abort_build(
        ApiResponse::create(500, 'server.internal_error')
            ->withMessage('The built-site entry point is missing from this QuickSite installation')
            ->withData(['expected' => 'src/runtime/site/index.php'])
    );
}

if (($copyError = qs_safe_copy($entryPointSource, $publicContentPath . '/index.php', 'build')) !== null) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the site entry point (index.php)')
            ->withData(['reason' => $copyError])
    );
}

// The funnel, beside the content it serves.
if (file_put_contents($publicContentPath . '/.htaccess', qs_site_htaccess($buildPublicSpace)) === false) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the request funnel (.htaccess)')
    );
}

// With a URL space the content sits one or more levels below the document
// root, so the funnel above covers /<space>/ and the root gets nothing at all.
// Give the root its own guard, so a bare "/" does not answer with a listing of
// the deployment's folders. It deliberately does not funnel: the root is not
// this site's.
if ($buildPublicSpace !== ''
    && file_put_contents($publicBasePath . '/.htaccess', qs_site_root_htaccess()) === false) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the document-root .htaccess')
    );
}

// The secure folder refuses every request, whatever it is named: nothing in it is
// served, and this keeps it so where a server's root is set too high.
if (file_put_contents($buildFullPath . '/' . $buildSecureName . '/.htaccess', qs_site_secure_htaccess()) === false) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the secure folder\'s .htaccess')
    );
}

// SECURITY — the PUBLISH boundary. These two copies are the point
// where a file stops being project data and becomes something a web server
// hands to the public, so this is where the publish allowlist applies. They
// used to go through FileSystem.php's generic copyDirectory(), which recurses
// and copies with no filter at all — so an executable or server-config file
// planted in a project by any means rode an ordinary build into a deploy root.
// Refusals are reported, not fatal: a stray file must not fail a build.
// Every drawing (.svg) is cleaned on its way, however it came into the project.
$skippedUnpublishable = [];
$cleanedDrawings = [];

if (!qs_copy_publishable_directory(PUBLIC_CONTENT_PATH . '/style', $publicContentPath . '/style', $skippedUnpublishable, $cleanedDrawings)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to copy /style/ directory")
    );
}

if (!qs_copy_publishable_directory(PUBLIC_CONTENT_PATH . '/assets', $publicContentPath . '/assets', $skippedUnpublishable, $cleanedDrawings)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to copy /assets/ directory")
    );
}

// The parameters the entry point reads. PROJECT_NAME is the REAL project id:
// it names this site's browser-storage namespace (`qsp_<PROJECT_NAME>_<key>`)
// and its theme key, so a built site claiming a different identity from the
// same project at /p/<id>/ would read back none of the visitor's stored state.
//
// Written AFTER the copy above, because two of them are decided here, once for
// the build, and a built page makes no check of its own: the `?v=` number every
// page writes after the files it links (the time of this build, so a browser
// fetches them again after a new build is deployed), and the icon (linked only
// when the build carries its file — a link to a missing file fails on every
// page view).
//
// QuickSite's own words for the site's visitor are decided here too, one set per
// language of the site (the toasts, the theme switch's labels, the 404 and fatal
// pages: qs_visitor_words()), so the build carries them and no word file.
require_once SECURE_FOLDER_PATH . '/src/functions/runtimeHandoff.php';
$siteIcon = qs_page_icon_path();
$siteWords = [];
foreach (qs_project_language_codes() as $siteLanguage) {
    $siteWords[$siteLanguage] = qs_visitor_words($siteLanguage);
}
require_once SECURE_FOLDER_PATH . '/src/functions/resolverRegistry.php';
$installationHelp = null;
foreach (qs_resolvers_load_sidecar() as $entry) {
    foreach (qs_resolver_normalize_entry($entry) as $resolver) {
        if (($resolver['endpoint'] ?? null) === QS_INSTALLATION_HELP) {
            $installationHelp = ['root' => realpath(SERVER_ROOT), 'secure' => SECURE_FOLDER_NAME];
            break 2;
        }
    }
}
$siteConfigPhp = qs_site_config_php(
    (string) PROJECT_NAME,
    $buildPublicName,
    $buildSecureName,
    $buildPublicSpace,
    time(),
    qs_page_icon_linked($siteIcon, $publicContentPath) ? $siteIcon : null,
    $siteWords
);
if (file_put_contents($publicContentPath . '/qs-site.php', $siteConfigPhp) === false) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the site parameters (qs-site.php)')
    );
}
// A build that reads the installation's own help records the installation it was made in beside its two folders, on the
// server alone: downloadBuild leaves the record out (QS_BUILD_INSTALLATION_RECORD, buildSiteRuntime.php).
if ($installationHelp !== null && is_string($installationHelp['root']) && $installationHelp['root'] !== ''
    && file_put_contents($buildFullPath . '/' . QS_BUILD_INSTALLATION_RECORD,
        qs_build_installation_record_php($installationHelp['root'], (string) $installationHelp['secure'])) === false
) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the installation record (' . QS_BUILD_INSTALLATION_RECORD . ')')
    );
}

// Copy LICENSE file to build root (MIT License requirement)
if (file_exists(SERVER_ROOT . '/LICENSE')) {
    if (($copyError = qs_safe_copy(SERVER_ROOT . '/LICENSE', $buildFullPath . '/LICENSE', 'build')) !== null) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy LICENSE file")
                ->withData(['reason' => $copyError])
        );
    }
}

// Copy sitemap.txt from project public folder (if generated)
$projectSitemapPath = PROJECT_PATH . '/public/sitemap.txt';
if (file_exists($projectSitemapPath)) {
    // Best effort — a missing sitemap is not a build failure. Suppressed so a
    // failed copy cannot print the absolute source path into the response.
    @copy($projectSitemapPath, $publicContentPath . '/sitemap.txt');
}

// Step 3: Copy secure folder files (selective)

// Copy routes.php
if (($copyError = qs_safe_copy(PROJECT_PATH . '/routes.php', $buildFullPath . '/' . $buildSecureName . '/routes.php', 'build')) !== null) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to copy routes.php")
            ->withData(['reason' => $copyError])
    );
}

// Copy config.php
if (($copyError = qs_safe_copy(PROJECT_PATH . '/config.php', $buildFullPath . '/' . $buildSecureName . '/config.php', 'build')) !== null) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to copy config.php")
->withData(['reason' => $copyError])
    );
}

// Copy specific class files
// The classes a SERVED page needs — which is not the same set as the classes
// that RENDER one. A build carries no JsonToHtmlRenderer: its pages are already
// compiled, and that is the whole point of compiling them. It does carry the
// server-side data path, because a resolver-backed page fetches its data on
// every request and no amount of precompilation can do that ahead of time.
//
//   Page / Translator / TrimParameters  render + route + translate
//   DataResolver                        fires a route's resolvers
//   OutboundUrlPolicy                   vets the URL before the call
//   IframeSandbox                       per-domain sandbox policy
$classFiles = [
    'Page.php',
    'Translator.php',
    'TrimParameters.php',
    'DataResolver.php',
    'OutboundUrlPolicy.php',
    'IframeSandbox.php',
    'OAuthHandler.php',
    'UrlPolicy.php',
    'TagRegistry.php',
    'RegexPatterns.php',
];

foreach ($classFiles as $file) {
    $source = SECURE_FOLDER_PATH . '/src/classes/' . $file;
    $dest = $buildFullPath . '/' . $buildSecureName . '/src/classes/' . $file;
    
    if (($copyError = qs_safe_copy($source, $dest, 'build')) !== null) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy class file: {$file}")
                ->withData(['reason' => $copyError])
        );
    }
}

// Copy the function files the compiled pages' runtime requires.
// String.php: removePrefix() + friends, used by TrimParameters.
// projectLanguage.php: the single project-language detection point, required
// by BOTH TrimParameters and Translator — omit it and a built site fatals on
// its first page at a require_once, not at a translation lookup.
// routeHelpers.php: the canonical ':name' ↔ '__name' mapping. The compiler
// writes this build's page folders through it, so the entry point must READ
// them through the same function — a second spelling is how a param route
// stops resolving on one surface and keeps resolving on the other.
// aliasRouting.php: URL aliases, applied by the /p/<id>/ renderer and by a
// built site through one implementation.
// errorHygiene.php: turns a fatal into a neutral 500 instead of a 200 with the
// server's absolute paths in the visitor's page. Required by the front
// controller on EVERY request, not only by the OAuth path that first needed it.
// contentSecurityPolicy.php: the one policy both surfaces send. A built site
// used to send none at all, so the deployed artifact was less protected than
// its own preview; and the policy's connect-src is DERIVED from this project's
// API registry, which is why it has to travel rather than be baked into the
// entry point as a string.
// socialPreview.php: the description, Open Graph and X tags every page writes in
// its head, from the social values compiled below; their addresses are composed
// per request by requestRuntime.php's qs_full_address().
// textMarkers.php: the markers a translation's word may carry, read by a compiled
// text node and removed wherever formatting cannot show, as the renderer does.
//
// The rest are the REQUEST-time half of the engine. Each has an authoring
// counterpart that deliberately does NOT travel: apiRegistry is the read half
// of ApiEndpointManager, resolverRegistry the read half of resolverHelpers,
// jsonIo the one function resolverCache needed out of utilsManagement. A build
// carries the half that serves a page and leaves the half that edits one behind.
$functionFiles = [
    'String.php',
    'projectLanguage.php',
    'routeHelpers.php',
    'aliasRouting.php',
    'jsonIo.php',
    'environment.php',
    'opcacheHygiene.php',
'apiRegistry.php',
    'resolverRegistry.php',
    'installationHelpSource.php',
    'runtimePlaceholders.php',
    'repeatPolicy.php',
    'repeatRuntime.php',
    'textMarkers.php',
    'runtimeHandoff.php',
    'projectKeyFiles.php',
    'apiKeys.php',
    'resolverCache.php',
    'serverFetch.php',
    'resolverRuntime.php',
    'oauthRuntime.php',
    'requestRuntime.php',
    'oauthStateStore.php',
    'oauthProviderHelpers.php',
    'errorHygiene.php',
    'contentSecurityPolicy.php',
    'socialPreview.php',
];

foreach ($functionFiles as $file) {
    $source = SECURE_FOLDER_PATH . '/src/functions/' . $file;
    $dest   = $buildFullPath . '/' . $buildSecureName . '/src/functions/' . $file;

    if (($copyError = qs_safe_copy($source, $dest, 'build')) !== null) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy function file: {$file}")
                ->withData(['reason' => $copyError])
        );
    }
}

// Copy /translate/ directory (only default.json in mono-language mode)
$translateDestPath = $buildFullPath . '/' . $buildSecureName . '/translate';
if (!is_dir($translateDestPath)) {
    mkdir($translateDestPath, 0755, true);
}

if (MULTILINGUAL_SUPPORT) {
    // Multilingual: copy all translation files. Deliberately the generic
    // copyDirectory() and NOT the publish-filtered copier: translations land in
    // the SECURE sibling folder, which a deployment never serves, so this is
    // not a publish boundary and filtering here would drop files for no gain.
    if (!copyDirectory(PROJECT_PATH . '/translate', $translateDestPath)) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy /translate/ directory")
        );
    }
} else {
    // Mono-language: copy only default.json
    $defaultJsonPath = PROJECT_PATH . '/translate/default.json';
    if (file_exists($defaultJsonPath)) {
        if (($copyError = qs_safe_copy($defaultJsonPath, $translateDestPath . '/default.json', 'build')) !== null) {
            abort_build(
                ApiResponse::create(500, 'server.file_write_failed')
                    ->withMessage("Failed to copy default.json")
                    ->withData(['reason' => $copyError])
            );
        }
    } else {
        abort_build(
            ApiResponse::create(404, 'file.not_found')
                ->withMessage("default.json not found - required for mono-language mode")
        );
    }
}

// Copy the project data the SERVED page reads at request time.
//
// These three are the difference between a build that renders markup and a build
// that runs a site. Each is read on the request path, not at authoring time:
//
//   aliases.json          alias resolution, before routing
//   route-resolvers.json  which resolvers a route fires
//   api-endpoints.json    what `@api/endpoint` resolves to
//
// ⚠ The iframe sandbox policy is NOT in this loop. It is install-wide, so it is
// bundled separately below — from the INSTALL's config, never from the project,
// which does not carry it. That copy must NOT be a best-effort `continue` like
// this loop: a build that shipped no policy would fall back to the strictest
// sandbox and silently break every allowed embed in the built site.
//
// Everything else under data/ stays behind on purpose: page-events and
// state-stores are compiled INTO the pages, privacy/assets metadata feed the
// authoring UI, and the project's keys, OAuth's and the APIs', are written
// separately (see below).
$runtimeDataFiles = [
    'aliases.json',
    'route-resolvers.json',
    'api-endpoints.json',
];
$dataDir = $buildFullPath . '/' . $buildSecureName . '/data';
foreach ($runtimeDataFiles as $dataFile) {
    $dataSource = PROJECT_PATH . '/data/' . $dataFile;
    if (!file_exists($dataSource)) {
        continue;
    }
    if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create the build's data directory")
        );
    }
    if (($copyError = qs_safe_copy($dataSource, $dataDir . '/' . $dataFile, 'build')) !== null) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy {$dataFile}")
                ->withData(['reason' => $copyError])
        );
    }
}

// The embed sandbox policy, bundled from the INSTALL (not the project).
//
// A built site reads its policy at <secure>/data/embed-policy.json (IframeSandbox
// resolves the bundled copy inside a build). The source is the install's live
// embed-policy.json, or, when a deployer has not created one, the tracked
// .example (which ships the YouTube default). One of the two ALWAYS exists, so —
// unlike the best-effort loop above — this never ships a build with no policy. A
// build that carried none would fall back to the strictest sandbox and break
// every allowed embed in the deployed site with no error anywhere.
$embedPolicySource = SECURE_FOLDER_PATH . '/management/config/embed-policy.json';
if (!is_file($embedPolicySource)) {
    $embedPolicySource = SECURE_FOLDER_PATH . '/management/config/embed-policy.json.example';
}
if (!is_file($embedPolicySource)) {
    abort_build(
        ApiResponse::create(500, 'server.file_not_found')
            ->withMessage('Embed policy is missing: neither embed-policy.json nor its .example is present, so the build would ship no sandbox rules and every embed would break')
    );
}
// The source must PARSE before it is copied. IframeSandbox falls back to the
// strictest sandbox on a policy it cannot decode, so copying a malformed source
// would ship a build in which every allowed embed is silently blocked —
// fail-closed, and noticed only when a video is blank on the deployed site.
// Abort and name the file instead: a deployer whose policy is broken has to be
// told, not handed a default they did not choose.
$embedPolicyRaw = file_get_contents($embedPolicySource);
if ($embedPolicyRaw === false || !is_array(json_decode($embedPolicyRaw, true))) {
    abort_build(
        ApiResponse::create(500, 'server.invalid_json')
            ->withMessage('Embed policy is not valid JSON: <secure>/management/config/'
                . basename($embedPolicySource)
                . ' could not be decoded, so the build would ship a policy its runtime cannot read and every embed in the deployed site would fall to the strictest sandbox. Fix that file, then build again.')
            ->withData(['reason' => json_last_error_msg()])
    );
}
if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
    abort_build(
        ApiResponse::create(500, 'server.directory_create_failed')
            ->withMessage("Failed to create the build's data directory")
    );
}
if (($copyError = qs_safe_copy($embedPolicySource, $dataDir . '/embed-policy.json', 'build')) !== null) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to copy the embed policy into the build')
            ->withData(['reason' => $copyError])
    );
}

// OAuth — the providers the deployed site signs in with, and their BUILD keys.
//
// A build carries only what its project uses: the entries, from the installation's provider
// list, of the providers its sign-in routes name. A route that takes its provider from the
// address (`{:provider}`) names none, so for it the build carries every offered provider the
// project has build keys for. The entries hold public addresses only.
//
// The keys are the project's BUILD set — never its preview set, so a key made for testing on this
// installation never leaves it. Each client id is written as it is: it is public, every sign-in
// shows it to the browser. A secret is a credential, and a build folder is handed whole to anyone
// with build permission, so it goes in only when a caller who may set the keys asks
// (`include_secrets`); otherwise the file keeps its shape and the secret is a placeholder the built site reads as
// not set (qs_oauth_carried_set()). The deployer then writes the secret into the file on the server,
// or sets QS_OAUTH_<PROVIDER>_CLIENT_SECRET there, which the sign-in reads first.
//
// What is missing is reported, never guessed: a provider carried without build keys, a secret left
// out, a provider a route names that the installation does not offer, and an address route with no
// keys at all. The builds page shows it, with the way to the OAuth providers page.
require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
$oauthOffered = qs_oauth_providers();
$oauthKeys = qs_oauth_keys_read();
$oauthCarried = [];
$oauthNotOffered = [];
$oauthFromAddress = false;
$projectPages = qs_project_pages();
foreach (qs_oauth_project_routes() as $oauthRoute) {
    // A sign-in left for a route the project does not have needs no key.
    if (!in_array((string) $oauthRoute['route'], $projectPages, true)) {
        continue;
    }
    $oauthId = $oauthRoute['provider'];
    if ($oauthId === null) {
        $oauthFromAddress = true;
    } elseif (isset($oauthOffered[$oauthId])) {
        $oauthCarried[$oauthId] = $oauthOffered[$oauthId];
    } else {
        $oauthNotOffered[$oauthId] = true;
    }
}
$oauthAddressWithoutKeys = false;
if ($oauthFromAddress) {
    $oauthKeyed = array_filter($oauthOffered, fn($id) => isset($oauthKeys[$id]['build']), ARRAY_FILTER_USE_KEY);
    $oauthCarried += $oauthKeyed;
    $oauthAddressWithoutKeys = $oauthKeyed === [];
}
$oauthBuildKeys = [];
$oauthSecretsLeftOut = [];
$buildCarriesOAuthSecrets = false;
foreach (array_keys($oauthCarried) as $oauthId) {
    if (isset($oauthKeys[$oauthId]['build'])) {
        [$oauthSet, $oauthLeftOut] = qs_oauth_carried_set((string) $oauthId, $oauthKeys[$oauthId]['build'], in_array('oauth', $buildSecretKinds, true));
        $oauthBuildKeys[$oauthId] = ['build' => $oauthSet];
        if ($oauthLeftOut) {
            $oauthSecretsLeftOut[] = (string) $oauthId;
        } elseif ($oauthSet['client_secret'] !== null) {
            $buildCarriesOAuthSecrets = true;
        }
    }
}
$oauthReport = [
    'providers'                   => array_keys($oauthCarried),
    'missing_build_keys'          => array_values(array_diff(array_keys($oauthCarried), array_keys($oauthBuildKeys))),
    'secrets_left_out'            => $oauthSecretsLeftOut,
    'not_offered'                 => array_keys($oauthNotOffered),
    'address_routes_without_keys' => $oauthAddressWithoutKeys,
];
if ($oauthCarried !== []) {
    if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create the build's data directory")
        );
    }
    if (!qs_json_write($dataDir . '/oauth-providers.json', (object) $oauthCarried, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES, LOCK_EX, "\n")) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write the build's OAuth provider list")
        );
    }
    if ($oauthBuildKeys !== []) {
        if (!qs_json_write($dataDir . '/oauth-secrets.json', (object) $oauthBuildKeys, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES, LOCK_EX, "\n")) {
            abort_build(
                ApiResponse::create(500, 'server.file_write_failed')
                    ->withMessage("Failed to write the build's OAuth keys")
            );
        }
    }
}

// The API KEYS — what the deployed pages send to the APIs they read on the server, and to which one.
//
// Only the APIs a page's resolver calls with a key, and only the BUILD set of each, as for the sign-in: a
// key no page uses, and every preview key, stay on this installation. The file says of each API the server
// its key is for, which the deployed site holds any key to, the one in the file and the one its server's
// variable gives (qs_api_key_for()). It is written even when no key was ever saved, so that whoever deploys
// has one place to put it; what is missing is reported, never guessed (qs_api_build_keys()).
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
$apiBuildKeys = qs_api_build_keys(in_array('api', $buildSecretKinds, true));
if ($apiBuildKeys['keys'] !== []) {
    if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create the build's data directory")
        );
    }
    if (!qs_json_write($dataDir . '/' . QS_API_KEY_FILE, (object) $apiBuildKeys['keys'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES, LOCK_EX, "\n")) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write the build's API keys")
        );
    }
}
// The files of keys are readable by the server's own user only.
qs_project_key_files_protect(dirname($dataDir));
$secretsIncluded = array_keys(array_filter(['oauth' => $buildCarriesOAuthSecrets, 'api' => $apiBuildKeys['carries']]));

// The consent runtime, PRECOMPUTED.
//
// The live site builds this payload by reading data/consent.json and walking
// the storage registry through consentHelpers + storageHelpers — authoring code
// that pulls in translationHelpers and the whole utility drawer. None of that
// belongs in a deployed site, and none of it needs to run per request: the
// answer only changes when the author edits the consent config or the storage
// registry, which means it changes when they rebuild.
//
// So the build computes it once and ships the result as data. Without this the
// consent layer silently FAILED OPEN in production: qs.js treats an absent
// window.QS_CONSENT as "no consent layer configured" and lets every write
// through, so a project that had configured consent lost the gate entirely
// while its policy pages went on promising it.
require_once SECURE_FOLDER_PATH . '/src/functions/consentHelpers.php';
$consentPayload = qs_consent_payload();
if ($consentPayload !== null) {
    if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create the build's data directory")
        );
    }
    if (!qs_json_write($dataDir . '/consent-runtime.json', $consentPayload, JSON_UNESCAPED_SLASHES)) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write the consent runtime payload")
        );
    }
}

// The social values, COMPILED. Every built page writes its description, Open
// Graph and X tags from them (socialPreview.php): the project's own values, plus
// the Media entry of each picture they name (its size, its type, its description),
// written only for a picture this build carries. A built page reads this one file
// and never Media's metadata, which stays behind with the authoring data. With no
// value set there is no file, and every page writes what it derives from its
// title, its address and the site's name.
require_once SECURE_FOLDER_PATH . '/src/functions/socialPreview.php';
$socialValues = qs_social_values(PROJECT_PATH);
if ($socialValues['site'] !== [] || $socialValues['pages'] !== []) {
    $socialCompiled = ['site' => $socialValues['site'], 'pages' => $socialValues['pages'], 'media' => []];
    $socialPictures = array_merge([$socialValues['site']['picture'] ?? null], array_column($socialValues['pages'], 'picture'));
    foreach (array_unique(array_filter($socialPictures, 'is_string')) as $socialKey) {
        $socialEntry = qs_social_picture(PROJECT_PATH, $socialKey);
        if ($socialEntry !== null && is_file($publicContentPath . '/assets/' . $socialKey)) {
            $socialCompiled['media'][$socialKey] = $socialEntry;
        }
    }
    if (!is_dir($dataDir) && !mkdir($dataDir, 0755, true)) {
        abort_build(
            ApiResponse::create(500, 'server.directory_create_failed')
                ->withMessage("Failed to create the build's data directory")
        );
    }
    // Every level is a map: a route named 0 must stay a key, never become a list.
    if (!qs_json_write($dataDir . '/social-preview.json', $socialCompiled, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT)) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write the social values")
        );
    }
}

// Step 4: Compile menu.php and footer.php using JsonToPhpCompiler
$compiler = new JsonToPhpCompiler();

// Compile menu
$menuJsonPath = PROJECT_PATH . '/templates/model/json/menu.json';
if (file_exists($menuJsonPath)) {
    $menuJson = json_decode(file_get_contents($menuJsonPath), true);
    if ($menuJson === null) {
        abort_build(
            ApiResponse::create(500, 'server.internal_error')
                ->withMessage("Failed to parse menu.json")
        );
    }
    
    $menuPhp = $compiler->compileMenuOrFooter($menuJson);
    if (file_put_contents($buildFullPath . '/' . $buildSecureName . '/templates/menu.php', $menuPhp) === false) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write compiled menu.php")
        );
    }
}

// Compile the consent layer — the banner and the popup.
//
// Site-wide rather than per-route, like the live render treats them. They are
// ordinary structures, so they compile the same way the menu and footer do.
//
// Without these a built site shipped the consent MAP but none of the markup:
// qs.js would gate every non-essential storage write and the visitor would
// never be shown anything to consent to.
foreach (['consent-banner', 'consent-popup'] as $consentStructure) {
    $consentJsonPath = PROJECT_PATH . '/templates/model/json/' . $consentStructure . '.json';
    if (!file_exists($consentJsonPath)) {
        continue;
    }
    $consentJson = json_decode(file_get_contents($consentJsonPath), true);
    if ($consentJson === null) {
        abort_build(
            ApiResponse::create(500, 'server.internal_error')
                ->withMessage("Failed to parse {$consentStructure}.json")
        );
    }
    $consentPhp = $compiler->compileMenuOrFooter($consentJson);
    $consentDest = $buildFullPath . '/' . $buildSecureName . '/templates/' . $consentStructure . '.php';
    if (file_put_contents($consentDest, $consentPhp) === false) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write compiled {$consentStructure}.php")
        );
    }
}

// Compile footer
$footerJsonPath = PROJECT_PATH . '/templates/model/json/footer.json';
if (file_exists($footerJsonPath)) {
    $footerJson = json_decode(file_get_contents($footerJsonPath), true);
    if ($footerJson === null) {
        abort_build(
            ApiResponse::create(500, 'server.internal_error')
                ->withMessage("Failed to parse footer.json")
        );
    }
    
    $footerPhp = $compiler->compileMenuOrFooter($footerJson);
    if (file_put_contents($buildFullPath . '/' . $buildSecureName . '/templates/footer.php', $footerPhp) === false) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write compiled footer.php")
        );
    }
}

// Step 4.5: Compile API endpoints config to JavaScript
require_once SECURE_FOLDER_PATH . '/src/classes/ApiEndpointManager.php';
$apiManager = new ApiEndpointManager(PROJECT_PATH);
$apiConfigPath = $buildFullPath . '/' . $buildPublicName . '/' . ($buildPublicSpace !== '' ? $buildPublicSpace . '/' : '') . 'scripts/qs-api-config.js';

// Ensure scripts directory exists in build
$scriptsDir = dirname($apiConfigPath);
if (!is_dir($scriptsDir)) {
    mkdir($scriptsDir, 0755, true);
}

// Write compiled API config
if (!$apiManager->writeCompiledJs($apiConfigPath)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write qs-api-config.js")
    );
}

// Step 4.6: Compile routes schema to JavaScript: window.QS_ROUTES, the
// project's route table (every pattern and its :params). The page's own route
// reaches the browser separately, as window.QS_ROUTE. routeHelpers is loaded
// via utilsManagement which build.php already depends on.
$routesMetaPath = $scriptsDir . '/qs-route-schema.js';
if (!writeRoutesMetaFile(ROUTES, $routesMetaPath)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write qs-route-schema.js")
    );
}

// Write qs-enums.js for the build. The runtime QS.enum() (and the
// componentList render mode) reads from window.QS_ENUMS, populated by
// this file. Built sites still need it — without it, any binding with
// enum-resolved fields would fall back to raw values + console-warn.
require_once SECURE_FOLDER_PATH . '/src/classes/EnumSyncHelper.php';
$enumsSyncResult = EnumSyncHelper::sync(PROJECT_PATH, $scriptsDir);
if (!($enumsSyncResult['ok'] ?? false)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write qs-enums.js: " . ($enumsSyncResult['error'] ?? 'unknown'))
    );
}

// Copy qs.js (required for all interaction/event functionality).
// Read the shared ENGINE runtime from its engine-owned home, NOT from the
// project's own public/ (PUBLIC_CONTENT_PATH). A non-served project's PUBLIC_CONTENT_PATH
// is its own public/, which has no qs.js — so reading it there would silently
// ship a build with no qs.js.
$qsJsSource = SECURE_FOLDER_PATH . '/src/runtime/qs.js';
if (file_exists($qsJsSource)) {
    if (($copyError = qs_safe_copy($qsJsSource, $scriptsDir . '/qs.js', 'build')) !== null) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to copy qs.js")
                ->withData(['reason' => $copyError])
        );
    }
}

// Load page-level events for compilation into pages
$pageEventsFile = PROJECT_PATH . '/data/page-events.json';
$allPageEvents = [];
if (file_exists($pageEventsFile)) {
    $pageEventsContent = @file_get_contents($pageEventsFile);
    if ($pageEventsContent !== false) {
        $allPageEvents = json_decode($pageEventsContent, true) ?? [];
    }
}

// Load per-page state stores for compilation into pages (window.QS_STATE_STORES)
$stateStoresFile = PROJECT_PATH . '/data/state-stores.json';
$allStateStores = [];
if (file_exists($stateStoresFile)) {
    $stateStoresContent = @file_get_contents($stateStoresFile);
    if ($stateStoresContent !== false) {
        $allStateStores = json_decode($stateStoresContent, true) ?? [];
    }
}

// Step 5: Compile all pages based on ROUTES
$compiledPages = [];
$repeatRoutes = [];
$repeatWarnings = [];
$recordRepeatPage = static function (array $structure, string $route) use (&$repeatRoutes, &$repeatWarnings): void {
    if (!qs_structure_has_repeat($structure)) {
        return;
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
    $failure = qs_first_unsafe_structure_param($structure, true, true);
    if ($failure !== null) {
        abort_build(qs_unsafe_structure_param_response($failure));
    }
    $repeatRoutes[] = $route;
    array_push($repeatWarnings, ...qs_repeat_source_warnings($structure, $route));
};

// Load RouteLayoutManager for menu/footer visibility settings
require_once SECURE_FOLDER_PATH . '/src/classes/RouteLayoutManager.php';
$layoutManager = new RouteLayoutManager();

// First compile 404 page (special case) - supports folder structure
// 404 pages inherit layout from root (default: menu=true, footer=true)
$page404JsonPath = resolvePageJsonPath('404');
if ($page404JsonPath !== null && file_exists($page404JsonPath)) {
    $page404Json = json_decode(file_get_contents($page404JsonPath), true);
    if ($page404Json === null) {
        abort_build(
            ApiResponse::create(500, 'server.internal_error')
                ->withMessage("Failed to parse 404.json")
        );
    }
    
    // Get layout for 404 page (inherits from root)
    $layout404 = $layoutManager->getEffectiveLayout('404');
    $page404Events = $allPageEvents['404'] ?? [];
    $page404Stores = $allStateStores['404'] ?? [];
    $recordRepeatPage($page404Json, '404');
    $page404Php = $compiler->compilePage($page404Json, '404', $layout404['menu'], $layout404['footer'], $page404Events, $page404Stores);
    // Create folder structure in build
    @mkdir($buildFullPath . '/' . $buildSecureName . '/templates/pages/404', 0755, true);
    $page404FilePath = $buildFullPath . '/' . $buildSecureName . '/templates/pages/404/404.php';
    
    if (file_put_contents($page404FilePath, $page404Php) === false) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write compiled 404.php")
        );
    }
    
    $compiledPages[] = '404';
}

// Then compile regular route pages (supports nested routes)
$allRoutes = flattenRoutes(ROUTES);
$skippedPages = [];
foreach ($allRoutes as $route) {
    $pageJsonPath = resolvePageJsonPath($route);
    
    if ($pageJsonPath === null || !file_exists($pageJsonPath)) {
        // Track skipped pages (route exists but JSON missing)
        $skippedPages[] = $route;
        continue;
    }
    
    $pageJson = json_decode(file_get_contents($pageJsonPath), true);
    if ($pageJson === null) {
        abort_build(
            ApiResponse::create(500, 'server.internal_error')
                ->withMessage("Failed to parse {$route}.json")
        );
    }
    
    // Use route name as title (capitalize first letter of last segment).
    // A `:slug` segment as the leaf would give a useless title
    // like ':slug'; titles for param routes are handled at request time
    // anyway (the per-route .php file looks up page.titles.<routePath>).
    $routeName = basename($route);
    $pageTitle = ucfirst(str_replace('-', ' ', ltrim($routeName, ':')));

    // Get layout settings (with inheritance)
    $pageLayout = $layoutManager->getEffectiveLayout($route);
    $routeEvents = $allPageEvents[$route] ?? [];
    $routeStores = $allStateStores[$route] ?? [];
    $recordRepeatPage($pageJson, $route);
    $pagePhp = $compiler->compilePage($pageJson, $route, $pageLayout['menu'], $pageLayout['footer'], $routeEvents, $routeStores);

    // Create folder structure in build: route/route.php
    // Sanitise `:slug` → `__slug` for the build output path
    // (NTFS reserves ':'). Matches the source-side convention used by
    // resolvePageJsonPath. Helper in routeHelpers.php (already required
    // via utilsManagement.php which build.php depends on).
    $fsRoute = paramRoutePathToFs($route);
    $fsRouteName = paramRouteSegmentToFs($routeName);
    $buildPageDir = $buildFullPath . '/' . $buildSecureName . '/templates/pages/' . $fsRoute;
    @mkdir($buildPageDir, 0755, true);
    $pageFilePath = $buildPageDir . '/' . $fsRouteName . '.php';
    
    if (file_put_contents($pageFilePath, $pagePhp) === false) {
        abort_build(
            ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage("Failed to write compiled page: {$route}.php")
        );
    }
    
    $compiledPages[] = $route;
}

// A page that reads data answers with the project's own error page when it cannot be drawn: a source that is
// down, a setting that stops a call, a repeat past its limits. That page is no route, so it goes into the
// build of a site that has such a page.
$readsData = $repeatRoutes !== [];
foreach (qs_resolvers_load_sidecar() as $resolverRoute => $resolverEntry) {
    $readsData = $readsData || (in_array((string) $resolverRoute, $projectPages, true)
        && array_filter(qs_resolver_normalize_entry($resolverEntry), static fn (array $config): bool => ($config['kind'] ?? 'data') === 'data') !== []);
}
if ($readsData && !in_array('500', $compiledPages, true)) {
    $errorStructurePath = resolvePageJsonPath('500');
    if ($errorStructurePath !== null) {
        $errorStructure = json_decode((string) file_get_contents($errorStructurePath), true);
        $errorDir = $buildFullPath . '/' . $buildSecureName . '/templates/pages/500';
        @mkdir($errorDir, 0755, true);
        $layout = $layoutManager->getEffectiveLayout('500');
        if (is_array($errorStructure)) {
            $recordRepeatPage($errorStructure, '500');
        }
        if (!is_array($errorStructure) || file_put_contents($errorDir . '/500.php',
            $compiler->compilePage($errorStructure, '500', $layout['menu'], $layout['footer'])) === false) {
            abort_build(ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage('Failed to compile the project 500 page'));
        }
    }
}

if ($repeatRoutes !== [] && !qs_json_write($buildFullPath . '/' . $buildSecureName . '/data/repeat-routes.json',
    $repeatRoutes, JSON_UNESCAPED_SLASHES)) {
    abort_build(ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage('Failed to write the repeat route list'));
}

// Step 6: Create README.txt with deployment instructions.
//
// The URL space used to be absent from these instructions entirely: they said
// "point your document root to <public>/" while the site actually lived one or
// more levels below it, so a deployer following them exactly reached a root
// that serves nothing.
$spaceNote = $buildPublicSpace !== ''
    ? "\n  This site is mounted under a URL SPACE: it answers at\n"
    . "    http://your-domain/{$buildPublicSpace}/\n"
    . "  The document root is still {$buildPublicName}/, and the site's own files\n"
    . "  live in {$buildPublicName}/{$buildPublicSpace}/. A bare \"/\" is NOT this site.\n"
    : '';

// The verification URLs in step 4 have to carry the space, or a spaced build's
// instructions ask the deployer to test a path that is deliberately not theirs.
$readmeSpacePrefix = $buildPublicSpace !== '' ? '/' . $buildPublicSpace : '';
$readmeHome        = $readmeSpacePrefix . '/';

// A secret the build left out is the deployer's to put in: the README says how, beside the steps.
$oauthReadmeNote = '';
if ($oauthSecretsLeftOut !== []) {
    $oauthVariables = array_map(fn($id) => qs_oauth_server_variable($id) . '_CLIENT_SECRET', $oauthSecretsLeftOut);
    $oauthReadmeNote = "\nOAUTH SIGN-IN:\n\n"
        . '  The client secret of ' . implode(', ', $oauthSecretsLeftOut) . " was left out of this build:\n"
        . "  sign-in with it is not configured until, on the server, you either\n"
        . "    - write the secret into {$buildSecureName}/data/oauth-secrets.json, in place of\n"
        . "      the value that starts with \"REPLACE THIS VALUE\", or\n"
        . '    - set ' . implode(', ', $oauthVariables) . " in the server's environment,\n"
        . "      which the sign-in reads first.\n";
}

// So is an API key: each API whose key is not in the build is named with its variable and its one server;
// one whose address takes no key is named apart, as putting a key in would change nothing.
$apiReadmeNote = '';
$apiKeysToPut = array_diff_key(
    array_filter($apiBuildKeys['keys'], static fn (array $sets): bool => qs_is_key_placeholder($sets['build']['key'])),
    array_flip($apiBuildKeys['report']['unsendable'])
);
if ($apiKeysToPut !== [] || $apiBuildKeys['report']['unsendable'] !== []) {
    $apiReadmeNote = "\nAPI KEYS:\n\n";
}
if ($apiKeysToPut !== []) {
    $apiReadmeNote .= "  Pages of this site read these APIs with a key this build does not hold. Such a\n"
        . "  page answers an error until, on the server, you either\n"
        . "    - write the key into {$buildSecureName}/data/" . QS_API_KEY_FILE . ", in place of the value that\n"
        . "      starts with \"REPLACE THIS VALUE\", or\n"
        . "    - give it in the configuration of this site's own server, by the line below, which\n"
        . "      the site reads first: the address the key is for, a space, then the key in the\n"
        . "      place of the-key, one value in its quotes. In Apache it stands in the site's\n"
        . "      <VirtualHost>, in nginx where the site's PHP is handed over (fastcgi_pass).\n\n";
    foreach ($apiKeysToPut as $apiId => $sets) {
        $apiVariable = $apiBuildKeys['variables'][$apiId];
        $apiReadmeNote .= "    {$apiId}\n"
            . "      sent to:   {$sets['build']['origin']}, and nowhere else\n";
        if ($apiVariable === null) {
            $apiReadmeNote .= "      variable:  none, as another API's id gives the same name\n";
            continue;
        }
        foreach (qs_api_variable_lines($apiVariable, $sets['build']['origin']) as $serverName => $serverLine) {
            $apiReadmeNote .= '      ' . str_pad("$serverName:", 11) . "$serverLine\n";
        }
    }
}
if ($apiBuildKeys['report']['unsendable'] !== []) {
    $apiReadmeNote .= ($apiKeysToPut === [] ? '' : "\n")
        . '  No key is sent to the address of ' . implode(', ', $apiBuildKeys['report']['unsendable']) . ": it is not https, or does\n"
        . "  not name one server plainly. Change it in the project, then build again.\n";
}

// The files of keys this build has, each readable by the server's own user only.
$readmeKeyFiles = implode('', array_map(static fn (string $file): string => "   - {$buildSecureName}/data/{$file}: 600, owned by the account PHP runs as\n",
    array_filter(array_values(QS_PROJECT_KEY_FILES), static fn (string $file): bool => is_file($dataDir . '/' . $file))));

$readme = <<<README
=======================================================
PRODUCTION BUILD - DEPLOYMENT INSTRUCTIONS
=======================================================

Generated on: %DATE%

FOLDER STRUCTURE:

  your-server/
  ├── {$buildPublicName}/    <-- This IS your web root (document root)
  └── {$buildSecureName}/    <-- Sibling folder, next to the public one

DEPLOYMENT STEPS:

1. Upload both folders to your server so they sit side by side.
   Point your web server's document root to the {$buildPublicName}/ folder.
   Example with a typical hosting layout:
     /home/user/htdocs/{$buildPublicName}/    <- document root
     /home/user/htdocs/{$buildSecureName}/    <- private, not web-accessible
{$spaceNote}

2. Permissions (should already be correct from the build):
   - Directories: 755
   - Files: 644
{$readmeKeyFiles}   - PHP must be able to read {$buildSecureName}/

3. Web server. Every build ships configuration for BOTH Apache and nginx —
   the .htaccess files and {$buildSecureName}/nginx_routes.conf. Each is
   ignored by the server it is not for, so there is nothing to choose here
   and nothing to rebuild if you move hosts.

   APACHE — mod_rewrite must be enabled and the document root must allow
   .htaccess to take effect (AllowOverride All, or at least FileInfo +
   Options + Indexes). Without it the request funnel is ignored and every
   page except the home page answers 404. {$buildSecureName}/.htaccess
   refuses every request to that folder, in case a document root is ever
   set one level too high (AllowOverride AuthConfig, or All, lets it act).

   NGINX — .htaccess is not read at all. A snippet describing THIS site is
   included at:
     {$buildSecureName}/nginx_routes.conf
   Copy it where only root can write (for example /etc/nginx/snippets/,
   under a name of your own) and add that copy inside your server { } block:
     include /etc/nginx/snippets/your-site.conf;
   or paste its location block into your server { } block. Then reload:
     nginx -t && nginx -s reload
   Do not include the file from the site's own folder: nginx loads its
   configuration as root, and the account PHP runs as can write in
   {$buildSecureName}/. Copy the new file again after each new build.

   If your vhost has more than one server block — some hosting panels
   generate two — the right one is the block containing `location ~ \.php$`.

   YOUR SITE MAY ALREADY SERVE PAGES BEFORE YOU DO THIS, and that is
   normal — not a sign you can skip it, and not a sign something is
   wrong. Panel-generated vhosts usually already carry
   `try_files \$uri \$uri/ /index.php...` plus `index index.php`, because
   that is what every front-controller app needs, and a build is one.
   Measured on CloudPanel: every page, the 404 page, styling and
   language switching all worked with no include at all.

   What the include adds on top of that:
     - a directory URL such as /assets/ answers with YOUR 404 page
       instead of nginx's grey "403 Forbidden"
     - the security headers reach your static files
     - the routing is stated by this build instead of inherited from a
       panel template that the panel may regenerate

   The snippet is a fragment, not a vhost: it assumes you already have a
   server block that serves .php from {$buildPublicName}/ through php-fpm.
   It also needs one line in your own PHP handler — `try_files \$uri =404;`
   — without which a request like /assets/anything.png/x.php makes PHP
   execute the image. Read the top of nginx_routes.conf before reloading;
   it explains both, and what to do if your panel generates TWO server
   blocks (CloudPanel does).

4. Test — by FETCHING PAGES, not by reloading the server.
   `nginx -t` and `apachectl configtest` only parse the configuration. Both
   report success for a deployment that answers 500 or 404 on every page.
   Three requests tell you it is really working:

     a) your-domain{$readmeHome}
        -> your home page.

     b) your-domain{$readmeSpacePrefix}/<a page from COMPILED PAGES below>
        -> that page. A ":name" segment in that list is a placeholder —
           put a real value there, e.g. products/:slug -> products/anything.

     c) your-domain{$readmeSpacePrefix}/no-such-page
        -> YOUR 404 page, not the web server's grey one.

   (c) is the one that matters: it is what proves the request funnel is
   reaching the site. (a) and (b) can both pass while it is not.

   Then check that styling loads, and language switching if multilingual.
{$oauthReadmeNote}{$apiReadmeNote}
REQUIREMENTS:
- PHP 8.3 or newer, with mod_php / php-fpm serving the document root
- No PHP extensions beyond the defaults, no Composer, no database

NOTES:
- This is a production build (no management API included)
- No database required — QuickSite is entirely file-based
- All pages are pre-compiled for performance
- Language mode: %LANG_MODE%

COMPILED PAGES: %PAGES%

=======================================================
README;

$readme = str_replace('%DATE%', date('Y-m-d H:i:s'), $readme);
$readme = str_replace('%PAGES%', implode(', ', $compiledPages), $readme);
$langMode = MULTILINGUAL_SUPPORT ? 'Multilingual (all language files included)' : 'Mono-language (default.json only)';
$readme = str_replace('%LANG_MODE%', $langMode, $readme);

file_put_contents($buildFullPath . '/README.txt', $readme);

// Step 6a: Generate nginx config snippet for nginx users.
//
// The BUILT SITE's config, not the install's. It used to call
// generate_nginx_config() — the installer's own generator — so every build
// shipped locations for /admin/, /management/, /admin/api/ and /p/, none of
// which exist in a build, plus instructions to include a differently-named file
// from a path that is not there and to define a named location "or every
// project URL answers 500". A deployer must not be handed configuration for
// namespaces that do not exist.
$nginxConfig = qs_site_nginx_config($buildPublicName, $buildSecureName, $buildPublicSpace);
file_put_contents($buildFullPath . '/' . $buildSecureName . '/nginx_routes.conf', $nginxConfig);

// Step 6b: The build's manifest. Composed here and WRITTEN AFTER THE LAST CHECK
// below, on purpose: its presence is what marks the build COMPLETE
// (qs_build_is_complete), which is how a build that survived a failed cleanup
// stays distinguishable from a good one. A check that can still discard the
// build therefore runs before the write. Its bytes are counted now, so the size
// and the quota judge the build as it will be once the file is there.
//
// It names nothing of the installation that made it: the file travels inside
// every downloaded build, and getBuild answers it to whoever reads the project.
$manifest = [
    'name' => $buildFolderName,
    'created' => date('c'), // ISO 8601 format
    'created_timestamp' => time(),
    'public' => $buildPublicName,
    'secure' => $buildSecureName,
    'space' => $buildPublicSpace,
    'multilingual' => MULTILINGUAL_SUPPORT,
    'languages' => qs_project_is_multilingual() ? qs_project_language_codes() : ['default'],
    'default_language' => qs_project_default_language(),
    'compiled_pages' => $compiledPages,
    'pages_count' => count($compiledPages),
    // Recorded here, not only in the build response, because it changes what the
    // deliverable IS — a build carrying real keys is a credential, not just a
    // website — and the moment that matters most is the DOWNLOAD, which happens
    // long after this response is gone. getBuild merges the manifest, so the
    // builds page can warn before the archive leaves the server. It names each
    // kind of key the build carries, and a manifest without it is read as
    // carrying every kind (qs_build_secret_kinds()).
    'secrets_included' => $secretsIncluded,
    // What the deployed site's sign-in and its calls to APIs have and lack (see the two steps
    // above), kept here for the same reason: the builds page warns from the manifest.
    'oauth' => $oauthReport,
    'api_keys' => $apiBuildKeys['report'],
    'quicksite_version' => qs_local_version()
];
$manifestFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

// Check build size (prevent resource exhaustion)
$buildSizeBytes = getDirectorySize($buildFullPath) + qs_json_size($manifest, $manifestFlags);
$buildSizeMB = round($buildSizeBytes / 1024 / 1024, 2);
$maxBuildSizeMB = CONFIG['MAX_BUILD_SIZE_MB'] ?? 500;

if ($buildSizeMB > $maxBuildSizeMB) {
    abort_build(
        ApiResponse::create(413, 'validation.size_limit_exceeded')
            ->withMessage("Build size exceeds maximum allowed size")
            ->withData([
                'build_size_mb' => $buildSizeMB,
                'max_size_mb' => $maxBuildSizeMB,
                'note' => 'Increase MAX_BUILD_SIZE_MB in config.php if needed'
            ])
    );
}

// The storage quota, once the build's size is known: charged to the project's
// owner, and a build that does not fit is removed like any other failed one.
if (qs_quota_storage_limited()) {
    $quotaCallerId = (string) qs_caller_id();
    $quotaBreach = qs_quota_check_storage(qs_quota_storage_owner((string) PROJECT_NAME, $quotaCallerId),
        $buildSizeBytes, $quotaCallerId, ['project' => (string) PROJECT_NAME, 'kind' => 'build', 'landed' => true]);
    if ($quotaBreach !== null) {
        abort_build(
            ApiResponse::create(507, 'quota.storage_exceeded')
                ->withMessage($quotaBreach['message'])
                ->withData($quotaBreach['data'])
        );
    }
}

// === CAN THIS BUILD SERVE A REQUEST? ===
//
// Asked before success is reported, because "the build completed" and "the
// build can serve" were never the same claim and only the first was ever
// checked. A build could write its pages, its styles and its assets, answer
// 201 operation.success, and contain no entry point of any kind — with an
// .htaccess funnelling every request to a file that was not there.
//
// The gate walks the request path: the funnel target, the parameters it reads,
// the project data, the runtime the compiled pages require, the menu and
// footer they pull in, every compiled route's page at the exact path routing
// will compute for it, and the 404. Structural, not a render — rendering is
// proven by serving the build — but it fails on exactly what used to pass.
//
// The last check, and BEFORE the manifest is written: a build that fails here
// was never marked complete, and it goes out through abort_build() like every
// other failure: lock released, partial removed, removal verified.
$servabilityProblems = qs_site_verify_servable(
    $buildFullPath,
    $buildPublicName,
    $buildSecureName,
    $buildPublicSpace,
    $compiledPages
);

if (!empty($servabilityProblems)) {
    abort_build(
        ApiResponse::create(500, 'server.internal_error')
            ->withMessage('The build completed but cannot serve requests, so it was discarded')
            ->withData([
                'problems'       => $servabilityProblems,
                'problems_count' => count($servabilityProblems),
                'explanation'    => 'A build is pre-compiled pages plus the runtime that serves them. This one is missing part of the request path, so deploying it would produce a site that answers nothing.'
            ])
    );
}

// NO ZIP IS WRITTEN HERE, and that is the point. The folder is the build:
// downloadBuild zips it on demand and streams the bytes without storing them, so
// there is exactly one copy on disk and the download can never be out of date
// against it. A zip beside the folder would pay disk for the deliverable twice and could go stale.

// The build passed its last check: its manifest is written, which marks it
// complete. A manifest that cannot be written leaves a build nothing would ever
// read as finished, so it ends like any other failure.
if (!qs_json_write($buildFullPath . '/build_manifest.json', $manifest, $manifestFlags)) {
    abort_build(
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the build manifest')
    );
}

// The build stays, and the shutdown hook stands down.
$GLOBALS['__qs_build_partial'] = null;

// Release lock before sending response
release_build_lock();
qs_invalidate_space_cache((string) PROJECT_NAME);

// Count page events compiled
$pageEventsCount = 0;
foreach ($allPageEvents as $routeKey => $routeEvents) {
    if (in_array($routeKey, $compiledPages, true) && !empty($routeEvents)) {
        $pageEventsCount++;
    }
}

// Step 8: Success response
ApiResponse::create(201, 'operation.success')
    ->withMessage('Production build completed successfully')
    ->withData([
        'build_name' => $buildFolderName,
        'build_path' => $buildFullPath,
        'build_size_mb' => $buildSizeMB,
        'compiled_pages' => $compiledPages,
        'total_pages' => count($compiledPages),
        'skipped_pages' => $skippedPages,
        'skipped_count' => count($skippedPages),
        ...($repeatWarnings === [] ? [] : ['warnings' => $repeatWarnings]),
        // Files present in the project's public/ but refused by the publish
        // allowlist, and drawings that could not be cleaned: none of them
        // reaches a web-served directory. Once as texts, once with the reason
        // as a word a page can say in its own language.
        'skipped_unpublishable' => array_map(qs_publish_skipped_text(...), $skippedUnpublishable),
        'skipped_unpublishable_count' => count($skippedUnpublishable),
        'skipped_files' => $skippedUnpublishable,
        // The drawings published without something their file holds.
        'cleaned_drawings' => $cleanedDrawings,
        // The page elements of a wrong shape, left out or drawn without a part.
        'wrong_elements' => $compiler->wrongElements(),
        'page_events_compiled' => $pageEventsCount,
        'public_folder_name' => $buildPublicName,
        'secure_folder_name' => $buildSecureName,
        'public_folder_space' => $buildPublicSpace,
        // No `config_sanitized` field: config.php is copied verbatim and no
        // sanitisation exists anywhere in this command, so the field could only
        // claim a property the command does not have. An allowlist of travelling
        // config keys was weighed and declined, because today's schema holds only
        // benign settings and a list that must be updated for every new key fails
        // closed in the silent direction.
        // The site's own front controller, its parameters and its request
        // funnel — all three verified present and consistent before this
        // response was allowed to be a success.
        'entry_point_written' => true,
        'entry_point_verified' => true,
        'project_name' => (string) PROJECT_NAME,
        // Named because it changes what the deliverable IS: a build that
        // carries real keys is a credential, not just a website.
        'secrets_included' => $secretsIncluded,
        'oauth' => $oauthReport,
        'api_keys' => $apiBuildKeys['report'],
        'menu_compiled' => file_exists($buildFullPath . '/' . $buildSecureName . '/templates/menu.php'),
        'footer_compiled' => file_exists($buildFullPath . '/' . $buildSecureName . '/templates/footer.php'),
        'scripts_copied' => file_exists($scriptsDir . '/qs.js'),
        'build_date' => date('Y-m-d H:i:s'),
        'readme_created' => true,
        // No download_url: the build is not reachable by URL at all. It lives
        // outside public/, and downloadBuild streams it on request.
        'download_with' => 'downloadBuild'
    ])
    ->send();