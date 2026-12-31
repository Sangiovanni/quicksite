<!-- The selected element: its bar, in its own row. What its toggle opens is in element-info-details.php. At the row's end,
     while an assistant works on the site: agent-band.php. -->
<div class="preview-element-info" id="preview-element-info">
    <button type="button" class="preview-element-info__toggle" id="preview-element-info-toggle" title="<?= adminAttr(__admin('preview.toggleDetails')) ?>">
        <svg class="preview-element-info__arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="6 9 12 15 18 9"/>
        </svg>
        <span class="preview-element-info__summary" id="preview-element-info-summary">-</span>
    </button>
<?php if ($agentsKnown) { include __DIR__ . '/agent-band.php'; } ?>
</div>
