<?php
/**
 * listProjects Command
 *
 * Lists the CALLER's projects — the scan of secure/projects/ is filtered to
 * the projects the authenticated user is a member of (authoritative
 * members.json), each annotated with the caller's role (my_role) and whether
 * it is the owner's (is_owner). There is no all-projects API view (by design):
 * a project you are not a member of simply isn't listed.
 *
 * @method GET
 * @route /management/listProjects
 * @auth required (projects.list)
 *
 * @return ApiResponse List of the caller's projects with metadata
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_format_size
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // getDirectorySize
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Count routes recursively in a nested routes structure
 * 
 * Handles both new format: ['home' => [], 'about' => ['us' => []]]
 * And legacy format: [0 => 'home', 'about' => ['us' => []]]
 * 
 * @param array $routes Nested routes array
 * @return int Total count of routes
 */
function countRoutesRecursive(array $routes): int {
    $count = 0;
    
    foreach ($routes as $key => $value) {
        // Count this route
        $count++;
        
        // If it has children (value is array with contents), recurse
        if (is_array($value) && !empty($value)) {
            $count += countRoutesRecursive($value);
        }
    }
    
    return $count;
}

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters (unused)
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_listProjects(array $params = [], array $urlParams = []): ApiResponse {
    $projectsDir = SECURE_FOLDER_PATH . '/projects';
    
    // Check projects directory exists
    if (!is_dir($projectsDir)) {
        return ApiResponse::create(200, 'operation.success')
            ->withMessage('No projects directory found')
            ->withData([
                'projects' => [],
                'count' => 0
            ]);
    }
    
    // Scan projects directory — MEMBERSHIP-FILTERED: only projects
    // the caller is a member of are listed, role from the authoritative
    // members.json. No resolvable caller (e.g. an in-process run without a
    // request context) → empty list, fail-closed.
    $userId = qs_caller_id();
    $projects = [];
    $dirs = glob($projectsDir . '/*', GLOB_ONLYDIR);

    foreach ($dirs as $dir) {
        $projectName = basename($dir);
        $role = $userId !== null ? getUserRoleForProject($userId, $projectName) : null;
        if ($role === null) {
            continue; // not a member → not listed
        }
        $projectInfo = getProjectInfo($dir, $projectName);
        $projectInfo['my_role'] = $role;
        $projectInfo['is_owner'] = isOwnerRole($role);
        $projects[] = $projectInfo;
    }
    
    // No project is privileged, so there is no "active first" ordering
    // to apply: by name, then by id (two projects may share a name).
    usort($projects, function($a, $b) {
        return [mb_strtolower($a['name'], 'UTF-8'), $a['project']] <=> [mb_strtolower($b['name'], 'UTF-8'), $b['project']];
    });

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Projects listed successfully')
        ->withData([
            'projects' => $projects,
            'count' => count($projects),
            'projects_path' => QS_PATH_SECURE . '/projects/'
        ]);
}

/**
 * Get detailed info about a project
 * 
 * @param string $projectPath Full path to project folder
 * @param string $projectName The project's id (its folder's name)
 * @return array Project metadata: `project` is the id, `name` its name (the id when it has none)
 */
function getProjectInfo(string $projectPath, string $projectName): array {
    $info = [
        'project' => $projectName,
        'name' => qs_project_name_in($projectPath) ?? $projectName,
        'path' => QS_PATH_SECURE . '/projects/' . $projectName,
        'exists' => true,
        'has_config' => file_exists($projectPath . '/config.php'),
        'has_routes' => file_exists($projectPath . '/routes.php'),
        'has_templates' => is_dir($projectPath . '/templates'),
        'has_translations' => is_dir($projectPath . '/translate'),
        'has_public_backup' => is_dir($projectPath . '/public'),
    ];
    
    // Get config details if available
    if ($info['has_config']) {
        $config = @include($projectPath . '/config.php');
        if (is_array($config)) {
            $info['default_language'] = qs_project_default_language($config);
            $info['languages'] = qs_project_language_codes($config);
            $info['multilingual'] = qs_project_is_multilingual($config);
        }
    }
    
    // Get routes count (recursively flatten to count all routes including nested)
    if ($info['has_routes']) {
        $routes = @include($projectPath . '/routes.php');
        if (is_array($routes)) {
            // Use countRoutes helper to count recursively
            $info['routes_count'] = countRoutesRecursive($routes);
        } else {
            $info['routes_count'] = 0;
        }
    }
    
    // Get pages count: one JSON file per page, at any depth (a page lives in
    // its own folder, pages/<route>/<leaf>.json)
    $pagesDir = $projectPath . '/templates/model/json/pages';
    if (is_dir($pagesDir)) {
        $info['pages_count'] = 0;
        $pages = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pagesDir, FilesystemIterator::SKIP_DOTS));
        foreach ($pages as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'json') {
                $info['pages_count']++;
            }
        }
    }
    
    // Get translations count
    if ($info['has_translations']) {
        $langFiles = glob($projectPath . '/translate/*.json');
        $info['translation_files'] = array_map(function($f) {
            return basename($f, '.json');
        }, $langFiles);
    }
    
    // Get folder size (approximate)
    $info['size_bytes'] = getDirectorySize($projectPath, QS_PROJECT_WRITE_SIDECARS);
    $info['size_human'] = qs_format_size($info['size_bytes']);
    
    // Get modification time
    $info['modified'] = date('Y-m-d H:i:s', filemtime($projectPath));
    
    return $info;
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_listProjects()->send();
}