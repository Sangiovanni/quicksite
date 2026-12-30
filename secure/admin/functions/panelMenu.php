<?php
/**
 * The panel's menu: ONE definition, read by the menu (layout.php) and by the chooser that asks an account
 * which mode it wants (templates/partials/mode-chooser.php).
 *
 * Each entry names its page, its words, its icon, the commands a role must hold for the menu to show it
 * (`requires`, all those named, `a|b` being either of two, drawn as the panel's mark, adminRequires(), hidden from the first frame for a role without them),
 * what can take it off this installation (`offered`: a deployer's switch, or a part the user interface
 * leaves out), and whether the simple menu
 * shows it (`simple`). An entry without `simple` is advanced: a page added to the menu later stays out of
 * the simple menu until this definition names it.
 *
 * ⚠ THE MODE IS NOT A PERMISSION, AND NEITHER IS A MENU ENTRY. A page left out of the simple menu, or out of
 * the menu altogether, opens at its address for anyone whose role allows it: the router's page permissions
 * (AdminRouter::PAGE_PERMISSIONS) and each command's own check decide that, and nothing here is read by them.
 * The deployer's switches are the same kind of thing (see consolePolicy.php): they remove reach, not access.
 *
 * Groups: a group the menu would draw with no entry left (after the role and the mode) is not drawn, and a
 * group with one entry left is drawn as that entry, a plain link (layout.php as the page is drawn; admin.js,
 * applyMenuGroups(), after a switch of mode). A group's `active` lists the pages that light it.
 */

/**
 * The preferences the engine declares, each name with the values it takes: what the user interface keeps for a person
 * (QuickSite\UserPreferences), and what the account door's setPreference accepts. One today, the menu a person chose:
 * `simple` shows the pages a beginner needs, `advanced` every page. A person who has chosen nothing has the simple menu
 * behind the chooser, which asks them once. An implementation that keeps no preferences gives everybody the whole menu,
 * with no Mode row and no chooser.
 *
 * ⚠ THE MODE IS NOT A PERMISSION. It decides which entries the menu draws, and a line at the top of a page of the
 * advanced menu opened in simple; nothing else: no page, no command and no control is refused because of it, here or
 * anywhere. A page left out of the simple menu opens at its address for anyone whose role allows it.
 */
const QS_PANEL_PREFERENCES = ['menu_mode' => ['simple', 'advanced']];

/** The name of the preference that holds the menu a person chose. */
const QS_PANEL_MODE_PREFERENCE = 'menu_mode';

/** The menus a person can choose, as the declaration names them. */
const QS_PANEL_MODES = QS_PANEL_PREFERENCES[QS_PANEL_MODE_PREFERENCE];

if (!function_exists('qs_admin_menu')) {
    /**
     * The menu, in its order. A label is its translation key alone (the page's own `nav.<page>` where one names the
     * page); icons are the inner markup of a 24 × 24 stroked SVG.
     *
     * @return list<array<string, mixed>>
     */
    function qs_admin_menu(): array {
        return [
            ['page' => 'dashboard', 'label' => 'nav.dashboard', 'simple' => true,
             'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>'],

            // Build: the toggle opens the Visual Editor. The editor opens for every role, read-only for a viewer,
            // so it needs only what reading a page needs, and Builds only what its page needs; every other
            // entry also needs editStructure.
            ['group' => 'build', 'page' => 'preview', 'label' => 'nav.build',
             'active' => ['workflows', 'command', 'history', 'preview', 'apis', 'builds'],
             'icon' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
             'entries' => [
                ['page' => 'preview', 'label' => 'nav.visualEditor', 'requires' => 'getStructure', 'simple' => true,
                 'icon' => '<rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>'],
                // An installation can decline to offer the command console (console.php; absent means it is
                // offered). Not drawn at all when it is off: the role filter only hides what it finds.
                ['page' => 'command', 'label' => 'nav.commands', 'requires' => 'editStructure', 'offered' => 'console',
                 'icon' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'],
                // Command history: its own page, not gated on the console (the trail is independent of the
                // runner). Admin and owner only; the page itself is gated on the server.
                ['page' => 'history', 'label' => 'nav.history', 'requires' => 'editStructure,getCommandHistory',
                 'icon' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>'],
                // API Endpoints sit under Build, not Settings: an authoring surface used during build.
                ['page' => 'apis', 'label' => 'nav.apiEndpoints', 'requires' => 'editStructure,listApiEndpoints',
                 'icon' => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22 6 12 13 2 6"/>'],
                // Builds: a build is how a beginner gets the site out. It asks for the read its page is gated on
                // (AdminRouter::PAGE_PERMISSIONS), so a viewer has it too: the page shows them the build, and
                // builds.js draws its controls for a role that runs their commands.
                ['page' => 'builds', 'label' => 'nav.builds', 'requires' => 'getBuild', 'simple' => true,
                 'icon' => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>'],
             ]],

            ['page' => 'media', 'label' => 'nav.media', 'requires' => 'listAssets', 'simple' => true,
             'icon' => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>'],

            // Site: what the world sees of the site. The toggle opens the Sitemap. In simple the group holds the Sitemap
            // and Translations, a site's words in every language; in advanced it adds Social previews, the card a shared
            // link of the site gets on each platform (a beginner sets the title and the description in the editor, and
            // the cards are drawn from them). A group rather than a link of its own: one more link wrapped the advanced
            // menu onto a second row on laptop widths, on every page.
            ['group' => 'site', 'page' => 'sitemap', 'label' => 'nav.site',
             'active' => ['sitemap', 'translations', 'social-previews'],
             'icon' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
             'entries' => [
                ['page' => 'sitemap', 'label' => 'nav.sitemap', 'requires' => 'getSiteMap', 'simple' => true,
                 'icon' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>'],
                ['page' => 'translations', 'label' => 'nav.translations', 'requires' => 'getTranslations', 'simple' => true,
                 'icon' => '<path d="M5 8l6 6"/><path d="M4 14l6-6 2-3"/><path d="M2 5h12"/><path d="M7 2h1"/><path d="M22 22l-5-10-5 10"/><path d="M14 18h6"/>'],
                ['page' => 'social-previews', 'label' => 'nav.social-previews', 'requires' => 'getSocialPreview',
                 'icon' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>'],
             ]],

            // The OAuth providers page, the panel's only authentication surface.
            ['page' => 'oauth-providers', 'label' => 'nav.authentication', 'requires' => 'listOAuthProviders',
             'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'],

            // Members: My Memberships works for every account, a member of nothing included (its inbox), so the
            // toggle opens it; Project members needs a member rank of the edited project. Each carries its count.
            // Neither is drawn where the user interface keeps no members.
            ['group' => 'members', 'page' => 'memberships', 'label' => 'nav.members', 'badge' => 'members-nav-badge',
             'active' => ['memberships', 'members'],
             'icon' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
             'entries' => [
                ['page' => 'memberships', 'label' => 'nav.memberships', 'badge' => 'members-nav-badge-mine', 'offered' => 'members', 'simple' => true,
                 'icon' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'],
                ['page' => 'members', 'label' => 'nav.projectMembers', 'badge' => 'members-nav-badge-queue', 'requires' => 'listMembers|getProjectRoster', 'offered' => 'members', 'simple' => true,
                 'icon' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'],
             ]],

            // Compliance: the data layer (Storage) and the data sharing (Privacy).
            ['group' => 'compliance', 'page' => 'storage', 'label' => 'nav.compliance',
             'active' => ['storage', 'privacy'],
             'icon' => '<path d="M12 2l8 4v6c0 5-3.5 8-8 10-4.5-2-8-5-8-10V6l8-4z"/>',
             'entries' => [
                ['page' => 'storage', 'label' => 'nav.storage', 'requires' => 'listStorageItems',
                 'icon' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/><path d="M3 12c0 1.66 4 3 9 3s9-1.34 9-3"/>'],
                ['page' => 'privacy', 'label' => 'nav.privacy', 'requires' => 'listStorageItems,getPrivacyStatus',
                 'icon' => '<path d="M12 2l8 4v6c0 5-3.5 8-8 10-4.5-2-8-5-8-10V6l8-4z"/><path d="M9 12l2 2 4-4"/>'],
             ]],

            ['page' => 'optimize', 'label' => 'nav.optimize', 'requires' => 'getStyles',
             'icon' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>'],

            // Settings: no check on the group; the entries carry their own where they need one. AI connections
            // stays in simple because the editor's Workflows need a key, and Agent access because an assistant that
            // works on the site is for whoever would rather not do it alone.
            ['group' => 'settings', 'page' => 'settings', 'label' => 'nav.settings',
             'active' => ['settings', 'ai-settings', 'ai-connections', 'agent-access', 'embed-security'],
             'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
             'entries' => [
                ['page' => 'settings', 'label' => 'nav.projectSettings', 'simple' => true,
                 'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4"/>'],
                ['page' => 'ai-connections', 'label' => 'nav.ai', 'active' => ['ai-connections', 'ai-settings'], 'simple' => true,
                 'icon' => '<path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h1a7 7 0 0 1 7 7h1a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-1v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-1H2a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1h1a7 7 0 0 1 7-7h1V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2z"/><circle cx="7.5" cy="14.5" r="1.5"/><circle cx="16.5" cy="14.5" r="1.5"/>'],
                // The programs a person lets call for them: about the person, so no command is asked for. Not drawn
                // where the user interface offers no list of them.
                ['page' => 'agent-access', 'label' => 'nav.agent-access', 'offered' => 'agents', 'simple' => true,
                 'icon' => '<path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0z"/><path d="M12 17v5"/>'],
                // An installation can decline to show it (embed-security.php; absent means shown).
                ['page' => 'embed-security', 'label' => 'nav.embed-security', 'requires' => 'getIframeSandbox', 'offered' => 'embed-security',
                 'icon' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'],
             ]],
        ];
    }
}

if (!function_exists('qs_admin_menu_offered')) {
    /**
     * Does this installation offer the page: is the deployer's switch that governs it on, or does the user
     * interface keep what the page is about? An entry that names neither is offered.
     * ⚠ Reach, not access: see consolePolicy.php.
     */
    function qs_admin_menu_offered(array $entry): bool {
        $switch = $entry['offered'] ?? null;
        if ($switch === null) return true;
        if ($switch === 'console') {
            require_once SECURE_FOLDER_PATH . '/src/functions/consolePolicy.php';
            return qs_console_allowed();
        }
        if ($switch === 'embed-security') {
            require_once SECURE_FOLDER_PATH . '/src/functions/embedSecurityPolicy.php';
            return qs_embed_security_shown();
        }
        if ($switch === 'members') {
            require_once SECURE_FOLDER_PATH . '/src/functions/memberVerbs.php';
            return qs_keeps_members();
        }
        if ($switch === 'agents') {
            require_once SECURE_FOLDER_PATH . '/admin/functions/agentAccess.php';
            return qs_admin_agents_offered();
        }
        return false;
    }
}

if (!function_exists('qs_admin_menu_drawn')) {
    /**
     * The menu as this installation draws it: every entry its deployer offers, in order, a group with none left
     * dropped. Each entry and group gains `simple` (a group is simple when one of its entries is). Nothing
     * here reads the account: layout.php marks what the person may not run as it draws, and the mode is a class on the page, so
     * the same menu serves both modes and a switch needs no reload.
     *
     * @return list<array<string, mixed>>
     */
    function qs_admin_menu_drawn(): array {
        $out = [];
        foreach (qs_admin_menu() as $item) {
            if (!isset($item['entries'])) {
                if (qs_admin_menu_offered($item)) $out[] = $item + ['simple' => false];
                continue;
            }
            $entries = [];
            foreach ($item['entries'] as $entry) {
                if (qs_admin_menu_offered($entry)) $entries[] = $entry + ['simple' => false];
            }
            if ($entries === []) continue;
            $item['entries'] = $entries;
            $item['simple'] = (bool) array_filter($entries, static fn($e) => $e['simple']);
            $out[] = $item;
        }
        return $out;
    }
}

if (!function_exists('qs_admin_menu_page_is_advanced')) {
    /**
     * Is $page one the advanced menu reaches and the simple one does not (Commands, History, API Endpoints, …)? Such a page,
     * opened in simple from its address or a link, says at its top that it lives in the Advanced menu (layout.php). A page in no
     * menu at all (My account, a 404) is not one, nor is a page its setup switch took off the installation.
     */
    function qs_admin_menu_page_is_advanced(string $page): bool {
        $inMenu = false;
        foreach (qs_admin_menu_pages() as $entry) {
            if ($entry['page'] !== $page) continue;
            if ($entry['simple']) return false;
            $inMenu = true;
        }
        return $inMenu;
    }
}

if (!function_exists('qs_admin_menu_pages')) {
    /**
     * The pages the menu reaches, in its order: every link and every group's entries, with what the role filter
     * reads. The chooser's two lists are these, simple and not, so they never name a page the menu does not.
     *
     * @return list<array{page:string, label:string, requires:string, simple:bool}>
     */
    function qs_admin_menu_pages(): array {
        $pages = [];
        foreach (qs_admin_menu_drawn() as $item) {
            foreach ($item['entries'] ?? [$item] as $entry) {
                $pages[] = ['page' => $entry['page'], 'label' => $entry['label'],
                            'requires' => (string) ($entry['requires'] ?? ''), 'simple' => $entry['simple']];
            }
        }
        return $pages;
    }
}
