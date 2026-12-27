<?php
/**
 * The member commands: what each takes, and the one way they are answered.
 *
 * Who belongs to a project, with which role, who may change it and what
 * somebody is told of it are the user interface's (QuickSite\UserMemberships).
 * A member command decides none of it: it is a name, the fields it takes, and
 * one call of qs_member_verb(), which checks the fields and hands them on.
 *
 * Some are a project's: they run in the project their address names, for
 * somebody allowed them there. The others are a person's own, about their own
 * memberships, and open to anybody signed in: whoever answers an invitation or
 * asks to join belongs to no project yet, so none is named in the address. The
 * project they are about is a field, and the caller is who they act for.
 *
 * QS_MEMBER_VERBS is read in five places, so that no list is kept twice: by
 * that call; by the one access check, which allows none of them to an agent
 * (AuthManagement.php); by the data folders, which count none as writing in its
 * project's folder (dataFolders.php); by the command log, which records that a
 * note was sent and never what it held (LoggingManagement.php); and by the panel,
 * which offers none of these commands where the user interface keeps no members
 * (AdminRouter.php).
 *
 * NO AGENT RUNS ONE. Who belongs to a project is decided by people, each by
 * their own word, and membership() is handed a user id alone: it would act with
 * the whole weight of the person the agent calls for. So the engine refuses an
 * agent itself, whatever the user interface answers of it.
 *
 * deleteProject hands its own name to the user interface too, with the
 * project's name, before the project goes (deleteProject.php). It is not
 * listed: its fields are its own, and its answer is not the user interface's.
 *
 * The table needs nothing of init.php.
 */

declare(strict_types=1);

if (!defined('QS_MEMBER_VERBS')) {
    /**
     * Each member command: its scope, `project` or `global` as its category says (categories.php), a global one being a person's own; and the fields it takes, each with its kind and whether it is required.
     *
     *   user_id   a person's id, as the contract shapes one; the white space around it dropped
     *   project   a project's id, as somebody types one: the white space around it dropped, and the `#` it is shown with
     *   word      one line of text, the white space around it dropped: a role, a policy, a notice
     *   note      text a person wrote, handed on as it was typed
     *   boolean   true or false, or either as text, as a form and an address carry them
     *   number    a whole number from 0, or its digits as text
     *
     * An empty text counts as a field that was not sent, but for an optional
     * word, which is handed on empty: what an empty role means is not the
     * engine's to say.
     */
    define('QS_MEMBER_VERBS', [
        'listMembers' => ['project', ['start' => ['number', false], 'limit' => ['number', false]]],
        'getProjectRoster' => ['project', ['start' => ['number', false], 'limit' => ['number', false]]],
        'inviteMember' => ['project', ['user_id' => ['user_id', true], 'role' => ['word', true], 'note' => ['note', false]]],
        'cancelInvitation' => ['project', ['user_id' => ['user_id', true]]],
        'changeMemberRole' => ['project', ['user_id' => ['user_id', true], 'role' => ['word', true]]],
        'removeMember' => ['project', ['user_id' => ['user_id', true], 'note' => ['note', false]]],
        'transferOwnership' => ['project', ['user_id' => ['user_id', true], 'confirm' => ['boolean', false], 'old_owner_role' => ['word', false]]],
        'proposeMember' => ['project', ['user_id' => ['user_id', true], 'role' => ['word', true], 'note' => ['note', true]]],
        'approveJoinRequest' => ['project', ['user_id' => ['user_id', true], 'role' => ['word', false]]],
        'denyJoinRequest' => ['project', ['user_id' => ['user_id', true], 'note' => ['note', true]]],
        'setJoinPolicy' => ['project', ['policy' => ['word', true]]],

        'listMyMemberships' => ['global', ['start' => ['number', false], 'limit' => ['number', false]]],
        'listMyInvitations' => ['global', ['start' => ['number', false], 'limit' => ['number', false]]],
        'listMyProposals' => ['global', ['start' => ['number', false], 'limit' => ['number', false]]],
        'acceptInvitation' => ['global', ['project' => ['project', true]]],
        'declineInvitation' => ['global', ['project' => ['project', true]]],
        'leaveProject' => ['global', ['project' => ['project', true]]],
        'requestToJoin' => ['global', ['project' => ['project', true], 'note' => ['note', true]]],
        'withdrawRequest' => ['global', ['project' => ['project', true], 'user_id' => ['user_id', false]]],
        'dismissNotice' => ['global', ['project' => ['project', true], 'notice' => ['word', false], 'user_id' => ['user_id', false]]],
    ]);
}

if (!function_exists('qs_keeps_members')) {
    /**
     * Whether the installation's user interface keeps who belongs to a project: whether it implements QuickSite\UserMemberships. Without it every member command is refused, and the panel offers none.
     */
    function qs_keeps_members(): bool
    {
        require_once __DIR__ . '/userInterface.php';
        return qs_user_ask(static fn (\QuickSite\People $people): bool => $people->keepsMemberships());
    }
}

if (!function_exists('qs_member_verb')) {
    /**
     * Answers a member command: checks its fields, hands them to the user interface with the caller and, for a project's, the project and its name, and returns what it answers as the command's own answer.
     *
     * In this order: 403 for an agent, 404 when the user interface keeps no
     * members, whatever was sent; 400 for a project's command that names no
     * project and 401 for nobody. The dispatcher refuses an agent, an address
     * with no project and nobody before a command runs, and a caller inside the
     * engine could still meet these three; 400 for the fields
     * that are missing or not of their kind, all of them named. Then the user
     * interface decides, and every other refusal is its own. A wrong answer
     * of it ends the request on the crash answer, as to any question put to it.
     *
     * Whether the caller may run the command in the project is not asked here:
     * the dispatcher asked, before the command ran. Nor is whether a project
     * named in a field exists: a person's own command is told of any id of a
     * project's shape, and what it answers of one that isn't there is the user
     * interface's to say, so that nobody learns from it which ids are projects.
     *
     * @param string $name one of QS_MEMBER_VERBS
     * @param array<array-key, mixed> $parameters what the request sent; a parameter the command does not take is ignored
     * @param string|null $project the project the caller was allowed the command in; not read for a person's own command
     */
    function qs_member_verb(string $name, array $parameters, ?string $project = null): ApiResponse
    {
        require_once __DIR__ . '/../classes/ApiResponse.php';
        require_once __DIR__ . '/projectIdentity.php';
        require_once __DIR__ . '/userInterface.php';
        if (qs_caller_agent() !== null) {
            require_once __DIR__ . '/AuthManagement.php';
            return qs_forbidden_answer($name);
        }
        if (!qs_keeps_members()) {
            return ApiResponse::create(404, 'memberships.not_kept')
                ->withMessage('This installation keeps no memberships.');
        }
        [$scope, $takes] = QS_MEMBER_VERBS[$name];
        $project = $scope === 'project' ? $project : null;
        if ($scope === 'project' && ($project === null || $project === '')) {
            return ApiResponse::create(400, 'project.required')
                ->withMessage('This command is project-scoped. Target a project with /management/p/<projectId>/' . $name);
        }
        $callerId = qs_caller_id();
        if ($callerId === null) {
            return ApiResponse::create(401, 'auth.required')
                ->withMessage('Authentication required');
        }
        [$fields, $errors] = qs_member_verb_fields($takes, $parameters);
        if ($errors !== []) {
            return qs_member_verb_refused($takes, $errors);
        }

        if ($project !== null) {
            $fields['project_name'] = qs_project_display_name($project);
        }
        $answer = qs_user_ask(static fn (\QuickSite\People $people): ?array => $people->membership($name, $fields, $callerId, $project));
        if (isset($answer['retry_after']) && !headers_sent()) {
            header('Retry-After: ' . $answer['retry_after']);
        }
        $response = ApiResponse::create($answer['status'], $answer['code'])->withMessage($answer['message']);
        if (($answer['data'] ?? []) !== []) {
            $response->withData($answer['data']);
        }
        if (($answer['errors'] ?? []) !== []) {
            $response->withErrors($answer['errors']);
        }
        return $response;
    }
}

if (!function_exists('qs_member_verb_fields')) {
    /**
     * Reads the fields a member command takes: those that fit, by their names, and what is wrong with the others.
     *
     * @param array<string, array{0: string, 1: bool}> $takes each field with its kind and whether it is required
     * @param array<array-key, mixed> $parameters
     * @return array{0: array<string, string|bool|int>, 1: list<array{field: string, reason: string}>}
     */
    function qs_member_verb_fields(array $takes, array $parameters): array
    {
        $fields = [];
        $errors = [];
        foreach ($takes as $field => [$kind, $required]) {
            $value = $parameters[$field] ?? null;
            // A number JSON sent where a text is taken: an id or a name of digits alone.
            if (is_int($value) && in_array($kind, ['user_id', 'word'], true)) {
                $value = (string) $value;
            }
            if (is_string($value) && $kind !== 'note') {
                $value = $kind === 'project' ? qs_project_id_from_input($value) : trim($value);
            }
            $empty = $value === null || (is_string($value) && trim($value) === '');
            if ($empty && ($required || $value === null || $kind !== 'word')) {
                if ($required) {
                    $errors[] = ['field' => $field, 'reason' => 'missing'];
                }
                continue;
            }
            $read = match ($kind) {
                'boolean' => is_bool($value) || is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null,
                'number' => is_int($value) && $value >= 0 ? $value : (is_string($value) && preg_match('/^[0-9]{1,9}\z/', $value) === 1 ? (int) $value : null),
                'user_id' => \QuickSite\People::isUserId($value) ? $value : null,
                'project' => is_string($value) && is_valid_project_name($value) ? $value : null,
                'word' => is_string($value) && preg_match('/\p{Cc}/u', $value) === 0 ? $value : null,
                'note' => is_string($value) && preg_match('//u', $value) === 1 ? $value : null,
            };
            if ($read === null) {
                $errors[] = ['field' => $field, 'reason' => is_scalar($value) && !is_float($value) ? 'invalid_format' : 'invalid_type'];
                continue;
            }
            $fields[$field] = $read;
        }
        return [$fields, $errors];
    }
}

if (!function_exists('qs_member_verb_refused')) {
    /**
     * The 400 of a member command whose fields do not fit: `validation.missing_field` when one that is required is missing, `validation.invalid_format` otherwise, each field that does not fit in its errors and never what it held.
     *
     * @param array<string, array{0: string, 1: bool}> $takes
     * @param list<array{field: string, reason: string}> $errors
     */
    function qs_member_verb_refused(array $takes, array $errors): ApiResponse
    {
        if (in_array('missing', array_column($errors, 'reason'), true)) {
            $required = array_keys(array_filter($takes, static fn (array $field): bool => $field[1]));
            $last = array_pop($required);
            return ApiResponse::create(400, 'validation.missing_field')
                ->withMessage($required === [] ? $last . ' is required' : implode(', ', $required) . ' and ' . $last . ' are required')
                ->withErrors($errors);
        }
        $kinds = ['user_id' => 'a user id', 'project' => 'a project\'s id', 'word' => 'one line of text', 'note' => 'text', 'boolean' => 'true or false', 'number' => 'a whole number'];
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage(implode('; ', array_map(static fn (array $error): string => $error['field'] . ' must be ' . $kinds[$takes[$error['field']][0]], $errors)))
            ->withErrors($errors);
    }
}

if (!function_exists('qs_member_verb_logged')) {
    /**
     * What the command log keeps of a member command's parameters, in a body or in a query string: each field the command takes, but a note, which is what a person wrote to another; a note is recorded as sent and never as what it held, and so is anything under a name the command does not take, its name with it: a note may have been typed there by mistake, and an `&` in one typed in an address makes a name of the words that follow. Any other command's are returned as they are.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    function qs_member_verb_logged(string $command, array $values): array
    {
        $takes = QS_MEMBER_VERBS[$command][1] ?? null;
        if ($takes === null) {
            return $values;
        }
        $kept = [];
        foreach ($values as $name => $value) {
            $kind = $takes[$name][0] ?? null;
            $kept[$kind === null ? '[redacted]' : $name] = $kind === null || $kind === 'note' ? '[redacted]' : $value;
        }
        return $kept;
    }
}
