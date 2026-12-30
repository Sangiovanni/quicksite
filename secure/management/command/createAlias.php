<?php
/**
 * createAlias - Create a URL redirect alias
 * Method: POST
 * URL: /management/p/<projectId>/createAlias
 * 
 * Body (JSON): {
 *     "alias": "/old-url",        // The alias URL path (with leading /)
 *     "target": "/actual-route",  // The target route to redirect to; "/" is stored as "/home", the first page
 *     "type": "redirect"          // Optional: "redirect" (301) or "internal" (transparent). Default: "redirect"
 * }
 * 
 * Creates a URL alias that redirects to another route.
 * Validates that alias doesn't conflict with existing routes.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard
require_once SECURE_FOLDER_PATH . '/src/functions/requestBody.php'; // qs_request_body_fields
require_once SECURE_FOLDER_PATH . '/src/functions/aliasPolicy.php';

$body = qs_request_body_fields();

if (!$body) {
    ApiResponse::create(400, 'api.error.invalid_request')
        ->withMessage('Invalid JSON body')
        ->send();
}

// Validate required fields
$alias = $body['alias'] ?? null;
$target = $body['target'] ?? null;
$type = $body['type'] ?? 'redirect';

if (!$alias || !is_string($alias)) {
    ApiResponse::create(400, 'api.error.missing_parameter')
        ->withMessage('Missing or invalid "alias" parameter')
        ->send();
}

if (!$target || !is_string($target)) {
    ApiResponse::create(400, 'api.error.missing_parameter')
        ->withMessage('Missing or invalid "target" parameter')
        ->send();
}

// Validate type
if (!in_array($type, QS_ALIAS_TYPES, true)) {
    ApiResponse::create(400, 'api.error.invalid_parameter')
        ->withMessage('Invalid "type" parameter. Must be "redirect" or "internal"')
        ->send();
}

// Both as they are stored: a leading slash, no trailing one, and for the target "/" the first page's name
$alias = qs_alias_path($alias);
$target = qs_alias_target($target);

// Cannot alias to itself
if ($alias === $target) {
    ApiResponse::create(400, 'api.error.invalid_parameter')
        ->withMessage('Alias cannot point to itself')
        ->send();
}

// The name itself: its format, a page's address, a reserved one
$routesFile = PROJECT_PATH . '/routes.php';
$routes = file_exists($routesFile) ? require($routesFile) : [];

$problem = qs_alias_name_problem($alias, $routes);
if ($problem !== null) {
    $response = ApiResponse::create($problem['status'], $problem['code'])->withMessage($problem['message']);
    if (isset($problem['errors'])) {
        $response->withErrors($problem['errors']);
    }
    $response->send();
}

// Load existing aliases
$aliasesFile = PROJECT_PATH . '/data/aliases.json';
$configDir = dirname($aliasesFile);

// Ensure config directory exists
if (!is_dir($configDir)) {
    mkdir($configDir, 0755, true);
}

$aliases = [];
if (file_exists($aliasesFile)) {
    $content = file_get_contents($aliasesFile);
    $aliases = json_decode($content, true) ?: [];
}

// Check if alias already exists
if (isset($aliases[$alias])) {
    ApiResponse::create(409, 'api.error.conflict')
        ->withMessage("Alias '$alias' already exists. Use deleteAlias first to modify it.")
        ->send();
}

// Verify target route exists (either as a route or page)
$targetPath = trim($target, '/');

// Check if target exists in routes (supports nested routes)
$targetIsRoute = routeExists($targetPath, $routes);

// Check if page JSON exists (supports folder structure)
$targetIsPage = resolvePageJsonPath($targetPath) !== null;

$targetIsAlias = isset($aliases[$target]);

if ($type === 'internal' && $targetIsAlias && !$targetIsRoute && !$targetIsPage) {
    ApiResponse::create(400, 'api.error.invalid_parameter')
        ->withMessage("An internal alias leads straight to a page. Use a redirect to follow the alias '$target'.")
        ->send();
}
if (!$targetIsRoute && !$targetIsPage && !$targetIsAlias) {
    ApiResponse::create(400, 'api.error.invalid_parameter')
        ->withMessage("Target '$target' does not exist as a route or page")
        ->withData(['available_routes' => flattenRoutes($routes)])
        ->send();
}

// Add alias
$aliases[$alias] = [
    'target' => $target,
    'type' => $type,
    'created' => date('Y-m-d H:i:s')
];

// Save aliases, unless the file would pass the settings cap or grow while the
// owner is over quota (qs_small_write_refusal)
$refusal = qs_small_write_refusal([$aliasesFile => qs_json_size($aliases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]);
if ($refusal !== null) {
    $refusal->send();
}
if (!qs_json_write($aliasesFile, $aliases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) {
    ApiResponse::create(500, 'api.error.write_failed')
        ->withMessage('Failed to save aliases')
        ->send();
}

ApiResponse::create(200, 'operation.success')
    ->withMessage("Alias '$alias' created successfully")
    ->withData([
        'alias' => $alias,
        'target' => $target,
        'type' => $type,
        'redirect_code' => $type === 'redirect' ? 301 : null
    ])
    ->send();
