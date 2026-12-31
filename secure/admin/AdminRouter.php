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
     * QS_ALIAS_RESERVED in secure/src/functions/aliasPolicy.php.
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
        'agent-access', // Agent access — the programs a person lets call for them (any authenticated user)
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
     * access check as a direct call to /management/, and /management/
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
     * The caller's role in the project they are editing (getCurrentProject()), or null
     * for nobody and for a member of nothing.
     *
     * It is what a page shows of them. What the caller may do is access().
     */
    public function getTokenRole(): ?string {
        $project = $this->getCurrentProject();
        $row = array_column($this->myMemberships()['memberships'] ?? [], null, 'project')[$project ?? ''] ?? null;
        return is_string($row['role'] ?? null) ? $row['role'] : null;
    }

    /** What the user interface says of the caller's memberships, once asked (myMemberships()); false before. */
    private array|false|null $myMemberships = false;

    /**
     * The caller's memberships, as listMyMemberships answers them: the projects they belong to
     * with their role in each, how much waits for them, and the projects where somebody waits
     * and they may read who. Null for nobody, where the user interface keeps no members,
     * and when it answers a refusal: a page then says no role and no count, and is drawn all
     * the same.
     *
     * Asked once, before the page's first byte (render()), whatever draws from it.
     *
     * @return array{memberships: list<array<string, mixed>>}|null the whole data of the answer
     */
    public function myMemberships(): ?array {
        if ($this->myMemberships !== false) {
            return $this->myMemberships;
        }
        if (qs_caller_id() === null || !$this->keepsMembers()) {
            return $this->myMemberships = null;
        }
        $answer = $this->memberAnswer('listMyMemberships', null);
        $data = $answer['data'] ?? null;
        $sound = $answer['status'] === 200 && is_array($data) && is_array($data['memberships'] ?? null);
        return $this->myMemberships = $sound ? $data : null;
    }

    /**
     * How much waits for the caller, as the menu says it: `mine`, the invitations they may answer and the
     * notices they have not dismissed; `queue`, the people who wait in the projects
     * where they may read who does. Zero for each number nobody told (myMemberships()).
     *
     * js/core/members-badge.js counts the same after a change.
     *
     * @return array{mine: int, queue: int}
     */
    public function waiting(): array {
        $counts = $this->myMemberships()['counts'] ?? null;
        $count = static fn (string $what): int => is_array($counts) && is_int($counts[$what] ?? null) ? max(0, $counts[$what]) : 0;
        return ['mine' => $count('invitations') + $count('notices'), 'queue' => $count('to_decide')];
    }

    /** What the panel shows of the caller's agents, once asked (agentAccess()). */
    private ?array $agentAccess = null;

    /**
     * The caller's agents, the programs they let call for them: what the Agent access page draws from, and what the
     * header of every page says while one lives (qs_admin_agent_mark()). Asked once, before the page's first byte
     * (render()).
     *
     *   offered  whether the user interface offers their list, the account door's listAgentTokens
     *   list     that operation's whole `data`; null where it is not offered, and where it refused or failed: the page is
     *            drawn all the same
     *   spent    by agent's id, how much of its number of changes each has spent: the engine's own count
     *
     * @return array{offered: bool, list: array<string, mixed>|null, spent: array<string, int>}
     */
    public function agentAccess(): array {
        if ($this->agentAccess !== null) {
            return $this->agentAccess;
        }
        require_once SECURE_FOLDER_PATH . '/admin/functions/agentAccess.php';
        $list = qs_admin_agents();
        return $this->agentAccess = [
            'offered' => qs_admin_agents_offered(),
            'list'    => $list,
            'spent'   => qs_admin_agents_spent($list),
        ];
    }

    /** What the caller may run with the project they edit, once asked (allowedCommands()). */
    private ?array $allowedCommands = null;

    /**
     * Every command the caller may run: a project's, in the project they are editing, and
     * the global ones. The user interface's answer (qs_caller_allowed()), asked once for
     * the page and before anything of it is written (dispatch()).
     *
     * The page gate reads it, and access() hands it to what the page draws.
     *
     * @return string[]
     */
    public function allowedCommands(): array {
        require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
        return $this->allowedCommands ??= $this->offeredHere(qs_caller_allowed(getAllCommands(), $this->getCurrentProject()));
    }

    /**
     * Whether the user interface keeps who belongs to a project (qs_keeps_members()). Where it
     * keeps none, each member command answers that it doesn't, so the panel offers none of them:
     * no menu entry, no count, no block on the Dashboard; the Members and My memberships pages,
     * opened from their address, say it.
     */
    public function keepsMembers(): bool {
        require_once SECURE_FOLDER_PATH . '/src/functions/memberVerbs.php';
        return qs_keeps_members();
    }

    /**
     * Commands without those this installation refuses to everybody: the member commands, where
     * the user interface keeps no members.
     *
     * @param string[] $commands
     * @return string[]
     */
    private function offeredHere(array $commands): array {
        return $this->keepsMembers() ? $commands : array_values(array_diff($commands, array_keys(QS_MEMBER_VERBS)));
    }

    /**
     * What a member command answers, for a page to draw from: its status, its code, its message
     * and its data. A wait it asks for is said in no header: it is that command's, and the page
     * is drawn all the same.
     *
     * @return array<string, mixed>
     */
    private function memberAnswer(string $command, ?string $project): array {
        $answer = qs_member_verb($command, [], $project)->toArray();
        header_remove('Retry-After');
        return $answer;
    }

    /** What the Members page draws, once asked (members()). */
    private ?array $members = null;

    /**
     * Who belongs to the edited project, for the Members page: the one command it reads, and that
     * command's whole answer. listMembers for somebody who may run it, since it also says who
     * waits; getProjectRoster for anybody else; neither, and no answer, for who may run neither.
     *
     * Asked once, before the page's first byte (render()): the page draws its sections from the
     * answer and hands it to its script, which asks again only once something changed.
     *
     * @return array{command: string|null, answer: array<string, mixed>|null}
     */
    public function members(): array {
        if ($this->members !== null) {
            return $this->members;
        }
        $command = array_values(array_intersect(['listMembers', 'getProjectRoster'], $this->allowedCommands()))[0] ?? null;
        return $this->members = [
            'command' => $command,
            'answer'  => $command === null ? null : $this->memberAnswer($command, $this->getCurrentProject()),
        ];
    }

    /**
     * The commands a page asks about in each of the caller's projects, by page, for one that
     * speaks of projects other than the edited one: My memberships offers the Builds page of
     * each project whose build they may read, the Dashboard's My total space the deletion
     * of each project they may delete, and Agent access the History of each project whose
     * history they may read, and a backup of each they may save one of.
     */
    private const COMMANDS_PER_PROJECT = ['memberships' => ['getBuild'], 'dashboard' => ['deleteProject'], 'agent-access' => ['getCommandHistory', 'backupProject']];

    /** The ONE list of what the page may say and offer, once asked (access()). */
    private ?array $access = null;

    /**
     * The ONE list a page says and offers things by, about the person it is drawn for: the
     * templates read it (adminAccess(), AdminHelper.php), and the layout puts it in the
     * page's configuration, where every script reads it (QUICKSITE_CONFIG.access). Nothing
     * of a page asks the user interface again. It is asked once, before the page's first
     * byte (render()).
     *
     *   commands   the commands they may run, sorted by name: allowedCommands()
     *   role       their role in the project they edit, or null: what a page shows of them; it allows nothing
     *   name       their display name, or null when the user interface knows none
     *   projects   for each of their projects, which of the page's COMMANDS_PER_PROJECT they may run there;
     *              none on a page that names no such command
     *
     * It decides what the panel shows, never what runs: each command checks its caller.
     *
     * @return array{commands: list<string>, role: string|null, name: string|null, projects: array<string, list<string>>}
     */
    public function access(): array {
        if ($this->access !== null) {
            return $this->access;
        }
        $callerId = qs_caller_id();
        $commands = $callerId === null ? [] : $this->allowedCommands();
        sort($commands);
        $projects = [];
        $perProject = self::COMMANDS_PER_PROJECT[$this->page] ?? [];
        foreach ($perProject === [] ? [] : qs_caller_projects()['projects'] as $id) {
            $projects[$id] = $this->offeredHere(qs_caller_allowed($perProject, $id));
        }
        return $this->access = [
            'commands' => $commands,
            'role'     => $this->getTokenRole(),
            'name'     => $callerId === null ? null : qs_person_ref($callerId)['name'],
            'projects' => $projects,
        ];
    }

    /** What the caller chose of the panel, once asked (panelChoices()). */
    private ?array $panelChoices = null;

    /**
     * What the caller chose of the panel itself, as the user interface keeps it for them, asked once before the
     * page's first byte (render()) and drawn by the layout:
     *
     *   stars      the projects they starred, among theirs: first in every project list. null when the user interface
     *              keeps no stars, and the panel then draws no star
     *   modes      whether it keeps their preferences, so that they have a menu to choose: without, the panel draws the
     *              whole menu, with no Mode row and no chooser
     *   menu_mode  the menu they chose, `simple` or `advanced` (QS_PANEL_MODES), or null while they have chosen none
     *
     * Nothing here grants anything: each command and each page asks allowed().
     *
     * @return array{stars: list<string>|null, modes: bool, menu_mode: string|null}
     */
    public function panelChoices(): array {
        if ($this->panelChoices !== null) {
            return $this->panelChoices;
        }
        $callerId = qs_caller_id();
        if ($callerId === null) {
            return $this->panelChoices = ['stars' => null, 'modes' => false, 'menu_mode' => null];
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
        require_once SECURE_FOLDER_PATH . '/admin/functions/panelMenu.php'; // QS_PANEL_PREFERENCES, the names the engine declares
        $projects = qs_caller_projects()['projects'];
        $stars = qs_user_ask(static fn (\QuickSite\People $people): ?array => $people->stars($callerId, $projects));
        $preferences = qs_user_ask(static fn (\QuickSite\People $people): ?array => $people->preferences($callerId, QS_PANEL_PREFERENCES));
        $mode = null;
        foreach ($preferences ?? [] as $preference) {
            if ($preference['name'] === QS_PANEL_MODE_PREFERENCE) {
                $mode = $preference['value'];
            }
        }
        return $this->panelChoices = ['stars' => $stars, 'modes' => $preferences !== null, 'menu_mode' => $mode];
    }

    /** The caller's projects, once read (myProjectIds()). */
    private ?array $myProjectIds = null;

    /**
     * The ids of the caller's projects, as the user interface answers them
     * (qs_caller_projects()), in the order the header lists them: by name, then by id, since
     * two projects may share a name.
     *
     * @return string[]
     */
    public function myProjectIds(): array {
        if ($this->myProjectIds !== null) {
            return $this->myProjectIds;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php';
        $names = [];
        foreach (qs_caller_projects()['projects'] as $id) {
            $names[$id] = mb_strtolower(qs_project_display_name($id), 'UTF-8');
        }
        $ids = array_keys($names);
        usort($ids, static fn (string $a, string $b): int => [$names[$a], $a] <=> [$names[$b], $b]);
        return $this->myProjectIds = $ids;
    }

    /** The project the caller edits, as the request first read it (getCurrentProject()), and whether it was read. */
    private ?string $currentProject = null;
    private bool $currentProjectRead = false;

    /**
     * The project THIS user is EDITING: the one they selected, while it is among their
     * projects; else the first of them in the header's own order.
     *
     * "Switching project" (header picker AND the dashboard) means switching which project
     * you EDIT — this value — kept for the person by the user interface, and written through
     * the account door's selectProject (not a command). The editor marker, badge and
     * preview follow it; every project is authored and previewed at its own /p/<id>/.
     * A UX pointer only — the dispatcher asks about the project each request names.
     *
     * An account that is a member of NOTHING gets `null`, not a fallback project.
     * There is no installation-wide project to fall back to, and inventing one would hand
     * a non-member somebody else's project id. null means "show the empty state".
     *
     * It is read once and kept for the request: what the caller may run is asked about
     * this project, so the page that says so is about the same one to its last line.
     *
     * @return string|null the edited project id, or null if none resolvable
     */
    public function getCurrentProject(): ?string {
        if ($this->currentProjectRead) {
            return $this->currentProject;
        }
        // null, a member of nothing: the panel's empty state
        $this->currentProject = qs_caller_projects()['selected'] ?? $this->myProjectIds()[0] ?? null;
        $this->currentProjectRead = true;
        return $this->currentProject;
    }

    /**
     * The absolute URL a project's own site is served at — its surface-B view `/p/<id>`.
     *
     * THE single answer to "where does this project live, as a URL?": on the installation's
     * one address, or on the project's own host where it declares its hosts (qs_project_base()).
     *
     * Returned WITHOUT a trailing slash so callers append '/assets/...' the way they do
     * with baseUrl. Callers that navigate a browser there add the slash themselves.
     *
     * @param string|null $project project id; defaults to the EDITED project.
     * @return string e.g. 'http://host/p/test', or the bare install base when no project.
     */
    public function projectSiteBase(?string $project = null): string {
        $project = $project ?? $this->getCurrentProject();
        if ($project === null || $project === '') {
            return rtrim(BASE_URL, '/');
        }
        return qs_project_base($project) . '/p/' . rawurlencode($project);
    }

    /**
     * Where the panel's own documents read a file of the EDITED project's `public/` (a picture, a font, a sound, a
     * video, the stylesheet): the panel's reader (projectFiles.php), never the address its pages are at. Every page's
     * scripts have it as QUICKSITE_CONFIG.projectFileBase, and one of them makes an address of it (js/core/project-file.js).
     *
     * @return string e.g. 'http://host/admin/files/test', or '' when no project is edited.
     */
    public function projectFileBase(): string {
        $project = (string) $this->getCurrentProject();
        return $project === '' ? '' : $this->getBaseUrl() . '/' . QS_PANEL_FILES . '/' . rawurlencode($project);
    }

    /**
     * Pages that require at least one specific command: the caller must be allowed one of
     * those listed, in the project they edit. Pages not listed here are open to all
     * authenticated users.
     */
    private const PAGE_PERMISSIONS = [
        'media'          => ['listAssets', 'uploadAsset'],
        'sitemap'        => ['getSiteMap', 'addRoute'],
        // Builds: gated on the READ only. getBuild is content.read, so whoever
        // reads the site reaches the page and can see whether a build exists, how
        // big it is and what the project's space situation looks like; the
        // build / download / delete CONTROLS are separately gated in the page,
        // because those three live in the `build` category.
        'builds'         => ['getBuild'],
        // Social previews: gated on the READ only, as Builds is. getSocialPreview is content.read,
        // so whoever reads the site sees the cards and the values; the controls that write
        // (setSocialPreview, route.write) are hidden in the page from someone without it.
        'social-previews' => ['getSocialPreview'],
        // Translations: gated on the READ only, as Social previews is. getTranslations is content.read, so whoever
        // reads the site sees the words; the controls that write (translation.write) are drawn by translations.js
        // only for someone who can run their command.
        'translations'   => ['getTranslations'],
        // The `history` category is a right apart, so this is a REAL gate rather
        // than chrome-hiding: somebody without it never receives the page. The nav
        // entry arrives hidden for them, which hides and no more; this is what makes
        // the page unreachable.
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
        // Project Members page: whoever may read who is on the project passes, since
        // all the page offers comes with that answer (members()); non-members of the
        // edited project (an account that is a member of nothing included) bounce to
        // dashboard.
        // 'memberships' is deliberately ABSENT: the self-service inbox must work
        // for every authenticated account, 0-membership included.
        'members'        => ['listMembers', 'getProjectRoster'],
        // 'workflows' is no longer gated by callAi: AI calls now happen in
        // the browser via QSAiCall (no PHP proxy). Any admin user can open
        // the workflows UI.
    ];

    /**
     * Whether the caller may open a page: one that lists no command, or one of whose
     * commands they may run. The Members page opens to anybody where the user interface
     * keeps no members: it says so, and nothing else.
     */
    public function canAccessPage(string $page): bool {
        return !isset(self::PAGE_PERMISSIONS[$page])
            || ($page === 'members' && !$this->keepsMembers())
            || array_intersect(self::PAGE_PERMISSIONS[$page], $this->allowedCommands()) !== [];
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

        // A PREVIEW OPENED WITH NO PASS. Where the installation declares its hosts
        // (previewHosts.php), a project's own host sends here whoever opens a page of it in
        // a tab and carries no pass. Nobody signed in gets the sign-in page at this very
        // address, which the page then asks again (login.js); somebody signed in goes back
        // with a ticket, or gets the previews' own 404 (openPreview()). On one address no
        // page has this name.
        if ($this->page === 'open' && qs_hosts() !== null) {
            if ($this->isAuthenticated()) {
                $this->openPreview();
            }
            $this->page = 'login';
            $this->comesBack = true;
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

        // The page's own gate, by what the caller may run.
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

    /** Whether the sign-in page is drawn at another address than its own, to be asked again once signed in (comesBack()). */
    private bool $comesBack = false;

    /**
     * Whether a sign-in on this page leads back to the address the page is at, rather than to the
     * Dashboard: somebody not signed in followed a link to a preview (dispatch()).
     */
    public function comesBack(): bool {
        return $this->comesBack;
    }

    /**
     * The panel's half of the way to a page of a project on its own host, for somebody signed in:
     * a ticket (previewPass.php), taken there in the address asked for. The host spends it, gives the browser a pass
     * and shows the page, with nothing to see of the way.
     *
     *   GET /admin/open?project=<the host's name for it>&by=<the asking browser's digest>&to=<the path and query asked there>
     *
     * The digest is the project's host's, for the browser that began the way (qs_ask_begin()): the ticket serves in that one alone.
     * Asked with none, by a link somebody kept, the way begins at the project's host. The ticket is the first thing of the
     * query it goes back in, so that nothing asked for by the address stands before it.
     *
     * A project that is not among theirs gets the previews' gate's own 404, the same whether a
     * project has the name or none does. Both values come in an address anybody can write: the
     * project is compared with their list, and `to` is kept only when it is an address of that
     * project, then composed against the project's own host. A frame, a picture or a script of
     * another page gets no ticket, where the browser says what it asks for.
     *
     * A browser that keeps no cookie of the project's host would come back here without end: the
     * same page asked a third time in a few seconds is answered by a page of the panel that says so.
     */
    private function openPreview(): never {
        require_once SECURE_FOLDER_PATH . '/src/functions/surfaceB.php';
        require_once SECURE_FOLDER_PATH . '/src/functions/previewPass.php';
        $project = $_GET['project'] ?? null;
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
            || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') !== 'document'
            || !is_string($project)
            || !in_array($project, qs_caller_projects()['projects'], true)
            || !qs_project_has_host($project)) {
            qs_sb_deny(404, 'This site is not available.');
        }

        $space = PUBLIC_FOLDER_SPACE === '' ? '' : '/' . PUBLIC_FOLDER_SPACE;
        $home  = $space . '/p/' . $project;
        [$path, $query] = array_pad(explode('?', qs_site_path($_GET['to'] ?? null) ?? '', 2), 2, '');
        // An address of this project, in the characters a browser sends, and with no part a browser would step out of it by
        // (`..`, a dot written %2e too, a backslash read as a slash): anything else leads to its first page.
        if (preg_match('#^' . preg_quote($home, '#') . '(?:/[^\x00-\x20\x7f\#\\\\]*)?\z#', $path) !== 1 || preg_match('#/(?:\.|%2e){1,2}(?:/|\z)#i', $path) === 1
            || preg_match('/[\x00-\x20\x7f\#]/', $query) === 1) {
            [$path, $query] = [$home . '/', ''];
        }

        // A ticket is a file in tmp/: one the server closed to PHP is said as such, and by nothing below, which speaks of the browser.
        require_once SECURE_FOLDER_PATH . '/src/functions/dataFolders.php';
        qs_data_folders_stop_panel(QS_FATAL_SHAPE_HTML, 'tmp');

        $browser = $_GET['by'] ?? null;
        if (!is_string($browser) || preg_match('/^[0-9a-f]{64}\z/', $browser) !== 1) {
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            header('Location: ' . qs_project_origin($project) . $path . ($query === '' ? '' : '?' . $query), true, 302);
            exit;
        }

        // How many times in a row this browser came for this page: a name and a number, kept a few seconds.
        $page  = substr(hash('sha256', $project . "\n" . $path . '?' . $query), 0, 16);
        $kept  = $_COOKIE[self::OPENED_COOKIE] ?? null;
        $times = is_string($kept) && preg_match('/^' . $page . '\.([1-9])\z/', $kept, $seen) === 1 ? (int) $seen[1] + 1 : 1;
        $again = $times < self::OPENED_TIMES;
        $ticket = $again ? qs_ticket_make(\QuickSite\Caller::current(), $project, 'tab', $browser) : null;
        // A time the browser was sent there, and no other: one with no ticket to give says nothing of its cookies.
        if (!$again || $ticket !== null) {
            header('Set-Cookie: ' . self::OPENED_COOKIE . '=' . ($again ? "$page.$times" : '') . '; Max-Age=' . ($again ? self::OPENED_SECONDS : 0)
                . '; Path=' . $space . '/admin; HttpOnly; SameSite=Lax' . (qs_request_is_https() ? '; Secure' : ''), false);
        }
        if (!$again) {
            $this->page = 'open';
            $this->render();
            exit;
        }
        if ($ticket === null) {
            // PHP's error log says why it could not be kept.
            require_once SECURE_FOLDER_PATH . '/src/functions/errorHygiene.php';
            qs_fatal_respond(QS_FATAL_SHAPE_HTML, 'preview', 'A preview\'s reader could not be kept in <secure>/' . QS_PASS_FOLDER . '.', __FILE__, __LINE__);
            exit;
        }
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . qs_project_origin($project) . $path . '?_qs_ticket=' . $ticket . ($query === '' ? '' : '&' . $query), true, 302);
        exit;
    }

    /** openPreview()'s count: its cookie, how long it is kept, and the time that is one too many. */
    private const OPENED_COOKIE = 'qs_open';
    private const OPENED_SECONDS = 15;
    private const OPENED_TIMES = 3;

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

        // Everything the page says or offers by who reads it is asked here, whatever the
        // page, and handed to what draws it. Nothing is written yet, so a fault of the
        // user interface still gets its crash page whole.
        adminAccess($this->access());
        $this->panelChoices();
        $this->agentAccess();
        if ($this->page === 'members') {
            $this->members();
        }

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
