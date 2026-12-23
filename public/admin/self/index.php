<?php
/**
 * Admin Panel Self-Service Endpoint
 *
 * The caller's own footprint, their contacts, and the directory lookup the
 * Members page invites with. None of it is about a project, so none of it is a
 * command. (Signing in and out, a password change and an account's deletion are
 * operations of the user interface, answered at the account door,
 * /management/account/<name>; what a person does about their own memberships is
 * commands, which the user interface answers too.)
 *
 * WHY ITS OWN FILE. /admin/api is read-only by contract — its arms exist to give
 * a form its options. The contacts are not that: they are the person's to
 * change. A second concern gets a second door rather than being folded into a
 * surface whose contract it would break. (Which project the panel has open, the
 * stars and the menu chosen are the person's own, kept by the user interface and
 * written at the account door.)
 *
 * ROUTES — reads are GET, writes are POST, and the method is enforced per route.
 * A write reachable by GET is a write a link or a prefetch could make, so the
 * table below is the gate, not documentation.
 *
 *   GET  /admin/self/space-usage[?refresh=1]  owner-wide disk footprint
 *   GET  /admin/self/contacts                 people the caller has worked with
 *   POST /admin/self/find-user                {"name": "<display name>"}
 *   POST /admin/self/add-contact              {"user_id","name"}
 *   POST /admin/self/remove-contact           {"user_id"}
 *
 * AUTH is the shared admin gate (qs_admin_json_boot): a request a page of another
 * site sent is refused, then the session cookie AND the per-session token as
 * `Authorization: Bearer` are asked for. The header is what proves the call came
 * from something that could READ a panel page.
 *
 * AUTHORIZATION BEYOND THAT is inside each handler. Nothing here is a command, so
 * the access check is asked about none of it: a route acts on the caller's own
 * entries alone.
 */

require_once __DIR__ . '/../../init.php';
require_once SECURE_FOLDER_PATH . '/admin/functions/adminJsonEndpoint.php';

$callerId = qs_admin_json_boot();

// No route here concerns the project the caller edits: each is given the empty
// context, defined so that nothing it loads meets a missing constant.
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
qs_load_project_context('', false);

// qs_format_size, used by the space-usage report.
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';

// The route key: /admin/self/<key>, with the PUBLIC_FOLDER_SPACE segments and
// the 'admin'/'self' prefix peeled off exactly as /admin/api does.
$parts = explode('/', trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/'));
foreach (array_filter(explode('/', PUBLIC_FOLDER_SPACE)) as $_) {
    array_shift($parts);
}
array_shift($parts); // admin
array_shift($parts); // self
$key = array_shift($parts) ?? '';

// The route table IS the method gate. A route is unreachable by any verb it does
// not declare, so a mistyped method fails loudly instead of being interpreted.
const QS_SELF_ROUTE_METHODS = [
    'space-usage'        => 'GET',
    'contacts'           => 'GET',
    'find-user'          => 'POST',
    'add-contact'        => 'POST',
    'remove-contact'     => 'POST',
];

if (!isset(QS_SELF_ROUTE_METHODS[$key])) {
    http_response_code(404);
    echo json_encode([
        'status'  => 404,
        'code'    => 'resource.not_found',
        'message' => __admin('answers.self.unknownRoute'),
    ]);
    exit;
}

$expected = QS_SELF_ROUTE_METHODS[$key];
$method   = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== $expected) {
    http_response_code(405);
    header('Allow: ' . $expected);
    echo json_encode([
        'status'  => 405,
        'code'    => 'validation.method_not_allowed',
        'message' => __admin('answers.self.methodOnly', ['method' => $expected]),
    ]);
    exit;
}

$body = $expected === 'POST' ? json_decode(file_get_contents('php://input'), true) : [];
if (!is_array($body)) {
    $body = [];
}

require_once SECURE_FOLDER_PATH . '/admin/functions/accountSelf.php';
require_once SECURE_FOLDER_PATH . '/admin/functions/directory.php';
require_once SECURE_FOLDER_PATH . '/admin/functions/contacts.php';

switch ($key) {
    // ---- account ------------------------------------------------------
    case 'space-usage':        qs_account_space_usage($body)->send();         break;

    // ---- directory ----------------------------------------------------
    case 'find-user':          qs_directory_find_user($body)->send();         break;

    // ---- contacts -----------------------------------------------------
    // The caller's OWN list of people they have already looked up. Never a
    // directory: 'contacts' takes no parameter at all, and 'add-contact'
    // stores the pair it is handed without asking the registry whether that
    // account exists — so no route here can answer a question about somebody
    // the caller has not already found. See contacts.php.
    case 'contacts':           qs_contacts_list()->send();                    break;
    case 'add-contact':        qs_contacts_add($body)->send();                break;
    case 'remove-contact':     qs_contacts_remove($body)->send();             break;
}
