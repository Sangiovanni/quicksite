<?php
/**
 * The user interface, as the engine's own code reaches it.
 *
 * Everything the engine knows about who calls, it learns from the user
 * interface: PHP interfaces (<secure>/src/classes/user/User*.php) that an
 * implementation keeps, the example's in <secure>/user-examples/ or a
 * deployer's own in <secure>/user/. The engine's one caller of it is
 * QuickSite\People; this file is how an entry file, a command and a page
 * use that caller.
 *
 *   qs_user_boot()   what an entry file calls once, before it reads anything
 *                    of the request: it finds and checks the implementation,
 *                    asks what it offers the request and who calls, and sends
 *                    the cookies the answer asks for. A fault of the
 *                    implementation answers the crash answer, there and then.
 *   qs_user_boot_by_pass()
 *                    the same on a project's own host, where the user interface
 *                    is never asked who calls: a pass of the engine's says it.
 *   qs_user_take_pass()
 *                    on an installation of one address, for a page of a project,
 *                    once the user interface has named nobody: an agent's pass
 *                    says that it reads.
 *   qs_caller_id()   who calls: the user id identify() answered, or null.
 *                    Never a value a client sent.
 *   qs_caller_agent()
 *                    the agent identify() named beside them, a program that
 *                    calls for them and may do less than they may; null when a
 *                    person calls.
 *   qs_user_ask()    what every question after that goes through, but the
 *                    account door's, which catches its own faults: a fault
 *                    answers the same crash answer. Which commands the caller
 *                    may run is asked through it (AuthManagement.php,
 *                    qs_caller_allowed()), and so are people's names.
 *   qs_caller_projects()
 *                    the caller's projects, and the one they selected: asked
 *                    once for the request, and read by everything that lists
 *                    them, opens one or shows one. An agent's are those of its
 *                    person's it is limited to (qs_caller_agent_projects()).
 *   qs_user_tell()   how the engine tells the user interface that a project
 *                    was created, or is gone: a fault undoes what was done on
 *                    the disk before the crash answer goes out.
 *   qs_user_note()   how the engine tells it what changes no answer, whatever
 *                    comes of it: what a project or a person holds on the disk.
 *   qs_person_kept(), qs_person_gone()
 *                    what an implementation that deletes a person asks the
 *                    engine: what it keeps of theirs outside any project; then,
 *                    once they are gone, that it goes too, and what is left.
 *                    Their projects are deleted before, by qs_projects_delete()
 *                    (projectDeletion.php).
 *   qs_agent_previews_end()
 *                    what an implementation tells the engine as it takes an
 *                    agent's credential back while the agent keeps its id: the
 *                    pages that credential opened are closed.
 *   qs_person_names(), qs_person_ref()
 *                    the display names the user interface answers for user
 *                    ids: how a page and an answer name somebody they hold
 *                    the id of.
 *
 * PRE-INIT SAFE: needs SECURE_FOLDER_PATH and nothing else of init.php, so the
 * previews' gate can call it before the rest of the engine is bound.
 */

declare(strict_types=1);

// The one scheme test (qs_request_is_https()), which every cookie's Secure asks.
require_once __DIR__ . '/requestRuntime.php';
// The crash answer, in each surface's own shape (qs_fatal_respond()).
require_once __DIR__ . '/errorHygiene.php';
// The one shape of a project's id (is_valid_project_name()), which holds no state of the installation.
require_once __DIR__ . '/PathManagement.php';

foreach (['UserCapabilities', 'UserRecognition', 'UserAccess', 'UserAccounts', 'UserStars', 'UserPreferences', 'UserMemberships', 'UserStorage',
          'UserAgentAccess', 'UserRequest', 'UserContractException', 'Schema', 'People', 'Caller'] as $__qsUserClass) {
    require_once __DIR__ . '/../classes/user/' . $__qsUserClass . '.php';
}
unset($__qsUserClass);

if (!function_exists('qs_people')) {
    /**
     * The request's one caller of the user interface, built the first time it is asked for: it reads the deployer's folder, <secure>/user, then the example's, <secure>/user-examples.
     */
    function qs_people(): \QuickSite\People
    {
        static $people = null;
        return $people ??= new \QuickSite\People(SECURE_FOLDER_PATH . '/user', SECURE_FOLDER_PATH . '/user-examples');
    }
}

if (!function_exists('qs_user_request')) {
    /**
     * What the engine hands the user interface about this request: its surface, whether it came over HTTPS, the headers the client sent, its cookies and the client's address.
     *
     * Whether the request came over HTTPS is the one scheme test's answer
     * (qs_request_is_https()): the web server's word, and a proxy's only where
     * the deployment declares it. The address is the web server's REMOTE_ADDR
     * alone. A header such as X-Forwarded-For is handed over as a header among
     * the others, and decides neither.
     *
     * A header is read from PHP's HTTP_<NAME> value, its underscores as
     * hyphens, in lower case; Content-Type and Content-Length, which PHP holds
     * without HTTP_; and Authorization where the web server keeps it out of
     * HTTP_AUTHORIZATION (after a rewrite, or under Apache's module). A cookie
     * is read from the Cookie header as it was sent, nothing decoded: of two
     * cookies of one name, the first.
     *
     * A page's request is handed over with no Authorization, whoever sent it
     * and whatever it holds: no page is decided by one
     * (QuickSite\UserRecognition::identify()). The rest of it is as it came.
     *
     * @param string $surface api for a command and the panel's JSON endpoint, page for a panel page and a project's preview
     * @param bool $credentials false hands over neither its cookies nor its Authorization, wherever they stand: on a project's own host both are the site's visitor's, and none of the user interface's business
     */
    function qs_user_request(string $surface, bool $credentials = true): \QuickSite\UserRequest
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && is_string($value) && strlen($key) > 5 && strncmp($key, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (is_string($_SERVER[$key] ?? null) && $_SERVER[$key] !== '') {
                $headers[$name] = $_SERVER[$key];
            }
        }
        if (($headers['authorization'] ?? '') === '') {
            $authorization = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if ((!is_string($authorization) || $authorization === '') && function_exists('apache_request_headers')) {
                $sent = apache_request_headers();
                $authorization = is_array($sent) ? ($sent['Authorization'] ?? $sent['authorization'] ?? null) : null;
            }
            if (is_string($authorization) && $authorization !== '') {
                $headers['authorization'] = $authorization;
            } else {
                unset($headers['authorization']);
            }
        }
        if ($surface === 'page') {
            unset($headers['authorization']);
        }
        ksort($headers, SORT_STRING);

        $cookies = [];
        $sent = $_SERVER['HTTP_COOKIE'] ?? '';
        foreach (explode(';', is_string($sent) ? $sent : '') as $pair) {
            $parts = explode('=', $pair, 2);
            $name = trim($parts[0], " \t");
            if (count($parts) === 2 && $name !== '' && !array_key_exists($name, $cookies)) {
                $cookies[$name] = trim($parts[1], " \t");
            }
        }

        if (!$credentials) {
            unset($headers['authorization'], $headers['cookie']);
            $cookies = [];
        }

        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        return new \QuickSite\UserRequest($surface, qs_request_is_https(), $headers, $cookies, is_string($address) ? $address : '');
    }
}

if (!function_exists('qs_user_boot')) {
    /**
     * Asks the user interface about this request, once: finds the implementation and checks it, asks what it offers the request, then who calls, and queues the cookies the answer asks for, which go out with the request's answer, whatever it is.
     *
     * An entry file calls it before it reads anything of the request, so that
     * an implementation that can't be used, or a wrong answer, stops every
     * request with the crash answer of the entry's own shape, a public command
     * included. Called again in the same request, it does nothing.
     *
     * @param string $surface api for a command and the panel's JSON endpoint, page for a panel page and a project's preview
     * @param string $crashShape the shape of the entry's crash answer, one of the QS_FATAL_SHAPE_* constants
     */
    function qs_user_boot(string $surface, string $crashShape): void
    {
        if (\QuickSite\Caller::current() !== null) {
            return;
        }
        // Kept for a fault of any later question (qs_user_ask()).
        qs_user_crash_shape($crashShape);
        try {
            $caller = \QuickSite\Caller::identify(qs_people(), qs_user_request($surface));
        } catch (\Throwable $fault) {
            qs_user_crash($fault, $crashShape);
        }
        if ($caller->agent !== null) {
            // The credential an agent comes with is noted: what was asked with another opens nothing more.
            require_once __DIR__ . '/previewPass.php';
            qs_agent_passes_follow($caller);
        }
        if (headers_sent()) {
            return;
        }
        foreach ($caller->people->cookies($caller->userRequest) as $cookie) {
            header('Set-Cookie: ' . \QuickSite\People::cookieLine($cookie, $caller->userRequest->https), false);
        }
    }
}

if (!function_exists('qs_user_boot_by_pass')) {
    /**
     * As qs_user_boot(), for a request at a project's own host: finds the implementation and checks it, asks what it offers the request, then takes the caller from the pass the request carries (QuickSite\Caller::fromPass()).
     *
     * The user interface is not asked who calls there: its session is a
     * cookie of the panel's host, and it could write none on this one that
     * would mean anything. It is handed neither the request's cookies nor its
     * Authorization, which are the site's own there, and no cookie of its is
     * written.
     *
     * @param \Closure(): (array{user_id: string, agent: string|null}|null) $holder whom the request's pass stands for (qs_pass_holder()), or null
     * @param string $crashShape the shape of the entry's crash answer, one of the QS_FATAL_SHAPE_* constants
     */
    function qs_user_boot_by_pass(\Closure $holder, string $crashShape): void
    {
        qs_user_crash_shape($crashShape);
        try {
            \QuickSite\Caller::fromPass(qs_people(), qs_user_request('page', false), $holder);
        } catch (\Throwable $fault) {
            qs_user_crash($fault, $crashShape);
        }
    }
}

if (!function_exists('qs_user_take_pass')) {
    /**
     * Makes the agent a pass stands for the caller of a request the user interface has just named nobody in (QuickSite\Caller::takePass()): for a page of a project on an installation of one address, and nowhere else (surfaceB.php).
     *
     * A fault answers the entry's crash answer: nobody else becomes the caller by it.
     *
     * @param array{user_id: string, agent: string|null} $holder whom the pass stands for (qs_pass_holder())
     */
    function qs_user_take_pass(array $holder): void
    {
        try {
            \QuickSite\Caller::takePass($holder);
        } catch (\Throwable $fault) {
            qs_user_crash($fault, qs_user_crash_shape());
        }
    }
}

if (!function_exists('qs_caller_id')) {
    /**
     * Who calls this request: the user id the user interface answered, or null for nobody, and null where no request was asked about (a tool, a script).
     *
     * It is the engine's only word on whose request this is: a user id, a role
     * or a category a client sends is never read for it. An agent may be calling
     * for that person, which qs_caller_agent() says.
     */
    function qs_caller_id(): ?string
    {
        return \QuickSite\Caller::current()?->userId;
    }
}

if (!function_exists('qs_caller_agent')) {
    /**
     * The agent that calls for the caller, as the user interface named it beside them; null when a person calls, for nobody, and where no request was asked about (a tool, a script).
     *
     * An agent is a program a person let call for them with a credential of
     * their own account: qs_caller_id() is that person's then, and the agent
     * may do less than they may. Code about what is a person's own, their
     * account, their snippets, what their panel keeps for them, asks this and
     * refuses it. Which commands it may run and which projects it reaches need
     * no look here: qs_caller_allowed() and qs_caller_projects() count it.
     *
     * @return array{id: string, name: string, budget: int|null}|null
     */
    function qs_caller_agent(): ?array
    {
        return \QuickSite\Caller::current()?->agent;
    }
}

if (!function_exists('qs_caller_agent_projects')) {
    /**
     * The projects the caller's agent is limited to, as ids, sorted; null when no agent calls, a person having no such limit.
     *
     * Asked once and kept for the request. The two functions that say what the
     * caller reaches hold an agent to it: qs_caller_projects() lists no other
     * project, and qs_caller_allowed() allows no command in another, whatever
     * the user interface answers about that command. It may name one that isn't
     * the person's: that opens nothing, since both ask about the person too.
     *
     * @param bool $forget drop what was kept and answer nothing: qs_caller_allowed() is asking again after a wait
     * @return list<string>|null
     */
    function qs_caller_agent_projects(bool $forget = false): ?array
    {
        static $answered = null;
        if ($forget) {
            return $answered = null;
        }
        $agent = qs_caller_agent();
        if ($agent === null) {
            return null;
        }
        return $answered ??= qs_user_ask(static fn (\QuickSite\People $people): array => $people->agentProjects((string) qs_caller_id(), $agent['id']));
    }
}

if (!function_exists('qs_switch_to_asked')) {
    /**
     * Whether a command that makes a project is asked, by its `switch_to`, to make it the one its caller's panel edits: never for an agent: it makes the project, and the one its person selected stays the one selected.
     *
     * @param array<array-key, mixed> $params the command's parameters
     */
    function qs_switch_to_asked(array $params): bool
    {
        return qs_caller_agent() === null && filter_var($params['switch_to'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}

if (!function_exists('qs_agent_token_check')) {
    /**
     * The check an agent's token ends with, from all that stands before it, the token's mark and its last separator included: the first six hexadecimal characters, in lower case, of the SHA-256 of it (QuickSite\UserAgentAccess).
     *
     * An implementation whose tokens take the mark asks this as it makes one.
     * Anybody can compute it from what they hold: it proves nothing, and says
     * whether a token was copied as it was given.
     */
    function qs_agent_token_check(#[\SensitiveParameter] string $before): string
    {
        return substr(hash('sha256', $before), 0, \QuickSite\UserAgentAccess::AGENT_TOKEN_CHECK);
    }
}

/** The 401 to nobody whose bearer is an agent's token copied wrongly (qs_agent_token_miscopied()): its code and its sentence, the same for a command and at the account door. */
const QS_AGENT_TOKEN_MISCOPIED = ['auth.token_miscopied', 'This token was copied wrongly: read it again where it is kept, and send it whole.'];

if (!function_exists('qs_agent_token_miscopied')) {
    /**
     * Whether the bearer this request sent is an agent's token copied wrongly: it begins with the mark, and doesn't end with the check of what stands before it, or is too short to hold one.
     *
     * Asked where nobody is recognized, to say which 401 it is. It reads what
     * was sent and nothing else, never what the user interface found: a token
     * that lives, one that ended and one that never was, each copied wrongly,
     * read alike. A space inside one is a wrong copy too
     * (QuickSite\UserRequest::agentToken()).
     */
    function qs_agent_token_miscopied(): bool
    {
        $bearer = \QuickSite\Caller::current()?->userRequest->agentToken();
        if ($bearer === null) {
            return false;
        }
        $mark = \QuickSite\UserAgentAccess::AGENT_TOKEN_MARK;
        $check = \QuickSite\UserAgentAccess::AGENT_TOKEN_CHECK;
        return strlen($bearer) < strlen($mark) + $check
            || !hash_equals(qs_agent_token_check(substr($bearer, 0, -$check)), substr($bearer, -$check));
    }
}

if (!function_exists('qs_caller_token')) {
    /**
     * The token the user interface answered for a page served to the caller, which the page's script sends back as Authorization: Bearer; null for nobody, and when the implementation answers none.
     */
    function qs_caller_token(): ?string
    {
        return \QuickSite\Caller::current()?->token;
    }
}

if (!function_exists('qs_user_offers')) {
    /**
     * What the user interface offers this request, as it answered the engine: the operations on now, by the names the account door answers them under; whether the first account still waits; where to sign in elsewhere; whether registering asks for a login; where a person's account is elsewhere.
     *
     * A page is shown, and a part of it drawn, only while what it needs is
     * offered: the panel reads this as it draws. Where no request was asked
     * about (a tool, a script), nothing is offered.
     *
     * @return array{operations: list<string>, first_run: bool, sign_in_elsewhere: string|null, login_chosen: bool, account_elsewhere: string|null}
     */
    function qs_user_offers(): array
    {
        return \QuickSite\Caller::current()?->offers
            ?? ['operations' => [], 'first_run' => false, 'sign_in_elsewhere' => null, 'login_chosen' => false, 'account_elsewhere' => null];
    }
}

if (!function_exists('qs_user_offered')) {
    /**
     * Whether the user interface offers this request an operation, by the name the account door answers it under.
     */
    function qs_user_offered(string $operation): bool
    {
        return in_array($operation, qs_user_offers()['operations'], true);
    }
}

if (!function_exists('qs_user_crash_shape')) {
    /**
     * The shape of the request's crash answer: the one its entry file gave qs_user_boot(), and a command's while none is given.
     *
     * @param string|null $given the shape to keep for the rest of the request, one of the QS_FATAL_SHAPE_* constants
     */
    function qs_user_crash_shape(?string $given = null): string
    {
        static $shape = QS_FATAL_SHAPE_ENVELOPE;
        return $shape = $given ?? $shape;
    }
}

if (!function_exists('qs_user_ask')) {
    /**
     * Asks the user interface a question, once the request has its caller, and returns the checked answer; a fault answers the crash answer, in the entry's own shape, and ends the request.
     *
     * A wrong answer is an exception of QuickSite\People. Left to PHP, it
     * would end the request with a trace that may hold the values of its
     * arguments, so every question after qs_user_boot() is asked through
     * here; the account door's alone are caught there. The implementation asked is the one that recognized the caller:
     * one object answers a request from its first question to its last. A page
     * asks what it needs before it writes its first byte, while the crash
     * page can still be answered whole.
     *
     * @param callable(\QuickSite\People): mixed $question
     */
    function qs_user_ask(callable $question): mixed
    {
        try {
            return $question(\QuickSite\Caller::current()?->people ?? qs_people());
        } catch (\Throwable $fault) {
            qs_user_crash($fault, qs_user_crash_shape());
        }
    }
}

if (!function_exists('qs_user_cookies_send')) {
    /**
     * Sends the cookies the user interface asked for since the request had $sent of them, each as the engine writes one, and returns them: an operation's, once it has answered. identify()'s went out as the user interface was asked.
     *
     * @return list<array{name: string, value: string, max_age: int}>
     */
    function qs_user_cookies_send(\QuickSite\Caller $caller, int $sent): array
    {
        $asked = array_slice($caller->people->cookies($caller->userRequest), $sent);
        foreach ($asked as $cookie) {
            header('Set-Cookie: ' . \QuickSite\People::cookieLine($cookie, $caller->userRequest->https), false);
        }
        return $asked;
    }
}

if (!function_exists('qs_user_tell')) {
    /**
     * Tells the user interface that something happened to a project; when that faults, undoes what the engine did before it told, then answers the crash answer and ends the request.
     *
     * qs_user_ask() ends the request at a fault, and what was done on the disk
     * would stay: a folder nobody owns, or a project hidden from everybody.
     *
     * @param callable(\QuickSite\People): void $tell
     * @param callable(): void $undo what puts the disk back as it was; it must not throw
     */
    function qs_user_tell(callable $tell, callable $undo): void
    {
        try {
            $tell(\QuickSite\Caller::current()?->people ?? qs_people());
        } catch (\Throwable $fault) {
            $undo();
            qs_user_crash($fault, qs_user_crash_shape());
        }
    }
}

if (!function_exists('qs_user_note')) {
    /**
     * Tells the user interface something that changes no answer: a fault leaves the request as it was, and one line in PHP's error log.
     *
     * @param callable(\QuickSite\People): void $tell
     */
    function qs_user_note(callable $tell): void
    {
        try {
            $tell(\QuickSite\Caller::current()?->people ?? qs_people());
        } catch (\Throwable $fault) {
            error_log('QuickSite: ' . qs_user_fault_line($fault));
        }
    }
}

/**
 * What the engine keeps of a person outside any project, by the words
 * qs_person_kept() and qs_person_gone() answer:
 *
 *   snippets  the snippets they saved for themselves
 *   previews  what opens their projects' previews, on the projects' own hosts
 *             for them and everywhere for their agents: passes and tickets, each
 *             of which ends by itself within the hour, and what is noted of an
 *             agent, which opens nothing and goes within about two
 *   rates     how many commands and uploads they sent in the current windows
 *
 * The words may grow with what QuickSite does: one you do not know is
 * something kept, as these are.
 *
 * Two things stay, are in neither answer, and hold their user id and no name:
 * the lines of the commands' history, a project's or the installation's, and
 * those of the security trail, which say what was done and when.
 */
const QS_PERSON_KEPT = ['snippets', 'previews', 'rates'];

if (!function_exists('qs_person_kept')) {
    /**
     * Returns what the engine keeps of a person outside any project, as words of QS_PERSON_KEPT: none when it keeps nothing. It changes nothing.
     *
     * It is the question an implementation asks before it deletes somebody,
     * and may ask again after. What can't be looked at, in a folder the server
     * closed, is answered as kept. Of their projects it says nothing: who owns
     * one is the implementation's to know.
     *
     * @return list<string>
     */
    function qs_person_kept(string $userId): array
    {
        if (!\QuickSite\People::isUserId($userId)) {
            return [];
        }
        require_once __DIR__ . '/SnippetManagement.php';
        require_once __DIR__ . '/previewPass.php';
        require_once __DIR__ . '/quota.php';
        clearstatcache();
        $snippets = getPersonalSnippetsPath($userId);
        return array_keys(array_filter([
            'snippets' => is_dir($snippets) || is_link($snippets) || !qs_personal_snippets_open($snippets),
            'previews' => qs_passes_kept($userId),
            'rates' => qs_rate_store_names($userId) !== [],
        ]));
    }
}

if (!function_exists('qs_person_gone')) {
    /**
     * Removes what the engine keeps of a person outside any project, and returns what is left of it, as words of QS_PERSON_KEPT: none when nothing is. It is what an implementation of the user interface calls once it has deleted them.
     *
     * Their projects are deleted before, by qs_projects_delete(): a project's
     * snippets are the project's, and nothing here looks for one. Each of
     * these places is found by the user id, and by nothing else once the
     * person is gone. A link in their snippets' folder is removed, never
     * followed. What a request of theirs still under way writes after this
     * stays: a count or a ticket, until its own time is over; a snippet, until
     * this is called again.
     *
     * It never throws, and may be called again: the person is gone whatever
     * comes of it. PHP's error log names what could not be removed, for
     * whoever runs the server; the answer names no file.
     *
     * @return list<string>
     */
    function qs_person_gone(string $userId): array
    {
        if (!\QuickSite\People::isUserId($userId)) {
            return [];
        }
        require_once __DIR__ . '/SnippetManagement.php';
        require_once __DIR__ . '/FileSystem.php';
        require_once __DIR__ . '/previewPass.php';
        require_once __DIR__ . '/quota.php';
        $folder = getPersonalSnippetsPath($userId);
        if (is_dir($folder) || is_link($folder) ? !qs_delete_tree($folder)['ok'] : !qs_personal_snippets_open($folder)) {
            error_log('QuickSite: a person is gone, and their own snippets could not all be removed: remove ' . $folder . ' by hand.');
        }
        // Where projects have hosts of their own, a request of theirs under way may be about to make the first pass: the mark that ends them stops it.
        if (qs_hosts() !== null || qs_passes_kept($userId)) {
            qs_passes_end($userId, whole: true);
        }
        qs_rate_store_forget($userId);
        $left = qs_person_kept($userId);
        if (in_array('rates', $left, true)) {
            error_log('QuickSite: a person is gone, and the count of what they sent could not be removed from ' . qs_rate_store_dir() . ': the tool cache-prune takes it once its windows are over.');
        }
        return $left;
    }
}

if (!function_exists('qs_agent_previews_end')) {
    /**
     * Closes the pages an agent of a person's had opened, and the links it had asked for (qs_preview_link()): what an implementation of the user interface calls as it takes the credential of an agent back while the agent keeps its id, before anybody is given another credential for it.
     *
     * The engine knows an agent by its id. While the implementation says that
     * an agent has no project (UserAgentAccess::agentProjects()), what it had
     * opened is refused, so an agent that ends needs no word here. But once it
     * goes on under the same id with another credential, whatever the former one
     * opened within the hour opens again, for whoever held that one, until the
     * agent first comes with the new one: the engine sees that by itself
     * (qs_agent_passes_follow()). This closes it at once. Said of an agent that
     * ends, it takes away at once what is kept of it here.
     *
     * A request under way that the former credential made opens nothing after
     * this either. It never throws, and may be called again. PHP's error log
     * says what could not be taken away, in a folder the server closed: it opens
     * one project until its own time is over, within the hour.
     */
    function qs_agent_previews_end(string $userId, string $agent): void
    {
        if (\QuickSite\People::isUserId($userId) && \QuickSite\People::isAgentId($agent)) {
            require_once __DIR__ . '/previewPass.php';
            qs_passes_end($userId, $agent);
        }
    }
}

if (!function_exists('qs_caller_projects')) {
    /**
     * The caller's projects, as ids, sorted, and the one they selected while it is among them; none for nobody, and where no request was asked about (a tool, a script).
     *
     * The user interface says whose a project is, the engine whether it
     * exists: an id of another shape, or whose folder is not there, is left
     * out here, so that nothing lists, opens or shows it.
     *
     * Asked once and kept for the request, for the caller it recognized and
     * for nobody else: there is no asking about another person, and nothing is
     * kept by user id, since one person may be answered differently from one
     * request to the next.
     *
     * An agent's are its person's, as they are at this moment, less every one
     * it isn't limited to (qs_caller_agent_projects()); and it has none
     * selected, the selected project being what the person's own panel edits.
     *
     * @param bool $forget drop what was kept and answer none: qs_caller_allowed() is asking again after a wait
     * @return array{projects: list<string>, selected: string|null}
     */
    function qs_caller_projects(bool $forget = false): array
    {
        static $answered = null;
        if ($forget) {
            $answered = null;
            return ['projects' => [], 'selected' => null];
        }
        if ($answered !== null) {
            return $answered;
        }
        $callerId = qs_caller_id();
        if ($callerId === null) {
            return ['projects' => [], 'selected' => null];
        }
        $answer = qs_user_ask(static fn (\QuickSite\People $people): array => $people->projects($callerId));
        $limited = qs_caller_agent_projects();
        $projects = array_values(array_filter(
            $answer['projects'],
            static fn (string $id): bool => ($limited === null || in_array($id, $limited, true)) && is_valid_project_name($id) && is_dir(SECURE_FOLDER_PATH . '/projects/' . $id)
        ));
        return $answered = ['projects' => $projects, 'selected' => $limited === null && in_array($answer['selected'], $projects, true) ? $answer['selected'] : null];
    }
}

if (!function_exists('qs_person_names')) {
    /**
     * The display names of people, by their user ids: null for an id nobody has.
     *
     * The user interface is asked once about the ids this request does not
     * know yet, all together, and its answers are kept for the request: an
     * answer that names several people gathers their ids and asks here first,
     * then reads each through qs_person_ref(). An id of no user id's shape, in
     * a file edited by hand, is nobody's and is never asked about.
     *
     * @param array<array-key, int|string> $userIds in any order, one several times or not
     * @return array<array-key, string|null>
     */
    function qs_person_names(array $userIds): array
    {
        static $known = [];
        $unknown = [];
        foreach ($userIds as $userId) {
            // An id of digits alone comes back from an array's key as an integer.
            $userId = (string) $userId;
            if (!array_key_exists($userId, $known)) {
                $known[$userId] = null;
                if (\QuickSite\People::isUserId($userId)) {
                    $unknown[] = $userId;
                }
            }
        }
        if ($unknown !== []) {
            foreach (qs_user_ask(static fn (\QuickSite\People $people): array => $people->describe($unknown)) as $person) {
                $known[$person['user_id']] = $person['display_name'];
            }
        }
        $names = [];
        foreach ($userIds as $userId) {
            $names[$userId] = $known[$userId];
        }
        return $names;
    }
}

if (!function_exists('qs_person_ref')) {
    /**
     * A person as every answer names them, `{user_id, name}` and nothing else: the name the user interface answers for the id, null when nobody has it.
     *
     * @return array{user_id: string|null, name: string|null}
     */
    function qs_person_ref(?string $userId): array
    {
        return ['user_id' => $userId, 'name' => $userId === null ? null : qs_person_names([$userId])[$userId]];
    }
}

if (!function_exists('qs_user_fault_line')) {
    /**
     * The line that says what is wrong with an implementation, for PHP's error log: a UserContractException's own message, and of anything else thrown its class and where, never its message.
     */
    function qs_user_fault_line(\Throwable $fault): string
    {
        return $fault instanceof \QuickSite\UserContractException
            ? $fault->getMessage()
            : 'The user interface could not be asked: ' . get_debug_type($fault) . ', thrown at ' . $fault->getFile() . ':' . $fault->getLine() . '; its message is not kept.';
    }
}

if (!function_exists('qs_user_crash_refusal')) {
    /**
     * The crash answer for a fault of the user interface, as an answer a command gives: for a question asked once the command has begun, so that it undoes what it did as for any refusal, where qs_user_crash() would end the request with half of it left. The same status, code and message as qs_fatal_respond() writes, and the same line in PHP's error log.
     */
    function qs_user_crash_refusal(\Throwable $fault): \ApiResponse
    {
        require_once __DIR__ . '/../classes/ApiResponse.php';
        error_log('QuickSite: ' . qs_user_fault_line($fault));
        return \ApiResponse::create(500, 'server.internal_error')->withMessage('A fatal error occurred while processing the request');
    }
}

if (!function_exists('qs_user_crash')) {
    /**
     * Answers the crash answer for a fault of the user interface, in the entry's own shape, and ends the request; the line that says what is wrong goes to PHP's error log.
     *
     * The line names the method, each error's code and its place in the
     * answer, and never a value of the answer: UserContractException's
     * message is built that way. Of anything else thrown, the line keeps the
     * class and where it was thrown, never its message, which may hold
     * anything. The fault is caught here, not left to PHP, whose own text of
     * an uncaught exception writes a trace that may hold the values of
     * arguments.
     *
     * @param bool $said whether the log has the line already, from whoever caught the fault first
     */
    function qs_user_crash(\Throwable $fault, string $shape, bool $said = false): never
    {
        $line = qs_user_fault_line($fault);
        $said || error_log('QuickSite: ' . $line);
        qs_fatal_respond($shape, get_debug_type($fault), $line, $fault->getFile(), $fault->getLine());
        exit;
    }
}
