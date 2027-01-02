<?php
/**
 * Admin Dashboard Page
 * 
 * Main admin panel landing page after login.
 * Shows site stats and the site map.
 */

$baseUrl = rtrim(BASE_URL, '/');
?>

<?php
// The words dashboard.js and new-project.js read, each part at its own path (QSPanelWords); `common` and `nav` come with the layout.
// The New Project dialog draws the templates and runs them with the shared picker and runner, which read their words under
// `preview`, the visual editor's section: those they read, one by one.
?>
<?= __adminWords(['dashboard.projects', 'dashboard.newProject', 'dashboard.storage', 'dashboard.sitemap', 'workflows.specs.startFromTemplate.title',
    'preview.workflowsTemplatePreview', 'preview.workflowsTemplatePreviewOf', 'preview.workflowsTemplatePreviewTitle',
    'preview.workflowsTemplatePreviewFrame', 'preview.workflowsTemplatePreviewOutside', 'preview.workflowsTemplatePreviewNoSample', 'preview.workflowsTemplateTheme',
    'preview.workflowsTemplateThemeLight', 'preview.workflowsTemplateThemeDark',
    'preview.workflowsTemplateSearch', 'preview.workflowsTemplateSearchEmpty', 'preview.workflowsTemplateSearchFound', 'preview.workflowsTemplateKindOther',
    'preview.aiToolsValidationRequired', 'preview.aiToolsValidationMin', 'preview.aiToolsValidationMax', 'preview.aiToolsValidationMinItems',
    'preview.aiToolsValidationMaxItems', 'preview.aiToolsValidationPattern', 'preview.aiToolsValidationMarks', 'preview.workflowsValidationMinLength', 'preview.workflowsValidationMaxLength',
    'preview.aiToolsPlanChanged', 'preview.aiToolsRateNeverOneGo', 'preview.aiToolsRateRunPart', 'preview.aiToolsRateWaiting', 'preview.aiToolsStepRetry',
    'preview.workflowsLeftOutCycle', 'preview.workflowsLeftOutMissing', 'preview.workflowsLeftOutTooDeep',
    'preview.workflowsNoSuchPhase', 'preview.workflowsRateLeft', 'preview.workflowsRateRunInParts', 'preview.workflowsRateRunNeeds',
    'preview.workflowsStepFailedAfterRetries', 'preview.workflowsStepMissingCommand', 'preview.workflowsStepWaitsSecret', 'preview.workflowsStepLost', 'preview.workflowsStepNoCommand']) ?>
<?php // The route tree, the flags and the coverage badges of the sitemap card, shared with the Sitemap page. ?>
<script src="<?= $baseUrl ?>/admin/assets/js/core/sitemap-tree.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/core/sitemap-tree.js') ?>"></script>
<?php // Who may ask an export for the project's keys, and touch a build that holds them (QSProjectKeys), shared with the Builds page. ?>
<script src="<?= $baseUrl ?>/admin/assets/js/core/project-keys.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/core/project-keys.js') ?>"></script>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/dashboard.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/dashboard.js') ?>"></script>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/new-project.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/new-project.js') ?>"></script>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/dashboard-memberships.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/dashboard-memberships.js') ?>"></script>

<div class="admin-page-header">
    <h1 class="admin-page-header__title">
        <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <rect x="3" y="3" width="7" height="7"/>
            <rect x="14" y="3" width="7" height="7"/>
            <rect x="14" y="14" width="7" height="7"/>
            <rect x="3" y="14" width="7" height="7"/>
        </svg>
        <?= adminEscape(__admin('dashboard.title')) ?>
    </h1>
    <p class="admin-page-header__subtitle"><?= adminEscape(__admin('dashboard.subtitle')) ?></p>
</div>

<?php
// Why you are here: the visual editor was asked for, and this account is a
// member of no project yet, so there is nothing for it to edit (AdminRouter
// redirects rather than opening an editor bound to nothing). isset() only, never
// a string comparison: the parameter is attacker-controlled and can arrive as an
// array, and the point of arriving on this page is that the request already went
// wrong once. Creating a project is named as a way out only to somebody who may.
if (isset($_GET['noproject'])): ?>
<div class="admin-alert admin-alert--info" style="margin-bottom: var(--space-md);">
    <?= adminEscape(__admin(adminMayRun('createProject') ? 'dashboard.noProject.notice' : 'dashboard.noProject.noticeAsk')) ?>
</div>
<?php endif; ?>

<?php
// The page gate bounces here with ?denied=1; without a notice you would ask for
// a page and silently arrive somewhere else. The copy is
// deliberately generic and never names the page that was refused — telling an
// account which pages exist is the thing a permission gate is there to avoid.
if (isset($_GET['denied'])): ?>
<div class="admin-alert admin-alert--warning" style="margin-bottom: var(--space-md);">
    <?= adminEscape(__admin('dashboard.denied.notice')) ?>
</div>
<?php endif; ?>

<!-- The project you are editing, with its star, and what acts on it: most of this page is about
     it, and a phone's header shows only its first letters. The line is filled by dashboard.js.
     New Project and Import make another project; every other button acts on this one. Each
     shows only to somebody who may run its command. -->
<div class="dashboard-current"<?= adminRequires('listProjects') ?>>
    <div class="dashboard-current__info" id="current-project-info">
        <div class="admin-loading">
            <span class="admin-spinner"></span>
            <span><?= adminEscape(__admin('common.loading')) ?></span>
        </div>
    </div>
    <div class="dashboard-current__actions">
        <!-- Create Project — PRIMARY among the quick actions. Every
             other action here operates on a project you already have;
             this is the only one a brand-new account can use, so it is
             the one that should read as the thing to do. It opens js/pages/new-project.js's dialog. -->
        <button type="button" id="btn-create-project"<?= adminRequires('createProject') ?> class="admin-btn admin-btn--primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                <line x1="12" y1="11" x2="12" y2="17"/><line x1="9" y1="14" x2="15" y2="14"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.create')) ?>
        </button>
        
        <!-- Clone Project: the copy is a new project, so it needs createProject as well. -->
        <button type="button" id="btn-clone-project"<?= adminRequires('cloneProject', 'createProject') ?> class="admin-btn admin-btn--ghost" title="<?= adminAttr(__admin('dashboard.projects.cloneTooltip')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <rect x="9" y="9" width="13" height="13" rx="2" ry="2"/>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.clone')) ?>
        </button>

        <!-- Rename Project: enabled by dashboard.js once the project is in the caller's list. -->
        <button type="button" id="btn-rename-project"<?= adminRequires('renameProject') ?> class="admin-btn admin-btn--ghost admin-action admin-action--edit" data-qs-icon="edit"
                title="<?= adminAttr(__admin('dashboard.projects.renameTooltip')) ?>" aria-label="<?= adminAttr(__admin('dashboard.projects.renameTooltip')) ?>" disabled></button>

        <!-- Backup/Restore Group -->
        <div class="dashboard-current__divider"<?= adminRequires('backupProject') ?>></div>
        
        <!-- Backup Project -->
        <button type="button" id="btn-backup-project"<?= adminRequires('backupProject') ?> class="admin-btn admin-btn--ghost" title="<?= adminAttr(__admin('dashboard.projects.backupTooltip')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                <polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.backup')) ?>
        </button>
        
        <!-- Restore Backup -->
        <button type="button" id="btn-restore-backup"<?= adminRequires('restoreBackup') ?> class="admin-btn admin-btn--ghost" title="<?= adminAttr(__admin('dashboard.projects.restoreTooltip')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                <path d="M3 3v5h5"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.restore')) ?>
        </button>
        
        <!-- Export/Import Group -->
        <div class="dashboard-current__divider"<?= adminRequires('backupProject') ?>></div>
        
        <!-- Export Project -->
        <button type="button" id="btn-export-project"<?= adminRequires('exportProject') ?> class="admin-btn admin-btn--ghost" title="<?= adminAttr(__admin('dashboard.projects.exportTooltip')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                <polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.export')) ?>
        </button>
        
        <!-- Import Project -->
        <button type="button" id="btn-import-project"<?= adminRequires('importProject') ?> class="admin-btn admin-btn--ghost" title="<?= adminAttr(__admin('dashboard.projects.importTooltip')) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                <polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.import')) ?>
        </button>
    </div>
</div>

<!-- My total space — every project charged to the caller, as the user interface says, above the per-project view -->
<section class="admin-section" id="owner-space-section" style="display: none;">
    <div class="storage-overview owner-space">
        <div class="storage-overview__header">
            <h3 class="storage-overview__title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                    <ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>
                </svg>
                <?= adminEscape(__admin('dashboard.storage.ownerTitle')) ?>
                <span class="owner-space__count" id="owner-space-count"></span>
            </h3>
            <span class="storage-overview__total" id="owner-space-total">--</span>
        </div>

        <div class="storage-overview__bar" id="owner-space-bar">
            <div class="storage-overview__segment storage-overview__segment--projects" id="owner-space-seg-content" style="width: 0%"></div>
            <div class="storage-overview__segment storage-overview__segment--backups" id="owner-space-seg-backups" style="width: 0%"></div>
            <div class="storage-overview__segment storage-overview__segment--builds" id="owner-space-seg-builds" style="width: 0%"></div>
            <div class="storage-overview__segment storage-overview__segment--exports" id="owner-space-seg-exports" style="width: 0%"></div>
            <div class="storage-overview__segment storage-overview__segment--snippets" id="owner-space-seg-snippets" style="width: 0%"></div>
        </div>

        <div class="storage-overview__legend">
            <div class="storage-overview__legend-item">
                <span class="storage-overview__legend-color storage-overview__legend-color--projects"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.content')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-content">--</span>
            </div>
            <div class="storage-overview__legend-item">
                <span class="storage-overview__legend-color storage-overview__legend-color--backups"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.backups')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-backups">--</span>
            </div>
            <div class="storage-overview__legend-item">
                <span class="storage-overview__legend-color storage-overview__legend-color--builds"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.builds')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-builds">--</span>
            </div>
            <div class="storage-overview__legend-item">
                <span class="storage-overview__legend-color storage-overview__legend-color--exports"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.exports')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-exports">--</span>
            </div>
            <!-- Personal snippets live outside every project; they count in this total. -->
            <div class="storage-overview__legend-item">
                <span class="storage-overview__legend-color storage-overview__legend-color--snippets"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.personalSnippets')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-snippets">--</span>
            </div>
            <!-- What other apps hold of the same total: one line each, before this one, and
                 one segment (dashboard.js). None as shipped. -->
            <!-- What is LEFT of this account's quota. Hidden for somebody with no limit,
                 as shipped, where there is no ceiling to have room in. -->
            <div class="storage-overview__legend-item" id="owner-space-legend-free" style="display: none;">
                <span class="storage-overview__legend-color storage-overview__legend-color--free"></span>
                <span class="storage-overview__legend-label"><?= adminEscape(__admin('dashboard.storage.free')) ?></span>
                <span class="storage-overview__legend-value" id="owner-space-val-free">--</span>
            </div>
        </div>

        <!-- Shown when this account's projects are over its storage quota: what is refused
             until space is freed, and how to free it. -->
        <div class="admin-alert admin-alert--warning" id="owner-space-over" role="alert" style="display: none; margin-top: var(--space-md);">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div>
                <strong><?= adminEscape(__admin('dashboard.storage.overTitle')) ?></strong>
                <p style="margin: 0.25rem 0 0 0; font-size: 0.875rem;"><?= adminEscape(__admin('dashboard.storage.overBody')) ?></p>
            </div>
        </div>

        <!-- Per-owned-project rows (built in JS: dynamic structure): the starred ones first,
             then the others, each group largest first; five, all of them after "Show all", or
             every match of the search. The search and the button show only when there are more
             than five. -->
        <div class="owner-space__search" id="owner-space-search-wrap" hidden>
            <input type="search" id="owner-space-search" class="admin-input" autocomplete="off"
                   placeholder="<?= adminAttr(__admin('dashboard.storage.searchProjects')) ?>"
                   aria-label="<?= adminAttr(__admin('dashboard.storage.searchProjectsLabel')) ?>">
        </div>
        <div class="owner-space__projects" id="owner-space-projects"></div>
        <p class="owner-space__no-match" id="owner-space-no-match" hidden></p>
        <button type="button" class="owner-space__more" id="owner-space-more" hidden></button>

        <div class="owner-space__footer">
            <span class="owner-space__hint" id="owner-space-hint"></span>
            <button type="button" class="owner-space__refresh" id="owner-space-refresh">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                    <polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/>
                    <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                </svg>
                <?= adminEscape(__admin('dashboard.storage.refresh')) ?>
            </button>
        </div>
        <!-- Manage Space: the edited project's build, exports and backups, with your own
             space. It stays when you own nothing and can read its build or its backups:
             then the card holds it alone (dashboard.js, owner-space--manage-only). -->
        <div class="manage-space" id="manage-space">
            <button type="button" class="manage-space__toggle" id="manage-space-toggle">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                    <polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                </svg>
                <?= adminEscape(__admin('dashboard.storage.manageSpace')) ?>
                <svg class="manage-space__chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                    <polyline points="6 9 12 15 18 9"/>
                </svg>
            </button>
            <div class="manage-space__body" id="manage-space-body" style="display: none;">
                <div class="manage-space__section" id="manage-space-builds">
                    <div class="manage-space__section-header">
                        <span class="manage-space__section-title">
                            <span class="storage-overview__legend-color storage-overview__legend-color--builds"></span>
                            <?= adminEscape(__admin('dashboard.storage.builds')) ?>
                            <!-- The full builds page: make one, download it, and see
                                 whether the next one will still fit. Gated on the same
                                 read the page itself is gated on, so a caller who
                                 cannot open it is not offered the link. -->
                            <a href="<?= $router->url('builds') ?>" class="manage-space__section-link"<?= adminRequires('getBuild') ?>><?= adminEscape(__admin('dashboard.storage.buildsPage')) ?> &rarr;</a>
                        </span>
                        <span class="manage-space__section-count" id="manage-builds-count">--</span>
                    </div>
                    <div class="manage-space__list" id="manage-builds-list"></div>
                </div>
                <!-- Shown by dashboard.js only when the project holds a saved export: the panel's Export keeps none on the server, the API's can.
                     Its figures are My total space's for that project, so it shows when you own the project you edit. -->
                <div class="manage-space__section" id="manage-space-exports" style="display: none;">
                    <div class="manage-space__section-header">
                        <span class="manage-space__section-title">
                            <span class="storage-overview__legend-color storage-overview__legend-color--exports"></span>
                            <?= adminEscape(__admin('dashboard.storage.exports')) ?>
                        </span>
                        <span class="manage-space__section-count" id="manage-exports-count">--</span>
                    </div>
                    <div class="manage-space__list" id="manage-exports-list"></div>
                </div>
                <div class="manage-space__section" id="manage-space-backups">
                    <div class="manage-space__section-header">
                        <span class="manage-space__section-title">
                            <span class="storage-overview__legend-color storage-overview__legend-color--backups"></span>
                            <?= adminEscape(__admin('dashboard.storage.backups')) ?>
                            <span class="manage-space__project-label" id="manage-backups-project"></span>
                        </span>
                        <span class="manage-space__section-count" id="manage-backups-count">--</span>
                    </div>
                    <div class="manage-space__tip" id="manage-backups-tip"></div>
                    <div class="manage-space__list" id="manage-backups-list"></div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Memberships summary — numbers filled by dashboard-memberships.js
     from the shared QSMembershipCounts promise (members-badge.js). Visible to
     every authenticated user; a 0-membership account sees zeros + the links.
     Not drawn where the user interface keeps no members. -->
<?php if ($router->keepsMembers()): ?>
<section class="admin-section" id="dashboard-memberships">
    <div class="admin-section__header">
        <h2 class="admin-section__title"><?= adminEscape(__admin('dashboard.memberships.title')) ?></h2>
        <div class="dashboard-memberships__links">
            <a href="<?= $router->url('memberships') ?>" class="admin-btn admin-btn--ghost"><?= adminEscape(__admin('nav.memberships')) ?></a>
            <a href="<?= $router->url('members') ?>" class="admin-btn admin-btn--ghost"<?= adminRequires('listMembers|getProjectRoster') ?>><?= adminEscape(__admin('nav.projectMembers')) ?></a>
        </div>
    </div>
    <div class="admin-figures">
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.projects')) ?></span>
            <span class="admin-figure__value" id="dash-mem-projects">-</span>
        </div>
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.owned')) ?></span>
            <span class="admin-figure__value" id="dash-mem-owned">-</span>
        </div>
        <div class="admin-figure" id="dash-mem-invitations-stat">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.invitations')) ?></span>
            <span class="admin-figure__value" id="dash-mem-invitations">-</span>
        </div>
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.requests')) ?></span>
            <span class="admin-figure__value" id="dash-mem-requests">-</span>
        </div>
        <div class="admin-figure" id="dash-mem-notices-stat">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.notices')) ?></span>
            <span class="admin-figure__value" id="dash-mem-notices">-</span>
        </div>
        <div class="admin-figure" id="dash-mem-queue-stat">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.memberships.queue')) ?></span>
            <span class="admin-figure__value" id="dash-mem-queue">-</span>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Hidden file input for import -->
<input type="file" id="import-file-input" accept=".zip" style="display: none;">

<!-- Restore a backup: the project's backups, each to restore or delete, listed by dashboard.js and shown in the panel's
     one modal (QuickSiteUtils.openModal). Hidden here until it opens; its body scrolls and takes the focus (the list is
     still loading then), its × at the top right. -->
<div id="modal-restore-backup" class="admin-modal__content" role="dialog" aria-modal="true" aria-labelledby="modal-restore-backup-title" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="modal-restore-backup-title"><?= adminEscape(__admin('dashboard.projects.restoreTitle')) ?></h3>
        <button type="button" class="admin-modal__close" data-close-modal data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <div class="admin-modal__body" tabindex="0">
        <div id="backup-list-container">
            <div class="admin-loading">
                <span class="admin-spinner"></span>
                <span><?= adminEscape(__admin('common.loading')) ?></span>
            </div>
        </div>
    </div>
</div>

<!--
  What Restore asks, shown in the panel's one confirm (dashboard.js clones it into its body).
-->
<template id="dashboard-restore-body">
    <div class="dashboard-restore">
        <p><?= adminEscape(__admin('dashboard.projects.restoreFrom')) ?><?= adminEscape(__admin('common.join.colon')) ?> <strong id="restore-backup-name"></strong></p>
        <div class="admin-alert admin-alert--warning">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div>
                <strong><?= adminEscape(__admin('dashboard.projects.restoreWarningTitle')) ?></strong>
                <p id="restore-warning-text" class="dashboard-restore__warning"></p>
            </div>
        </div>
        <label class="admin-checkbox-group dashboard-restore__choice">
            <input type="checkbox" id="restore-create-backup" class="admin-checkbox">
            <span class="admin-checkbox-label"><?= adminEscape(__admin('dashboard.projects.createBackupBeforeRestore')) ?></span>
        </label>
        <label class="admin-checkbox-group dashboard-restore__choice">
            <input type="checkbox" id="restore-delete-backup" class="admin-checkbox">
            <span class="admin-checkbox-label"><?= adminEscape(__admin('dashboard.projects.deleteBackupAfterRestore')) ?></span>
        </label>
    </div>
</template>

<?php // New project: blank, or from one of the site templates (js/pages/new-project.js). ?>
<?php include SECURE_FOLDER_PATH . '/admin/templates/partials/new-project.php'; ?>

<!-- Clone project: the copy's name, prefilled with the source's by dashboard.js, shown in the panel's one modal
     (QuickSiteUtils.openModal). Hidden here until it opens; its × at the top right. -->
<div id="modal-clone-project" class="admin-modal__content" role="dialog" aria-modal="true" aria-labelledby="modal-clone-project-title" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="modal-clone-project-title"><?= adminEscape(__admin('dashboard.projects.cloneTitle')) ?></h3>
        <button type="button" class="admin-modal__close" data-close-modal data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <div class="admin-modal__body">
        <p style="margin-bottom: var(--space-md);">
            <?= adminEscape(__admin('dashboard.projects.cloneFrom')) ?><?= adminEscape(__admin('common.join.colon')) ?> <strong id="clone-source-name"></strong>
        </p>
        <div class="admin-form-group">
            <label class="admin-label" for="clone-project-name"><?= adminEscape(__admin('dashboard.projects.cloneNameLabel')) ?></label>
            <input type="text" id="clone-project-name" class="admin-input" maxlength="60" autocomplete="off" />
            <small class="admin-hint"><?= adminEscape(__admin('dashboard.projects.cloneNameHelp')) ?></small>
        </div>
        <div class="admin-form-group">
            <label class="admin-checkbox">
                <input type="checkbox" id="clone-project-activate" checked />
                <span><?= adminEscape(__admin('dashboard.projects.activateAfterClone')) ?></span>
            </label>
        </div>
    </div>
    <div class="admin-modal__footer">
        <button type="button" class="admin-btn admin-btn--ghost" data-close-modal><?= adminEscape(__admin('common.cancel')) ?></button>
        <button type="button" id="btn-confirm-clone" class="admin-btn admin-btn--primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <rect x="9" y="9" width="13" height="13" rx="2" ry="2"/>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.cloneBtn')) ?>
        </button>
    </div>
</div>

<!-- Export project: the archive carries the project's keys, its sign-in's and its APIs', only when its box is ticked, and
     then the build keys alone. The box is for whoever may set one of the two kinds. Shown in the panel's one modal
     (dashboard.js, QuickSiteUtils.openModal); hidden here until it opens, its × at the top right. -->
<div id="modal-export-project" class="admin-modal__content" role="dialog" aria-modal="true" aria-labelledby="modal-export-project-title" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="modal-export-project-title"><?= adminEscape(__admin('dashboard.projects.exportTitle')) ?></h3>
        <button type="button" class="admin-modal__close" data-close-modal data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <div class="admin-modal__body">
        <div class="admin-form-group">
            <?= adminEscape(__admin('dashboard.projects.exportFrom')) ?><?= adminEscape(__admin('common.join.colon')) ?> <strong id="export-source-name"></strong>
        </div>
        <div class="admin-alert admin-alert--warning"<?= adminRequires('setOAuthCredentials|setApiKey') ?>>
            <label class="admin-checkbox">
                <input type="checkbox" id="export-include-secrets" />
                <strong>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16" aria-hidden="true">
                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01"/>
                    </svg>
                    <?= adminEscape(__admin('dashboard.projects.exportSecretsLabel')) ?>
                </strong>
            </label>
            <p class="admin-hint"><?= adminEscape(__admin('dashboard.projects.exportSecretsHint')) ?></p>
        </div>
    </div>
    <div class="admin-modal__footer">
        <button type="button" class="admin-btn admin-btn--ghost" data-close-modal><?= adminEscape(__admin('common.cancel')) ?></button>
        <button type="button" id="btn-confirm-export" class="admin-btn admin-btn--primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                <polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <?= adminEscape(__admin('dashboard.projects.export')) ?>
        </button>
    </div>
</div>

<!-- Import project: opened once an archive is chosen; the name is pre-filled from the archive's own name (its
     config/project.json, read in the browser), else its file name, by dashboard.js. Shown in the panel's one modal
     (QuickSiteUtils.openModal); hidden here until it opens, its × at the top right. -->
<div id="modal-import-project" class="admin-modal__content" role="dialog" aria-modal="true" aria-labelledby="modal-import-project-title" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="modal-import-project-title"><?= adminEscape(__admin('dashboard.projects.importTitle')) ?></h3>
        <button type="button" class="admin-modal__close" data-close-modal data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <div class="admin-modal__body">
        <p style="margin-bottom: var(--space-md);">
            <?= adminEscape(__admin('dashboard.projects.importFrom')) ?><?= adminEscape(__admin('common.join.colon')) ?> <strong id="import-file-name"></strong>
        </p>
        <div class="admin-form-group">
            <label class="admin-label" for="import-project-name"><?= adminEscape(__admin('dashboard.projects.nameLabel')) ?></label>
            <input type="text" id="import-project-name" class="admin-input" maxlength="60" autocomplete="off" />
            <small class="admin-hint"><?= adminEscape(__admin('dashboard.projects.importNameHelp')) ?></small>
        </div>
        <div class="admin-form-group">
            <label class="admin-checkbox">
                <input type="checkbox" id="import-project-activate" checked />
                <span><?= adminEscape(__admin('dashboard.projects.activateAfterImport')) ?></span>
            </label>
        </div>
    </div>
    <div class="admin-modal__footer">
        <button type="button" class="admin-btn admin-btn--ghost" data-close-modal><?= adminEscape(__admin('common.cancel')) ?></button>
        <button type="button" id="btn-confirm-import" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('dashboard.projects.importBtn')) ?></button>
    </div>
</div>

<!-- Rename project: for the edited project, prefilled with its current name by dashboard.js, shown in the panel's one
     modal (QuickSiteUtils.openModal). Hidden here until it opens; its × at the top right. -->
<div id="modal-rename-project" class="admin-modal__content" role="dialog" aria-modal="true" aria-labelledby="modal-rename-project-title" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="modal-rename-project-title"><?= adminEscape(__admin('dashboard.projects.renameTitle')) ?></h3>
        <button type="button" class="admin-modal__close" data-close-modal data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <div class="admin-modal__body">
        <p style="margin-bottom: var(--space-md);"><strong id="rename-project-current"></strong></p>
        <div class="admin-form-group">
            <label class="admin-label" for="rename-project-name"><?= adminEscape(__admin('dashboard.projects.renameNameLabel')) ?></label>
            <input type="text" id="rename-project-name" class="admin-input" maxlength="60" autocomplete="off" />
            <small class="admin-hint" id="rename-project-help"><?= adminEscape(__admin('dashboard.projects.renameHelp')) ?></small>
        </div>
    </div>
    <div class="admin-modal__footer">
        <button type="button" class="admin-btn admin-btn--ghost" data-close-modal><?= adminEscape(__admin('common.cancel')) ?></button>
        <button type="button" id="btn-confirm-rename" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('dashboard.projects.renameBtn')) ?></button>
    </div>
</div>

<!-- Quick Stats (loaded via AJAX) -->
<section class="admin-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('dashboard.stats.title')) ?></h2>
    <div class="admin-figures" id="admin-stats">
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.stats.routes')) ?></span>
            <span class="admin-figure__value" id="stat-routes">-</span>
        </div>
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.stats.pages')) ?></span>
            <span class="admin-figure__value" id="stat-pages">-</span>
        </div>
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.stats.components')) ?></span>
            <span class="admin-figure__value" id="stat-components">-</span>
        </div>
        <div class="admin-figure">
            <span class="admin-figure__label"><?= adminEscape(__admin('dashboard.stats.languages')) ?></span>
            <span class="admin-figure__value" id="stat-languages">-</span>
        </div>
    </div>
</section>

<!-- Site Map -->
<section class="admin-section"<?= adminRequires('getSiteMap') ?>>
    <h2 class="admin-section__title"><?= adminEscape(__admin('dashboard.sitemap.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body" id="sitemap-container">
            <div class="admin-loading">
                <span class="admin-spinner"></span>
                <span><?= adminEscape(__admin('common.loading')) ?></span>
            </div>
        </div>
    </div>
</section>

