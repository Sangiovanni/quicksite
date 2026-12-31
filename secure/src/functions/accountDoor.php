<?php
/**
 * The account door: /management/account/<name>, how a browser reaches the
 * user interface. What is about a person alone answers there, and is no
 * command: signing in and out, registering, the first run, a person's own
 * account, the search for somebody by their name, the people one works with.
 * `help` does not list it.
 *
 * The door is only how the request gets there. It makes the request's own
 * checks, asks the user interface who calls, and hands the operation on:
 * the implementation writes the whole answer, and the engine checks only
 * its general shape and its cookies (QuickSite\People::operation()). The
 * door knows none of the operations, and compares no name a person asks with a
 * list: refusing one an implementation does not offer is that implementation's
 * answer. Eight names the engine answers itself, from what the user
 * interface answers about the request: whoAmI, accountOptions, allowance,
 * selectProject, starProject, setPreference, disconnect and guide; operation()
 * never receives them. Three are a person's own state of the panel: the project
 * their panel edits, the projects they starred, the preferences the engine
 * declares (QS_PANEL_PREFERENCES); none of them grants anything.
 *
 * AN AGENT, a program that calls for a person (qs_caller_agent()), is told
 * who it calls for, what the installation offers, what is left and how to work
 * here (guide, agentGuide.php's text, which nobody else is answered), and ends
 * itself by disconnect. Every other name is the person's own business, one an
 * implementation adds included, and is refused to it here, before anything is
 * asked about it: operation() is never handed a request that came with one.
 *
 * THE ORDER IS FIXED, and nothing of the implementation is loaded until the
 * request's own checks have passed, so a request refused by one of them
 * answers the same on an installation whose implementation cannot be used,
 * sets no cookie and names nobody:
 *
 *   1. a POST a page of another origin sent                     403 request.cross_site
 *   2. the method: POST, or GET for whoAmI, accountOptions,
 *      allowance and guide                                      405 request.method_not_allowed
 *   3. a POST that carries fields in its address                400 request.fields_in_address
 *      a body PHP dropped                                       413 request.body_too_large
 *      a body that is neither JSON nor a form                   415 request.unsupported_media_type
 *      a value that is not UTF-8                                400 request.invalid_utf8
 *      a JSON body that is no object                            400 request.malformed_body
 *   4. the address: one name, of an operation's shape           404 account.unknown
 *   5. the user interface: its check, offers(), identify()      the crash answer
 *   6. an agent: a request a page of another origin sent, by
 *      any method                                               403 request.cross_site
 *      any name but QS_ACCOUNT_DOOR_AGENT's                     403 account.not_for_agents
 *   7. the eight names the engine answers; the two about a
 *      project, where the server closed projects/              500 server.data_folder_closed
 *   8. any other name: operation()                              the crash answer, for a wrong answer
 *
 * Every name takes POST, so that the refusal of step 1 covers every call an
 * implementation gets: a check a deployer forgot cannot be run from another
 * site's page. That refusal does not read the CORS settings: an origin they
 * allow may call commands for a person, which also need the session's token,
 * but the door is where a session's cookie is set. A script or another server
 * sends neither Origin nor Sec-Fetch-Site and passes; an operation meant for one
 * authenticates it itself.
 *
 * A POST's fields are its BODY's alone. The door knows none of an
 * implementation's fields by name, so it cannot tell a password from any other:
 * it reads none of them from an address, which a web server writes to its
 * access log, and refuses a POST that carries a query string at all rather than
 * leave a client sending one there untold.
 */

declare(strict_types=1);

require_once __DIR__ . '/userInterface.php';
require_once __DIR__ . '/requestRuntime.php';
require_once dirname(__DIR__) . '/classes/ApiResponse.php';

/** The names the engine answers that write nothing: they answer GET alone. */
const QS_ACCOUNT_DOOR_READS = ['whoAmI', 'accountOptions', 'allowance', 'guide'];

/** The names an agent is answered, and no other: a new one is the person's own until it is written here. */
const QS_ACCOUNT_DOOR_AGENT = ['whoAmI', 'accountOptions', 'allowance', 'guide', 'disconnect'];

/** The media type of a JSON body, and those of a body read as a form's fields. */
const QS_ACCOUNT_DOOR_JSON = 'application/json';
const QS_ACCOUNT_DOOR_FORMS = ['application/x-www-form-urlencoded', 'multipart/form-data'];

if (!function_exists('qs_account_door_after')) {
    /**
     * What follows `account` in a request's address when it is at the account door, `/management/account…`, or null when it is not: the address of a command, a project's marker included.
     *
     * @param list<string> $segments the address's segments, empty ones dropped
     * @return list<string>|null
     */
    function qs_account_door_after(array $segments): ?array
    {
        foreach ($segments as $index => $segment) {
            if ($segment === 'management') {
                return ($segments[$index + 1] ?? null) === 'account' ? array_slice($segments, $index + 2) : null;
            }
        }
        return null;
    }
}

if (!function_exists('qs_account_door')) {
    /**
     * Answers a request at the account door, and ends it.
     *
     * @param list<string> $after what follows `account` in the address
     */
    function qs_account_door(array $after): never
    {
        $name = $after[0] ?? '';
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $takes = in_array($name, QS_ACCOUNT_DOOR_READS, true) ? 'GET' : 'POST';

        // 1. A POST a page of another origin sent.
        if ($method === 'POST' && qs_request_cross_site()) {
            qs_account_door_answer(403, 'request.cross_site', 'This POST came from a page of another origin, and is refused.');
        }
        // 2. The method.
        if ($method !== $takes) {
            header('Allow: ' . $takes);
            qs_account_door_answer(405, 'request.method_not_allowed', 'This method is not allowed: use ' . $takes . '.');
        }
        // 3. The body, and every value sent.
        $fields = qs_account_door_fields($method);
        // 4. The address: one name, of the shape an operation's name has.
        if (count($after) !== 1 || !\QuickSite\People::isOperationName($name)) {
            qs_account_door_unknown();
        }

        // 5. Only now the user interface: its check, what it offers the request, who calls.
        qs_user_boot('api', QS_FATAL_SHAPE_ENVELOPE);
        $caller = \QuickSite\Caller::current();
        $people = $caller->people;
        // 6. An agent: what is its person's own is refused before anything is asked about it.
        if ($caller->agent !== null) {
            qs_account_door_admits_agent($name);
        }
        try {
            match ($name) {
                'whoAmI' => qs_account_door_who($caller, $fields),
                'accountOptions' => qs_account_door_options($caller, $fields),
                'allowance' => qs_account_door_allowance($caller, $fields),
                'selectProject' => qs_account_door_select($caller, $fields),
                'starProject' => qs_account_door_star($caller, $fields),
                'setPreference' => qs_account_door_prefer($caller, $fields),
                'disconnect' => qs_account_door_disconnect($caller, $fields),
                'guide' => qs_account_door_guide($caller, $fields),
                default => qs_account_door_operation($caller, $name, $fields),
            };
        } catch (\QuickSite\UserContractException | \LogicException | \RuntimeException $fault) {
            // A wrong answer, or what the implementation threw: this request alone stops.
            qs_user_crash($fault, QS_FATAL_SHAPE_ENVELOPE);
        }
        exit;
    }
}

if (!function_exists('qs_account_door_admits_agent')) {
    /**
     * Ends the request of an agent unless the door answers it: 403 for a request a page of another origin sent, and for any name but QS_ACCOUNT_DOOR_AGENT's, one nobody answers included.
     *
     * A POST of such a page was refused before anybody was asked. An agent's
     * GET is refused too, whatever the CORS settings allow: what it sends works
     * alone, with no cookie that a browser would keep to itself.
     */
    function qs_account_door_admits_agent(string $name): void
    {
        if (qs_request_cross_site()) {
            qs_account_door_answer(403, 'request.cross_site', 'This request came from a page of another origin, and is refused.');
        }
        if (!in_array($name, QS_ACCOUNT_DOOR_AGENT, true)) {
            qs_account_door_answer(403, 'account.not_for_agents', 'This is the person\'s own, and no agent does it for them.');
        }
    }
}

if (!function_exists('qs_account_door_fields')) {
    /**
     * The fields a request sent: a GET's are its query string's, a POST's are its body's alone; or the refusal of a POST that carries fields in its address, or of a body that cannot be read.
     *
     * A JSON body's values are taken as JSON holds them, an object as a
     * stdClass; a query's and a form's are text. Nothing is checked or left
     * out: their shape is the operation's to check, a field it does not
     * expect included. The refusal of fields in an address names each one
     * whose name is plain, and never what it held.
     *
     * @return array<array-key, mixed>
     */
    function qs_account_door_fields(string $method): array
    {
        $fields = $method === 'POST' ? [] : $_GET;
        if ($method === 'POST' && $_GET !== []) {
            $errors = [];
            foreach (array_keys($_GET) as $field) {
                $errors[] = ['field' => is_string($field) && preg_match('/^[A-Za-z0-9_]{1,64}\z/', $field) === 1 ? $field : '', 'code' => 'validation.in_address', 'message' => 'This field was sent in the address.'];
            }
            qs_account_door_answer(400, 'request.fields_in_address', 'A POST\'s fields are read from its body, never from the address.', [], $errors);
        }
        $utf8 = static function (mixed $value) use (&$utf8): bool {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (!$utf8((string) $key) || !$utf8($item)) {
                        return false;
                    }
                }
                return true;
            }
            return !is_string($value) || preg_match('//u', $value) === 1;
        };
        if ($method === 'POST') {
            require_once __DIR__ . '/uploadLimits.php';
            if (qs_post_body_discarded() !== null) {
                // No figure: the server's limits are not an anonymous caller's to read.
                qs_account_door_answer(413, 'request.body_too_large', 'The body is larger than this server accepts.');
            }
            $body = (string) file_get_contents('php://input');
            $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
            $hasBody = $body !== '' || $_POST !== [] || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
            if ($hasBody && $type !== QS_ACCOUNT_DOOR_JSON && !in_array($type, QS_ACCOUNT_DOOR_FORMS, true)) {
                qs_account_door_answer(415, 'request.unsupported_media_type', 'The body\'s type is not supported: send application/json, application/x-www-form-urlencoded or multipart/form-data.');
            }
            if ($hasBody && $type === QS_ACCOUNT_DOOR_JSON && $body !== '') {
                if (!$utf8($body)) {
                    qs_account_door_answer(400, 'request.invalid_utf8', 'A value of the request is not valid UTF-8.');
                }
                $decoded = json_decode($body, false, 64);
                if (!$decoded instanceof \stdClass) {
                    qs_account_door_answer(400, 'request.malformed_body', 'The body is not a JSON object.');
                }
                $fields = get_object_vars($decoded);
            } elseif ($hasBody && $type !== QS_ACCOUNT_DOOR_JSON) {
                $fields = $_POST;
            }
        }
        if (!$utf8($fields)) {
            qs_account_door_answer(400, 'request.invalid_utf8', 'A value of the request is not valid UTF-8.');
        }
        return $fields;
    }
}

if (!function_exists('qs_account_door_who')) {
    /**
     * whoAmI: who the user interface recognizes behind the request, with their display name and the seconds left before they stop being recognized; and the agent that calls for them, its id and its name, when one does. 401 for nobody.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_who(\QuickSite\Caller $caller, array $fields): never
    {
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        qs_account_door_takes([], $fields);
        qs_account_door_answer(200, 'account.recognized', 'The caller is recognized.', [
            'user_id' => $caller->userId,
            // describe() leaves out an id it does not know: no display name then.
            'display_name' => $caller->people->describe([$caller->userId])[0]['display_name'] ?? null,
            'ends_in' => $caller->endsIn,
        ] + ($caller->agent === null ? [] : ['agent' => ['id' => $caller->agent['id'], 'name' => $caller->agent['name']]]));
    }
}

if (!function_exists('qs_account_door_options')) {
    /**
     * accountOptions: what the user interface offers the request, as it answered the engine.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_options(\QuickSite\Caller $caller, array $fields): never
    {
        qs_account_door_takes([], $fields);
        qs_account_door_answer(200, 'account.options', 'What the user interface offers is listed.', $caller->offers);
    }
}

if (!function_exists('qs_account_door_allowance')) {
    /**
     * allowance: the caller's figures, as the user interface answers them: `storage`, how many bytes they may hold and what counts against it, or null while it keeps no storage; `credits`, null, no part keeping any. And for an agent, `agent`: the number of changes its person gave it, what it has spent and what is left (qs_agent_pace()). 401 for nobody.
     *
     * The projects charged to them are left out: they are what the engine
     * draws its rows from, and may name one it doesn't hold. Asking spends nothing.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_allowance(\QuickSite\Caller $caller, array $fields): never
    {
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        qs_account_door_takes([], $fields);
        $storage = $caller->people->storage($caller->userId);
        require_once __DIR__ . '/quota.php';
        qs_account_door_answer(200, 'account.allowance', 'The caller\'s allowance is listed.', [
            'storage' => $storage === null ? null : ['total' => $storage['total'], 'used' => $storage['used']],
            'credits' => null,
        ] + ($caller->agent === null ? [] : ['agent' => qs_agent_pace($caller->userId, $caller->agent)]));
    }
}

if (!function_exists('qs_account_door_project')) {
    /**
     * Ends the request unless a project is among the caller's: 403, the same whole answer whether it exists or not; or 500 where projects/ cannot be searched, since nobody's projects are found then.
     *
     * @return list<string> the caller's projects
     */
    function qs_account_door_project(string $project): array
    {
        $projects = qs_caller_projects()['projects'];
        if (in_array($project, $projects, true)) {
            return $projects;
        }
        require_once __DIR__ . '/dataFolders.php';
        if (!qs_data_folder_is_open('projects', false)) {
            qs_data_folders_refusal(['projects'])?->send();
        }
        qs_account_door_answer(403, 'account.project_not_yours', 'The project is not among the caller\'s projects.');
    }
}

if (!function_exists('qs_account_door_select')) {
    /**
     * selectProject: saves the project a person selects. 401 for nobody; 400 for fields other than `project` alone; 403 for a project not among theirs, the same whole answer whether it exists or not.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_select(\QuickSite\Caller $caller, array $fields): never
    {
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        $taken = qs_account_door_takes(['project' => 'project'], $fields);
        qs_account_door_project($taken['project']);
        $caller->people->selectProject($caller->userId, $taken['project']);
        qs_account_door_answer(200, 'account.project_selected', 'The project is selected.', ['project' => $taken['project']]);
    }
}

if (!function_exists('qs_account_door_star')) {
    /**
     * starProject: stars one of a person's projects, or takes the star back, and answers the stars they have then. 404 to anyone while the user interface keeps no stars; then as selectProject, with `starred`, a boolean.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_star(\QuickSite\Caller $caller, array $fields): never
    {
        if (!$caller->people->keepsStars()) {
            qs_account_door_unknown();
        }
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        $taken = qs_account_door_takes(['project' => 'project', 'starred' => 'boolean'], $fields);
        $projects = qs_account_door_project($taken['project']);
        $caller->people->starProject($caller->userId, $taken['project'], $taken['starred']);
        qs_account_door_answer(200, 'account.star_saved', $taken['starred'] ? 'The project is starred.' : 'The project is no longer starred.', [
            'project' => $taken['project'],
            'starred' => $taken['starred'],
            'stars' => $caller->people->stars($caller->userId, $projects),
        ]);
    }
}

if (!function_exists('qs_account_door_prefer')) {
    /**
     * setPreference: keeps one of the preferences the engine declares for a person, and answers what they chose then. 404 to anyone while the user interface keeps no preferences; 401 for nobody; 400 for fields other than `name` and `value`, a name the engine does not declare, or a value that name does not take.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_prefer(\QuickSite\Caller $caller, array $fields): never
    {
        if (!$caller->people->keepsPreferences()) {
            qs_account_door_unknown();
        }
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        $taken = qs_account_door_takes(['name' => 'word', 'value' => 'word'], $fields);
        // The engine's declaration of its preferences, beside the menus it names.
        require_once dirname(__DIR__, 2) . '/admin/functions/panelMenu.php';
        $values = QS_PANEL_PREFERENCES[$taken['name']] ?? null;
        if ($values === null || !in_array($taken['value'], $values, true)) {
            qs_account_door_answer(400, 'request.invalid_parameters', 'The parameters are not valid.', [], [$values === null
                ? ['field' => 'name', 'code' => 'validation.invalid_value', 'message' => 'No preference has this name.']
                : ['field' => 'value', 'code' => 'validation.invalid_value', 'message' => 'This preference takes no such value.']]);
        }
        $caller->people->setPreference($caller->userId, $taken['name'], $taken['value']);
        qs_account_door_answer(200, 'account.preference_saved', 'The preference is saved.', [
            'name' => $taken['name'],
            'value' => $taken['value'],
            'preferences' => $caller->people->preferences($caller->userId, QS_PANEL_PREFERENCES),
        ]);
    }
}

if (!function_exists('qs_account_door_agent_alone')) {
    /**
     * Ends the request unless an agent calls: 404 to anyone while the user interface knows no agents; 401 for nobody, an agent that ended included; 404 to a person.
     */
    function qs_account_door_agent_alone(\QuickSite\Caller $caller): void
    {
        if (!$caller->people->keepsAgentAccess()) {
            qs_account_door_unknown();
        }
        if ($caller->userId === null) {
            qs_account_door_nobody();
        }
        if ($caller->agent === null) {
            qs_account_door_unknown();
        }
    }
}

if (!function_exists('qs_account_door_guide')) {
    /**
     * guide: what the agent that calls reads to work here, filled with what is true now (agentGuide.php). To an agent alone, as disconnect; 400 for any field.
     *
     * It is said at each request and kept nowhere: what it names changes with
     * its person's own rights.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_guide(\QuickSite\Caller $caller, array $fields): never
    {
        qs_account_door_agent_alone($caller);
        qs_account_door_takes([], $fields);
        require_once __DIR__ . '/agentGuide.php';
        $guide = qs_agent_guide($caller);
        header('Cache-Control: no-store');
        qs_account_door_answer(200, 'account.guide', 'How to work here, as things are now.', $guide);
    }
}

if (!function_exists('qs_account_door_disconnect')) {
    /**
     * disconnect: the agent that calls ends itself; its next request is nobody's. To an agent alone (qs_account_door_agent_alone()): a person ends an agent of theirs by an operation of the implementation's; 400 for any field.
     *
     * The user interface is handed the two ids it answered for this very
     * request, and nothing the client sent: an agent can name no other.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_disconnect(\QuickSite\Caller $caller, array $fields): never
    {
        qs_account_door_agent_alone($caller);
        qs_account_door_takes([], $fields);
        $caller->people->disconnectAgent($caller->userId, $caller->agent['id']);
        require_once __DIR__ . '/quota.php';
        qs_rate_agent_end($caller->userId, $caller->agent['id']);
        qs_account_door_answer(200, 'account.agent_disconnected', 'The agent is disconnected: nothing it sends from now on is recognized.');
    }
}

if (!function_exists('qs_account_door_operation')) {
    /**
     * Any other name: what the user interface answers the operation, once checked, with the cookies it asks for, Retry-After from its retry_after, and the challenge HTTP requires with a 401. An implementation with no operation at all answers as for a name nobody answers.
     *
     * Where the installation declares its hosts, an answer that takes back
     * a cookie of somebody the engine had recognized, or puts another value
     * in it, ends their passes to the previews too (previewPass.php): it is
     * how a sign-out and a password change, of any name, are told here,
     * since the door knows none of the operations. The same value sent
     * again, for a longer time, ends nothing. One that fails half way may
     * have ended their session already, and says nothing of it: it ends
     * their passes too, and is then the fault it is. A pass ended for
     * nothing is taken again, unseen.
     *
     * @param array<array-key, mixed> $fields
     */
    function qs_account_door_operation(\QuickSite\Caller $caller, string $name, #[\SensitiveParameter] array $fields): never
    {
        // identify()'s cookies went out as the user interface was asked: the operation's follow them.
        $sent = count($caller->people->cookies($caller->userRequest));
        try {
            $answer = $caller->people->operation($name, $fields, $caller->userId, $caller->userRequest);
        } catch (\Throwable $fault) {
            qs_account_door_ends_previews($caller);
            throw $fault;
        }
        if ($answer === null) {
            qs_account_door_unknown();
        }
        $asked = qs_user_cookies_send($caller, $sent);
        $held = $caller->userRequest->cookies;
        $gone = array_filter($asked, static fn (array $cookie): bool => $cookie['max_age'] === 0 || (isset($held[$cookie['name']]) && $held[$cookie['name']] !== $cookie['value']));
        if ($gone !== []) {
            qs_account_door_ends_previews($caller);
        }
        if (isset($answer['retry_after'])) {
            header('Retry-After: ' . $answer['retry_after']);
        }
        qs_account_door_answer($answer['status'], $answer['code'], $answer['message'], $answer['data'] ?? [], $answer['errors'] ?? []);
    }
}

if (!function_exists('qs_account_door_ends_previews')) {
    /** End the passes to the previews of somebody the engine had recognized, where the installation declares its hosts (previewPass.php). */
    function qs_account_door_ends_previews(\QuickSite\Caller $caller): void
    {
        if ($caller->userId !== null && qs_hosts() !== null) {
            require_once __DIR__ . '/previewPass.php';
            qs_passes_end($caller->userId);
        }
    }
}

if (!function_exists('qs_account_door_takes')) {
    /**
     * The fields one of the names the engine answers takes, once they fit, or the 400 that says which do not: one missing, one of another shape, and any other field with them. An error names a field, never what it held.
     *
     * A field that came as text, from the query string or a form, is read
     * as a command's parameter is: "true" and "false" are a boolean where
     * one is taken.
     *
     * @param array<string, string> $takes each field with its kind: project, a project's id as the contract shapes one; boolean; or word, 1 to 64 letters, digits, underscores and hyphens
     * @param array<array-key, mixed> $fields
     * @return array<string, mixed>
     */
    function qs_account_door_takes(array $takes, array $fields): array
    {
        $taken = [];
        $errors = [];
        foreach ($takes as $field => $kind) {
            $value = $fields[$field] ?? null;
            if ($kind === 'boolean' && is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
                $value = strtolower($value) === 'true';
            }
            $fits = match ($kind) {
                'boolean' => is_bool($value),
                'word' => is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $value) === 1,
                default => is_string($value) && preg_match('/' . \QuickSite\People::PROJECT_ID . '/', $value) === 1,
            };
            if (!array_key_exists($field, $fields)) {
                $errors[] = ['field' => $field, 'code' => 'validation.required', 'message' => 'This field is required.'];
            } elseif (!$fits) {
                $errors[] = ['field' => $field, 'code' => 'validation.type', 'message' => match ($kind) {
                    'boolean' => 'This field is true or false.',
                    'word' => 'This field is a word: 1 to 64 letters, digits, underscores and hyphens.',
                    default => 'This field is a project\'s id.',
                }];
            } else {
                $taken[$field] = $value;
            }
        }
        foreach (array_keys($fields) as $field) {
            if (!is_string($field) || !isset($takes[$field])) {
                // The field's own name came from the client: an error names it only when it is a plain name.
                $errors[] = ['field' => is_string($field) && preg_match('/^[A-Za-z0-9_]{1,64}\z/', $field) === 1 ? $field : '', 'code' => 'validation.unexpected', 'message' => 'This name takes no such field.'];
            }
        }
        if ($errors !== []) {
            qs_account_door_answer(400, 'request.invalid_parameters', 'The parameters are not valid.', [], $errors);
        }
        return $taken;
    }
}

if (!function_exists('qs_account_door_nobody')) {
    /**
     * The answer to nobody recognized, at a name the engine answers only for someone; one of its own where the request sent an agent's token copied wrongly.
     */
    function qs_account_door_nobody(): never
    {
        if (qs_agent_token_miscopied()) {
            qs_account_door_answer(401, ...QS_AGENT_TOKEN_MISCOPIED);
        }
        qs_account_door_answer(401, 'access.not_recognized', 'This operation answers only someone the user interface recognizes.');
    }
}

if (!function_exists('qs_account_door_unknown')) {
    /**
     * The answer to an address that names no operation the door can hand on.
     */
    function qs_account_door_unknown(): never
    {
        qs_account_door_answer(404, 'account.unknown', 'No operation answers at this address.');
    }
}

if (!function_exists('qs_account_door_answer')) {
    /**
     * Sends an answer of the door, in the shape of every answer of the API, and ends the request. A 401 carries the challenge HTTP requires: it names Bearer, how a client sends a session's token.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, string>> $errors
     */
    function qs_account_door_answer(int $status, string $code, string $message, array $data = [], array $errors = []): never
    {
        if ($status === 401) {
            header('WWW-Authenticate: Bearer');
        }
        $response = ApiResponse::create($status, $code)->withMessage($message);
        if ($data !== []) {
            $response->withData($data);
        }
        if ($errors !== []) {
            $response->withErrors($errors);
        }
        $response->send();
        exit;
    }
}
