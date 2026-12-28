<section id="ctx-repeat" class="preview-repeat" hidden <?= qs_editor_control_attrs('select.repeat') ?>>
    <div id="ctx-repeat-list">
        <h4 class="preview-repeat__title"><?= adminEscape(__admin('preview.repeatEdit.title')) ?></h4>
        <p id="ctx-repeat-details" class="preview-repeat__details"></p>
        <p id="ctx-repeat-live" class="admin-hint preview-repeat__live" hidden></p>
        <button type="button" class="admin-btn admin-btn--outline preview-repeat__button" id="ctx-repeat-change"></button>
        <button type="button" class="admin-btn admin-btn--danger preview-repeat__button" id="ctx-repeat-remove"><?= adminEscape(__admin('preview.repeatEdit.remove')) ?></button>
    </div>
    <details id="ctx-repeat-fill" hidden>
        <summary class="preview-repeat__title"><?= adminEscape(__admin('preview.repeatEdit.fillTitle')) ?></summary>
        <p class="admin-hint"><?= adminEscape(__admin('preview.repeatEdit.fillHint')) ?></p>
        <div id="ctx-repeat-values"></div>
    </details>
</section>
