<?php
/**
 * The Dashboard's New Project dialog: its static parts, for js/pages/new-project.js, which shows it in the panel's one modal
 * (QuickSiteUtils.openModal) and fills what changes.
 *
 * It is one box whose pages take each other's place, each with its own foot: `data-page` names the page a part belongs to, and
 * the script shows one page at a time. The pages:
 *
 *   start       the name, the main language, the sites to start from as cards, the two boxes
 *   preview     a template's built preview, in large
 *   details     for a template: another language, the dark theme, the facts it asks for
 *   run         the site being made
 *   stopped     a run that stopped: why, and the three ways on
 *   delete      the question before the project just made is deleted
 *   unanswered  no answer came to the creation: what the list of projects says
 *   unswitched  the project is ready and the panel did not switch to it
 *
 * The form holds every page and every foot, so Enter in a field presses the page's main button. Hidden here until it opens;
 * its × at the top right.
 */
?>
<div id="new-project" class="admin-modal__content new-project" role="dialog" aria-modal="true" aria-labelledby="new-project-title"
     data-editor-url="<?= adminAttr($router->url('preview')) ?>" hidden>
    <div class="admin-modal__header">
        <h3 class="admin-modal__title" id="new-project-title"><?= adminEscape(__admin('dashboard.projects.createTitle')) ?></h3>
        <button type="button" id="new-project-close" class="admin-modal__close" data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    <form id="new-project-form" novalidate autocomplete="off">
        <div class="admin-modal__body new-project__body">

            <div class="new-project__page" data-page="start">
                <div class="new-project__fields">
                    <div class="admin-form-group">
                        <label class="admin-label" for="new-project-name"><?= adminEscape(__admin('dashboard.projects.nameLabel')) ?></label>
                        <input type="text" id="new-project-name" class="admin-input" maxlength="60" aria-describedby="new-project-name-error">
                        <p class="new-project__error" id="new-project-name-error" role="alert" hidden></p>
                    </div>
                    <div class="admin-form-group">
                        <label class="admin-label" for="new-project-language"><?= adminEscape(__admin('dashboard.newProject.mainLanguage')) ?></label>
                        <select id="new-project-language" class="admin-select"></select>
                        <p class="new-project__error" id="new-project-language-error" role="alert" hidden></p>
                    </div>
                </div>
                <!-- For somebody in no project: the shortcut to the preview of QuickSite's own site, once the list has come. -->
                <p class="new-project__own" id="new-project-own" hidden>
                    <span><?= adminEscape(__admin('dashboard.newProject.ownSite')) ?></span>
                    <button type="button" id="new-project-own-preview" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.ownSitePreview')) ?></button>
                </p>
                <!-- The name of the card chosen stays in view over the cards, which scroll under it. -->
                <div class="new-project__pick">
                    <span class="admin-label" id="new-project-pick-label"><?= adminEscape(__admin('dashboard.newProject.pick')) ?></span>
                    <span class="new-project__picked" id="new-project-picked"></span>
                </div>
                <div class="new-project__cards" id="new-project-cards" role="radiogroup" aria-labelledby="new-project-pick-label"></div>
                <div class="new-project__list" id="new-project-loading" role="status" hidden>
                    <span class="admin-spinner"></span>
                    <span><?= adminEscape(__admin('dashboard.newProject.loading')) ?></span>
                </div>
                <div class="new-project__list" id="new-project-failed" role="alert" hidden>
                    <span id="new-project-failed-text"></span>
                    <button type="button" id="new-project-retry" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.retry')) ?></button>
                </div>
                <div class="new-project__boxes">
                    <label class="admin-checkbox">
                        <input type="checkbox" id="new-project-switch" checked>
                        <span><?= adminEscape(__admin('dashboard.projects.activateAfterCreate')) ?></span>
                    </label>
                    <label class="admin-checkbox" id="new-project-editor-box">
                        <input type="checkbox" id="new-project-editor" checked>
                        <span><?= adminEscape(__admin('dashboard.newProject.openEditor')) ?></span>
                    </label>
                </div>
            </div>

            <!-- A template in large, in place of the cards: the shared picker draws its parts (QSTemplatePicker.previewInside). -->
            <div class="new-project__page new-project__page--preview" data-page="preview" hidden>
                <div class="new-project__preview-head">
                    <h4 class="new-project__heading" id="new-project-preview-title"></h4>
                </div>
                <div class="new-project__preview" id="new-project-preview"></div>
            </div>

            <div class="new-project__page" data-page="details" hidden>
                <h4 class="new-project__heading" id="new-project-details-title" tabindex="-1"></h4>
                <p class="new-project__line" id="new-project-optional"><?= adminEscape(__admin('dashboard.newProject.allOptional')) ?></p>
                <fieldset class="new-project__group" id="new-project-others">
                    <legend class="admin-label"><?= adminEscape(__admin('dashboard.newProject.anotherLanguage')) ?></legend>
                    <div class="new-project__boxes" id="new-project-others-list"></div>
                    <small class="admin-hint"><?= adminEscape(__admin('dashboard.newProject.anotherLanguageHelp')) ?></small>
                </fieldset>
                <div class="new-project__group" id="new-project-dark-box">
                    <label class="admin-checkbox">
                        <input type="checkbox" id="new-project-dark" aria-describedby="new-project-dark-help">
                        <span id="new-project-dark-label"></span>
                    </label>
                    <small class="admin-hint" id="new-project-dark-help"></small>
                </div>
                <p class="new-project__line" id="new-project-examples"></p>
                <div class="new-project__fields" id="new-project-facts"></div>
            </div>

            <div class="new-project__page" data-page="run" hidden>
                <h4 class="new-project__heading" id="new-project-run-title" tabindex="-1"></h4>
                <p class="new-project__line" id="new-project-run-part" role="status"></p>
                <progress class="new-project__bar" id="new-project-run-bar" aria-labelledby="new-project-run-title"></progress>
                <p class="new-project__line" id="new-project-run-step"></p>
                <p class="new-project__line new-project__line--quiet"><?= adminEscape(__admin('dashboard.newProject.keepOpen')) ?></p>
            </div>

            <div class="new-project__page" data-page="stopped" hidden>
                <h4 class="new-project__heading" id="new-project-stopped-title" tabindex="-1"></h4>
                <p class="new-project__line" id="new-project-stopped-done"></p>
                <p class="new-project__line" id="new-project-stopped-why"></p>
                <p class="new-project__line new-project__line--quiet" id="new-project-stopped-kept"><?= adminEscape(__admin('dashboard.newProject.kept')) ?></p>
            </div>

            <div class="new-project__page" data-page="delete" hidden>
                <h4 class="new-project__heading"><?= adminEscape(__admin('dashboard.projects.deleteTitle')) ?></h4>
                <p class="new-project__line" id="new-project-delete-question"></p>
                <p class="new-project__line new-project__line--quiet"><?= adminEscape(__admin('dashboard.newProject.deleteThen')) ?></p>
            </div>

            <div class="new-project__page" data-page="unanswered" hidden>
                <h4 class="new-project__heading" id="new-project-unanswered-title" tabindex="-1"><?= adminEscape(__admin('dashboard.newProject.unansweredTitle')) ?></h4>
                <p class="new-project__line" id="new-project-unanswered-found" role="status"></p>
            </div>

            <div class="new-project__page" data-page="unswitched" hidden>
                <h4 class="new-project__heading" id="new-project-unswitched-title" tabindex="-1"></h4>
                <p class="new-project__line"><?= adminEscape(__admin('dashboard.newProject.unswitched')) ?></p>
            </div>

            <!-- What the server refused, on whichever page it was asked. -->
            <p class="new-project__error new-project__refusal" id="new-project-refusal" role="alert" hidden></p>
        </div>

        <div class="admin-modal__footer" data-page="start">
            <button type="button" id="new-project-cancel" class="admin-btn admin-btn--ghost"><?= adminEscape(__admin('common.cancel')) ?></button>
            <button type="submit" id="new-project-go" class="admin-btn admin-btn--primary"></button>
        </div>
        <div class="admin-modal__footer" data-page="preview" hidden>
            <button type="button" id="new-project-preview-back" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('common.back')) ?></button>
        </div>
        <div class="admin-modal__footer" data-page="details" hidden>
            <button type="button" id="new-project-details-back" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('common.back')) ?></button>
            <button type="submit" id="new-project-create" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('dashboard.projects.createBtn')) ?></button>
        </div>
        <div class="admin-modal__footer" data-page="run" hidden>
            <button type="button" id="new-project-stop" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.stop')) ?></button>
        </div>
        <div class="admin-modal__footer" data-page="stopped" hidden>
            <button type="button" id="new-project-keep" class="admin-btn admin-btn--ghost"><?= adminEscape(__admin('dashboard.newProject.keep')) ?></button>
            <button type="button" id="new-project-over" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.startOver')) ?></button>
            <button type="submit" id="new-project-continue" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('dashboard.newProject.continue')) ?></button>
        </div>
        <div class="admin-modal__footer" data-page="delete" hidden>
            <button type="button" id="new-project-delete-back" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('common.back')) ?></button>
            <button type="submit" id="new-project-delete" class="admin-btn admin-btn--danger"><?= adminEscape(__admin('dashboard.projects.deleteBtn')) ?></button>
        </div>
        <div class="admin-modal__footer" data-page="unanswered" hidden>
            <button type="button" id="new-project-unanswered-back" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('common.back')) ?></button>
            <button type="button" id="new-project-look" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.lookAgain')) ?></button>
            <button type="submit" id="new-project-unanswered-go" class="admin-btn admin-btn--primary"></button>
        </div>
        <div class="admin-modal__footer" data-page="unswitched" hidden>
            <button type="button" id="new-project-stay" class="admin-btn admin-btn--outline"><?= adminEscape(__admin('dashboard.newProject.stay')) ?></button>
            <button type="submit" id="new-project-switch-again" class="admin-btn admin-btn--primary"><?= adminEscape(__admin('dashboard.newProject.switchAgain')) ?></button>
        </div>
    </form>
</div>
