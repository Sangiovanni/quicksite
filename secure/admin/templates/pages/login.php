<?php
/**
 * Admin Login Page
 *
 * Username + password authentication. This page draws the form and nothing
 * else: login.js sends the two fields to the account door (signIn), whose
 * answer sets the session's cookie, and shows a refusal in place. No form is
 * ever posted to this page, and no credential is kept in browser storage.
 *
 * The page has two states, decided here: the form while the user interface
 * offers signIn, else one notice that signing in is not offered on this
 * installation. (When an address to sign in elsewhere exists the router has
 * already sent the browser there.)
 *
 * Somebody not signed in who follows a link to a preview gets this page at
 * the address they were sent to (AdminRouter::comesBack()): the form says so,
 * and a sign-in asks that address again.
 *
 * The username a registration or the first run just assigned is kept by the
 * browser (QuickSiteAPI.assignedLogin), not by the server: login.js shows it in
 * the hidden note below, with the warning to save it, and pre-fills the field.
 */

require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

$signInOffered = qs_user_offered('signIn');
$registerOffered = qs_user_offered('register');
?>

<div class="admin-login">
    <div class="admin-login__header">
        <!-- Intrinsic width/height so the logo keeps its size even if admin.css fails to
             load, and so does its alt when the images 404 with it; without them an SVG
             takes its own 1025 pixel width and pushes the form below the fold. The CSS
             rule still wins when it loads, so nothing changes on a healthy install. -->
        <img class="admin-login__mark" src="<?= $baseUrl ?>/admin/assets/images/logo.svg" alt="" width="69" height="64">
        <img class="admin-login__wordmark" src="<?= $baseUrl ?>/admin/assets/images/quicksite.svg" alt="<?= adminAttr(__admin('common.appName')) ?>" width="140" height="44">
        <h1 class="admin-login__title"><?= adminEscape(__admin('login.title')) ?></h1>
        <p class="admin-login__subtitle"><?= adminEscape(__admin('login.subtitle')) ?></p>
    </div>

    <div class="admin-card">
        <div class="admin-card__body">
            <?php if (!$signInOffered): ?>
            <div class="admin-alert admin-alert--info"><?= adminEscape(__admin('login.notOffered')) ?></div>
            <?php else: ?>
            <?php /* The username just assigned, with the instruction to save it: one box,
                     because the two are one message. Drawn by login.js. */ ?>
            <div id="login-assigned" class="admin-alert admin-alert--success" hidden></div>

            <div id="login-alert" class="admin-alert admin-alert--error" role="alert" hidden></div>

            <?php /* method="post" so a submit no script caught never puts the password in the
                     address; this page reads no post (login.js sends the fields). */ ?>
            <form id="admin-login-form" method="post" action=""<?= $router->comesBack() ? ' data-comes-back' : '' ?>>
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="username">
                        <?= adminEscape(__admin('login.usernameLabel')) ?>
                    </label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        class="admin-input"
                        placeholder="<?= adminAttr(__admin('login.usernamePlaceholder')) ?>"
                        autocomplete="username"
                        autocapitalize="none"
                        spellcheck="false"
                        required
                    >
                </div>

                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="password">
                        <?= adminEscape(__admin('login.passwordLabel')) ?>
                    </label>
                    <div style="position: relative;">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="admin-input"
                            style="padding-right: 2.75rem;"
                            autocomplete="current-password"
                            required
                        >
                        <button
                            type="button"
                            id="password-toggle" data-password-toggle="password"
                            aria-label="<?= adminAttr(__admin('login.showPassword')) ?>"
                            title="<?= adminAttr(__admin('login.showPassword')) ?>"
                            style="position: absolute; top: 50%; right: 0.5rem; transform: translateY(-50%); background: none; border: none; padding: 0.25rem; cursor: pointer; color: inherit; opacity: 0.65; line-height: 0;"
                        >
                            <svg id="password-eye" data-eye="show" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg id="password-eye-off" data-eye="hide" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                                <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                                <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                                <line x1="1" y1="1" x2="23" y2="23"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="admin-btn admin-btn--primary admin-btn--lg admin-btn--block">
                    <?= adminEscape(__admin('login.submit')) ?>
                </button>
            </form>
            <?php endif; ?>

            <?php if ($registerOffered): ?>
            <p class="admin-hint" style="margin-top: var(--space-md); text-align: center;">
                <a href="<?= adminAttr($router->url('register')) ?>"><?= adminEscape(__admin('login.registerLink')) ?></a>
            </p>
            <?php endif; ?>
        </div>
    </div>

    <div class="admin-login__help">
        <div class="admin-login__help-title"><?= adminEscape(__admin('login.help.title')) ?></div>
        <p class="admin-login__help-text"><?= adminEscape($registerOffered ? __admin('login.help.textRegisterOpen') : __admin('login.help.text')) ?></p>
    </div>
</div>

<?php if ($signInOffered): ?>
<?= __adminWords(['login.showPassword', 'login.hidePassword', 'login.registered']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/login.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/login.js') ?>"></script>
<?php endif; ?>
