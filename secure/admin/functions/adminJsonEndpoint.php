<?php
/**
 * The boot of the admin panel's JSON endpoint, public/admin/api/index.php: its
 * read-only helper arms (form options, installation-wide lookups, the caller's
 * storage total) and the workflows' run.
 *
 * THE PANEL IS A TOOL THAT USES THE CLI; IT IS NOT PART OF IT. Anything about
 * the installation or the account is not a command (by design). That surface
 * lives here instead — but it still has to authenticate exactly as
 * `/management` does, because it runs engine code on the caller's behalf.
 *
 * ⚠ A SECOND ENDPOINT CALLS THIS ONE GATE. A hand-rolled copy of a bearer-token
 * check is the kind of thing that stays right for one release and then drifts,
 * and a drift between two admin auth gates is a security defect rather than an
 * inconsistency. An endpoint requires whatever else IT needs; the gate is here.
 *
 * Must be required AFTER init.php — it depends on SECURE_FOLDER_PATH.
 */

if (!function_exists('qs_admin_json_boot')) {
    /**
     * Register fatal handling, set the JSON headers, and resolve the caller.
     *
     * Asks who calls exactly as /management does: the user interface's answer,
     * on the API's surface (qs_user_boot()). The endpoint runs engine code
     * in-process, so it must not be reachable on a weaker proof than the
     * commands themselves. An implementation that cannot be used answers this
     * surface's crash answer.
     *
     * Exits 403 for a request a page of another site sent, whatever its method,
     * before anything of the user interface is loaded: the endpoint is the
     * panel's own, so no origin but the installation's calls it, the ones the
     * CORS settings allow included. Exits 401 when nobody is recognized — a
     * caller that gets a return value is always recognized. The 401 carries the
     * challenge HTTP asks of one, the scheme alone (Bearer), as a command's and
     * the account door's do. Exits 403 for an agent (qs_caller_agent()),
     * whatever it asks: this endpoint is the panel's tool, some of what it
     * answers is a person's own, and nothing of it is in the history nor in
     * any count. An agent uses the commands.
     *
     * @return string The caller's user id, never empty.
     */
    function qs_admin_json_boot(): string {
        // A fatal anywhere below (a malformed project config.php is enough) would
        // otherwise leave the status at 200 and let PHP print its own error,
        // absolute filesystem path included, as the body. Registered as early as
        // the constants allow, sharing one implementation with /management so the
        // surfaces cannot drift apart.
        require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php';
        qs_register_fatal_handler(QS_FATAL_SHAPE_ERROR);

        header('Content-Type: application/json');
        header('Cache-Control: no-store');

        // The panel's own answers are in the panel's language, which the panel's request names (api.js sends it as
        // Accept-Language): read from that header alone, so no word ever opens the session the endpoint reads
        // through a closed snapshot. A command's own message, passed through, stays as it comes.
        require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';
        AdminTranslation::takeLanguageFromHeader();

        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';

        require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
        if (qs_request_cross_site()) {
            http_response_code(403);
            echo json_encode(['error' => __admin('answers.crossSite')]);
            exit;
        }
        qs_user_boot('api', QS_FATAL_SHAPE_ERROR);
        $callerId = qs_caller_id();

        if ($callerId === null) {
            http_response_code(401);
            header('WWW-Authenticate: Bearer');
            echo json_encode(['error' => __admin('answers.unauthorized')]);
            exit;
        }
        if (qs_caller_agent() !== null) {
            http_response_code(403);
            echo json_encode(['error' => __admin('answers.api.forbidden')]);
            exit;
        }

        return $callerId;
    }
}
