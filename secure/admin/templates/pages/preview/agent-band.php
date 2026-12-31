<?php
/**
 * The band that says an assistant is working on the edited site, inside the row of the selected element: that row is
 * always there, so nothing moves when the band comes or goes. A phone lays it at the bottom of the screen instead
 * (css/responsive.css).
 *
 * Empty until preview-agent-band.js has something to say. Its two texts are in the page from the start, empty: what a
 * screen reader announces is a change of a text it already knows.
 */
?>
    <div class="agent-band" id="preview-agent-band">
        <span class="agent-band__dot" id="preview-agent-band-dot" aria-hidden="true" hidden></span>
        <span class="agent-band__who" id="preview-agent-band-who" role="status"></span>
        <span class="agent-band__changed" id="preview-agent-band-changed" role="status"></span>
        <button type="button" class="agent-band__load" id="preview-agent-band-load" hidden><?= adminEscape(__admin('preview.agentBand.load')) ?></button>
    </div>
