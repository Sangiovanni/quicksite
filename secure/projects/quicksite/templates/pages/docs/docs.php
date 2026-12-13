<?php

require_once SECURE_FOLDER_PATH . '/src/classes/TrimParameters.php';
$trimParameters = new TrimParameters();
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
$translator = new Translator($trimParameters->lang());
$lang = $trimParameters->lang();

require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
$renderer = new JsonToHtmlRenderer($translator, [
    'lang'        => $lang,
    'page'        => $trimParameters->routePath(),
    'routeParams' => $trimParameters->routeParams(),
]);

$content = $renderer->renderPage($trimParameters->routePath());

require_once SECURE_FOLDER_PATH . '/src/classes/PageManagement.php';

// Page title — lookup uses the route PATTERN ('page.titles.test/:slug').
// A page with none shows the last segment of its address (qs_page_title()).
$pageTitle = $translator->translate('page.titles.' . $trimParameters->routePath());

$page = new PageManagement($pageTitle, $content, $lang);
$page->render();
