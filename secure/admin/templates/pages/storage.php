<?php
/**
 * Storage registry admin page.
 *
 * Lean PHP shell — header + toolbar + list + script include (its dialogs open in the panel's one modal).
 * All rendering of the item cards, the add/edit modal, and CRUD
 * orchestration lives in storage.js (calls listStorageItems /
 * addStorageItem / editStorageItem / deleteStorageItem).
 *
 * The registry is the GDPR / cookie-consent data layer. Each control that sends
 * a command carries its role mark (data-requires-command): a role without it
 * does not see it. storage.js marks the controls it draws the same way.
 *
 * Above the keys, the Cookies page section (its route, Generate or Update, Delete,
 * Rebuild the whole page), which storage.js draws from getConsentStatus.
 */

$baseUrl = rtrim(BASE_URL, '/');
?>

<!-- The page's words (QSPanelWords), before its script: its own section; common and nav come from the layout -->
<?= __adminWords(['storage']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/core/duration.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/core/duration.js') ?>"></script>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/storage.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/storage.js') ?>"></script>

<div class="admin-page-header">
    <h1 class="admin-page-header__title">
        <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/><path d="M3 12c0 1.66 4 3 9 3s9-1.34 9-3"/>
        </svg>
        <?= adminEscape(__admin('storage.title')) ?>
    </h1>
    <p class="admin-page-header__subtitle"><?= adminEscape(__admin('storage.subtitle')) ?></p>
</div>

<!-- The Cookies page: storage.js draws it from getConsentStatus (a role that cannot read it does not see it). -->
<div id="storage-cookie-page" data-requires-command="getConsentStatus"></div>

<!-- What a language's description is and where it shows (multilingual projects only): storage.js writes it. -->
<p id="storage-desclang-hint" class="admin-hint storage-desclang-hint" hidden></p>

<div>
    <div>
        <button type="button" class="admin-btn admin-btn--primary" id="btn-add-storage-item" data-requires-command="addStorageItem">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
            </svg>
            <?= adminEscape(__admin('storage.toolbar.add')) ?>
        </button>
        <button type="button" class="admin-btn admin-btn--ghost" id="btn-scan-storage" data-requires-command="scanStorageUsage">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
            <?= adminEscape(__admin('storage.toolbar.scan')) ?>
        </button>
        <button type="button" class="admin-btn admin-btn--ghost" id="btn-generate-consent" data-requires-command="generateConsentLayer">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M12 2l8 4v6c0 5-3.5 8-8 10-4.5-2-8-5-8-10V6l8-4z"/>
            </svg>
            <?= adminEscape(__admin('storage.toolbar.generateConsent')) ?>
        </button>
        <button type="button" class="admin-btn admin-btn--ghost" id="btn-refresh-storage">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <path d="M23 4v6h-6M1 20v-6h6"/>
                <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
            </svg>
            <?= adminEscape(__admin('common.refresh')) ?>
        </button>
    </div>
    <div>
        <!-- The language the page shows (multilingual projects only), in step with the item dialog's picker. -->
        <div id="storage-desc-lang-bar" class="storage-desc-lang-bar"></div>
        <div id="storage-filter-bar"></div>
    </div>
</div>

<div id="storage-scan-panel" class="storage-scan" role="region" aria-label="<?= adminAttr(__admin('storage.scan.label')) ?>" hidden></div>

<div id="storage-list" class="storage-list" role="region" aria-label="<?= adminAttr(__admin('storage.list.label')) ?>">
    <div style="padding: 24px; color: var(--admin-text-muted, #555);"><?= adminEscape(__admin('storage.loading')) ?></div>
</div>
