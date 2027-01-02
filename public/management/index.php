<?php
// The action's project is the per-request projectId peeled from the URL, resolved
// + validated + authorized below, then bound via qs_load_project_context() — which
// binds PROJECT_PATH *and* PUBLIC_CONTENT_PATH together. Nothing binds a project
// before that point: init.php defines only the install-wide constants.

require_once '../init.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/LoggingManagement.php';
// Loaded HERE, not inside the shutdown handler below: by the time that handler
// runs a fatal has already happened, and a require issued from inside it would
// be one more thing that can fail while we are trying to report a failure.
require_once SECURE_FOLDER_PATH . '/src/functions/environment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

// Prevent browsers from caching ANY API response (including 401/404/error responses).
// Must be set before any output and before any early exit (auth failure, public command, etc.).
header('Cache-Control: no-store');
// What an answer holds can depend on the origin that asks (handleCors()): said on every one, asked with an origin or without.
header('Vary: Origin');

// Track execution start time for logging
$commandStartTime = microtime(true);

// ============================================================================
// Fatal Error Handler - Catches parse errors and other fatal errors
// ============================================================================
// One implementation, shared with the admin-api dispatcher, which would otherwise
// have NO fatal handling at all and answer the same fatal with HTTP 200 and an
// absolute filesystem path. Two copies of the same decision drift apart; shared,
// the debug block is gated in exactly one place.
qs_register_fatal_handler(QS_FATAL_SHAPE_ENVELOPE);

// ============================================================================
// CORS Handling - Must be before any output
// ============================================================================
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    handlePreflightRequest();
    // Exits here if OPTIONS
}

// Handle CORS for actual requests. A refused origin gets the API's own answer
// (qs_cors_refuse()), which repeats nothing of the header it was sent.
if ($origin) {
    $corsAllowed = handleCors($origin);
    if (!$corsAllowed) {
        qs_cors_refuse();
    }
}

// The address, read once: the account door and the public command are told by it.
$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$uriPath = parse_url($requestUri, PHP_URL_PATH);
$segments = array_values(array_filter(explode('/', is_string($uriPath) ? $uriPath : '')));

// ============================================================================
// The account door: /management/account/<name>
// ============================================================================
// What is about a person alone answers there, and is no command: signing in
// and out, registering, the first run, a person's own account. The door makes
// the request's own checks before anything of the user interface is loaded,
// then asks it who calls and hands the operation on (accountDoor.php). It ends
// the request: nothing below runs for it.
require_once SECURE_FOLDER_PATH . '/src/functions/accountDoor.php';
$__qsDoor = qs_account_door_after($segments);
if ($__qsDoor !== null) {
    qs_account_door($__qsDoor);
}

// ============================================================================
// The user interface: its implementation checked, what it offers, who calls
// ============================================================================
// Before anything else of the request is read, the public command included:
// an implementation that cannot be used, or a wrong answer to either question,
// stops every request with the crash answer, `help` too. Only what reads
// nothing about the caller and writes nothing comes before it: the HTTPS-only
// refusal (init.php), a CORS preflight and a refused origin (above).
//
// From here on the caller is qs_caller_id(): the user id the user interface
// answered, or nobody; and qs_caller_agent() is the agent that calls for them,
// when one does. A user id, a role or a category a client sends is never
// read for it. Which commands they may run is asked of it too, below.
qs_user_boot('api', QS_FATAL_SHAPE_ENVELOPE);

/**
 * Answer 405, with Allow, when the request's method is not the one its command takes
 * ($method, its value in management/routes.php). HEAD goes where GET does. Asked as soon
 * as the command is known, and before anything about the project: a refusal counts no
 * change, takes no lock, and leaves no line in a project's history.
 */
function qs_require_command_method(string $method): void
{
    $sent = $_SERVER['REQUEST_METHOD'];
    if ($sent === $method || ($sent === 'HEAD' && $method === 'GET')) {
        return;
    }

    $allow = $method === 'GET' ? 'GET, HEAD' : $method;
    header('Allow: ' . $allow);
    ApiResponse::create(405, 'request.method_not_allowed')
        ->withMessage('This method is not allowed: use ' . $allow . '.')
        ->send();
}

// ============================================================================
// Public Routes (no authentication required)
// ============================================================================
// `help` alone: it is the API's own description, the same on every
// installation, and what a caller reads to learn where to sign in.
$PUBLIC_COMMANDS = ['help'];

// Command is the segment after "management"
$earlyCommand = null;
foreach ($segments as $i => $seg) {
    if ($seg === 'management' && isset($segments[$i + 1])) {
        // Skip the optional project marker '/management/p/<projectId>/<command>'
        // so a public command (help) is recognised whether or not it carries one.
        if ($segments[$i + 1] === 'p' && isset($segments[$i + 3])) {
            $earlyCommand = $segments[$i + 3];
        } else {
            $earlyCommand = $segments[$i + 1];
        }
        break;
    }
}

if ($earlyCommand && in_array($earlyCommand, $PUBLIC_COMMANDS, true)) {
    // The method first: anybody may ask, and what they send is not read for a request that is refused.
    $publicRoutes = require SECURE_FOLDER_PATH . '/management/routes.php';
    qs_require_command_method($publicRoutes[$earlyCommand]);
    // Set up TrimParametersManagement so the command can read URL segments
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParametersManagement = new TrimParametersManagement();
    // Skip auth entirely — execute the public command directly
    require_once SECURE_FOLDER_PATH . '/management/command/' . $earlyCommand . '.php';
    exit;
}

// ============================================================================
// A command a page of another site sent
// ============================================================================
// Refused here, whatever the user interface checks: an implementation that
// recognizes people by a cookie alone would otherwise run what any page makes
// their browser send. Whatever its method, which is looked at later. One
// whose Origin the CORS settings allow goes on, and `help`, answered above,
// never comes here. Only a browser says where a request comes from: a script,
// another server and an address typed by hand pass (qs_request_cross_site()).
// To an agent (qs_caller_agent()) the CORS settings open nothing: what it sends
// works alone, with no cookie that a browser would keep to itself, so whatever
// they allow, a page of another origin never calls with it.
if (qs_request_cross_site() && (qs_caller_agent() !== null || !qs_cors_allows($origin))) {
    ApiResponse::create(403, 'request.cross_site')
        ->withMessage('This request came from a page of another origin, and is refused.')
        ->send();
}

// ============================================================================
// Authentication
// ============================================================================
$callerId = qs_caller_id();

if ($callerId === null) {
    // Nobody was recognized. Why is the user interface's own business, so a
    // caller is told one thing, whatever was missing or refused: sign in. But
    // for what the request alone tells: an agent's token that was copied wrongly.
    // $earlyCommand is what the URL asked for, parsed above and NOT yet checked
    // against the routable list — the caller is unauthenticated, so nothing here
    // is trusted. It is passed only so the security record says what was being
    // reached for; an unroutable name is itself worth seeing in that trail.
    if (qs_agent_token_miscopied()) {
        [$__qsCode, $__qsMessage] = QS_AGENT_TOKEN_MISCOPIED;
        sendUnauthorizedResponse($__qsMessage, null, $__qsCode, $earlyCommand);
    }
    sendUnauthorizedResponse(
        'Not signed in, or the session has ended.',
        'Sign in at the account door, POST /management/account/signIn, then send its session cookie plus the header: Authorization: Bearer <token>. An agent, a program that calls for a person, sends its own token in that header and no cookie: where that is what you sent, stop, and tell the person.',
        'auth.unauthorized',
        $earlyCommand
    );
}

// ============================================================================
// Did PHP throw this request's body away?
// ============================================================================
// A body over `post_max_size` never reaches the command: PHP empties $_POST and
// $_FILES and says nothing, so every command downstream sees a request with no
// parameters and answers whatever "you sent nothing" looks like to it. On
// uploadMedia that was "No file source provided. Upload a file or provide a url
// parameter." — a sentence that is simply false about a request that carried a
// file, and that sends the user looking for a bug in their own form.
//
// Answered here rather than per-command because the condition is a fact about
// the REQUEST, not about any one command: the body is gone before dispatch, so
// every command is equally blind to it. Placed after authentication so the
// server's configured limits are not readable by an anonymous caller — the
// Authorization header and the session cookie both survive a discarded body,
// so this costs a genuine caller nothing.
require_once SECURE_FOLDER_PATH . '/src/functions/uploadLimits.php';
$__qsBodyBreach = qs_post_body_discarded();
if ($__qsBodyBreach !== null) {
    ApiResponse::create(413, 'request.body_too_large')
        ->withMessage(qs_post_too_large_message($__qsBodyBreach))
        ->withData(qs_post_too_large_data($__qsBodyBreach))
        ->send();
}

// ============================================================================
// Route Management Setup
// ============================================================================

// Capture request body FIRST (before TrimParametersManagement consumes php://input)
$rawRequestBody = file_get_contents('php://input');
define('REQUEST_BODY_RAW', $rawRequestBody);

if(!defined('ROUTES_MANAGEMENT_PATH')){
    define('ROUTES_MANAGEMENT_PATH', SERVER_ROOT . '/' . SECURE_FOLDER_NAME . '/management/routes.php');
}
if (!file_exists(ROUTES_MANAGEMENT_PATH)) {
    // The absolute path goes to the error log, never into the response: a caller
    // cannot act on it; an operator reads it from the log.
    error_log('QuickSite: routes management file not found at ' . ROUTES_MANAGEMENT_PATH);
    ApiResponse::create(500, 'file.not_found')
        ->withMessage('Routes management file not found')
        ->send();
}
if(!defined('ROUTES_MANAGEMENT')){
    define('ROUTES_MANAGEMENT', require ROUTES_MANAGEMENT_PATH);
}

require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
$trimParametersManagement = new TrimParametersManagement();

if(isset(ROUTES_MANAGEMENT[$trimParametersManagement->command()])){
    $command = $trimParametersManagement->command();
    qs_require_command_method(ROUTES_MANAGEMENT[$command]);
} else {
    // An unknown command is NOT answered with the routable command list: that
    // would hand the full catalogue to any authenticated caller. `help` describes
    // every command, to whoever asks, and is the answer they are entitled to. The
    // requested name is echoed back because the caller supplied it and it makes
    // a typo diagnosable.
    ApiResponse::create(404, 'route.not_found')
        ->withMessage('Command not found')
        ->withData([
            'requested_command' => $trimParametersManagement->command(),
        ])
        ->send();
}

// ============================================================================
// Per-request project scoping + permission check
// ============================================================================
// The action's project comes from the URL ('/management/p/<projectId>/<command>'),
// NEVER from the project the caller selected. A project-scoped command's projectId is shape-checked
// as a path input, then the user interface is asked whether the caller may run the
// command in that project, before it runs. A global command is asked about with no
// project, or, when its category is open to anyone signed in, for an agent alone.
$requestedProject = $trimParametersManagement->project();
$commandCategory  = getCommandCategory($command);
$categoriesConfig = loadCategoriesConfig();
$commandScope     = $categoriesConfig[$commandCategory]['scope'] ?? 'project';

// ============================================================================
// Logging callback
// ============================================================================
// ⚠ INSTALLED BEFORE THE PERMISSION CHECK, DELIBERATELY. `sendForbiddenResponse`
// answers through ApiResponse, so the callback is what records a refusal — and a
// callback registered after the check could never see one. Everything the
// closure needs is already resolved at this point: the caller, the command, the
// marker project and its scope. The 400s raised between here and the command
// (project.required / project.invalid) reach the callback too and are dropped by
// its own gate, which records 2xx plus the authorization refusal and nothing else;
// but for an agent (qs_caller_agent()), whose every refusal it records, with nothing
// of what was sent (logCommand()).
// The body the log records is the one the command read (requestBody.php): one that
// cannot be read was answered above, and no entry says that its command ran.
$requestBody = qs_request_body_fields();

// The command log is PER-PROJECT. The bucket comes from the command's
// SCOPE: a global command concerns no project, whatever its parameters name.
// Project-scoped => the authorized marker project; global => null,
// which logCommand routes to the write-only `_global` bucket.
$logProject = ($commandScope === 'project') ? $requestedProject : null;

// The command's REQUEST PARAMETERS, which are not in the body.
// Much of the surface takes arguments as URL path segments
// (`getStructure/pages/home`) or as a query string
// (`getCommandHistory?start_date=…`), and until now neither reached the log —
// so the trail recorded that a command ran without recording what it was asked
// for. Captured here, beside the body, from the same parser the command itself
// reads. Sanitised in sanitizeLogParams().
$logUrlParams = $trimParametersManagement->additionalParams();
$logQuery     = $_GET;

// Set up logging callback. The command's entry is written ONCE, by the first of
// two ways out: an answer that is a JSON envelope runs this callback as it is
// sent (ApiResponse::send()); an answer that is a file (a download: an export, a
// build, the sitemap as text) never reaches send(), and its entry is written when
// the request ends, with its HTTP status and QS_LOG_STREAMED_CODE. Gating on the
// callback rather than on a list of commands covers any download added later.
$qsCommandLogged = false;
$callerAgent = qs_caller_agent();
$qsLogCommand = function ($status, $responseCode) use ($command, $callerId, $callerAgent, $commandStartTime, $requestBody, $logProject, $logUrlParams, $logQuery, &$qsCommandLogged) {
    $qsCommandLogged = true;
    logCommand(
        $command,
        $_SERVER['REQUEST_METHOD'],
        $requestBody,
        $callerId,
        $status,
        $responseCode,
        $commandStartTime,
        $logProject,
        $logUrlParams,
        $logQuery,
        $callerAgent
    );
};
// What a command holds of its project is let go first: whoever waits for it does not wait
// for this entry, nor for a caller that reads its answer slowly (projectLock.php).
require_once SECURE_FOLDER_PATH . '/src/functions/projectLock.php';
ApiResponse::setBeforeSendCallback(static function ($status, $responseCode) use ($qsLogCommand): void {
    qs_project_locks_end();
    $qsLogCommand($status, $responseCode);
});
register_shutdown_function(static function () use (&$qsCommandLogged, $qsLogCommand, $callerAgent): void {
    $status = http_response_code();
    if ($qsCommandLogged || !is_int($status)) {
        return;
    }
    // A person's success only: a request that died is answered (and dropped) elsewhere.
    if ($status >= 200 && $status < 300) {
        $qsLogCommand($status, QS_LOG_STREAMED_CODE);
        return;
    }
    // One that died for an agent has its answer by now (errorHygiene.php), and is written
    // as any refusal of an agent's is, by the code of that answer.
    if ($callerAgent !== null) {
        qs_project_locks_end();
        $qsLogCommand($status, 'server.internal_error');
    }
});

// ============================================================================
// The data folders the command needs
// ============================================================================
// One the server closed to PHP is said here, before the rights are asked for: a
// projects/ that cannot be searched would read as "you may not". A project's own
// folder is asked for after them, below: before, the answer would tell which
// projects exist (dataFolders.php).
require_once SECURE_FOLDER_PATH . '/src/functions/dataFolders.php';
qs_data_folders_admit($command, $commandScope, $commandCategory, $trimParametersManagement->params())?->send();

if ($commandScope === 'project') {
    // A project-scoped command MUST target a project.
    if ($requestedProject === null || $requestedProject === '') {
        ApiResponse::create(400, 'project.required')
            ->withMessage('This command is project-scoped. Target a project with /management/p/<projectId>/' . $command)
            ->send();
    }
    // The projectId is request-controlled and becomes a directory selector.
    if (!is_valid_project_name($requestedProject)) {
        ApiResponse::create(400, 'project.invalid')
            ->withMessage('Invalid project identifier')
            ->send();
    }
    // One check, the user interface's answer (qs_caller_allowed()). A non-member, a
    // stranger's projectId, a non-existent project, and a member who may not run this
    // command ALL yield the same 403 — no oracle for existence, membership, or what
    // a member holds.
    if (!qs_caller_may($command, $requestedProject)) {
        sendForbiddenResponse($command);
    }
    qs_project_folder_admit($command, $requestedProject, $trimParametersManagement->params())?->send();
    // A command that changes the project holds it from here to its answer, so that two
    // sent at the same moment are both kept: the second waits (projectLock.php). Before
    // the settings and the routes are read, as every other file of the project is, or
    // the command would write back what they were before the one it waited for. Before
    // it, a command that copies the project and one that restores it take the lock that
    // keeps the two apart.
    qs_project_copies_lock_or_answer($requestedProject, $command);
    if (qs_command_holds_project($command)) {
        qs_project_lock_or_answer($requestedProject, $command);
    }
    if (qs_project_lock_held() !== null || qs_project_copies_held() !== null) {
        require_once SECURE_FOLDER_PATH . '/src/functions/opcacheHygiene.php';
        qs_opcache_invalidate(SECURE_FOLDER_PATH . '/projects/' . $requestedProject . '/config.php');
        qs_opcache_invalidate(SECURE_FOLDER_PATH . '/projects/' . $requestedProject . '/routes.php');
    }
    // Authorized only: bind PROJECT_PATH to the project for the command.
    qs_load_project_context($requestedProject, true, static function () use ($requestedProject, $command): void {
        if (!qs_project_is_there($requestedProject)) {
            sendForbiddenResponse($command);
        }
    });
} else {
    // Global command: it concerns no project, and is given none. Its context is the
    // empty one, defined so that nothing it loads meets a missing constant: the
    // project the caller selected in the panel is never read by a command.
    qs_load_project_context('', false);
    if (!qs_caller_may($command)) {
        sendForbiddenResponse($command);
    }
}

// ============================================================================
// Write rate — every command but a read counts against the caller's windows
// ============================================================================
// After the permission check, so a refused caller spends nothing; before the
// command, so a full window stops it before it touches anything. A counted
// command is counted whatever it then answers, and its answer carries what is
// left of each window in its headers. Per account, never per project: another
// account's allowance never moves with this one's (quota.php). An agent's count in
// its person's windows, and against the number that person gave it.
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
$__qsRateRefusal = qs_write_rate_admit($callerId, $command, qs_caller_agent());
if ($__qsRateRefusal !== null) {
    $__qsRateRefusal->send();
}
// A command that is no read may write files of its project: as the request ends their
// growth joins the project's kept measure, or the project is measured again when that
// one is past its time, and the user interface told (spaceUsage.php, qs_space_settle()).
if ($commandScope === 'project' && qs_write_rate_counts($command)) {
    qs_space_edited((string) $requestedProject);
}

// ============================================================================
// Execute Command
// ============================================================================

require_once SECURE_FOLDER_PATH . '/management/command/'. $command .'.php';
