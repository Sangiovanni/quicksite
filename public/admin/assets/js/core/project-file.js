/**
 * project-file.js — the address the panel draws a file of the edited project from: a picture, a font, a sound, a video or
 * the stylesheet of its public/.
 *
 * THE ONE PLACE a script of the panel makes such an address. It is the panel's own reader (projectFiles.php), under
 * /admin/, never the address the project's pages are at (`/p/<id>/`). Every script that shows a file of the project asks
 * here; none puts one together.
 */
window.QSProjectFile = (function () {
    'use strict';

    /** What the reader's addresses end with, so that no server's own rule for files takes them (QS_PANEL_FILE_END). */
    const END = '.file';

    /**
     * One segment of a path, encoded once. The five characters encodeURIComponent() leaves alone though an address may
     * have them encoded are encoded too: an apostrophe or a parenthesis would end a stylesheet's `url()`.
     */
    function segment(name) {
        return encodeURIComponent(name).replace(/[!'()*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
    }

    /**
     * @param {string} path a path in the project's public/ as it is on the disk, never encoded, with or without a slash
     *                      before it: `assets/images/a.png`, `style/style.css`
     * @returns {string} its address, or '' while no project is edited
     */
    function url(path) {
        const base = (window.QUICKSITE_CONFIG || {}).projectFileBase || '';
        if (!base) return '';
        return base + '/' + String(path).split('/').filter(name => name !== '').map(segment).join('/') + END;
    }

    return { url: url };
})();
