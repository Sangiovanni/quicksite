<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_json_write
/**
 * renameComponent - Rename a component and update all references
 * 
 * @method POST
 * @url /management/renameComponent
 * @auth required
 * @permission content.write
 * 
 * Renames a component file and updates all references in:
 * - Pages (all JSON files in pages/)
 * - Menu (menu.json)
 * - Footer (footer.json)
 * - Other components (other files in components/)
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Update component references in a JSON file
 * 
 * @param string $filePath Path to JSON file
 * @param string $oldName Old component name
 * @param string $newName New component name
 * @return array ['updated' => bool, 'count' => int, 'error' => string|null]
 */
function updateFileReferences(string $filePath, string $oldName, string $newName): array {
    if (!file_exists($filePath)) {
        return ['updated' => false, 'count' => 0, 'error' => null];
    }
    
    $content = @file_get_contents($filePath);
    if ($content === false) {
        return ['updated' => false, 'count' => 0, 'error' => 'Could not read file'];
    }
    
    $structure = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ['updated' => false, 'count' => 0, 'error' => 'Invalid JSON'];
    }
    
    $count = 0;
    $listRoot = is_array($structure) && array_is_list($structure);
    foreach (qs_component_placements($structure) as $placement) {
        if ($placement['component'] !== $oldName) {
            continue;
        }
        $indices = explode('.', $placement['id']);
        $node = &$structure;
        $first = array_shift($indices);
        if ($listRoot) {
            $node = &$node[$first];
        }
        foreach ($indices as $index) {
            $node = &$node['children'][$index];
        }
        $node['component'] = $newName;
        unset($node);
        $count++;
    }

    if ($count > 0) {
        // The size check, file by file (qs_small_write_guard): a refusal takes
        // back every reference updated before it, and the rename itself.
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (!qs_small_write_guard($filePath, qs_json_size($structure, $flags))) {
            return ['updated' => false, 'count' => 0, 'error' => null];
        }
        if (!qs_json_write($filePath, $structure, $flags)) {
            return ['updated' => false, 'count' => $count, 'error' => 'Could not write file'];
        }
    }
    
    return ['updated' => $count > 0, 'count' => $count, 'error' => null];
}

/** Page files by their project-model-relative names, in directory entry order. */
function renameComponentPageFiles(string $jsonDir): array {
    $files = [];
    foreach (scanAllPageJsonFiles() as $page) {
        $path = str_replace('\\', '/', $page['path']);
        $files[substr($path, strlen($jsonDir) + 1)] = $page['path'];
    }
    uksort($files, static fn(string $a, string $b): int => strcmp(strtr($a, '/', "\0"), strtr($b, '/', "\0")));
    return $files;
}

/**
 * Check, before anything is renamed, every structure file the rename will
 * write: the component file itself, which moves, and each file whose
 * references it rewrites — the same menu, footer, pages and components the
 * command visits below. All or nothing: a rename refused half-way would leave
 * pages naming a component that no longer exists under that name.
 *
 * A file is checked as it stands. Renaming a reference touches no attribute,
 * so the tree that would be written passes exactly when this one does.
 *
 * @return array|null the first failure, with `file` relative to the model directory
 */
function renameComponentFirstUnsafeParam(string $jsonDir, string $oldName, string $newName, array $pageFiles): ?array {
    $componentsDir = $jsonDir . '/components';

    $moved = json_decode((string) @file_get_contents($componentsDir . '/' . $oldName . '.json'), true);
    $failure = qs_first_unsafe_structure_param($moved);
    if ($failure !== null) {
        $failure['file'] = 'components/' . $oldName . '.json';
        return $failure;
    }

    $failure = qs_repeat_component_change_error(PROJECT_PATH, [$oldName => $moved, $newName => $moved]);
    if ($failure !== null) {
        return $failure;
    }

    $targets = ['menu.json' => $jsonDir . '/menu.json', 'footer.json' => $jsonDir . '/footer.json'] + $pageFiles;
    foreach (glob($componentsDir . '/*.json') ?: [] as $file) {
        if (basename($file, '.json') !== $oldName) {
            $targets['components/' . basename($file)] = $file;
        }
    }

    foreach ($targets as $label => $file) {
        if (!file_exists($file)) {
            continue;
        }
        $structure = json_decode((string) @file_get_contents($file), true);
        if (!is_array($structure)) {
            continue;
        }
        if (!in_array($oldName, qs_components_called($structure), true)) {
            continue;
        }
        $failure = qs_first_unsafe_structure_param($structure, isset($pageFiles[$label]));
        if ($failure !== null) {
            $failure['file'] = $label;
            return $failure;
        }
    }
    return null;
}

/**
 * Command function for renameComponent
 * 
 * @param array $params Body parameters: oldName, newName
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_renameComponent(array $params = [], array $urlParams = []): ApiResponse {
    $oldName = $params['oldName'] ?? $params['from'] ?? null;
    $newName = $params['newName'] ?? $params['to'] ?? null;
    
    // Validate required parameters
    if (!$oldName) {
        return ApiResponse::create(400, 'validation.missing_parameter')
            ->withMessage('Old component name is required')
            ->withData(['missing' => 'oldName']);
    }
    
    if (!$newName) {
        return ApiResponse::create(400, 'validation.missing_parameter')
            ->withMessage('New component name is required')
            ->withData(['missing' => 'newName']);
    }
    
    // The one component-name rule every command shares (qs_component_name_refusal()):
    // each name is one name, never a path, and the new one is a name a page can place.
    $refusal = qs_component_name_refusal($oldName, 'oldName') ?? qs_component_name_refusal($newName, 'newName');
    if ($refusal !== null) {
        return $refusal;
    }
    
    $componentsDir = PROJECT_PATH . '/templates/model/json/components';
    $oldFile = $componentsDir . '/' . $oldName . '.json';
    $newFile = $componentsDir . '/' . $newName . '.json';
    
    // Check old component exists
    if (!file_exists($oldFile)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Component '{$oldName}' does not exist")
            ->withData(['component' => $oldName]);
    }
    
    // Check new name doesn't already exist
    if (file_exists($newFile)) {
        return ApiResponse::create(409, 'file.already_exists')
            ->withMessage("Component '{$newName}' already exists")
            ->withData(['component' => $newName]);
    }
    
    $jsonDir = PROJECT_PATH . '/templates/model/json';
    $pageFiles = renameComponentPageFiles($jsonDir);
    $unsafeStructureParam = renameComponentFirstUnsafeParam($jsonDir, $oldName, $newName, $pageFiles);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // Rename the file first, said before it moves: a measure taken meanwhile may see it under neither name
    qs_space_writes((string) PROJECT_NAME);
    if (!rename($oldFile, $newFile)) {
        return ApiResponse::create(500, 'server.file_rename_failed')
            ->withMessage("Failed to rename component file")
            ->withData(['from' => $oldFile, 'to' => $newFile]);
    }
    // A reference update refused below takes the rename back too.
    qs_small_write_on_rollback(static function () use ($oldFile, $newFile) { @rename($newFile, $oldFile); });
    
    $updatedFiles = [];
    $errors = [];
    $totalReferences = 0;
    
    // Update menu.json
    $result = updateFileReferences($jsonDir . '/menu.json', $oldName, $newName);
    if ($result['count'] > 0) {
        $updatedFiles[] = ['file' => 'menu.json', 'references' => $result['count']];
        $totalReferences += $result['count'];
    }
    if ($result['error']) {
        $errors[] = ['file' => 'menu.json', 'error' => $result['error']];
    }
    
    // Update footer.json
    $result = updateFileReferences($jsonDir . '/footer.json', $oldName, $newName);
    if ($result['count'] > 0) {
        $updatedFiles[] = ['file' => 'footer.json', 'references' => $result['count']];
        $totalReferences += $result['count'];
    }
    if ($result['error']) {
        $errors[] = ['file' => 'footer.json', 'error' => $result['error']];
    }
    
    foreach ($pageFiles as $name => $file) {
        $result = updateFileReferences($file, $oldName, $newName);
        if ($result['count'] > 0) {
            $updatedFiles[] = ['file' => $name, 'references' => $result['count']];
            $totalReferences += $result['count'];
        }
        if ($result['error']) {
            $errors[] = ['file' => $name, 'error' => $result['error']];
        }
    }

    // Update other components
    if (is_dir($componentsDir)) {
        $componentFiles = glob($componentsDir . '/*.json');
        foreach ($componentFiles as $file) {
            $compName = basename($file, '.json');
            // Skip the renamed component itself
            if ($compName === $newName) {
                continue;
            }
            
            $result = updateFileReferences($file, $oldName, $newName);
            if ($result['count'] > 0) {
                $updatedFiles[] = ['file' => 'components/' . $compName . '.json', 'references' => $result['count']];
                $totalReferences += $result['count'];
            }
            if ($result['error']) {
                $errors[] = ['file' => 'components/' . $compName . '.json', 'error' => $result['error']];
            }
        }
    }

    // A reference update the size check refused: everything above was taken back.
    if (qs_small_write_refused() !== null) {
        return qs_small_write_refused();
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage("Component renamed from '{$oldName}' to '{$newName}'" . 
            ($totalReferences > 0 ? " ({$totalReferences} references updated)" : ''))
        ->withData([
            'oldName' => $oldName,
            'newName' => $newName,
            'references_updated' => $totalReferences,
            'files_updated' => $updatedFiles,
            'errors' => empty($errors) ? null : $errors
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_renameComponent($trimParams->params(), $trimParams->additionalParams())->send();
}
