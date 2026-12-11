<?php
/**
 * What the example answers at the account door: each operation's fields, who
 * may call it, and what each refusal answers.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\UserRequest;

/**
 * Turns a call at the account door into the example's answer: the nine names it knows, each with the fields it takes and whether it needs someone signed in; then the operation's own work, done by AccountsAndSessions; then the answer the door sends, a refusal's bound or wait as its data.
 *
 * In one order: a name it doesn't know, 404; nobody, where someone is
 * needed, 401; fields that don't fit, 400, its errors naming each field and
 * never what it held, a field it doesn't take refused as such; a name
 * offers() doesn't list, 403, and for the first run's two, once the first
 * run is over, 409; then the operation.
 *
 * No answer quotes a value the client sent. The username is in one answer
 * only, the 201 that creates its account; the token in signIn's 200 alone;
 * a cookie's value in no answer's data.
 */
final class AccountAnswers
{
    /**
     * Each operation: the fields it takes, each with its fewest and most characters and whether it is free text (a password) or a line (no control character); and whether it answers only someone signed in.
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
        'deleteAccount' => ['fields' => ['password' => [1, 4096, 'text'], 'login' => [1, 255, 'line']], 'someone' => true],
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
            'deleteAccount' => self::deleted($part->deleteAccount((string) $userId, $taken['password'], $taken['login'], $request)),
        };
    }

    /**
     * Returns the fields an operation takes, as text, with the errors of those that don't fit: one missing, one that is no text, one too short or too long, a line holding a control character, and a field the operation doesn't take.
     *
     * @param array<string, array{0: int, 1: int, 2: string}> $takes
     * @param array<array-key, mixed> $fields
     * @return array{0: array<string, string>, 1: list<array{field: string, code: string, message: string}>}
     */
    private static function fields(array $takes, #[\SensitiveParameter] array $fields): array
    {
        $taken = [];
        $errors = [];
        foreach ($takes as $field => [$fewest, $most, $kind]) {
            $value = $fields[$field] ?? null;
            if ($value === null) {
                $errors[] = self::error($field, 'validation.required', 'This field is required.');
                continue;
            }
            if (!is_string($value)) {
                $errors[] = self::error($field, 'validation.type', 'This field is text.');
                continue;
            }
            $length = (int) preg_match_all('/./su', $value);
            if ($length < $fewest || $length > $most) {
                $errors[] = self::error($field, $length < $fewest ? 'validation.required' : 'validation.too_long', $length < $fewest ? 'This field is required.' : 'This field is too long.');
                continue;
            }
            if ($kind === 'line' && preg_match('/\p{Cc}/u', $value) === 1) {
                $errors[] = self::error($field, 'validation.characters', 'This field holds a character it cannot hold.');
                continue;
            }
            $taken[$field] = $value;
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
     * Returns deleteAccount's answer, the cookie cleared; or its refusal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function deleted(#[\SensitiveParameter] array $result): array
    {
        return isset($result['refused'])
            ? self::refused($result, 'The password or the username is wrong.')
            : self::said(200, 'account.deleted', 'The account is deleted.', cookies: $result['cookies']);
    }

    /**
     * Returns the answer to a refusal of an operation: each code with its status and its sentence, the refusal's detail as the answer's data, and a wait as retry_after too.
     *
     * @param array{refused: string, detail?: array<string, mixed>} $result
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
            'name_invalid' => [400, 'request.invalid_parameters', 'The fields are not valid.'],
            'full' => [403, 'account.registration_full', 'No more accounts can be created here.'],
            'not_offered' => [403, 'account.not_offered', 'This operation is not offered here.'],
            'setup_key_wrong' => [403, 'account.setup_key_wrong', 'The setup key is wrong.'],
            'setup_key_unwritable' => [500, 'account.setup_key_unwritable', 'The setup key could not be written: the server\'s account must be able to write in the data folder of the secure folder.'],
            'first_run_over' => [409, 'account.first_run_over', 'The first account already exists.'],
            'managed_elsewhere' => [403, 'account.managed_elsewhere', 'This account has no password here.'],
            'sole_owner' => [409, 'account.sole_owner', 'This account still owns projects: transfer or delete them first.'],
            'detach_failed' => [500, 'account.detach_failed', 'The account could not be taken out of a project, and is not deleted. It may already have left other projects.'],
        };
        $errors = $result['refused'] === 'name_invalid' ? [self::error('display_name', 'validation.characters', 'A name holds 1 to 100 characters, and no control character.')] : [];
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
