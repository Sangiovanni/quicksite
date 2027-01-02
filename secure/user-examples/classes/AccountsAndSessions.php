<?php
/**
 * The example's first part: what it offers a request, who calls, themselves or
 * by an agent of theirs, the display names of the accounts it knows, and what
 * it answers at the account door.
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
 * exception. Connecting an agent and what follows are operations too, whose
 * work is AgentOperations'.
 *
 * A page and a preview (surface page) are a navigation, recognized by the
 * cookie alone; a request to the API (surface api) is someone only when
 * Authorization: Bearer holds the session's token as well, which a page of
 * another site can neither read nor send.
 *
 * An agent, a program a person connected (AgentTokens), is recognized on the
 * API by its own token alone: a bearer that begins as one does is read before
 * the cookie, and decides by itself. Whether it lives, has ended or never was,
 * the cookie sent beside it is not read, and is neither renewed nor cleared.
 *
 * What it tells the rest of an installation goes through the functions it
 * is built with, each doing nothing by default: the journal's line of an
 * account's event, the projects a person owns and what deletes them with
 * their account, the ones they belong to, what a deleted account leaves behind
 * here and elsewhere, and what runs once an answer is out. Built without the
 * one that says which projects are a person's, it knows no agents: it offers
 * none, and recognizes none. A test builds it on throwaway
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

    private readonly AgentTokens $agentTokens;

    private readonly Closure $clock;

    private readonly Closure $die;

    private readonly Closure $pause;

    private readonly Closure $trail;

    private readonly Closure $owned;

    private readonly Closure $deleteOwned;

    private readonly Closure $inUse;

    private readonly Closure $forget;

    private readonly Closure $gone;

    private readonly Closure $afterAnswer;

    private readonly ?Closure $projects;

    private readonly Closure $agentsKept;

    private readonly ?Closure $changesNothing;

    private readonly ?Closure $agentTakenBack;

    /** The settings, read once per request. */
    private ?array $settings = null;

    /** The work of the operations about agents, made on the first of them. */
    private ?AgentOperations $agents = null;

    /**
     * @param string|null $secure the secure folder: the installation's by default
     * @param string|null $dataFolder the example's data folder: <secure>/data/user-examples by default
     * @param string|null $shippedSettings the shipped settings file: the example's own by default
     * @param string|null $deployerSettings the deployer's settings file: <secure>/user/settings/accounts.php by default
     * @param (Closure(): int)|null $clock the time now, in whole seconds since 1970-01-01 UTC
     * @param (Closure(int): int)|null $die draws a number from 1 to the one given: the sweep runs on a 1
     * @param (Closure(int): void)|null $pause waits a number of seconds
     * @param (Closure(string, array<string, mixed>, ?string): void)|null $trail writes an account's event in the installation's journal: its name, its detail, and the account's user id when known
     * @param (Closure(string): list<array<string, mixed>>)|null $owned the projects a person owns, which block their account's deletion: `project`, `name`, `member_count`, `waiting_count`, and `blocked`, null for one that may be deleted with it, or why not
     * @param (Closure(string, bool=): array{failure: ?string, memberships: int, invitations: int})|null $forget takes a person out of every project, before their account goes, and with true once it is gone
     * @param (Closure(string): void)|null $gone is told of a person whose account is gone, for what the installation keeps of theirs elsewhere: nothing by default
     * @param (Closure(Closure): void)|null $afterAnswer runs a piece of work once the request's answer is out, or never when the server can't
     * @param (Closure(string, list<string>, Closure): array{outcome: string, project: string|null, deleted: list<array<string, mixed>>, aside?: list<array<string, mixed>>})|null $deleteOwned deletes all the projects a person owns, while they are the ones named, then runs the piece of work given, with whether every one went (RolesAndMemberships::deleteOwned()): by default it deletes none
     * @param (Closure(string): (string|null))|null $inUse makes ready, before the accounts' lock is taken, what taking a person out of every project will ask, and returns the first project of theirs that is in use, or null: null by default
     * @param (Closure(string): list<string>)|null $projects the ids of the projects that are a person's now, among which they choose an agent's: without it nobody connects an agent, and a token is nobody's
     * @param (Closure(): bool)|null $agentsKept tells whether the implementation that runs keeps UserAgentAccess: an entry that hands everything on to this one, and was written before agents, may lose the word that names one, and would take it for its person. Where it doesn't, none is offered and a token is nobody's. False by default: whoever builds this part says so
     * @param (Closure(string): bool)|null $changesNothing tells whether a role lets an agent change nothing, which the list of a person's agents says of the roles offered: without it the list doesn't say it
     * @param (Closure(string, string): void)|null $agentTakenBack is told, by its person's user id and its own id, of an agent whose token is dead: taken back while the agent goes on, before anybody has the code of the next one, or ended by its person or by itself. Nobody by default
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
        ?Closure $deleteOwned = null,
        ?Closure $inUse = null,
        ?Closure $projects = null,
        ?Closure $agentsKept = null,
        ?Closure $changesNothing = null,
        ?Closure $agentTakenBack = null,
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
        $this->agentTokens = new AgentTokens($this->folder, $this->clock, $this->settings(...), $this->standing(...), $this->agentEnded(...));
        $this->die = $die ?? static fn (int $sides): int => random_int(1, $sides);
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->trail = $trail ?? static function (string $event, array $detail, ?string $userId): void {
        };
        $this->owned = $owned ?? static fn (string $userId): array => [];
        $this->deleteOwned = $deleteOwned ?? static fn (string $userId, array $shown, Closure $then): array => ['outcome' => 'changed', 'project' => null, 'deleted' => []];
        $this->inUse = $inUse ?? static fn (string $userId): ?string => null;
        $this->forget = $forget ?? static fn (string $userId, bool $gone = false): array => ['failure' => null, 'memberships' => 0, 'invitations' => 0];
        $this->gone = $gone ?? static function (string $userId): void {
        };
        $this->afterAnswer = $afterAnswer ?? self::onceAnswered(...);
        $this->projects = $projects;
        $this->agentsKept = $agentsKept ?? static fn (): bool => false;
        $this->changesNothing = $changesNothing;
        $this->agentTakenBack = $agentTakenBack;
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
        if ($any && $this->agentsOffered()) {
            array_push($operations, 'listAgentTokens', 'createAgentToken', 'connectAgent', 'confirmAgent', 'refuseAgent', 'revokeAgentToken', 'reconnectAgentToken', 'removeAgentToken', 'setAgentBudget', 'setAgentDefaults');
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
        // An agent's token decides alone, whatever it is worth: a cookie beside it is somebody's own session, which a
        // program that calls for them neither uses, nor keeps alive, nor ends. A page is recognized by the cookie alone.
        $token = $request->surface === 'api' ? $request->agentToken() : null;
        if ($token !== null) {
            $known = $this->projects !== null && ($this->agentsKept)() ? $this->agentTokens->recognize($token, $request) : null;
            return $known === null ? $nobody : $known + $nobody;
        }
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
     * Signs a person out everywhere: their account's generation raised, which ends every session and every agent of theirs at its next request, then this session removed and its cookie cleared.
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
        $this->agentsEnded($userId);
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
     * the account, and every agent of theirs, ends at its next request.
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
        $this->agentsEnded($userId);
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
     * one of either is refused alike: the answer never says which.
     *
     * A person who owns projects is refused, with those projects: deleting its
     * only owner would leave a project nobody can own or delete. The refusal
     * tells apart those that may be deleted with the account, where nobody
     * else is, and those to settle first (`sole_owner`). With `$projects`, the
     * list they were shown and agreed to, the first go with the account, and
     * only while nothing is left to settle. It proves what they saw, and
     * decides nothing: the server makes its own list again, and refuses when
     * it is another one (`projects_changed`), nothing deleted. A project in
     * use is `project_busy`, nothing deleted either.
     *
     * All of it is decided under the accounts' lock: a project made, or handed
     * to them, meanwhile waits, and finds nobody. The same is looked at once
     * before that lock is taken, so that most refusals take none, and what a
     * change cut short left, or a roster in use, is waited for while nobody
     * waits behind. When a file can't be written
     * once projects are gone, the account stays and the refusal names them,
     * `deleted_projects`; and `set_aside`, in the rare case where a project that
     * was to come back could not.
     *
     * @param list<string> $projects the ids of the projects to delete with it, as the person was shown them; none to delete none
     * @return array<string, mixed>
     */
    public function deleteAccount(string $userId, #[\SensitiveParameter] string $password, string $login, #[\SensitiveParameter] UserRequest $request, array $projects = []): array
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

        $projects = array_values(array_unique($projects));
        sort($projects, SORT_STRING);
        $refusal = $this->looked($userId, $projects);
        if ($refusal !== null) {
            return $refusal;
        }
        // Whoever makes somebody the owner of a project holds this lock (whileThere()): from here to the account's end, nobody can.
        $release = $this->accounts->hold();
        try {
            $answer = $this->deleteWith($userId, $checked, $projects, $release);
        } finally {
            $release();
        }
        if (isset($answer['refused'])) {
            return $answer;
        }
        try {
            return ['cookies' => $this->endSession($request)] + $answer;
        } catch (RuntimeException) {
            // The account is deleted: a session file that could not be removed names nobody any more.
            return ['cookies' => [Sessions::cleared(Sessions::cookieName($request->https))]] + $answer;
        }
    }

    /**
     * Looks at a deletion before the accounts' lock is taken: the refusal there would be, or null when everything of theirs is ready for it. It decides nothing else: all of it is looked at again under the lock.
     *
     * A list that is another one is for the lock to say: the same deletion sent
     * twice finds no project left, the first one being at work, and nobody once
     * it has ended. A project that is not theirs, and in use, is not named:
     * somebody only proposed in one was told nothing of it.
     *
     * @param list<string> $projects the ids sent, sorted, each once
     * @return array<string, mixed>|null
     */
    private function looked(string $userId, array $projects): ?array
    {
        $lists = self::projectLists(($this->owned)($userId));
        $refusal = self::listsRefuse($lists, $projects);
        if ($refusal !== null) {
            return $refusal['refused'] === 'projects_changed' ? null : $refusal;
        }
        $inUse = ($this->inUse)($userId);
        return match (true) {
            $inUse === null => null,
            in_array($inUse, $projects, true) => self::busy($lists, $inUse),
            default => ['refused' => 'detach_failed'],
        };
    }

    /**
     * Decides whether an account whose password was just checked goes, with the projects its owner agreed to delete, and deletes them, the accounts' lock held: `deleted_projects` when there were some, or a refusal.
     *
     * @param list<string> $projects the ids sent, sorted, each once
     * @param Closure(): void $release lets the accounts' lock go
     * @return array<string, mixed>
     */
    private function deleteWith(string $userId, #[\SensitiveParameter] string $checked, array $projects, Closure $release): array
    {
        if (($this->accounts->find($userId)['password_hash'] ?? null) !== $checked) {
            // Deleted meanwhile, or its password changed: the one just checked is no longer the account's.
            return ['refused' => 'refused'];
        }
        $lists = self::projectLists(($this->owned)($userId));
        $refusal = self::listsRefuse($lists, $projects);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($projects === []) {
            return $this->end($userId, $release) ?? [];
        }
        $refusal = null;
        $went = ($this->deleteOwned)($userId, $projects, function (bool $all) use ($userId, $projects, $release, &$refusal): void {
            try {
                $refusal = $all ? $this->end($userId, $release, $projects) : null;
            } catch (RuntimeException) {
                // Said in PHP's error log. The projects are gone: the answer has to say so.
                $refusal = ['refused' => 'detach_failed'];
            } finally {
                // Whatever came of it: the files go next, and nobody waits for them.
                $release();
            }
        });
        $gone = ($went['deleted'] === [] ? [] : ['deleted_projects' => $went['deleted']]) + (($went['aside'] ?? []) === [] ? [] : ['set_aside' => $went['aside']]);
        $refusal = match ($went['outcome']) {
            'deleted' => $refusal,
            'changed' => ['refused' => 'projects_changed', 'detail' => self::projectLists(($this->owned)($userId))],
            'busy' => self::busy($lists, (string) $went['project']),
            default => ['refused' => 'detach_failed'],
        };
        return $refusal === null ? $gone : ['refused' => $refusal['refused'], 'detail' => ($refusal['detail'] ?? []) + $gone];
    }

    /**
     * Returns a person's projects as the refusals of a deletion list them: every one they own; those that may be deleted with the account; those to settle first, each with why.
     *
     * @param list<array<string, mixed>> $owned
     * @return array{owned_projects: list<array<string, mixed>>, deletable_projects: list<array<string, mixed>>, blocking_projects: list<array<string, mixed>>}
     */
    private static function projectLists(array $owned): array
    {
        $lists = ['owned_projects' => [], 'deletable_projects' => [], 'blocking_projects' => []];
        foreach ($owned as $project) {
            $row = array_intersect_key($project, ['project' => 1, 'name' => 1, 'member_count' => 1]);
            $lists['owned_projects'][] = $row;
            // A list that doesn't say whether a project may go with the account, one of a function written before it did, lets none go.
            $blocked = array_key_exists('blocked', $project) ? $project['blocked'] : (($project['member_count'] ?? 1) > 1 ? 'members' : 'not_allowed');
            if ($blocked === null) {
                $lists['deletable_projects'][] = ['project' => $project['project'], 'name' => $project['name'], 'waiting_count' => $project['waiting_count'] ?? 0];
            } else {
                $lists['blocking_projects'][] = $row + ['reason' => $blocked];
            }
        }
        return $lists;
    }

    /**
     * Returns the refusal a person's projects make, given the list they agreed to, or null: `projects_changed` when it is not the server's; `sole_owner` while one is to be settled first, or none was agreed to.
     *
     * @param array<string, list<array<string, mixed>>> $lists projectLists()
     * @param list<string> $projects the ids sent, sorted, each once
     * @return array{refused: string, detail: array<string, mixed>}|null
     */
    private static function listsRefuse(array $lists, array $projects): ?array
    {
        $deletable = array_column($lists['deletable_projects'], 'project');
        sort($deletable, SORT_STRING);
        if ($projects !== [] && $projects !== $deletable) {
            return ['refused' => 'projects_changed', 'detail' => $lists];
        }
        if ($lists['blocking_projects'] !== [] || $projects !== $deletable) {
            return ['refused' => 'sole_owner', 'detail' => $lists];
        }
        return null;
    }

    /**
     * Returns the refusal of a project of theirs that is in use, with its id and its name.
     *
     * @param array<string, list<array<string, mixed>>> $lists projectLists()
     * @return array{refused: string, detail: array<string, mixed>}
     */
    private static function busy(array $lists, string $project): array
    {
        return ['refused' => 'project_busy', 'detail' => ['project' => $project, 'name' => array_column($lists['owned_projects'], 'name', 'project')[$project] ?? $project]];
    }

    /**
     * Ends the account of somebody who owns no project any more, the accounts' lock held: null, or a refusal.
     *
     * The person is taken out of every project, and only once that is done is
     * the account removed. The lock is let go then, and they are taken out
     * once more, for what was written about them between the two, or is being
     * written by a change that found the account just before it went: from the
     * account's end on, a change finds nobody under its id. Then their own
     * list of contacts goes, and their line in everybody else's, and the file
     * of their agents, whose tokens stand for nobody already; a file that
     * can't be written then is said in PHP's error log, and the account is
     * deleted all the same. So is what the installation keeps of the person
     * elsewhere, told that they are gone.
     *
     * @param Closure(): void $release lets the accounts' lock go
     * @param list<string> $deleted the ids of the projects deleted with it, for the journal
     * @return array<string, mixed>|null
     */
    private function end(string $userId, Closure $release, array $deleted = []): ?array
    {
        $forgotten = ($this->forget)($userId);
        if ($forgotten['failure'] !== null) {
            return ['refused' => 'detach_failed'];
        }
        $this->accounts->change(static fn (array $accounts): array => [array_values(array_filter($accounts, static fn (array $held): bool => $held['user_id'] !== $userId)), null]);
        $release();
        try {
            $late = ($this->forget)($userId, true);
        } catch (RuntimeException) {
            // Said in PHP's error log by the memberships: the account is deleted all the same.
            $late = ['memberships' => 0, 'invitations' => 0];
        }
        $this->contacts->forget($userId);
        $this->agentTokens->forget($userId);
        ($this->gone)($userId);
        ($this->trail)('account.deleted', [
            'memberships_removed' => $forgotten['memberships'] + $late['memberships'],
            'invitations_removed' => $forgotten['invitations'] + $late['invitations'],
        ] + ($deleted === [] ? [] : ['projects_deleted' => $deleted]), $userId);
        return null;
    }

    /**
     * Runs a piece of work while an account can't be deleted, under the accounts' lock, and tells whether there was one: for what must never be left to nobody, as a project's ownership.
     *
     * @param Closure(): void $work
     * @throws RuntimeException when the lock can't be taken, or the work throws it
     */
    public function whileThere(string $userId, Closure $work): bool
    {
        return $this->accounts->change(static function (array $accounts) use ($userId, $work): array {
            $there = in_array($userId, array_column($accounts, 'user_id'), true);
            if ($there) {
                $work();
            }
            return [null, $there];
        });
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
     * Returns the operations about a person's agents, on this part's store and journal.
     */
    public function agents(): AgentOperations
    {
        return $this->agents ??= new AgentOperations($this->agentTokens, $this->projects ?? static fn (string $userId): array => [], $this->trail, $this->clock, changesNothing: $this->changesNothing, takenBack: $this->agentTakenBack);
    }

    /**
     * Returns what one of a person's agents was given, its role and its projects, or null when its token does not live: as things are now, whatever this request read before.
     *
     * @return array{role: string, projects: list<string>}|null
     * @throws RuntimeException when a file can't be read
     */
    public function agentGiven(string $userId, string $agent): ?array
    {
        return $this->projects === null ? null : $this->agentTokens->given($userId, $agent);
    }

    /**
     * Ends an agent, at its own request, and writes it in the journal; one that has ended already changes nothing.
     *
     * @throws RuntimeException when its file can't be read or written, or the lock taken
     */
    public function disconnectAgent(string $userId, string $agent): void
    {
        if ($this->agentTokens->end($userId, $agent, 'itself')) {
            ($this->trail)('agent.changed', ['action' => 'ended_itself', 'agent' => $agent], $userId);
            if ($this->agentTakenBack !== null) {
                ($this->agentTakenBack)($userId, $agent);
            }
        }
    }

    /**
     * Takes out of their files the agents that ended more than thirty days ago, and those of an account that is gone; returns how many went, or would go when $dryRun is true.
     *
     * @throws RuntimeException when the folder can't be read, or a file can't be written or removed
     */
    public function sweepAgents(bool $dryRun = false): int
    {
        return $this->agentTokens->sweep($dryRun);
    }

    /**
     * Returns how many people have a file of agents here.
     */
    public function agentFiles(): int
    {
        return $this->agentTokens->count();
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
     * Runs the sweeps, the sessions' and the agents', on one sign-in in `sweep_one_in`, once its answer is out: they can neither delay nor change the sign-in that drew them.
     */
    private function maybeSweep(): void
    {
        $one = $this->settings()['sweep_one_in'];
        if ($one < 1 || ($this->die)($one) !== 1) {
            return;
        }
        ($this->afterAnswer)(function (): void {
            foreach ([$this->sweep(...), $this->sweepAgents(...)] as $sweep) {
                try {
                    $sweep();
                } catch (\Throwable) {
                    // Said in PHP's error log by Files: the next pass tries again.
                }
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
     * Tells whether a person may connect an agent here: the setting is on, this part was told which projects are a person's, and the implementation that runs says what agents may do.
     */
    private function agentsOffered(): bool
    {
        return $this->projects !== null && $this->settings()['agent_tokens'] && ($this->agentsKept)();
    }

    /**
     * Writes in the journal an end of an agent that nobody asked for, the first time it is seen: a time that passed, a step of its connection that ran out, or its account's generation. With its own time, since the line has that of whichever request saw it, which may be somebody else's.
     */
    private function agentEnded(string $userId, string $agent, string $by, int $at): void
    {
        ($this->trail)('agent.changed', ['action' => 'ended_' . $by, 'agent' => $agent, 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', $at)], $userId);
    }

    /**
     * Writes that a person's agents ended with their account's generation, which has ended them already: a file that can't be written is said in PHP's error log, and stops nothing.
     */
    private function agentsEnded(string $userId): void
    {
        try {
            $this->agentTokens->settle($userId);
        } catch (RuntimeException) {
            // Said in PHP's error log by Files: the list will say it at its next reading.
        }
    }

    /**
     * Returns an account's generation and whether it is active, or null when no account has the id: from what the request read already, or with $now true from the accounts read again.
     *
     * @return array{generation: int, active: bool}|null
     */
    private function standing(string $userId, bool $now): ?array
    {
        if ($now) {
            $this->accounts->fresh();
        }
        $account = $this->accounts->find($userId);
        return $account === null ? null : ['generation' => $account['generation'], 'active' => $account['status'] === 'active'];
    }

    /**
     * @return array<string, bool|int|string|list<int>|null>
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
