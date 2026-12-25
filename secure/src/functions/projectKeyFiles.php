<?php
/**
 * projectKeyFiles.php — the files of a project that hold secrets: their one list, and the one way each is
 * read, changed, made private and left out of a copy.
 *
 * Two kinds of secret belong to a project, each kind in a file of its own under the project's `data/`:
 * the keys its sign-in uses (`oauth-secrets.json`, oauthProviderHelpers.php) and the keys its APIs ask
 * for (`api-keys.json`, apiKeys.php). Each kind keeps two SETS: `preview`, which the project's pages use
 * on this installation, and `build`, which a build carries to the deployed site when it was asked to.
 *
 * WHATEVER TAKES `data/` OUT OF A PROJECT reads the list here, and never names one of these files itself:
 * an export, a clone, a backup, an import. A third kind of secret is one more name in the list.
 *
 * A BUILT SITE carries this file and reads with it the files its build wrote; it writes none. So the top
 * of this file requires only what a build carries, and what a write takes besides (the lock, the size
 * check, the whole-file writer) is required where a file is written.
 */

require_once __DIR__ . '/jsonIo.php'; // qs_json_file_bytes

/** Every file of a project's `data/` that holds secrets, by the kind of key it holds. */
const QS_PROJECT_KEY_FILES = ['oauth' => 'oauth-secrets.json', 'api' => 'api-keys.json'];

/** The two sets a project keeps of each kind of key. */
const QS_PROJECT_KEY_SETS = ['preview', 'build'];

/** What a value starts with that stands for a key a copy left out. */
const QS_KEY_PLACEHOLDER_START = 'REPLACE THIS VALUE';

/**
 * True on the installation, false inside a built site. Decided by the folders on disk, as IframeSandbox
 * decides it: an installation carries `<secure>/management/config`, a build does not. Never by the
 * request: the build command reads a built site's parameters on the installation.
 */
function qs_on_installation(): bool
{
    return is_dir(SECURE_FOLDER_PATH . '/management/config');
}

/** Where a key file of the bound project is ($file, a name of QS_PROJECT_KEY_FILES), or null when no project is bound. */
function qs_project_key_file_path(string $file): ?string
{
    return defined('PROJECT_PATH') ? PROJECT_PATH . '/data/' . $file : null;
}

/** A key file's name as a person reads it in a log line or an answer: never the real path. */
function qs_project_key_file_label(string $file): string
{
    return (qs_on_installation() ? "this project's data/" : '<secure>/data/') . $file;
}

/**
 * The kind of key a file of a `data/` folder is named for, or null: a key file, what a write leaves beside
 * one, and a copy somebody kept of one (`api-keys.old.json`), which all hold the key file's own name.
 */
function qs_key_kind_of_name(string $name): ?string
{
    foreach (QS_PROJECT_KEY_FILES as $kind => $file) {
        if (str_contains(strtolower($name), basename($file, '.json'))) {
            return $kind;
        }
    }
    return null;
}

/**
 * The names a `data/` folder gives its key files, and what a write leaves beside one: its lock, and the
 * temporary file of a write that was cut, which holds the keys. Each as the engine writes it, whether it
 * is there or not, so that a first key saved while a copy is made stays out of it too; and any file on the
 * disk named for a kind of key (qs_key_kind_of_name()), whatever its case.
 *
 * @param bool $besideOnly only what stands beside a key file, never the key file itself: what a backup,
 *                         which keeps the keys, leaves out
 * @return list<string>
 */
function qs_project_key_names_in(string $dataDir, bool $besideOnly = false): array
{
    $names = [];
    foreach (QS_PROJECT_KEY_FILES as $file) {
        array_push($names, ...($besideOnly ? [] : [$file]), ...[$file . '.lock', $file . '.tmp']);
    }
    $there = is_dir($dataDir) ? (@scandir($dataDir) ?: []) : [];
    return array_values(array_unique([...$names, ...array_filter($there, static fn (string $entry): bool =>
        $besideOnly ? in_array(strtolower($entry), $names, true) : qs_key_kind_of_name($entry) !== null)]));
}

/**
 * Whether the text of a key file may hold a key: it does unless it is empty, or is what the engine writes
 * when every key is left out, to the letter. So a key written by hand counts wherever it stands: in its
 * place, after the words that hold it, under another name, in a note, in a text that is no more JSON.
 */
function qs_key_text_holds_key(#[\SensitiveParameter] string $text): bool
{
    if (trim($text) === '' || trim($text) === '{}') {
        return false;
    }
    $data = json_decode($text, true);
    if (!is_array($data)) {
        return true;
    }
    require_once __DIR__ . '/apiKeys.php'; // qs_url_origin
    foreach ($data as $sets) {
        foreach (is_array($sets) ? $sets : ['' => null] as $set => $held) {
            $fields = is_array($held) ? array_keys($held) : [];
            $origin = $fields === ['origin', 'key'] && is_string($held['origin']) && qs_url_origin($held['origin']) === $held['origin'] ? $held['origin'] : null;
            $none = $origin !== null ? qs_is_key_left_out($held['key'], 'the key of this API', static fn (string $variable): string => qs_api_variable_how($variable, $origin))
                : $fields === ['client_id', 'client_secret'] && is_string($held['client_id'])
                    && ($held['client_secret'] === null || qs_is_key_left_out($held['client_secret'], 'the client secret'));
            if (!$none || !in_array($set, QS_PROJECT_KEY_SETS, true)) {
                return true;
            }
        }
    }
    foreach ([0, JSON_UNESCAPED_UNICODE] as $more) {
        if (json_encode((object) $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | $more) . "\n" === $text) {
            return false;
        }
    }
    return true;
}

/**
 * The kinds of key a closed archive holds, read in the archive itself: a key file wherever it stands, and
 * under a `data/` folder any file named for a kind of key, with a key in its text. Every kind when the
 * archive cannot be read. It is given only to somebody who may set each kind it holds.
 *
 * @return list<string> keys of QS_PROJECT_KEY_FILES
 */
function qs_key_kinds_in_archive(string $path): array
{
    $every = array_keys(QS_PROJECT_KEY_FILES);
    $zip = class_exists('ZipArchive') ? new ZipArchive() : null;
    if ($zip === null || $zip->open($path, ZipArchive::RDONLY) !== true) {
        return $every;
    }
    $kinds = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $folders = explode('/', strtolower(strtr((string) $zip->getNameIndex($i), '\\', '/')));
        $name = (string) array_pop($folders);
        $kind = in_array('data', $folders, true) || in_array(basename($name, '.tmp'), QS_PROJECT_KEY_FILES, true) ? qs_key_kind_of_name($name) : null;
        if ($kind === null || isset($kinds[$kind])) {
            continue;
        }
        $text = $zip->getFromIndex($i);
        if ($text === false || qs_key_text_holds_key($text)) {
            $kinds[$kind] = true;
        }
    }
    $zip->close();
    return array_values(array_intersect($every, array_keys($kinds)));
}

/**
 * Make the key files of a project-shaped folder ($root: a project, a backup) readable by the server's
 * own user only, on systems that honour file modes, as a write leaves them. Every copy that brings key
 * files calls it once they are written, since a copy is made at the default mode. A link is left alone:
 * its mode is its target's.
 */
function qs_project_key_files_protect(string $root): void
{
    foreach (qs_project_key_names_in($root . '/data') as $name) {
        $path = $root . '/data/' . $name;
        if (is_file($path) && !is_link($path)) {
            @chmod($path, 0600);
        }
    }
}

/**
 * What a key file of the bound project holds: its JSON object as an array, [] when there is no file or no
 * project. Null when its keys cannot be read, which is not the same as none being saved: it is logged,
 * nothing writes over the file (qs_project_key_file_change()), and an answer that speaks of keys says it.
 *
 * @param string|null $why OUT, with null: 'closed', the account PHP runs as cannot read the file, or look in
 *                         the folder it is kept in; 'not_json', the file is no JSON object
 */
function qs_project_key_file_read(string $file, ?string &$why = null): ?array
{
    $why = null;
    $path = qs_project_key_file_path($file);
    if ($path === null) {
        return [];
    }
    if (!is_file($path)) {
        // A folder ending in /. answers only when it may be searched: a file in one that may not looks missing.
        if (!is_dir(dirname($path)) || is_dir(dirname($path) . '/.')) {
            return [];
        }
        $raw = false;
    } else {
        $raw = @file_get_contents($path);
    }
    if ($raw === false) {
        $why = 'closed';
        qs_project_key_file_closed($file);
        return null;
    }
    $data = json_decode($raw);
    if (!($data instanceof stdClass) && $data !== []) {
        $why = 'not_json';
        error_log('QuickSite: ' . qs_project_key_file_label($file) . ' is not a JSON object: the keys it holds are not read.');
        return null;
    }
    return json_decode($raw, true);
}

/** Says in PHP's error log that PHP's account cannot read a key file. */
function qs_project_key_file_closed(string $file): void
{
    if (qs_on_installation()) {
        require_once __DIR__ . '/dataFolders.php'; // qs_data_folder_note, which a build does not carry
        qs_data_folder_note((string) qs_project_key_file_path($file));
        return;
    }
    error_log('QuickSite: the account PHP runs as cannot read ' . qs_project_key_file_label($file) . ': the keys it holds are not used.');
}

/** Why the keys of a file cannot be read, as a sentence says it: $why is qs_project_key_file_read()'s. */
function qs_project_key_file_problem(string $file, string $why): string
{
    $label = qs_project_key_file_label($file);
    return $why === 'closed' ? "The account PHP runs as cannot read $label" : ucfirst($label) . ' is not a JSON object';
}

/**
 * Change a key file of the bound project: read under its lock, changed, and written whole, so that two
 * people who save at once lose nothing and a reader meets the old file or the new one. The file is
 * readable by the server's own user only, from before its text is in it.
 *
 * @param callable(array): ?array $change is handed what the file holds and answers what it must hold, or
 *                                        null to leave it as it is
 * @return string '' when it is done or left as it is, else why it is not: 'no_project', 'locked',
 *                'closed', 'not_json', 'refused' (the size check) or 'not_written' (qs_project_key_file_refusal())
 */
function qs_project_key_file_change(string $file, callable $change): string
{
    $path = qs_project_key_file_path($file);
    if ($path === null) {
        return 'no_project';
    }
    require_once __DIR__ . '/utilsManagement.php'; // qs_project_file_lock, qs_write_php_file_atomically
    require_once __DIR__ . '/quota.php';           // qs_small_write_guard
    if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true)) {
        return 'not_written';
    }
    $lock = qs_project_file_lock($path);
    if ($lock === null) {
        return 'locked';
    }
    try {
        clearstatcache(true, $path);
        $held = qs_project_key_file_read($file, $why);
        if ($held === null) {
            return (string) $why;
        }
        $wanted = $change($held);
        if ($wanted === null) {
            return '';
        }
        $text = qs_json_file_bytes((object) $wanted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, "\n");
        if ($text === null) {
            return 'not_written';
        }
        if (!qs_small_write_guard($path, strlen($text))) {
            return 'refused';
        }
        if (!qs_write_php_file_atomically($path, $text, 0600)) {
            return 'not_written';
        }
        @chmod($path, 0600);
        return '';
    } finally {
        qs_config_unlock($lock);
    }
}

/** What a command answers when qs_project_key_file_change() did not do its work: $why is its answer. */
function qs_project_key_file_refusal(string $file, string $why): ApiResponse
{
    $label = "this project's data/$file";
    if ($why === 'refused' && qs_small_write_refused() !== null) {
        return qs_small_write_refused();
    }
    if ($why === 'not_json') {
        return ApiResponse::create(500, 'server.invalid_json')
            ->withMessage(ucfirst($label) . ' is not a JSON object, so it is not written over. Fix it or remove it, then try again.');
    }
    // A lock that is not taken, or a file not written, in a folder closed to PHP: that is the reason.
    if (defined('PROJECT_PATH')) {
        require_once __DIR__ . '/dataFolders.php';
        $folder = 'projects/' . basename(PROJECT_PATH) . '/data';
        $refusal = $why === 'closed' || !qs_data_folder_is_open($folder) ? qs_data_folders_refusal([$folder]) : null;
        if ($refusal !== null) {
            return $refusal;
        }
    }
    if ($why === 'closed') {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage(ucfirst($label) . ' could not be read, so nothing was done with the keys it holds.');
    }
    if ($why === 'locked') {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("The lock of $label could not be taken, so nothing was saved. Try again.");
    }
    return ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage("Could not write $label.");
}

/**
 * The refusal of what cannot do without the keys of these files, when one cannot be read: a build whose
 * pages use them, an export asked to carry them. Null when every one can be, or is not there.
 *
 * @param list<string> $files names of QS_PROJECT_KEY_FILES
 */
function qs_project_keys_refusal(array $files): ?ApiResponse
{
    foreach ($files as $file) {
        if (qs_project_key_file_read($file, $why) === null) {
            return $why === 'closed' ? qs_project_key_file_refusal($file, $why) : ApiResponse::create(500, 'server.invalid_json')
                ->withMessage(qs_project_key_file_problem($file, (string) $why) . ', so the keys it holds cannot be read: nothing was done. Fix it or remove it, then try again.');
        }
    }
    return null;
}

/**
 * The one field an answer that speaks of a project's keys has more when they cannot be read: `keys_unreadable`,
 * 'closed' or 'not_json' (qs_project_key_file_read()). Nothing when they can be. Of no key does such an answer
 * say that it is saved or is not: nobody knows.
 *
 * @return array{keys_unreadable?: string}
 */
function qs_project_keys_unreadable(?string $why): array
{
    return $why === null ? [] : ['keys_unreadable' => $why];
}

/**
 * What a copy carried out of the project writes for a key it leaves out: words for the person who opens
 * the file. They hold spaces and start with QS_KEY_PLACEHOLDER_START, so every reader takes them as "not
 * set" and no writer stores a key that looks like them. $variable: the server's variable that would hold
 * it too, or null when none does; $how: what is said after it, of the way it is written.
 */
function qs_key_placeholder(string $what, ?string $variable, string $how = ''): string
{
    return QS_KEY_PLACEHOLDER_START . " with $what" . ($variable === null ? '' : ", or set $variable on the server$how");
}

/**
 * True for those words to the letter, and nothing beside them: what qs_key_placeholder() writes for $what,
 * whatever the variable; $how, when given, is handed the variable's name and answers what is said after it.
 */
function qs_is_key_left_out(#[\SensitiveParameter] mixed $value, string $what, ?callable $how = null): bool
{
    return is_string($value) && preg_match('/^(?:, or set ([A-Z0-9_]+) on the server.*)?$/D', substr($value, strlen(QS_KEY_PLACEHOLDER_START . " with $what")), $m) === 1
        && qs_key_placeholder($what, $m[1] ?? null, isset($m[1]) && $how !== null ? $how($m[1]) : '') === $value;
}

/** True for a value that stands for a key left out (qs_key_placeholder()). */
function qs_is_key_placeholder(#[\SensitiveParameter] string $value): bool
{
    return strncmp($value, QS_KEY_PLACEHOLDER_START, strlen(QS_KEY_PLACEHOLDER_START)) === 0;
}

/**
 * The name of a deployed server's variable for one id: $prefix, then the id upper-cased with every run of
 * other characters folded to `_` (`my-sso` after `QS_OAUTH_` is QS_OAUTH_MY_SSO).
 */
function qs_server_variable(string $prefix, string $id): string
{
    return $prefix . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $id));
}

/**
 * One server variable, or null when it is not set or empty. `REDIRECT_` is checked too: Apache prefixes
 * environment variables with it once a request has been through an internal redirect, which a build's
 * FallbackResource does to every page request.
 */
function qs_server_value(string $name): ?string
{
    $raw = $_SERVER[$name] ?? $_SERVER['REDIRECT_' . $name] ?? getenv($name);
    return is_string($raw) && $raw !== '' ? $raw : null;
}
