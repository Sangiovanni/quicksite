<?php
/**
 * How a form of the Members page names somebody: the people its reader keeps (a
 * list to choose in, with Forget), then the search by a whole public name; or,
 * where the installation offers no search, a field for the person's user id.
 * Included in the invitation and in the proposal, whose ids start with their name:
 * members.js (setupFindUser()) finds them by it.
 *
 * Expects $__finder ('invite' or 'propose'), $__findsPeople and $__keepsContacts:
 * whether the user interface offers the search, and the contacts' three operations.
 */
?>
<?php if ($__keepsContacts): ?>
            <!-- Contacts shortcut. Stays hidden until members.js has a list to
                 put in it — a new account has nobody, and an empty panel above
                 the search box helps no one. -->
            <div class="members-contacts" id="<?= $__finder ?>-contacts" hidden>
                <h3 class="members-contacts__title" id="<?= $__finder ?>-contacts-title"><?= adminEscape(__admin('members.contacts.title')) ?></h3>
                <p class="admin-hint"><?= adminEscape(__admin($__findsPeople ? 'members.contacts.hint' : 'members.contacts.hintId')) ?></p>
                <div class="members-find-row">
                    <div class="admin-form-group members-find-row__name">
                        <select id="<?= $__finder ?>-contacts-select" class="admin-input" aria-labelledby="<?= $__finder ?>-contacts-title"></select>
                    </div>
                    <button type="button" id="btn-<?= $__finder ?>-contact-forget" class="admin-btn admin-btn--ghost admin-action admin-action--delete" data-qs-icon="trash"
                            aria-label="<?= adminAttr(__admin('members.contacts.forgetOne')) ?>" title="<?= adminAttr(__admin('members.contacts.forgetOne')) ?>" disabled></button>
                </div>
            </div>
<?php endif; ?>
<?php if ($__findsPeople): ?>
            <div class="members-find-row">
                <div class="admin-form-group members-find-row__name">
                    <label class="admin-label" for="<?= $__finder ?>-find-name"><?= adminEscape(__admin('members.invite.nameLabel')) ?> <span>*</span></label>
                    <input type="text" id="<?= $__finder ?>-find-name" class="admin-input" autocomplete="off">
                </div>
                <button type="button" id="btn-<?= $__finder ?>-find" class="admin-btn admin-btn--ghost"><?= adminEscape(__admin('members.invite.search')) ?></button>
            </div>
<?php else: ?>
            <div class="admin-form-group">
                <label class="admin-label" for="<?= $__finder ?>-user-id"><?= adminEscape(__admin('members.invite.idLabel')) ?> <span>*</span></label>
                <input type="text" id="<?= $__finder ?>-user-id" class="admin-input" autocomplete="off" spellcheck="false" aria-describedby="<?= $__finder ?>-user-id-hint">
                <p class="admin-hint" id="<?= $__finder ?>-user-id-hint"><?= adminEscape(__admin('members.invite.idHint')) ?></p>
            </div>
<?php endif; ?>
            <div class="members-find-results" id="<?= $__finder ?>-find-results"></div>
