<?php
/**
 * Admin Panel Base Layout
 * 
 * Main template wrapper for all admin pages.
 * Uses the site's CSS variables but with darker admin theme.
 */

// qs_inline_script_json(), the encoder for a value in an inline script.
require_once SECURE_FOLDER_PATH . '/src/functions/runtimeHandoff.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php'; // qs_project_default_language

// Base URL (needed early for asset helper)
$baseUrl = rtrim(BASE_URL, '/');

// Asset version for cache-busting (bump on release or use filemtime for dev)
$assetVersion = '1.0.0';

// Helper to get versioned asset URL
$versionedAsset = function($path) use ($baseUrl, $assetVersion) {
    // In development, use filemtime for instant cache invalidation
    $fullPath = ADMIN_ASSET_ROOT . '/admin/assets' . $path;
    if (file_exists($fullPath)) {
        $version = filemtime($fullPath);
    } else {
        $version = $assetVersion;
    }
    return $baseUrl . '/admin/assets' . $path . '?v=' . $version;
};

// login + register + setup are the pages shown to nobody signed in: minimal
// centered chrome, no menu. Their scripts ask the account door, so the client
// (api.js) and the panel's words are loaded for them too, with no token.
$isLoginPage = in_array($router->getPage(), ['login', 'register', 'setup'], true);
$isPreviewPage = $router->getPage() === 'preview';
$currentPage = $router->getPage();

// Client transport wiring. The admin client must (a) know which
// commands are project-scoped (to prepend the '/management/p/<id>/' marker) and
// (b) know which project it is working with. Both come from the authoritative
// server source: the scope set from categories.php, and the EDITED project
// (getCurrentProject = the one the caller selected) — the same project the
// preview iframe + the dashboard use, so editor/preview/badge/dashboard all agree.
// Emitted into QUICKSITE_CONFIG below + used for the badge. currentProject is a UX
// default only — the server re-authorizes every call.
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
$globalCommands = getGlobalCommands();
$currentProject = $isLoginPage ? null : $router->getCurrentProject();   // the project you EDIT

// The header picker lists the caller's projects so they can switch what they edit, in the router's
// order: by name, then by id.
// "Back to site" + the preview always target /p/<id>/ — every project is reached that way.
// A project's /p/<id>/ is a plain browser navigation with no headers of its own. On one
// address it is recognized by the session cookie, which the browser already sends because
// the panel and surface B share an origin and the cookie's path is '/'; on a host of the
// project's own, by a pass (previewPass.php). Nothing extra is emitted here.
$myProjectIds = $router->myProjectIds();
// What the person chose of the panel, as the user interface keeps it for them (AdminRouter::panelChoices(), asked
// before the page's first byte). Their stars come first in every project list, which the page orders
// (QuickSiteAdmin.orderProjectSelect) from this list; null when the user interface keeps no stars, and then no star is
// drawn. Their mode is null until they pick one: a display preference and nothing else, it decides which menu entries
// are drawn (and shows a line on a page of the advanced menu opened in simple); no permission and no command reads it.
// Where the user interface keeps no preferences there is no mode: the whole menu, no Mode row, no chooser.
$panelChoices = $isLoginPage ? ['stars' => null, 'modes' => false, 'menu_mode' => null] : $router->panelChoices();
$starredProjects = $panelChoices['stars'];
$panelModes = $panelChoices['modes'];
$panelMode = $panelChoices['menu_mode'];
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php'; // qs_project_label (the picker)
// qs_user_offered(), qs_user_offers(): which of the account door's operations the account menu draws.
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
if (!$isLoginPage) {
    $__pkUserId = qs_caller_id();
}

// The write rate as it stands for this account (quota.php): every window with what
// is left of it, the batch runner's patience, and the commands that never count.
// The header shows it whenever a window is set; each counted command's answer
// updates it from then on. No window = the rate is off and nothing is shown.
$writeRatePanel = null;
if (!$isLoginPage && !empty($__pkUserId)) {
    require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
    $writeRatePanel = qs_write_rate_panel($__pkUserId);
}

// The page's title: its nav.<page> word, which every page the router knows has (a page without one shows the key). What a
// browser that keeps no cookie of a preview's host is told (open.php) is no page of the panel's: its title is its own.
$pageTitle = __admin($currentPage === 'open' ? 'errors.previewCookie.title' : 'nav.' . $currentPage);

// Who the page is drawn for: their name, or the panel's word when the user interface knows none, and their role in the project
// they edit, null for a member of nothing (AdminRouter::access()).
$panelAccess = adminAccess();
$panelUserName = $panelAccess['name'] ?? __admin('nav.unknownUser');
$panelUserRole = $panelAccess['role'];

// Whether they may have agents, the programs they let call for them (AdminRouter::agentAccess()).
$agentsOffered = !$isLoginPage && $router->agentAccess()['offered'];

// Get available admin languages and current language
$adminLang = AdminTranslation::getInstance();
$availableLangs = $adminLang->getAvailableLanguages();
$currentLang = $adminLang->getCurrentLanguage();

// Language display names
$langNames = [
    'en' => 'English',
    'fr' => 'Français',
    'es' => 'Español',
    'de' => 'Deutsch',
    'it' => 'Italiano',
    'pt' => 'Português',
    'nl' => 'Nederlands',
    'ja' => '日本語',
    'zh' => '中文',
    'ko' => '한국어'
];
?>
<!DOCTYPE html>
<html lang="<?= adminEscape($lang->getCurrentLanguage()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= adminEscape(__admin('common.appName')) ?> - <?= adminEscape($pageTitle) ?></title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/png" sizes="64x64" href="<?= $baseUrl ?>/admin/assets/images/favicon.png">
    <link rel="icon" type="image/svg+xml" sizes="any" href="<?= $baseUrl ?>/admin/assets/images/logo.svg">
    
    <!-- Early language redirect from localStorage -->
    <script>
    (function() {
        var stored = localStorage.getItem('quicksite_admin_lang');
        // The value ultimately comes from ?lang=. Its shape is gated (AdminTranslation::isValidLanguage), and it
        // is written by the encoder of every value in an inline script, so nothing can break out either way.
        var current = <?= qs_inline_script_json($currentLang) ?>;
        var url = new URL(window.location.href);
        // Only redirect if stored lang differs and we're not already setting it via URL
        if (stored && stored !== current && !url.searchParams.has('lang')) {
            url.searchParams.set('lang', stored);
            window.location.replace(url.toString());
        }
    })();
    </script>
    
    <!-- Admin-specific styles -->
    <link rel="stylesheet" href="<?= $versionedAsset('/admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/tag-examples.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/oauth-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/storage-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/privacy-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/members-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/builds-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/social-previews.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/translations-admin.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/searchable-select.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/bubble.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/preview-ai-tools.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/preview-srcset-field.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/new-project.css') ?>">
    <link rel="stylesheet" href="<?= $versionedAsset('/css/agent-access.css') ?>">
    <!-- The three views: every media query of the panel. Stays the last stylesheet. -->
    <link rel="stylesheet" href="<?= $versionedAsset('/css/responsive.css') ?>">
    <!-- The panel's words (QSPanelWords): the one way a script reads a panel word, first of every script. The sections
         the scripts of every page read are handed here (the header's, admin.js's, api.js's, the mode's, the roles'
         names, the agents' mark, and the account door's, which every page says a refusal of the door in); a page hands its own in
         its template, before its scripts (__adminWords). -->
    <script src="<?= $versionedAsset('/js/core/panel-words.js') ?>"></script>
    <?= __adminWords(['common', 'nav', 'writeRate', 'shortcuts', 'panelMode', 'commands', 'roles', 'agentMark', 'door']) ?>
    <!-- Storage key registry — must load before any page script that references QuickSiteStorageKeys -->
    <script src="<?= $versionedAsset('/js/core/storage-keys.js') ?>"></script>
    <!-- Shared DOM factory — must load before any page script that references QSDom -->
    <script src="<?= $versionedAsset('/js/core/dom.js') ?>"></script>
    <!-- The panel's edit, delete and close controls (QSControls): one look each, icons from QuickSiteUtils.ICON_PATHS -->
    <script src="<?= $versionedAsset('/js/core/controls.js') ?>"></script>
    <!-- The one list of a site's words: every surface that offers a site's keys reads it, every write updates it -->
    <script src="<?= $versionedAsset('/js/core/site-words.js') ?>"></script>
    <!-- Reusable searchable combobox. Wraps a native <select> — page scripts construct QSSearchableSelect after locating their select element. -->
    <script src="<?= $versionedAsset('/js/core/searchable-select.js') ?>"></script>
    <!-- The panel's hover bubble: every title shows through it. Listens on the document; builds its element on first use. -->
    <script src="<?= $versionedAsset('/js/core/bubble.js') ?>"></script>
</head>
<?php
// The simple menu until the account picks advanced: an account that has not chosen sees the simple menu
// behind the chooser. Where the user interface keeps no preferences, the whole menu. The class only hides menu
// entries (panelMenu.php); it is no permission.
$panelSimple = !$isLoginPage && $panelModes && $panelMode !== 'advanced';
?>
<body class="admin-body<?= $isLoginPage ? ' admin-body--login' : '' ?><?= $panelSimple ? ' admin-body--simple' : '' ?>" data-page="<?= adminEscape($currentPage) ?>">
    
    <?php if (!$isLoginPage): ?>
    <!-- Admin Header -->
    <header class="admin-header">
        <div class="admin-header__brand">
            <a href="<?= $router->url('dashboard') ?>" class="admin-header__logo">
                <img class="admin-header__mark" src="<?= $baseUrl ?>/admin/assets/images/logo.svg" alt="" width="28" height="26">
                <img class="admin-header__wordmark" src="<?= $baseUrl ?>/admin/assets/images/quicksite.svg" alt="<?= adminAttr(__admin('common.appName')) ?>" width="76" height="24">
            </a>
        </div>
        
        <?php
            // The menu: one definition (panelMenu.php), which the chooser's lists read too. Every entry its
            // deployer offers is drawn in both modes; simple hides the advanced ones by the page's class, and an
            // entry whose commands the person may not run is drawn hidden (adminRequires()). So the first frame is
            // right, and a switch of mode needs no reload.
            require_once SECURE_FOLDER_PATH . '/admin/functions/panelMenu.php';
            $navMenu = qs_admin_menu_drawn();
            $navWords = static function (string $key): string {
                return __admin($key);
            };
            $navIcon = static function (string $inner): string {
                return '<svg class="admin-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' . $inner . '</svg>';
            };
            // How much waits for the person (AdminRouter::waiting()). The Members group holds the total; each of its entries
            // holds its own share, so the group says something waits and the entry says where.
            $navWaiting = $router->waiting();
            $navCounts = [
                'members-nav-badge' => $navWaiting['mine'] + $navWaiting['queue'],
                'members-nav-badge-mine' => $navWaiting['mine'],
                'members-nav-badge-queue' => $navWaiting['queue'],
            ];
            // A count, hidden at zero. js/core/members-badge.js writes it again once something changed.
            $navBadge = static function (?string $id) use ($navCounts): string {
                if ($id === null) {
                    return '';
                }
                $n = $navCounts[$id] ?? 0;
                return '<span class="admin-nav__count-badge" id="' . adminAttr($id) . '"' . ($n > 0 ? '' : ' hidden') . '>' . $n . '</span>';
            };
            // One link of the menu, at the top level or inside a group's dropdown. $place: the entry's place in its
            // group, for one drawn in its group's stead.
            $navLink = static function (array $entry, ?int $place = null) use ($router, $currentPage, $navWords, $navIcon, $navBadge): string {
                $active = in_array($currentPage, $entry['active'] ?? [$entry['page']], true);
                return '<a href="' . adminAttr($router->url($entry['page'])) . '" class="admin-nav__link' . ($active ? ' admin-nav__link--active' : '') . '"'
                    . (($entry['requires'] ?? '') !== '' ? adminRequires(...explode(',', $entry['requires'])) : '')
                    . ($entry['simple'] ? '' : ' data-menu-advanced')
                    . ($place === null ? '' : ' data-nav-lone="' . $place . '"')
                    . '>' . $navIcon($entry['icon']) . '<span>' . adminEscape($navWords($entry['label'])) . '</span>' . $navBadge($entry['badge'] ?? null) . '</a>';
            };
            // The entries of a group this person sees in the mode the page is drawn in, by their places in it.
            $navShown = static function (array $group) use ($panelSimple): array {
                return array_filter($group['entries'], static fn (array $entry): bool => ($entry['simple'] || !$panelSimple)
                    && (($entry['requires'] ?? '') === '' || adminMayRun(...explode(',', $entry['requires']))));
            };

            // A group's arrow, a button of its own beside the word, which stays a link to its page: a touch
            // and a key have no hover to open a group with. Its dropdown is admin-nav-menu-<group>.
            $navGroupArrow = static function (string $group, string $name): string {
                $label = __admin('nav.groupMenu', ['name' => $name]);
                return '<button type="button" class="admin-nav__group-arrow-btn" aria-expanded="false"'
                    . ' aria-controls="admin-nav-menu-' . adminAttr($group) . '" aria-label="' . adminAttr($label) . '">'
                    . '<svg class="admin-nav__group-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">'
                    . '<polyline points="6 9 12 15 18 9"/></svg></button>';
            };

            // The person's role, beside their name and in the account menu; a member of nothing is said to have no project,
            // and nothing is said of somebody who edits one and whose role nobody told.
            $navUserRole = $panelUserRole === null && $currentProject !== null ? ''
                : '<span class="admin-user-badge__role"' . ($panelUserRole === null ? '' : ' data-role="' . adminAttr($panelUserRole) . '"') . '>'
                . adminEscape($panelUserRole === null ? __admin('nav.noProject') : __adminRole($panelUserRole)) . '</span>';
        ?>
        <!-- The actions, on band one, and on a phone's row: there the agents' mark and Back to Site show their
             icon, the write rate only what is left, the project as much of its name as the row leaves. -->
        <div class="admin-header__actions">
            <?php
            // The mark of the person's agents, on every page while one lives or asks to connect, in both menus: a warning, and
            // no entry of the menu. It leads to their page. Drawn hidden while there is nothing to say, where they may have
            // agents at all: js/core/agents.js writes it again after a change on that page.
            if ($agentsOffered):
                $agentMark = qs_admin_agent_mark($router->agentAccess()['list'], $router->agentAccess()['spent']);
                $agentWords = $agentMark === null ? ['text' => '', 'title' => ''] : adminAgentMarkWords($agentMark);
            ?>
            <a href="<?= adminAttr($router->url('agent-access')) ?>" id="admin-agent-mark"
               class="admin-btn admin-btn--ghost admin-agent-mark<?= $agentMark !== null && $agentMark['kind'] !== 'lives' ? ' admin-agent-mark--calls' : '' ?>"
               title="<?= adminAttr($agentWords['title']) ?>" aria-label="<?= adminAttr($agentWords['title']) ?>" data-connected="<?= $agentMark['count'] ?? 0 ?>"<?= $agentMark === null ? ' hidden' : '' ?>>
                <svg class="admin-btn__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0z"/><path d="M12 17v5"/>
                </svg>
                <span class="admin-agent-mark__dot" aria-hidden="true"></span>
                <span class="admin-agent-mark__text"><?= adminEscape($agentWords['text']) ?></span>
            </a>
            <?php endif; ?>
            <?php
            // EDITED-project picker: which project this user is authoring right now
            // (= getCurrentProject = the one they selected). Changing it writes
            // that pointer through the account door — see the handler at the bottom of this file.
            // Single-project users see a plain badge; multi-project users get the dropdown.
            $editingProject = $currentProject;
            ?>
            <?php if (!empty($writeRatePanel['windows'])): ?>
            <span id="admin-write-rate" class="admin-btn admin-btn--ghost admin-write-rate" tabindex="0" aria-live="polite">
                <svg class="admin-btn__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M12 14l4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0"/>
                </svg>
                <span class="admin-write-rate__figure"></span>
                <span class="admin-write-rate__left"></span>
            </span>
            <?php endif; ?>
            <?php if (!empty($myProjectIds) && count($myProjectIds) > 1): ?>
            <label class="admin-btn admin-btn--ghost admin-project-badge admin-project-picker" title="<?= adminAttr(__admin('common.activeProject')) ?>">
                <svg class="admin-btn__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                </svg>
                <select id="admin-project-picker" aria-label="<?= adminAttr(__admin('common.activeProject')) ?>" style="background:transparent;border:none;color:inherit;font:inherit;cursor:pointer;outline:none;padding:0 2px;max-width:16rem;">
                    <?php foreach ($myProjectIds as $pid): ?>
                    <option value="<?= adminEscape($pid) ?>"<?= $pid === $editingProject ? ' selected' : '' ?>><?= adminEscape(qs_project_label($pid)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php elseif ($editingProject): ?>
            <a href="<?= $router->url('dashboard') ?>" class="admin-btn admin-btn--ghost admin-project-badge" title="<?= adminAttr(__admin('common.activeProject')) ?>">
                <svg class="admin-btn__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                </svg>
                <span><?= adminEscape(qs_project_label((string)$editingProject)) ?></span>
            </a>
            <?php endif; ?>
            <?php
            // "Back to site" opens the project you're EDITING at its own /p/<id>/ view,
            // which resolves that project's default language itself.
            //
            // Hidden outright when there is no edited project: the install base is no
            // site (on a default deployment nothing is served there, and the web server
            // answers its own 403), so an account with no membership has no site to go
            // back to, and the honest UI is no button.
            if ($editingProject):
                $siteUrl = $router->projectSiteBase() . '/';
            ?>
            <a href="<?= $siteUrl ?>" id="back-to-site-btn" class="admin-btn admin-btn--ghost admin-header__back" target="_blank" rel="noopener"
               title="<?= adminAttr(__admin('common.backToSite')) ?>">
                <svg class="admin-btn__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>
                    <polyline points="15 3 21 3 21 9"/>
                    <line x1="10" y1="14" x2="21" y2="3"/>
                </svg>
                <span><?= adminEscape(__admin('common.backToSite')) ?></span>
            </a>
            <?php endif; ?>
        </div>

        <!-- The account menu. Your name and role open it. On a phone the row has no room for them, so its
             first line says them too, the name whole. -->
        <div class="admin-account">
            <button type="button"
                    class="admin-user-badge<?= $currentPage === 'account' ? ' admin-user-badge--active' : '' ?>"
                    id="admin-user-badge"
                    aria-expanded="false"
                    aria-controls="admin-account-menu"
                    aria-label="<?= adminAttr(__admin('nav.accountMenu')) ?>">
                <svg class="admin-user-badge__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="12" cy="7" r="4"/>
                </svg>
                <span class="admin-user-badge__name" title="<?= adminAttr($panelUserName) ?>"><?= adminEscape(mb_strlen($panelUserName, 'UTF-8') > 20 ? mb_substr($panelUserName, 0, 20, 'UTF-8') . '...' : $panelUserName) ?></span>
                <?= $navUserRole ?>
                <svg class="admin-nav__group-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <polyline points="6 9 12 15 18 9"/>
                </svg>
            </button>
            <div class="admin-account__menu" id="admin-account-menu">
                <div class="admin-account__who">
                    <span class="admin-user-badge__name"><?= adminEscape($panelUserName) ?></span>
                    <?= $navUserRole ?>
                </div>
                <?php
                // My account: the panel's page, or the address the user interface names when the account is
                // managed elsewhere (an http(s) address or a path from /).
                $accountElsewhere = qs_user_offers()['account_elsewhere'] ?? null;
                $accountHref = is_string($accountElsewhere) ? $accountElsewhere : $router->url('account');
                ?>
                <a href="<?= adminAttr($accountHref) ?>"
                   class="admin-nav__link<?= $currentPage === 'account' ? ' admin-nav__link--active' : '' ?>"
                   title="<?= adminAttr(__admin('account.navHint')) ?>">
                    <svg class="admin-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                        <circle cx="12" cy="7" r="4"/>
                    </svg>
                    <span><?= adminEscape(__admin('nav.account')) ?></span>
                </a>

                <!-- The panel's language, the current one marked; the script below answers these buttons' clicks alone. -->
                <div class="admin-account__lang">
                    <span class="admin-account__lang-label"><?= adminEscape(__admin('footer.language')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                    <?php foreach ($availableLangs as $langCode): ?>
                        <?php if ($langCode === $currentLang): ?>
                            <span class="admin-account__lang-btn admin-account__lang-btn--active"><?= adminEscape($langNames[$langCode] ?? strtoupper($langCode)) ?></span>
                        <?php else: ?>
                            <button type="button" class="admin-account__lang-btn" data-lang="<?= adminAttr($langCode) ?>"><?= adminEscape($langNames[$langCode] ?? strtoupper($langCode)) ?></button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>

                <!-- The menu the account chose, the current one marked (none before the first pick): simple shows the
                     pages a beginner needs, advanced every page. It hides menu entries and grants or refuses
                     nothing. js/core/panel-mode.js answers a click, at once and saved. Drawn only where the user
                     interface keeps the person's preferences. -->
                <?php if ($panelModes): ?>
                <div class="admin-account__mode" id="admin-account-mode" role="group" aria-labelledby="admin-account-mode-label">
                    <span class="admin-account__mode-label" id="admin-account-mode-label"><?= adminEscape(__admin('nav.mode')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                    <?php foreach (QS_PANEL_MODES as $modeOption): ?>
                    <button type="button" class="admin-account__mode-btn<?= $modeOption === $panelMode ? ' admin-account__mode-btn--active' : '' ?>"
                            data-panel-mode="<?= adminAttr($modeOption) ?>" aria-pressed="<?= $modeOption === $panelMode ? 'true' : 'false' ?>"><?= adminEscape(__admin('nav.mode' . ucfirst($modeOption))) ?></button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- The two sign-outs are operations of the account door, which admin.js sends
                     (initAccountSignOut, data-account-sign-out names the operation): a POST with the
                     page's token, as every request of the panel. -->
                <?php if (qs_user_offered('signOut')): ?>
                <button type="button" class="admin-nav__link admin-account__action" data-account-sign-out="signOut">
                    <svg class="admin-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    <span><?= adminEscape(__admin('nav.logout')) ?></span>
                </button>
                <?php endif; ?>

                <?php if (qs_user_offered('signOutEverywhere')): ?>
                <!-- Ends every session of this account, not just this browser. -->
                <button type="button" class="admin-nav__link admin-account__action" data-account-sign-out="signOutEverywhere"
                        title="<?= adminAttr(__admin('nav.logoutEverywhereHint')) ?>">
                    <svg class="admin-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                        <circle cx="18" cy="6" r="3"/>
                    </svg>
                    <span><?= adminEscape(__admin('nav.logoutEverywhere')) ?></span>
                </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- A phone's way to the panel below: CSS shows it at the phone's width. The dot says a count
             waits inside the closed panel. -->
        <button type="button" class="admin-header__menu-button" id="admin-header-menu-button"
                aria-expanded="false" aria-controls="admin-header-panel">
            <svg class="admin-header__menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <line x1="3" y1="6" x2="21" y2="6"/>
                <line x1="3" y1="12" x2="21" y2="12"/>
                <line x1="3" y1="18" x2="21" y2="18"/>
            </svg>
            <span class="admin-header__menu-label"><?= adminEscape(__admin('nav.menu')) ?></span>
            <span class="admin-header__menu-dot" id="admin-header-menu-dot"<?= $navCounts['members-nav-badge'] > 0 ? '' : ' hidden' ?>>
                <span class="admin-header__menu-label"><?= adminEscape(__admin('nav.menuWaiting')) ?></span>
            </span>
        </button>

        <!-- The menu, one set of elements for the three views. display: contents above the phone's width, so
             the menu is the header's second band; at the phone's width it is the panel the button opens.
             Nothing moves it, and no script reads a width. -->
        <div class="admin-header__panel" id="admin-header-panel">
            <nav class="admin-nav">
                <?php foreach ($navMenu as $navItem): ?>
                <?php if (!isset($navItem['entries'])): ?>
                <?= $navLink($navItem) ?>
                <?php else: ?>
                <?php
                // A group with no entry left is not drawn, and one with a single entry left is drawn as that entry, in its
                // place: admin.js (applyMenuGroups()) puts it back into its group when a switch of mode shows others.
                $navLeft = $navShown($navItem);
                $navLone = count($navLeft) === 1 ? array_key_first($navLeft) : null;
                $navState = $navLone !== null ? ' admin-nav__group--lone' : ($navLeft === [] ? ' admin-nav__group--empty' : '');
                ?>
                <?= $navLone !== null ? $navLink($navLeft[$navLone], $navLone) : '' ?>
                <div class="admin-nav__group<?= in_array($currentPage, $navItem['active'], true) ? ' admin-nav__group--has-active' : '' ?><?= $navState ?>" data-nav-group="<?= adminAttr($navItem['group']) ?>"<?= $navItem['simple'] ? '' : ' data-menu-advanced' ?>>
                    <a href="<?= adminAttr($router->url($navItem['page'])) ?>" class="admin-nav__group-toggle"><?= $navIcon($navItem['icon']) ?><span><?= adminEscape($navWords($navItem['label'])) ?></span><?= $navBadge($navItem['badge'] ?? null) ?></a>
                    <?= $navGroupArrow($navItem['group'], $navWords($navItem['label'])) ?>
                    <div class="admin-nav__group-dropdown" id="admin-nav-menu-<?= adminAttr($navItem['group']) ?>">
                        <?php foreach ($navItem['entries'] as $navPlace => $navEntry): ?>
                        <?= $navPlace === $navLone ? '' : $navLink($navEntry) ?>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
            </nav>
        </div>
    </header>
    <?php endif; ?>

    <!-- Main Content -->
    <main class="admin-main<?= $isLoginPage ? ' admin-main--centered' : '' ?>">
        <?php if (!$isLoginPage && $panelModes && function_exists('qs_admin_menu_page_is_advanced') && qs_admin_menu_page_is_advanced($currentPage)): ?>
        <!-- A page the simple menu does not show, opened from its address or a link: in simple (the page's class) it says where
             it lives, with the Mode row's own switch. Drawn in either mode, shown in simple alone, so a switch needs no reload. It
             opens the page as ever: the mode is no lock. -->
        <div class="admin-alert admin-alert--info admin-mode-notice" id="admin-mode-notice">
            <span class="admin-mode-notice__text"><?= adminEscape(__admin('panelMode.notice.text')) ?></span>
            <button type="button" class="admin-btn admin-btn--outline" data-panel-mode="advanced"><?= adminEscape(__admin('panelMode.notice.switch')) ?></button>
        </div>
        <?php endif; ?>
        <?php require $templatePath; ?>
    </main>
    
    <?php if (!$isLoginPage && !$isPreviewPage): ?>
    <!-- Admin Footer -->
    <footer class="admin-footer">
        <div class="admin-footer__content">
            <?php
            // The installation's version, from the VERSION file every release bumps: the same reader as a build.
            require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
            $qsPanelVersion = qs_local_version();
            ?>
            <p><?php if ($qsPanelVersion !== null): ?><?= adminEscape(__admin('footer.version', ['version' => $qsPanelVersion])) ?> &bull; <?php endif; ?><?= adminEscape(__admin('footer.powered')) ?></p>
        </div>
    </footer>
    <?php endif; ?>
    
    <?php
    // The panel's config, one object, written by one encoder (qs_inline_script_json(): no value can end or change
    // the script). A page's template runs first and may set keys of its own on window.QUICKSITE_CONFIG (History's
    // commandUrl, Settings' aiSettingsUrl): the layout writes its keys into that object rather than replacing it,
    // and its own keys win a clash.
    require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // QS_DOCS_URL
    require_once SECURE_FOLDER_PATH . '/src/functions/secretParameters.php'; // the lists of what a secret stands in
    require_once SECURE_FOLDER_PATH . '/src/functions/apiRegistry.php'; // QS_API_AUTH_TYPES and its neighbours
    require_once SECURE_FOLDER_PATH . '/src/functions/resolverRegistry.php'; // QS_RESOLVER_INPUT_SOURCES
    $qsPanelConfig = [
        'apiBase' => $router->getApiUrl(),
        'adminBase' => $router->getBaseUrl(),
        'baseUrl' => rtrim(BASE_URL, '/'),
        // Where the panel draws a file of the EDITED project from (its pictures, fonts, sounds, videos, stylesheet): the
        // panel's own reader. Read by js/core/project-file.js alone, which every script asks for a file's address.
        'projectFileBase' => $router->projectFileBase(),
        'publicSpace' => defined('PUBLIC_FOLDER_SPACE') ? PUBLIC_FOLDER_SPACE : '',
        // Where the panel's links to QuickSite's own documents lead: a file's name and its section follow.
        'docsBase' => QS_DOCS_URL,
        // The PER-SESSION TOKEN. Not a credential on its own: it grants nothing without the session cookie it belongs
        // to; sending it back as `Authorization: Bearer` is how a management-API call proves it came from something
        // that could READ this page, which is what stops a foreign site driving the API through the visitor's browser.
        // It MUST be in the config from creation: api.js seeds it BEFORE any later script block runs.
        'token' => (string)$router->getToken(),
        // What the person may do, the ONE list the page was drawn by (AdminRouter::access(), which says what each key holds).
        // Scripts read it and ask the server for none of it: QuickSiteAdmin.canRun() for a command in the edited project,
        // QuickSiteAdmin.canRunIn() for another project of theirs, on the page that speaks of those. It shows or hides; the server
        // re-authorizes each call.
        'access' => ['projects' => (object) $panelAccess['projects']] + $panelAccess,
        // Project transport. currentProject = the EDITED project (the one the person selected), the same one preview + the
        // dashboard use; globalCommands = the categories.php scope==='global' set. The client prepends the
        // '/management/p/<currentProject>/' marker for any command NOT in globalCommands. Both are UX/plumbing: the
        // server re-authorizes each call.
        'currentProject' => $currentProject,
        'globalCommands' => $globalCommands,
        // Each command that takes a secret, its parameters that carry one (the server's one list, which `help` marks) and its
        // others. What keeps or draws such a command's parameters takes the others alone (js/core/workflow-runner.js).
        'secretParameters' => QS_SECRET_PARAMETERS,
        'plainParameters' => QS_SECRET_COMMAND_PLAIN,
        // And for every other command: the names a secret is typed under, what is content and holds an author's own names,
        // and the parameters that hold an address (secretParameters.php says each).
        'secretNames' => QS_SECRET_NAMES,
        'contentPlaces' => QS_CONTENT_PLACES,
        'addressParameters' => QS_LOG_ADDRESS_PARAMETERS,
        // What says where a key is found and never what it is: an `auth`'s types, words, places and the fields a description
        // adds to it (apiRegistry.php), and the sources of a resolver's input (resolverRegistry.php).
        'keySources' => ['types' => QS_API_AUTH_TYPES, 'words' => QS_API_ENDPOINT_AUTH_WORDS, 'locations' => QS_API_TOKEN_LOCATIONS,
            'said' => QS_API_AUTH_SAID, 'saidWords' => QS_API_AUTH_SAID_WORDS, 'inputs' => array_keys(QS_RESOLVER_INPUT_SOURCES)],
        // The account's starred projects, kept for them by the user interface: first in each project list; null where
        // it keeps no stars, and no star is drawn.
        'starredProjects' => $starredProjects,
        // Whether the user interface keeps who belongs to a project: without, the panel counts nobody who waits.
        'keepsMembers' => !$isLoginPage && $router->keepsMembers(),
        // Logout can offer to disconnect only where Agent access can.
        'canDisconnectAgent' => $agentsOffered && qs_user_offered('revokeAgentToken'),
        // The person's memberships, listMyMemberships' own data asked once for the page (AdminRouter::myMemberships()): their
        // role in each project and how much waits for them. null when nobody told. js/core/members-badge.js hands it to
        // the page's scripts, and asks again once something changed.
        'memberships' => $isLoginPage ? null : $router->myMemberships(),
        // The write rate on load (null on the auth pages); api.js keeps it current.
        'writeRate' => $writeRatePanel,
        // The account's mode, kept for them by the user interface: 'simple', 'advanced', or null until its first pick,
        // when js/core/panel-mode.js opens the chooser. A display preference, never an authorization input.
        'panelMode' => $panelMode,
        // The edited project's own values are project DATA.
        'defaultLang' => qs_project_default_language(),
        'multilingual' => qs_project_is_multilingual(),
        'adminLang' => $currentLang,
    ];
    if (!$isLoginPage) {
        $qsPanelConfig['apiUrl'] = $router->getApiUrl();
    }
    ?>
    <!-- Admin Configuration (injected from PHP) -->
    <script>
        window.QUICKSITE_CONFIG = Object.assign(window.QUICKSITE_CONFIG || {}, <?= qs_inline_script_json($qsPanelConfig) ?>);
        
        // Language Switcher
        (function() {
            const STORAGE_KEY = 'quicksite_admin_lang';
            
            // Store current language in localStorage for persistence
            localStorage.setItem(STORAGE_KEY, QUICKSITE_CONFIG.adminLang);
            
            // The account menu's language buttons, and nothing else that carries data-lang
            document.addEventListener('click', function(e) {
                const langBtn = e.target.closest('.admin-account__lang-btn[data-lang]');
                if (langBtn) {
                    const newLang = langBtn.dataset.lang;
                    localStorage.setItem(STORAGE_KEY, newLang);
                    // Reload with lang parameter
                    const url = new URL(window.location.href);
                    url.searchParams.set('lang', newLang);
                    window.location.href = url.toString();
                }
            });
        })();
    </script>
    
    <!-- Core JavaScript Modules -->
    <script src="<?= $versionedAsset('/js/core/api.js') ?>"></script>
    <script src="<?= $versionedAsset('/js/core/utils.js') ?>"></script>
    <?php if (!$isLoginPage): ?>
    <!-- The address the panel draws a file of the edited project from (QSProjectFile) -->
    <script src="<?= $versionedAsset('/js/core/project-file.js') ?>"></script>
    <!-- The site templates' cards (QSTemplatePicker) and a workflow's run on one project (QSWorkflowRunner) -->
    <script src="<?= $versionedAsset('/js/core/template-picker.js') ?>"></script>
    <script src="<?= $versionedAsset('/js/core/workflow-runner.js') ?>"></script>
    <!-- The person's own memberships, for every script that shows them, and the menu's counts after a change -->
    <script src="<?= $versionedAsset('/js/core/members-badge.js') ?>"></script>
    <?php endif; ?>
    <?php if ($agentsOffered): ?>
    <!-- The person's agents in the header: their mark after a change, and what Logout asks while one lives (QSAgents) -->
    <script src="<?= $versionedAsset('/js/core/agents.js') ?>"></script>
    <?php endif; ?>

    <!-- Admin JavaScript -->
    <script src="<?= $versionedAsset('/admin.js') ?>"></script>

    <?php if (!$isLoginPage && $panelModes): ?>
    <?php if ($panelMode === null) {
        // Asked once, of a signed-in account that has not chosen: never on sign-in, register or first run.
        require SECURE_FOLDER_PATH . '/admin/templates/partials/mode-chooser.php';
    } ?>
    <!-- The mode: the account menu's Mode row and, for an account that has not chosen, the chooser. After admin.js.
         Only where the user interface keeps the person's preferences: otherwise there is no mode to switch. -->
    <script src="<?= $versionedAsset('/js/core/panel-mode.js') ?>"></script>
    <?php endif; ?>

    <?php if (!$isLoginPage): ?>
    <script>
    (function () {
        // The header project picker switches which project you EDIT; the
        // dashboard's project switch calls the same thing. Every project is edited
        // at its own surface B (/p/<id>/). setSelectedProject
        // RESOLVES with a {ok, status, data} object (it does NOT reject on non-2xx) —
        // branch on ok. It is the person's own, not a command: the account door's
        // selectProject, whose refusal QuickSiteAPI.doorSays() says in the panel's words.
        var picker = document.getElementById('admin-project-picker');
        if (picker) {
            // The project edited when the page loaded: a switch that fails goes back to it.
            var editing = picker.value;
            // Starred projects first, as in every project list, behind the panel's
            // searchable dropdown (the native select stays as its data store). The
            // header sets no star: the dashboard and My Memberships do, and a star set
            // on the page re-orders this list too.
            QuickSiteAdmin.orderProjectSelect(picker);
            // The badge may cut a long name: the list says it whole on its first line.
            picker._qsPicker = new QSSearchableSelect(picker, {
                minWidth: 288,
                currentOnTop: true,
                currentCopy: {
                    title: QSPanelWords.t('nav.copyProjectId'),
                    done: QSPanelWords.t('nav.projectIdCopied')
                }
            });
            document.addEventListener('quicksite:stars-changed', function () {
                QuickSiteAdmin.orderProjectSelect(picker);
            });
            var backToEditing = function () {
                picker.disabled = false;
                picker.value = editing;
                picker._qsPicker.refresh();
            };
            picker.addEventListener('change', function () {
                var project = picker.value;
                if (!project || project === editing) { return; }
                picker.disabled = true;
                picker._qsPicker.refresh();
                QuickSiteAdmin.setSelectedProject(project)
                    .then(function (res) {
                        if (res && res.ok) {
                            // Cache-busted navigation (NOT reload()) — Firefox can restore the
                            // preview iframe from bfcache on reload(), leaving the badge on the
                            // new project but the iframe (and thus the editor's DOM) on the OLD
                            // one → edits target the wrong project. A fresh URL forces a clean
                            // load of the whole page + iframe. Matches the dashboard switch.
                            window.location.href = window.location.pathname + '?t=' + Date.now();
                        } else {
                            backToEditing();
                            QuickSiteUtils.showToast(QSPanelWords.t('nav.switchProjectFailed', { message: QuickSiteAPI.doorSays(res, null, QSPanelWords.t('common.unknownError')) }), 'error');
                        }
                    })
                    .catch(function (err) {
                        backToEditing();
                        QuickSiteUtils.showToast(QSPanelWords.t('nav.switchProjectFailed', { message: (err && err.message) || String(err) }), 'error');
                    });
            });
        }
    })();
    </script>
    <?php endif; ?>
</body>
</html>
