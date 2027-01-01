<?php
/**
 * Admin Panel Helper Functions
 * 
 * Utility functions for the admin panel.
 */

/**
 * Escape HTML to prevent XSS
 */
function adminEscape(string $string): string {
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

/**
 * Escape for use in HTML attributes
 */
function adminAttr(string $string): string {
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

/**
 * The ONE list of what the person a page is drawn for may do, and is called: AdminRouter::access(), which the router hands here
 * before anything draws, so that a template's function reads it with no router at hand. Until then it allows nothing.
 *
 * @param array{commands: list<string>, role: string|null, name: string|null, projects: array<string, list<string>>}|null $given
 *        the router's list, from the router alone
 * @return array{commands: list<string>, role: string|null, name: string|null, projects: array<string, list<string>>}
 */
function adminAccess(?array $given = null): array {
    static $access = ['commands' => [], 'role' => null, 'name' => null, 'projects' => []];
    return $access = $given ?? $access;
}

/**
 * Whether that person may run every one of these commands, a project's in the project they edit; one written `a|b` is held by who
 * may run either. It decides what a page draws and nothing else: each command checks its caller. The scripts' QuickSiteAdmin.canRun()
 * reads the same list.
 */
function adminMayRun(string ...$commands): bool {
    foreach ($commands as $command) {
        if (array_intersect(explode('|', $command), adminAccess()['commands']) === []) {
            return false;
        }
    }
    return true;
}

/**
 * What hides an element from somebody who may not use it, to write inside its tag, its leading space included: the ONE hidden state
 * of the panel, which a rule of admin.css draws nothing for, from the page's first frame, and which every script reads. admin.js
 * (filterByPermissions()) writes the same on what scripts draw.
 */
function adminNotAllowed(bool $allowed): string {
    return $allowed ? '' : ' data-not-allowed aria-hidden="true"';
}

/**
 * The mark of an element that needs commands, to write inside its tag, its leading space included: `data-requires-command` names
 * them, and the hidden state joins it for somebody who may not run them all (adminNotAllowed()). One of them may be `a|b`, either
 * of two (adminMayRun()).
 */
function adminRequires(string ...$commands): string {
    return ' data-requires-command="' . adminAttr(implode(',', $commands)) . '"' . adminNotAllowed(adminMayRun(...$commands));
}

/**
 * The words of the header's mark about the person's agents, on the page and for a pointer or a screen reader. The script that
 * draws it again after a change says the same: wordsOf() (js/core/agents.js).
 *
 * @param array{kind: string, name: string, count: int, ago: int|null} $mark as qs_admin_agent_mark() answers it (agentAccess.php)
 * @return array{text: string, title: string}
 */
function adminAgentMarkWords(array $mark): array {
    if ($mark['kind'] !== 'lives') {
        return ['text' => __admin('agentMark.' . $mark['kind']), 'title' => __admin('agentMark.' . $mark['kind'] . 'Title', ['name' => $mark['name']])];
    }
    $one = $mark['count'] === 1;
    $text = $one ? $mark['name'] : __adminCount('agentMark.several', $mark['count']);
    if ($mark['ago'] === null) {
        return ['text' => $text, 'title' => $text];
    }
    $ago = __adminAgo($mark['ago']);
    return ['text' => $text, 'title' => $one
        ? __admin('agentMark.oneTitle', ['name' => $mark['name'], 'ago' => $ago])
        : __adminCount('agentMark.severalTitle', $mark['count'], ['ago' => $ago])];
}

/**
 * The word that says who to share a project with, where somebody is let in and where they accept: the one sentence that is true of
 * this installation. On one address, whoever can change a project's pages could act in the panel as whoever opens them; where the
 * installation declares its hosts (previewHosts.php), a browser keeps those pages apart from the panel, and another reason stands.
 */
function adminTrustWord(): string {
    return qs_hosts() === null ? 'members.trust.oneAddress' : 'members.trust.ownHosts';
}

/**
 * The command console's categories, in the order it lists them: each one's label in the panel's
 * language, its icon, and its commands. Hand-curated: a command shows on /admin/command only once it
 * is named here. A label is the word the panel already gives the same feature where it has one (its
 * menu entry, or its page's title), so the console and that page read the same; any other label is
 * its own word, under commands.categoryNames.
 */
function getCommandCategories(): array {
    return [
        'route_management' => [
            'label' => __admin('commands.categoryNames.route_management'),
            'icon' => 'route',
            'commands' => ['addRoute', 'deleteRoute', 'setRouteLayout', 'setRouteResolver', 'getRoutes', 'getSiteMap', 'setSiteMapConfig', 'getSocialPreview', 'setSocialPreview', 'getPreviewLink', 'analyzeReachability']
        ],
        'structure_management' => [
            'label' => __admin('commands.categoryNames.structure_management'),
            'icon' => 'structure',
            'commands' => ['getStructure', 'editStructure', 'getRepeatEntry', 'getComponent', 'listComponents', 'listPages', 'findComponentUsages', 'renameComponent', 'deleteComponent', 'duplicateComponent']
        ],
        'node_management' => [
            'label' => __admin('commands.categoryNames.node_management'),
            'icon' => 'nodes',
            'commands' => ['moveNode', 'deleteNode', 'addNode', 'addComplexElement', 'duplicateNode', 'editNode', 'addComponentToNode', 'editComponentToNode']
        ],
        'alias_management' => [
            'label' => __admin('commands.categoryNames.alias_management'),
            'icon' => 'link',
            'commands' => ['createAlias', 'deleteAlias', 'listAliases']
        ],
        'translation_management' => [
            'label' => __admin('nav.translations'),
            'icon' => 'translate',
            'commands' => ['getTranslation', 'getTranslations', 'setTranslationKeys', 'deleteTranslationKeys', 'getTranslationKeys', 'validateTranslations', 'getUnusedTranslationKeys', 'analyzeTranslations', 'cleanOrphanTranslations', 'importStructureTranslations']
        ],
        'language_management' => [
            'label' => __admin('commands.categoryNames.language_management'),
            'icon' => 'language',
            'commands' => ['getLangList', 'getLanguageList', 'checkStructureMulti', 'addLang', 'deleteLang', 'setDefaultLang']
        ],
        'asset_management' => [
            'label' => __admin('commands.categoryNames.asset_management'),
            'icon' => 'image',
            'commands' => ['uploadAsset', 'deleteAsset', 'listAssets', 'editAsset']
        ],
        'style_management' => [
            'label' => __admin('commands.categoryNames.style_management'),
            'icon' => 'palette',
            'commands' => ['getStyles', 'editStyles']
        ],
        'css_variables_rules' => [
            'label' => __admin('commands.categoryNames.css_variables_rules'),
            'icon' => 'css',
            'commands' => ['getRootVariables', 'setRootVariables', 'setThemeMode', 'listStyleRules', 'getStyleRule', 'setStyleRule', 'deleteStyleRule']
        ],
        'css_animations' => [
            'label' => __admin('commands.categoryNames.css_animations'),
            'icon' => 'animation',
            'commands' => ['listKeyframes', 'getKeyframes', 'getAnimatedSelectors', 'setKeyframes', 'deleteKeyframes']
        ],
        'site_customization' => [
            'label' => __admin('commands.categoryNames.site_customization'),
            'icon' => 'settings',
            'commands' => ['editFavicon', 'editTitle']
        ],
        'builds' => [
            'label' => __admin('nav.builds'),
            'icon' => 'package',
            'commands' => ['build', 'getBuild', 'deleteBuild', 'cleanResolverCache', 'downloadBuild']
        ],
        'project_management' => [
            'label' => __admin('commands.categoryNames.project_management'),
            'icon' => 'folder-tree',
            'commands' => ['listProjects', 'createProject', 'cloneProject', 'renameProject', 'deleteProject', 'exportProject', 'importProject', 'downloadExport', 'clearExports', 'backupProject', 'listBackups', 'restoreBackup', 'deleteBackup']
        ],
        // Membership consent model. Marker-scoped roster
        // management, request adjudication + the join-policy knob + the
        // any-member sponsor lane…
        'member_management' => [
            'label' => __admin('members.title'),
            'icon' => 'users',
            'commands' => ['listMembers', 'getProjectRoster', 'inviteMember', 'cancelInvitation', 'changeMemberRole', 'removeMember', 'transferOwnership', 'approveJoinRequest', 'denyJoinRequest', 'proposeMember', 'setJoinPolicy']
        ],
        // The caller's own memberships, whatever project they edit: the My
        // Memberships page's commands. A category with no command is left out,
        // never kept empty: an empty one renders as a category with nothing in it.
        'own_memberships' => [
            'label' => __admin('memberships.title'),
            'icon' => 'users',
            'commands' => ['listMyMemberships', 'listMyInvitations', 'listMyProposals', 'acceptInvitation', 'declineInvitation', 'leaveProject', 'requestToJoin', 'withdrawRequest', 'dismissNotice']
        ],
        'command_history' => [
            'label' => __admin('history.title'),
            'icon' => 'history',
            'commands' => ['getCommandHistory', 'clearCommandHistory']
        ],
        'js_functions' => [
            'label' => __admin('commands.categoryNames.js_functions'),
            'icon' => 'zap',
            'commands' => ['listJsFunctions', 'listDataBindings', 'listInteractions', 'addInteraction', 'editInteraction', 'deleteInteraction', 'getPageEvents', 'addPageEvent', 'editPageEvent', 'deletePageEvent', 'getStateStores', 'setStateStores']
        ],
        'api_registry' => [
            'label' => __admin('apis.title'),
            'icon' => 'globe',
            'commands' => ['listApiEndpoints', 'getApiEndpoint', 'addApi', 'editApi', 'deleteApi', 'setApiKey', 'testApiEndpoint']
        ],
        'oauth_providers' => [
            'label' => __admin('commands.categoryNames.oauth_providers'),
            'icon' => 'shield',
            'commands' => ['listOAuthProviders', 'setOAuthCredentials']
        ],
        'storage_registry' => [
            'label' => __admin('commands.categoryNames.storage_registry'),
            'icon' => 'database',
            'commands' => ['listStorageItems', 'addStorageItem', 'editStorageItem', 'deleteStorageItem', 'scanStorageUsage', 'getConsentStatus', 'generateConsentLayer', 'generateCookiePolicy', 'deleteCookiePolicy']
        ],
        'privacy_registry' => [
            'label' => __admin('nav.privacy'),
            'icon' => 'shield',
            'commands' => ['getPrivacyStatus', 'listSiteSources', 'setCollectedDatum', 'deleteCollectedDatum', 'setPrivacyMapping', 'setPrivacyHost', 'setPrivacyOperator', 'setPrivacyLogs', 'setPrivacyAuthority', 'generatePrivacyPolicy', 'deletePrivacyPolicy', 'setPrivacyCookieSection']
        ],
        'snippet_management' => [
            'label' => __admin('commands.categoryNames.snippet_management'),
            'icon' => 'puzzle',
            'commands' => ['listSnippets', 'getSnippet', 'createSnippet', 'deleteSnippet', 'duplicateSnippet', 'insertSnippet', 'injectSnippetCss']
        ],
        // Install-wide embed policy: it is set at deployment and no command
        // writes it, so the console lists the read alone. The label is the one
        // the panel already uses for this feature — nav.embed-security, the
        // /admin/embed-security page — so the console section and the nav entry
        // read as the same thing.
        'embed_security' => [
            'label' => __admin('nav.embed-security'),
            'icon' => 'shield',
            'commands' => ['getIframeSandbox']
        ],
        'documentation' => [
            'label' => __admin('commands.categoryNames.documentation'),
            'icon' => 'book',
            'commands' => ['help', 'listSiteTemplates']
        ]
    ];
}
