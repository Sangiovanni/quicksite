<?php
/**
 * The access check and CORS: the engine's own people functions.
 *
 * Who calls, which commands they may run and which projects are theirs is the
 * user interface's to say (userInterface.php). The accounts, their passwords,
 * their sessions, who belongs to a project, the roles and what each grants are
 * an implementation's, the shipped example's by default
 * (<secure>/user-examples/): no function here decides from a role what
 * somebody may run. What stays here is what the engine keeps itself: the map
 * of its commands, their categories and their scopes; the one check, which
 * asks the user interface which of them the request's caller may run; and the
 * CORS headers of the management API.
 */

require_once __DIR__ . '/opcacheHygiene.php';
require_once __DIR__ . '/commandCategories.php';
// The user interface's contract, which the implementation's classes are written against: loaded here so that a
// script that requires this file alone (a command-line tool) has it before the example's classes.
require_once __DIR__ . '/userInterface.php';
// The one shape of a project's id (is_valid_project_name()), and a project's name (qs_project_display_name(),
// qs_project_label()), read from the project's own name file whenever it is shown.
require_once __DIR__ . '/projectIdentity.php';

/**
 * The CORS settings of the management API: the deployer's own
 * <secure>/management/config/cors.php where there is one, whole, and the shipped
 * cors.php.example as it stands otherwise. Nothing makes the first from the
 * second: a settings file is the operator's to write, never the engine's.
 *
 * While neither file is there, or the one read says `enabled` false, no CORS
 * header is sent and no origin is refused here: a browser then lets no page of
 * another origin read an answer, and a command such a page sends is refused as
 * another site's (qs_request_cross_site(), asked by public/management/index.php).
 *
 * @return array enabled, allowed_origins, allowed_methods, allowed_headers,
 *               max_age, and the optional keys handleCors() reads
 */
function qs_cors_config(): array {
    $configPath = SECURE_FOLDER_PATH . '/management/config/cors.php';
    if (!file_exists($configPath)) {
        $configPath .= '.example';
        if (!file_exists($configPath)) {
            return ['enabled' => false];
        }
    }
    // Past the opcode cache, so an edit is seen by the next request.
    qs_opcache_invalidate($configPath);
    $config = require $configPath;
    return is_array($config) ? $config : ['enabled' => false];
}

/**
 * Get the master list of all commands from routes.php, which gives each its method
 *
 * @return array List of all command names
 */
function getAllCommands(): array {
    $routesPath = SECURE_FOLDER_PATH . '/management/routes.php';
    
    if (!file_exists($routesPath)) {
        return [];
    }
    
    return array_keys(require $routesPath);
}

/**
 * What a command asks for besides its own right, whatever is sent: another command its caller has to be allowed as well,
 * by its name. The command asks it itself as it runs; what lists the commands somebody may run reads it here
 * (agentGuide.php). One that refuses a part of its work alone is not here: what carries a project's keys has its own rule,
 * by what it holds (QS_KEY_KIND_COMMANDS, utilsManagement.php).
 */
const QS_COMMANDS_ASK_BESIDES = ['cloneProject' => 'createProject'];

/**
 * Reverse index: command name -> its category (from categories.php).
 * Unmapped command -> null (qs_caller_allowed() never allows one: fail-closed).
 * Built once per request, from the map loadCategoriesConfig() keeps for it.
 *
 * @param string $command
 * @return string|null category name, or null if unmapped
 */
function getCommandCategory(string $command): ?string {
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach (loadCategoriesConfig() as $cat => $def) {
            foreach (($def['commands'] ?? []) as $cmd) {
                $index[$cmd] = $cat;
            }
        }
    }
    return $index[$command] ?? null;
}

/**
 * The set of GLOBAL-scoped command names (categories.php scope === 'global').
 *
 * The admin client uses this to choose transport: a global command is called at
 * '/management/<cmd>'; every OTHER (project-scoped) command must carry the
 * '/management/p/<projectId>/<cmd>' marker. Emitting the set from THIS source
 * (categories.php) keeps client + server in agreement by construction, mirroring
 * the server's own default — a category that names no scope is a project's — so the
 * client rule is: global IFF listed here, else project.
 *
 * @return string[] global command names (may contain duplicates only if categories.php does; it does not — 1:1)
 */
function getGlobalCommands(): array {
    $globals = [];
    foreach (loadCategoriesConfig() as $def) {
        if (($def['scope'] ?? 'project') === 'global') {
            foreach (($def['commands'] ?? []) as $cmd) {
                $globals[] = $cmd;
            }
        }
    }
    return $globals;
}

/**
 * Which of the commands named the request's caller may run, in the project given or
 * with none: their names, each once, in the order asked.
 *
 * THE access check: the engine has no other. It knows no role and decides nothing from
 * one: it finds each command's category, and whether that category needs a grant
 * (categories.php), and asks the user interface (People::allowed()) about those that do,
 * for the caller the user interface itself recognized (qs_caller_id()). No caller of this
 * function can name somebody else. What is answered here, without asking:
 *
 *   - nobody recognized: no command, one open to everyone signed in included;
 *   - a command of no category: never allowed, so a routed command left out of
 *     categories.php is closed, not open;
 *   - a global category whose `access` is `any`: allowed, to anyone signed in, but for an
 *     agent (below). Any other value, or none, needs a grant;
 *   - a project's command with no project, with an id of no project's shape or with the id
 *     of no project: not allowed. The interface is asked about projects that exist, and
 *     the answer is the one a stranger's project gets: it says nothing of which it was;
 *   - for an agent (qs_caller_agent()), a member command (QS_MEMBER_VERBS): never allowed,
 *     since who belongs to a project is people's own word; and a project's command in a
 *     project the agent isn't limited to (qs_caller_agent_projects()): not allowed.
 *
 * AN AGENT, a program that calls for a person, may run what its person may and what it was
 * given, and nothing else. People::allowed() is asked about the person as for any caller,
 * and People::agentAllowed() about the same commands, those open to anyone signed in with
 * them: a command is allowed when its person may run it and the agent was given it. So
 * whatever an implementation answers of an agent, the engine keeps it under its person and
 * inside its projects.
 *
 * Several commands are one question per scope, however many they are: a page that needs to
 * know about every command asks once about a project's, and once about the global ones that
 * need a grant. Each answer is kept for this request, by project and command, and for no
 * longer: the next request asks again, and may be answered otherwise. So does a request that
 * had to wait before it changes anything ($again), since rights go while it waits.
 *
 * The project is the one the request names. A person's selected project is never read here.
 *
 * @param string[]    $commands commands' names, of either scope
 * @param string|null $project  the project's id, for those that belong to one; null or '' for none
 * @param bool        $again    ask, whatever was answered before in this request
 * @return string[]
 */
function qs_caller_allowed(array $commands, ?string $project, bool $again = false): array {
    /** @var array<string, array<string, bool>> $answered project's id ('' for none) => command => allowed */
    static $answered = [];
    if ($again) {
        $answered = [];
        qs_caller_agent_projects(true);
        qs_caller_projects(true);
    }
    $callerId = qs_caller_id();
    if ($callerId === null) {
        return [];
    }
    if ($project === '') {
        $project = null;
    }
    $agent = qs_caller_agent();
    if ($agent !== null) {
        require_once __DIR__ . '/memberVerbs.php';
    }

    $categories = loadCategoriesConfig();
    $named = array_values(array_unique(array_map('strval', $commands)));
    $allowed = [];
    $asked = ['global' => [], 'project' => []];
    foreach ($named as $command) {
        $category = getCommandCategory($command);
        if ($category === null || ($agent !== null && isset(QS_MEMBER_VERBS[$command]))) {
            continue;
        }
        $scope = ($categories[$category]['scope'] ?? 'project') === 'global' ? 'global' : 'project';
        $open = $scope === 'global' && ($categories[$category]['access'] ?? null) === 'any';
        if ($open && $agent === null) {
            $allowed[$command] = true;
            continue;
        }
        if ($scope === 'project' && $project === null) {
            continue;
        }
        $known = $answered[$scope === 'global' ? '' : $project][$command] ?? null;
        if ($known !== null) {
            $allowed[$command] = $known;
            continue;
        }
        $asked[$scope][] = ['name' => $command, 'category' => $category, 'scope' => $scope, 'grant' => !$open];
    }

    foreach ($asked as $scope => $questions) {
        if ($questions === []) {
            continue;
        }
        $about = $scope === 'global' ? null : $project;
        $reached = $about === null
            || (is_valid_project_name($about) && is_dir(SECURE_FOLDER_PATH . '/projects/' . $about)
                && ($agent === null || in_array($about, qs_caller_agent_projects(), true)));
        // $theirs: what the person may run, of those that need a grant; $given: what their agent was given, of them all.
        $theirs = [];
        $given = [];
        if ($reached) {
            $granted = array_values(array_filter($questions, static fn (array $question): bool => $question['grant']));
            $theirs = qs_user_ask(static fn (\QuickSite\People $people): array => $people->allowed($callerId, $about, $granted));
            if ($agent !== null) {
                $given = qs_user_ask(static fn (\QuickSite\People $people): array => $people->agentAllowed($callerId, $agent['id'], $about, $questions));
            }
        }
        foreach ($questions as $question) {
            $command = $question['name'];
            $allowed[$command] = $answered[(string) $about][$command] = $reached
                && (!$question['grant'] || in_array($command, $theirs, true))
                && ($agent === null || in_array($command, $given, true));
        }
    }

    return array_values(array_filter($named, static fn (string $command): bool => $allowed[$command] ?? false));
}

/**
 * Whether the request's caller may run one command, in the project given or with none:
 * qs_caller_allowed() about it alone.
 */
function qs_caller_may(string $command, ?string $project = null, bool $again = false): bool {
    return qs_caller_allowed([$command], $project, $again) !== [];
}

/**
 * Whether the CORS settings allow an origin: one they list, any with '*', or a localhost
 * address while development_mode is on. Never while they are off: nothing is refused then
 * (handleCors()), and nothing is allowed either.
 *
 * @param string|null $origin   the Origin header of the request
 * @param array|null  $settings qs_cors_config()'s, when the caller holds them already
 */
function qs_cors_allows(?string $origin, ?array $settings = null): bool {
    $settings ??= qs_cors_config();
    if (!($settings['enabled'] ?? false) || $origin === null || $origin === '') {
        return false;
    }
    if (($settings['development_mode'] ?? false)
        && preg_match('/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/D', $origin)) {
        return true;
    }
    $allowedOrigins = $settings['allowed_origins'] ?? [];
    return in_array('*', $allowedOrigins) || in_array($origin, $allowedOrigins);
}

/**
 * Handle CORS preflight and headers
 *
 * @param string|null $origin The Origin header from request
 * @return bool True if the request goes on: the origin is allowed, is this installation's
 *              own or is not sent, or the settings are off. False if it is refused
 */
function handleCors(?string $origin): bool {
    $corsConfig = qs_cors_config();
    
    // CORS disabled
    if (!($corsConfig['enabled'] ?? false)) {
        return true; // Allow request but don't set CORS headers
    }
    
    // No origin = same-origin request, allow it
    if (empty($origin)) {
        return true;
    }
    
    // Same-origin check: if Origin matches the current host, it's not cross-origin.
    //
    // Built from the VALIDATED origin, not the raw Host header. Both sides
    // of this comparison used to come from the request, so a caller sending a
    // matching Host + Origin pair satisfied it and skipped the allowlist below.
    // Rated honestly, that was defence-in-depth rather than a live bypass — a
    // browser sets Host from the URL it navigated to, so only a non-browser
    // client controls both, and such a client has no CORS to evade. It is
    // repaired because two request-controlled values should never be compared
    // against each other, not because an exploit was demonstrated. Its scheme is
    // qs_request_is_https()'s, so behind a proxy ending HTTPS the browser's
    // `Origin: https://<host>` matches it when the server passes `HTTPS on` or the
    // deployment declares QS_HTTPS_ONLY; otherwise the panel's own calls are refused.
    require_once __DIR__ . '/projectContext.php';
    $selfOrigin = qs_request_origin();
    if (strcasecmp($origin, $selfOrigin) === 0) {
        return true; // Same-origin, no CORS headers needed
    }
    
    if (qs_cors_allows($origin, $corsConfig)) {
        // Set CORS headers
        header("Access-Control-Allow-Origin: {$origin}");
        // The same list as the shipped example's: every method a command takes (management/routes.php).
        header("Access-Control-Allow-Methods: " . implode(', ', $corsConfig['allowed_methods'] ?? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']));
        header("Access-Control-Allow-Headers: " . implode(', ', $corsConfig['allowed_headers'] ?? ['Content-Type', 'Authorization']));
        header("Access-Control-Expose-Headers: " . implode(', ', $corsConfig['expose_headers'] ?? []));
        header("Access-Control-Max-Age: " . ($corsConfig['max_age'] ?? 86400));
        
        if ($corsConfig['allow_credentials'] ?? false) {
            header("Access-Control-Allow-Credentials: true");
        }
        
        return true;
    }
    
    return false;
}

/**
 * Handle OPTIONS preflight request
 * Sends appropriate headers and exits
 */
function handlePreflightRequest(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

    if (handleCors($origin)) {
        http_response_code(204); // No Content
        exit;
    }
    qs_cors_refuse();
}

/**
 * Answer a request whose origin the CORS settings refuse, and end it: the
 * request itself (public/management/index.php) or its preflight.
 *
 * The API's one answer, built by ApiResponse like every other refusal. It
 * repeats nothing of the Origin header: what a client sent is not printed back,
 * and a header that is not valid UTF-8 could not be encoded at all. The hint
 * names the settings' file by its placeholder, the same on every installation,
 * because this answer goes out before anyone is recognized.
 */
function qs_cors_refuse(): never {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    ApiResponse::create(403, 'cors.origin_not_allowed')
        ->withMessage('Origin not allowed by CORS policy')
        ->withData(['hint' => 'Add this origin to allowed_origins in <secure>/management/config/cors.php'])
        ->send();
    exit;
}

/**
 * Send 401 Unauthorized response.
 *
 * ⚠ BUILT BY ApiResponse, not by hand, as the refusal below is: an answer
 * composed with `echo json_encode(...)` would go round `qs_scrub_path_string()`,
 * so a path that reached its message would travel out unrewritten; round the
 * envelope's own rules (a missing message is a reported 500, never a silent
 * empty string); and round `ApiResponse`'s beforeSend callback, so it could
 * never be logged whatever the logging gate said.
 *
 * The hint travels under `data`, where every command puts one: the envelope has
 * no top-level `hint`. The challenge HTTP asks a 401 to carry names the scheme
 * alone, Bearer, how a client sends a session's token: no realm, so no name of
 * the product is there to go stale.
 *
 * The record goes to the SECURITY log, not the command log: an unauthenticated
 * caller has no user and no project, so the per-project trail has no bucket for
 * it that anyone can read.
 *
 * @param string $message Error message
 * @param string|null $hint Optional hint for fixing the error
 * @param string $code Response code: 'auth.unauthorized', since there is nothing
 *                     to refresh and every refusal means sign in again; or
 *                     'auth.token_miscopied', for an agent's token copied wrongly
 *                     (qs_agent_token_miscopied())
 * @param string|null $command The command that was asked for, when the URL named
 *                    one. Unvalidated — it is what the caller typed.
 */
function sendUnauthorizedResponse(
    string $message,
    ?string $hint = null,
    string $code = 'auth.unauthorized',
    ?string $command = null
): void {
    // Required here rather than at the top of the file: AuthManagement is loaded
    // very early on several paths (the CLI sweeper, admin templates) and these
    // two helpers are the only things in it that need either dependency.
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    require_once __DIR__ . '/securityLog.php';

    qs_security_log(QS_SEC_UNAUTHENTICATED, [
        'command' => $command,
        'method'  => $_SERVER['REQUEST_METHOD'] ?? null,
        'reason'  => $code,
    ]);

    header('WWW-Authenticate: Bearer');

    $data = [];
    if ($hint) {
        $data['hint'] = $hint;
    }

    $response = ApiResponse::create(401, $code)->withMessage($message);
    if ($data !== []) {
        $response->withData($data);
    }
    $response->send();
}

/**
 * Send 403 Forbidden response (for permission denied).
 *
 * The denied command travels under `data`, like every other payload — see the
 * note on sendUnauthorizedResponse for why these are not hand-composed.
 *
 * This one is NOT logged here: it happens after the dispatcher has resolved the
 * caller and the project, so `ApiResponse`'s beforeSend callback records it, in
 * that project's own command trail, or in the `_global` bucket when no project
 * can hold it (LoggingManagement.php).
 *
 * @param string $command The command that was denied
 */
function sendForbiddenResponse(string $command): void {
    qs_forbidden_answer($command)->send();
}

/**
 * The 403 sendForbiddenResponse() sends, for what answers a command instead of ending the request.
 */
function qs_forbidden_answer(string $command): ApiResponse {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    return ApiResponse::create(403, 'auth.forbidden')
        ->withMessage('Insufficient permissions for this command')
        ->withData(['command' => $command]);
}
