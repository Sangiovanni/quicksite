<?php
/**
 * Sitemap — Configure-resolver modal
 *
 * Opens from the sitemap row's context menu (⋮ → "Configure resolver").
 * Authors the per-route resolver sidecar (route-resolvers.json) entry
 * through a structured form instead of hand-editing JSON or POSTing to
 * setRouteResolver directly.
 *
 * Wired by: public/admin/assets/js/pages/sitemap.js (search for
 * `openResolverModal`). Submits via `setRouteResolver` POST; a resolver is
 * removed by its row's bin in the list view.
 *
 * This partial scaffolds the modal + endpoint picker. sitemap.js renders
 * the inputs / expose / cacheTTL / onMiss editors into their placeholder
 * containers (`sitemap-resolver-*-section`), which stay stable so each
 * editor touches a named slot, not the surrounding markup.
 *
 * Class hierarchy mirrors `sitemap-edit-title-modal__*` — the geometry
 * is the same modal shell. Kept parallel (not consolidated to a shared
 * `.sitemap-modal__*` base).
 */
?>
<!-- Configure resolver: one resolver of a route, shown in the panel's one modal (sitemap.js,
     QuickSiteUtils.openModal), opened from the resolver list. Hidden here until it opens; its × at the top right. -->
<div class="sitemap-resolver-modal__content" id="sitemap-resolver-modal" role="dialog" aria-modal="true" aria-labelledby="sitemap-resolver-modal-title" hidden>
    <div class="sitemap-resolver-modal__header">
        <h3 id="sitemap-resolver-modal-title">
            <?= adminEscape(__admin('sitemapPage.resolverTitle')) ?>
            <code id="sitemap-resolver-route" style="font-size: 0.9em; color: var(--admin-text-muted);"></code>
        </h3>
        <button type="button" class="admin-modal__close" id="sitemap-resolver-close" data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>

    <div class="sitemap-resolver-modal__body">
        <p style="margin: 0 0 var(--space-md); color: var(--admin-text);">
            <?= adminEscape(__admin('sitemapPage.resolverHint')) ?>
        </p>

        <!-- Endpoint picker — populated on open from listApiEndpoints. -->
        <div class="sitemap-resolver-section">
            <label for="sitemap-resolver-endpoint" class="sitemap-resolver-label">
                <?= adminEscape(__admin('sitemapPage.resolverEndpoint')) ?>
                <span class="sitemap-resolver-label__required" title="<?= adminAttr(__admin('common.required')) ?>">*</span>
            </label>
            <select id="sitemap-resolver-endpoint" class="admin-input"></select>
            <p class="sitemap-resolver-hint" id="sitemap-resolver-endpoint-meta"></p>
        </div>

        <!-- Editor slots — filled by sitemap.js (inputs / expose / cache / onMiss).
             Container ids stay stable so each editor touches just one slot. -->
        <div class="sitemap-resolver-section" id="sitemap-resolver-inputs-section"></div>
        <div class="sitemap-resolver-section" id="sitemap-resolver-expose-section"></div>
        <div class="sitemap-resolver-section">
            <label class="admin-checkbox-group">
                <input type="checkbox" class="admin-checkbox" id="sitemap-resolver-browser"
                    aria-describedby="sitemap-resolver-browser-hint sitemap-resolver-store-note">
                <span class="admin-checkbox-label"><?= adminEscape(__admin('sitemapPage.resolverSendToBrowser')) ?></span>
            </label>
            <p class="sitemap-resolver-hint" id="sitemap-resolver-browser-hint"><?= adminEscape(__admin('sitemapPage.resolverSendToBrowserHint')) ?></p>
            <p class="sitemap-resolver-hint" id="sitemap-resolver-store-note" aria-live="polite" hidden></p>
        </div>
        <div class="sitemap-resolver-section" id="sitemap-resolver-cache-section"></div>
        <div class="sitemap-resolver-section" id="sitemap-resolver-onmiss-section"></div>
    </div>

    <!-- Outside the part that scrolls: why a save was refused stays in view, whatever part of the form is. -->
    <p class="admin-hint sitemap-resolver-modal__status" id="sitemap-resolver-status" role="status"></p>

    <div class="sitemap-resolver-modal__footer">
        <button type="button" class="admin-btn admin-btn--ghost" id="sitemap-resolver-cancel">
            <?= adminEscape(__admin('common.cancel')) ?>
        </button>
        <button type="button" class="admin-btn admin-btn--primary" id="sitemap-resolver-save" disabled>
            <?= adminEscape(__admin('common.save')) ?>
        </button>
    </div>
</div>
