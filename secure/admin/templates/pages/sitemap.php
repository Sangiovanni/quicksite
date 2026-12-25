<?php
/**
 * Admin Sitemap Page
 * 
 * Visual route tree, reachability graph, and route management.
 */

$baseUrl = rtrim(BASE_URL, '/');
?>

<!-- The page's words (QSPanelWords), before its script: its own section, and the two counts its summary shares with
     the dashboard's sitemap card; common and nav come from the layout -->
<?= __adminWords(['sitemapPage', 'dashboard.sitemap.urlCount', 'dashboard.sitemap.routeCount']) ?>
<?php // The route tree, the flags and the coverage badges, shared with the Dashboard's sitemap card. ?>
<script src="<?= $baseUrl ?>/admin/assets/js/core/sitemap-tree.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/core/sitemap-tree.js') ?>"></script>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/sitemap.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/sitemap.js') ?>"></script>

<?php include __DIR__ . '/sitemap-edit-title.php'; ?>
<?php include __DIR__ . '/sitemap-resolver.php'; ?>
<?php include __DIR__ . '/sitemap-resolver-list.php'; ?>

<div class="admin-page-header">
    <div>
        <div>
            <h1 class="admin-page-header__title">
                <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>
                </svg>
                <?= adminEscape(__admin('sitemapPage.title')) ?>
            </h1>
            <p class="admin-page-header__subtitle"><?= adminEscape(__admin('sitemapPage.subtitle')) ?></p>
        </div>
        <button type="button" class="admin-btn admin-btn--primary" id="add-root-route-btn">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
            </svg>
            <?= adminEscape(__admin('sitemapPage.addRootRoute')) ?>
        </button>
    </div>
</div>

<!-- Route Tree -->
<section class="admin-section">
    <div class="admin-card">
        <div class="admin-card__body" id="sitemap-tree-container">
            <div class="admin-loading"><?= adminEscape(__admin('common.loading')) ?></div>
        </div>
    </div>
</section>

<!-- Reachability Graph -->
<section class="admin-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('sitemapPage.reachability')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body" id="sitemap-reachability-container">
            <div class="admin-loading"><?= adminEscape(__admin('common.loading')) ?></div>
        </div>
    </div>
</section>

<!-- Sitemap File: the links to select (shown when the page opens), the custom URLs, Generate, then the file written -->
<section class="admin-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('sitemapPage.sitemapFile')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body" id="sitemap-generator-container">
            <div>
                <p class="sitemap-generator__desc"><?= adminEscape(__admin('sitemapPage.sitemapFileDesc')) ?></p>
                <div>
                    <label class="sitemap-generator__label" for="sitemap-base-url"><?= adminEscape(__admin('sitemapPage.baseUrl')) ?></label>
                    <div class="sitemap-generator__row">
                        <input type="url" class="admin-input sitemap-generator__input" id="sitemap-base-url"
                               value="<?= htmlspecialchars(qs_hosts() === null ? rtrim(BASE_URL, '/') : $router->projectSiteBase()) ?>"
                               placeholder="https://example.com" />
                    </div>
                </div>
                <div class="sitemap-generator__preview" id="sitemap-links" hidden>
                    <div class="sitemap-generator__preview-header">
                        <span class="sitemap-generator__preview-title"><?= adminEscape(__admin('sitemapPage.selectLinks')) ?></span>
                        <span class="sitemap-generator__preview-count" id="sitemap-pages-kept"></span>
                    </div>
                    <p class="sitemap-generator__hint sitemap-generator__list-hint"><?= adminEscape(__admin('sitemapPage.selectLinksHint')) ?></p>
                    <div class="sitemap-generator__url-list" id="sitemap-url-list"></div>
                    <div class="sitemap-generator__custom-section">
                        <label class="sitemap-generator__label" for="sitemap-custom-urls"><?= adminEscape(__admin('sitemapPage.customUrls')) ?></label>
                        <p class="sitemap-generator__hint"><?= adminEscape(__admin('sitemapPage.customUrlsHint')) ?></p>
                        <textarea class="admin-input sitemap-generator__textarea" id="sitemap-custom-urls" rows="3"
                                  placeholder="https://example.com/blog&#10;https://example.com/external-page"></textarea>
                    </div>
                    <div class="sitemap-generator__actions">
                        <button type="button" class="admin-btn admin-btn--primary" id="sitemap-generate-btn">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            <?= adminEscape(__admin('sitemapPage.generateSitemap')) ?>
                        </button>
                    </div>
                </div>
                <div class="sitemap-generator__preview" id="sitemap-file" hidden>
                    <div class="sitemap-generator__preview-header">
                        <span class="sitemap-generator__preview-title"><?= adminEscape(__admin('sitemapPage.generatedFile')) ?></span>
                        <span class="sitemap-generator__preview-count" id="sitemap-file-count"></span>
                    </div>
                    <pre class="sitemap-generator__preview-content" id="sitemap-file-text"></pre>
                    <div class="sitemap-generator__actions">
                        <button type="button" class="admin-btn" id="sitemap-file-copy">
                            <?= adminEscape(__admin('common.copy')) ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
