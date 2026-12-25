<?php

function is_valid_relative_path(string $path, int $max_length = 255, int $max_depth = 10, bool $allow_empty = true): bool
{
    // 0. Special case: empty string is valid (represents root/current directory)
    if ($path === '') {
        return $allow_empty;
    }
    // 1. The value checked is the value the caller uses, never a normalised copy:
    //    whitespace at either end is refused, not trimmed, and a backslash or a
    //    doubled slash is refused (by D and by C's empty part), not rewritten.
    if ($path !== trim($path)) {
        return false;
    }
    
    // 2. Length Check (filesystem limit - most systems allow 255-4096 chars)
    if (strlen($path) > $max_length) {
        return false;
    }

    // 3. Depth Check (number of directory levels)
    $path_parts = explode('/', $path);
    if (count($path_parts) > $max_depth) {
        return false;
    }

    // 4. Critical Security & Format Checks
    
    // A. Check for directory traversal attempts ('../', '/../', or '..')
     if (strpos($path, '..') !== false) {
        // Log a security warning here if necessary
        return false;
    }
    
    // B. Check for absolute path indicators (leading slash)
    if (str_starts_with($path, '/')) {
        return false;
    }

    // C. Check for reserved names (Windows-specific)
    $reserved_names = ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'];

    foreach ($path_parts as $part) {
        // An empty part is a doubled, leading or trailing slash
        if ($part === '' || in_array(strtoupper($part), $reserved_names)) {
            return false;
        }
    }
    
    // D. Check for invalid characters using a regular expression
    // Only allows: letters, numbers, hyphens, underscores, dots
    // Format: segment or segment/segment/segment...
    $valid_path_regex = '/^[a-zA-Z0-9_\.\-]+([\/][a-zA-Z0-9_\.\-]+)*$/D';
    if (!preg_match($valid_path_regex, $path)) {
        return false;
    }

    // E. Check for trailing slash
    if (str_ends_with($path, '/')) {
        return false;
    }

    // If all checks pass, the path is structurally valid and safe for directory creation
    return true;
}


/**
 * Validate a PROJECT ID — the project's folder under secure/projects/, its `/p/<id>/`
 * segment and its command marker. (The free-text name a project is shown by has its
 * own rule, qs_project_name_problem().)
 *
 * A letter first, then letters, digits and hyphens, at most 50 characters. Every id
 * the engine draws passes (projectIdentity.php). No `_`: a project's browser-storage
 * names are `qsp_<id>_<key>`, so an id holding `_` could build another project's
 * name — project `x`'s key `y_k` and project `x_y`'s key `k` would be one slot. This
 * also rejects '', '.', '..', '/', '\', ':' (NTFS ADS), and any other separator or
 * device-name character, so the value can never traverse out of the projects/ jail
 * when concatenated into a path.
 *
 * Use this for every request-supplied project id before it is used to build a
 * filesystem path — the management and admin-API markers, the `/p/` surface and
 * every command that takes one. It is the single shape
 * gate for all of them. It holds no deployment state, so it runs before init.
 */
function is_valid_project_name(string $name): bool
{
    return (bool) preg_match('/^[a-zA-Z][a-zA-Z0-9-]{0,49}$/D', $name);
}

/**
 * Validate a BACKUP folder name — a single segment under a project's backups/.
 *
 * Backups are timestamp folders (Y-m-d_H-i-s), optionally 'pre-restore_'-prefixed
 * or uniqid-suffixed, so the first character is a digit — a superset of a project
 * name. Charset: start alphanumeric, then alphanumerics / dot / dash / underscore,
 * max 100 chars, and an explicit '..' reject. No separators means the value can
 * never leave the backups/ dir.
 */
function is_valid_backup_name(string $name): bool
{
    if (strpos($name, '..') !== false) {
        return false;
    }
    return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,99}$/D', $name);
}

/**
 * Do a build's public and secure folder names conflict?
 *
 * Returns a machine-readable reason, or null when the pair is safe.
 *
 * `build` advertises, in its own refusal message, that the secure folder can
 * never sit under the public one. Comparing only the FIRST PATH SEGMENT of each
 * name answers a different question: `public='.'` is a valid relative path, its
 * first segment is '.', 'secure' differs, so the pair would pass — and `.` makes
 * the public content path the build ROOT, putting the entire secure folder
 * (config.php, data/*.json, translate/*.json) under the document root of the
 * deployed site.
 *
 * Two rules, both kept:
 *   - CONTAINMENT: neither normalised path may be the other, nor an ancestor of
 *     the other. This is the rule the message always claimed, and the one that
 *     catches '.' without naming it.
 *   - SHARED ROOT: the pair may not share a first segment. Stricter than
 *     containment (app/public and app/secure contain neither) and already
 *     documented in the command's own example_invalid, so it stays.
 *
 * Normalisation only drops '.' and empty segments: '..' never reaches here
 * because is_valid_relative_path() refuses it outright.
 *
 * @param string $publicName the build's `public` name
 * @param string $secureName the build's `secure` name
 * @return string|null 'identical' | 'secure_inside_public' | 'public_inside_secure'
 *                     | 'shared_root', or null when the pair is safe
 */
function qs_build_paths_conflict(string $publicName, string $secureName): ?string
{
    $split = static function (string $name): array {
        $name = str_replace('\\', '/', trim($name));
        $out = [];
        foreach (explode('/', $name) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            $out[] = $seg;
        }
        return $out;
    };

    $public = $split($publicName);
    $secure = $split($secureName);

    if ($public === $secure) {
        return 'identical';   // covers '' vs '', '.' vs '.', 'public' vs 'public'
    }

    // Ancestor test on whole segments, so 'public' does not "contain" 'publicX'.
    $isAncestor = static function (array $ancestor, array $descendant): bool {
        if (count($ancestor) >= count($descendant)) {
            return false;
        }
        return array_slice($descendant, 0, count($ancestor)) === $ancestor;
    };

    if ($isAncestor($public, $secure)) {
        return 'secure_inside_public';   // includes public='.' -> [] , an ancestor of everything
    }
    if ($isAncestor($secure, $public)) {
        return 'public_inside_secure';
    }

    if (isset($public[0], $secure[0]) && $public[0] === $secure[0]) {
        return 'shared_root';
    }

    return null;
}

/**
 * Does $path, once canonicalised, sit inside $root?
 *
 * The jail behind every recursive copy and every static passthrough.
 * `scandir()`, `is_dir()` and RecursiveDirectoryIterator all report a reparse
 * point (an NTFS junction, a symlink) as an ordinary directory, so a walk that
 * does not canonicalise follows one straight out of the tree it thought it was
 * confined to.
 *
 * Two details that are easy to get wrong and are the reason this is one
 * function rather than three copies:
 *   - the jail carries a TRAILING SEPARATOR, so a sibling whose name merely
 *     PREFIXES the root ("/srv/wwwroot-old" vs "/srv/www") cannot satisfy it;
 *   - on Windows the comparison is case-folded, because NTFS resolves
 *     "Templates" and "templates" to one directory.
 *
 * A path that cannot be canonicalised (it does not exist) is NOT inside.
 *
 * @param string $path A real filesystem path to test
 * @param string $root The directory the path must be under
 * @return bool
 */
function qs_path_is_within(string $path, string $root): bool
{
    $real = realpath($path);
    $base = realpath($root);
    if ($real === false || $base === false) {
        return false;
    }

    $jail = rtrim($base, '/\\') . DIRECTORY_SEPARATOR;
    $hay  = $real . (is_dir($real) ? DIRECTORY_SEPARATOR : '');
    if (DIRECTORY_SEPARATOR === '\\') {
        $jail = strtolower($jail);
        $hay  = strtolower($hay);
    }

    return strncmp($hay, $jail, strlen($jail)) === 0;
}
