<?php
/**
 * Lists the site templates offered by Start from a template, with the fields a run of one may ask for, their names in the
 * panel language the caller names (lang), else the one its Accept-Language header names. A read: the panel language this
 * browser keeps is neither read nor changed.
 *
 * @method GET
 * @url /management/listSiteTemplates
 * @auth required
 * @permission documentation
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/WorkflowManager.php';
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

AdminTranslation::takeLanguageFromHeader(is_string($_GET['lang'] ?? null) ? $_GET['lang'] : null);
$language = AdminTranslation::getInstance()->getCurrentLanguage();
$manager = new WorkflowManager();
$workflow = $manager->loadWorkflow('start-from-template') ?? [];
WorkflowManager::resolveLabelsInPlace($workflow);
$kinds = [];
$templates = [];
// The workflow's other parameters, as a form outside the editor draws and checks them: the labels and the checks are read
// with no project, which the editor's own read of the workflow needs.
$fields = [];
foreach ($workflow['parameters'] ?? [] as $parameter) {
    if (($parameter['type'] ?? null) === 'template') {
        foreach ($parameter['options'] ?? [] as $option) {
            $kinds[] = ['value' => $option['value'], 'label' => $option['label']];
        }
        $templates = $parameter['templates'];
        continue;
    }
    $validation = $parameter['validation'] ?? null;
    unset($validation['patternMessageKey']);
    $fields[] = [
        'id' => $parameter['id'],
        'type' => $parameter['type'],
        'label' => $parameter['label'] ?? $parameter['id'],
        'help' => $parameter['help'] ?? '',
        'placeholder' => $parameter['placeholder'] ?? '',
        'validation' => $validation,
        'condition' => $parameter['condition'] ?? null,
        'required' => $parameter['required'] ?? false,
        'default' => $parameter['default'] ?? null,
    ];
}

$assets = (parse_url(BASE_URL, PHP_URL_PATH) ?? '/') . 'admin/assets/';
ApiResponse::create(200, 'operation.success')
    ->withMessage('Site template catalogue retrieved successfully')
    ->withData([
        'language' => $language,
        'kinds' => $kinds,
        'templates' => $templates,
        'fields' => $fields,
        'imageBase' => $assets . 'images/templates/',
        'previewBase' => $assets . 'template-previews/',
    ])
    ->send();
