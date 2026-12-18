<?php
/**
 * The directory lookup — who exists.
 *
 * NOT a command. The command surface is a CLI for DEVELOPING A PROJECT; looking
 * a person up in order to invite them is about the INSTALLATION rather than
 * about any project's content, so it lives here and is served by /admin/self.
 *
 * The check before it is that the caller is authenticated, which
 * qs_admin_json_boot() establishes.
 *
 * Must be required AFTER init.php — it depends on SECURE_FOLDER_PATH.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
// Every answer here is said in the panel's words (answers.directory), in the
// language of the panel that asked (qs_admin_json_boot()).
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

/**
 * EXACT public-name lookup — the primitive behind "invite someone".
 *
 * Look the person up by the display name they gave you, confirm the
 * {user_id, name} pair, invite by id. Display names are NOT unique — several
 * matches may return; the opaque user id is the unique PUBLIC identifier that
 * disambiguates.
 *
 * PRIVACY: the response carries user_id + name ONLY. The PRIVATE username is
 * never searchable and never returned. Exact match only — no substring or fuzzy
 * search, so this is not a roster-harvesting surface.
 *
 * The name travels in the request BODY rather than the URL: it is somebody
 * else's display name, and a query string is the one part of a request that
 * reliably lands in access logs and proxy history.
 *
 * @param array $params name
 * @return ApiResponse matches[] of {user_id, name}
 */
function qs_directory_find_user(array $params): ApiResponse {
    $name = trim((string)($params['name'] ?? ''));
    if ($name === '') {
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage(__admin('answers.common.nameRequired'))
            ->withErrors(['name' => __admin('answers.common.requiredField')]);
    }

    $needle = mb_strtolower($name);
    $matches = [];
    foreach (loadUsersConfig()['users'] ?? [] as $userId => $user) {
        $candidate = $user['name'] ?? null;
        if (is_string($candidate) && $candidate !== '' && mb_strtolower(trim($candidate)) === $needle) {
            $matches[] = ['user_id' => (string)$userId, 'name' => $candidate];
        }
    }

    // Zero matches is a successful search, not an error — names are public
    // display data and their existence is the feature (unlike usernames).
    return ApiResponse::create(200, 'operation.success')
        ->withMessage(__admin('answers.directory.lookupDone'))
        ->withData([
            'query'   => $name,
            'matches' => $matches,
            'count'   => count($matches),
        ]);
}
