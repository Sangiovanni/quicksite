<?php
/**
 * What the example answers at the account door: each operation's fields, who
 * may call it, and what each refusal answers.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\Schema;
use QuickSite\UserAccess;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;

/**
 * Turns a call at the account door into the example's answer: the names it knows, each with the fields it takes and whether it needs someone signed in; then the operation's own work, done by AccountsAndSessions, and by AgentOperations for the ten about a person's agents; then the answer the door sends, a refusal's bound or wait as its data.
 *
 * In one order: a name it doesn't know, 404; nobody, where someone is
 * needed, 401; fields that don't fit, 400, its errors naming each field and
 * never what it held, a field it doesn't take refused as such; a name
 * offers() doesn't list, 403, and for the first run's two, once the first
 * run is over, 409; then the operation.
 *
 * No refusal quotes what a field held; a person's own list of
 * contacts is answered as they wrote it. The username is in one answer
 * only, the 201 that creates its account; the token in signIn's 200 alone;
 * a cookie's value in no answer's data. So for an agent: its connection code
 * is in the 201 that makes it, what proves that the same program asks again in
 * the 202 to its first request, and its token in the one 200 that gives it.
 */
final class AccountAnswers
{
    /**
     * Each operation: the fields it takes, each with its fewest and most and its kind; and whether it answers only someone signed in.
     *
     * The kinds, whose fewest and most are characters but where it is said:
     *
     *   text      free text (a password)
     *   line      no control character
     *   person    a user id as the contract shapes one, the white space typed around it dropped
     *   value     one that was given to be copied, the white space around it dropped; null when it may be left out, its fewest being 0, and is
     *   digits    that many digits, the spaces they are shown with dropped
     *   projects  a list of projects' ids, its fewest and most how many; empty when it may be left out, and is
     *   whole     a whole number, from the first figure to the second
     *   boolean   true or false; false when it is left out
     *
     * A password takes any text up to 4096 characters here: the rules of a
     * password to make are the operation's own, with their own refusals, and
     * a password made before a rule changed must still sign in.
     */
    private const OPERATIONS = [
        'signIn' => ['fields' => ['login' => [1, 255, 'line'], 'password' => [1, 4096, 'text']], 'someone' => false],
        'signOut' => ['fields' => [], 'someone' => true],
        'signOutEverywhere' => ['fields' => [], 'someone' => true],
        'register' => ['fields' => ['display_name' => [1, 400, 'line'], 'password' => [1, 4096, 'text']], 'someone' => false],
        'setupKey' => ['fields' => [], 'someone' => false],
        'firstRun' => ['fields' => ['key' => [1, 512, 'line'], 'display_name' => [1, 400, 'line'], 'password' => [1, 4096, 'text']], 'someone' => false],
        'listSessions' => ['fields' => [], 'someone' => true],
        'changePassword' => ['fields' => ['current_password' => [1, 4096, 'text'], 'new_password' => [1, 4096, 'text']], 'someone' => true],
        'deleteAccount' => ['fields' => ['password' => [1, 4096, 'text'], 'login' => [1, 255, 'line'], 'delete_projects' => [0, PHP_INT_MAX, 'projects']], 'someone' => true],
        'findPeople' => ['fields' => ['display_name' => [1, 400, 'line']], 'someone' => true],
        'listContacts' => ['fields' => [], 'someone' => true],
        'addContact' => ['fields' => ['user_id' => [1, 400, 'person'], 'display_name' => [1, 400, 'line']], 'someone' => true],
        'removeContact' => ['fields' => ['user_id' => [1, 400, 'person']], 'someone' => true],
        'listAgentTokens' => ['fields' => [], 'someone' => true],
        'createAgentToken' => ['fields' => ['name' => [1, 400, 'line'], 'role' => [1, 64, 'line'], 'projects' => [1, AgentTokens::PROJECTS_MOST, 'projects'], 'idle_minutes' => [0, PHP_INT_MAX, 'whole'], 'changes' => [0, PHP_INT_MAX, 'whole'], 'same_address' => [0, 0, 'boolean']], 'someone' => true],
        'connectAgent' => ['fields' => ['code' => [1, 400, 'value'], 'request' => [0, 400, 'value']], 'someone' => false],
        'confirmAgent' => ['fields' => ['id' => [1, 64, 'line'], 'number' => [6, 6, 'digits']], 'someone' => true],
        'refuseAgent' => ['fields' => ['id' => [1, 64, 'line']], 'someone' => true],
        'revokeAgentToken' => ['fields' => ['id' => [1, 64, 'line']], 'someone' => true],
        'reconnectAgentToken' => ['fields' => ['id' => [1, 64, 'line']], 'someone' => true],
        'removeAgentToken' => ['fields' => ['id' => [1, 64, 'line']], 'someone' => true],
        'setAgentBudget' => ['fields' => ['id' => [1, 64, 'line'], 'changes' => [0, PHP_INT_MAX, 'whole']], 'someone' => true],
        'setAgentDefaults' => ['fields' => ['idle_minutes' => [0, PHP_INT_MAX, 'whole'], 'changes' => [0, PHP_INT_MAX, 'whole']], 'someone' => true],
    ];

    /** The first run's two names: offered by first_run, listed nowhere. */
    private const FIRST_RUN = ['setupKey', 'firstRun'];

    /**
     * Returns the example's whole answer to a call at the account door.
     *
     * @param array<array-key, mixed> $fields what the request sent, unchecked
     * @return array<string, mixed>
     */
    public static function answer(AccountsAndSessions $part, string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $operation = self::OPERATIONS[$name] ?? null;
        if ($operation === null) {
            return self::said(404, 'account.unknown', 'No operation answers at this address.');
        }
        if ($operation['someone'] && $userId === null) {
            return self::said(401, 'access.not_recognized', 'This operation answers only someone signed in.');
        }
        [$taken, $errors] = self::fields($operation['fields'], $fields);
        if ($errors !== []) {
            return self::said(400, 'request.invalid_parameters', 'The fields are not valid.', errors: $errors);
        }
        $offers = $part->offers($request);
        if (in_array($name, self::FIRST_RUN, true)) {
            if (!$offers['first_run']) {
                return self::said(409, 'account.first_run_over', 'The first account already exists.');
            }
        } elseif (!in_array($name, $offers['operations'], true)) {
            return self::said(403, 'account.not_offered', 'This operation is not offered here.');
        }

        return match ($name) {
            'signIn' => self::signedIn($part->signIn($taken['login'], $taken['password'], $request)),
            'signOut' => self::said(200, 'account.signed_out', 'Signed out.', cookies: $part->signOut((string) $userId, $request)),
            'signOutEverywhere' => self::said(200, 'account.signed_out_everywhere', 'Signed out everywhere.', cookies: $part->signOutEverywhere((string) $userId, $request)),
            'register' => self::made($part->register($taken['display_name'], $taken['password'], $request), 'account.registered'),
            'setupKey' => self::keyPlace($part->setupKey()),
            'firstRun' => self::made($part->firstRun($taken['key'], $taken['display_name'], $taken['password'], $request), 'account.created'),
            'listSessions' => self::said(200, 'account.sessions', 'The sessions of this account.', ['sessions' => $part->sessions((string) $userId, $request)]),
            'changePassword' => self::passwordChanged($part->changePassword((string) $userId, $taken['current_password'], $taken['new_password'], $request)),
            'deleteAccount' => self::deleted($part->deleteAccount((string) $userId, $taken['password'], $taken['login'], $request, $taken['delete_projects'])),
            'findPeople' => self::found($part->findPeople((string) $userId, $taken['display_name'])),
            'listContacts' => self::contacts($part->contacts((string) $userId), 'account.contacts', 'The people this account keeps.'),
            'addContact' => self::contactAdded($part->addContact((string) $userId, $taken['user_id'], $taken['display_name'])),
            'removeContact' => self::contacts($part->removeContact((string) $userId, $taken['user_id']), 'account.contact_removed', 'This person is not among the people this account keeps.'),
            'listAgentTokens' => self::agents($part->agents()->listed((string) $userId, $request), 'account.agents', 'The agents of this account.'),
            'createAgentToken' => self::agentCode($part->agents()->create((string) $userId, $taken['name'], $taken['role'], $taken['projects'], $taken['idle_minutes'], $taken['changes'], $taken['same_address'], $request)),
            'connectAgent' => self::agentConnecting($part->agents()->connect($taken['code'], $taken['request'], $request)),
            'confirmAgent' => self::agents($part->agents()->confirm((string) $userId, $taken['id'], $taken['number'], $request), 'account.agent_confirmed', 'The request is confirmed: the program is given its token when it next asks.'),
            'refuseAgent' => self::agents($part->agents()->refuse((string) $userId, $taken['id'], $request), 'account.agent_request_refused', 'The request is refused, and no token of this agent lives.'),
            'revokeAgentToken' => self::agents($part->agents()->end((string) $userId, $taken['id'], $request), 'account.agent_ended', 'The agent is disconnected: nothing it sends from now on is recognized.'),
            'reconnectAgentToken' => self::agentCode($part->agents()->reconnect((string) $userId, $taken['id'], $request)),
            'removeAgentToken' => self::agents($part->agents()->remove((string) $userId, $taken['id'], $request), 'account.agent_removed', 'The agent is no longer in this list. What it did stays in the history of its projects.'),
            'setAgentBudget' => self::agents($part->agents()->setChanges((string) $userId, $taken['id'], $taken['changes'], $request), 'account.agent_changes_set', 'The number of changes is set, from the agent\'s next request.'),
            'setAgentDefaults' => self::agents($part->agents()->setDefaults((string) $userId, $taken['idle_minutes'], $taken['changes'], $request), 'account.agent_defaults_set', 'What the form of a new agent starts from is kept.'),
        };
    }

    /**
     * Returns the fields an operation takes, each as its kind reads it, with the errors of those that don't fit, and of a field the operation doesn't take.
     *
     * @param array<string, array{0: int, 1: int, 2: string}> $takes
     * @param array<array-key, mixed> $fields
     * @return array{0: array<string, string|list<string>|int|bool|null>, 1: list<array{field: string, code: string, message: string}>}
     */
    private static function fields(array $takes, #[\SensitiveParameter] array $fields): array
    {
        $taken = [];
        $errors = [];
        foreach ($takes as $field => [$fewest, $most, $kind]) {
            $value = $fields[$field] ?? null;
            if ($kind === 'value' && $value === null && array_key_exists($field, $fields)) {
                // Sent, and null: as one sent empty, a value that was lost on the way.
                $value = '';
            }
            $read = match ($kind) {
                'projects' => self::projects($value, $fewest, $most),
                'whole' => self::whole($value, $fewest, $most),
                'boolean' => self::boolean($value),
                default => self::text($value, $fewest, $most, $kind),
            };
            if (isset($read['code'])) {
                $errors[] = self::error($field, $read['code'], $read['message']);
            } else {
                $taken[$field] = $read['value'];
            }
        }
        foreach (array_keys($fields) as $field) {
            if (!is_string($field) || !isset($takes[$field])) {
                // The field's own name came from the client: an error names it only when it is a plain name.
                $errors[] = self::error(is_string($field) && preg_match('/^[A-Za-z0-9_]{1,64}\z/', $field) === 1 ? $field : '', 'validation.unexpected', 'This operation takes no such field.');
            }
        }
        return [$taken, $errors];
    }

    /**
     * Reads a field that is text, of the kind given: one missing, one that is no text, one too short or too long, a line holding a control character and a person's that is no user id don't fit.
     *
     * @return array{value: string|null}|array{code: string, message: string}
     */
    private static function text(#[\SensitiveParameter] mixed $value, int $fewest, int $most, string $kind): array
    {
        $required = ['code' => 'validation.required', 'message' => 'This field is required.'];
        if ($value === null) {
            return $kind === 'value' && $fewest === 0 ? ['value' => null] : $required;
        }
        if (!is_string($value)) {
            return ['code' => 'validation.type', 'message' => 'This field is text.'];
        }
        if ($kind === 'digits') {
            $value = (string) preg_replace('/[\p{Z}\s]+/u', '', $value);
            return preg_match('/^[0-9]{' . $fewest . ',' . $most . '}\z/', $value) === 1 ? ['value' => $value] : ['code' => 'validation.format', 'message' => 'This field is ' . $most . ' digits.'];
        }
        if ($kind === 'value') {
            $value = (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value);
            if ($value === '') {
                // Sent, and empty: a value that was lost on the way, never one that was left out.
                return $required;
            }
        }
        $length = (int) preg_match_all('/./su', $value);
        if ($length < $fewest || $length > $most) {
            return $length < $fewest ? $required : ['code' => 'validation.too_long', 'message' => 'This field is too long.'];
        }
        if ($kind === 'line' && preg_match('/\p{Cc}/u', $value) === 1) {
            return ['code' => 'validation.characters', 'message' => 'This field holds a character it cannot hold.'];
        }
        if ($kind === 'person') {
            // An id's own shape is all that is checked: whether it is an account's is never said.
            $value = trim($value);
            if ((new Schema(UserRecognition::USER_ID, 'a user id'))->check($value) !== []) {
                return $value === '' ? $required : ['code' => 'validation.format', 'message' => 'This field is a user id.'];
            }
        }
        return ['value' => $value];
    }

    /**
     * Reads a field that is a list of projects' ids: one left out is an empty list, and one that isn't a list, that holds what is no project's id, or that names too few or too many doesn't fit.
     *
     * @return array{value: list<string>}|array{code: string, message: string}
     */
    private static function projects(mixed $value, int $fewest, int $most): array
    {
        $value ??= [];
        // Texts and nothing else before the shape is asked: an object the client sent is one of PHP's here, which no shape takes.
        $texts = is_array($value) ? array_filter($value, is_string(...)) : null;
        if ($texts !== $value || (new Schema(['type' => 'array', 'items' => UserAccess::PROJECT], 'a list of projects'))->check($texts) !== []) {
            return ['code' => 'validation.format', 'message' => 'This field is a list of projects\' ids.'];
        }
        return match (true) {
            count($texts) < $fewest => ['code' => 'validation.required', 'message' => 'This field names one project at least.'],
            count($texts) > $most => ['code' => 'validation.too_long', 'message' => 'This field names ' . $most . ' projects at most.'],
            default => ['value' => array_values($texts)],
        };
    }

    /**
     * Reads a field that is a whole number: one missing, one that isn't a whole number and one out of its range don't fit. A form sends it as text, its digits.
     *
     * @return array{value: int}|array{code: string, message: string}
     */
    private static function whole(mixed $value, int $least, int $greatest): array
    {
        if (is_string($value) && preg_match('/^[0-9]{1,15}\z/', $value) === 1) {
            $value = (int) $value;
        }
        return match (true) {
            $value === null => ['code' => 'validation.required', 'message' => 'This field is required.'],
            !is_int($value) => ['code' => 'validation.type', 'message' => 'This field is a whole number.'],
            $value < $least || $value > $greatest => ['code' => 'validation.invalid_value', 'message' => 'This field is a whole number from ' . $least . '.'],
            default => ['value' => $value],
        };
    }

    /**
     * Reads a field that is true or false: false when it is left out, and what is neither doesn't fit. A form sends it as text, as the door's own names take it.
     *
     * @return array{value: bool}|array{code: string, message: string}
     */
    private static function boolean(mixed $value): array
    {
        if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
            $value = strtolower($value) === 'true';
        }
        return is_bool($value ?? false) ? ['value' => $value ?? false] : ['code' => 'validation.type', 'message' => 'This field is true or false.'];
    }

    /**
     * Returns signIn's answer: the account's user id and the session's token, with the session's cookie; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function signedIn(#[\SensitiveParameter] array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The username or the password is wrong.', 401, 'account.sign_in_refused')
            : self::said(200, 'account.signed_in', 'Signed in.', ['user_id' => $result['user_id'], 'token' => $result['token']], cookies: [$result['cookie']]);
    }

    /**
     * Returns the answer to an account made, by registering or by the first run: its user id and its username, in this answer alone; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function made(#[\SensitiveParameter] array $result, string $code): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The account could not be created.')
            : self::said(201, $code, 'The account is created. Its username is in this answer, and nowhere else.', ['user_id' => $result['user_id'], 'login' => $result['login']]);
    }

    /**
     * Returns setupKey's answer: where the key's file is, counted from the secure folder; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function keyPlace(array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The setup key could not be made.')
            : self::said(200, 'account.setup_key_written', 'The setup key is in the file named, in the secure folder.', ['file' => $result['file']]);
    }

    /**
     * Returns changePassword's answer, with the session's cookie under its new id, or the cookie cleared when the session could not be kept; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function passwordChanged(#[\SensitiveParameter] array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The current password is wrong.')
            : self::said(200, 'account.password_changed', 'The password is changed. Every other session of this account is ended.', cookies: $result['cookies']);
    }

    /**
     * Returns deleteAccount's answer, the cookie cleared, with the projects deleted with the account when there were some; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function deleted(#[\SensitiveParameter] array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The password or the username is wrong.')
            : self::said(200, 'account.deleted', 'The account is deleted.', array_intersect_key($result, ['deleted_projects' => 1]), cookies: $result['cookies']);
    }

    /**
     * Returns findPeople's answer: each account that bears the name, its user id and its name, none being an answer too; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function found(array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The search could not be made.')
            : self::said(200, 'account.people', 'The accounts that bear this name.', ['matches' => $result['matches'], 'count' => count($result['matches'])]);
    }

    /**
     * Returns a person's own list of contacts as listContacts, addContact and removeContact answer it: the list as it is then, how many it holds, and how many it may.
     *
     * @param list<array{user_id: string, name: string, added: string}> $contacts
     * @return array<string, mixed>
     */
    private static function contacts(array $contacts, string $code, string $message): array
    {
        return self::said(200, $code, $message, ['contacts' => $contacts, 'count' => count($contacts), 'max' => Contacts::MOST]);
    }

    /**
     * Returns addContact's answer, or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function contactAdded(array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'This person could not be kept.')
            : self::contacts($result['contacts'], 'account.contact_added', 'This person is among the people this account keeps.');
    }

    /**
     * Returns the answer of an operation about a person's agents: the list as it is then; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function agents(array $result, string $code, string $message): array
    {
        return isset($result['refused']) ? self::refused($result, 'This could not be done.') : self::said(200, $code, $message, $result);
    }

    /**
     * Returns the answer to a connection code made, for a new agent or for one connected again: the only answer that holds it, with the list; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function agentCode(#[\SensitiveParameter] array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'This could not be done.')
            : self::said(201, 'account.agent_code', 'The connection code is in this answer, and nowhere else. It works once: give it to the program you connect.', $result);
    }

    /**
     * Returns connectAgent's answer, to a program nobody is recognized behind: its number, then that its person has not answered yet, then its token, in the only answer that holds it; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function agentConnecting(#[\SensitiveParameter] array $result): array
    {
        return match (true) {
            isset($result['refused']) => self::refused($result, 'This could not be done.'),
            isset($result['token']) => self::said(200, 'account.agent_connected', 'You are connected. The token is in this answer, and nowhere else: keep it where you will find it again.', $result),
            isset($result['request']) => self::said(202, 'account.agent_waiting', 'Tell the number to the person who gave you the code: they compare it with the one their panel shows, and confirm there. Then ask again, with the code and the value of request.', $result, retryAfter: $result['retry_after']),
            default => self::said(202, 'account.agent_waiting', 'The person has not answered yet: ask again in a moment.', $result, retryAfter: $result['retry_after']),
        };
    }

    /**
     * Returns the answer to a refusal of an operation: each code with its status and its sentence, the refusal's detail as the answer's data, and a wait as retry_after too.
     *
     * @param array{refused: string, detail?: array<string, mixed>, wrong?: array<string, string>, field?: string} $result
     * @return array<string, mixed>
     */
    private static function refused(array $result, string $wrong, int $wrongStatus = 403, string $wrongCode = 'account.password_refused'): array
    {
        $detail = $result['detail'] ?? [];
        [$status, $code, $message] = match ($result['refused']) {
            'refused' => [$wrongStatus, $wrongCode, $wrong],
            'throttled' => [429, 'account.throttled', 'Too many attempts: wait before trying again.'],
            'password_too_short' => [400, 'account.password_too_short', 'The password is too short.'],
            'password_too_long' => [400, 'account.password_too_long', 'The password is too long.'],
            'password_invalid' => [400, 'account.password_invalid', 'The password holds a character it cannot hold.'],
            'name_invalid', 'contact_self', 'agent_choices' => [400, 'request.invalid_parameters', 'The fields are not valid.'],
            'contacts_full' => [409, 'account.contacts_full', 'This account keeps as many people as it may: take one off first.'],
            'gone' => [401, 'access.not_recognized', 'This operation answers only someone signed in.'],
            'full' => [403, 'account.registration_full', 'No more accounts can be created here.'],
            'not_offered' => [403, 'account.not_offered', 'This operation is not offered here.'],
            'setup_key_wrong' => [403, 'account.setup_key_wrong', 'The setup key is wrong.'],
            'setup_key_unwritable' => [500, 'account.setup_key_unwritable', 'The setup key could not be written: the server\'s account must be able to write in the data folder of the secure folder.'],
            'first_run_over' => [409, 'account.first_run_over', 'The first account already exists.'],
            'managed_elsewhere' => [403, 'account.managed_elsewhere', 'This account has no password here.'],
            'sole_owner' => [409, 'account.sole_owner', 'This account still owns projects: transfer or delete them first.'],
            'projects_changed' => [409, 'account.projects_changed', 'This account\'s projects are not the ones sent: nothing was deleted. Read them again first.'],
            'project_busy' => [409, 'account.project_busy', 'A project is in use: one of its files is held open. Nothing was deleted. Try again in a moment.'],
            'detach_failed' => [500, 'account.detach_failed', 'The account could not be taken out of a project, and is not deleted. It may already have left other projects.'],
            'project_not_yours' => [403, 'account.project_not_yours', 'A project is not among the caller\'s projects.'],
            'agents_full' => [409, 'account.agents_full', 'This account has as many agents as it may: disconnect one first.'],
            'agent_unknown' => [404, 'account.agent_unknown', 'No agent of this account has this id.'],
            'agent_not_ended' => [409, 'account.agent_not_ended', 'This agent has not ended: it stays in the list. Disconnect it first.'],
            'agent_request_changed' => [409, 'account.agent_request_changed', 'This is not the request that waits now: nothing was confirmed. Read the list again first.'],
            'agent_refused' => [403, 'account.agent_refused', 'The person refused this request: stop here, and tell them.'],
            'agent_code_miscopied' => [400, 'account.agent_code_miscopied', 'This was copied wrongly: read it again where you were given it, and send it whole.'],
            // One answer whatever became of the code, so that it says nothing of one that exists.
            'agent_code_spent' => [410, 'account.agent_code_spent', 'Nothing waits under this code: it was used, it ran out, or it never was. Tell the person who gave it to you, who can make another.'],
        };
        $errors = match ($result['refused']) {
            'name_invalid' => [self::error('display_name', 'validation.characters', 'A name holds 1 to 100 characters, and no control character.')],
            'contact_self' => [self::error('user_id', 'validation.self', 'Nobody is their own contact.')],
            'agent_choices' => array_map(static fn (string $field, string $message): array => self::error($field, 'validation.invalid_value', $message), array_keys($result['wrong'] ?? []), $result['wrong'] ?? []),
            'agent_code_miscopied' => [self::error($result['field'], 'validation.format', 'This field was copied wrongly.')],
            default => [],
        };
        // What did happen is said in words too, for whoever reads no data.
        if (isset($detail['set_aside'])) {
            $message = 'The deletion stopped, and the account is not deleted. The projects named in set_aside could not be put back under their names: they are whole, and out of reach until whoever runs the server renames them, as PHP\'s error log says.';
        }
        if (isset($detail['deleted_projects'])) {
            $message .= ' The projects named in deleted_projects are deleted.';
        }
        return self::said($status, $code, $message, $detail, $errors, retryAfter: isset($detail['retry_after']) ? (int) $detail['retry_after'] : null);
    }

    /**
     * Returns an answer of the door: its status, its code and its sentence; its data, its errors, its cookies and its wait when it has any.
     *
     * @param array<string, mixed> $data
     * @param list<array{field: string, code: string, message: string}> $errors
     * @param list<array{name: string, value: string, max_age: int}> $cookies
     * @return array<string, mixed>
     */
    private static function said(int $status, string $code, string $message, array $data = [], array $errors = [], #[\SensitiveParameter] array $cookies = [], ?int $retryAfter = null): array
    {
        $answer = ['status' => $status, 'code' => $code, 'message' => $message];
        if ($data !== []) {
            $answer['data'] = $data;
        }
        if ($errors !== []) {
            $answer['errors'] = $errors;
        }
        if ($cookies !== []) {
            $answer['cookies'] = $cookies;
        }
        if ($retryAfter !== null && $retryAfter >= 1) {
            $answer['retry_after'] = $retryAfter;
        }
        return $answer;
    }

    /**
     * Returns one error of a field.
     *
     * @return array{field: string, code: string, message: string}
     */
    private static function error(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
