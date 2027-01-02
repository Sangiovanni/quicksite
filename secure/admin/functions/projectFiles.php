<?php
/**
 * projectFiles.php — the panel's reader: a file of a project's public/ that the panel's own documents draw, answered at
 * an address of the panel.
 *
 *     <URL space>/admin/files/<project id>/<path in public/>.file
 *
 * The Media page, the editor's pickers and snippet preview, the Workflows tool's starred pictures and the Social previews'
 * cards show a project's pictures, fonts, sounds, videos and stylesheet. They ask for them here and never at
 * `/p/<id>/`, where the project's PAGES are: what the panel draws is asked of the panel, whatever answers for the pages.
 * One script writes these addresses, js/core/project-file.js, from the base the router gives it
 * (AdminRouter::projectFileBase()).
 *
 * WHO MAY READ is the gate's answer (qs_surface_b_gate()), asked and never written again here: the people the project
 * belongs to. Everybody else, and every address this reader does not answer, gets the gate's own 404, the same bytes and
 * the same headers whichever the reason: never the sign-in page, which nothing that draws a
 * picture could show.
 *
 * WHAT IT ANSWERS is the list below and nothing else. These files share the panel's origin, so a kind a browser could
 * run has no place in it, and it is fixed here: an installation's import policy says what may ENTER a project, and may
 * be wider. A kind added to the sender's table (qs_sb_send_file()) is not answered here until this list names it.
 *
 * WHY THE ADDRESS ENDS IN `.file`. A web server's block often answers the files of a site itself, by the extension the
 * address ends in, and looks for them on the disk of its web root, where no project's file is. On nginx such a block
 * wins over the route of `/admin/`. An address ending in `.file` is none of those extensions, so it reaches PHP on every
 * server with the routes QuickSite has. The ending may be left out: a stylesheet names its own pictures and fonts by a
 * path relative to itself, which resolves here without it.
 */

/** The segment after /admin/ whose addresses are the reader's, every one of them. No page of the panel has this name. */
const QS_PANEL_FILES = 'files';

/** What an address of the reader ends with, after the file's own name (js/core/project-file.js writes it: END). */
const QS_PANEL_FILE_END = '.file';

/** The kinds the reader answers, by extension: none of them runs in a browser (every answer is sandboxed, an SVG as the rest). */
const QS_PANEL_FILE_KINDS = [
    // pictures
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'avif', 'bmp',
    // fonts
    'woff', 'woff2', 'ttf', 'otf', 'eot',
    // sounds and videos
    'mp3', 'wav', 'ogg', 'mp4', 'webm', 'ogv',
    // stylesheets
    'css',
];

/**
 * Answer the request when its address is the reader's, and stop; return when it is not.
 *
 * Called by the panel's entry before its router is made and before a project is bound: a page of Media asks for sixty
 * pictures at once, and nothing of the panel is needed to send one.
 */
function qs_panel_file_maybe_answer(): void
{
    require_once SECURE_FOLDER_PATH . '/src/functions/String.php';          // removePrefix(), which the next one calls
    require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php'; // qs_path_without_base()
    $path  = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $parts = is_string($path) ? explode('/', qs_path_without_base($path)) : [];
    if (($parts[0] ?? '') !== 'admin' || ($parts[1] ?? '') !== QS_PANEL_FILES) {
        return;
    }

    require_once SECURE_FOLDER_PATH . '/src/functions/surfaceB.php';
    $id   = rawurldecode($parts[2] ?? '');
    $file = in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        ? qs_panel_file_find($id, implode('/', array_slice($parts, 3)))
        : null;
    if ($file === null) {
        qs_sb_deny(404, 'This site is not available.');
    }

    // Only a document of the panel's own origin draws it.
    header('Cross-Origin-Resource-Policy: same-origin');
    // Its name without the address's ending, for a person who saves it from the page.
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode(basename($file)));
    qs_sb_send_file($file, true);
}

/**
 * The file an address names, or null: the gate first, then the passthrough's own resolver, then the kind of the file FOUND
 * (a link's target is judged by its own name, never by the link's).
 *
 * @param string $id      The project the address names, whatever it holds: the gate takes any.
 * @param string $subpath The rest of the address as it came, still encoded.
 */
function qs_panel_file_find(string $id, string $subpath): ?string
{
    // ⚠ Nothing is asked of the disk before the gate: a project somebody may not read answers as one that does not exist.
    if (qs_surface_b_gate($id, SECURE_FOLDER_PATH) !== null) {
        return null;
    }
    if (str_ends_with($subpath, QS_PANEL_FILE_END)) {
        $subpath = substr($subpath, 0, -strlen(QS_PANEL_FILE_END));
    }
    qs_project_door($id);
    $file = qs_surface_b_resolve_static(SECURE_FOLDER_PATH . '/projects/' . $id . '/public', $subpath)['file'] ?? null;
    if ($file === null || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), QS_PANEL_FILE_KINDS, true)) {
        return null;
    }
    return $file;
}
