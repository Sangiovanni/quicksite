<?php
/**
 * The example's first part: what it offers a request, who calls, the display
 * names of the accounts it knows, and what it answers at the account door.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

use Closure;
use QuickSite\Schema;
use QuickSite\UserAccounts;
use QuickSite\UserCapabilities;
use QuickSite\UserRecognition;
use QuickSite\UserRequest;
use RuntimeException;

/**
 * Accounts kept in a file, signed in with a username and a password, recognized by a session of their own: a cookie, and on the API the session's token too.
 *
 * It keeps everything about an account behind the user interface: the
 * username and the password's hash never leave this folder. Signing in,
 * signing out, registering, the first run, changing a password, deleting an
 * account, listing an account's sessions, finding somebody by their display
 * name and keeping the people one works with are operations at the account
 * door (AccountAnswers says what each answers); each does its work in the
 * method of its name below, which answers its result or a refusal,
 * `{"refused": "<code>"}` with a `detail` when the code has one, never an
 * exception.
 *
 * A page and a preview (surface page) are a navigation, recognized by the
 * cookie alone; a request to the API (surface api) is someone only when
 * Authorization: Bearer holds the session's token as well, which a page of
 * another site can neither read nor send.
 *
 * What it tells the rest of an installation goes through the functions it
 * is built with, each doing nothing by default: the journal's line of an
 * account's event, what blocks a deletion, what a deleted account leaves
 * behind here and elsewhere, and what runs once an answer is out. A test builds it on throwaway
 * folders with a clock of its own.
 */
final class AccountsAndSessions implements UserCapabilities, UserRecognition, UserAccounts
{
    /** The version of the contract this implementation keeps. */
    private const CONTRACT = 2;

    /** The file of the key a failed sign-in's fingerprint is made with, in the data folder. */
    private const TRAIL_KEY = 'trail-key.txt';

    private readonly string $folder;

    private readonly string $shippedSettings;

    private readonly string $deployerSettings;

    private readonly Accounts $accounts;

    private readonly Sessions $sessions;

    private readonly SetupKey $setupKey;

    private readonly Contacts $contacts;

    private readonly Closure $clock;

    private readonly Closure $die;

    private readonly Closure $pause;

    private readonly Closure $trail;

    private readonly Closure $owned;

    private readonly Closure $forget;

    private readonly Closure $gone;

    private readonly Closure $afterAnswer;

    /** The settings, read once per request. */
    private ?array $settings = null;

    /**
     * @param string|null $secure the secure folder: the installation's by default
     * @param string|null $dataFolder the example's data folder: <secure>/data/user-examples by default
     * @param string|null $shippedSettings the shipped settings file: the example's own by default
     * @param string|null $deployerSettings the deployer's settings file: <secure>/user/settings/accounts.php by default
     * @param (Closure(): int)|null $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param (Closure(int): int)|null $die draws a number from 1 to the one given: the sweep runs on a 1
     * @param (Closure(int): void)|null $pause waits a number of seconds
     * @param (Closure(string, array<string, mixed>, ?string): void)|null $trail writes an account's event in the installation's journal: its name, its detail, and the account's user id when known
     * @param (Closure(string): list<array<string, mixed>>)|null $owned the projects a person alone owns, which block their account's deletion
     * @param (Closure(string, bool=): array{failure: ?string, memberships: int, invitations: int})|null $forget takes a person out of every project, before their account goes, and with true once it is gone
     * @param (Closure(string): void)|null $gone is told of a person whose account is gone, for what the installation keeps of theirs elsewhere: nothing by default
     * @param (Closure(Closure): void)|null $afterAnswer runs a piece of work once the request's answer is out, or never when the server can't
     */
    public function __construct(
        ?string $secure = null,
        ?string $dataFolder = null,
        ?string $shippedSettings = null,
        ?string $deployerSettings = null,
        ?Closure $clock = null,
        ?Closure $die = null,
        ?Closure $pause = null,
        ?Closure $trail = null,
        ?Closure $owned = null,
        ?Closure $forget = null,
        ?Closure $gone = null,
        ?Closure $afterAnswer = null,
    ) {
        $secure = rtrim(str_replace('\\', '/', $secure ?? dirname(__DIR__, 2)), '/');
        Files::within($secure);
        $this->folder = rtrim(str_replace('\\', '/', $dataFolder ?? $secure . '/data/user-examples'), '/');
        $this->shippedSettings = $shippedSettings ?? dirname(__DIR__) . '/' . Settings::SHIPPED;
        $this->deployerSettings = $deployerSettings ?? $secure . '/user/' . Settings::DEPLOYER;
        $this->accounts = Accounts::at($this->folder);
        $this->sessions = new Sessions($this->folder);
        $this->setupKey = new SetupKey($this->folder);
        $this->clock = $clock ?? time(...);
        $this->contacts = new Contacts($this->folder, $this->clock);
        $this->die = $die ?? static fn (int $sides): int => random_int(1, $sides);
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->trail = $trail ?? static function (string $event, array $detail, ?string $userId): void {
        };
        $this->owned = $owned ?? static fn (string $userId): array => [];
        $this->forget = $forget ?? static fn (string $userId, bool $gone = false): array => ['failure' => null, 'memberships' => 0, 'invitations' => 0];
        $this->gone = $gone ?? static function (string $userId): void {
        };
        $this->afterAnswer = $afterAnswer ?? self::onceAnswered(...);
    }

    public function contract(): int
    {
        return self::CONTRACT;
    }

    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
        $settings = $this->settings();
        $any = $this->accounts->all() !== [];
        $operations = [];
        if ($any && $settings['sign_in']) {
            $operations[] = 'signIn';
        }
        if ($any) {
            // A session opened while signing in was offered lives until one of its limits: ending it stays offered.
            array_push($operations, 'signOut', 'signOutEverywhere');
        }
        foreach (['register' => 'register', 'change_password' => 'changePassword', 'delete_account' => 'deleteAccount', 'find_people' => 'findPeople'] as $setting => $operation) {
            if ($any && $settings[$setting]) {
                $operations[] = $operation;
            }
        }
        if ($any) {
            array_push($operations, 'listSessions', 'listContacts', 'addContact', 'removeContact');
        }
        return [
            'operations' => $operations,
            // While no account exists the first one waits: the first run takes it, whatever the settings say.
            'first_run' => !$any,
            'sign_in_elsewhere' => $settings['sign_in'] ? null : $settings['sign_in_elsewhere'],
            'login_chosen' => false,
            'account_elsewhere' => $settings['account_elsewhere'],
        ];
    }

    public function identify(#[\SensitiveParameter] UserRequest $request): array
    {
        $nobody = ['user_id' => null, 'token' => null, 'ends_in' => null, 'cookies' => []];
        $cookie = Sessions::cookieName($request->https);
        $id = $request->cookies[$cookie] ?? null;
        if ($id === null) {
            return $nobody;
        }
        $cleared = ['cookies' => [Sessions::cleared($cookie)]] + $nobody;
        $session = $this->sessions->find($id);
        if ($session === null) {
            return $cleared;
        }
        $now = ($this->clock)();
        [$idle, $lifetime] = $this->limits();
        $account = $this->accounts->find($session['user_id']);
        if ($account === null || $session['generation'] !== $account['generation'] || Sessions::expired($session, $now, $idle, $lifetime)) {
            return $cleared;
        }
        // A disabled account is suspended, not signed out: its sessions are refused while it is, and their
        // cookies left alone, so that one that has not ended goes on once the account is active again.
        if ($account['status'] !== 'active') {
            return $nobody;
        }
        // On the API the cookie is not enough: a page of another site can make a browser send it, but can
        // neither read nor send the token. A cookie without its token is nobody, and is left as it is.
        if ($request->surface === 'api' && !self::holdsToken($request, $session['token'])) {
            return $nobody;
        }
        $cookies = [];
        if ($now - $session['last_request_at'] >= Sessions::renewAfter($idle)) {
            if (!$this->sessions->renew($session, $now)) {
                return $cleared;
            }
            $session['last_request_at'] = $now;
            $cookies[] = Sessions::cookie($cookie, $id, $idle);
        }
        return ['user_id' => $session['user_id'], 'token' => $session['token'], 'ends_in' => Sessions::endsIn($session, $now, $idle, $lifetime), 'cookies' => $cookies];
    }

    public function describe(array $userIds): array
    {
        $people = [];
        foreach ($userIds as $userId) {
            $account = $this->accounts->find($userId);
            if ($account !== null) {
                $people[] = ['user_id' => $userId, 'display_name' => $account['display_name']];
            }
        }
        return $people;
    }

    public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        return AccountAnswers::answer($this, $name, $fields, $userId, $request);
    }

    /**
     * Tells whether a user id is an account's, from what the request read already, or with $now true from the accounts read again: for a decision written down, which an account deleted meanwhile must not outlive.
     *
     * @throws RuntimeException when the accounts can't be read
     */
    public function holds(string $userId, bool $now = false): bool
    {
        return $now ? in_array($userId, array_column($this->accounts->fresh(), 'user_id'), true) : $this->accounts->find($userId) !== null;
    }

    /**
     * Signs a person in with a username and a password: the account's user id, the new session's token and its cookie; or a refusal, `refused` for an unknown username, a wrong password, an account with no password and a disabled one alike, `throttled` with the seconds to wait.
     *
     * The attempt is counted before anything is checked. A username no
     * account has, and an account with no password, check a dummy hash, so
     * that every refusal takes the time of one check. The refusal that
     * starts a wait says so. A hash of another cost is made again once the
     * password is proved. The session the request's cookie named, if any, is
     * removed: one browser never holds two.
     *
     * @return array<string, mixed>
     */
    public function signIn(string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] UserRequest $request): array
    {
        $login = Logins::typed($login);
        $limit = $this->signInLimit();
        $admitted = $limit->admit($login, $request->ip);
        if ($admitted['wait'] > 0) {
            $this->failedSignIn($login, 'throttled');
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $admitted['wait']]];
        }
        $account = $this->accounts->byLogin($login);
        $verified = Passwords::verify($password, $account['password_hash'] ?? null);
        if ($account === null || !$verified || $account['status'] !== 'active') {
            $this->failedSignIn($login, 'invalid_credentials');
            return $admitted['starts'] > 0 ? ['refused' => 'refused', 'detail' => ['retry_after' => $admitted['starts']]] : ['refused' => 'refused'];
        }
        $limit->clear($login, $admitted['counted']);
        $hash = (string) $account['password_hash'];
        if (Passwords::needsRehash($hash)) {
            $this->rehash($account['user_id'], $hash, $password);
        }
        $now = ($this->clock)();
        $agent = $request->headers['user-agent'] ?? null;
        $session = $this->sessions->create($account['user_id'], $account['generation'], $now, Browsers::browser($agent), Browsers::system($agent));
        $cookie = Sessions::cookieName($request->https);
        if (isset($request->cookies[$cookie])) {
            $this->sessions->remove($request->cookies[$cookie]);
        }
        ($this->trail)('auth.signin_success', [], $account['user_id']);
        $this->maybeSweep();
        return ['user_id' => $account['user_id'], 'token' => $session['token'], 'cookie' => Sessions::cookie($cookie, $session['id'], $this->limits()[0])];
    }

    /**
     * Signs a person out: the session the request's cookie names removed, and the cookie cleared.
     *
     * @return list<array{name: string, value: string, max_age: int}> the cookie cleared
     */
    public function signOut(string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $this->signedOut($userId, false);
        return $this->endSession($request);
    }

    /**
     * Signs a person out everywhere: their account's generation raised, which ends every session of theirs at its next request, then this session removed and its cookie cleared.
     *
     * @return list<array{name: string, value: string, max_age: int}> the cookie cleared
     */
    public function signOutEverywhere(string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $this->accounts->change(static function (array $accounts) use ($userId): array {
            foreach ($accounts as $index => $account) {
                if ($account['user_id'] === $userId) {
                    $accounts[$index]['generation']++;
                    return [$accounts, null];
                }
            }
            return [null, null];
        });
        $this->signedOut($userId, true);
        return $this->endSession($request);
    }

    /**
     * Registers an account: its user id and its username, assigned; or a refusal.
     *
     * The password's rules first, which cost no attempt; then the limit; the
     * hash, made before the lock, which must not be held for a fifth of a
     * second; then, under the accounts' lock, the cap, the username drawn
     * and the account written. An attempt that makes no account hands its
     * place in the hour back.
     *
     * @return array<string, mixed>
     */
    public function register(string $displayName, #[\SensitiveParameter] string $password, #[\SensitiveParameter] UserRequest $request): array
    {
        $settings = $this->settings();
        $name = self::displayName($displayName);
        if ($name === null) {
            return ['refused' => 'name_invalid'];
        }
        $refusal = Passwords::refusal($password, $settings['password_min_length']);
        if ($refusal !== null) {
            return $refusal;
        }
        $limit = new RegistrationLimit($this->folder, $settings['register_per_address_per_minute'], $settings['register_per_hour'], $this->clock, $this->limitBroken(...));
        $admitted = $limit->admit($request->ip);
        if ($admitted['wait'] > 0) {
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $admitted['wait']]];
        }
        $made = null;
        try {
            $made = $this->make($name, Passwords::hash($password), $settings['max_accounts'], false);
        } finally {
            if (!isset($made['user_id'])) {
                $limit->release($admitted['hour']);
            }
        }
        if (isset($made['user_id'])) {
            ($this->trail)('account.created', ['via' => 'self_registration'], $made['user_id']);
        }
        return $made;
    }

    /**
     * Makes the setup key when none is there, and answers where its file is, counted from the secure folder; `first_run_over` once an account exists, no key made; `setup_key_unwritable` when the file can't be written, which the first-run page says with what to do.
     *
     * @return array<string, mixed>
     */
    public function setupKey(): array
    {
        try {
            return $this->setupKey->locked(function (): array {
                if ($this->accounts->fresh() !== []) {
                    return ['refused' => 'first_run_over'];
                }
                $this->setupKey->ensure();
                return ['file' => $this->setupKey->place()];
            });
        } catch (RuntimeException) {
            return ['refused' => 'setup_key_unwritable'];
        }
    }

    /**
     * Takes the first account: its user id and its username, assigned; or a refusal.
     *
     * The attempt is counted first, against the caller's address: guessing
     * keys costs the budget, and a stranger's guesses never make another
     * address wait. Then, under the key's lock, held until the key is
     * removed: `first_run_over` once an account exists; the key, a wrong one
     * refused before the password's rules, so that someone guessing keys
     * learns nothing of them; the password's rules; the account. A key that
     * can't be removed leaves the account made.
     *
     * @return array<string, mixed>
     */
    public function firstRun(#[\SensitiveParameter] string $key, string $displayName, #[\SensitiveParameter] string $password, #[\SensitiveParameter] UserRequest $request): array
    {
        if ($this->accounts->all() !== []) {
            return ['refused' => 'first_run_over'];
        }
        $caller = 'setup:' . ClientAddress::counted($request->ip);
        $limit = $this->signInLimit();
        $admitted = $limit->admit($caller, $request->ip);
        if ($admitted['wait'] > 0) {
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $admitted['wait']]];
        }
        $settings = $this->settings();
        $made = $this->setupKey->locked(function () use ($key, $displayName, $password, $settings, $limit, $caller, $admitted): array {
            if ($this->accounts->fresh() !== []) {
                return ['refused' => 'first_run_over'];
            }
            if (!$this->setupKey->matches($key)) {
                return $admitted['starts'] > 0 ? ['refused' => 'setup_key_wrong', 'detail' => ['retry_after' => $admitted['starts']]] : ['refused' => 'setup_key_wrong'];
            }
            // The key is proved: nothing refused from here on was a guess.
            $limit->clear($caller, $admitted['counted']);
            $name = self::displayName($displayName);
            if ($name === null) {
                return ['refused' => 'name_invalid'];
            }
            $refusal = Passwords::refusal($password, $settings['password_min_length']);
            if ($refusal !== null) {
                return $refusal;
            }
            $made = $this->make($name, Passwords::hash($password), 0, true);
            if (isset($made['user_id'])) {
                $this->setupKey->remove();
            }
            return $made;
        });
        if (isset($made['user_id'])) {
            ($this->trail)('account.created', ['via' => 'first_run'], $made['user_id']);
        }
        return $made;
    }

    /**
     * Returns the sessions of an account that live, as identify() would recognize them: this one first, then the most recent use, a tie going to the most recent sign-in, then to the names.
     *
     * Nothing of a session but two times and two names: no token, no id, no
     * file's name, no address.
     *
     * @return list<array{current: bool, signed_in_at: int, last_used_at: int, browser: string|null, system: string|null}>
     */
    public function sessions(string $userId, #[\SensitiveParameter] UserRequest $request): array
    {
        $account = $this->accounts->find($userId);
        if ($account === null) {
            return [];
        }
        $now = ($this->clock)();
        [$idle, $lifetime] = $this->limits();
        $own = $request->cookies[Sessions::cookieName($request->https)] ?? '';
        $listed = [];
        foreach ($this->sessions->all() as $session) {
            if ($session['user_id'] !== $userId || $session['generation'] !== $account['generation'] || Sessions::expired($session, $now, $idle, $lifetime)) {
                continue;
            }
            $listed[] = [
                'current' => $this->sessions->named($session, $own),
                'signed_in_at' => $session['signed_in_at'],
                'last_used_at' => $session['last_request_at'],
                'browser' => $session['browser'],
                'system' => $session['system'],
            ];
        }
        usort($listed, static fn (array $a, array $b): int => [$b['current'], $b['last_used_at'], $b['signed_in_at'], (string) $a['browser'], (string) $a['system']]
            <=> [$a['current'], $a['last_used_at'], $a['signed_in_at'], (string) $b['browser'], (string) $b['system']]);
        return $listed;
    }

    /**
     * Changes a person's password, with the current one: the cookie of the session that asked, kept under a new id, or the cookie cleared when it could not be kept; or a refusal.
     *
     * The attempt is counted first, on the count signing in uses: a wrong
     * current password and a wrong sign-in share it, so whoever took over a
     * session guesses the password here no faster. Then the current
     * password; then the new one's rules, so a new password refused was no
     * guess. The new hash is written, and the generation raised, only while
     * the account still holds the hash just checked. Every other session of
     * the account ends at its next request.
     *
     * @return array<string, mixed>
     */
    public function changePassword(string $userId, #[\SensitiveParameter] string $current, #[\SensitiveParameter] string $new, #[\SensitiveParameter] UserRequest $request): array
    {
        $account = $this->accounts->find($userId);
        if ($account === null) {
            return ['refused' => 'refused'];
        }
        if ($account['password_hash'] === null) {
            return ['refused' => 'managed_elsewhere'];
        }
        $counted = $account['login'] ?? $userId;
        $limit = $this->signInLimit();
        $admitted = $limit->admit($counted, $request->ip);
        if ($admitted['wait'] > 0) {
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $admitted['wait']]];
        }
        $checked = $account['password_hash'];
        if (!Passwords::verify($current, $checked)) {
            return $admitted['starts'] > 0 ? ['refused' => 'refused', 'detail' => ['retry_after' => $admitted['starts']]] : ['refused' => 'refused'];
        }
        $limit->clear($counted, $admitted['counted']);
        $refusal = Passwords::refusal($new, $this->settings()['password_min_length']);
        if ($refusal !== null) {
            return $refusal;
        }
        $hash = Passwords::hash($new);
        $passed = $this->accounts->change(static function (array $accounts) use ($userId, $checked, $hash): array {
            foreach ($accounts as $index => $held) {
                if ($held['user_id'] === $userId && $held['password_hash'] === $checked) {
                    $accounts[$index]['password_hash'] = $hash;
                    $accounts[$index]['generation']++;
                    return [$accounts, $held['generation']];
                }
            }
            return [null, null];
        });
        if ($passed === null) {
            // The password changed meanwhile: the one just checked is no longer the account's.
            return ['refused' => 'refused'];
        }
        ($this->trail)('account.password_changed', ['other_sessions_ended' => true], $userId);
        $cookie = Sessions::cookieName($request->https);
        try {
            $moved = $this->sessions->keep($request->cookies[$cookie] ?? '', $userId, $passed, $passed + 1);
        } catch (RuntimeException) {
            // Said in PHP's error log by Files: the password is changed, and the session that asked ends.
            $moved = null;
        }
        return ['cookies' => [$moved === null ? Sessions::cleared($cookie) : Sessions::cookie($cookie, $moved, $this->limits()[0])]];
    }

    /**
     * Deletes a person's account, with their password and their username typed: the cookie cleared; or a refusal.
     *
     * The attempt is counted first, as a password change's. The password
     * and the username are both checked before either decides, and a wrong
     * one of either is refused alike: the answer never says which. A person
     * who alone owns a project is refused, with those projects: deleting its
     * only owner would leave a project nobody can own or delete. Then the
     * person is taken out of every project, and only once that is done is
     * the account removed; then once more, for what was written about them
     * between the two, or is being written by a change that found the
     * account just before it went: from the account's end on, a change finds
     * nobody under its id. Then their own list of contacts goes, and their
     * line in everybody else's; a file that can't be written then is said in
     * PHP's error log, and the account is deleted all the same. So is what
     * the installation keeps of the person elsewhere, their own snippets,
     * told that they are gone.
     *
     * @return array<string, mixed>
     */
    public function deleteAccount(string $userId, #[\SensitiveParameter] string $password, string $login, #[\SensitiveParameter] UserRequest $request): array
    {
        $account = $this->accounts->find($userId);
        if ($account === null) {
            return ['refused' => 'refused'];
        }
        if ($account['password_hash'] === null) {
            return ['refused' => 'managed_elsewhere'];
        }
        $counted = $account['login'] ?? $userId;
        $limit = $this->signInLimit();
        $admitted = $limit->admit($counted, $request->ip);
        if ($admitted['wait'] > 0) {
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $admitted['wait']]];
        }
        $checked = $account['password_hash'];
        $passwordRight = Passwords::verify($password, $checked);
        // An account with no username has nothing to type: it never matches.
        $loginRight = $account['login'] !== null && hash_equals($account['login'], Logins::typed($login));
        if (!$passwordRight || !$loginRight) {
            return $admitted['starts'] > 0 ? ['refused' => 'refused', 'detail' => ['retry_after' => $admitted['starts']]] : ['refused' => 'refused'];
        }
        $limit->clear($counted, $admitted['counted']);
        $owned = ($this->owned)($userId);
        if ($owned !== []) {
            return ['refused' => 'sole_owner', 'detail' => ['owned_projects' => $owned]];
        }
        $forgotten = ($this->forget)($userId);
        if ($forgotten['failure'] !== null) {
            return ['refused' => 'detach_failed'];
        }
        $removed = $this->accounts->change(static function (array $accounts) use ($userId, $checked): array {
            $kept = [];
            $found = false;
            foreach ($accounts as $held) {
                if ($held['user_id'] === $userId) {
                    if ($held['password_hash'] !== $checked) {
                        return [null, false];
                    }
                    $found = true;
                    continue;
                }
                $kept[] = $held;
            }
            return $found ? [$kept, true] : [null, false];
        });
        if ($removed !== true) {
            return ['refused' => 'refused'];
        }
        try {
            $late = ($this->forget)($userId, true);
        } catch (RuntimeException) {
            // Said in PHP's error log by the memberships: the account is deleted all the same.
            $late = ['memberships' => 0, 'invitations' => 0];
        }
        $this->contacts->forget($userId);
        ($this->gone)($userId);
        ($this->trail)('account.deleted', [
            'memberships_removed' => $forgotten['memberships'] + $late['memberships'],
            'invitations_removed' => $forgotten['invitations'] + $late['invitations'],
        ], $userId);
        try {
            return ['cookies' => $this->endSession($request)];
        } catch (RuntimeException) {
            // The account is deleted: a session file that could not be removed names nobody any more.
            return ['cookies' => [Sessions::cleared(Sessions::cookieName($request->https))]];
        }
    }

    /**
     * Finds the people whose display name is the one given, whole and in any case: each account's user id and name, none being an answer like any other; or a refusal, `name_invalid`, or `throttled` with the seconds to wait.
     *
     * It is how somebody is found to be invited: whoever invites types the
     * name they were given, and tells the accounts that bear it apart by the
     * user id, the one public thing that names an account alone. A username
     * is never searched, and never answered; no part of a name finds anybody.
     * The search is counted before the accounts are searched, a name that
     * can't be one refused before it counts.
     *
     * @return array<string, mixed>
     */
    public function findPeople(string $userId, string $displayName): array
    {
        $name = self::displayName($displayName);
        if ($name === null) {
            return ['refused' => 'name_invalid'];
        }
        $settings = $this->settings();
        $wait = (new LookupLimit($this->folder, $settings['find_people_limit'], $settings['find_people_window_minutes'] * 60, $this->clock, $this->limitBroken(...)))->admit($userId);
        if ($wait > 0) {
            return ['refused' => 'throttled', 'detail' => ['retry_after' => $wait]];
        }
        $typed = mb_strtolower($name, 'UTF-8');
        $matches = [];
        foreach ($this->accounts->all() as $account) {
            if (mb_strtolower($account['display_name'], 'UTF-8') === $typed) {
                $matches[] = ['user_id' => $account['user_id'], 'name' => $account['display_name']];
            }
        }
        return ['matches' => $matches];
    }

    /**
     * Returns the people a person keeps on their own list, the most recently added first, as they were written there: nothing is looked up.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     */
    public function contacts(string $userId): array
    {
        return $this->contacts->of($userId);
    }

    /**
     * Puts somebody on a person's own list, or refreshes their name there, and returns the list then; or a refusal: `name_invalid`, `contact_self` for the person themselves, `contacts_full`, and `gone` when the person's own account was deleted meanwhile.
     *
     * Whether the id is an account's is never asked, and never told: see Contacts.
     *
     * @return array<string, mixed>
     */
    public function addContact(string $userId, string $contactId, string $displayName): array
    {
        $name = self::displayName($displayName);
        if ($name === null) {
            return ['refused' => 'name_invalid'];
        }
        if ($contactId === $userId) {
            return ['refused' => 'contact_self'];
        }
        $contacts = $this->contacts->add($userId, $contactId, $name, fn (): bool => $this->holds($userId, true));
        return match ($contacts) {
            null => ['refused' => 'contacts_full', 'detail' => ['max' => Contacts::MOST]],
            false => ['refused' => 'gone'],
            default => ['contacts' => $contacts],
        };
    }

    /**
     * Takes somebody off a person's own list, and returns the list then: whether they were on it is not said.
     *
     * @return list<array{user_id: string, name: string, added: string}>
     */
    public function removeContact(string $userId, string $contactId): array
    {
        return $this->contacts->remove($userId, $contactId);
    }

    /**
     * Removes the files of the sessions already refused: past a limit, of an account gone, of a generation passed; returns how many went, or would go when $dryRun is true.
     *
     * The accounts are read once, before the pass, so a session signed in
     * since may belong to an account not read yet: an account counts as gone
     * only for a session signed in before, and a generation as passed only
     * when it is lower than the account's. A disabled account's sessions
     * stay until they end by themselves.
     *
     * @throws RuntimeException when the folder can't be read, or a file can't be removed
     */
    public function sweep(bool $dryRun = false): int
    {
        // The time is taken before the accounts are read again: a session signed in before it belongs to an
        // account that read holds, unless the account is gone.
        $now = ($this->clock)();
        [$idle, $lifetime] = $this->limits();
        $generations = array_column($this->accounts->fresh(), 'generation', 'user_id');
        return $this->sessions->sweep(static function (array $session) use ($now, $idle, $lifetime, $generations): bool {
            if (Sessions::expired($session, $now, $idle, $lifetime)) {
                return true;
            }
            if (!isset($generations[$session['user_id']])) {
                return $session['signed_in_at'] < $now;
            }
            return $session['generation'] < $generations[$session['user_id']];
        }, $dryRun);
    }

    /**
     * Returns how many session files the example holds.
     */
    public function sessionCount(): int
    {
        return $this->sessions->count();
    }

    /**
     * Makes an account under the accounts' lock, its username and its user id drawn there, and answers both; or a refusal: `first_run_over` for a first account while one exists, `not_offered` for any other while none does, `full` at the cap.
     *
     * @return array<string, mixed>
     */
    private function make(string $displayName, #[\SensitiveParameter] string $hash, int $cap, bool $first): array
    {
        return $this->accounts->change(static function (array $accounts) use ($displayName, $hash, $cap, $first): array {
            if ($first && $accounts !== []) {
                return [null, ['refused' => 'first_run_over']];
            }
            if (!$first && $accounts === []) {
                // The first account comes through the first run alone.
                return [null, ['refused' => 'not_offered']];
            }
            if ($cap > 0 && count($accounts) >= $cap) {
                return [null, ['refused' => 'full']];
            }
            $login = Logins::draw(array_values(array_filter(array_column($accounts, 'login'), 'is_string')), $displayName);
            $ids = array_column($accounts, 'user_id');
            do {
                $userId = Accounts::userId();
            } while (in_array($userId, $ids, true));
            $accounts[] = [
                'user_id' => $userId,
                'display_name' => $displayName,
                'login' => $login,
                'password_hash' => $hash,
                'generation' => 0,
                'status' => 'active',
            ];
            return [$accounts, ['user_id' => $userId, 'login' => $login]];
        });
    }

    /**
     * Makes an account's hash again at the cost every hash shares, once a sign-in has proved the password: written only while the account still holds the hash just checked, so a password changed meanwhile wins. Never stops a sign-in.
     */
    private function rehash(string $userId, #[\SensitiveParameter] string $checked, #[\SensitiveParameter] string $password): void
    {
        try {
            $hash = Passwords::hash($password);
            $this->accounts->change(static function (array $accounts) use ($userId, $checked, $hash): array {
                foreach ($accounts as $index => $held) {
                    if ($held['user_id'] === $userId && $held['password_hash'] === $checked) {
                        $accounts[$index]['password_hash'] = $hash;
                        return [$accounts, null];
                    }
                }
                return [null, null];
            });
        } catch (\Throwable) {
            // The old hash stays, and the next sign-in tries again.
        }
    }

    /**
     * Removes the session the request's cookie names, and returns its cookie cleared.
     *
     * @return list<array{name: string, value: string, max_age: int}>
     */
    private function endSession(#[\SensitiveParameter] UserRequest $request): array
    {
        $cookie = Sessions::cookieName($request->https);
        if (isset($request->cookies[$cookie])) {
            $this->sessions->remove($request->cookies[$cookie]);
        }
        return [Sessions::cleared($cookie)];
    }

    /**
     * Writes a sign-out in the journal.
     */
    private function signedOut(string $userId, bool $everywhere): void
    {
        ($this->trail)('auth.signout', ['everywhere' => $everywhere, 'other_sessions_ended' => $everywhere], $userId);
    }

    /**
     * Writes a refused sign-in in the journal: no account, since the attempt resolves to none, and never the username typed, but a fingerprint of it that only the holder of the example's own key can make again.
     */
    private function failedSignIn(string $login, string $reason): void
    {
        ($this->trail)('auth.signin_failure', ['username_digest' => $this->fingerprint($login), 'reason' => $reason], null);
    }

    /**
     * Returns the fingerprint of a username typed: its HMAC-SHA256 with the example's key, made on first use and kept in its data folder; null when the key can be neither read nor made, and then nothing of the username is recorded.
     *
     * Keyed, not a plain hash: the usernames drawn are few enough to try
     * them all against a plain hash. Two failures against one name carry one
     * fingerprint, which is what the line is for.
     */
    private function fingerprint(string $login): ?string
    {
        try {
            $file = $this->folder . '/' . self::TRAIL_KEY;
            if (!Files::present($file)) {
                Files::folder(dirname($this->folder));
                Files::folder($this->folder);
                Files::locked($this->folder . '/trail-key.lock', static function () use ($file): void {
                    if (!Files::present($file)) {
                        Files::replace($file, bin2hex(random_bytes(32)) . "\n");
                    }
                });
            }
            $key = trim((string) @file_get_contents($file));
            if (preg_match('/^[0-9a-f]{64}\z/', $key) !== 1) {
                Files::say(Files::name($file) . ' holds no key: a failed sign-in is recorded without its fingerprint.');
                return null;
            }
            return hash_hmac('sha256', $login, (string) hex2bin($key));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Says that a limit's file can't be used, then waits: the attempt goes ahead after it.
     */
    private function limitBroken(string $which): void
    {
        ($this->trail)('auth.throttle_unavailable', ['store' => in_array($which, ['registration', 'lookup'], true) ? $which : 'login'], null);
        ($this->pause)(SignInLimit::BROKEN_WAIT);
    }

    /**
     * Runs the sweep on one sign-in in `sweep_one_in`, once its answer is out: it can neither delay nor change the sign-in that drew it.
     */
    private function maybeSweep(): void
    {
        $one = $this->settings()['sweep_one_in'];
        if ($one < 1 || ($this->die)($one) !== 1) {
            return;
        }
        ($this->afterAnswer)(function (): void {
            try {
                $this->sweep();
            } catch (\Throwable) {
                // Said in PHP's error log by Files: the next pass tries again.
            }
        });
    }

    /**
     * Runs a piece of work once the request's answer is out, where the server lets PHP send the answer first (PHP-FPM); elsewhere the work is not run, as it would hold the answer back: the deployer's session-sweep tool does it.
     */
    private static function onceAnswered(Closure $work): void
    {
        if (!function_exists('fastcgi_finish_request')) {
            return;
        }
        register_shutdown_function(static function () use ($work): void {
            fastcgi_finish_request();
            $work();
        });
    }

    private function signInLimit(): SignInLimit
    {
        $settings = $this->settings();
        return new SignInLimit($this->folder, $settings['sign_in_failures_per_address'], $settings['sign_in_window_minutes'] * 60, $this->clock, $this->limitBroken(...));
    }

    /**
     * Returns how many bytes one person may keep, as the settings say: 0 for no limit.
     */
    public function storageBytes(): int
    {
        return $this->settings()['storage_bytes'];
    }

    /**
     * Returns the two limits of a session, in seconds: the idle limit and the lifetime.
     *
     * @return array{0: int, 1: int}
     */
    private function limits(): array
    {
        $settings = $this->settings();
        return [$settings['session_idle_minutes'] * 60, $settings['session_lifetime_hours'] * 3600];
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function settings(): array
    {
        return $this->settings ??= Settings::read($this->shippedSettings, $this->deployerSettings);
    }

    /**
     * Tells whether a request sends back a session's token as Authorization: Bearer, compared in constant time.
     */
    private static function holdsToken(#[\SensitiveParameter] UserRequest $request, #[\SensitiveParameter] string $token): bool
    {
        $sent = $request->headers['authorization'] ?? '';
        return preg_match('/^Bearer\s+(\S+)\s*\z/i', $sent, $match) === 1 && hash_equals($token, $match[1]);
    }

    /**
     * Returns a display name as it is kept: the white space typed around it dropped; null when what is left is not one of the contract's shape, 1 to 100 characters with no control character.
     */
    private static function displayName(string $typed): ?string
    {
        static $shape = null;
        $shape ??= new Schema(UserRecognition::DISPLAY_NAME, 'a display name');
        $name = (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $typed);
        return $name !== '' && $shape->check($name) === [] ? $name : null;
    }
}
