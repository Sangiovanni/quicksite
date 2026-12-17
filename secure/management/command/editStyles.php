<?php
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/CssParser.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsStyleManagement.php';

$params = $trimParametersManagement->params();

// Support both 'content' (full form) and 'css' (shorthand alias)
$newContent = $params['content'] ?? $params['css'] ?? null;

// Validate required parameter
if ($newContent === null) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('CSS content is required')
        ->withErrors([['field' => 'content', 'reason' => 'missing', 'hint' => 'Use "content" or "css" parameter']])
        ->send();
}

// Type validation - content must be string
if (!is_string($newContent)) {
    ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage('The content parameter must be a string.')
        ->withErrors([
            ['field' => 'content', 'reason' => 'invalid_type', 'expected' => 'string']
        ])
        ->send();
}

// An empty content empties the stylesheet, as one space does: the panel's CSS Source asks
// before it saves one.

$styleFile = PUBLIC_CONTENT_PATH . '/style/style.css';
$projectStyleFile = PROJECT_PATH . '/public/style/style.css';

// Check if live file exists
if (!file_exists($styleFile)) {
    ApiResponse::create(404, 'file.not_found')
        ->withMessage("Style file not found")
        ->withData(['file' => $styleFile])
        ->send();
}

$lock = cssAcquireLock($styleFile);
if ($lock === null) {
    ApiResponse::create(500, 'server.lock_failed')
        ->withMessage('Could not acquire file lock')
        ->send();
}

// Read current content (for backup in response)
$oldContent = @file_get_contents($styleFile);
if ($oldContent === false) {
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage("Failed to read current style file")
        ->send();
}

$palettePreserved = false;
$preservePalette = filter_var($params['preservePalette'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
if ($preservePalette !== false && trim($newContent) !== '' && strlen($newContent) <= CSS_MAX_BYTES) {
    $incoming = new CssParser($newContent);
    $palettePreserved = $incoming->preservePaletteFrom(new CssParser($oldContent));
    $newContent = $incoming->getContent();
}

// SECURITY: the scan every stylesheet writer runs (qs_css_first_danger) — one
// denylist on the normalised text, and a PHP opening tag on the raw bytes.
$danger = qs_css_first_danger($newContent);
if ($danger !== null) {
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('Content contains potentially dangerous CSS pattern')
        ->withErrors([
            ['field' => 'content', 'reason' => 'dangerous_pattern', 'pattern' => $danger]
        ])
        ->send();
}

// The size check every stylesheet writer runs: the cap (never above CSS_MAX_BYTES,
// what the CssParser can read back) and growth while the owner is over quota.
$refusal = cssWriteRefusal($newContent, $styleFile, $projectStyleFile);
if ($refusal !== null) {
    $refusal->send();
}

// Ensure project style directory exists (kept in sync with live stylesheet)
$projectStyleDir = dirname($projectStyleFile);
if (!is_dir($projectStyleDir) && !mkdir($projectStyleDir, 0755, true)) {
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage("Failed to create project style directory")
        ->send();
}

// Write new content to live stylesheet and project stylesheet copy
if (file_put_contents($styleFile, $newContent, LOCK_EX) === false) {
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage("Failed to write live style file")
        ->send();
}

if ($projectStyleFile !== $styleFile && file_put_contents($projectStyleFile, $newContent, LOCK_EX) === false) {
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage("Failed to write project style file")
        ->send();
}

cssReleaseLock($lock);

// Success - include old content for manual rollback if needed
ApiResponse::create(200, 'operation.success')
    ->withMessage('Style file updated successfully')
    ->withData([
        'file' => $styleFile,
        'project_file' => $projectStyleFile,
        'new_size' => strlen($newContent),
        'old_size' => strlen($oldContent),
        'palette_preserved' => $palettePreserved,
        'backup_content' => $oldContent, // For rollback
        'modified' => date('Y-m-d H:i:s')
    ])
    ->send();