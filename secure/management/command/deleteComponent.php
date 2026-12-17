<?php
/**
 * Delete a component definition.
 *
 * @method DELETE
 * @permission content.write
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';

$params = $trimParametersManagement->params();
$name = $params['name'] ?? null;

if ($name === null) {
    ApiResponse::create(400, 'validation.required')
        ->withMessage('Missing required parameter: name')
        ->withErrors([['field' => 'name', 'reason' => 'missing']])
        ->send();
}
if (!is_string($name)) {
    ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage('The name parameter must be a string.')
        ->withErrors([['field' => 'name', 'reason' => 'invalid_type', 'expected' => 'string']])
        ->send();
}

$refusal = qs_component_name_refusal($name);
if ($refusal !== null) {
    $refusal->send();
}

qs_delete_component(PROJECT_PATH, $name)->send();
