<?php
/**
 * Admin Self-Registration Page
 *
 * Drawn only while the user interface offers register (the router sends the
 * browser away otherwise). It asks for a public name and the password, twice;
 * nothing else: the username is assigned, and the form says so before it is
 * sent. register.js sends the fields to the account door (register) and shows
 * a refusal in place; no form is ever posted to this page.
 *
 * On success the browser keeps the assigned username (QuickSiteAPI.assignedLogin)
 * and goes to the login page, which shows it until a sign-in succeeds in this
 * browser. Registering signs nobody in.
 */
?>

<div class="admin-login">
    <div class="admin-login__header">
        <!-- Intrinsic width/height so the logo keeps its size even if admin.css fails to
             load, and so does its alt when the images 404 with it; without them an SVG
             takes its own 1025 pixel width and pushes the form below the fold. The CSS
             rule still wins when it loads, so nothing changes on a healthy install. -->
        <img class="admin-login__mark" src="<?= $baseUrl ?>/admin/assets/images/logo.svg" alt="" width="69" height="64">
        <img class="admin-login__wordmark" src="<?= $baseUrl ?>/admin/assets/images/quicksite.svg" alt="<?= adminAttr(__admin('common.appName')) ?>" width="140" height="44">
        <h1 class="admin-login__title"><?= adminEscape(__admin('register.title')) ?></h1>
        <p class="admin-login__subtitle"><?= adminEscape(__admin('register.subtitle')) ?></p>
    </div>

    <div class="admin-card">
        <div class="admin-card__body">
            <div id="register-alert" class="admin-alert admin-alert--error" role="alert" hidden></div>

            <?php /* method="post" so a submit no script caught never puts the password in the
                     address; this page reads no post (register.js sends the fields). */ ?>
            <form id="admin-register-form" method="post" action="">
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="name">
                        <?= adminEscape(__admin('register.nameLabel')) ?>
                    </label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        class="admin-input"
                        placeholder="<?= adminAttr(__admin('register.namePlaceholder')) ?>"
                        maxlength="200"
                        autocomplete="name"
                        required
                    >
                    <p class="admin-hint"><?= adminEscape(__admin('register.nameHint')) ?></p>
                </div>

                <?php /* The password twice: typed once, a slip would only surface at the
                         first sign-in. Both fields share this markup and the toggle
                         script below. */
                $passwordFields = [
                    ['id' => 'password',         'label' => __admin('register.passwordLabel')],
                    ['id' => 'password_confirm', 'label' => __admin('register.passwordConfirmLabel')],
                ];
                foreach ($passwordFields as $field): ?>
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="<?= $field['id'] ?>">
                        <?= adminEscape($field['label']) ?>
                    </label>
                    <div style="position: relative;">
                        <input
                            type="password"
                            id="<?= $field['id'] ?>"
                            name="<?= $field['id'] ?>"
                            class="admin-input"
                            style="padding-right: 2.75rem;"
                            autocomplete="new-password"
                            required
                        >
                        <button
                            type="button"
                            data-password-toggle="<?= $field['id'] ?>"
                            aria-label="<?= adminAttr(__admin('login.showPassword')) ?>"
                            title="<?= adminAttr(__admin('login.showPassword')) ?>"
                            style="position: absolute; top: 50%; right: 0.5rem; transform: translateY(-50%); background: none; border: none; padding: 0.25rem; cursor: pointer; color: inherit; opacity: 0.65; line-height: 0;"
                        >
                            <svg data-eye="show" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg data-eye="hide" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                                <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                                <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                                <line x1="1" y1="1" x2="23" y2="23"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php /* Before the button, so it is read before the account exists: the
                         username is not asked for here, and the next page is where it is
                         shown. Its body names how long the browser keeps it, which
                         register.js fills in. */ ?>
                <div class="admin-alert admin-alert--warning">
                    <strong><?= adminEscape(__admin('register.usernameNotice.title')) ?></strong>
                    <p data-username-notice-body></p>
                </div>

                <button type="submit" class="admin-btn admin-btn--primary admin-btn--lg admin-btn--block">
                    <?= adminEscape(__admin('register.submit')) ?>
                </button>

                <p class="admin-hint" style="margin-top: var(--space-md); text-align: center;">
                    <a href="<?= adminAttr($router->url('login')) ?>"><?= adminEscape(__admin('register.backToLogin')) ?></a>
                </p>
            </form>
        </div>
    </div>
</div>

<?= __adminWords(['login.showPassword', 'login.hidePassword', 'register.passwordMismatch', 'register.usernameNotice']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/register.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/register.js') ?>"></script>
