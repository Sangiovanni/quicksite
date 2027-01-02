<?php
/**
 * The data folders, asked before a request works in them.
 *
 * The engine writes in a few folders of the secure folder and nowhere else
 * (docs/PROJECT_STRUCTURE.md, *Who writes each folder*). One of them may be closed
 * to the account PHP runs as: a copy put back as root, a tool run as root, a disk
 * mounted to be read alone. Met in the middle of a command, that is a lock that
 * "is held", a project that "does not exist", or a success whose file was never
 * written. So each folder a request uses is asked for first:
 *
 *   - a command that uses a closed folder is refused before anything of it begins:
 *     500, server.data_folder_closed, the folder named from the secure folder;
 *   - a command that does not use it goes on;
 *   - whichever it is, PHP's error log gets one line a request, which names every
 *     closed folder the request met, and the command that repairs them.
 *
 * TWO MOMENTS. The installation's folders are asked for once the caller is
 * recognized and before what they may do is: a projects/ that cannot be searched
 * makes every project look missing, and its members look like strangers. A
 * project's own folder is asked for after what they may do: before, the answer
 * would tell anybody signed in which projects exist. Nobody recognized is told
 * nothing here: the 401 comes first.
 *
 * A folder that is not there is open while it can be made, as an installation
 * setup.sh never touched makes its own at the first write.
 *
 * ON WINDOWS a closed folder is said in the log and nothing is refused: what PHP
 * answers there about a folder's rights is not sure enough to stop a panel that
 * works.
 *
 * `data/` is not asked for. It is the user interface's, which reads it to
 * recognize the caller, before any of this, and says its own faults in the log.
 *
 * What stands deeper is not looked at: a file that is another account's in a
 * folder that is open is met by the command that needs it. But for a project's
 * data/, asked for by the commands that carry the project away.
 */

require_once __DIR__ . '/../classes/ApiResponse.php';

/** The folders asked for: DATA_FOLDERS of setup.sh, but for data/. */
const QS_ASKED_DATA_FOLDERS = ['projects', 'logs', 'cache', 'tmp', 'snippets/custom'];

/** The commands that make a project's folder, or take one away: they write in projects/ itself. */
const QS_PROJECTS_FOLDER_COMMANDS = ['createProject', 'importProject', 'cloneProject', 'deleteProject'];

/**
 * The commands of a project that count as writes and write nothing in its folder: the kept
 * answers and the history stand elsewhere, a clone is another folder, a test of an API and the
 * entry of a list only ask a source, and deleteSnippet asks by itself, once it knows whose snippet it is. So do two by
 * a parameter: an export that is sent and not saved, and a personal snippet
 * (qs_command_writes_in_project()). The member commands (QS_MEMBER_VERBS) write none either:
 * who belongs to a project is the user interface's to keep.
 */
const QS_COMMANDS_BESIDE_THE_PROJECT = ['cleanResolverCache', 'clearCommandHistory', 'cloneProject', 'deleteSnippet', 'testApiEndpoint', 'getRepeatEntry'];

/**
 * The commands that carry a project away whole. With its data/ closed they would leave its APIs, its aliases, its
 * consent rule and its keys behind and answer a success, so they ask for that folder too.
 */
const QS_COMMANDS_OF_A_WHOLE_PROJECT = ['build', 'exportProject'];

/** The starter project the download ships: code to setup.sh, which an update writes and PHP reads alone. */
const QS_STARTER_PROJECT = 'quicksite';

/**
 * Whether the account PHP runs as can work in a folder of the secure folder.
 *
 * @param string $folder from the secure folder: `logs`, `projects/<id>`
 * @param bool   $write  to write there too; without it, to reach what it holds
 */
function qs_data_folder_is_open(string $folder, bool $write = true): bool
{
    $path = SECURE_FOLDER_PATH . '/' . $folder;
    // A folder ending in /. answers only when it may be searched.
    if (is_dir($path . '/.')) {
        return !$write || is_writable($path);
    }
    if (file_exists($path) || is_link($path)) {
        return false;
    }
    // Not there: whoever writes first makes it, where the folder above lets them. A read finds nothing in it, and that is so.
    $above = dirname($path);
    while (!is_dir($above) && dirname($above) !== $above) {
        $above = dirname($above);
    }
    return is_dir($above . '/.') && (!$write || is_writable($above));
}

/** Whether a closed folder stops a request here: everywhere but on Windows. */
function qs_data_folders_refuse(): bool
{
    return PHP_OS_FAMILY !== 'Windows';
}

/**
 * The data folders a command cannot do without, its project's own aside: none for one that
 * only reads, whose line of the history can be missing, but for getPreviewLink, whose link is
 * kept in tmp/ until it is opened. Every other needs its line, in
 * logs/, and cache/, where the write rate counts it when one is set, and where what is kept
 * of a project is dropped once it changes.
 *
 * @param array<array-key, mixed> $params the command's parameters
 * @return list<string>
 */
function qs_data_folders_of(string $command, array $params): array
{
    require_once __DIR__ . '/quota.php';
    if (!qs_write_rate_counts($command)) {
        return $command === 'getPreviewLink' ? ['tmp'] : [];
    }
    $folders = ['logs', 'cache'];
    if (in_array($command, QS_PROJECTS_FOLDER_COMMANDS, true)) {
        $folders[] = 'projects';
    }
    // The project's lock, a build's own, and a picture fetched by its link or taken from the templates' photos.
    require_once __DIR__ . '/projectLock.php';
    $project = (loadCategoriesConfig()[(string) getCommandCategory($command)]['scope'] ?? null) === 'project';
    if (($project && qs_command_holds_project($command)) || in_array($command, ['build', 'uploadMedia'], true)) {
        $folders[] = 'tmp';
    }
    if ($command === 'createSnippet' && ($params['scope'] ?? null) === 'personal') {
        $folders[] = 'snippets/custom';
    }
    return $folders;
}

/**
 * Before what the caller may do is asked: the refusal of a command that needs a closed
 * folder of the installation, or null when it goes on.
 *
 * @param string                  $scope    `project` or `global`, as the command's category says
 * @param string|null             $category the command's category
 * @param array<array-key, mixed> $params   the command's parameters
 */
function qs_data_folders_admit(string $command, string $scope, ?string $category, array $params): ?ApiResponse
{
    $closed = qs_data_folders_closed();
    if ($closed === []) {
        return null;
    }
    $needed = array_values(array_intersect($closed, qs_data_folders_of($command, $params)));
    // Whatever is about a project, or lists them, looks for its folder in projects/.
    $looks = $scope === 'project' || in_array($category, ['projects.list', 'projects.create'], true);
    if ($looks && in_array('projects', $closed, true) && !in_array('projects', $needed, true) && !qs_data_folder_is_open('projects', false)) {
        $needed[] = 'projects';
    }
    // The history is read in logs/: one that cannot be searched would read as empty.
    if ($command === 'getCommandHistory' && in_array('logs', $closed, true) && !qs_data_folder_is_open('logs', false)) {
        $needed[] = 'logs';
    }
    return $needed === [] ? null : qs_data_folders_refusal($needed);
}

/**
 * Whether a command writes in its project's folder. downloadBuild counts as a read, and
 * makes its archive there.
 *
 * @param array<array-key, mixed> $params the command's parameters
 */
function qs_command_writes_in_project(string $command, array $params): bool
{
    require_once __DIR__ . '/quota.php';
    require_once __DIR__ . '/memberVerbs.php';
    return match (true) {
        $command === 'downloadBuild' => true,
        !qs_write_rate_counts($command), isset(QS_MEMBER_VERBS[$command]), in_array($command, QS_COMMANDS_BESIDE_THE_PROJECT, true) => false,
        $command === 'createSnippet' => ($params['scope'] ?? null) !== 'personal',
        $command === 'exportProject' => filter_var($params['save'] ?? false, FILTER_VALIDATE_BOOLEAN),
        default => true,
    };
}

/**
 * Once the caller may run the command there: the refusal of one that needs its project's
 * folder, closed, or null when it goes on.
 *
 * @param array<array-key, mixed> $params the command's parameters
 */
function qs_project_folder_admit(string $command, string $project, array $params): ?ApiResponse
{
    $writes = qs_command_writes_in_project($command, $params);
    if (!qs_data_folder_is_open('projects/' . $project, $writes)) {
        return qs_project_folder_refusal($project);
    }
    $data = 'projects/' . $project . '/data';
    return in_array($command, QS_COMMANDS_OF_A_WHOLE_PROJECT, true) && !qs_data_folder_is_open($data, false) ? qs_data_folders_refusal([$data]) : null;
}

/**
 * The refusal of a command that needs a project's folder, closed. The starter's, closed to
 * a write alone, is no fault to repair: it is told in other words, and not in the log.
 */
function qs_project_folder_refusal(string $project): ?ApiResponse
{
    if ($project === QS_STARTER_PROJECT && qs_data_folder_is_open('projects/' . $project, false)) {
        return !qs_data_folders_refuse() ? null : ApiResponse::create(409, 'project.starter_read_only')
            ->withMessage('This project is the starter QuickSite ships, and on this server only an update changes it: nothing was done. Clone it, and work in the clone.');
    }
    return qs_data_folders_refusal(['projects/' . $project]);
}

/**
 * The installation's folders that are closed, each noted for the log.
 *
 * @return list<string>
 */
function qs_data_folders_closed(): array
{
    $closed = array_values(array_filter(QS_ASKED_DATA_FOLDERS, static fn (string $folder): bool => !qs_data_folder_is_open($folder)));
    foreach ($closed as $folder) {
        qs_data_folder_note($folder);
    }
    return $closed;
}

/**
 * Notes a folder, or a file in one, that PHP's account cannot use. What a request noted is
 * said in one line of PHP's error log as it ends, and in none when it noted nothing.
 *
 * @param string $place from the secure folder, or a path under it
 */
function qs_data_folder_note(string $place): void
{
    static $noted = [];
    if ($noted === []) {
        register_shutdown_function(static function () use (&$noted): void {
            error_log('QuickSite: the account PHP runs as cannot use ' . implode(', ', array_keys($noted)) . ' as it needs to. '
                . (qs_data_folders_refuse()
                    ? 'On the server, sudo ./setup.sh gives it its data folders, and sudo ./setup.sh check says what is wrong.'
                    : 'Give the account the web server runs as the right to write there. On Windows this is said, and nothing is refused for it beforehand.'));
        });
    }
    $noted[qs_data_folder_name($place)] = true;
}

/** A folder, or the folder of a file, as an answer and the log name it: `<secure>/logs/`. */
function qs_data_folder_name(string $place): string
{
    $place = str_replace('\\', '/', $place);
    $secure = str_replace('\\', '/', SECURE_FOLDER_PATH) . '/';
    if (str_starts_with($place, $secure)) {
        $place = substr($place, strlen($secure));
        if (!is_dir($secure . $place)) {
            $place = dirname($place);
        }
    }
    return QS_PATH_SECURE . '/' . trim($place, '/') . '/';
}

/**
 * The refusal of a request that needs closed folders: null on Windows, where the log alone
 * says it.
 *
 * @param non-empty-list<string> $folders from the secure folder
 */
function qs_data_folders_refusal(array $folders): ?ApiResponse
{
    foreach ($folders as $folder) {
        qs_data_folder_note($folder);
    }
    if (!qs_data_folders_refuse()) {
        return null;
    }
    $names = array_map('qs_data_folder_name', $folders);
    return ApiResponse::create(500, 'server.data_folder_closed')
        ->withMessage(qs_data_folders_sentence($names))
        ->withData(['folders' => $names]);
}

/** What whoever asked is told of closed folders. @param list<string> $names */
function qs_data_folders_sentence(array $names): string
{
    return 'The server does not let QuickSite use ' . (count($names) === 1 ? 'its folder ' : 'its folders ') . implode(', ', $names)
        . ', which this needs: nothing was done. Whoever runs the server repairs it with QuickSite\'s setup script, setup.sh.';
}

/**
 * The panel's own surfaces, once somebody is recognized: a page or an arm that looks for
 * the caller's projects ends here with a 500 when projects/ cannot be searched, instead of
 * showing somebody who has none; one that also has to write in another folder names it, and
 * ends here when that one is closed. Any other closed folder is noted for the log.
 *
 * @param string $shape     QS_FATAL_SHAPE_HTML for a page, QS_FATAL_SHAPE_ERROR for /admin/api
 * @param string ...$writes the folders it writes in, as QS_ASKED_DATA_FOLDERS names them
 */
function qs_data_folders_stop_panel(string $shape, string ...$writes): void
{
    $closed = qs_data_folders_closed();
    $needed = array_values(array_intersect($closed, $writes));
    if (in_array('projects', $closed, true) && !in_array('projects', $needed, true) && !qs_data_folder_is_open('projects', false)) {
        $needed[] = 'projects';
    }
    if ($needed === [] || !qs_data_folders_refuse()) {
        return;
    }
    $sentence = qs_data_folders_sentence(array_map('qs_data_folder_name', $needed));
    http_response_code(500);
    header('Cache-Control: no-store');
    if ($shape === QS_FATAL_SHAPE_HTML) {
        header('Content-Type: text/html; charset=utf-8');
        echo qs_fatal_html_page(null, $sentence);
    } else {
        header('Content-Type: application/json');
        echo json_encode(['error' => $sentence, 'code' => 'server.data_folder_closed'], JSON_UNESCAPED_SLASHES);
    }
    exit;
}
