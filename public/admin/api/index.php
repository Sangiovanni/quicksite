<?php
/**
 * Admin Panel API Helper
 * 
 * The panel's own JSON endpoint: the forms' options, the caller's storage total,
 * the workflows' run. This is called via AJAX from the admin panel.
 */

// ============================================================================
// Per-request project scoping
// ============================================================================
// This helper executes management commands IN-PROCESS, so it scopes and authorizes
// each request exactly as the management dispatcher does (public/management/index.php):
// it peels the project from the URL marker '/admin/api/p/<projectId>/<action>', then
// authorizes the arm's underlying command(s) against THAT project before binding it
// via qs_load_project_context() — which binds PROJECT_PATH *and* PUBLIC_CONTENT_PATH
// together, so the assets / styles / builds arms self-scope. Same discipline, same
// no-oracle 403.
$__qsApiProject = null;
{
    $__segs = array_values(array_filter(
        explode('/', parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? ''),
        static fn($s) => $s !== ''
    ));
    for ($__i = 0, $__n = count($__segs); $__i < $__n - 2; $__i++) {
        if ($__segs[$__i] === 'admin' && $__segs[$__i + 1] === 'api' && $__segs[$__i + 2] === 'p'
            && isset($__segs[$__i + 3])) {
            // The segment as sent. Its shape is the one id rule's question
            // (is_valid_project_name()), asked below with the access check.
            $__qsApiProject = rawurldecode($__segs[$__i + 3]);
            break;
        }
    }
}

require_once __DIR__ . '/../../init.php';

// Fatal handling, the JSON headers, and the auth gate, in one place for any JSON
// endpoint the panel has, so that no two of them can drift apart. Without the
// fatal handling, a fatal anywhere below (a malformed project config.php is
// enough) would leave the status at 200 with PHP's own error, absolute
// filesystem path included, as the body.
// Authentication is the session cookie AND the per-session token, exactly as
// /management: this helper runs management commands in-process, so it must not
// be reachable on a weaker credential than the commands themselves. An agent that
// calls for a person is refused here, whatever it may run there.
require_once SECURE_FOLDER_PATH . '/admin/functions/adminJsonEndpoint.php';
$callerId = qs_admin_json_boot();

// is_valid_project_name — the project-name shape gate for the URL marker (the
// management dispatcher requires this the same way).
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
// qs_format_size — the shared byte formatter. Required explicitly rather
// than relied on arriving through a command file, because the asset-list
// endpoint formats sizes before any command is loaded.
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';

// Get the action from URL
$requestUri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$parts = explode('/', $requestUri);
// Remove admin/api prefix
// Remove PUBLIC_FOLDER_SPACE segments if present
$spaceSegments = array_filter(explode('/', PUBLIC_FOLDER_SPACE));
foreach ($spaceSegments as $_) {
    array_shift($parts);
}
array_shift($parts); // admin
array_shift($parts); // api
// Optional project marker 'p/<projectId>' (see the header note).
if (($parts[0] ?? null) === 'p' && isset($parts[1])) {
    array_shift($parts); // p
    array_shift($parts); // <projectId>
}
$action = array_shift($parts) ?? '';
// Each value as the panel named it: fetchHelper() (core/api.js) encodes every part it writes into the address.
$params = array_map('rawurldecode', $parts);

// ============================================================================
// Authorize the arm, then bind its project
// ============================================================================
// Every arm that reads the project of its address is authorized as the command(s) it runs —
// there is no parallel permission model here: exactly as the same commands would
// be, for the person signed in, through /management/p/<id>/<cmd>.
//
// QS_API_ARM_COMMANDS maps arm => the management command(s) it executes. The
// workflow arms also run their workflow's declared dataRequirements through
// CommandRunner, whose own list holds reads alone: WorkflowManager asks whether
// the caller may run each before it does.
const QS_API_ARM_COMMANDS = [
    'pages'                    => ['listPages'],
    'components'               => ['listComponents'],
    'component-variables'      => ['listComponents'],
    'routes'                   => ['getRoutes'],
    'languages'                => ['getLangList'],
    'assets'                   => ['listMedia'],
    'aliases'                  => ['listAliases'],
    'translation-keys'         => ['getTranslation'],
    'translation-full'         => ['getTranslation'],
    'page-title'               => ['getTranslation'],
    'translation-keys-grouped' => ['getTranslation', 'getUnusedTranslationKeys', 'validateTranslations'],
    'structure-nodes'          => ['getStructure'],
    'current-styles'           => ['getStyles'],
    'root-variables'           => ['getRootVariables'],
    'keyframes'                => ['getKeyframes'],
    'style-rules'              => ['listStyleRules'],
    // Workflow arms — shipped core specs only; they read the project, so they
    // are gated like any other project read.
    'ai-spec-raw'              => ['getStructure'],
    'workflow-generate-steps'  => ['getStructure'],
];

// Arms that expose NO project data: installation-wide schema/enum lookups
// (asset categories + extensions from config, alias types, edit actions,
// structure types). They leak nothing project-specific and need no project
// binding — authenticated access is the gate, matching the global/'any'
// categories. Listed explicitly: an arm in no list here is refused below.
// ('upload-limits' reports the SERVER's own ini ceilings plus QuickSite's
// per-category caps — installation-wide configuration, identical for every
// project and every caller, so it belongs here rather than with the
// project-bound arms.)
const QS_API_STATIC_ARMS = [
    'structure-types', 'asset-categories', 'asset-extensions', 'favicon-extensions',
    'alias-types', 'edit-actions', 'upload-limits',
];

// Arms about the CALLER alone, across their projects: recognizing them is the
// gate, as nothing but what is theirs is ever answered. No command is asked
// about, and no project is bound: a marker in the address changes nothing.
const QS_API_PERSON_ARMS = [
    'space-usage', 'agents-spent',
];

// Arms about ONE project of the caller's that run no command: what they ask is whether it is theirs
// (qs_caller_projects()), as the previews' gate does, since reading a project's preview is what everybody it
// belongs to may do, whatever their role, and no command stands for it. Each with the data folders it writes
// in (dataFolders.php).
const QS_API_MEMBER_ARMS = [
    'preview-ticket' => ['tmp'],
    'agents-working' => [],
];
// Of these, the ones that are there only where the installation declares its hosts (previewHosts.php): on one
// address the session opens the previews, and the name is one nobody wrote.
const QS_API_HOSTS_ARMS = ['preview-ticket'];
$__qsMemberArm = isset(QS_API_MEMBER_ARMS[$action]) && (!in_array($action, QS_API_HOSTS_ARMS, true) || qs_hosts() !== null);

// A projects/ the server closed to PHP is said before the rights are asked for, to an arm that
// looks for a project: it would read as "you may not", or as no project (dataFolders.php). So is
// another folder, to an arm that writes there.
if (isset(QS_API_ARM_COMMANDS[$action]) || in_array($action, QS_API_PERSON_ARMS, true) || $__qsMemberArm) {
    require_once SECURE_FOLDER_PATH . '/src/functions/dataFolders.php';
    qs_data_folders_stop_panel(QS_FATAL_SHAPE_ERROR, ...(QS_API_MEMBER_ARMS[$action] ?? []));
}

if (isset(QS_API_ARM_COMMANDS[$action])) {
    // A project-scoped arm MUST target a project.
    if ($__qsApiProject === null) {
        http_response_code(400);
        echo json_encode(['error' => __admin('answers.api.projectScoped', ['action' => $action])]);
        exit;
    }
    if (!is_valid_project_name($__qsApiProject)) {
        http_response_code(400);
        echo json_encode(['error' => __admin('answers.common.invalidProject')]);
        exit;
    }
    // The user interface's answer about all the arm's commands, in one question. A
    // non-member, a stranger's projectId, a non-existent project and a member who
    // may not run one of them all yield the SAME 403 — no oracle for existence,
    // membership or what a member holds (the dispatcher's rule).
    if (array_diff(QS_API_ARM_COMMANDS[$action], qs_caller_allowed(QS_API_ARM_COMMANDS[$action], $__qsApiProject)) !== []) {
        http_response_code(403);
        echo json_encode(['error' => __admin('answers.api.forbidden')]);
        exit;
    }
    qs_load_project_context($__qsApiProject, true);
} elseif ($__qsMemberArm) {
    if ($__qsApiProject === null) {
        http_response_code(400);
        echo json_encode(['error' => __admin('answers.api.projectScoped', ['action' => $action])]);
        exit;
    }
    // The one 403 again: a misshapen id, an id no project has and somebody else's project are not among theirs.
    if (!in_array($__qsApiProject, qs_caller_projects()['projects'], true)) {
        http_response_code(403);
        echo json_encode(['error' => __admin('answers.api.forbidden')]);
        exit;
    }
    // No such arm reads the project itself, so none is given it.
    qs_load_project_context('', false);
} elseif (in_array($action, QS_API_STATIC_ARMS, true) || in_array($action, QS_API_PERSON_ARMS, true)) {
    // It concerns no project of the address, and is given none. Its context is the
    // empty one, defined so that nothing it loads meets a missing constant.
    qs_load_project_context('', false);
} else {
    // In no list: an arm nobody wrote, or one whose commands nobody declared.
    http_response_code(404);
    echo json_encode(['error' => __admin('answers.api.unknownAction', ['action' => $action])]);
    exit;
}

// Handle different actions
switch ($action) {
    case 'preview-ticket':
        // What the editor takes to the project's own host, itself and before it sends its frame there: the host
        // gives a pass for it (surfaceB.php, qs_surface_b_host_gate()), which the browser then sends with
        // everything the frame asks. It serves once, within a minute, and is never in an address.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => __admin('answers.api.methodNotAllowed')]);
            break;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/previewPass.php';
        $ticket = qs_ticket_make(\QuickSite\Caller::current(), $__qsApiProject, 'editor');
        if ($ticket === null) {
            http_response_code(500);
            echo json_encode(['error' => __admin('answers.api.previewTicketFailed')]);
            break;
        }
        echo json_encode(['success' => true, 'data' => ['ticket' => $ticket]]);
        break;

    case 'agents-working':
        // Which agents are changing the project, and how long ago one last did: what the editor says above the page,
        // to everybody the project belongs to, whether or not they may read its history. Nobody is at work where the
        // user interface knows no agents. A reading: GET alone.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['error' => __admin('answers.api.methodNotAllowed')]);
            break;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/agentsAtWork.php';
        echo json_encode(['success' => true, 'data' => \QuickSite\Caller::current()->people->keepsAgentAccess()
            ? qs_agents_at_work($__qsApiProject, time())
            : ['working' => [], 'changed' => null]]);
        break;

    case 'structure-types':
        // Return available structure types for editStructure
        echo json_encode([
            'success' => true,
            'data' => [
                ['value' => 'page', 'label' => __admin('commandForm.apiOptions.structureTypes.page')],
                ['value' => 'menu', 'label' => __admin('commandForm.apiOptions.structureTypes.menu')],
                ['value' => 'footer', 'label' => __admin('commandForm.apiOptions.structureTypes.footer')],
                ['value' => 'component', 'label' => __admin('commandForm.apiOptions.structureTypes.component')]
            ]
        ]);
        break;
        
    case 'pages':
        // Return list of pages
        $result = makeInternalApiCall('listPages');
        if ($result['success']) {
            $pages = array_map(function($page) {
                // Pages come as objects with 'name' property
                $name = is_array($page) ? ($page['name'] ?? $page) : $page;
                return ['value' => $name, 'label' => $name];
            }, $result['data']['pages'] ?? []);
            
            // Check if 404 page exists and add it (it's not a route but has a structure file)
            $page404Folder = PROJECT_PATH . '/templates/model/json/pages/404/404.json';
            $page404Flat = PROJECT_PATH . '/templates/model/json/pages/404.json';
            if (file_exists($page404Folder) || file_exists($page404Flat)) {
                // Only add if not already in the list
                $has404 = false;
                foreach ($pages as $p) {
                    if ($p['value'] === '404') {
                        $has404 = true;
                        break;
                    }
                }
                if (!$has404) {
                    $pages[] = ['value' => '404', 'label' => __admin('commandForm.apiOptions.errorPage')];
                }
            }
            
            echo json_encode(['success' => true, 'data' => $pages]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'components':
        // Return list of components
        $result = makeInternalApiCall('listComponents');
        if ($result['success']) {
            $components = array_map(function($comp) {
                return ['value' => $comp['name'], 'label' => $comp['name']];
            }, $result['data']['components'] ?? []);
            echo json_encode(['success' => true, 'data' => $components]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'component-variables':
        // Return variables for a specific component
        $componentName = $params[0] ?? '';
        if (!$componentName) {
            echo json_encode(['success' => false, 'error' => __admin('answers.api.componentNameRequired')]);
            break;
        }
        
        $result = makeInternalApiCall('listComponents');
        if ($result['success']) {
            $component = null;
            foreach ($result['data']['components'] ?? [] as $comp) {
                if ($comp['name'] === $componentName) {
                    $component = $comp;
                    break;
                }
            }
            
            if ($component) {
                // Return variables with their types
                echo json_encode([
                    'success' => true, 
                    'data' => [
                        'name' => $component['name'],
                        'variables' => $component['variables'] ?? [],
                        'slots' => $component['slots'] ?? []
                    ]
                ]);
            } else {
                echo json_encode(['success' => false, 'error' => __admin('answers.api.componentNotFound')]);
            }
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'routes':
        // Return list of routes
        $result = makeInternalApiCall('getRoutes');
        if ($result['success']) {
            // Use flat_routes which is a simple array of route names
            $routes = array_map(function($route) {
                return ['value' => $route, 'label' => $route];
            }, $result['data']['flat_routes'] ?? []);
            echo json_encode(['success' => true, 'data' => $routes]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'languages':
        // The project's languages, each labelled "Name (code)" with the name the
        // installation's list gives it (getLangList's language_names), as the console's
        // other language pickers label it; a code the list lacks is shown as the code.
        $result = makeInternalApiCall('getLangList');
        if ($result['success']) {
            $names = $result['data']['language_names'] ?? [];
            $langs = array_map(function($lang) use ($names) {
                $name = $names[$lang] ?? null;
                $label = (is_string($name) && $name !== '' && $name !== $lang) ? $name . ' (' . $lang . ')' : $lang;
                return ['value' => $lang, 'label' => $label];
            }, $result['data']['languages'] ?? []);
            echo json_encode(['success' => true, 'data' => $langs]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'assets':
        // Return list of assets, optionally filtered by category
        $category = $params[0] ?? '';
        
        $url = 'listMedia';
        if ($category) {
            $url .= '/' . $category;
        }
        
        $result = makeInternalApiCall($url);
        if ($result['success']) {
            $files = [];
            // listMedia returns data in ['media'][$category] format
            $fileData = [];
            if ($category && isset($result['data']['media'][$category])) {
                $fileData = $result['data']['media'][$category];
            } elseif (isset($result['data']['media'])) {
                // If no category specified, flatten all categories
                foreach ($result['data']['media'] as $catFiles) {
                    $fileData = array_merge($fileData, $catFiles);
                }
            }
            foreach ($fileData as $file) {
                // Use filename for value (what deleteMedia expects), full path for label
                $files[] = [
                    'value' => $file['filename'], 
                    'label' => __admin('commandForm.apiOptions.assetFile', ['name' => $file['filename'], 'size' => __adminSize((int)($file['size'] ?? 0))])
                ];
            }
            echo json_encode(['success' => true, 'data' => $files]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'asset-categories':
        // Return asset categories from config (single source of truth), the shipped ones in
        // the panel's words. A category an operator adds to the config (its header says how)
        // has no word here and shows as its id, which is data.
        $categories = require SECURE_FOLDER_PATH . '/management/config/assetCategories.php';
        $categoryWords = [
            'images' => 'commandForm.apiOptions.assetCategories.images',
            'font'   => 'commandForm.apiOptions.assetCategories.font',
            'audio'  => 'commandForm.apiOptions.assetCategories.audio',
            'videos' => 'commandForm.apiOptions.assetCategories.videos',
        ];
        $data = array_map(fn($cat) => ['value' => $cat, 'label' => isset($categoryWords[$cat]) ? __admin($categoryWords[$cat]) : $cat], $categories);
        echo json_encode(['success' => true, 'data' => $data]);
        break;

    case 'asset-extensions':
        // Allowed extensions per category, read from the ONE asset taxonomy in
        // filePolicy.php — the same array uploadMedia gates on and the same one
        // the import/publish allowlists are derived from. The media page states
        // it to the user, so a UI hint cannot promise a type the gate refuses.
        require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php';
        echo json_encode(['success' => true, 'data' => qs_asset_extensions()]);
        break;

    case 'favicon-extensions':
        // The favicon-capable SUBSET of the images category. A separate arm
        // rather than another key on 'asset-extensions', because both callers
        // of that arm do Object.values(data).flat() to build one flat list —
        // an extra key there would quietly land in it.
        require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php';
        echo json_encode(['success' => true, 'data' => qs_favicon_extensions()]);
        break;

    case 'upload-limits':
        // The size ceilings, so the upload zone can state them BEFORE a
        // user discovers one by hitting it. Read live from PHP on every call
        // rather than cached: post_max_size and upload_max_filesize are both
        // PHP_INI_PERDIR, so a .htaccess or pool change takes effect without a
        // QuickSite restart and a cached copy would go quietly stale.
        require_once SECURE_FOLDER_PATH . '/src/functions/uploadLimits.php';
        $__qsLimits = qs_upload_limits();
        $__qsHuman  = [];
        foreach ($__qsLimits['effective'] as $__cat => $__bytes) {
            $__qsHuman[$__cat] = qs_format_size($__bytes);
        }
        echo json_encode(['success' => true, 'data' => [
            'effective'           => $__qsLimits['effective'],
            'effective_human'     => $__qsHuman,
            'transport_max'       => $__qsLimits['transport_max'],
            'transport_max_human' => qs_format_size($__qsLimits['transport_max']),
            'post_max_size'       => $__qsLimits['post_max_size'],
            'upload_max_filesize' => $__qsLimits['upload_max_filesize'],
        ]]);
        break;

    case 'space-usage':
        // What the projects charged to the caller take on the disk, and what is left of
        // their total; null while the user interface keeps no storage. ?refresh=1
        // measures them again. A reading: GET alone.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['error' => __admin('answers.api.methodNotAllowed')]);
            break;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
        echo json_encode(['success' => true, 'data' => qs_person_space_report(
            $callerId,
            filter_var($_GET['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN)
        )]);
        break;

    case 'agents-spent':
        // What each agent of the caller's has spent of its number of changes, by its id: the
        // engine's count, which the account door's list doesn't hold; null while the user
        // interface offers no such list, or where it can't be read. A reading: GET alone.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['error' => __admin('answers.api.methodNotAllowed')]);
            break;
        }
        require_once SECURE_FOLDER_PATH . '/admin/functions/agentAccess.php';
        $agents = qs_admin_agents();
        echo json_encode(['success' => true, 'data' => ['spent' => $agents === null ? null : (object) qs_admin_agents_spent($agents)]]);
        break;

    case 'aliases':
        // Return list of aliases for deleteAlias
        $result = makeInternalApiCall('listAliases');
        if ($result['success']) {
            $aliases = [];
            // listAliases returns array of objects with 'alias' and 'target' properties
            foreach ($result['data']['aliases'] ?? [] as $aliasInfo) {
                $aliasPath = is_array($aliasInfo) ? $aliasInfo['alias'] : $aliasInfo;
                $targetPath = is_array($aliasInfo) ? $aliasInfo['target'] : '';
                $aliases[] = [
                    'value' => $aliasPath,
                    'label' => $aliasPath . ' → ' . $targetPath
                ];
            }
            echo json_encode(['success' => true, 'data' => $aliases]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
        
    case 'alias-types':
        // Return available alias types for createAlias
        echo json_encode([
            'success' => true,
            'data' => [
                ['value' => 'redirect', 'label' => __admin('commandForm.apiOptions.aliasTypes.redirect')],
                ['value' => 'internal', 'label' => __admin('commandForm.apiOptions.aliasTypes.internal')]
            ]
        ]);
        break;
        
    case 'translation-keys':
        // Return list of translation keys from a specific language
        $lang = $params[0] ?? 'en';
        
        $result = makeInternalApiCall('getTranslation/' . $lang);
        if ($result['success']) {
            $keys = flattenTranslationKeysForSelect($result['data']['translations'] ?? []);
            echo json_encode(['success' => true, 'data' => $keys]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'translation-full':
        // Return full translation data for a language (for showing current values)
        $lang = $params[0] ?? 'en';
        
        $result = makeInternalApiCall('getTranslation/' . $lang);
        if ($result['success']) {
            echo json_encode(['success' => true, 'data' => $result['data']['translations'] ?? []]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'page-title':
        // Get current title for a specific route and language: the language is the address's last segment, the
        // route every segment before it, so a nested route (blog/post) arrives whole.
        $lang = count($params) >= 2 ? array_pop($params) : null;
        $route = $params !== [] ? implode('/', $params) : null;
        
        if (!$route || !$lang) {
            echo json_encode(['success' => false, 'error' => __admin('answers.api.routeAndLanguageRequired')]);
            break;
        }
        
        // Get translation for the language
        $result = makeInternalApiCall('getTranslation/' . $lang);
        if ($result['success']) {
            $translations = $result['data']['translations'] ?? [];
            // Look for page.titles.{route}
            $title = $translations['page']['titles'][$route] ?? '';
            echo json_encode(['success' => true, 'data' => ['title' => $title]]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'translation-keys-grouped':
        // Return translation keys grouped by used/unused/unset status
        $lang = $params[0] ?? 'en';
        
        // Get all translation keys
        $translationResult = makeInternalApiCall('getTranslation/' . $lang);
        if (!$translationResult['success']) {
            echo json_encode(['success' => false, 'error' => $translationResult['error']]);
            break;
        }
        
        // Get unused keys (keys in translation but not used in structure)
        $unusedResult = makeInternalApiCall('getUnusedTranslationKeys/' . $lang);
        $unusedKeys = [];
        if ($unusedResult['success'] && isset($unusedResult['data']['results'][$lang]['unused_keys'])) {
            $unusedKeys = $unusedResult['data']['results'][$lang]['unused_keys'];
        }
        
        // Get missing/unset keys (keys in structure but not in translation)
        $validateResult = makeInternalApiCall('validateTranslations/' . $lang);
        $missingKeys = [];
        if ($validateResult['success'] && isset($validateResult['data']['validation_results'][$lang]['missing_keys'])) {
            $missingKeys = $validateResult['data']['validation_results'][$lang]['missing_keys'];
        }
        
        // Flatten all existing keys
        $allKeys = flattenTranslationKeysForSelect($translationResult['data']['translations'] ?? []);

        // $missingKeys (from validateTranslations) treats
        // empty-string leaves as "missing" (per qs_translation_tree_has_word()).
        // But the same key still appears in $allKeys (flattenTranslationKeysForSelect
        // returns ALL leaves, empty or not). Without this lookup, a key like
        // 'page.titles.test' = "" lands in BOTH $used (because it's not in
        // $unusedKeys) AND $unset (because validate flagged it missing).
        // Saving a key to "" (the inline editor does) would then produce a
        // duplicate 🟢+🔴 pair for the same key.
        // The fix: skip keys that are in $missingKeys when partitioning, so
        // empty-value referenced keys live only in $unset.
        $missingLookup = array_flip($missingKeys);

        // Group existing keys into used/unused
        $usedKeys = [];
        $unused = [];

        foreach ($allKeys as $keyData) {
            if (isset($missingLookup[$keyData['value']])) {
                // Already represented in $unset below — don't double-count.
                continue;
            }
            if (in_array($keyData['value'], $unusedKeys)) {
                $unused[] = $keyData;
            } else {
                $usedKeys[] = $keyData;
            }
        }

        // Format missing keys for select (these don't exist in translation
        // yet OR exist with empty value — see comment above).
        $unset = array_map(function($key) {
            return ['value' => $key, 'label' => $key];
        }, $missingKeys);
        
        echo json_encode([
            'success' => true,
            'data' => [
                'used' => $usedKeys,
                'unused' => $unused,
                'unset' => $unset
            ]
        ]);
        break;
    
    case 'edit-actions':
        // Return available actions for editStructure
        echo json_encode([
            'success' => true,
            'data' => [
                ['value' => 'update', 'label' => __admin('commandForm.apiOptions.editActions.update')],
                ['value' => 'delete', 'label' => __admin('commandForm.apiOptions.editActions.delete')],
                ['value' => 'insertBefore', 'label' => __admin('commandForm.apiOptions.editActions.insertBefore')],
                ['value' => 'insertAfter', 'label' => __admin('commandForm.apiOptions.editActions.insertAfter')]
            ]
        ]);
        break;
    
    case 'structure-nodes':
        // Return hierarchical node structure for a given type/name
        // A page's name is every part after its type: a nested one (guides/first) arrives as several.
        $type = $params[0] ?? null;
        $name = implode('/', array_slice($params, 1));
        
        if (!$type) {
            echo json_encode(['success' => false, 'error' => __admin('answers.api.typeRequired')]);
            break;
        }
        
        // Build endpoint based on type
        if ($type === 'page' || $type === 'component') {
            if (!$name) {
                echo json_encode(['success' => false, 'error' => __admin('answers.api.nameRequiredFor', ['type' => $type])]);
                break;
            }
            $endpoint = "getStructure/{$type}/{$name}/showIds";
        } else {
            $endpoint = "getStructure/{$type}/showIds";
        }
        
        $result = makeInternalApiCall($endpoint);
        if ($result['success']) {
            $structure = $result['data']['structure'] ?? null;
            // One node and not a list: a component's root. No id reaches it, so its children are
            // offered, under the ids showIds gives them.
            if (is_array($structure) && !array_is_list($structure)) {
                $structure = $structure['children'] ?? null;
            }
            $nodes = is_array($structure) ? buildHierarchicalNodeOptions($structure) : [];
            echo json_encode(['success' => true, 'data' => $nodes]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'current-styles':
        // Return current CSS content for editStyles
        $result = makeInternalApiCall('getStyles');
        if ($result['success']) {
            echo json_encode([
                'success' => true, 
                'data' => [
                    'content' => $result['data']['content'] ?? '',
                    'size' => $result['data']['size'] ?? 0,
                    'modified' => $result['data']['modified'] ?? null
                ]
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'root-variables':
        // Return CSS :root variables for setRootVariables selector
        $result = makeInternalApiCall('getRootVariables');
        if ($result['success']) {
            $variables = $result['data']['variables'] ?? [];
            // Return as array with name and value for selector
            $varList = [];
            foreach ($variables as $name => $value) {
                $varList[] = [
                    'value' => $name,
                    'label' => $name . ': ' . (strlen($value) > 30 ? substr($value, 0, 30) . '...' : $value),
                    'currentValue' => $value
                ];
            }
            echo json_encode(['success' => true, 'data' => $varList]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'keyframes':
        // Return list of keyframe animation names
        $result = makeInternalApiCall('getKeyframes');
        if ($result['success']) {
            $keyframes = $result['data']['keyframes'] ?? [];
            $list = [];
            foreach ($keyframes as $name => $frames) {
                // Show frame count in label
                $frameCount = count($frames);
                $list[] = [
                    'value' => $name,
                    'label' => __adminCount('commandForm.apiOptions.keyframe', $frameCount, ['name' => $name]),
                    'frames' => $frames
                ];
            }
            echo json_encode(['success' => true, 'data' => $list]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    case 'style-rules':
        // Return CSS selectors grouped by global/media for getStyleRule/setStyleRule/deleteStyleRule
        $result = makeInternalApiCall('listStyleRules');
        if ($result['success']) {
            $grouped = $result['data']['grouped'] ?? [];
            $selectors = $result['data']['selectors'] ?? [];
            
            // Build options with optgroups
            $options = [];
            
            // Global selectors
            if (!empty($grouped['global'])) {
                $globalOptions = [];
                foreach ($grouped['global'] as $selector) {
                    $globalOptions[] = [
                        'value' => $selector,
                        'label' => $selector,
                        'mediaQuery' => null
                    ];
                }
                $options[] = [
                    'type' => 'optgroup',
                    'label' => __admin('commandForm.apiOptions.globalSelectors', ['count' => count($grouped['global'])]),
                    'options' => $globalOptions
                ];
            }
            
            // Media query selectors
            if (!empty($grouped['media'])) {
                foreach ($grouped['media'] as $mediaQuery => $mediaSelectors) {
                    $mediaOptions = [];
                    foreach ($mediaSelectors as $selector) {
                        $mediaOptions[] = [
                            'value' => $selector,
                            'label' => $selector,
                            'mediaQuery' => $mediaQuery
                        ];
                    }
                    $options[] = [
                        'type' => 'optgroup',
                        'label' => '@media ' . $mediaQuery . ' (' . count($mediaSelectors) . ')',
                        'options' => $mediaOptions,
                        'mediaQuery' => $mediaQuery
                    ];
                }
            }
            
            echo json_encode(['success' => true, 'data' => $options]);
        } else {
            echo json_encode(['success' => false, 'error' => $result['error']]);
        }
        break;
    
    // ========================================================================
    // Workflow Endpoints
    // ========================================================================

    case 'ai-spec-raw':
        // Get raw spec JSON (for debugging/editing)
        if (empty($params[0])) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.specIdMissing')]);
            break;
        }
        
        require_once SECURE_FOLDER_PATH . '/src/classes/WorkflowManager.php';
        $manager = new WorkflowManager();
        $spec = $manager->loadWorkflow($params[0]);
        
        if (!$spec) {
            http_response_code(404);
            echo json_encode(['error' => __admin('answers.api.specNotFound', ['id' => $params[0]])]);
            break;
        }
        
        // Include template content for debugging
        $templateFile = $spec['promptTemplate'] ?? $spec['id'] . '.md';
        $templatePath = SECURE_FOLDER_PATH . '/admin/workflows/core/' . $templateFile;
        $templateContent = file_exists($templatePath) ? file_get_contents($templatePath) : null;

        // Resolve *Key fields into their non-Key siblings so JS consumers
        // don't have to round-trip i18n lookups. Additive; existing keys
        // stay in place.
        WorkflowManager::resolveLabelsInPlace($spec);

        $response = [
            'spec' => $spec,
            'template' => $templateContent,
            'validation' => $manager->validateWorkflow($spec)
        ];

        // ?withData=1 — also fetch unconditional dataRequirements so JS
        // can populate optionsFrom selects without an extra round-trip.
        // Conditional dataRequirements (those with a `condition` referencing
        // user params) are still evaluated against empty params here; a run's
        // phases read them with the user's (workflow-generate-steps).
        if (!empty($_GET['withData'])) {
            $response['fetchedData'] = $manager->fetchDataRequirements($spec, []);
            // Resolve any `default: "{{data.X}}"` template references so the
            // frontend receives concrete initial values (e.g. setup-languages
            // pre-fills the languages picker from the project's current
            // language list). Mutates $spec in place; re-serialize the
            // updated spec into the response.
            $manager->resolveParameterDefaults($spec, $response['fetchedData']);
            $response['spec'] = $spec;
        }

        echo json_encode(['success' => true, 'data' => $response]);
        break;
    
    // NOTE: there is deliberately no 'ai-spec-preview' arm. Such an arm would accept a
    // CALLER-AUTHORED spec in the request body and run its dataRequirements;
    // validateWorkflow() only checks shape, so a spec could name any
    // CommandRunner-allowlisted command and run it unauthorized. A custom-workflow
    // feature is absent for the same reason.

    case 'workflow-generate-steps':
        // A workflow's run, phase by phase: its pre-workflows, itself, its post-workflows
        // (WorkflowManager::getWorkflowPhases()). {workflowId, params} answers the plan, every phase
        // resolved against the project as it is now. {workflowId, params, phase} answers that one phase
        // resolved now: the runner asks when it reaches it, so the phase reads what the earlier ones
        // changed. A parameter the workflow's form would refuse is refused, 400, whichever is asked
        // (workflowParameters.php); "resumed": true says the run was stopped and is taken up again, so a choice is no
        // longer held to a list the run has changed since. For an AI phase, "prompt": true adds its prompt and "answer": [...] gives the
        // commands its AI answered back as its steps. Every step comes with what it deletes or changes.
        // A run's "key" is the phase's key as its plan has it: when the walk now puts another phase at
        // that place (a condition or a forEach that reads the project's data, flipped by an earlier
        // phase), or none, the answer is 409 with "planChanged" and nothing is resolved. The plan itself
        // is never taken from the request: every phase is resolved here.
        // The plan's "leftOut" names each sub-workflow the run does not follow, and why: "missing", "cycle" or "tooDeep".
        // When a reading the run needs is refused, the answer is 409 with "refusedReadings", each with its command and what
        // that command says to this person, and there is no plan and no phase.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => __admin('answers.api.methodNotAllowed')]);
            break;
        }

        require_once SECURE_FOLDER_PATH . '/src/functions/requestBody.php';
        ['fields' => $input, 'refusal' => $bodyRefusal] = qs_request_body();
        if ($bodyRefusal !== null) {
            http_response_code($bodyRefusal === 'too_large' ? 413 : 400);
            echo json_encode(['error' => __admin('answers.api.bodyUnread')]);
            break;
        }
        if (!is_string($input['workflowId'] ?? null)) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.workflowIdMissing')]);
            break;
        }
        // Parameters of another kind are refused: read as none, they would plan the run on its defaults.
        $userParams = $input['params'] ?? [];
        if (!is_array($userParams) || ($userParams !== [] && array_is_list($userParams))) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.paramsNotObject')]);
            break;
        }
        if (array_key_exists('phase', $input) && !is_int($input['phase'])) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.phaseNotNumber')]);
            break;
        }
        if (array_key_exists('answer', $input) && !is_array($input['answer'])) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.answerNotList')]);
            break;
        }
        if (array_key_exists('key', $input) && !is_string($input['key'])) {
            http_response_code(400);
            echo json_encode(['error' => __admin('answers.api.keyNotString')]);
            break;
        }

        require_once SECURE_FOLDER_PATH . '/src/classes/WorkflowManager.php';
        $manager = new WorkflowManager();

        $workflow = $manager->loadWorkflow($input['workflowId']);
        if (!$workflow) {
            http_response_code(404);
            echo json_encode(['error' => __admin('answers.api.workflowNotFound')]);
            break;
        }

        try {
            if (!array_key_exists('phase', $input)) {
                $data = ['phases' => $manager->planPhases($workflow, $userParams, !empty($input['resumed']), $leftOut), 'leftOut' => $leftOut];
                // A resumed run keeps its parameters and takes its request shape from the live catalogue.
                if (is_array($input['keptCommands'] ?? null)) {
                    $data['keptMethods'] = array_map(
                        fn($command) => is_string($command) ? $manager->stepMethod($command) : null,
                        array_values($input['keptCommands'])
                    );
                    $data['keptPathParams'] = array_map(
                        fn($command) => is_string($command) ? $manager->stepPathParams($command) : [],
                        array_values($input['keptCommands'])
                    );
                }
                echo json_encode(['success' => true, 'data' => $data]);
                break;
            }
            $options = ['prompt' => !empty($input['prompt'])];
            if (array_key_exists('answer', $input)) {
                $options['answer'] = $input['answer'];
            }
            if (array_key_exists('key', $input)) {
                $options['key'] = $input['key'];
            }
            $phase = $manager->resolvePhase($workflow, $userParams, $input['phase'], $options);
            if (isset($phase['planChanged'])) {
                http_response_code(409);
                echo json_encode(['error' => __admin('answers.api.planChanged'), 'planChanged' => true]);
                break;
            }
            if ($phase === null) {
                http_response_code(404);
                echo json_encode(['error' => __admin('answers.api.noSuchPhase')]);
                break;
            }
            // An AI phase's spec is checked when its prompt is asked for: an invalid one is refused
            // whole rather than rendered half.
            if (isset($phase['validationErrors'])) {
                http_response_code(500);
                echo json_encode(['error' => __admin('answers.api.invalidSpec'), 'validationErrors' => $phase['validationErrors']]);
                break;
            }
            echo json_encode(['success' => true, 'data' => ['phase' => $phase]]);
        } catch (WorkflowParameterException $e) {
            // The form's own rules and sentences: `error` says them all, `errors` names each field by its id.
            http_response_code($e->getCode());
            echo json_encode(['error' => $e->getMessage(), 'errors' => $e->errors]);
        } catch (WorkflowReadingRefusedException $e) {
            // `error` says each refusal, as its command words it; `refusedReadings` lists them.
            http_response_code($e->getCode());
            echo json_encode(['error' => $e->getMessage(), 'refusedReadings' => $e->readings]);
        } catch (TemplateHelpBindingException $e) {
            http_response_code($e->getCode());
            echo json_encode(['error' => __admin('workflows.specs.startFromTemplate.' . $e->getMessage())]);
        } catch (\Throwable $e) {
            error_log('[workflow-generate-steps] ' . $input['workflowId'] . ': ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => __admin('answers.api.workflowUnresolved')]);
        }
        break;

default:
        http_response_code(404);
        echo json_encode(['error' => __admin('answers.api.unknownAction', ['action' => $action])]);
}

// No local byte formatter: qs_format_size() in utilsManagement.php is the
// shared one. It matters more here than a duplicate usually does:
// makeInternalApiCall() below `require_once`s a command file into THIS
// process, so a global helper declared here and one declared by a command file
// would be one endpoint away from a fatal redeclare.

/**
 * Execute a management command directly in-process (no HTTP call).
 * 
 * Parses endpoint like "getBuild" or "getTranslation/en" or "getStructure/page/home/showIds"
 * into command name + URL params, then calls the __command_* function directly.
 */
function makeInternalApiCall(string $endpoint): array {
    // Parse endpoint: first segment is the command, rest are URL params
    $segments = explode('/', trim($endpoint, '/'));
    $command = array_shift($segments);
    $urlParams = $segments;
    
    // Validate command exists in routes
    if (!defined('ROUTES_MANAGEMENT_PATH')) {
        define('ROUTES_MANAGEMENT_PATH', SERVER_ROOT . '/' . SECURE_FOLDER_NAME . '/management/routes.php');
    }
    if (!defined('ROUTES_MANAGEMENT')) {
        define('ROUTES_MANAGEMENT', require ROUTES_MANAGEMENT_PATH);
    }
    
    if (!isset(ROUTES_MANAGEMENT[$command])) {
        return ['success' => false, 'error' => __admin('answers.api.commandNotFound', ['command' => $command])];
    }
    
    // Load command file with COMMAND_INTERNAL_CALL to prevent auto-execution
    if (!defined('COMMAND_INTERNAL_CALL')) {
        define('COMMAND_INTERNAL_CALL', true);
    }
    
    $commandFile = SECURE_FOLDER_PATH . '/management/command/' . $command . '.php';
    if (!file_exists($commandFile)) {
        return ['success' => false, 'error' => __admin('answers.api.commandFileNotFound', ['command' => $command])];
    }
    
    require_once $commandFile;
    
    $functionName = '__command_' . $command;
    if (!function_exists($functionName)) {
        return ['success' => false, 'error' => __admin('answers.api.commandFunctionNotFound', ['function' => $functionName])];
    }
    
    try {
        /** @var ApiResponse $response */
        $response = $functionName([], $urlParams);
        $status = $response->getStatus();
        $data = $response->getData();
        
        if ($status >= 200 && $status < 300) {
            return ['success' => true, 'data' => $data ?? []];
        }
        
        // 'status' is carried so a caller can tell a MEANINGFUL non-2xx from a
        // broken one — the builds arm needs "404, there is no build yet" (an empty
        // picker) to be distinguishable from a genuine failure (an error).
        return [
            'success' => false,
            'status'  => $status,
            'error'   => $response->toArray()['message']
        ];
    } catch (\Throwable $e) {
        // This relay is the one path-leak site that does NOT
        // go through ApiResponse, so the central scrub cannot see it — and PHP's
        // own messages routinely embed absolute paths
        // ("file_get_contents(C:\...\x.json): Failed to open stream"). Route it
        // through the gate every other exception body goes through: full
        // message in development, generic in production, real detail to the log.
        return ['success' => false, 'error' => qs_safe_error_message($e, 'admin-api:' . $command)];
    }
}

/**
 * Flatten nested translation array to dot notation keys for select options
 */
function flattenTranslationKeysForSelect(array $translations, string $prefix = ''): array {
    $keys = [];
    
    foreach ($translations as $key => $value) {
        $fullKey = $prefix === '' ? $key : $prefix . '.' . $key;
        
        if (is_array($value)) {
            // Recurse into nested structure
            $childKeys = flattenTranslationKeysForSelect($value, $fullKey);
            $keys = array_merge($keys, $childKeys);
        } else {
            // Leaf node - add truncated preview.
            // Must be mb_substr / mb_strlen, NOT substr / strlen.
            // Byte-aware substr() on UTF-8 with multi-byte chars (e.g. French
            // é è à) can land mid-character at the 40-byte cut, producing
            // broken UTF-8. json_encode silently returns false on invalid
            // UTF-8 → the calling helper echoes nothing → the admin panel
            // (and command-form.js's translation-key callsites) get an
            // empty 200 body, and French translations silently break.
            $strValue = is_string($value) ? $value : '';
            $preview = mb_substr($strValue, 0, 40, 'UTF-8');
            if (mb_strlen($strValue, 'UTF-8') > 40) $preview .= '...';

            $keys[] = [
                'value' => $fullKey,
                'label' => $fullKey . ($preview !== '' ? ' = "' . $preview . '"' : '')
            ];
        }
    }
    
    return $keys;
}

/**
 * Build hierarchical node options for structure editing
 * 
 * Since HTML doesn't support nested optgroups, we use:
 * - Visual indentation with dashes to show hierarchy
 * - Flat list of options with correct full nodeId paths
 * - Tag/class info for identification
 */
function buildHierarchicalNodeOptions(array $structure, string $prefix = '', int $depth = 0): array {
    require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php'; // qs_node_shape_error()
    $options = [];
    $indent = str_repeat('─', $depth); // Use box-drawing character for cleaner look
    $spacer = $depth > 0 ? ' ' : '';
    
    foreach ($structure as $index => $node) {
        // Build the full nodeId path
        $nodeId = $prefix === '' ? (string)$index : $prefix . $index;
        
        // If structure has _nodeId from showIds, prefer that
        if (isset($node['_nodeId'])) {
            $nodeId = $node['_nodeId'];
        }
        
        // Build descriptive info
        $fault = qs_node_shape_error($node);
        if ($fault !== null) {
            // Listed all the same: this list is where a node the pages cannot draw is found, and deleted by its number.
            $options[] = [
                'type' => 'option',
                'value' => $nodeId,
                'label' => $indent . $spacer . $nodeId . ' (' . __admin('commandForm.apiOptions.unreadableNode',
                    ['part' => $fault[0] === '' ? __admin('commandForm.apiOptions.node') : $fault[0]]) . ')'
            ];
            if (is_array($node) && is_array($node['children'] ?? null)) {
                $options = array_merge($options, buildHierarchicalNodeOptions($node['children'], $nodeId . '.', $depth + 1));
            }
            continue;
        }
        $tag = $node['tag'] ?? __admin('commandForm.apiOptions.node');
        $info = $tag;

        if (isset($node['params']['class'])) {
            // Show first class only to keep it short
            $firstClass = explode(' ', (string) $node['params']['class'])[0];
            $info .= '.' . $firstClass;
        }
        if (isset($node['params']['id'])) {
            $info .= '#' . $node['params']['id'];
        }
        if (isset($node['textKey']) && strpos((string) $node['textKey'], '__RAW__') !== 0) {
            $info = '[' . $node['textKey'] . ']';
        }
        // A component node names its component, `[component:<name>]`: the console's editComponentToNode
        // lists the nodes so labelled and reads the component's name back from the label (command-form.js).
        if (isset($node['component']) && is_string($node['component'])) {
            $info .= ' [component:' . $node['component'] . ']';
        }
        
        // Create the option
        $label = $indent . $spacer . $nodeId . ' (' . $info . ')';
        
        $options[] = [
            'type' => 'option',
            'value' => $nodeId,
            'label' => $label
        ];
        
        // Recurse into children
        if (!empty($node['children']) && is_array($node['children'])) {
            $childOptions = buildHierarchicalNodeOptions($node['children'], $nodeId . '.', $depth + 1);
            $options = array_merge($options, $childOptions);
        }
    }
    
    return $options;
}
