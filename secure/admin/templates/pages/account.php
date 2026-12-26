<?php
/**
 * My Account page.
 *
 * The self-service surface for the SIGNED-IN account itself. Every operation it
 * drives is an operation of the account door (QuickSiteAPI.accountDoor), which acts
 * on the caller alone, so this page is open to every authenticated user including
 * one who belongs to no project: there is no role gate and it must not acquire one.
 *
 * What it shows, each part only while the user interface offers the operation it
 * needs (qs_user_offered()):
 *   identity            — the public name, the account id and the role, read-only
 *   change the password — also ends your OTHER sessions; this one survives
 *                         (changePassword)
 *   the sessions        — where this account is signed in (listSessions), read-only,
 *                         and Sign out everywhere (signOutEverywhere), which ends
 *                         every session including this one
 *   delete the account  — irreversible, behind the current password AND the
 *                         username, typed and checked by the door (deleteAccount).
 *                         Who owns projects is refused first, and shown them:
 *                         those nobody else is in, which one box, never ticked
 *                         by the page, agrees to delete with the account; and
 *                         those to settle first, with the way to their members
 *
 * The page does not know in advance the password's bounds, or whether the account
 * has a password of its own: the door's refusal says each, in the panel's words
 * (QuickSiteAPI.doorSays).
 *
 * THE USERNAME IS NOT ON THIS PAGE — not shown, not in the page's script config,
 * not as a placeholder. It is the private half of the sign-in, and this page opens
 * for whoever holds the session: a browser left signed in, a stolen cookie. Knowing
 * it would hand them half a credential. (Hiding it is not what stops them locking
 * the owner out: failed password changes and deletions on this page count against
 * the owner's sign-in throttle, username or not.) The deletion asks the owner to
 * type it and the door checks it.
 *
 * Lean PHP shell: identity, section shells and form skeletons live here; every
 * dynamic row, result and confirm modal is built by account.js with
 * createElement + _render* helpers (CLAUDE.md HTML-in-JS hygiene).
 */

$baseUrl = rtrim(BASE_URL, '/');

require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
// qs_user_offered(): which of the door's operations this page may draw.
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

$__userId   = (string) qs_caller_id();
// The page's one list: nothing is asked again.
$__name     = (string)(adminAccess()['name'] ?? '');
$__role     = adminAccess()['role'];       // role on the EDITED project, may be null
$__project  = (string)($router->getCurrentProject() ?? '');

$__offersSessions       = qs_user_offered('listSessions');
$__offersEverywhere     = qs_user_offered('signOutEverywhere');
$__offersPasswordChange = qs_user_offered('changePassword');
$__offersDelete         = qs_user_offered('deleteAccount');
?>

<script>
window.QS_ACCOUNT_CONFIG = <?= qs_inline_script_json(['loginUrl' => $router->url('login'), 'membersUrl' => $router->url('members')]) ?>;
</script>
<?= __adminWords(['account.password', 'account.sessions', 'account.delete']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/account.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/account.js') ?>"></script>

<div class="admin-page-header">
    <h1 class="admin-page-header__title">
        <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
            <circle cx="12" cy="7" r="4"/>
        </svg>
        <?= adminEscape(__admin('account.title')) ?>
    </h1>
    <p class="admin-page-header__subtitle"><?= adminEscape(__admin('account.subtitle')) ?></p>
</div>

<!-- Identity — read-only, rendered server-side from the session: the public
     name, the account id and the role. Never the username (see the header). -->
<section class="admin-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('account.identity.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <dl class="account-identity">
                <div class="account-identity__row">
                    <dt class="account-identity__label"><?= adminEscape(__admin('account.identity.name')) ?></dt>
                    <dd class="account-identity__value"><?= adminEscape($__name) ?></dd>
                </div>
                <div class="account-identity__row">
                    <dt class="account-identity__label"><?= adminEscape(__admin('account.identity.userId')) ?></dt>
                    <dd class="account-identity__value"><code><?= adminEscape($__userId) ?></code></dd>
                </div>
                <?php if ($__role !== null && $__project !== ''): ?>
                <div class="account-identity__row">
                    <dt class="account-identity__label"><?= adminEscape(__admin('account.identity.role')) ?></dt>
                    <dd class="account-identity__value">
                        <span class="members-role-chip members-role-chip--<?= adminEscape((string)$__role) ?>"><?= adminEscape(__adminRole((string)$__role)) ?></span>
                        <span class="admin-hint"><?= adminEscape($__project) ?></span>
                    </dd>
                </div>
                <?php endif; ?>
            </dl>
        </div>
    </div>
</section>

<?php if ($__offersPasswordChange): ?>
<!-- Change password. The door re-verifies the current password on the sign-in
     throttle and ends every OTHER session of the account: your other browsers
     are signed out, this one is not. -->
<section class="admin-section" id="account-password-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('account.password.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <p class="admin-hint"><?= adminEscape(__admin('account.password.hint')) ?></p>
            <div class="account-form-grid">
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="account-current-password"><?= adminEscape(__admin('account.password.currentLabel')) ?></label>
                    <input type="password" id="account-current-password" class="admin-input" autocomplete="current-password">
                </div>
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="account-new-password"><?= adminEscape(__admin('account.password.newLabel')) ?></label>
                    <input type="password" id="account-new-password" class="admin-input" autocomplete="new-password">
                </div>
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="account-confirm-password"><?= adminEscape(__admin('account.password.confirmLabel')) ?></label>
                    <input type="password" id="account-confirm-password" class="admin-input" autocomplete="new-password">
                </div>
            </div>
            <button type="button" id="btn-change-password" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('account.password.submit')) ?></button>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($__offersSessions || $__offersEverywhere): ?>
<!-- Sessions: where this account is signed in, this one first (account.js draws
     the list from listSessions), then Sign out everywhere, which ends them all. -->
<section class="admin-section" id="account-sessions-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('account.sessions.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <?php if ($__offersSessions): ?>
            <div id="account-sessions-list"></div>
            <?php endif; ?>
            <?php if ($__offersEverywhere): ?>
            <p class="admin-hint"><?= adminEscape(__admin('account.sessions.hint')) ?></p>
            <button type="button" id="btn-logout-everywhere" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('account.sessions.submit')) ?></button>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($__offersDelete): ?>
<!-- Delete account — irreversible. The deletion refuses while you own a
     project, which would be left to nobody. The refusal names them, and
     account.js lists them here: those that may go with the account, under one
     box to tick, and those where other people are, to be settled first. -->
<section class="admin-section" id="account-delete-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('account.delete.title')) ?></h2>
    <div class="admin-card account-danger-zone">
        <div class="admin-card__body">
            <p class="admin-warning"><?= adminEscape(__admin('account.delete.warn')) ?></p>
            <div class="account-form-grid">
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="account-delete-password"><?= adminEscape(__admin('account.delete.passwordLabel')) ?></label>
                    <input type="password" id="account-delete-password" class="admin-input" autocomplete="current-password">
                </div>
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="account-delete-typed">
                        <?= adminEscape(__admin('account.delete.typedLabel')) ?>
                    </label>
                    <input type="text" id="account-delete-typed" class="admin-input" autocomplete="off" autocapitalize="none" spellcheck="false">
                </div>
            </div>
            <div id="account-delete-blockers" class="account-delete-projects" tabindex="-1"></div>
            <button type="button" id="btn-delete-account" class="admin-btn admin-btn--danger"><?= adminEscape(__admin('account.delete.submit')) ?></button>
        </div>
    </div>
</section>
<?php endif; ?>
