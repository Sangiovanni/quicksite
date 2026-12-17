<?php
/**
 * setRootVariables - Set/update CSS custom properties in :root (light) or [data-theme="dark"]
 * Method: POST
 * URL: /management/setRootVariables
 * Body: {
 *   "variables": {"--color-primary": "#007bff", "--spacing-md": "1rem"},
 *   "themeTarget": "light"   // optional — "light" (default) or "dark"
 * }
 */

require_once SECURE_FOLDER_PATH . '/src/classes/CssParser.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsStyleManagement.php';

$params = $trimParametersManagement->params();

// Validate required parameter
if (!isset($params['variables'])) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Missing required parameter: variables')
        ->send();
}

$variables = $params['variables'];

// Validate variables is an object/array
if (!is_array($variables) || empty($variables)) {
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('Variables must be a non-empty object')
        ->send();
}

// Validate each variable
$declarations = '';
foreach ($variables as $name => $value) {
    if (!is_string($name) || !is_string($value)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Variable names and values must be strings')
            ->send();
    }

    // A value holds no angle bracket, brace, `javascript:` or `expression(`
    if (RegexPatterns::match('css_injection', $value)) {
        ApiResponse::create(400, 'validation.invalid_css')
            ->withMessage('Invalid CSS value detected')
            ->send();
    }

    // Brace confinement — the css_injection check above covers the VALUE; a braced
    // NAME could escape the :root block. Confine both for uniformity.
    if (!qs_css_confine($name) || !qs_css_confine($value)) {
        ApiResponse::create(400, 'validation.invalid_css')
            ->withMessage('Variable names and values may not contain "{" or "}"')
            ->send();
    }

    // SECURITY: the scan every stylesheet writer runs (qs_css_first_danger), on the
    // declaration as it will be written — the name with the `--` the parser adds when
    // it is missing: the name is CSS text too, and a denylisted sequence can span the
    // name and the value the writer joins with ': '.
    $declaration = (str_starts_with($name, '--') ? $name : '--' . $name) . ': ' . $value . ';';

    // ...and it must be a declaration a stylesheet can hold (CssParser::DECLARATION_RULE):
    // the name a custom property's, every quote, comment and bracket closed.
    $problem = CssParser::declarationProblem($declaration);
    if ($problem !== null) {
        ApiResponse::create(400, 'validation.invalid_css')
            ->withMessage('A variable is not a CSS declaration as written (--name: value): ' . CssParser::DECLARATION_RULE)
            ->withErrors([
                ['field' => 'variables', 'variable' => $name, 'reason' => $problem]
            ])
            ->send();
    }

    $danger = qs_css_first_danger($declaration);
    if ($danger !== null) {
        ApiResponse::create(400, 'validation.invalid_css')
            ->withMessage('Potentially dangerous CSS pattern detected')
            ->withErrors([
                ['field' => 'variables', 'variable' => $name, 'reason' => 'dangerous_pattern', 'pattern' => $danger]
            ])
            ->send();
    }
    $declarations .= $declaration . "\n";
}

// ...and on every declaration together, as one block, because a denylisted
// sequence can span two of them.
$danger = qs_css_first_danger($declarations);
if ($danger !== null) {
    ApiResponse::create(400, 'validation.invalid_css')
        ->withMessage('Potentially dangerous CSS pattern detected')
        ->withErrors([
            ['field' => 'variables', 'reason' => 'dangerous_pattern', 'pattern' => $danger]
        ])
        ->send();
}

// Resolve themeTarget → CSS scope selector
// "light" (default) → :root   |   "dark" → [data-theme="dark"]
// A non-string answers 400: falling back to "light" would hide the mistake and write
// the variables into the wrong scope.
if (isset($params['themeTarget']) && !is_string($params['themeTarget'])) {
    ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage('The themeTarget parameter must be a string.')
        ->withErrors([['field' => 'themeTarget', 'reason' => 'invalid_type']])
        ->send();
}
$themeTarget = isset($params['themeTarget']) ? trim($params['themeTarget']) : 'light';
if (!in_array($themeTarget, ['light', 'dark'], true)) {
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('themeTarget must be "light" or "dark"')
        ->send();
}
$cssScope = ($themeTarget === 'dark') ? CssParser::DARK_SCOPE : CssParser::ROOT_SCOPE;

$styleFile    = cssLivePath();
$projectStyleFile = cssProjectPath();

// Check live stylesheet exists
if (!file_exists($styleFile)) {
    ApiResponse::create(404, 'file.not_found')
        ->withMessage('Style file not found')
        ->send();
}

$lock = cssAcquireLock($styleFile);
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
    
    // Parse and update
    $parser = new CssParser($content);
    $result = $parser->setVariablesInScope($variables, $cssScope);
    
    $updatedContent = $parser->getContent();

    $refusal = cssWriteRefusal($updatedContent, $styleFile, $projectStyleFile);
    if ($refusal !== null) {
        cssReleaseLock($lock);
        $refusal->send();
    }
    cssWriteAllTargets($updatedContent, $styleFile, $projectStyleFile);
    cssReleaseLock($lock);
    
    ApiResponse::create(200, 'operation.success')
        ->withMessage('Root variables updated successfully')
        ->withData([
            'added' => $result['added'],
            'updated' => $result['updated'],
            'total_changes' => $result['total_changes'],
            'theme_target' => $themeTarget,
            'current_variables' => $parser->getVariablesInScope($cssScope)
        ])
        ->send();
    
} catch (Exception $e) {
    cssReleaseLock($lock);
    ApiResponse::create(500, 'server.operation_failed')
        ->withMessage($e->getMessage())
        ->send();
}
