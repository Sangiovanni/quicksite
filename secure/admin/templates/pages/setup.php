<?php
/**
 * Admin First-Run Page
 *
 * Drawn only while the installation has no account (the router sends every
 * admin URL here in that state, and away the moment an account exists).
 * QuickSite ships no default credential, so this is how the first account comes
 * into being.
 *
 * THE AUTHORISATION IS A FILE. As the page opens, setup.js asks the account
 * door for the setup key (setupKey): the door writes it to a file in the secure
 * folder and answers where, counted from that folder, and the page shows that
 * path and asks for the file's contents. Reading it requires filesystem access
 * to the install, which is a strictly stronger position than any account it
 * can mint, so "can read the file" is the right bar.
 *
 * The rule is not enforced here: the door checks the key (firstRun). This page
 * only collects strings and shows the door's answer; no form is ever posted to
 * it. The username is assigned, and shown on the login page once the account
 * is made.
 */
?>

<div class="admin-login">
    <div class="admin-login__header">
        <!-- Intrinsic size as well as the CSS one. This is the first page a
             deployer ever sees, sometimes on an install whose assets do not
             resolve yet (a misconfigured DocumentRoot 404s admin.css). Without
             a width/height the wordmark takes its own 1025 pixel width and the logo
             swallows the page, pushing the key's instructions and any error message
             below the fold, and a 404 of the images shows the alt at this size too.
             The CSS rule still wins when it loads, so nothing changes on a healthy
             install. -->
        <img class="admin-login__mark" src="<?= $baseUrl ?>/admin/assets/images/logo.svg" alt="" width="69" height="64">
        <img class="admin-login__wordmark" src="<?= $baseUrl ?>/admin/assets/images/quicksite.svg" alt="<?= adminAttr(__admin('common.appName')) ?>" width="140" height="44">
        <h1 class="admin-login__title"><?= adminEscape(__admin('setup.title')) ?></h1>
        <p class="admin-login__subtitle"><?= adminEscape(__admin('setup.subtitle')) ?></p>
    </div>

    <div class="admin-card">
        <div class="admin-card__body">
            <div id="setup-alert" class="admin-alert admin-alert--error" role="alert" hidden></div>

            <?php /* Shown once the door has written the key: setup.js fills in the file's path. */ ?>
            <div id="setup-key-where" class="admin-alert admin-alert--info" hidden>
                <strong><?= adminEscape(__admin('setup.tokenWhere.title')) ?></strong>
                <p data-setup-key-file></p>
                <p class="admin-hint"><?= adminEscape(__admin('setup.tokenWhere.why')) ?></p>
            </div>

            <?php /* method="post" so a submit no script caught never puts the password in the
                     address; this page reads no post (setup.js sends the fields). */ ?>
            <form id="admin-setup-form" method="post" action="">
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="setup_token">
                        <?= adminEscape(__admin('setup.tokenLabel')) ?>
                    </label>
                    <input
                        type="text"
                        id="setup_token"
                        name="setup_token"
                        class="admin-input"
                        value=""
                        autocomplete="off"
                        autocapitalize="none"
                        spellcheck="false"
                        required
                    >
                </div>

                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="name">
                        <?= adminEscape(__admin('setup.nameLabel')) ?>
                    </label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        class="admin-input"
                        maxlength="200"
                        autocomplete="name"
                        required
                    >
                    <p class="admin-hint"><?= adminEscape(__admin('setup.nameHint')) ?></p>
                </div>

                <?php /* The username is not asked for: it is assigned. Its body names how long
                         the browser keeps it for the login page, which setup.js fills in. */ ?>
                <div class="admin-alert admin-alert--warning">
                    <strong><?= adminEscape(__admin('register.usernameNotice.title')) ?></strong>
                    <p data-username-notice-body></p>
                </div>

                <?php /* The password twice, as on the register form: typed once, a slip
                         would only surface at the first sign-in. setup.js compares the two
                         before anything is sent. Both fields share this markup and the
                         toggles of setup.js. */
                $passwordFields = [
                    ['id' => 'password',         'label' => __admin('setup.passwordLabel')],
                    ['id' => 'password_confirm', 'label' => __admin('setup.passwordConfirmLabel')],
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

                <?php /* Disabled until the door has written the key: setup.js enables it. */ ?>
                <button type="submit" class="admin-btn admin-btn--primary admin-btn--lg admin-btn--block" disabled>
                    <?= adminEscape(__admin('setup.submit')) ?>
                </button>
            </form>
        </div>
    </div>

    <div class="admin-login__help">
        <div class="admin-login__help-title"><?= adminEscape(__admin('setup.help.title')) ?></div>
        <p class="admin-login__help-text"><?= adminEscape(__admin('setup.help.text')) ?></p>
    </div>
</div>

<?= __adminWords(['login.showPassword', 'login.hidePassword', 'setup.tokenWhere.file', 'setup.passwordMismatch', 'register.usernameNotice']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/setup.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/setup.js') ?>"></script>
