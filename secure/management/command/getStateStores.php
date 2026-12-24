<?php
/**
 * getStateStores - read per-page state-store definitions
 *
 * @method GET
 * @url /management/getStateStores
 * @auth required
 * @permission content.read
 *
 * Query: ?route=home (optional, omit for all routes)
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/StateStoreManager.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_type_refusal

function __command_getStateStores(array $params = [], array $urlParams = []): ApiResponse {
    $manager = new StateStoreManager();
    $refusal = qs_param_type_refusal($params, ['route', 'pageName']);
    if ($refusal !== null) {
        return $refusal;
    }
    $route = $params['route'] ?? ($params['pageName'] ?? null);

    if ($route !== null && $route !== '') {
        $route = qs_page_key((string) $route);
        $stores = $manager->getForRoute($route);
    } else {
        $stores = $manager->loadAll();
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('State stores retrieved')
        ->withData(['route' => $route, 'stores' => $stores]);
}

// Execute via HTTP
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_getStateStores($trimParams->params(), $trimParams->additionalParams())->send();
}
