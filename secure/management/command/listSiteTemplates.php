<?php
/**
 * Lists the site templates offered by Start from a template, their names in the panel language the caller names (lang),
 * else the one its Accept-Language header names. A read: the panel language this browser keeps is neither read nor changed.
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
foreach ($workflow['parameters'] ?? [] as $parameter) {
    if (($parameter['type'] ?? null) !== 'template') continue;
    foreach ($parameter['options'] ?? [] as $option) {
        $kinds[] = ['value' => $option['value'], 'label' => $option['label']];
    }
    $templates = $parameter['templates'];
    break;
}

$assets = (parse_url(BASE_URL, PHP_URL_PATH) ?? '/') . 'admin/assets/';
ApiResponse::create(200, 'operation.success')
    ->withMessage('Site template catalogue retrieved successfully')
    ->withData([
        'language' => $language,
        'kinds' => $kinds,
        'templates' => $templates,
        'imageBase' => $assets . 'images/templates/',
        'previewBase' => $assets . 'template-previews/',
    ])
    ->send();
