<?php
/**
 * What a browser that keeps no cookie of a project's own host is told, in place of being sent there
 * and back without end (AdminRouter::openPreview()): which address must keep one, and a way to try
 * again, which asks this very address once more.
 */
?>

<div class="admin-empty">
    <svg class="admin-empty__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <circle cx="12" cy="12" r="10"/>
        <line x1="12" y1="8" x2="12" y2="12"/>
        <line x1="12" y1="16" x2="12.01" y2="16"/>
    </svg>
    <h2 class="admin-empty__title"><?= adminEscape(__admin('errors.previewCookie.title')) ?></h2>
    <p class="admin-empty__text"><?= adminEscape(__admin('errors.previewCookie.message', ['host' => qs_project_origin((string) $_GET['project'])])) ?></p>
    <a href="<?= adminAttr($router->url('open') . '?' . http_build_query(array_intersect_key($_GET, ['project' => 1, 'to' => 1]))) ?>" class="admin-btn admin-btn--primary">
        <?= adminEscape(__admin('errors.previewCookie.retry')) ?>
    </a>
</div>
