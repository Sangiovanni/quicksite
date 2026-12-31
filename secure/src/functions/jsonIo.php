<?php
/**
 * How a file of a project is written: whole, by one function, and JSON on top of it.
 *
 * Whoever reads a project's file takes no lock: a page served, a command that reads,
 * a build. So a file is never written where it stands, which shows half of it to
 * whoever reads at that moment: the new text goes to a file nobody knows, which then
 * takes the old one's name (qs_write_file_whole()). Two commands that change the same
 * file are ordered by the project's lock (projectLock.php), not here.
 *
 * WHY THE FILE STANDS ALONE. Three files that run on every served page
 * (resolverCache, IframeSandbox and the API registry) need the JSON functions, and a
 * production build carries the runtime that serves its pages and nothing else.
 * Requiring the whole of utilsManagement.php for them would drag the authoring
 * surface into every deployed site. utilsManagement.php requires this file, so there
 * is exactly one definition of each.
 */

/**
 * A project's own folder for what is being written, at its top. It is there for the
 * moment of a write: what a process killed in the middle leaves is in no folder that a
 * page, a listing, a build, an export or a backup reads, and what walks a project whole
 * leaves it out by its name (QS_PROJECT_WRITE_SIDECARS, FileSystem.php).
 */
const QS_WRITING_FOLDER = '.writing';

/** Seconds a rename Windows refuses, the file being read by somebody, is tried again for. */
const QS_RENAME_WAIT = 1.0;

/**
 * Replace a file, or make it, whole: a reader meets the old text or the new one, never
 * a part of either. What a request changes in a project is written by this function, or
 * by one that ends here.
 *
 * A file closed to PHP's account is left as it is and the answer is false, although its
 * folder would let another one take its place. A link standing at the file's name is
 * replaced, never written through. The file keeps its mode.
 *
 * @param bool $sync have it on the disk before it takes the old one's name, so that a
 *                   power cut leaves one of the two; left out for a file that is made
 *                   again from others
 */
function qs_write_file_whole(string $path, string $content, bool $sync = true): bool
{
    clearstatcache(true, $path);
    if (is_file($path) && !is_link($path) && !is_writable($path)) {
        return false;
    }
    return qs_replace_file($path, $content, null, $sync);
}

/**
 * The replacement itself, in two steps: the text goes to a file of a name drawn at
 * random, then a rename puts it in the old one's place. The name is new each time, so
 * two that write at once, a page served making its scripts again beside a command,
 * never share one; and it is made anew or refused, so nothing standing there is
 * written through.
 *
 * Windows refuses the rename while somebody reads the old file, most often for a few
 * milliseconds: it is tried again for QS_RENAME_WAIT. Refused to the end, the file is
 * written where it stands, and PHP's error log says so.
 *
 * $mode: the permissions the file must have whatever the old one's are, for a file of
 * secrets (projectKeyFiles.php). Left out, the new file keeps the old one's.
 */
function qs_replace_file(string $path, #[\SensitiveParameter] string $content, ?int $mode = null, bool $sync = true): bool
{
    clearstatcache(true, $path);
    if (!is_dir(dirname($path))) {
        return false;
    }
    $windows = PHP_OS_FAMILY === 'Windows';
    // The permissions the new file takes before its text: nobody reads it who could not read the old one. Not on
    // Windows, where the one permission is read-only, and a rename over such a file is refused.
    $mode = $windows ? false : $mode ?? (is_link($path) ? false : @fileperms($path));
    $folder = qs_writing_folder($path);
    $handle = $folder === null ? false : qs_writing_file($folder, $tmp);
    if ($handle === null) {
        return false;
    }
    if ($handle === false) {
        $folder = null;
        $handle = @fopen($tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp', 'xb');
    }
    $whole = false;
    if ($handle !== false) {
        if ($mode !== false) {
            @chmod($tmp, $mode & 07777);
        }
        $whole = @fwrite($handle, $content) === strlen($content) && @fflush($handle);
        if ($sync) {
            // A file system that cannot do it still renames whole for readers.
            @fsync($handle);
        }
        fclose($handle);
    }
    if ($whole) {
        $until = hrtime(true) + (int) (QS_RENAME_WAIT * 1e9);
        while (!($renamed = @rename($tmp, $path)) && $windows && (!file_exists($path) || is_writable($path)) && hrtime(true) < $until) {
            usleep(random_int(100, 1500));
            clearstatcache(true, $path);
        }
        if (!$renamed) {
            $why = (string) (error_get_last()['message'] ?? '');
            $why = ($at = strrpos($why, '): ')) !== false ? substr($why, $at + 3) : 'refused';
            @unlink($tmp);
            $whole = qs_write_in_place($path, $content);
            error_log('qs_replace_file: ' . basename(dirname($path)) . '/' . basename($path) . ' could not be replaced by a rename ('
                . $why . '): written in place' . ($whole ? '' : ', and that write failed too'));
        }
    } elseif ($handle !== false) {
        @unlink($tmp);
    }
    if ($folder !== null) {
        qs_writing_folder_leave($folder);
    }
    clearstatcache(true, $path);
    return $whole;
}

/**
 * Write a file where it stands, when it can't be replaced: true only when the text is on the disk, whole.
 *
 * Shortened first: while somebody is being sent the old text, Windows refuses that, and the new text would be written
 * over the beginning of a longer one, whose end would stay. Refused, nothing is written and the old text is left whole.
 */
function qs_write_in_place(string $path, #[\SensitiveParameter] string $content): bool
{
    $handle = is_link($path) ? false : @fopen($path, 'cb');
    if ($handle === false) {
        return false;
    }
    $whole = flock($handle, LOCK_EX)
        && ((fstat($handle)['size'] ?? 0) <= strlen($content) || @ftruncate($handle, strlen($content)))
        && @fwrite($handle, $content) === strlen($content) && @fflush($handle);
    fclose($handle);
    return $whole;
}

/**
 * Make a file that isn't there, and leave one that is: for the empty file a read makes
 * where a project has none. A read holds no lock, and one that replaced the file would
 * put the empty one over what a command has just saved.
 *
 * Its text is written first, elsewhere, then the file takes its name whole, by a second
 * name of the same file, which is refused where one stands already. On a disk that
 * knows no second name it is made where it stands, empty for an instant.
 */
function qs_make_file(string $path, string $content): bool
{
    $folder = qs_writing_folder($path);
    $handle = $folder === null ? false : qs_writing_file($folder, $tmp);
    if ($handle === null) {
        return false;
    }
    if ($handle !== false) {
        $made = @fwrite($handle, $content) === strlen($content) && @fflush($handle);
        fclose($handle);
        $made = $made && @link($tmp, $path);
        @unlink($tmp);
        qs_writing_folder_leave($folder);
        clearstatcache(true, $path);
        if ($made || is_file($path)) {
            return true;
        }
    }
    $handle = @fopen($path, 'xb');
    if ($handle === false) {
        clearstatcache(true, $path);
        return is_file($path);
    }
    $whole = @fwrite($handle, $content) === strlen($content);
    fclose($handle);
    return $whole;
}

/** Where a file is written before it takes its place: its project's QS_WRITING_FOLDER, or null for a file of no project, which is written beside itself. */
function qs_writing_folder(string $path): ?string
{
    $projects = str_replace('\\', '/', defined('SECURE_FOLDER_PATH') ? SECURE_FOLDER_PATH : '') . '/projects/';
    $path = str_replace('\\', '/', $path);
    $end = str_starts_with($path, $projects) ? strpos($path, '/', strlen($projects)) : false;
    return $end === false ? null : substr($path, 0, $end) . '/' . QS_WRITING_FOLDER;
}

/**
 * A new file in that folder, open and empty, its path in $tmp; false when none can be
 * made. The folder is made first, and again when another writer, leaving it empty,
 * takes it away in between; never in the place of a project that is gone.
 *
 * Null when something else stands at the folder's name, a link or a file: it is never
 * followed nor taken away, nothing is written, and PHP's error log says so. No request
 * can put one there.
 *
 * @return resource|false|null
 */
function qs_writing_file(string $folder, ?string &$tmp): mixed
{
    for ($try = 0; $try < 20; $try++) {
        $made = @mkdir($folder, 0700);
        // PHP keeps where a path leads for two minutes, and opens a file there: a link that stood here a moment ago
        // would still be followed, or a folder answered for the link in its place. All of it is dropped.
        clearstatcache(true);
        if (!$made) {
            $real = realpath($folder);
            if (is_link($folder) || is_file($folder) || ($real !== false && $real !== realpath(dirname($folder)) . DIRECTORY_SEPARATOR . QS_WRITING_FOLDER)) {
                error_log('qs_replace_file: ' . basename(dirname($folder)) . '/' . QS_WRITING_FOLDER . ' is a link or a file, so nothing is written in this project: remove it.');
                return null;
            }
        }
        $tmp = $folder . '/' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($tmp, 'xb');
        if ($handle !== false) {
            return $handle;
        }
        if (!is_dir(dirname($folder))) {
            return false;
        }
        usleep(500);
    }
    return false;
}

/** The folder goes with the last file in it; what a writer killed over an hour ago left there goes too. */
function qs_writing_folder_leave(string $folder): void
{
    if (@rmdir($folder)) {
        return;
    }
    foreach (@scandir($folder) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && (int) @filemtime("$folder/$name") < time() - 3600) {
            @unlink("$folder/$name");
        }
    }
    @rmdir($folder);
}

/**
 * Read the bytes of a project's JSON file, false when it is absent.
 *
 * On Windows, while a file is replaced, its name can lead nowhere for some milliseconds:
 * nobody finds it, nor opens it. So it is opened without a look first, and tried again,
 * a millisecond apart, while it is there and does not open, ten times, or while it is
 * not there and a write is under way in its project (QS_WRITING_FOLDER stands). A request
 * waits a tenth of a second at most for files that are absent after all, however many it
 * looks for; with no write under way one costs no wait.
 */
function qs_project_json_read(string $path): string|false
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return is_file($path) ? @file_get_contents($path) : false;
    }

    static $left = 100_000_000; // nanoseconds
    $bytes = @file_get_contents($path);
    $start = hrtime(true);
    $waited = 0;
    for ($busy = 10; $bytes === false;) {
        clearstatcache();
        if (is_file($path)) {
            if ($busy-- === 0) {
                break;
            }
        } elseif (!is_dir((string) qs_writing_folder($path)) || $waited >= $left) {
            // The write may have ended between the two looks: the file is then there.
            $bytes = @file_get_contents($path);
            $left -= $bytes === false ? $waited : 0;
            return $bytes;
        }
        usleep(1000);
        $bytes = @file_get_contents($path);
        $waited = hrtime(true) - $start;
    }
    return $bytes;
}

/**
 * Encode $data as JSON and write it whole to $path, refusing to write at all when the
 * encode fails: THE one place in the tree that pairs json_encode with a project's file.
 *
 * Why this exists: json_encode() returns FALSE on malformed
 * UTF-8 (and on depth > 512), and file_put_contents($path, false) writes the empty
 * string and returns int(0). Since 0 !== false, every `if (file_put_contents(...)
 * === false)` guard in the tree PASSES — so the command answers 200 while the
 * document on disk has been truncated to zero bytes. Malformed UTF-8 reaches the
 * writers through the query string (TrimParametersManagement merges $_GET raw, and
 * PHP does not UTF-8-validate query bytes; a JSON body cannot carry it because
 * json_decode refuses malformed UTF-8).
 *
 * The contract, in order:
 *   1. encode; on failure log and return false WITHOUT touching $path — the
 *      existing file is left byte-for-byte unchanged, which is the whole point
 *   2. otherwise write, and report whether the write itself succeeded
 *
 * It is one helper rather than a guard at every writer, so that no writer can
 * skip the encode check and truncate its file.
 *
 * @param string $path      target file
 * @param mixed  $data      value to encode
 * @param int    $jsonFlags json_encode flags (pass the site's existing flags verbatim)
 * @param string $trailer   appended after the JSON — only for the handful of sites
 *                          that deliberately end the file with "\n"
 * @return bool true only when the encode succeeded AND the bytes were written
 */
if (!function_exists('qs_json_write')) {
function qs_json_write(string $path, $data, int $jsonFlags = 0, string $trailer = ''): bool
{
    $json = qs_json_file_bytes($data, $jsonFlags, $trailer);
    if ($json === null) {
        error_log('qs_json_write: refusing to write ' . $path
            . ' — json_encode failed (' . json_last_error_msg() . '); file left unchanged');
        return false;
    }
    // Its warnings are suppressed and reported through error_log instead: a raw one
    // carries an absolute path and, with display_errors on, prints it into the
    // response body (path disclosure).
    if (!qs_write_file_whole($path, $json)) {
        error_log('qs_json_write: write failed for ' . $path);
        return false;
    }
    return true;
}
}

/**
 * The exact bytes qs_json_write() writes for these arguments, or null when the
 * value cannot be encoded. The one encoding both share, so what a command
 * measures is what it then writes.
 */
if (!function_exists('qs_json_file_bytes')) {
function qs_json_file_bytes($data, int $jsonFlags = 0, string $trailer = ''): ?string
{
    $json = json_encode($data, $jsonFlags);
    return $json === false ? null : $json . $trailer;
}
}

/**
 * How many bytes qs_json_write() would write for these arguments — what a command
 * hands the size check (qs_small_write_refusal) before it writes. 0 when the value
 * cannot be encoded: the write that follows refuses it and leaves the file as it is.
 */
if (!function_exists('qs_json_size')) {
function qs_json_size($data, int $jsonFlags = 0, string $trailer = ''): int
{
    $json = qs_json_file_bytes($data, $jsonFlags, $trailer);
    return $json === null ? 0 : strlen($json);
}
}
