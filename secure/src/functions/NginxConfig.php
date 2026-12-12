<?php
/**
 * The nginx routes of a QuickSite installation, and nothing that writes them.
 *
 * nginx reads no .htaccess, so the routing Apache finds in each namespace's own
 * .htaccess is handed to nginx as location blocks. generate_nginx_config()
 * composes that text and returns it: the one generator. No request calls it and
 * PHP writes it nowhere. The operator's setup script does (setup.sh, its nginx
 * item): run as root it installs the text in a file only root writes, outside the
 * installation, tests nginx's configuration and reloads it; run without root it
 * prints the text to paste into the server block. The account PHP runs as never
 * writes a file nginx loads as root.
 *
 * Apache users can ignore this entirely: the .htaccess files handle routing.
 */

require_once __DIR__ . '/uploadLimits.php';      // qs_nginx_client_max_body_size

/**
 * Generate nginx location block content for QuickSite routing
 *
 * Creates 7 location blocks in order of specificity:
 *   1. /prefix/admin/api/    — Admin panel AJAX helper
 *   2. /prefix/admin/self/   — The caller's own account and memberships
 *   3. /prefix/admin/state/  — The panel's own per-user state
 *   4. /prefix/management/   — Management API
 *   5. /prefix/admin/        — Admin panel
 *   6. /prefix/p/            — Project renderer (surface B, /p/<id>/)
 *   7. /prefix/              — Public root: always FREE
 *
 * ── WHY THREE BLOCKS UNDER /admin/ AND NOT ONE ───────────────────────────────
 *
 * public/admin/ holds three self-contained front controllers — api/, self/ and
 * state/ — each with its own index.php and its own .htaccess, and each one
 * answers JSON. nginx takes the LONGEST MATCHING PREFIX, so without a block of
 * its own a request for /admin/self/permissions matches `location /admin/`,
 * whose try_files deliberately omits `$uri/` and therefore falls through to the
 * PANEL front controller. AdminRouter has no page called `self` or `state`, so
 * it answers its HTML 404 page to a client parsing JSON.
 *
 * That is not theory: /admin/self/ and /admin/state/ were added after this
 * generator was written, nothing re-checked it, and on every nginx install the
 * project picker, My Account, My Memberships, the members badge and the
 * dashboard account panel were unreachable. Apache never showed it — each
 * directory's own .htaccess is picked up automatically, so no central list has
 * to be kept in step there and none was.
 *
 * ⚠ ADDING A FOURTH FRONT CONTROLLER UNDER public/admin/ MEANS ADDING A BLOCK
 * HERE. Check both directions off the filesystem — that no directory
 * shadows a panel page, and that every front-controller directory has a
 * location block — so the omission is caught here rather than on
 * somebody's nginx.
 *
 * ── WHY THE ROOT BLOCK IS FREE ───────────────────────────────────────────────
 *
 * The root belongs to the operator's own site. QuickSite serves its projects at
 * /p/ and must not squat /: a funnel here would claim every URL on a domain it
 * does not own, and it would do so quietly.
 *
 * So a built site does not belong at this root. It goes in a server block of its
 * own, with the `nginx_routes.conf` it ships. Copied here by hand it serves its
 * home page, because `index index.php` resolves the DIRECTORY, and every other URL
 * hits the hard `=404`: nginx's own grey 404, never the site's.
 *
 * ⚠ AND A `location /` OUTRANKS A SERVER-LEVEL `try_files`. A vhost that already
 * carries `try_files $uri $uri/ /index.php?$args;` at server level — which is
 * what every panel generates, because it is what every front-controller app
 * needs — does NOT rescue that case: server-level try_files runs only for a
 * request that matched no location, and `location /` matches everything. So an
 * included `location /` shadows it completely. Measured on nginx 1.24.0.
 *
 * ── WHY /p/ IS THE ONLY BLOCK WITH `^~` ──────────────────────────────────────
 *
 * Blocks 1, 2, 3 and 5 are plain prefixes, and a plain prefix LOSES to any regex
 * location in the surrounding vhost. That is safe for them because everything
 * they serve is either extensionless (a command, a panel route) or a real file
 * inside the web root — a regex block looking for it on disk finds it.
 *
 * /p/ is different, and it is the difference that matters: a project's files
 * live in secure/projects/<id>/public/, deliberately OUTSIDE the web root, so
 * PHP can apply the membership gate before a single byte is sent. Nothing under
 * /p/ can ever be found on disk. A panel-generated vhost almost always carries
 * something like
 *
 *     location ~* ^.+\.(css|js|png|…)$ { expires max; }
 *
 * and a REGEX beats a PREFIX, so every stylesheet, script and image under /p/
 * was answered by that block, which looked in the web root and 404ed — while
 * extensionless page routes, matching no regex, rendered perfectly. `^~` is what
 * takes /p/ out of that competition.
 *
 * ── AND WHY THE FALLBACK IS A NAMED LOCATION ─────────────────────────────────
 *
 * `^~` suppresses regex matching for anything it wins, INCLUDING the vhost's own
 * `location ~ \.php$` handler. So the obvious
 *
 *     location ^~ /p/ { try_files $uri $uri/ /p/index.php; }
 *
 * is a trap: the fallback re-enters location matching, lands back in this same
 * `^~` block with regex still suppressed, and `try_files $uri` now finds
 * /p/index.php ON DISK — nginx serves the engine's source as plain text. The
 * naive version looks identical to this one and discloses the whole renderer.
 *
 * A NAMED location cannot do that: nginx jumps straight to it without re-running
 * location matching, so there is no second pass to be trapped in. The operator
 * defines it once in their vhost (it needs their php-fpm upstream, which this
 * file cannot know). The nested `location ~ \.php$ { return 404; }` closes the
 * remaining hole — a DIRECT request for /p/index.php, which `^~` would otherwise
 * hand to the static file handler.
 *
 * ── WHAT THE TEXT MAY HOLD ───────────────────────────────────────────────────
 *
 * setup.sh, run as root, installs this text only when every line of it is one it
 * knows: a comment, a blank, or one of the directive lines below, for the URL
 * space and the body size it passed (its routes_text_problem()). A directive
 * written another way, or a new kind of line, is refused there: a change to the
 * directives here is a change to that check too. And the text names no folder of
 * the installation: it lands in a file every account of the server may read, and
 * the secure folder's name is the operator's to keep.
 *
 * @param string $publicFolderSpace URL prefix (e.g., 'quicksite/test' or '')
 * @param string|null $clientMaxBodySize The largest request body nginx should
 *        accept on the upload namespace, in nginx's own notation ("51m", or "0"
 *        for no limit). Null: computed from the PHP running this function,
 *        which is the right figure only when that PHP is the one that serves
 *        the site (qs_nginx_client_max_body_size()).
 * @return string Nginx configuration content
 * @throws InvalidArgumentException for a URL space or a body size that nginx's
 *         configuration could not hold as written
 */
function generate_nginx_config(string $publicFolderSpace, ?string $clientMaxBodySize = null): string {
    if (preg_match('#^[a-zA-Z0-9._/-]*$#D', $publicFolderSpace) !== 1) {
        throw new InvalidArgumentException('A URL space holds letters, digits and . _ - / only.');
    }
    $space = trim($publicFolderSpace, '/');
    foreach ($space === '' ? [] : explode('/', $space) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            throw new InvalidArgumentException('Every segment of a URL space is a folder name.');
        }
    }
    $bodySize = $clientMaxBodySize ?? qs_nginx_client_max_body_size();
    if (preg_match('/^(0|[1-9][0-9]{0,6}[kKmMgG]?)$/D', $bodySize) !== 1) {
        throw new InvalidArgumentException('A request body size is a number, or a number and k, m or g (51m).');
    }
    $prefix = $space !== '' ? '/' . $space : '';

    $config = "# ==========================================================\n";
    $config .= "# QuickSite: nginx routes\n";
    $config .= "# ==========================================================\n";
    $config .= "# Generated by QuickSite's setup script (./setup.sh, its nginx item, or\n";
    $config .= "# ./setup.sh nginx) from QuickSite's one generator. Do not edit it: setup\n";
    $config .= "# writes it again when the URL space changes, and an edit is lost.\n";
    $config .= "#\n";
    $config .= "# WHERE THIS TEXT LIVES: in a file only root writes, outside the QuickSite\n";
    $config .= "# folder (setup run as root installs it there, tests nginx's configuration\n";
    $config .= "# and reloads nginx), or pasted into the server {} block (setup run without\n";
    $config .= "# root prints it). Never in a file inside the QuickSite folder: the account\n";
    $config .= "# PHP runs as writes there, and nginx loads its configuration as root.\n";
    $config .= "#\n";
    $config .= "# THREE things go in the server {} block, all required:\n";
    $config .= "#   1. these routes: one `include` line naming this file, or the routes\n";
    $config .= "#      themselves, pasted;\n";
    $config .= "#   2. the `client_max_body_size` line of the /management/ block below,\n";
    $config .= "#      once more at server level: see the note there;\n";
    $config .= "#   3. the `@quicksite_project` named location: see the block further\n";
    $config .= "#      down. Without it every project URL answers 500.\n";
    $config .= "#\n";
    $config .= "# After a change to the server block: nginx -t && nginx -s reload\n";
    $config .= "# ==========================================================\n\n";

    // The three JSON front controllers under public/admin/ — see the function
    // docblock for why each needs its own location. They come FIRST because they
    // are the most specific paths; ordering is for the reader, since nginx picks
    // the longest matching prefix regardless of the order they appear in.
    $config .= "# Admin panel API (AJAX helper for dynamic form fields)\n";
    $config .= "location {$prefix}/admin/api/ {\n";
    $config .= "    try_files \$uri \$uri/ {$prefix}/admin/api/index.php\$is_args\$args;\n";
    $config .= "}\n\n";

    $config .= "# Admin panel account endpoint — the caller's own account and their project\n";
    $config .= "# memberships. Needs its OWN location for the same reason /admin/api/ does:\n";
    $config .= "# nginx picks the longest matching prefix, so without this block a request\n";
    $config .= "# for /admin/self/… falls into the {$prefix}/admin/ block below and is answered\n";
    $config .= "# by the panel's HTML front controller, which has no page by that name and\n";
    $config .= "# returns its 404 PAGE to a caller that is parsing JSON.\n";
    $config .= "location {$prefix}/admin/self/ {\n";
    $config .= "    try_files \$uri \$uri/ {$prefix}/admin/self/index.php\$is_args\$args;\n";
    $config .= "}\n\n";

    $config .= "# Admin panel state endpoint — the panel's own per-user state (which project\n";
    $config .= "# you have open). Same reason for its own location as the two blocks above.\n";
    $config .= "location {$prefix}/admin/state/ {\n";
    $config .= "    try_files \$uri \$uri/ {$prefix}/admin/state/index.php\$is_args\$args;\n";
    $config .= "}\n\n";

    // Management API. This is the ONLY namespace that receives file uploads
    // (uploadAsset and importProject; nothing under /admin/api/ takes a file).
    // nginx applies the limit of every location a request passes, and the
    // fallback below is an internal redirect that the server block's own
    // `location ~ \.php$` handles: this line cannot raise the limit alone, so
    // the server block carries the same one (setup prints it with the routes).
    // It stays here so that the operator may put theirs in that PHP location
    // instead: a request passes this block first.
    $config .= "# Management API (QuickSite command endpoint)\n";
    $config .= "location {$prefix}/management/ {\n";
    $config .= "    # REQUIRED for uploads, here AND in the server block. nginx's own\n";
    $config .= "    # default is 1 MB, SMALLER than what a usual PHP accepts, so without\n";
    $config .= "    # these lines nginx refuses files QuickSite says are fine, and refuses\n";
    $config .= "    # them with its own HTML 413 page BEFORE PHP runs: no JSON, no\n";
    $config .= "    # explanation. nginx applies the limit of every location a request\n";
    $config .= "    # passes, and an upload ends in the server block's PHP location: so\n";
    $config .= "    # the server block needs the same line, at server level or in that\n";
    $config .= "    # location, and setup prints it with these routes. The value is the\n";
    $config .= "    # one setup was given when it generated them. It belongs one megabyte\n";
    $config .= "    # above the post_max_size of the PHP that SERVES the site, so that PHP\n";
    $config .= "    # is always the one that refuses an oversized upload and can say why.\n";
    $config .= "    # After changing post_max_size, run setup's nginx item again and\n";
    $config .= "    # change the server block's line.\n";
    $config .= "    client_max_body_size {$bodySize};\n";
    $config .= "    try_files \$uri \$uri/ {$prefix}/management/index.php\$is_args\$args;\n";
    $config .= "}\n\n";

    // Admin panel
    $config .= "# Admin panel\n";
    $config .= "location {$prefix}/admin/ {\n";
    $config .= "    # NO \$uri/ IN THIS LIST, DELIBERATELY. The panel has a PAGE route\n";
    $config .= "    # named /admin/assets, and public/admin/ also holds a real assets/\n";
    $config .= "    # directory (the panel's own css + js). With \$uri/ present, nginx\n";
    $config .= "    # matches that DIRECTORY, finds no index inside it and answers 403 —\n";
    $config .= "    # so the asset manager is the one admin page that cannot be opened.\n";
    $config .= "    # Apache never showed this: FallbackResource does not resolve a\n";
    $config .= "    # directory the way try_files does. Real files under /admin/assets/\n";
    $config .= "    # still resolve through \$uri, and a bare /admin/ still reaches\n";
    $config .= "    # index.php through the fallback below.\n";
    $config .= "    try_files \$uri {$prefix}/admin/index.php\$is_args\$args;\n";
    $config .= "}\n\n";

    // Project renderer (surface B) — see the function docblock for why this one
    // block is `^~` and why its fallback is a NAMED location.
    $config .= "# Project renderer — every project is served at /p/<projectId>/ from its own\n";
    $config .= "# folder in QuickSite's secure folder, which is OUTSIDE the web root so the\n";
    $config .= "# membership gate runs before any byte is sent.\n";
    $config .= "#\n";
    $config .= "# `^~` is required: it stops a vhost's own `location ~* \\.(css|js|png|…)$`\n";
    $config .= "# regex from claiming these URLs and 404ing them (a regex outranks a plain\n";
    $config .= "# prefix in nginx). Page routes have no extension and were never affected,\n";
    $config .= "# which is why only styles, scripts and images went missing.\n";
    $config .= "location ^~ {$prefix}/p/ {\n";
    $config .= "    try_files \$uri \$uri/ @quicksite_project;\n";
    $config .= "\n";
    $config .= "    # `^~` also suppresses the vhost's PHP handler here, so a direct request\n";
    $config .= "    # for the entry point must be refused explicitly — otherwise nginx would\n";
    $config .= "    # serve it as a static file and hand out the engine's source.\n";
    $config .= "    location ~ \\.php\$ { return 404; }\n";
    $config .= "}\n\n";

    // The named location the operator must define. It cannot be generated: it needs
    // the deployment's own php-fpm upstream, which QuickSite has no way to know.
    $config .= "# ----------------------------------------------------------------------------\n";
    $config .= "# REQUIRED — add this to your server {} block, NOT to this text.\n";
    $config .= "# Setup generates these routes again when the URL space changes; an edit\n";
    $config .= "# here is lost, and setup would refuse to install the block.\n";
    $config .= "#\n";
    $config .= "# WHERE TO FIND THE fastcgi_pass VALUE: search your vhost for the word\n";
    $config .= "# `fastcgi_pass`. It is already there — your `location ~ \\.php$` block cannot\n";
    $config .= "# work without it. Copy that whole line. It looks like one of:\n";
    $config .= "#     fastcgi_pass unix:/run/php/php8.3-fpm.sock;\n";
    $config .= "#     fastcgi_pass 127.0.0.1:9000;\n";
    $config .= "# (127.0.0.1 is loopback — this machine talking to itself. It exposes\n";
    $config .= "# nothing; php-fpm is already listening there for your other PHP requests.)\n";
    $config .= "#\n";
    $config .= "# location @quicksite_project {\n";
    $config .= "#     include        fastcgi_params;\n";
    $config .= "#     fastcgi_param  SCRIPT_FILENAME \$document_root{$prefix}/p/index.php;\n";
    // NOT angle brackets. A `<placeholder>` pasted verbatim fails with "invalid
    // number of arguments", which is caught but says nothing about the fix — it
    // happened in testing. A single token that names the action fails the config
    // test just as loudly and reads as the instruction it is.
    $config .= "#     fastcgi_pass   COPY_THIS_FROM_YOUR_OWN_php_BLOCK;\n";
    $config .= "# }\n";
    $config .= "#\n";
    $config .= "# SCRIPT_FILENAME is HARDCODED to the entry point above, and must stay that\n";
    $config .= "# way: deriving it from \$fastcgi_script_name is what lets a request like\n";
    $config .= "# /uploads/photo.jpg/x.php execute an uploaded file. With a fixed path there\n";
    $config .= "# is no request-controlled component left, so that class cannot arise here.\n";
    $config .= "#\n";
    $config .= "# Without this block every project URL answers 500 and the error log says\n";
    $config .= "# `could not find named location \"@quicksite_project\"`.\n";
    $config .= "# ----------------------------------------------------------------------------\n\n";

    // Public root. FREE — no fallback into QuickSite: the root serves real static
    // files only (a user's own hand-made site), 404 otherwise. The renderer lives at
    // /p/ above, and that is the only place a PROJECT is served from on this install.
    $locationPath = $prefix !== '' ? "{$prefix}/" : '/';
    $config .= "# Public root — free for the user's own site (no QuickSite fallback)\n";
    $config .= "#\n";
    $config .= "# ⚠ NOT FOR A BUILT SITE. A build copied to this document root serves its\n";
    $config .= "# home page and answers every other URL with nginx's own grey 404, because\n";
    $config .= "# this block ends in `=404`. A built site goes in a server block of its own,\n";
    $config .= "# with the `nginx_routes.conf` it ships.\n";
    $config .= "location {$locationPath} {\n";
    $config .= "    try_files \$uri \$uri/ =404;\n";
    $config .= "}\n";

    return $config;
}

/**
 * The namespaces the routes above carry, as addresses under the URL space: one
 * per front controller of the public folder. The panel's routes page asks each
 * of them whether its route answers (AdminRouter, routes-check.php; the address
 * and its answer are public/init.php's); the free root block is none of them.
 *
 * ⚠ A LOCATION BLOCK ADDED TO generate_nginx_config() FOR A NEW FRONT CONTROLLER
 * GETS ITS LINE HERE, so the page checks it too.
 *
 * @return list<string>
 */
function qs_nginx_namespaces(): array
{
    return ['/management/', '/admin/', '/admin/api/', '/admin/self/', '/admin/state/', '/p/'];
}

/**
 * Is the web server serving this request nginx?
 *
 * ⚠ THE ONE READER IS THE PANEL'S ROUTES PAGE (AdminRouter): on nginx, somebody
 * who is not signed in and opens the panel's entry gets the page that checks the
 * routes from the browser, where every other server redirects to the sign-in
 * page at once. Under-claiming is the safe direction: an installation answering
 * "no" skips a check, and a missing route then shows as nginx's own 404.
 *
 * `SERVER_SOFTWARE` is set by the SAPI from the server, not by the client. On
 * the command line it is absent, and that is correct too.
 */
function qs_server_is_nginx(): bool
{
    return stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== false;
}
