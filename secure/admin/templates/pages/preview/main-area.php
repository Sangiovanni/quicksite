<div class="preview-main">
    <!-- Component Warning Banner (shown when editing a component) -->
    <div class="preview-component-warning" id="preview-component-warning" style="display: none;">
        <svg class="preview-component-warning__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
            <line x1="12" y1="9" x2="12" y2="13"/>
            <line x1="12" y1="17" x2="12.01" y2="17"/>
        </svg>
        <span class="preview-component-warning__text" id="preview-component-warning-text"></span>
    </div>

    <!-- Embed warning: shown while the structure edited holds an embed outside the embed policy (preview.js,
         updateIframeWarning()); its link only where this installation shows Embed Security -->
    <div class="preview-iframe-warning" id="preview-iframe-warning" style="display: none;">
        <svg class="preview-iframe-warning__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
        </svg>
        <span class="preview-iframe-warning__text">
            <?= adminEscape(__admin('preview.iframeWarningText')) ?>
        </span>
        <?php if ($router->isEmbedSecurityShown()): ?>
        <a href="<?= $router->url('embed-security') ?>" class="preview-iframe-warning__link"><?= adminEscape(__admin('preview.iframeWarningLink')) ?> &rarr;</a>
        <?php endif; ?>
        <button type="button" class="admin-modal__close" id="preview-iframe-warning-close" data-qs-icon="close"
                aria-label="<?= adminAttr(__admin('preview.iframeWarningDismiss')) ?>" title="<?= adminAttr(__admin('preview.iframeWarningDismiss')) ?>"></button>
    </div>

    <!-- Source canvas (full-CSS code editor host). Hidden by default;
         preview.js shows it (and hides #preview-container) when Source is
         active inside Style mode. The editor mounts into
         #preview-source-canvas-mount on first activation. -->
    <div class="preview-source-canvas" id="preview-source-canvas" style="display: none;">
        <div class="preview-source-canvas__toolbar">
            <div class="preview-source-canvas__file-info">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                    <polyline points="16 18 22 12 16 6"/>
                    <polyline points="8 6 2 12 8 18"/>
                </svg>
                <code id="preview-source-canvas-file">style.css</code>
            </div>
            <!-- Search bar. Always visible. Empty input = no
                 search active. ':42' + Enter jumps to line 42; otherwise the
                 query is a plain case-insensitive substring search. -->
            <div class="preview-source-canvas__search" id="preview-source-search">
                <div class="preview-source-canvas__search-input-wrap">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                        <circle cx="11" cy="11" r="8"/>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                    </svg>
                    <input type="text"
                           id="preview-source-search-input"
                           class="preview-source-canvas__search-input"
                           placeholder="<?= adminAttr(__admin('preview.styleSourceFindPlaceholder')) ?>"
                           autocomplete="off"
                           spellcheck="false">
                </div>
                <span class="preview-source-canvas__search-count" id="preview-source-search-count" aria-live="polite"></span>
                <button type="button"
                        id="preview-source-search-prev"
                        class="preview-source-canvas__search-btn"
                        title="<?= adminAttr(__admin('preview.styleSourceFindPrev')) ?>"
                        disabled>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                        <polyline points="18 15 12 9 6 15"/>
                    </svg>
                </button>
                <button type="button"
                        id="preview-source-search-next"
                        class="preview-source-canvas__search-btn"
                        title="<?= adminAttr(__admin('preview.styleSourceFindNext')) ?>"
                        disabled>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                        <polyline points="6 9 12 15 18 9"/>
                    </svg>
                </button>
            </div>
        </div>
        <!-- Restore-draft banner. Shown when Source mounts if this project has a
             localStorage draft that differs from the server content. JS sets the
             detail text (when the draft was made, and whether style.css has
             changed since) + wires the buttons. -->
        <div class="preview-source-canvas__restore-banner" id="preview-source-restore-banner" style="display: none;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                <polyline points="3 3 3 8 8 8"/>
            </svg>
            <div class="preview-source-canvas__restore-text">
                <span class="preview-source-canvas__restore-title"><?= adminEscape(__admin('preview.styleSourceRestoreTitle')) ?></span>
                <span class="preview-source-canvas__restore-detail" id="preview-source-restore-detail"></span>
            </div>
            <div class="preview-source-canvas__restore-actions">
                <button type="button"
                        id="preview-source-restore-accept"
                        class="admin-btn admin-btn--primary">
                    <?= adminEscape(__admin('preview.styleSourceRestoreAccept')) ?>
                </button>
                <button type="button"
                        id="preview-source-restore-decline"
                        class="admin-btn admin-btn--ghost">
                    <?= adminEscape(__admin('preview.styleSourceRestoreDecline')) ?>
                </button>
            </div>
        </div>
        <!-- Conflict notice, beside the restore banner and in its look. Shown while
             Source holds unsaved edits on a version of style.css that has changed
             since (saved from another tab, window or person): found when Source
             opens, or when Save reads the file first. Save waits for a choice
             here. JS shows it and wires the buttons. -->
        <div class="preview-source-canvas__restore-banner" id="preview-source-conflict-notice" role="status" style="display: none;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/>
                <line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div class="preview-source-canvas__restore-text">
                <span class="preview-source-canvas__restore-title"><?= adminEscape(__admin('preview.styleSourceConflictTitle')) ?></span>
                <span class="preview-source-canvas__restore-detail"><?= adminEscape(__admin('preview.styleSourceConflictDetail')) ?></span>
            </div>
            <div class="preview-source-canvas__restore-actions">
                <button type="button"
                        id="preview-source-conflict-reload"
                        class="admin-btn admin-btn--primary"
                        title="<?= adminAttr(__admin('preview.styleSourceConflictReloadHint')) ?>">
                    <?= adminEscape(__admin('preview.styleSourceConflictReload')) ?>
                </button>
                <button type="button"
                        id="preview-source-conflict-overwrite"
                        class="admin-btn admin-btn--ghost"
                        title="<?= adminAttr(__admin('preview.styleSourceConflictOverwriteHint')) ?>">
                    <?= adminEscape(__admin('preview.styleSourceConflictOverwrite')) ?>
                </button>
            </div>
        </div>
        <div class="preview-source-canvas__mount" id="preview-source-canvas-mount">
            <!-- QSCodeEditor mounts here on first Source activation. -->
            <div class="preview-source-canvas__loading" id="preview-source-canvas-loading">
                <svg class="preview-theme-spinner" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10" opacity="0.25"/>
                    <path d="M12 2a10 10 0 0 1 10 10" stroke-linecap="round"/>
                </svg>
                <span><?= adminEscape(__admin('preview.styleSourceLoading')) ?></span>
            </div>
        </div>
    </div>

    <!-- Preview Frame Container: with a device, the room around the frame, which keeps its size while the room scrolls -->
    <div class="preview-container" id="preview-container">
        <!-- The frame's size, shown while a frame shows: the common sizes of the device chosen, the width and the height in
             CSS pixels, and a button that swaps them. preview.js fills the list and the two boxes. -->
        <div class="preview-frame-bar" id="preview-frame-bar" role="group" aria-label="<?= adminAttr(__admin('preview.frameSize')) ?>">
            <select class="preview-frame-bar__sizes" id="preview-frame-sizes"
                    title="<?= adminAttr(__admin('preview.frameSizes')) ?>" aria-label="<?= adminAttr(__admin('preview.frameSizes')) ?>"></select>
            <input type="number" class="preview-frame-bar__number" id="preview-frame-width" step="1" inputmode="numeric"
                   title="<?= adminAttr(__admin('preview.frameWidth')) ?>" aria-label="<?= adminAttr(__admin('preview.frameWidth')) ?>">
            <span class="preview-frame-bar__times" aria-hidden="true">&times;</span>
            <input type="number" class="preview-frame-bar__number" id="preview-frame-height" step="1" inputmode="numeric"
                   title="<?= adminAttr(__admin('preview.frameHeight')) ?>" aria-label="<?= adminAttr(__admin('preview.frameHeight')) ?>">
            <button type="button" class="preview-frame-bar__rotate" id="preview-frame-rotate"
                    title="<?= adminAttr(__admin('preview.rotate')) ?>" aria-label="<?= adminAttr(__admin('preview.rotate')) ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <rect x="2" y="10" width="13" height="10" rx="1.5"/>
                    <path d="M9 3h3a7 7 0 0 1 7 7v3"/>
                    <polyline points="16 10 19 13 22 10"/>
                </svg>
            </button>
        </div>
        <div class="preview-frame-wrapper" id="preview-frame-wrapper">
            <!-- The page shown runs its scripts at its own origin, and never sends the whole tab elsewhere: the tokens
                 IframeSandbox refuses to an author's own frames (NEVER_ALLOWED) are none of these. -->
<?php // On a host of the project's own, core/editor-bridge.js sends the frame there once the browser holds a pass: its address waits beside it. ?>
            <iframe
                id="preview-iframe"
                class="preview-iframe"
                sandbox="allow-scripts allow-same-origin allow-forms"
                <?= qs_hosts() === null ? 'src' : 'data-src' ?>="<?= $siteUrl ?>"
                title="<?= adminAttr(__admin('preview.iframeTitle')) ?>"
            ></iframe>
            
            <!-- Loading Overlay -->
            <div class="preview-loading" id="preview-loading">
                <div class="preview-loading__spinner"></div>
                <span><?= adminEscape(__admin('common.loading')) ?></span>
            </div>
<?php if (qs_hosts() !== null) { include __DIR__ . '/frame-notice.php'; } ?>

            <!-- The frame's handles, shown with the bar: its right edge, its bottom edge and its corner -->
            <div class="preview-frame-handle preview-frame-handle--right" data-edge="right" title="<?= adminAttr(__admin('preview.frameDragWidth')) ?>"></div>
            <div class="preview-frame-handle preview-frame-handle--bottom" data-edge="bottom" title="<?= adminAttr(__admin('preview.frameDragHeight')) ?>"></div>
            <div class="preview-frame-handle preview-frame-handle--corner" data-edge="corner" title="<?= adminAttr(__admin('preview.frameDragSize')) ?>"></div>
        </div>
    </div>
</div>
