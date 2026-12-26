<?php
/**
 * Project Members page.
 *
 * The membership management surface for the EDITED project (the header
 * picker's project — the page banner re-states which project is being
 * worked on). Each section is drawn for somebody who may run its command, by
 * the page's one list (adminMayRun(), AdminHelper.php); the management API
 * re-authorizes every call regardless.
 *
 * What the sections offer, who is there, who waits, the roles this person may
 * choose among and what they may do to each, is the user interface's answer,
 * asked once by the router (AdminRouter::members()) and handed to members.js:
 * no role is compared here, and no roster is read.
 *
 * Lean PHP shell: banner + section shells + form skeletons live here; all
 * dynamic rows and confirm modals are rendered by members.js (createElement +
 * _render* helpers per the CLAUDE.md HTML-in-JS hygiene rule).
 */

$baseUrl = rtrim(BASE_URL, '/');

// Where the user interface keeps no members, the page says so and holds nothing else.
if (!$router->keepsMembers()) {
    $__title = 'members.title';
    require __DIR__ . '/../partials/no-members.php';
    return;
}

$__project = (string)($router->getCurrentProject() ?? '');
$__myRole  = adminAccess()['role'];             // role on the EDITED project

// The user interface's answer, and what of it decides which sections there are: the
// roles this person may give (`grant`) and those they may propose somebody for
// (`propose`), and whether anybody may ask to join. Every rule is checked again by
// the command itself.
$__members = $router->members();
$__answered = is_array($__members['answer']['data'] ?? null) ? $__members['answer']['data'] : [];
$__roles = [];
foreach (['grant', 'propose'] as $__list) {
    $__roles[$__list] = is_array($__answered['roles'][$__list] ?? null) ? $__answered['roles'][$__list] : [];
}

// Inviting offers a role below one's own: somebody in the lowest has none to offer,
// whatever their commands, so no form would ever send one.
$__mayInvite = adminMayRun('inviteMember') && $__roles['grant'] !== [];
$__maySetPolicy = adminMayRun('setJoinPolicy') && isset($__answered['join_policy']);

// How somebody is named in an invitation or a proposal is about people, no project, and
// the account door's: what the user interface offers there decides whether they are
// searched by name or named by their user id, and whether this person keeps a list of
// those they work with.
$__findsPeople = qs_user_offered('findPeople');
$__keepsContacts = qs_user_offered('listContacts') && qs_user_offered('addContact') && qs_user_offered('removeContact');
?>

<script>
window.QS_MEMBERS_CONFIG = <?= qs_inline_script_json([
    'project' => $__project,
    'projectLabel' => qs_project_label($__project),
    'myUserId' => (string) qs_caller_id(),
    // The command the lists are read with, and its answer as it was when the page was drawn.
    'command' => $__members['command'],
    'answer' => $__members['answer'],
    // Whether the account door offers the people this person keeps: without, nothing asks for them.
    'keepsContacts' => $__keepsContacts,
    // Who to let in, said where somebody is: the one sentence that is true of this installation.
    'trustWord' => adminTrustWord(),
]) ?>;
</script>
<?= __adminWords(['members.roster', 'members.queue', 'members.invite', 'members.contacts', 'members.propose', 'members.policy', 'members.transfer', adminTrustWord(), 'membershipAnswers', 'memberships.requests', 'memberships.proposals']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/members.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/members.js') ?>"></script>

<div class="admin-page-header">
    <h1 class="admin-page-header__title">
        <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
            <circle cx="9" cy="7" r="4"/>
            <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
            <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
        </svg>
        <?= adminEscape(__admin('members.title')) ?>
    </h1>
    <p class="admin-page-header__subtitle"><?= adminEscape(__admin('members.subtitle')) ?></p>
</div>

<!-- Which project is being worked on — restated loudly, follows the header picker -->
<div class="members-banner" role="note">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18" aria-hidden="true">
        <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
    </svg>
    <span><?= adminEscape(__admin('members.banner.managing')) ?></span>
    <strong class="members-banner__project"><?= adminEscape(qs_project_label($__project)) ?></strong>
    <?php if ($__myRole !== null): ?>
    <span class="members-banner__role-label"><?= adminEscape(__admin('members.banner.yourRole')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
    <span class="members-role-chip members-role-chip--<?= adminEscape((string)$__myRole) ?>"><?= adminEscape(__adminRole((string)$__myRole)) ?></span>
    <?php endif; ?>
</div>

<!-- The projects other than this one where a join request waits for you, each with its number and
     the way to it: the menu's count covers every project you run. Filled by members.js from
     members-badge.js's per-project numbers; hidden when none waits. -->
<div class="admin-alert admin-alert--warning members-elsewhere" id="members-elsewhere" role="status" hidden></div>

<?php if (adminMayRun('getProjectRoster')): ?>
<!-- Roster -->
<section class="admin-section" id="members-roster-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.roster.title')) ?> <span class="members-count-chip" id="members-roster-count" hidden>0</span></h2>
    <div class="admin-card">
        <div class="admin-card__body members-list" id="members-roster" role="region" aria-label="<?= adminAttr(__admin('members.roster.title')) ?>">
            <div class="admin-loading"><span class="admin-spinner"></span><span><?= adminEscape(__admin('common.loading')) ?></span></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if (adminMayRun('listMembers')): ?>
<!-- Pending queue -->
<section class="admin-section" id="members-queue-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.queue.title')) ?> <span class="members-count-chip" id="members-queue-count" hidden>0</span></h2>
    <div class="admin-card">
        <div class="admin-card__body members-list" id="members-queue">
            <div class="admin-loading"><span class="admin-spinner"></span><span><?= adminEscape(__admin('common.loading')) ?></span></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($__mayInvite): ?>
<!-- Invite -->
<section class="admin-section" id="members-invite-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.invite.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <p class="admin-hint"><?= adminEscape(__admin($__findsPeople ? 'members.invite.hint' : 'members.invite.hintId')) ?></p>
            <?php $__finder = 'invite'; require __DIR__ . '/../partials/member-finder.php'; ?>
            <div class="members-form-row">
                <div class="admin-form-group">
                    <label class="admin-label" for="invite-role"><?= adminEscape(__admin('members.invite.roleLabel')) ?></label>
                    <select id="invite-role" class="admin-input"></select>
                </div>
                <div class="admin-form-group members-form-row__note">
                    <label class="admin-label" for="invite-note"><?= adminEscape(__admin('members.invite.noteLabel')) ?></label>
                    <input type="text" id="invite-note" class="admin-input" maxlength="500">
                </div>
            </div>
            <p class="admin-hint"><?= adminEscape(__admin(adminTrustWord())) ?></p>
            <button type="button" id="btn-send-invite" class="admin-btn admin-btn--primary" disabled><?= adminEscape(__admin('members.invite.send')) ?></button>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Propose — the sponsor lane, drawn while there is a role this person may
     propose somebody for and not give directly. proposeMember caps at the
     sponsor's OWN role while inviteMember asks for one strictly below it, so a
     proposal is how somebody asks those above them to sign off on a peer. Who may
     give every role they could propose needs no such lane: their proposal would
     only ever be approved by themselves. -->
<?php if (adminMayRun('proposeMember') && array_diff($__roles['propose'], $__roles['grant']) !== []): ?>
<section class="admin-section" id="members-propose-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.propose.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <p class="admin-hint"><?= adminEscape(__admin($__mayInvite ? 'members.propose.hintInvite' : 'members.propose.hint')) ?></p>
            <?php $__finder = 'propose'; require __DIR__ . '/../partials/member-finder.php'; ?>
            <div class="members-form-row">
                <div class="admin-form-group">
                    <label class="admin-label" for="propose-role"><?= adminEscape(__admin('members.propose.roleLabel')) ?></label>
                    <select id="propose-role" class="admin-input"></select>
                </div>
                <div class="admin-form-group members-form-row__note">
                    <label class="admin-label" for="propose-note"><?= adminEscape(__admin('members.propose.noteLabel')) ?> <span>*</span></label>
                    <input type="text" id="propose-note" class="admin-input" maxlength="500">
                </div>
            </div>
            <button type="button" id="btn-send-propose" class="admin-btn admin-btn--primary" disabled><?= adminEscape(__admin('members.propose.send')) ?></button>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($__maySetPolicy): ?>
<!-- Join policy -->
<section class="admin-section" id="members-policy-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.policy.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
            <p class="admin-hint"><?= adminEscape(__admin('members.policy.hint')) ?></p>
            <p class="admin-hint"><?= adminEscape(__admin('members.policy.notVisibility')) ?></p>
            <div class="members-policy-row" id="members-policy-row">
                <span class="admin-label"><?= adminEscape(__admin('members.policy.label')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                <span class="members-policy-value" id="members-policy-value">…</span>
                <button type="button" id="btn-toggle-policy" class="admin-btn admin-btn--ghost" disabled><?= adminEscape(__admin('members.policy.toggle')) ?></button>
            </div>
            <div class="admin-alert admin-alert--warning members-policy-advisory" id="members-policy-advisory" hidden>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20" aria-hidden="true">
                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                    <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
                </svg>
                <span id="members-policy-advisory-text"></span>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if (adminMayRun('transferOwnership')): ?>
<!-- Transfer ownership -->
<section class="admin-section" id="members-transfer-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('members.transfer.title')) ?></h2>
    <div class="admin-card members-danger-zone">
        <div class="admin-card__body">
            <p class="admin-warning"><?= adminEscape(__admin('members.transfer.warn')) ?></p>
            <div class="members-form-row">
                <div class="admin-form-group">
                    <label class="admin-label" for="transfer-member"><?= adminEscape(__admin('members.transfer.memberLabel')) ?></label>
                    <select id="transfer-member" class="admin-input"></select>
                </div>
                <div class="admin-form-group">
                    <label class="admin-label" for="transfer-old-role"><?= adminEscape(__admin('members.transfer.oldRoleLabel')) ?></label>
                    <select id="transfer-old-role" class="admin-input"></select>
                </div>
            </div>
            <label class="admin-checkbox-group members-transfer-confirm">
                <input type="checkbox" id="transfer-confirm" class="admin-checkbox">
                <span class="admin-checkbox-label"><?= adminEscape(__admin('members.transfer.confirmLabel')) ?></span>
            </label>
            <button type="button" id="btn-transfer-ownership" class="admin-btn admin-btn--danger"><?= adminEscape(__admin('members.transfer.submit')) ?></button>
        </div>
    </div>
</section>
<?php endif; ?>
