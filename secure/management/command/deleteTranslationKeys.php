<?php
/**
 * deleteTranslationKeys - Remove specific translation keys
 * 
 * Deletes specified keys from a language file while preserving others, and from
 * default.json where the shared writer copies a write of that language
 * (qs_translation_copies_to_default()), so the two files never part.
 * Supports dot notation for nested keys (e.g., "home.hero.title")
 * 
 * @param string language - Language code (e.g., 'en', 'fr')
 * @param array keys - Array of keys to delete (supports dot notation)
 */
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

// This command only removes content: neither the size cap nor the over-quota rule refuses
// its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
qs_small_write_removal_only();

$params = $trimParametersManagement->params();

if (!isset($params['language']) || !isset($params['keys'])) {
    $missing = [];
    if (!isset($params['language'])) $missing[] = 'language';
    if (!isset($params['keys'])) $missing[] = 'keys';
    
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Missing required parameter' . (count($missing) > 1 ? 's' : '') . ': ' . implode(', ', $missing))
        ->withErrors(array_map(fn($f) => ['field' => $f, 'reason' => 'missing'], $missing))
        ->send();
}

$language = $params['language'];
$keysToDelete = $params['keys'];

// Type validation - language must be string
if (!is_string($language)) {
    ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage('The language parameter must be a string.')
        ->withErrors([
            ['field' => 'language', 'reason' => 'invalid_type', 'expected' => 'string']
        ])
        ->send();
}

// SECURITY: Check for path traversal attempts
if (strpos($language, '..') !== false || 
    strpos($language, '/') !== false || 
    strpos($language, '\\') !== false ||
    strpos($language, "\0") !== false) {
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('Language code contains invalid characters')
        ->withErrors([
            ['field' => 'language', 'reason' => 'path_traversal_attempt']
        ])
        ->send();
}

// Length validation (no language code, and not "default", is longer)
if (strlen($language) > 10) {
    ApiResponse::create(400, 'validation.invalid_length')
        ->withMessage('Language code must not exceed 10 characters')
        ->withErrors([
            ['field' => 'language', 'value' => $language, 'max_length' => 10]
        ])
        ->send();
}

// An EXISTING language: one of the project's, or "default" (the mono-language
// translation file).
if (!qs_project_has_language($language, true)) {
    qs_language_not_in_project_response($language, 'language', true)->send();
}

// Type validation - keys must be array
if (!is_array($keysToDelete)) {
    ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage('The keys parameter must be an array of strings.')
        ->withErrors([
            ['field' => 'keys', 'reason' => 'invalid_type', 'expected' => 'array']
        ])
        ->send();
}

// Validate each key via the shared helper. Permissive on purpose — matches
// what the runtime + setTranslationKeys + JSON storage already accept.
// See translationHelpers.php → isValidTranslationKey() for the rationale
// (component {{$var}} placeholders, nested-route slashes, etc.).
foreach ($keysToDelete as $index => $key) {
    if (!isValidTranslationKey($key)) {
        ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage("Invalid key at index {$index}")
            ->withErrors([
                ['field' => "keys[{$index}]", 'reason' => 'must be a non-empty string with no null bytes']
            ])
            ->send();
    }
}

// The files the delete writes: the language's own, and default.json where the shared writer copies a write of this
// language (qs_translation_copies_to_default(): every write on a one-language project, the default language's on a
// multilingual one), so a word deleted leaves the words the pages show as a word set reaches them. Each file that
// exists is written; a project whose language has no file of its own still has default.json cleared.
$files = [$language => PROJECT_PATH . '/translate/' . $language . '.json'];
if (qs_translation_copies_to_default($language)) {
    $files['default'] = PROJECT_PATH . '/translate/default.json';
}
$files = array_filter($files, 'file_exists');
if ($files === []) {
    ApiResponse::create(404, 'resource.not_found')
        ->withMessage("Translation file for language '{$language}' not found")
        ->send();
}

/**
 * Delete a key - handles both flat keys and dot notation for nested
 * First checks if the exact key exists at root level (flat key like "menu.home")
 * Then tries to delete via nested path (menu -> home)
 * Returns true if key was found and deleted, false otherwise
 */
function deleteNestedKey(array &$array, string $dotKey): bool {
    // First, check if this exact key exists at root level (flat key)
    if (isset($array[$dotKey])) {
        unset($array[$dotKey]);
        return true;
    }
    
    // Then try nested deletion using dot notation
    $keys = explode('.', $dotKey);
    $lastKey = array_pop($keys);
    
    $current = &$array;
    foreach ($keys as $key) {
        if (!is_array($current) || !isset($current[$key])) {
            return false; // Path doesn't exist
        }
        $current = &$current[$key];
    }
    
    if (isset($current[$lastKey])) {
        unset($current[$lastKey]);
        return true;
    }
    
    return false;
}

// Clean up empty parent objects after deletion
function cleanEmptyParents(array &$array): void {
    foreach ($array as $key => &$value) {
        if (is_array($value)) {
            cleanEmptyParents($value);
            if (empty($value)) {
                unset($array[$key]);
            }
        }
    }
}

// Each file read, its keys deleted and encoded before anything is written: a file that cannot be read stops the
// command with nothing changed.
$left = [];       // key => true: the keys that left at least one file
$contents = [];   // which => the JSON to write
foreach ($files as $which => $file) {
    $existingJson = @file_get_contents($file);
    if ($existingJson === false) {
        ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage("Failed to read translation file")
            ->send();
    }
    $translations = json_decode($existingJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($translations)) {
        ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Failed to parse translation file: " . json_last_error_msg())
            ->send();
    }
    $removedHere = false;
    foreach ($keysToDelete as $key) {
        if (deleteNestedKey($translations, $key)) {
            $left[$key] = true;
            $removedHere = true;
        }
    }
    // The language's own file is written as it always was; default.json only when a key left it.
    if ($which !== $language && !$removedHere) {
        continue;
    }
    cleanEmptyParents($translations);
    $json_content = json_encode($translations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json_content === false) {
        ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Failed to encode translations to JSON")
            ->send();
    }
    $contents[$which] = $json_content;
}

// The size check (qs_small_write_refusal): a removal, so it never refuses (marked above).
$sizes = [];
foreach ($contents as $which => $json_content) {
    $sizes[$files[$which]] = strlen($json_content);
}
$refusal = qs_small_write_refusal($sizes);
if ($refusal !== null) {
    $refusal->send();
}

foreach ($contents as $which => $json_content) {
    if (file_put_contents($files[$which], $json_content, LOCK_EX) === false) {
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage("Failed to write translation file")
            ->send();
    }
}

// A key is deleted when it left either file, not found when neither held it.
$deleted = [];
$notFound = [];
foreach ($keysToDelete as $key) {
    if (isset($left[$key])) {
        $deleted[] = $key;
    } else {
        $notFound[] = $key;
    }
}

$status = count($deleted) > 0 ? 200 : 404;
$code = count($deleted) > 0 ? 'operation.success' : 'resource.not_found';
$message = count($deleted) > 0
    ? 'Translation keys deleted successfully'
    : 'No keys were found to delete';

ApiResponse::create($status, $code)
    ->withMessage($message)
    ->withData([
        'language' => $language,
        'file' => $files[$language] ?? $files['default'],
        'deleted' => $deleted,
        'deleted_count' => count($deleted),
        'not_found' => $notFound,
        'not_found_count' => count($notFound),
        'default_synced' => isset($contents['default']) && $language !== 'default'
    ])
    ->send();
