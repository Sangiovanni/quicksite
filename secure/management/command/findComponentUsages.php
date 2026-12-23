<?php
/**
 * findComponentUsages - Find all pages and components that use a specific component
 * 
 * @method GET
 * @url /management/findComponentUsages/{componentName}
 * @auth required
 * @permission content.read
 * 
 * Scans all pages, menu, footer, and other components to find where a specific
 * component is used. Essential for:
 * - Knowing impact before deleting a component
 * - Understanding component dependencies
 * - Safe rename operations
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';

// Where the component is placed: the one walk of a structure's placements (qs_component_usages(),
// componentPolicy.php), which deleteComponent's refusal reads too.

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body parameters (unused for this GET command)
 * @param array $urlParams URL segments - [0] = component name
 * @return ApiResponse
 */
function __command_findComponentUsages(array $params = [], array $urlParams = []): ApiResponse {
    // Get component name from URL
    $componentName = $urlParams[0] ?? $params['component'] ?? null;
    
    if (!$componentName) {
        return ApiResponse::create(400, 'validation.missing_parameter')
            ->withMessage('Component name is required')
            ->withData(['missing' => 'component']);
    }
    
    // A format check before the existence test below, which a traversal would
    // answer for any readable .json on the server: the shared rule decides what
    // a reference is.
    if (!qs_is_valid_component_reference($componentName)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid component name format')
            ->withData(['component' => is_string($componentName) ? $componentName : gettype($componentName)]);
    }

    // Validate component exists
    $componentsDir = PROJECT_PATH . '/templates/model/json/components';
    $componentFile = $componentsDir . '/' . $componentName . '.json';
    
    if (!file_exists($componentFile)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Component '{$componentName}' does not exist")
            ->withData(['component' => $componentName]);
    }
    
    $usages = qs_component_usages(PROJECT_PATH, $componentName);

    // Calculate totals
    $totalUsages = 0;
    $usedIn = [];
    
    if ($usages['menu']) {
        $totalUsages += $usages['menu']['count'];
        $usedIn[] = 'menu';
    }
    if ($usages['footer']) {
        $totalUsages += $usages['footer']['count'];
        $usedIn[] = 'footer';
    }
    foreach ($usages['pages'] as $page) {
        $totalUsages += $page['count'];
        $usedIn[] = 'page:' . $page['name'];
    }
    foreach ($usages['components'] as $comp) {
        $totalUsages += $comp['count'];
        $usedIn[] = 'component:' . $comp['name'];
    }
    
    $isUsed = $totalUsages > 0;
    $repeatPages = array_values(array_filter($usages['pages'], static fn(array $page): bool => isset($page['repeat_count'])));
    $canDelete = $usages['components'] === [] && $repeatPages === [];
    
    return ApiResponse::create(200, 'operation.success')
        ->withMessage($isUsed 
            ? "Component '{$componentName}' is used in {$totalUsages} location(s)"
            : "Component '{$componentName}' is not used anywhere"
        )
        ->withData([
            'component' => $componentName,
            'is_used' => $isUsed,
            'can_delete' => $canDelete,
            'delete_warning' => $repeatPages !== []
                ? 'Cannot delete: component is used in page repeats (' . implode(', ', array_column($repeatPages, 'name')) . ')'
                : (!$canDelete
                ? 'Cannot delete: component is used by other components'
                : ($isUsed ? 'Warning: component is used in pages/menu/footer' : null)),
            'total_usages' => $totalUsages,
            'used_in' => $usedIn,
            'usages' => $usages
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_findComponentUsages($trimParams->params(), $trimParams->additionalParams())->send();
}
