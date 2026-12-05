<?php
/**
 * The example's first part: what it offers a request, who calls, and the
 * display names of the accounts it knows.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use QuickSite\UserCapabilities;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;

/**
 * Recognizes people by a session: a cookie, and on the API the session's token too; knows the display names of the accounts; offers nothing at an account door.
 *
 * It answers from the engine's own functions: the accounts file, PHP's
 * sessions and their cookie. A page and a preview (surface page) are a
 * navigation, recognized by the cookie alone; a request to the API (surface
 * api) is someone only when Authorization: Bearer holds the session's token
 * as well, which a page of another site can neither read nor send.
 */
final class AccountsAndSessions implements UserCapabilities, UserRecognition
{
    /** The version of the contract this implementation keeps. */
    private const CONTRACT = 2;

    public function contract(): int
    {
        return self::CONTRACT;
    }

    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
        // No operation is answered at an account door: signing in, registering
        // and the first run are the panel's own forms and the engine's commands.
        return ['operations' => [], 'first_run' => false, 'sign_in_elsewhere' => null, 'login_chosen' => false, 'account_elsewhere' => null];
    }

    public function identify(#[\SensitiveParameter] UserRequest $request): array
    {
        // PHP's session reads its cookie itself, so the request's cookies are
        // not read here: its surface and its Authorization header are.
        $session = $request->surface === 'api'
            ? \validateBearerToken($request->headers['authorization'] ?? null)
            : \qs_session_auth();
        if (!$session['valid']) {
            return ['user_id' => null, 'token' => null, 'ends_in' => null, 'cookies' => []];
        }
        // A remembered sign-in's cookie lasts as long after the last visit as
        // its setting says: it is asked for again each time the session's idle
        // limit is pushed back, never longer than a browser keeps a cookie.
        $cookies = [];
        if ($session['renewed'] && $session['remember'] && $session['sessionId'] !== '') {
            $cookies[] = [
                'name' => \QS_SESSION_COOKIE,
                'value' => rawurlencode($session['sessionId']),
                'max_age' => min(\qs_session_config()['remember_ttl'], UserRecognition::COOKIE_MAX_AGE),
            ];
        }
        return ['user_id' => $session['userId'], 'token' => $session['token'], 'ends_in' => $session['endsIn'], 'cookies' => $cookies];
    }

    public function describe(array $userIds): array
    {
        $accounts = \loadUsersConfig();
        $people = [];
        foreach ($userIds as $userId) {
            $name = self::displayName(\qs_public_user_ref($userId, $accounts)['name']);
            if ($name !== null) {
                $people[] = ['user_id' => $userId, 'display_name' => $name];
            }
        }
        return $people;
    }

    /**
     * Returns a stored name as the contract shapes a display name: no control character, no white space at either end, 100 characters at most; null when nothing is left of it, the account then being left out as one with no name.
     */
    private static function displayName(?string $name): ?string
    {
        if ($name === null || preg_match('//u', $name) !== 1) {
            return null;
        }
        $name = (string) preg_replace('/\p{Cc}+/u', '', $name);
        $name = (string) preg_replace('/^\p{Z}+|\p{Z}+\z/u', '', $name);
        if (preg_match('/^.{0,100}/su', $name, $kept) === 1) {
            $name = (string) preg_replace('/\p{Z}+\z/u', '', $kept[0]);
        }
        return $name === '' ? null : $name;
    }
}
