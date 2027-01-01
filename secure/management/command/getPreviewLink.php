<?php
/**
 * getPreviewLink - a link that opens a page of the project once, for the agent that calls
 *
 * @method GET
 * @url /management/p/<projectId>/getPreviewLink
 * @auth required
 * @permission content.read
 *
 * An agent (qs_caller_agent()) calls the commands with a token that opens no page, and that never goes in an address nor in a
 * browser. So it asks for a link: the page's own address, with a ticket in it (previewPass.php, qs_preview_link()) that is
 * spent the first time the address is opened, within a minute, by a program that keeps a cookie or by a browser. Whoever opens
 * it gets a pass to this one project's pages and files, to read, which ends with the agent.
 *
 * THE LINK IS A CREDENTIAL while it waits: whoever opens it first reads the project. It is in this answer and nowhere else: the
 * project's history says that a link was asked for, and to which page, and never holds the link; and no refusal holds one.
 *
 * It is refused to a person, whose own session opens the pages: a link would be one more way in, with nobody to end it.
 *
 * Query, each left out at will: page, a route of the site, its first page without it; routeParams[<name>], the values of a
 * parameter route's address, all of them; language, one of the site's, its default one without it.
 *
 * @return ApiResponse 200 { url, page, language, opens_within, opens_for } | 400 | 403 | 404 | 409 | 503
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
require_once SECURE_FOLDER_PATH . '/src/functions/previewPass.php';

function __command_getPreviewLink(array $params = [], array $urlParams = []): ApiResponse {
    if (qs_caller_agent() === null) {
        return ApiResponse::create(403, 'preview.agents_only')
            ->withMessage('This link is for an agent that calls for a person. Signed in, open the page itself: your session shows it to you.');
    }

    $page = $params['page'] ?? 'home';
    $refusal = qs_page_name_refusal($page, 'page');
    if ($refusal !== null) {
        return $refusal;
    }
    $page = qs_page_key((string) $page);
    if ($page === '') {
        $page = 'home';
    }
    // 500, 403 and 401 are drawn in the place of a page that cannot be: no address of the site is theirs.
    if (!routeExists($page, ROUTES) && $page !== '404') {
        return ApiResponse::create(404, 'route.not_found')
            ->withMessage("No address of the site shows the page '{$page}'")
            ->withErrors([['field' => 'page', 'reason' => 'no_address']]);
    }
    if (resolvePageJsonPath($page) === null) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Structure file not found for page '{$page}'")
            ->withData(['route' => $page]);
    }

    $path = qs_page_address($page, $params['routeParams'] ?? []);
    if ($path === null) {
        $names = qs_page_address_names($page);
        return ApiResponse::create(400, 'validation.invalid')
            ->withMessage($names === [] ? 'routeParams gives the values of the page\'s own address, and this one has none.'
                : 'routeParams gives a value to each name in the page\'s own address, and to no other: ' . implode(', ', $names) . '. Each is a text or a number that can stand between two slashes.')
            ->withErrors([['field' => 'routeParams', 'reason' => 'invalid', 'expected' => $names]]);
    }

    $language = $params['language'] ?? qs_project_default_language();
    if (!qs_project_has_language($language)) {
        return qs_language_not_in_project_response($language, 'language');
    }

    $link = qs_preview_link(\QuickSite\Caller::current(), (string) PROJECT_NAME, (qs_project_is_multilingual() ? $language . '/' : '') . $path);
    if (($link['refused'] ?? null) === 'no_host') {
        return ApiResponse::create(409, 'preview.no_address')
            ->withMessage('Here each project\'s pages answer at an address that starts with its id: lowercase letters, digits and hyphens, a letter first. This project\'s id is not written so, and its pages are shown to nobody. Tell the person: a clone of the project gets an id that can.');
    }

    if (isset($link['refused'])) {
        return ApiResponse::create(503, 'preview.link_not_made')
            ->withMessage('No link could be made just now. Ask once more; if it is refused again, tell the person.');
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Open this link now: it opens once.')
        ->withData([
            'url' => $link['address'],
            'page' => $page,
            'language' => $language,
            'opens_within' => $link['opens_within'],
            'opens_for' => $link['lasts'],
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_getPreviewLink($trimParametersManagement->params())->send();
}
