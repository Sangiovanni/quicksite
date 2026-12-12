<?php
/**
 * The routes page.
 *
 * Drawn by AdminRouter::dispatch() on nginx, at the panel's entry (/admin/, or
 * /admin/index.php), to somebody who is not signed in. nginx reads no .htaccess
 * file: its routes come from the operator's setup script, and while one of them
 * is missing from the server block the panel's other addresses answer nginx's
 * own 404. This is the one page that can still be reached then, so it asks each
 * namespace's route from the browser, where a visitor's request goes, a second
 * server block and its proxy included (the fixed answer of public/init.php):
 *   - every route answers: the browser goes on to the sign-in or first-run page;
 *   - one does not: the page says which, and what the operator runs.
 *
 * It writes nothing and names no path of the server. It is its own document,
 * outside layout.php: the layout's scripts are the signed-in panel's, and every
 * file this page loads is a real file of the public folder, which nginx serves
 * with no route at all. Every word is drawn here; routes-check.js only asks,
 * shows and hides.
 *
 * Variables, from AdminRouter::renderRoutesCheck(): $baseUrl, $continueUrl,
 * $namespaces (qs_nginx_namespaces()), $bodySize (what the PHP serving this
 * page needs nginx to accept), $lang.
 */

$__asset = static function (string $path) use ($baseUrl): string {
    $file = ADMIN_ASSET_ROOT . '/admin/assets' . $path;
    return $baseUrl . '/admin/assets' . $path . '?v=' . (is_file($file) ? (string) filemtime($file) : '1');
};
// A project's files (a stylesheet, a script, a picture) take another way than its pages wherever a server block
// answers such files itself: the check asks /p/ a second time, under a stylesheet's name.
$__projects = '/p/';
$__rows = [];
foreach ($namespaces as $__namespace) {
    $__rows[] = ['route' => $__namespace, 'label' => $__namespace, 'kind' => 'page',
                 'check' => $baseUrl . $__namespace . QS_ROUTES_CHECK_SEGMENT];
}
$__rows[] = ['route' => $__projects, 'label' => __admin('routesCheck.assets', ['route' => $__projects]), 'kind' => 'file',
             'check' => $baseUrl . $__projects . QS_ROUTES_CHECK_FILE];
$__block = '@quicksite_project';
?>
<!DOCTYPE html>
<html lang="<?= adminEscape($lang->getCurrentLanguage()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= adminEscape(__admin('common.appName')) ?> - <?= adminEscape(__admin('routesCheck.title')) ?></title>
    <link rel="icon" type="image/png" sizes="64x64" href="<?= adminAttr($baseUrl) ?>/admin/assets/images/favicon.png">
    <link rel="icon" type="image/svg+xml" sizes="any" href="<?= adminAttr($baseUrl) ?>/admin/assets/images/logo.svg">
    <link rel="stylesheet" href="<?= adminAttr($__asset('/admin.css')) ?>">
    <!-- The three views: every media query of the panel. Stays the last stylesheet. -->
    <link rel="stylesheet" href="<?= adminAttr($__asset('/css/responsive.css')) ?>">
</head>
<body class="admin-body admin-body--login" data-page="routes-check">
<?php /* The shell the sign-in pages have in the layout: one centred column. */ ?>
<main class="admin-main admin-main--centered">
<div class="admin-login" id="routes-check"
     data-continue="<?= adminAttr($continueUrl) ?>"
     data-header="<?= adminAttr(QS_ROUTES_CHECK_HEADER) ?>"
     data-projects="<?= adminAttr($__projects) ?>">
    <div class="admin-login__header">
        <img class="admin-login__mark" src="<?= adminAttr($baseUrl) ?>/admin/assets/images/logo.svg" alt="" width="69" height="64">
        <img class="admin-login__wordmark" src="<?= adminAttr($baseUrl) ?>/admin/assets/images/quicksite.svg" alt="<?= adminAttr(__admin('common.appName')) ?>" width="140" height="44">
        <h1 class="admin-login__title"><?= adminEscape(__admin('routesCheck.title')) ?></h1>
        <p class="admin-login__subtitle"><?= adminEscape(__admin('routesCheck.subtitle')) ?></p>
    </div>

    <div class="admin-card">
        <div class="admin-card__body">
            <?php /* Shown while the routes are asked; hidden by the script once every answer is in. */ ?>
            <p id="routes-check-wait" role="status"><?= adminEscape(__admin('routesCheck.checking')) ?></p>

            <?php /* Without scripts nothing is asked: the way on, and what a 404 there means. */ ?>
            <noscript>
                <div class="admin-alert admin-alert--info">
                    <p><?= adminEscape(__admin('routesCheck.noScript')) ?></p>
                    <p><a class="admin-btn admin-btn--primary" href="<?= adminAttr($continueUrl) ?>"><?= adminEscape(__admin('routesCheck.continue')) ?></a></p>
                </div>
            </noscript>

            <?php /* Shown by the script when a route did not answer. */ ?>
            <div id="routes-check-failed" hidden>
                <div class="admin-alert admin-alert--warning" role="alert">
                    <strong><?= adminEscape(__admin('routesCheck.failedTitle')) ?></strong>
                    <p><?= adminEscape(__admin('routesCheck.failedText')) ?></p>
                </div>

                <ul id="routes-check-list">
                    <?php foreach ($__rows as $__row): ?>
                    <li data-route="<?= adminAttr($__row['route']) ?>" data-kind="<?= adminAttr($__row['kind']) ?>" data-check="<?= adminAttr($__row['check']) ?>">
                        <code><?= adminEscape($__row['label']) ?></code>
                        <?php /* Each state in a span of its own, with no class: a badge's class sets its display,
                                 which would show it whatever its hidden attribute says. */ ?>
                        <span data-state="ok" hidden><span class="admin-badge admin-badge--success"><?= adminEscape(__admin('routesCheck.ok')) ?></span></span>
                        <span data-state="missing" hidden><span class="admin-badge admin-badge--error"><?= adminEscape(__admin('routesCheck.missing')) ?></span></span>
                    </li>
                    <?php endforeach; ?>
                </ul>

                <?php /* One of these two when it is the whole story; hidden otherwise. */ ?>
                <p class="admin-hint" data-hint="project" hidden><?= adminEscape(__admin('routesCheck.projectHint', ['route' => $__projects, 'block' => $__block])) ?></p>
                <p class="admin-hint" data-hint="files" hidden><?= adminEscape(__admin('routesCheck.assetsHint', ['route' => $__projects])) ?></p>

                <p><strong><?= adminEscape(__admin('routesCheck.commandTitle')) ?></strong></p>
                <p><?= adminEscape(__admin('routesCheck.commandText')) ?></p>
                <pre class="admin-code">sudo ./setup.sh nginx</pre>
                <p class="admin-hint"><?= adminEscape(__admin('routesCheck.commandAfter', ['block' => $__block])) ?></p>
                <p class="admin-hint"><?= adminEscape(__admin('routesCheck.bodySize', ['size' => $bodySize])) ?></p>

                <button type="button" id="routes-check-again" class="admin-btn admin-btn--primary admin-btn--lg admin-btn--block">
                    <?= adminEscape(__admin('routesCheck.again')) ?>
                </button>
            </div>
        </div>
    </div>
</div>
</main>
<script src="<?= adminAttr($__asset('/js/pages/routes-check.js')) ?>"></script>
</body>
</html>
