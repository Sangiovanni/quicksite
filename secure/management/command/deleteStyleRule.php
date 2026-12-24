<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * deleteStyleRule - Remove a CSS style rule
 * Method: POST
 * URL: /management/deleteStyleRule
 * Body: {
 *   "selector": ".btn-custom",
 *   "mediaQuery": "(max-width: 768px)"  // optional
 * }
 */

require_once SECURE_FOLDER_PATH . '/src/classes/CssParser.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsStyleManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_removal_only

// This command only removes content: neither the size cap nor the over-quota rule refuses
// its writes, even when a re-save makes a file larger (qs_small_write_removal_only()).
qs_small_write_removal_only();

// Get parameters
$params = $trimParametersManagement->params();

// Validate required parameter. qs_param_string, not isset: `?selector[]=x` is
// SET but is an array, and would reach trim() as a TypeError.
// A non-string now reads as absent and takes this same 400.
$selectorParam = qs_param_string($params, 'selector');
if ($selectorParam === null) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Missing required parameter: selector')
        ->send();
}

// A mediaQuery that is there and is no text answers 400, as setStyleRule does: read as
// absent, it would delete the rule outside the media query, another than the one meant.
if (isset($params['mediaQuery']) && !is_string($params['mediaQuery'])) {
    qs_type_refusal('mediaQuery')->send();
}

$selector = trim($selectorParam);
$mediaQuery = isset($params['mediaQuery']) ? trim($params['mediaQuery']) : null;
if ($mediaQuery === '') {
    // Refused as setStyleRule refuses it: it names no media query, and no rule is guessed for it.
    ApiResponse::create(400, 'validation.invalid_media_query')
        ->withMessage('mediaQuery is empty. Leave it out to delete the rule outside any media query.')
        ->withErrors([['field' => 'mediaQuery', 'reason' => 'empty']])
        ->send();
}

// Validate selector
if (empty($selector)) {
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('Selector cannot be empty')
        ->send();
}

$styleFile = cssLivePath();

// Check file exists
if (!file_exists($styleFile)) {
    ApiResponse::create(404, 'file.not_found')
        ->withMessage('Style file not found')
        ->send();
}

// Use file locking
$lock = cssAcquireLock();
if ($lock === null) {
    ApiResponse::create(500, 'server.lock_failed')
        ->withMessage('Could not acquire file lock')
        ->send();
}

try {
    // Read current content
    $content = file_get_contents($styleFile);
    if ($content === false) {
        throw new Exception('Failed to read style file');
    }
    
    // Parse and delete
    $parser = new CssParser($content);
    $deleted = $parser->deleteStyleRule($selector, $mediaQuery);
    
    if (!$deleted) {
        cssReleaseLock($lock);
        $context = $mediaQuery ? " in @media $mediaQuery" : ' in global scope';
        ApiResponse::create(404, 'selector.not_found')
            ->withMessage("Selector '$selector' not found" . $context)
            ->send();
    }
    
    // Write updated content to live stylesheet and project backup copy, unless
    // the stylesheet would pass its size cap or grow while the owner is over quota
    $newContent = $parser->getContent();
    $refusal = cssWriteRefusal($newContent, $styleFile, cssProjectPath());
    if ($refusal !== null) {
        cssReleaseLock($lock);
        $refusal->send();
    }
    cssWriteAllTargets($newContent, $styleFile, cssProjectPath());

    cssReleaseLock($lock);

    ApiResponse::create(200, 'operation.success')
        ->withMessage('Style rule deleted successfully')
        ->withData([
            'selector' => $selector,
            'mediaQuery' => $mediaQuery
        ])
        ->send();

} catch (Exception $e) {
    cssReleaseLock($lock);
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage($e->getMessage())
        ->send();
}
