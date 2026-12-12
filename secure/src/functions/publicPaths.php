<?php
/**
 * Install-layout removal from response bodies.
 *
 * A response that names a file is useful. A response that names
 * `C:\wamp64\www\template_vitrinne\secure\projects\p\...` also hands the caller
 * the install location, the OS, the account the server runs as and usually the
 * web root. The fatal handler removes it from FATALS; this removes it from
 * ordinary responses.
 *
 * THE RULE — a response never publishes the install layout, and names neither of
 * the two folders a deployment renames (setup renames the secure folder and the
 * public folder; `help` writes them `<secure>` and `<public>`, the same words on
 * every installation, and an answer writes what `help` writes):
 *   1. under the current project -> relative to the project root
 *                                   ("templates/model/json/pages/home/home.json")
 *   2. elsewhere under the secure folder -> "<secure>/logs/p/x.json"
 *   3. under the public folder -> "<public>/admin/assets/x.js"
 *   4. elsewhere under the install root -> relative to the install root ("VERSION")
 *   5. the project's folder or the install root itself -> "." — never the empty
 *      string, which reads as "missing"; the secure or the public folder itself
 *      -> its placeholder alone
 *   6. anything else (a system temp dir) is
 *      left alone. It is not the install layout, and deciding by shape alone
 *      that a leading "/" is a filesystem path would rewrite every URL the
 *      product returns — route paths, asset paths and API endpoint paths all
 *      start with "/". No response may carry such a path; one that does is a
 *      defect to fix at its source, not a value to mangle here.
 * Separators are normalised to "/" inside the rewritten token only.
 *
 * A command that writes one of these paths itself, as words and not from an
 * absolute path (`<secure>/projects/<id>`), takes the placeholder from the two
 * constants below: a name glued from SECURE_FOLDER_NAME is not a path this rule
 * can see.
 *
 * NOT gated on qs_is_development(). An exception message is diagnostics and is
 * rightly dev-gated (qs_safe_error_message); a `file` field in a 200 is part of
 * the API contract, and a contract that changes shape between development and
 * production is how environment-only bugs get made.
 *
 * Dependency-free and constant-tolerant on purpose: ApiResponse.php requires it,
 * and ApiResponse is loaded on paths where PROJECT_PATH is not defined at all
 * (global commands, a caller with zero memberships). Every constant read is
 * guarded; with no root resolvable the scrub is the identity function.
 */

if (!defined('QS_PATH_SECURE')) {
    /** What an answer writes for the secure folder, whatever the deployment named it. */
    define('QS_PATH_SECURE', '<secure>');
    /** What an answer writes for the public folder, whatever the deployment named it. */
    define('QS_PATH_PUBLIC', '<public>');
    /** The bytes that cannot be inside a path: where a path written in a sentence ends. */
    define('QS_PATH_TOKEN_END', " \t\r\n\"'<>|?*");
}

/**
 * The prefix table for this request: longest root first.
 *
 * `key` is separator-normalised (and case-folded on Windows) so it can be
 * matched against a likewise-folded copy of the subject. The measured leaks mix
 * separators inside ONE path —
 * `C:/wamp64/www/tv\secure\projects\p/templates/...` — because SERVER_ROOT is
 * derived from a forward-slash document root while PROJECT_PATH is glued with
 * DIRECTORY_SEPARATOR. A literal str_replace on the constant misses those.
 * Folding first is what makes the match reliable.
 *
 * Each root is in the table under the spelling it was configured with AND under
 * the one the filesystem resolves it to. Where the installation is reached
 * through a link (a `current` folder pointing at a release), a path PHP itself
 * resolved (realpath(), __DIR__, an iterator's own path) is spelled the second
 * way, and would otherwise leave absolute.
 *
 * `label` is what replaces the root: nothing for the project's folder and for
 * the install root, so what follows reads relative to whichever matched; the
 * placeholder for the secure and the public folder.
 *
 * `anchor` is the longest separator-free segment of the root, used as a cheap
 * pre-filter: a subject that does not contain it cannot contain the root, and
 * testing it costs one stripos on the raw string with no allocation — which is
 * what keeps this off the hot path when a large payload has no path in it.
 */
function qs_public_path_roots(): array
{
    // Memoised, but keyed on PROJECT_PATH rather than "have I run yet". A
    // dispatcher can build an ApiResponse BEFORE qs_load_project_context()
    // defines PROJECT_PATH — an auth refusal, an invalid project id — and a
    // plain `if ($cache !== null)` would then pin a project-less table for the
    // rest of the process. That is not a disclosure (the install root is still
    // stripped; a project's path merely reads from the secure folder instead of
    // project-relative) but it is a wrong answer that would only ever show up
    // on one request shape, which is the hardest kind to find later.
    static $cache = null;
    static $cachedProject = null;
    $project = defined('PROJECT_PATH') ? (string)PROJECT_PATH : '';
    if ($cache !== null && $cachedProject === $project) {
        return $cache;
    }
    $cachedProject = $project;
    $labels = [
        'PROJECT_PATH'       => '',
        'SECURE_FOLDER_PATH' => QS_PATH_SECURE,
        'PUBLIC_FOLDER_ROOT' => QS_PATH_PUBLIC,
        'SERVER_ROOT'        => '',
    ];
    $roots = [];
    foreach ($labels as $const => $label) {
        if (!defined($const)) {
            continue;
        }
        $configured = (string)constant($const);
        $resolved = $configured !== '' ? @realpath($configured) : false;
        foreach ([$configured, is_string($resolved) ? $resolved : ''] as $spelling) {
            $key = rtrim(str_replace('\\', '/', $spelling), '/');
            if (DIRECTORY_SEPARATOR === '\\') {
                $key = strtolower($key);
            }
            if ($key === '' || isset($roots[$key])) {
                continue;
            }
            // A drive letter ("c:") is not usable as an anchor — it is two bytes and
            // appears in unrelated text — so segments ending in ':' are dropped.
            $segments = array_values(array_filter(
                explode('/', $key),
                static function ($s) { return $s !== '' && substr($s, -1) !== ':'; }
            ));
            usort($segments, static function ($a, $b) { return strlen($b) <=> strlen($a); });
            $roots[$key] = [
                'key'    => $key,
                'len'    => strlen($key),
                'anchor' => $segments[0] ?? '',
                'label'  => $label,
                'fit'    => $label !== '' ? 'any' : ($const === 'PROJECT_PATH' ? 'folder' : 'name'),
            ];
        }
    }
    // Longest first: the project root must win over the secure folder that
    // contains it, and that one over the install root, which each does at equal
    // offsets by being tested first.
    $cache = array_values($roots);
    usort($cache, static function (array $a, array $b): int { return $b['len'] <=> $a['len']; });
    return $cache;
}

/**
 * Does a root found in a string end where its folder's name ends?
 *
 * A root's text is also the start of its neighbours' paths: `…/projects/test` of
 * `…/projects/test2/config.php`, `/srv/site` of `/srv/site-old/x`. Each root says
 * how much it claims (`fit`), so that the doubt never leaves a path absolute:
 *
 *   folder  the project's folder: only when a separator follows, or the path ends
 *           there. Anything else is another folder's path, which the secure
 *           folder's rule, tried next at the same place, still rewrites.
 *   name    the install root: unless a character a folder's name is written with
 *           follows (a letter, a digit, `_`, `-`). `/srv/site.` ending a sentence
 *           is the root; `/srv/site-old/x` is a folder outside the installation,
 *           which this rule leaves alone as it does any other.
 *   any     the secure and the public folder: always. A neighbour named after
 *           one of them (`secure.bak`) would print the folder's real name if its
 *           path were left to the install root's rule, so any path that starts
 *           with theirs has that start replaced.
 *
 * @param string $s   the string the root was found in
 * @param int    $end the offset just past the root
 * @param string $fit folder, name or any
 */
function qs_path_root_fits(string $s, int $end, string $fit): bool
{
    if ($fit === 'any' || $end >= strlen($s)) {
        return true;
    }
    $next = $s[$end];
    if ($fit === 'folder') {
        return $next === '/' || $next === '\\' || strpos(QS_PATH_TOKEN_END, $next) !== false;
    }
    return !(ctype_alnum($next) || $next === '_' || $next === '-' || ord($next) >= 0x80);
}

/**
 * Rewrite every install-root occurrence inside one string.
 *
 * Occurrences are located with strpos on a folded copy — same byte length, so
 * offsets carry over — and only the matched path TOKEN is walked byte by byte.
 * A string with no root in it is returned identical and untouched, which is what
 * keeps this off page content, CSS and translations.
 */
function qs_scrub_path_string(string $s): string
{
    if ($s === '') {
        return $s;
    }
    $roots = qs_public_path_roots();
    if ($roots === []) {
        return $s;
    }

    // Pre-filter on the RAW string: no allocation, no normalisation.
    $possible = false;
    foreach ($roots as $r) {
        if ($r['anchor'] === '' || stripos($s, $r['anchor']) !== false) { $possible = true; break; }
    }
    if (!$possible) {
        return $s;
    }

    $probe = str_replace('\\', '/', $s);
    if (DIRECTORY_SEPARATOR === '\\') {
        $probe = strtolower($probe);
    }
    $any = false;
    foreach ($roots as $r) {
        if (strpos($probe, $r['key']) !== false) { $any = true; break; }
    }
    if (!$any) {
        return $s;
    }

    $n   = strlen($s);
    $out = '';
    $pos = 0;
    while ($pos < $n) {
        // The earliest root in what is left that ends where its folder's name
        // does (qs_path_root_fits()); at one place, the longest such.
        $best   = null;
        $bestAt = $n;
        foreach ($roots as $r) {                       // longest first
            $at = strpos($probe, $r['key'], $pos);
            while ($at !== false && !qs_path_root_fits($s, $at + $r['len'], $r['fit'])) {
                $at = strpos($probe, $r['key'], $at + 1);
            }
            if ($at !== false && $at < $bestAt) { $bestAt = $at; $best = $r; }
        }
        if ($best === null) {
            $out .= substr($s, $pos);
            break;
        }
        $out .= substr($s, $pos, $bestAt - $pos);
        $i = $bestAt + $best['len'];
        $separated = $i < $n && ($s[$i] === '/' || $s[$i] === '\\');
        while ($i < $n && ($s[$i] === '/' || $s[$i] === '\\')) { $i++; }

        // The rest of the path token, separators normalised. Stops at the first
        // byte that cannot be inside a path, so a path embedded in a sentence
        // ("Failed to copy file: <path>") keeps its sentence.
        $tail = '';
        while ($i < $n && strpos(QS_PATH_TOKEN_END, $s[$i]) === false) {
            $tail .= $s[$i] === '\\' ? '/' : $s[$i];
            $i++;
        }
        if ($best['label'] === '') {
            // Relative to the project's folder, or to the install root.
            $out .= $tail === '' ? '.' : $tail;
        } else {
            // The placeholder, then what follows as it was joined: `<secure>/logs`,
            // and `<secure>.bak` for a neighbour named after the folder.
            $out .= $best['label'] . ($tail !== '' && $separated ? '/' : '') . $tail;
        }
        $pos  = $i;
    }
    return $out;
}

/**
 * Recursively rewrite every string in a response payload.
 *
 * Keys as well as values: a payload keyed BY path (a per-file map) would
 * otherwise publish in its keys what it no longer publishes in its values. A key
 * that is a path necessarily contains a separator, so the cheap byte test in
 * front of the key scrub cannot miss one.
 *
 * Shaped for the size of what it walks. Response payloads are the largest
 * structures the engine handles — the biggest real page in this install is
 * 530 KB across 6,480 nodes — so the walk returns the ORIGINAL array whenever
 * nothing changed (PHP compares identical zend_arrays in O(1), so an untouched
 * subtree costs nothing to propagate) and materialises a replacement only from
 * the first changed element onward. A by-reference in-place walker measured
 * 3.4 ms on that payload against 1.8 ms for this one, because taking a
 * reference into an array defeats copy-on-write for every node it touches.
 */
function qs_scrub_paths($value)
{
    $roots = qs_public_path_roots();
    if ($roots === []) {
        return $value;
    }
    // Resolved ONCE here and carried down, rather than memoised in a static
    // inside the recursion: a static would outlive the roots table it was built
    // from, which is the staleness qs_public_path_roots() just stopped having.
    // Re-deriving it per node instead would cost 6,480 calls on a large page.
    return qs_scrub_paths_walk($value, array_column($roots, 'anchor'));
}

/** The recursion. `$anchors` is the hoisted pre-filter; see qs_scrub_paths. */
function qs_scrub_paths_walk($value, array $anchors)
{
    if (is_string($value)) {
        return qs_scrub_path_string($value);
    }
    if (!is_array($value)) {
        return $value;
    }

    $out = null;
    foreach ($value as $k => $v) {
        $nk = $k;
        $nv = $v;
        if (is_string($v)) {
            // Pre-filter inlined: at 6,480 nodes the per-node CALL is the cost,
            // not the work inside it.
            foreach ($anchors as $a) {
                if ($a === '' || stripos($v, $a) !== false) { $nv = qs_scrub_path_string($v); break; }
            }
        } elseif (is_array($v)) {
            $nv = qs_scrub_paths_walk($v, $anchors);
        }
        if (is_string($k) && (strpos($k, '/') !== false || strpos($k, '\\') !== false)) {
            $nk = qs_scrub_path_string($k);
        }

        if ($out !== null) {
            $out[$nk] = $nv;
        } elseif ($nk !== $k || $nv !== $v) {
            $out = [];
            foreach ($value as $ok => $ov) {
                if ($ok === $k) { break; }
                $out[$ok] = $ov;
            }
            $out[$nk] = $nv;
        }
    }
    return $out ?? $value;
}
