<?php
/**
 * listSiteSources - every address the site's pages load or lead to, each as internal or outside
 *
 * @method GET
 * @url /management/listSiteSources
 * @auth required
 * @permission config.read
 *
 * Reads the site as it is written: each page's structure, the menu, the footer and the
 * consent layer's parts (a placed component followed as a page draws it), the stylesheet
 * and the head. Each source says where it is drawn, what it is, whether it leaves the
 * site and when a visitor's browser asks for it. Nothing is stored: an address is
 * classified each time it is listed (qs_site_sources(), siteSources.php).
 *
 * Query (optional): struct — one structure alone, as the editor names it (page-<route>,
 * menu, footer, consent-banner, consent-popup, stylesheet, head, or component-<name> for
 * a component's own file).
 *
 * @return ApiResponse 200 { sources, hosts, counts, siteHosts, structures, struct } | 400 | 404
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/siteSources.php';
require_once SECURE_FOLDER_PATH . '/src/functions/privacyHelpers.php';

function __command_listSiteSources(array $params = [], array $urlParams = []): ApiResponse {
    $struct = $params['struct'] ?? null;
    if ($struct !== null && (!is_string($struct) || trim($struct) === '')) {
        return ApiResponse::create(400, 'validation.invalid')
            ->withMessage('struct must be a structure\'s name: page-<route>, menu, footer, consent-banner, consent-popup, stylesheet, head or component-<name>')
            ->withErrors([['field' => 'struct', 'reason' => 'invalid']]);
    }
    $struct = $struct !== null ? trim($struct) : null;

    // How the site declares each server it names (the privacy registry): the answer's `hosts`, and the
    // servers that are the site itself, whose addresses are internal.
    $registry = loadPrivacyRegistry();
    $result = qs_site_sources([
        'struct'    => $struct,
        'declared'  => privacyDeclaredHosts($registry),
        'siteHosts' => privacySiteHosts($registry),
    ]);

    if ($struct !== null && !in_array($struct, $result['structs'], true)) {
        // A component's own file is a structure of its own, when the project holds it.
        $component = strncmp($struct, 'component-', 10) === 0 ? substr($struct, 10) : null;
        qs_site_sources_require();
        if ($component === null || $component === ''
            || qs_resolve_component_path($component, PROJECT_PATH . '/templates/model/json/components') === null) {
            return ApiResponse::create(404, 'file.not_found')
                ->withMessage("No structure named '{$struct}' in this project")
                ->withData(['struct' => $struct, 'structures' => $result['structs']]);
        }
    }

    $counts = $result['counts'];
    return ApiResponse::create(200, 'operation.success')
        ->withMessage($counts['sources'] . ' source(s): ' . $counts['internal'] . ' internal, ' . $counts['outside'] . ' outside'
            . ($counts['unknown'] > 0 ? ', ' . $counts['unknown'] . ' decided at run time' : ''))
        ->withData([
            'sources'    => $result['sources'],
            'hosts'      => $result['hosts'],
            'counts'     => $counts,
            'siteHosts'  => $result['siteHosts'],
            'structures' => $result['structs'],
            'struct'     => $struct,
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_listSiteSources($trimParametersManagement->params())->send();
}
