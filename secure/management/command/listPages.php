<?php
/**
 * listPages - List all JSON page structures
 * 
 * @method GET
 * @url /management/listPages
 * @auth required
 * @permission content.read
 * 
 * Returns all pages of the project (templates/model/json/pages/ in its folder)
 * with their metadata and component usage.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';

/**
 * Count nodes in page structure
 */
function countPageNodes($structure) {
    $count = 0;
    
    if (!is_array($structure)) {
        return 0;
    }
    
    // If it's an array of nodes
    if (isset($structure[0]) || empty($structure)) {
        foreach ($structure as $node) {
            $count += countPageNodes($node);
        }
        return $count;
    }
    
    // Single node
    $count = 1;
    
    if (isset($structure['children']) && is_array($structure['children'])) {
        foreach ($structure['children'] as $child) {
            $count += countPageNodes($child);
        }
    }
    
    return $count;
}

/**
 * Find component references in structure (simpler version without translation keys)
 */
function findComponentsInStructure($node, &$components) {
    if (!is_array($node)) {
        return;
    }
    
    // If it's an array of nodes
    if (isset($node[0]) || (is_array($node) && !isset($node['tag']) && !isset($node['textKey']) && !isset($node['component']))) {
        foreach ($node as $child) {
            findComponentsInStructure($child, $components);
        }
        return;
    }
    
    // Check for component reference
    if (isset($node['component'])) {
        $components[] = $node['component'];
    }
    
    // Recurse into children
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
            findComponentsInStructure($child, $components);
        }
    }
}

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body parameters (unused for this command)
 * @param array $urlParams URL segments (unused for this command)
 * @return ApiResponse
 */
function __command_listPages(array $params = [], array $urlParams = []): ApiResponse {
    $pagesDir = PROJECT_PATH . '/templates/model/json/pages';

    // Check directory exists
    if (!is_dir($pagesDir)) {
        return ApiResponse::create(200, 'operation.success')
            ->withMessage('Pages directory not found, no pages available')
            ->withData([
                'pages' => [],
                'count' => 0
            ]);
    }

    // Get all JSON files recursively (supports folder structure)
    $pageFiles = scanAllPageJsonFiles();
    $pages = [];

    // Also get routes for cross-reference (flatten nested routes)
    $routesFile = PROJECT_PATH . '/routes.php';
    $routes = file_exists($routesFile) ? require($routesFile) : [];
    $flatRoutes = flattenRoutes($routes);

    foreach ($pageFiles as $pageInfo) {
        $name = $pageInfo['route'];
        $file = $pageInfo['path'];
        
        // Read page structure
        $content = @file_get_contents($file);
        if ($content === false) {
            continue; // Skip unreadable files
        }
        
        $structure = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            // Include but mark as invalid
            $pages[] = [
                'name' => $name,
                'file' => $file,   // rendered project-relative by ApiResponse
                'valid' => false,
                'error' => 'Invalid JSON: ' . json_last_error_msg(),
                'has_route' => in_array($name, $flatRoutes),
                'components_used' => [],
                'node_count' => 0,
                'size' => filesize($file),
                'modified' => date('Y-m-d H:i:s', filemtime($file))
            ];
            continue;
        }
        
        // Count nodes
        $nodeCount = countPageNodes($structure);
        
        // Find components used (skip translation keys - too verbose)
        $componentsUsed = [];
        findComponentsInStructure($structure, $componentsUsed);
        
        $pages[] = [
            'name' => $name,
            'file' => $file,   // rendered project-relative by ApiResponse
            'valid' => true,
            'has_route' => in_array($name, $flatRoutes),
            'route_url' => in_array($name, $flatRoutes) ? '/' . $name : null,
            'components_used' => array_unique($componentsUsed),
            'node_count' => $nodeCount,
            'size' => filesize($file),
            'modified' => date('Y-m-d H:i:s', filemtime($file))
        ];
    }

    // Sort by name
    usort($pages, fn($a, $b) => strcasecmp($a['name'], $b['name']));

    // Summary
    $withRoutes = count(array_filter($pages, fn($p) => $p['has_route']));
    $orphaned = count(array_filter($pages, fn($p) => !$p['has_route']));

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Pages listed successfully')
        ->withData([
            'pages' => $pages,
            'count' => count($pages),
            'with_routes' => $withRoutes,
            'orphaned' => $orphaned,
            'directory' => QS_PATH_SECURE . '/projects/' . PROJECT_NAME . '/templates/model/json/pages/'
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_listPages()->send();
}
