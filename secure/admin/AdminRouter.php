<?php
/**
 * QuickSite Admin Panel Router
 * 
 * Handles URL routing for the admin panel.
 * Routes are parsed from URL segments: /admin/{page}/{command}/{params...}
 */

class AdminRouter {
    private string $page = 'login';
    private string $command = '';
    private array $params = [];
    private ?string $workflowId = null;  // For workflow routing
    /**
     * The admin URL namespace — the ONLY first segments that are pages.
     *
     * This list is read: without it the router would be
     * `templates/pages/{segment}.php` + `file_exists`, every file in that
     * directory would be a URL, and six of them are PARTIALS meant to be
     * included by a parent view — they would render as top-level pages with their
     * parent's variables undefined (one of them fatally). They are not pages with
     * an unmet precondition, so there is no page to redirect to and no state to
     * explain; the honest answer is that the URL does not exist. Reading the list
     * answers 404 for all six, and for any partial added to that directory later.
     */
    /**
     * ⚠ RESERVED SEGMENTS — a page name here must NOT match a real entry under
     * public/admin/. Today those are `assets/` (the panel's own css + js) and
     * `api/` (the AJAX helper), so NEITHER may be used as a page name.
     *
     * A collision is not a 404, which is what makes it hard to spot. The URL
     * becomes ambiguous between a route and a path on disk, and the two web
     * servers resolved it differently: nginx matched the DIRECTORY, found no
     * index in it and answered 403, so /admin/assets was the one admin page
     * that could not be opened, while Apache resolved the same URL to the page
     * and looked perfectly healthy. It survived that long precisely because
     * the dev machine runs Apache.
     *
     * That is why the Media page is routed as `media`. The same
     * reserved-name idea already exists for project aliases — see
     * $reservedPaths in secure/management/command/createAlias.php.
     *
     * Check this list against what is actually on disk whenever a directory is
     * added under public/admin/, so a new collision is caught here rather than
     * discovered on somebody else's web server.
     */
    private array $validPages = [
        'login',       // Authentication page
        'register',    // Self-registration page (renders only when auth.php allows it)
        'setup',       // First-run page (renders only while the user registry is empty)
        'dashboard',   // Main admin panel after login
        'command',     // Individual command pages
        'history',     // Command history — its own page, so the audit
                       //   trail does not live inside the console it audits (and
                       //   does not vanish with it). ⚠ There is no `history`
                       //   directory under public/admin/ — one would shadow this
                       //   page; see the reserved-segment note above.
        'settings',    // Settings and configuration
        'workflows',   // Workflows (AI and manual)
        'ai-settings', // Legacy alias (redirects to ai-connections)
        'ai-connections', // AI Connections (cloud BYOK + local AI)
        'embed-security', // Embed Security (iframe sandbox)
        'preview',     // Visual Editor (route kept as 'preview' for URL compatibility)
        'apis',        // External API Registry
        'oauth-providers', // OAuth Providers: the providers the installation offers, and this project's keys for them
        'storage',     // Storage registry — GDPR / cookie-consent data layer
        'privacy',     // Privacy helper — data-sharing / API surface
        'memberships', // My Memberships — inbox / requests / proposals / notices (any authenticated user)
        'members',     // Project Members — roster / queue / invite / policy for the EDITED project
        'account',     // My Account — password, sign out everywhere, delete account (any authenticated user)
        'media',       // Media page. ⚠ NOT 'assets' — see the
                       //   reserved-segment note above.
        'sitemap',     // Visual Sitemap & Route Management
        'social-previews', // Social previews — the card a shared link gets, per platform, and the values it is drawn from
        'translations', // Translations — a site's words in every language, and its languages
        'builds',      // Builds — build / download / delete the project's single build
        'optimize',    // Optimization Tools
        'logout'       // Logout action — POST only (everywhere=1 ends the account's other sessions too)
    ];

    /**
     * The cookie carrying the CSRF token of the UNAUTHENTICATED auth forms.
     *
     * Login, register and first-run run before any session exists, so they
     * cannot borrow the per-session token every other admin page embeds. They
     * use a double-submit pair instead: the server plants this cookie and the
     * same value as a hidden field, and only accepts a POST where the two
     * match. A foreign origin can make the browser send a cookie but can
     * neither read it (HttpOnly) nor put its value in a form — and SameSite
     * Strict means it is not even sent on a cross-site POST, so the comparison
     * has nothing to compare and fails closed.
     */
    private const FORM_TOKEN_COOKIE = 'qs_form_token';

    /** Memoised for the request, so one render never plants two tokens. */
    private ?string $formToken = null;

    public function __construct() {
        // Before anything of the request is read: the user interface's
        // implementation checked, what it offers and who calls asked, on the
        // page's surface. An implementation that cannot be used stops the page
        // with the panel's crash page. From here on the caller is
        // qs_caller_id(): a user id, or nobody.
        require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
        qs_user_boot('page', QS_FATAL_SHAPE_HTML);
        $this->parseUrl();
    }

    /**
     * Parse the URL to extract page, command, and parameters
     */
    private function parseUrl(): void {
        $requestUri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
        
        // Remove public folder space prefix if set
        $folder = defined('PUBLIC_FOLDER_SPACE') ? PUBLIC_FOLDER_SPACE : '';
        if ($folder) {
            $requestUri = preg_replace('#^' . preg_quote(trim($folder, '/'), '#') . '/?#', '', $requestUri);
        }
        
        $parts = explode('/', $requestUri);
        
        // Remove 'admin' prefix
        if (!empty($parts) && $parts[0] === 'admin') {
            array_shift($parts);
        }
        
        // First segment is the page
        if (!empty($parts) && $parts[0] !== '') {
            $this->page = array_shift($parts);
        }
        
        // For command pages, second segment is the command name
        if ($this->page === 'command' && !empty($parts)) {
            $this->command = array_shift($parts);
        }
        
        // For workflow pages, second segment is the workflow ID (if present)
        // Can be: {workflowId}, 'new', or 'edit/{workflowId}'
        if ($this->page === 'workflows' && !empty($parts)) {
            $workflowPart = array_shift($parts);
            
            // Handle edit/{workflowId} pattern
            if ($workflowPart === 'edit' && !empty($parts)) {
                $this->workflowId = 'edit/' . array_shift($parts);
            } else {
                $this->workflowId = $workflowPart;
            }
        }
        
        // Remaining segments are parameters
        $this->params = $parts;
    }

    /**
     * Get current page
     */
    public function getPage(): string {
        return $this->page;
    }

    /**
     * Get current command (for command pages)
     */
    public function getCommand(): string {
        return $this->command;
    }

    /**
     * Does the address name a command the engine routes? An address with no
     * command asks for the index, which exists. The name comes off the URL as
     * typed, so it is compared and never used to build a path.
     */
    public function commandExists(): bool {
        if ($this->command === '') {
            return true;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        return in_array($this->command, getAllCommands(), true);
    }

    /**
     * Get workflow ID (for /admin/workflows/{workflowId} routes)
     */
    public function getWorkflowId(): ?string {
        return $this->workflowId;
    }
    
    // Legacy alias for backward compatibility
    public function getSpecId(): ?string {
        return $this->workflowId;
    }

    /**
     * Get URL parameters
     */
    public function getParams(): array {
        return $this->params;
    }

    /**
     * The panel's session model: the PHP session IS the session.
     * You log in on arrival and the browser session holds the login — there is
     * no access token, no refresh token and no rotation. The panel learns who
     * calls from the user interface (qs_caller_id()), which recognizes a page
     * by its session cookie; the only thing
     * it hands the browser is the per-session token pages embed so the admin
     * JS can prove, on each management-API call, that it read a page of this
     * session. "Remember me" simply gives the session cookie a lifetime.
     */

    /**
     * Is the caller signed in? One resolution path — the same one the
     * management API and surface B use — so a disabled account, a vanished
     * account and a session killed elsewhere (generation bump) all stop
     * rendering pages immediately rather than at some token's expiry.
     */
    public function isAuthenticated(): bool {
        return qs_caller_id() !== null;
    }

    /**
     * Attempt a username + password login — the panel form's entry into the ONE
     * shared credential-check path (qs_auth_attempt_login), followed by
     * establishing the session. $remember gives the session cookie a lifetime
     * so it survives a browser restart.
     *
     * Recorded in the security trail exactly as the `login` command records it
     * (qs_security_log_signin): a success names the account, a refusal records
     * only a keyed digest of the username typed.
     *
     * @return string|null null on success, else an error key:
     *                     'invalid_credentials' | 'invalid_credentials:<seconds>'
     *                     (the refusal that started a wait) | 'missing_fields'
     *                     | 'throttled:<seconds>'
     */
    public function attemptLogin(string $username, string $password, bool $remember = false): ?string {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';

        // Distinguish an empty submission (stale cached form, autofill mishap)
        // from wrong credentials — a real diagnostic for the user, and empty
        // probes are not brute force. The management `login` command 400s the
        // same case with validation.required, and neither records it.
        if (trim($username) === '' || $password === '') {
            return 'missing_fields';
        }

        $attempt = qs_auth_attempt_login($username, $password);
        if (!$attempt['ok']) {
            qs_security_log_signin($attempt, $username);
            if ($attempt['error'] === 'throttled') {
                return 'throttled:' . (int)($attempt['retry_after'] ?? 60);
            }
            if ($attempt['error'] === 'invalid_credentials' && !empty($attempt['retry_after'])) {
                return 'invalid_credentials:' . (int)$attempt['retry_after'];
            }
            return $attempt['error'];
        }

        $user = $attempt['user'];
        qs_session_establish((string)$user['id'], qs_user_generation($user), $remember);
        qs_security_log_signin($attempt, $username, $remember);
        return null;
    }

    /**
     * Is self-registration currently allowed (auth.php
     * registration.allow_self_registration)? Drives the register page's
     * existence and the login page's register link.
     */
    public function isRegistrationOpen(): bool {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        return qs_registration_config()['allow_self_registration'];
    }

    /**
     * Does this installation offer the command console (console.php
     * allow_console)? Drives the /admin/command page's runner and the panel's
     * nav entry for it. Absent config means YES — see consolePolicy.php
     * for why.
     *
     * ⚠ It is NOT a permission. The console runs commands through the same
     * `hasPermission` check as a direct POST to /management/, and /management/
     * is deliberately not gated by this, so turning it off removes reach and
     * discoverability rather than access. Never treat a `false` here as
     * evidence that a caller cannot run a command.
     */
    public function isConsoleEnabled(): bool {
        require_once SECURE_FOLDER_PATH . '/src/functions/consolePolicy.php';
        return qs_console_allowed();
    }

    /**
     * Does this installation show the Embed Security page (setup item 11,
     * embed-security.php)? Absent config means YES — see embedSecurityPolicy.php.
     *
     * ⚠ It is NOT a permission, as isConsoleEnabled() is not: hidden, the page
     * leaves the menu and says it was turned off, while the embed policy stays in
     * force and getIframeSandbox keeps answering on /management to every role that
     * holds it. It removes reach, not access.
     */
    public function isEmbedSecurityShown(): bool {
        require_once SECURE_FOLDER_PATH . '/src/functions/embedSecurityPolicy.php';
        return qs_embed_security_shown();
    }

    /**
     * Has this install been bootstrapped — i.e. does ANY account exist?
     *
     * The test is the REGISTRY BEING EMPTY, not users.php existing: a file that
     * is present but holds no users is the same dead end, and loadUsersConfig()
     * answers both cases identically. While this returns false there is nobody
     * to log in as, so every admin URL renders the first-run page.
     */
    public function needsFirstRun(): bool {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        return (loadUsersConfig()['users'] ?? []) === [];
    }

    /**
     * Attempt the FIRST-RUN account creation — the page's entry into the
     * shared bootstrap gate (qs_auth_attempt_setup). Authorisation is the setup
     * token the deployer reads off disk; the flag governing public
     * self-registration is deliberately not consulted (creating the first
     * account is an installation step, and must work on a default install).
     *
     * On success a one-shot flash is set for the login page's banner, in a
     * session id regenerated for it, and the creation is recorded in the
     * security trail as `account.created` — the event the `register` command
     * writes. No auto-login: the login page stays the single session-establishing
     * point.
     *
     * The form asks for the password twice; the two must match before the gate is
     * even asked, so a slip costs no throttle budget — the same safeguard as the
     * register form's.
     *
     * @return string|null null on success, else an error key:
     *                     'setup_complete' | 'missing_fields' | 'password_mismatch' |
     *                     'invalid_token' | 'invalid_token:<seconds>' (the refusal that
     *                     started a wait) | 'invalid_username' | 'name_equals_username' |
     *                     'password_too_short:<min>' | 'throttled:<seconds>' | 'server'
     */
    public function attemptSetup(string $name, string $username, string $password, string $passwordConfirm, string $token): ?string {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';
        qs_session_boot(true); // the one-shot flash below rides the same session

        if ($password === '' || $passwordConfirm === '') {
            return 'missing_fields';
        }
        if ($password !== $passwordConfirm) {
            return 'password_mismatch';
        }

        $attempt = qs_auth_attempt_setup($name, $username, $password, $token);
        if ($attempt['ok']) {
            qs_security_log(QS_SEC_ACCOUNT_CREATED, ['via' => 'first_run'], (string)$attempt['userId']);
            // Carries the username the operator just chose, so the login page
            // can pre-fill it. Shown once (see QS_SETUP_FLASH). Written into a
            // fresh id: whatever id this browser arrived with, nobody else can
            // hold the one the note lives in.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION[QS_SETUP_FLASH] = strtolower(trim($username));
            return null;
        }
        if ($attempt['error'] === 'throttled') {
            return 'throttled:' . (int)($attempt['retry_after'] ?? 60);
        }
        if ($attempt['error'] === 'invalid_token' && !empty($attempt['retry_after'])) {
            return 'invalid_token:' . (int)$attempt['retry_after'];
        }
        if ($attempt['error'] === 'password_too_short') {
            return 'password_too_short:' . (int)($attempt['min_length'] ?? 12);
        }
        return $attempt['error'];
    }

    /**
     * Attempt a self-registration — the register page's entry into the ONE
     * shared gate (qs_auth_attempt_register, also behind the public `register`
     * command). The server assigns the username; on success it is left in this
     * browser's session for the login page, which shows it with a warning to
     * save it until a sign-in succeeds in this browser, for QS_REGISTER_FLASH_TTL
     * at most (QS_REGISTER_FLASH). The id is regenerated before the note is
     * written, so it lands in a session no one else has ever held — not one a
     * visitor was handed by somebody else. No auto-login: the login page stays
     * the single session-establishing point. The creation is recorded in the
     * security trail as the `register` command records it.
     *
     * The form asks for the password twice; the two must match before the gate is
     * even asked, so a slip costs no registration budget. The public `register`
     * command takes it once — the repeat is this form's own safeguard.
     *
     * @return string|null null on success, else an error key:
     *                     'registration_disabled' | 'registration_closed' |
     *                     'setup_required' | 'missing_fields' | 'password_mismatch' |
     *                     'password_too_short:<min>' | 'throttled:<seconds>' | 'server'
     */
    public function attemptRegister(string $name, string $password, string $passwordConfirm): ?string {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';
        qs_session_boot(true); // the flash below rides the same session

        if (trim($name) === '' || $password === '' || $passwordConfirm === '') {
            return 'missing_fields';
        }
        if ($password !== $passwordConfirm) {
            return 'password_mismatch';
        }

        $attempt = qs_auth_attempt_register($name, $password);
        if ($attempt['ok']) {
            // Naming the account by id, never by username — as the command does.
            qs_security_log(QS_SEC_ACCOUNT_CREATED, ['via' => 'self_registration'], (string)$attempt['userId']);
            // The person never chose this username and has not seen it yet, so
            // the only copy they can reach is this one. It goes into the session
            // and nowhere else — not the redirect URL, not a cookie of its own —
            // and into a session id minted here, not whichever id the browser
            // arrived with: one planted by someone else would let them read it.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            qs_register_note_set($attempt['username']);
            return null;
        }
        if ($attempt['error'] === 'throttled') {
            return 'throttled:' . (int)($attempt['retry_after'] ?? 60);
        }
        if ($attempt['error'] === 'password_too_short') {
            return 'password_too_short:' . (int)($attempt['min_length'] ?? 12);
        }
        return $attempt['error'];
    }

    /**
     * The CSRF token for the unauthenticated auth forms (login / register /
     * first-run), planting the cookie half of the pair if it is not there yet.
     *
     * MUST be reached before any output — planting means Set-Cookie. dispatch()
     * primes it for exactly those three pages, so a template calling this
     * always finds the value already minted and never depends on whether the
     * page has begun flushing.
     *
     * An existing well-shaped cookie is REUSED rather than replaced: two login
     * tabs open at once must both stay submittable, and re-minting on every
     * render would silently invalidate whichever form was drawn first.
     */
    public function formToken(): string {
        if ($this->formToken !== null) {
            return $this->formToken;
        }
        $existing = (string)($_COOKIE[self::FORM_TOKEN_COOKIE] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/D', $existing) === 1) {
            $this->formToken = $existing;
            return $this->formToken;
        }

        $this->formToken = bin2hex(random_bytes(32));
        if (!headers_sent()) {
            // Path from the panel's own base so an install under a public
            // folder space (PUBLIC_FOLDER_SPACE) scopes the cookie to its real
            // admin prefix instead of a '/admin' that does not exist there.
            $path = parse_url($this->getBaseUrl(), PHP_URL_PATH);
            require_once SECURE_FOLDER_PATH . '/src/functions/requestRuntime.php';
            setcookie(self::FORM_TOKEN_COOKIE, $this->formToken, [
                'expires'  => 0, // dies with the browser session
                'path'     => is_string($path) && $path !== '' ? $path : '/admin',
                'secure'   => qs_request_is_https(), // the one scheme test, as every cookie
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        return $this->formToken;
    }

    /**
     * Does a submitted auth-form token match the one planted in the browser?
     *
     * Compared against the COOKIE THE REQUEST CARRIED, never against
     * formToken() — that would happily compare a freshly minted value with
     * itself and authorise everything. A missing cookie is a failure, which is
     * precisely the cross-site case.
     */
    public function formTokenValid(string $submitted): bool {
        $planted = (string)($_COOKIE[self::FORM_TOKEN_COOKIE] ?? '');
        return $planted !== '' && $submitted !== '' && hash_equals($planted, $submitted);
    }

    /**
     * Does a submitted value match THIS session's per-session token?
     *
     * The signed-in half of the same idea: pages already embed that token for
     * the admin JS, so a form on a rendered page can prove the same thing an
     * API call proves — that whoever built the request could read a page of
     * this session. Used by the logout form.
     */
    public function sessionTokenValid(string $submitted): bool {
        $token = (string)$this->getToken();
        return $token !== '' && $submitted !== '' && hash_equals($token, $submitted);
    }

    /**
     * The PER-SESSION TOKEN this page embeds for the admin JS.
     *
     * It is NOT a credential on its own — it authenticates nothing without the
     * session cookie it belongs to. Its job is to prove, on each management-API
     * call, that the caller could read a page of this session, which a foreign
     * origin cannot do. It is the token the user interface answered for this
     * page (qs_caller_token()).
     */
    public function getToken(): ?string {
        return qs_caller_token();
    }

    /**
     * Get the effective role of the currently authenticated user.
     * Resolves the session -> user -> role on the project the
     * panel actually acts as: `resolveEffectiveRole` = the selected project when
     * that membership is real, ELSE the first project the user is genuinely a
     * member of. This is the SAME resolution /admin/self/permissions /
     * `getTokenPermissions` (the client-side permission filter) and
     * `getCurrentProject` (resolveDefaultProject) use — so the server-side page
     * gate agrees with the nav links the client shows and with the project the
     * page operates on. A freshly-joined user who never picked an editing target
     * (empty selected_project) still resolves their role instead of being locked
     * out of every role-gated page. Returns a role slug ('viewer' … 'owner') or
     * null when not authenticated, unresolved, disabled, or a member of nothing.
     * No superadmin / no '*'.
     */
    public function getTokenRole(): ?string {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        $callerId = qs_caller_id();
        return $callerId === null ? null : resolveEffectiveRole($callerId);
    }

    /**
     * The project THIS user is EDITING = their per-user `selected_project`
     * (resolveDefaultProject: selected_project when the membership is real, else their
     * first real membership).
     *
     * "Switching project" (header picker AND the dashboard) means switching which project
     * you EDIT — this value — written through `/admin/state/selected-project` (panel
     * state, not a command). The editor marker, badge and
     * preview follow it; every project is authored and previewed at its own /p/<id>/.
     * A UX pointer only — the dispatcher re-authorizes every request against
     * members.json.
     *
     * An account that is a member of NOTHING gets `null`, not a fallback project.
     * There is no installation-wide project to fall back to, and inventing one would hand
     * a non-member somebody else's project id. null means "show the empty state".
     *
     * @return string|null the edited project id, or null if none resolvable
     */
    public function getCurrentProject(): ?string {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        $callerId = qs_caller_id();
        if ($callerId !== null) {
            $proj = resolveDefaultProject($callerId);
            if ($proj !== null && $proj !== '') return $proj;
        }
        return null; // 0-membership: the panel's empty state
    }

    /**
     * The absolute URL a project's own site is served at — its surface-B view `/p/<id>`.
     *
     * THE single answer to "where does this project live, as a URL?"
     *
     * Returned WITHOUT a trailing slash so callers append '/assets/...' the way they do
     * with baseUrl. Callers that navigate a browser there add the slash themselves.
     *
     * @param string|null $project project id; defaults to the EDITED project.
     * @return string e.g. 'http://host/p/test', or the bare install base when no project.
     */
    public function projectSiteBase(?string $project = null): string {
        $base    = rtrim(BASE_URL, '/');
        $project = $project ?? $this->getCurrentProject();
        if ($project === null || $project === '') {
            return $base;
        }
        return $base . '/p/' . rawurlencode($project);
    }

    /**
     * Where the EDITED project's own `public/` (assets, styles, builds) is reachable as a
     * URL — identical to its site base. Exposed to every admin page as
     * QUICKSITE_CONFIG.projectContentBase so /admin/assets thumbnails resolve against the
     * project on screen rather than against the web root.
     *
     * @return string e.g. 'http://host/p/test'
     */
    public function getProjectContentBase(): string {
        return $this->projectSiteBase();
    }

    /**
     * Pages that require at least one specific command in the token's role.
     * A role must hold at least one listed command (owner/admin do, via their
     * expanded categories). Pages not listed here are open to all authenticated users.
     */
    private const PAGE_PERMISSIONS = [
        'media'          => ['listAssets', 'uploadAsset'],
        'sitemap'        => ['getSiteMap', 'addRoute'],
        // Builds: gated on the READ only. getBuild is content.read, so every
        // member rank reaches the page and can see whether a build exists, how
        // big it is and what the project's space situation looks like; the
        // build / download / delete CONTROLS are separately gated in the page,
        // because those three live in the `build` category (developer+). A
        // non-member has no role at all and bounces, like every other page.
        'builds'         => ['getBuild'],
        // Social previews: gated on the READ only, as Builds is. getSocialPreview is content.read,
        // so every member rank sees the cards and the values; the controls that write
        // (setSocialPreview, route.write) are hidden in the page from a role without it.
        'social-previews' => ['getSocialPreview'],
        // Translations: gated on the READ only, as Social previews is. getTranslations is content.read, so every
        // member rank sees the words; the controls that write (translation.write) are drawn by translations.js
        // only for a role that can run their command.
        'translations'   => ['getTranslations'],
        // The `history` category is granted to admin and owner only, so
        // this is a REAL gate rather than chrome-hiding: a lower rank never
        // receives the page. The nav entry is filtered separately client-side,
        // which only hides what is already there; this is what makes the page
        // unreachable.
        'history'        => ['getCommandHistory'],
        'optimize'       => ['getStyles', 'editStyles'],
        // 'ai-connections' has no permission gate: it is a UI over
        // browser-stored data. Any authenticated admin can view it.
        // (Old 'ai-settings' route 301-redirects to it in dispatch().)
        'apis'           => ['listApiEndpoints'],
        'oauth-providers'=> ['listOAuthProviders'],
        'storage'        => ['listStorageItems'],
        'privacy'        => ['getPrivacyStatus'],
        'embed-security' => ['getIframeSandbox'],
        // Project Members page: any member rank passes (all roles hold
        // getProjectRoster/proposeMember); non-members of the edited project
        // (an account that is a member of nothing included) bounce to dashboard.
        // 'memberships' is deliberately ABSENT: the self-service inbox must work
        // for every authenticated account, 0-membership included.
        'members'        => ['listMembers', 'getProjectRoster', 'proposeMember'],
        // 'workflows' is no longer gated by callAi: AI calls now happen in
        // the browser via QSAiCall (no PHP proxy). Any admin user can open
        // the workflows UI.
    ];

    /**
     * Check whether the current token may access the requested page.
     */
    public function canAccessPage(string $page): bool {
        if (!isset(self::PAGE_PERMISSIONS[$page])) return true;

        $role = $this->getTokenRole();
        if ($role === null) return false;

        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        $commands = getRoleCommands($role) ?? [];
        foreach (self::PAGE_PERMISSIONS[$page] as $cmd) {
            if (in_array($cmd, $commands, true)) return true;
        }
        return false;
    }

    /**
     * Log the panel out.
     *
     * $everywhere also bumps the account's session generation, which ends every
     * OTHER session of this user — a second browser, a phone, a session left
     * open at work — on its next request. That is the whole mechanism: one
     * integer on the user record, compared on every request. There is no session
     * index to walk and nothing to clean up afterwards.
     *
     * Recorded in the security trail as `auth.signout`, with the payload the
     * `logoutSession` command writes, while the caller's identity is still
     * resolved — before the session is destroyed.
     */
    public function clearToken(bool $everywhere = false): void {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/securityLog.php';

        $callerId = qs_caller_id();
        $othersEnded = false;
        if ($everywhere && $callerId !== null) {
            $othersEnded = qs_user_bump_generation($callerId) !== null;
        }
        if ($callerId !== null) {
            qs_security_log(
                QS_SEC_SIGNOUT,
                ['everywhere' => $everywhere, 'other_sessions_ended' => $othersEnded],
                $callerId,
                qs_public_user_ref($callerId)['name']
            );
        }

        qs_session_destroy();
    }

    /**
     * Get the base URL for the admin panel
     */
    public function getBaseUrl(): string {
        return rtrim(BASE_URL, '/') . '/admin';
    }

    /**
     * Get the management API base URL
     */
    public function getApiUrl(): string {
        return rtrim(BASE_URL, '/') . '/management';
    }

    /**
     * Generate a URL for an admin page
     */
    public function url(string $page, string $command = '', array $params = []): string {
        $url = $this->getBaseUrl() . '/' . $page;
        
        if ($command) {
            $url .= '/' . $command;
        }
        
        if (!empty($params)) {
            $url .= '/' . implode('/', $params);
        }
        
        return $url;
    }

    /**
     * Redirect to another admin page
     */
    public function redirect(string $page, string $command = '', array $params = []): void {
        // Where a redirect leads depends on who calls: it never comes out of a
        // cache.
        header('Cache-Control: no-store');
        header('Location: ' . $this->url($page, $command, $params));
        exit;
    }

    /**
     * Dispatch the request to the appropriate handler
     */
    public function dispatch(): void {
        // Handle logout. `everywhere=1` also ends the account's OTHER sessions
        // (the account menu offers it as a second action next to the plain logout).
        //
        // POST + the per-session token, not a GET link: ending a session is a
        // state change, and as a GET any foreign page could spend one <img> tag
        // signing the user out of the panel. The token is the same proof the
        // management API requires — readable only from a page of this session.
        // Anything that is not that pair is not a logout request, so nothing is
        // ended and the caller simply goes back where they belong (idempotent:
        // a caller with no session lands on the login page either way).
        if ($this->page === 'logout') {
            $submitted = (string)($_POST['session_token'] ?? '');
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $this->sessionTokenValid($submitted)) {
                $this->clearToken((string)($_POST['everywhere'] ?? '') === '1');
                $this->redirect('login');
            }
            $this->redirect($this->isAuthenticated() ? 'dashboard' : 'login');
        }

        // Legacy: ai-settings -> ai-connections (the page was renamed).
        if ($this->page === 'ai-settings') {
            $this->redirect('ai-connections');
        }

        // FIRST RUN. With an empty user registry there is nobody to log in
        // as, so every admin URL lands on the first-run page instead of a login
        // form that cannot work. The moment an account exists the page is dead:
        // /admin/setup redirects to login, and the underlying gate refuses
        // independently (this redirect is navigation, never the security check).
        if ($this->needsFirstRun()) {
            if ($this->page !== 'setup') {
                $this->redirect('setup');
            }
        } elseif ($this->page === 'setup') {
            $this->redirect('login');
        }

        // Check authentication for protected pages
        if (!in_array($this->page, ['login', 'register', 'setup']) && !$this->isAuthenticated()) {
            $this->redirect('login');
        }

        // If already authenticated and trying to access login/register, go to dashboard
        if (in_array($this->page, ['login', 'register', 'setup']) && $this->isAuthenticated()) {
            $this->redirect('dashboard');
        }

        // The register page exists ONLY while self-registration is allowed
        // (server-side gate — the command enforces the same flag independently).
        if ($this->page === 'register' && !$this->isRegistrationOpen()) {
            $this->redirect('login');
        }

        // History has its own page, off the command console. The old
        // tab URL is kept working rather than broken: the dashboard links to it,
        // and so does anyone's bookmark. Placed BEFORE the permission check so
        // the redirect target is what gets authorised, not the page being left.
        if ($this->page === 'command' && ($_GET['tab'] ?? '') === 'history') {
            $this->redirect('history');
        }

        // Check page-level permissions (role-based access control)
        if ($this->isAuthenticated() && !$this->canAccessPage($this->page)) {
            $this->redirect('dashboard?denied=1');
        }

        // The visual editor needs a project to edit. An account that is a
        // member of NOTHING resolves no project, and the page then points
        // its iframe at the install base, which is not a QuickSite URL: on a
        // default deployment the web root has no index and Apache answers the
        // editor's own iframe with its 403 page. Send that account to the one
        // place that can fix its situation instead.
        //
        // This fires ONLY at zero membership. A member of other projects always
        // resolves one, and a request for a project the caller is genuinely not a
        // member of is refused by the marker gate (403) and by surface B (404) —
        // deliberately NOT softened here, because those are real permission
        // failures and a friendly redirect would hide one.
        if ($this->page === 'preview' && $this->getCurrentProject() === null) {
            $this->redirect('dashboard?noproject=1');
        }

        // The auth forms' CSRF token rides a cookie, so it has to be planted
        // before the first byte of the page. Priming it here — not inside the
        // templates, which run once the layout has begun emitting — is what
        // keeps that Set-Cookie reachable regardless of output buffering.
        if (in_array($this->page, ['login', 'register', 'setup'], true)) {
            $this->formToken();
        }

        // Anything outside the declared namespace is not a page.
        // Placed AFTER the authentication gate on purpose: an unauthenticated
        // caller keeps getting the same redirect to /admin/login for every
        // segment, so this cannot become a pre-auth oracle for which page names
        // exist.
        if (!in_array($this->page, $this->validPages, true)) {
            http_response_code(404);
            // The 404 template is rendered as the page, so the layout stops
            // reflecting the requested segment into <title> and data-page too.
            $this->page = '404';
        }

        // An address naming no command is not a page either, and the status says
        // so before the layout writes a byte. command.php says which name. With the
        // console off the page has nothing to say about a name, so it answers as it
        // does for any.
        if ($this->page === 'command' && $this->isConsoleEnabled() && !$this->commandExists()) {
            http_response_code(404);
        }

        // Load the appropriate template
        $this->render();
    }

    /**
     * Render the current page
     */
    private function render(): void {
        // Admin pages embed the per-session token (and the login page is a
        // credential form) — they must never come out of a cache. Also
        // prevents a stale login form from an older version (old token field)
        // being resurrected by the browser and posting empty username/password.
        if (!headers_sent()) {
            header('Cache-Control: no-store');
        }

        // Load admin functions
        require_once SECURE_FOLDER_PATH . '/admin/functions/AdminHelper.php';
        require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';
        
        // Initialize translation helper
        $lang = AdminTranslation::getInstance();
        
        // Pass router to templates
        $router = $this;
        
        // Determine which template to load
        $templatePath = SECURE_FOLDER_PATH . '/admin/templates/pages/' . $this->page . '.php';
        
        // Workflows: nothing is authored here. The browser and per-spec runner are
        // subsumed by the in-editor AI tools mode at /admin/preview, and the custom
        // workflow EDITOR was removed (the feature was an unused
        // artifact whose ungated save/delete arms were a flaw vector — see
        // WorkflowManager::listWorkflows). Every /admin/workflows* URL, including
        // bookmarks to the old editor, lands on the AI tools panel.
        if ($this->page === 'workflows') {
            $this->redirect('preview');
            return;
        }
        
        if (!file_exists($templatePath)) {
            // Show 404 page
            http_response_code(404);
            $templatePath = SECURE_FOLDER_PATH . '/admin/templates/pages/404.php';
        }
        
        // The page is rendered into a buffer of its own: a template that answers its form (sign-in, register and first
        // run set the session cookie and redirect from inside the template) sends its headers after the layout has
        // written the page's head, whatever php.ini's output_buffering is (4096 bytes on many hosts, off on others).
        // PHP sends the buffer when the request ends.
        ob_start();

        // Load the layout with the page content
        require_once SECURE_FOLDER_PATH . '/admin/templates/layout.php';
    }
}
