<?php
/**
 * Command CATEGORIES — which commands go together, and what is asked before one runs.
 *
 * This is the single source of truth for "which commands live in which capability
 * bucket". A person is granted categories, never a command by its name: the access
 * check (AuthManagement.php, qs_caller_allowed()) resolves
 *   command -> category -> scope -> does it need a grant? -> the user interface's answer
 * and hands the interface each command with its category. Who is granted what is never
 * said here: it is the interface's to decide. The shipped implementation decides it by
 * role, in <secure>/user-examples/settings/roles.php.example.
 *
 * Engine plumbing → stays PHP (CLAUDE.md: internal admin config the engine consumes;
 * NOT author-extended). Every command in routes.php belongs to exactly ONE category
 * (verified 1:1), and a routed command in none is refused to everyone. Adding a new
 * command = add its name to exactly one category here (see MAINTAINING.md "Adding a new
 * command").
 *
 * Category shape:
 *   'scope'   => 'project' | 'global'
 *                a project's command names a project in its address, and always needs a grant in it
 *   'access'  => (GLOBAL only) 'any'   = anyone signed in: the user interface is not asked, but
 *                                        about an agent that calls for them (qs_caller_allowed())
 *                              'grant' = the user interface is asked, with no project
 *                any other value, or none, counts as 'grant': closed unless the interface says yes
 *   'commands'=> string[]  (never empty: the 1:1 check cannot see an empty category)
 */

return [
    // ====================================================================
    // PROJECT-SCOPED — always asked of the user interface, with the project
    // ====================================================================

    // Read-only content + analysis. No secrets.
    'content.read' => [
        'scope' => 'project',
        'commands' => [
            'getRoutes', 'getSiteMap', 'getPreviewLink', 'getStructure', 'getComponent', 'listComponents',
            'listPages', 'findComponentUsages', 'getTranslation', 'getTranslations',
            'getTranslationKeys', 'getLangList', 'checkStructureMulti',
            'validateTranslations', 'getUnusedTranslationKeys', 'analyzeTranslations',
            'analyzeReachability', 'listAssets', 'getStyles', 'getRootVariables',
            'listStyleRules', 'getStyleRule', 'listKeyframes', 'getKeyframes',
            'getAnimatedSelectors', 'listAliases', 'listJsFunctions',
            'listDataBindings', 'listInteractions', 'getPageEvents', 'getStateStores',
            'listSnippets', 'getSnippet', 'getIframeSandbox', 'getBuild', 'getSocialPreview',
        ],
    ],

    // Integration config metadata (secrets ALWAYS redacted, whoever reads).
    // Not "content" — reading a site is no reason to enumerate its integrations.
    'config.read' => [
        'scope' => 'project',
        'commands' => [
            'listApiEndpoints', 'getApiEndpoint', 'listOAuthProviders',
            'listStorageItems', 'scanStorageUsage', 'getConsentStatus', 'getPrivacyStatus',
            'listSiteSources',
        ],
    ],

    // Structure / node / component / snippet + title edits.
    'content.write' => [
        'scope' => 'project',
        'commands' => [
            'editStructure', 'addNode', 'editNode', 'moveNode', 'deleteNode', 'duplicateNode',
            'addComplexElement', 'addComponentToNode', 'editComponentToNode', 'renameComponent', 'deleteComponent',
            'duplicateComponent', 'createSnippet', 'deleteSnippet', 'duplicateSnippet',
            'insertSnippet', 'editTitle',
            // It changes nothing, and stands beside the writes it serves: it shows what no page shows yet, which only whoever
            // may place it needs. It asks a source, so it counts as a test of an API does.
            'getRepeatEntry',
        ],
    ],

    // Translations + language management.
    'translation.write' => [
        'scope' => 'project',
        'commands' => [
            'setTranslationKeys', 'deleteTranslationKeys', 'addLang', 'deleteLang',
            'setDefaultLang', 'cleanOrphanTranslations', 'importStructureTranslations',
        ],
    ],

    // Routes + aliases.
    'route.write' => [
        'scope' => 'project',
        // setSiteMapConfig writes the sitemap sidecar AND publishes sitemap.txt —
        // it decides which routes the world sees, so it belongs with the route
        // writers, not with the read-only getSiteMap. setSocialPreview decides the
        // card a shared link of the site gets, beside it; getSocialPreview reads.
        'commands' => ['addRoute', 'deleteRoute', 'setRouteLayout', 'createAlias', 'deleteAlias', 'setSiteMapConfig', 'setSocialPreview'],
    ],

    // Server-side data source wiring: what a page reads on the server. Apart from route.write,
    // which decides a site's addresses and none of what its server asks elsewhere.
    'resolver.manage' => [
        'scope' => 'project',
        'commands' => ['setRouteResolver'],
    ],

    // Assets + favicon (uploadAsset's URL mode is guarded against SSRF).
    'asset.write' => [
        'scope' => 'project',
        'commands' => ['uploadAsset', 'editAsset', 'deleteAsset', 'editFavicon'],
    ],

    // Interactions / page events / state stores (JS-verb surface).
    'interaction.write' => [
        'scope' => 'project',
        'commands' => [
            'addInteraction', 'editInteraction', 'deleteInteraction', 'addPageEvent',
            'editPageEvent', 'deletePageEvent', 'setStateStores',
        ],
    ],

    // Privacy / consent / cookie copy — legally sensitive but content-level.
    'privacy.manage' => [
        'scope' => 'project',
        'commands' => [
            'addStorageItem', 'editStorageItem', 'deleteStorageItem',
            'generateConsentLayer', 'generateCookiePolicy', 'deleteCookiePolicy',
            'setCollectedDatum', 'deleteCollectedDatum', 'setPrivacyMapping', 'setPrivacyHost',
            'setPrivacyOperator', 'setPrivacyLogs', 'setPrivacyAuthority',
            'setPrivacyCookieSection', 'generatePrivacyPolicy', 'deletePrivacyPolicy',
        ],
    ],

    // CSS / variables / keyframes / theme / snippet CSS injection.
    'style.write' => [
        'scope' => 'project',
        'commands' => [
            'editStyles', 'setStyleRule', 'deleteStyleRule', 'setKeyframes', 'deleteKeyframes',
            'setRootVariables', 'setThemeMode', 'injectSnippetCss',
        ],
    ],

    // Build lifecycle (the getBuild read is content.read).
    'build' => [
        'scope' => 'project',
        'commands' => ['build', 'deleteBuild', 'cleanResolverCache', 'downloadBuild'],
    ],

    // API registry writes, and the test of an endpoint (a request the server makes). Never a key:
    // somebody may set up an API without entering its key.
    'api.manage' => [
        'scope' => 'project',
        'commands' => ['addApi', 'editApi', 'deleteApi', 'testApiEndpoint'],
    ],

    // The keys the project's own APIs ask for, each saved for one server and never answered.
    'api.keys' => [
        'scope' => 'project',
        'commands' => ['setApiKey'],
    ],

    // The project's own OAuth keys (client secrets). The providers themselves belong to the
    // installation: a file its operator edits, which no command writes.
    'oauth.manage' => [
        'scope' => 'project',
        'commands' => ['setOAuthCredentials'],
    ],

    // Full-data dumps + zip-slip surface (backup/export/import/clone). cloneProject
    // also asks for createProject (projects.create): a clone is a new project.
    'project.data' => [
        'scope' => 'project',
        'commands' => [
            'backupProject', 'listBackups', 'restoreBackup', 'deleteBackup', 'exportProject',
            'downloadExport', 'clearExports', 'cloneProject',
        ],
    ],

    // Command history — an entry holds what a request was sent, and who sent it.
    'history' => [
        'scope' => 'project',
        'commands' => ['getCommandHistory', 'clearCommandHistory'],
    ],

    // Deleting the project, for good.
    'project.delete' => [
        'scope' => 'project',
        'commands' => ['deleteProject'],
    ],

    // Project-level settings knobs.
    // setJoinPolicy opens/closes the self-service request lane.
    'project.settings' => [
        'scope' => 'project',
        'commands' => ['setJoinPolicy'],
    ],

    // Membership management — consent model: invitations +
    // join-request adjudication, never direct adds. Who may do what to whom is
    // the user interface's to say (UserMemberships). Targeting is by user_id
    // only.
    'project.members' => [
        'scope' => 'project',
        'commands' => ['listMembers', 'inviteMember', 'cancelInvitation', 'changeMemberRole', 'removeMember', 'approveJoinRequest', 'denyJoinRequest'],
    ],

    // The reduced roster: active members only — who they are and their role, NO
    // pending queue (that is listMembers', in project.members). A category of its
    // own, so that "who is on this project with me" can be granted without the
    // queue.
    'project.roster' => [
        'scope' => 'project',
        'commands' => ['getProjectRoster'],
    ],

    // The sponsor lane: VOUCHING for an outsider (direction:'request' entry,
    // mandatory note, no engagement of the target). Authority stays with
    // approveJoinRequest: a proposal grants nothing and notifies nobody until
    // validated.
    'project.propose' => [
        'scope' => 'project',
        'commands' => ['proposeMember'],
    ],

    // Handing the project on, and choosing what it is called.
    'project.ownership' => [
        'scope' => 'project',
        'commands' => ['transferOwnership', 'renameProject'],
    ],

    // ====================================================================
    // GLOBAL — no project; `access` says whether the user interface is asked about a person
    // ====================================================================

    // What the installation says of itself, the same to everyone: its commands
    // (help, also served pre-auth: index.php PUBLIC_COMMANDS) and its language
    // list, which a project's languages must come from. The list belongs to no
    // project: whoever creates their first one has no project to name.
    'documentation' => [
        'scope' => 'global',
        'access' => 'any',
        'commands' => ['help', 'getLanguageList', 'listSiteTemplates'],
    ],

    // NOTE — what is about a person's account is no command. Signing in and out
    // and an account's own operations are answered at the account door
    // (/management/account/<name>) by the user interface, and so are the search
    // for a person and the contacts; an account's footprint is an arm of
    // /admin/api (space-usage). No category gates either: each recognizes its
    // caller itself.

    // "My projects" surface: the OUTPUT is filtered to the caller's own, so
    // anyone signed in may ask.
    'projects.list' => [
        'scope' => 'global',
        'access' => 'any',
        'commands' => ['listProjects'],
    ],

    // What a person does about their own memberships: they read what waits for
    // them, answer an invitation, ask to join, take back what they asked, leave,
    // dismiss a notice. Whoever is invited or asks belongs to no project yet, so
    // none is named in the address and no grant is asked for: the project is a
    // field, and the user interface acts on what is the caller's own alone
    // (UserMemberships).
    'memberships.own' => [
        'scope' => 'global',
        'access' => 'any',
        'commands' => ['listMyMemberships', 'listMyInvitations', 'listMyProposals',
            'acceptInvitation', 'declineInvitation', 'leaveProject', 'requestToJoin', 'withdrawRequest', 'dismissNotice'],
    ],

    // Creating a project, whose creator becomes its sole owner: asked of the user
    // interface, with no project to name, so an installation decides who may.
    // importProject is create-from-archive: it mints a NEW project (no marker can
    // exist for a project that does not exist yet), whose importer is its sole
    // owner, whatever the archive holds — so it is GLOBAL like
    // createProject, not the project-scoped project.data. The deep ZIP-internal
    // path/zip-slip sweep is importProject's own.
    'projects.create' => [
        'scope' => 'global',
        'access' => 'grant',
        'commands' => ['createProject', 'importProject'],
    ],

    // NOTE — a global command is asked about with no project, so nothing somebody
    // holds in one of their projects grants it: there is no "owner of some project"
    // to gate on, since anyone who may create a project would be one. What acts on
    // the whole installation (updating the engine, deciding what a domain serves) is
    // done on the server, by whoever has a shell there, and is no command.
    //
    // The project a person edits is their own, not a command: choosing it changes
    // nothing of the project. The user interface keeps it for them, and the panel
    // writes it at the account door (selectProject).
];
