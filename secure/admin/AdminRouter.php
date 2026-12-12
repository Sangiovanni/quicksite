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
     * Is the address the panel's entry: /admin/ bare, or its script named outright
     * (/admin/index.php)? Neither names a page. dispatch() answers the routes page
     * there, on nginx, to nobody signed in.
     */
    private bool $atEntry = false;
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
        'register',    // Registration page (renders only while the user interface offers registering)
        'setup',       // First-run page (renders only while the first account waits)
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
        'optimize'     // Optimization Tools
    ];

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
        
        // The panel's entry: the bare address, or the entry script named outright,
        // which is the one address a server block without QuickSite's routes always
        // delivers. Neither names a page.
        if (count($parts) === 1 && $parts[0] === 'index.php') {
            $parts = [];
        }
        $this->atEntry = empty($parts) || (count($parts) === 1 && $parts[0] === '');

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
     * Is the caller signed in? The panel learns who calls from the user
     * interface (qs_caller_id()), which recognizes a page by its own means: the
     * shipped example by its session's cookie. One resolution path, the one the
     * management API and a project's preview use, so a disabled account, an
     * account that is gone and a session ended elsewhere all stop rendering
     * pages at once.
     */
    public function isAuthenticated(): bool {
        return qs_caller_id() !== null;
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
     * Does the first account still wait? The user interface says so (offers():
     * first_run). While it does there is nobody to sign in as, so every admin
     * URL renders the first-run page.
     */
    public function needsFirstRun(): bool {
        return qs_user_offers()['first_run'];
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
     * Send the browser to an address outside the panel: where the user interface
     * says a person signs in, or keeps their account. The address is one the
     * engine checked against the contract's shape (QuickSite\People::offers()):
     * http:// or https:// and a host, or a path from /, in an address's own
     * characters, so it can break no header.
     */
    private function leave(string $address): void {
        header('Cache-Control: no-store');
        header('Location: ' . $address);
        exit;
    }

    /**
     * Dispatch the request to the appropriate handler
     */
    public function dispatch(): void {
        // Legacy: ai-settings -> ai-connections (the page was renamed).
        if ($this->page === 'ai-settings') {
            $this->redirect('ai-connections');
        }

        // THE ROUTES PAGE. nginx reads no .htaccess file: its routes come from the
        // operator's setup script, and the panel's entry is the one address that
        // reaches this script whether or not the server block holds them. The
        // redirects below would then send the browser to an address nginx answers
        // with its own 404. So on nginx, nobody signed in gets a small page here that
        // asks each namespace's route from the browser, goes on to the sign-in or
        // first-run page when they all answer, and says which are missing and what
        // the operator runs when one does not. It writes nothing. Someone signed in
        // came through a route already and never sees it.
        if ($this->atEntry && !$this->isAuthenticated()) {
            require_once SECURE_FOLDER_PATH . '/src/functions/NginxConfig.php';
            if (qs_server_is_nginx()) {
                $this->renderRoutesCheck();
            }
        }

        // FIRST RUN. While the first account waits there is nobody to sign in
        // as, so every admin URL lands on the first-run page instead of a sign-in
        // form that cannot work. The moment an account exists the page is dead:
        // /admin/setup redirects to login, and the account door refuses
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

        // Signing in is this installation's own only while the user interface
        // offers it. Where it gives an address to sign in elsewhere, the browser
        // goes there; with none, the sign-in page says that it is not offered.
        if ($this->page === 'login' && !qs_user_offered('signIn') && qs_user_offers()['sign_in_elsewhere'] !== null) {
            $this->leave(qs_user_offers()['sign_in_elsewhere']);
        }

        // The register page exists ONLY while registering is offered (the
        // account door refuses the operation independently).
        if ($this->page === 'register' && !qs_user_offered('register')) {
            $this->redirect('login');
        }

        // A person's account may be elsewhere: the panel's own page is then not
        // shown, and its address leads there.
        if ($this->page === 'account' && qs_user_offers()['account_elsewhere'] !== null) {
            $this->leave(qs_user_offers()['account_elsewhere']);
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
     * The routes page (dispatch() says when): its own document, outside the
     * layout, whose scripts are the signed-in panel's. The page goes on to where
     * the redirects of dispatch() would have led: the first-run page while the
     * first account waits, the sign-in page otherwise. The body size it shows is
     * what the PHP serving this request needs nginx to accept: the figure setup's
     * nginx item asks for, which the command-line PHP may not know.
     */
    private function renderRoutesCheck(): never {
        header('Cache-Control: no-store');
        require_once SECURE_FOLDER_PATH . '/admin/functions/AdminHelper.php';
        require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';
        $lang = AdminTranslation::getInstance();
        $baseUrl = rtrim(BASE_URL, '/');
        $continueUrl = $this->url($this->needsFirstRun() ? 'setup' : 'login');
        $namespaces = qs_nginx_namespaces();
        $bodySize = qs_nginx_client_max_body_size();
        require SECURE_FOLDER_PATH . '/admin/templates/routes-check.php';
        exit;
    }

    /**
     * Render the current page
     */
    private function render(): void {
        // Admin pages embed the token the page's scripts send back (and the
        // sign-in page is a credential form): they must never come out of a
        // cache.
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
        
        // The page is rendered into a buffer of its own: a template that sends a header (a status, a redirect) does it
        // after the layout has written the page's head, whatever php.ini's output_buffering is (4096 bytes on many
        // hosts, off on others). PHP sends the buffer when the request ends.
        ob_start();

        // Load the layout with the page content
        require_once SECURE_FOLDER_PATH . '/admin/templates/layout.php';
    }
}
