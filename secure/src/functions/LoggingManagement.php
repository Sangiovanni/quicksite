<?php
require_once __DIR__ . '/utilsManagement.php';
/**
 * LoggingManagement.php — the command log, and the one writer it shares with the
 * security trail (securityLog.php).
 *
 * A log is one file per day, one entry per line: each line a JSON object followed
 * by a newline (QS_LOG_DAY_EXT). An entry is APPENDED, and the day's file is never
 * read to write it, so what a command costs to log does not grow with the day.
 */

require_once __DIR__ . '/PathManagement.php'; // is_valid_project_name (the project-name gate)
require_once __DIR__ . '/projectIdentity.php';
require_once __DIR__ . '/memberVerbs.php'; // qs_member_verb_logged (a note somebody wrote is never recorded)
require_once __DIR__ . '/secretParameters.php'; // the secret parameters, the names a secret stands under, the addresses

if (!defined('LOGS_PATH')) {
    define('LOGS_PATH', SECURE_FOLDER_PATH . '/logs');
}

/**
 * The command log is PER-PROJECT (by design).
 *
 *   secure/logs/p/<projectId>/commands_<date>.jsonl   project-scoped commands
 *   secure/logs/_global/commands_<date>.jsonl         global-scoped commands
 *
 * WHY DIRECTORIES, NOT A `project` FIELD PER ENTRY:
 * the store previously had no project dimension at all while `history` was
 * DECLARED project-scoped in categories.php. Since any authenticated user can
 * create a project and is its owner, that mismatch let anyone read — and clear —
 * the whole installation's audit log. A per-entry field would fix the read but
 * make `clearCommandHistory` rewrite day-files that hold OTHER projects' records:
 * a containment fix that introduces a cross-project write. With directories,
 * clearing is an unlink inside the caller's own directory, and a reader must
 * construct another project's path to see another project's data — structural,
 * not filter-dependent (the same fail-closed idiom as surface B's static-file jail).
 *
 * The `_global` bucket is WRITTEN but served to nobody: a global command
 * (creating or importing a project, what a person changes of their own
 * memberships), and a project's deletion, whose own bucket goes with it, belong
 * to no project, and nobody is granted anything over the whole installation.
 * Recording them keeps the trail of projects made and deleted, and of who joined
 * and left, instead of leaving those actions unaudited. The operator's `log-prune` tool
 * (secure/tools/) removes its days, and every project's, past an age; see
 * docs/COMMAND_API.md (The `_global` bucket).
 *
 * `_global` and `p` cannot collide with a project id: is_valid_project_name
 * requires a leading LETTER, so a project can never be named `_global`, and the
 * literal `p` segment separates the project tree from it.
 */
const QS_LOG_GLOBAL_BUCKET = '_global';

/**
 * The end of a day file's name: `<kind>_<YYYY-MM-DD>.jsonl`, the kind `commands`
 * or `security`. Each line is one entry, a JSON object, and ends with a newline.
 * Its lock is the same name with `.lock` after it.
 */
const QS_LOG_DAY_EXT = '.jsonl';

/**
 * How long a writer waits for a day file's lock before it drops its entry (and
 * says so in the error log), and how often it tries. The lock is held for one
 * line, so a writer that finds it taken has it a moment later.
 */
const QS_LOG_LOCK_WAIT_MS = 500;
const QS_LOG_LOCK_RETRY_MS = 10;

/**
 * The code an entry records for an answer that is a file rather than a JSON
 * envelope (a download): such an answer carries no code of its own, and its entry
 * is written when the request ends (public/management/index.php). A word of the
 * log's, not a response code a command answers.
 */
const QS_LOG_STREAMED_CODE = 'operation.streamed';

/**
 * Resolve the log directory for a project, or the global bucket.
 *
 * @param string|null $project Validated projectId, or null/'' for global.
 * @return string|null Absolute directory path, or NULL when the projectId fails
 *                     the project-name shape gate (fail-closed: the caller must not log
 *                     rather than log to a guessed location).
 */
function qs_log_dir(?string $project = null): ?string {
    if ($project === null || $project === '') {
        return LOGS_PATH . '/' . QS_LOG_GLOBAL_BUCKET;
    }
    // Defence in depth: the dispatcher already validated this, but the value
    // becomes a directory selector here. No separators can survive.
    if (!is_valid_project_name($project)) {
        return null;
    }
    return LOGS_PATH . '/p/' . $project;
}

/**
 * Ensure a log directory exists. Two first writers of a new folder may both try
 * to make it: the one that loses still finds it there.
 */
function ensureLogsDirectory(?string $dir = null): bool {
    $dir = $dir ?? LOGS_PATH;
    return is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir);
}

/**
 * Get the log file path for a specific date, within a project (or global).
 *
 * @return string|null NULL when the projectId fails the project-name gate.
 */
function getLogFilePath(?string $date = null, ?string $project = null): ?string {
    $date = $date ?? date('Y-m-d');
    $dir  = qs_log_dir($project);
    return $dir === null ? null : $dir . '/commands_' . $date . QS_LOG_DAY_EXT;
}

/**
 * Generate a unique log entry ID
 */
function generateLogId(): string {
    return 'log_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
}

/**
 * Command names whose request body is NEVER logged, in any form.
 * The entry itself still records the command, the publisher and the result — so
 * "this user changed their password at 14:02" stays auditable — but the body
 * carries only credentials and adds nothing an auditor needs.
 *
 * No command holds any of these names: signing in, signing out, registering and
 * managing the account you sign in with are account operations, answered by the
 * account door, which does not run this logger at all. The names are KEPT
 * rather than pruned: a deny-list that names something unreachable costs nothing
 * and fails safe, while removing a name is how a body starts being logged the day
 * a command by that name comes back.
 */
const QS_LOG_SKIP_BODY_COMMANDS = [
    'login', 'register', 'logoutSession',
    'changePassword', 'deleteMyAccount',
];

/**
 * Global-scope commands whose records are DROPPED instead of written to the
 * `_global` bucket.
 *
 * ⚠ THIS IS ABOUT SIGNAL, NOT SECRECY. Nothing here is sensitive; these are
 * reads. The `_global` bucket has no reader — `getCommandHistory` requires an
 * authorized project marker and there is deliberately no installation-wide view
 * (see its own comment) — so a record written here is only ever seen by whoever
 * holds the server's filesystem. That makes it worth writing for something an
 * operator would go looking for, and worth not writing for a poll.
 *
 * WHAT STAYS: THE PROJECT LIFECYCLE, WHAT A PERSON CHANGES OF THEIR OWN MEMBERSHIPS, AND THE
 * REFUSALS NO PROJECT CAN HOLD. `_global`
 * collects createProject, importProject, and deleteProject rerouted here by
 * writeLogEntry when the project's own directory is already gone; what somebody
 * did who belongs to no project yet, or no more: an invitation answered, a request
 * to join, a project left; and the 403 of
 * a command asked for a project that does not exist, or of creating one. Those
 * have nowhere else to live. "Who deleted this project, and when" is exactly the
 * question the bucket should still be able to answer, so lifecycle events are
 * never dropped.
 */
const QS_LOG_SKIP_GLOBAL_COMMANDS = [
    'listProjects',
    'help',
    'getLanguageList', 'listSiteTemplates',
    'listMyMemberships', 'listMyInvitations', 'listMyProposals',
];

/**
 * Non-2xx response codes the COMMAND log records.
 *
 * One name only: `auth.forbidden`, the refusal an authenticated caller gets when
 * they may not run the command on that project. It belongs in the project's own
 * trail because that is where whoever is granted its history already looks.
 *
 * A function rather than a const so a probe can assert it against the codes the
 * refusal sites emit; see the note at the gate in logCommand().
 *
 * @return string[]
 */
function qs_authz_logged_codes(): array {
    return ['auth.forbidden'];
}

/**
 * Key names whose VALUE is a credential (QS_SECRET_NAMES, secretParameters.php: the one list, read by the panel too),
 * matched case-insensitively against every key at every depth of a request body. A key the pattern cannot be read on
 * (preg_match() answers false, on one of some hundred thousand characters) counts as one of them.
 */
const QS_LOG_SECRET_KEY_PATTERN = '/' . QS_SECRET_NAMES . '/i';

/**
 * Recursively redact credential-shaped keys anywhere in a body.
 *
 * A matching key has its ENTIRE value replaced — including a whole sub-array, so
 * `credentials: {client_secret: …}` and `auth: {token: …}` are removed wholesale
 * rather than walked into and half-missed. The key itself is KEPT so the audit
 * trail still records that a credential was submitted, only never what it was.
 *
 * @param int $depth Recursion guard for pathological nesting.
 */
function qs_log_redact_secrets(array $body, int $depth = 0): array {
    if ($depth > 8) {
        return ['_note' => 'Nesting too deep to sanitize — body omitted'];
    }
    $out = [];
    foreach ($body as $key => $value) {
        if (preg_match(QS_LOG_SECRET_KEY_PATTERN, (string)$key) !== 0) {
            $out[$key] = '[redacted]';
            continue;
        }
        $out[$key] = is_array($value) ? qs_log_redact_secrets($value, $depth + 1) : $value;
    }
    return $out;
}

/**
 * Replace each of a command's secret parameters (secretParameters.php, the one
 * list) whole, in a body or in a query string about to be logged.
 *
 * The key-name pattern below cannot know that a map an author fills (the extra
 * headers of a test call, its body) holds a key or a password under a name of
 * the author's own choosing. The list says which parameters are secrets,
 * whatever is written inside them: the entry records that one was sent, never
 * what it held.
 *
 * Of such a command, a field that neither of its two lists names is counted and
 * left out, its name with its value: a key typed as it is in a form is cut at a
 * sign of the form's own, and its second half then stands as a name.
 */
function qs_log_drop_secret_parameters(string $command, array $values): array {
    foreach (qs_secret_parameters($command) as $name) {
        if (array_key_exists($name, $values)) {
            $values[$name] = '[redacted]';
        }
    }
    if (isset(QS_SECRET_PARAMETERS[$command])) {
        $known = array_flip([...QS_SECRET_PARAMETERS[$command], ...(QS_SECRET_COMMAND_PLAIN[$command] ?? [])]);
        $unknown = count(array_diff_key($values, $known));
        $values = array_intersect_key($values, $known);
        if ($unknown > 0) {
            $values['_note'] = "{$unknown} field(s) this command does not have, left out";
        }
    }
    return $values;
}

/**
 * An address as the command log keeps it: its scheme, its server with its port,
 * and its path, followed by what was left out when something was, in words:
 * `https://example.com/a.png [left out: credentials, query]`.
 *
 * Left out: a name and a password before the server (credentials), the query and
 * the fragment. The address is read with the whitespace around it removed, and
 * fails closed: something is kept only when a server is found in it, with or
 * without a scheme. Left out whole: a text PHP cannot read as an address, an
 * address that names a scheme and no server, whose rest can be anything (`data:`,
 * a mistyped `https:/name:password@server`, `name:password@server`), and any text
 * with no server that holds an `@`, wherever it stands (`name@server/path`, a
 * space before the scheme's colon). A text with no server and no `@` is one of the
 * site's own paths, and keeps it (`/img/a.png`).
 */
function qs_log_address(string $address): string {
    $address = trim($address);
    $parts = parse_url($address);
    if ($parts === false) {
        return '[address left out]';
    }
    $filled = static fn(string $part): bool => ($parts[$part] ?? '') !== '';
    $scheme = isset($parts['scheme']) ? $parts['scheme'] . ':' : '';
    $left = [];
    if (isset($parts['host'])) {
        $kept = $scheme . '//' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
        if ($filled('user') || $filled('pass')) {
            $left[] = 'credentials';
        }
    } elseif ($scheme !== '' || strpos($address, '@') !== false) {
        return '[address left out]';
    } else {
        $kept = $parts['path'] ?? '';
    }
    foreach (['query', 'fragment'] as $part) {
        if ($filled($part)) {
            $left[] = $part;
        }
    }
    return $left === [] ? $kept : $kept . ' [left out: ' . implode(', ', $left) . ']';
}

/**
 * Each of a command's address parameters (QS_LOG_ADDRESS_PARAMETERS, secretParameters.php) as the log
 * keeps an address, in a body or in a query string about to be logged: a text
 * through qs_log_address(), each text of a list or a map the same way, anything
 * else as it is.
 */
function qs_log_reduce_address_parameters(string $command, array $values): array {
    $reduce = static function ($value, int $depth) use (&$reduce) {
        if (is_string($value)) {
            return qs_log_address($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($depth > 8) {
            return '[address left out]';
        }
        return array_map(static fn($item) => $reduce($item, $depth + 1), $value);
    };
    foreach (QS_LOG_ADDRESS_PARAMETERS[$command] ?? [] as $name) {
        if (array_key_exists($name, $values)) {
            $values[$name] = $reduce($values[$name], 0);
        }
    }
    return $values;
}

/**
 * Sanitize a request body for logging — DENY BY DEFAULT.
 *
 * The rule is command-independent: credential-shaped keys are redacted for
 * EVERY command, always, at every depth. A list keyed by command with the body
 * logged verbatim for every command not named would expose a NEW command
 * carrying a credential the moment it shipped, with no edit here and no
 * warning. The per-command cases below only RESHAPE bulky bodies; the command's
 * addresses are then cut to what the log keeps of one, its own secret
 * parameters replaced whole, a member command's note with them, and the
 * universal redaction runs before any general preview, so no case can bypass it — including any case
 * added later.
 */
function sanitizeLogBody(string $command, array $body): ?array {
    if (in_array($command, QS_LOG_SKIP_BODY_COMMANDS, true)) {
        return null;
    }

    // Per-command RESHAPING only (size, not sensitivity). Never the last word.
    switch ($command) {
        case 'uploadMedia':
            // Record the source and its metadata. Uploaded files live outside the parameter body.
            $body = array_intersect_key($body, array_flip(['url', 'templatePhoto', 'description', 'alt']));
            break;

        case 'editStyles':
            // Log summary for large style changes
            $css = $body['content'] ?? $body['css'] ?? '';
            if (is_string($css) && strlen($css) > 5000) {
                $body = [
                    'css_length' => strlen($css),
                    'css_preview' => substr($css, 0, 500) . '...',
                    '_note' => 'Full CSS truncated (> 5KB)'
                ];
            }
            break;
    }

    // Cut only after the whole value has passed every gate, including nested keys.
    $body = qs_log_redact_secrets(qs_log_reduce_parameters($command, $body));
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $json = json_encode($body, $flags);
    if ($json === false && json_last_error() === JSON_ERROR_INF_OR_NAN) {
        // A JSON exponent can overflow PHP's float range. Keep the rest of the log entry.
        array_walk_recursive($body, static function (&$value): void {
            if (is_float($value) && !is_finite($value)) {
                $value = '[number out of range]';
            }
        });
        $json = json_encode($body, $flags);
    }
    if ($json === false || strlen($json) <= 20000) {
        return $body;
    }

    // Keep the command's short fields (the page, language, node, action) beside the preview.
    foreach ($body as $key => $value) {
        $text = is_string($value) ? $value : json_encode($value, $flags);
        if (strlen($text) > 2000) {
            $body[$key] = [
                'bytes' => strlen($text),
                'preview' => mb_substr($text, 0, 500, 'UTF-8'),
                '_note' => 'Full value truncated (> 2000 bytes)'
            ];
        }
    }
    return $body;
}

/**
 * A command's parameters as the log keeps them, in a body or in a query string: each address cut to what the log keeps of one, each
 * secret parameter replaced whole, and a member command's note, what a person wrote to another, recorded as sent and never as what
 * it held (qs_member_verb_logged()).
 */
function qs_log_reduce_parameters(string $command, array $values): array {
    return qs_member_verb_logged($command, qs_log_drop_secret_parameters($command, qs_log_reduce_address_parameters($command, $values)));
}

/**
 * Sanitize a command's REQUEST PARAMETERS for logging.
 *
 * Record the arguments a caller supplied in the address, alongside the body.
 * Keep the two sources separate because a query key and a path position carry
 * different meanings.
 *
 *   url    positional path segments, in order  → a LIST
 *   query  the query string                    → a MAP
 *
 * An empty source is omitted, so a command with no parameters logs `null` rather
 * than a pair of empty containers.
 *
 * ⚠ REDACTION IS ASYMMETRIC HERE, AND THAT IS A CONSTRAINT ON FUTURE COMMANDS.
 * `qs_log_redact_secrets` matches KEY NAMES. Query parameters have keys, so they
 * go through it exactly like a body. **URL path segments are positional and have
 * no keys, so nothing can match them.** Two kinds of command take nothing there,
 * and each segment typed after their name is recorded as sent and never as what
 * it held: a command that takes a secret (secretParameters.php), since what was
 * typed may be the secret, and a member command, since it may be a note. Every
 * other `@url` parameter of the surface is an identifier (`{language}`,
 * `{apiId}`, `{nodeId}`, `{selector}`, `{type}`, `{name}`, …). A command that
 * takes a credential by any other name must be added to
 * QS_LOG_SKIP_BODY_COMMANDS, which suppresses parameters as well as the body.
 */
function sanitizeLogParams(string $command, array $urlParams, array $query): ?array
{
    // A command whose body is too sensitive to record has parameters that are
    // too sensitive to record. One list, both directions.
    if (in_array($command, QS_LOG_SKIP_BODY_COMMANDS, true)) {
        return null;
    }

    $out = [];
    if ($urlParams !== []) {
        // Positional and unkeyed: re-indexed so the JSON is an array, never an
        // object with numeric-looking keys.
        $nothingThere = isset(QS_MEMBER_VERBS[$command]) || qs_secret_parameters($command) !== [];
        $out['url'] = qs_log_bounded($command, array_values($nothingThere ? array_fill(0, count($urlParams), '[redacted]') : $urlParams), QS_LOG_PARAMS_MOST);
    }
    if ($query !== []) {
        $out['query'] = qs_log_bounded($command, qs_log_redact_secrets(qs_log_reduce_parameters($command, $query)), QS_LOG_PARAMS_MOST);
    }
    return $out === [] ? null : $out;
}

/** How a line of a log is written: every character beyond ASCII escaped, and a byte that is not UTF-8 replaced. */
const QS_LOG_JSON = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * The most a line of the command log holds of what a caller sent, in bytes as the line writes them: of the body, of the
 * path's parameters and of the query's. The rest of a line is the engine's own, or as long as a name may be, so no line is
 * longer than some 82,000 bytes, whatever was sent: the end of a day's log always holds several (agentsAtWork.php).
 */
const QS_LOG_BODY_MOST = 60000;
const QS_LOG_PARAMS_MOST = 10000;

/**
 * What was sent with a command, within a number of bytes as the line writes it: whole while it holds in them. Else the
 * fields the command takes, the shortest first, then the others in their order, each whole or not at all, and how many were
 * left out, in `_note`, or as the last item of a list. A field's name counts with its value.
 *
 * The command's own come first because the caller chooses the order: a change must not be able to hide what it changed
 * behind fields made for that.
 *
 * It is the last thing done to what is kept: the secrets, the addresses and the notes were looked for in all of it.
 */
function qs_log_bounded(string $command, array $sent, int $most): array {
    $whole = json_encode($sent, QS_LOG_JSON);
    if ($whole === false || strlen($whole) <= $most) {
        return $sent;
    }
    $bytes = static fn (int|string $name): int => strlen((string) json_encode([$name => $sent[$name]], QS_LOG_JSON));
    $own = [];
    foreach (array_is_list($sent) ? [] : qs_log_command_fields($command) as $name) {
        if (array_key_exists($name, $sent)) {
            $own[$name] = $bytes($name);
        }
    }
    asort($own);
    $most -= 100;       // for the note
    $kept = [];
    foreach ($own + $sent as $name => $value) {
        $size = $own[$name] ?? $bytes($name);
        if ($size <= $most) {
            $most -= $size;
            $kept[$name] = true;
        } elseif ($most < 6) {
            break;      // no field is as short
        }
    }
    $kept = array_intersect_key($sent, $kept);
    $note = (count($sent) - count($kept)) . ' more left out (too long)';
    if (array_is_list($sent)) {
        return [...array_values($kept), "[$note]"];
    }
    $kept['_note'] = (is_string($kept['_note'] ?? null) ? $kept['_note'] . '; ' : '') . $note;
    return $kept;
}

/**
 * The names of the parameters a command takes, as help documents them, their other names included. help is a large file: it is
 * read for a line that has to be shortened alone. None where it can't be read: what is logged never stops a request.
 *
 * @return list<string>
 */
function qs_log_command_fields(string $command): array {
    if (!isset($GLOBALS['__help_commands'])) {
        $qsHelpResolverLoad = true;     // its entries are defined, and nothing is answered
        try {
            require_once SECURE_FOLDER_PATH . '/management/command/help.php';
        } catch (Throwable $fault) {
            error_log('QuickSite log: the parameters of ' . $command . ' could not be read in help: ' . $fault->getMessage());
        }
    }
    $names = [];
    foreach ($GLOBALS['__help_commands'][$command]['parameters'] ?? [] as $name => $its) {
        // {name}: a part of the address, which a query may name too
        array_push($names, trim((string) $name, '{}'), ...array_filter((array) ($its['alias'] ?? []), 'is_string'));
    }
    return $names;
}

/**
 * Create a log entry structure
 *
 * @param string $userId The caller's user id, '' for nobody: the entry's
 *                       publisher, by that id alone. A line never holds a name:
 *                       the history reads the one the person has when it is asked
 *                       for (getCommandHistory())
 * @param array|null $agent The agent that called for them (qs_caller_agent()), null when
 *                       a person did. Its id and its name are written, the name as it was
 *                       at the call: it is no person's, and nobody has to be asked for it
 *                       once the agent has ended. A person's line has no such member.
 */
function createLogEntry(
    string $command,
    string $method,
    array $body,
    string $userId,
    int $httpStatus,
    string $responseCode,
    float $startTime,
    array $urlParams = [],
    array $query = [],
    ?array $agent = null
): array {
    $duration = round((microtime(true) - $startTime) * 1000, 2);
    $kept = sanitizeLogBody($command, $body);

    return [
        'id' => generateLogId(),
        'timestamp' => date('c'), // ISO 8601 format
        'command' => $command,
        'method' => substr($method, 0, 20), // any word a web server hands on
        'params' => sanitizeLogParams($command, $urlParams, $query),
        'body' => $kept === null ? null : qs_log_bounded($command, $kept, QS_LOG_BODY_MOST),
        'publisher' => [
            'user_id' => $userId !== '' ? $userId : null
        ] + ($agent === null ? [] : ['agent' => ['id' => $agent['id'], 'name' => $agent['name']]]),
        'result' => [
            'http_status' => $httpStatus,
            'code' => $responseCode
        ],
        'duration_ms' => $duration
    ];
}

/** The methods a refused line of an agent's may name. The method is what the request said, and a web server hands on any word. */
const QS_LOG_REFUSED_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

/**
 * The entry of a command an agent was refused, or that did not succeed for it: the
 * command, the method, the status, the code, the person and the agent, and nothing of
 * what was sent. `params` and `body` are null, whatever they were: a program that is
 * refused may send anything, and again.
 *
 * @param array $agent the agent that called (qs_caller_agent())
 */
function qs_log_refused_entry(string $command, string $method, string $userId, int $httpStatus, string $responseCode, float $startTime, array $agent): array {
    $entry = createLogEntry($command, $method, [], $userId, $httpStatus, $responseCode, $startTime, [], [], $agent);
    $entry['method'] = in_array($method, QS_LOG_REFUSED_METHODS, true) ? $method : null;
    $entry['params'] = $entry['body'] = null;
    return $entry;
}

/**
 * Write a log entry to the day's command log (qs_log_append()).
 */
function writeLogEntry(array $entry, ?string $project = null): bool {
    // If the project ceased to exist during this very request (deleteProject),
    // its bucket was just purged — writing here would RESURRECT an orphan
    // directory that no live project owns and no one can ever read (the reader
    // requires an authorized membership, and the project is gone). Route the
    // record to `_global` instead: the deletion stays audited, and the audit of
    // a project's death correctly outlives the project.
    if ($project !== null && $project !== ''
        && !is_dir(SECURE_FOLDER_PATH . '/projects/' . $project)) {
        $project = null;
    }

    $logFile = getLogFilePath(null, $project);
    if ($logFile === null) {
        return false; // invalid projectId — fail closed, never log to a guessed path
    }

    return qs_log_append($logFile, $entry);
}

/**
 * Append one entry to a day file: one line, under the day file's lock, the file
 * never read to write it.
 *
 * The file/lock/append discipline, separated from WHICH log is being written so
 * the security log (securityLog.php) reuses it rather than growing a second
 * implementation. A second writer that locked differently — or redacted
 * differently — is the defect this split exists to prevent.
 *
 *   1. The entry is encoded first, outside the lock: compact JSON, every
 *      character beyond ASCII escaped (so a line is ASCII and no reader can split
 *      it), a byte that is not UTF-8 replaced rather than the entry lost.
 *   2. The lock beside the day file (`.lock`) is taken, waiting up to
 *      QS_LOG_LOCK_WAIT_MS. A lock BESIDE the file, never on it: on Windows a lock
 *      on a file stops other processes reading it, and the history reads today's
 *      file while commands write it. The lock is what keeps two lines from ever
 *      mixing, on any system; `log-prune` and the clearing read it as "in use".
 *   3. Under it, the day file is opened for appending and its LAST BYTE alone is
 *      read: a file that does not end with a newline holds a line a write cut
 *      short (a full disk), and a newline is written first, so that line cannot
 *      swallow this one. Then the line, in one write, every byte checked.
 *
 * Never throws and never fatals: a log that cannot be written must not take the
 * request down with it. Every failure returns false and leaves ONE line in PHP's
 * error log (qs_log_dropped()), so a hole in a log is never silent.
 *
 * @param string $logFile Absolute path to the day file.
 * @param array  $entry   The record to append.
 */
function qs_log_append(string $logFile, array $entry): bool {
    $line = json_encode($entry, QS_LOG_JSON);
    if ($line === false) {
        return qs_log_dropped($logFile, $entry, 'it could not be encoded (' . json_last_error_msg() . ')');
    }
    $line .= "\n";

    if (!ensureLogsDirectory(dirname($logFile))) {
        return qs_log_dropped($logFile, $entry, 'its folder could not be made');
    }
    $lock = @fopen($logFile . '.lock', 'c');
    if ($lock === false) {
        return qs_log_dropped($logFile, $entry, 'its lock file could not be opened');
    }
    try {
        if (!qs_log_lock($lock)) {
            return qs_log_dropped($logFile, $entry, 'its lock was not won within ' . QS_LOG_LOCK_WAIT_MS . ' ms');
        }
        try {
            $day = @fopen($logFile, 'a+b');
            if ($day === false) {
                return qs_log_dropped($logFile, $entry, 'the day file could not be opened');
            }
            try {
                $stat = @fstat($day);
                if ($stat !== false && $stat['size'] > 0
                    && fseek($day, -1, SEEK_END) === 0 && fread($day, 1) !== "\n") {
                    $line = "\n" . $line;
                }
                $written = @fwrite($day, $line);
                if ($written !== strlen($line)) {
                    return qs_log_dropped($logFile, $entry,
                        'only ' . (int) $written . ' of its ' . strlen($line) . ' bytes were written');
                }
                return true;
            } finally {
                fclose($day);
            }
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}

/**
 * Take a day file's lock, trying every QS_LOG_LOCK_RETRY_MS for up to
 * QS_LOG_LOCK_WAIT_MS.
 *
 * @param resource $lock the open lock file
 */
function qs_log_lock($lock): bool {
    $tries = intdiv(QS_LOG_LOCK_WAIT_MS, QS_LOG_LOCK_RETRY_MS);
    for ($i = 0; ; $i++) {
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            return true;
        }
        if ($i >= $tries) {
            return false;
        }
        usleep(QS_LOG_LOCK_RETRY_MS * 1000);
    }
}

/**
 * Say in PHP's error log that an entry was not written, and answer false. The
 * line names the day file (under the logs folder), the command or the event, and
 * why: names the engine chose, never anything a request carried, and never the
 * entry's content.
 */
function qs_log_dropped(string $logFile, array $entry, string $why): bool {
    $file = str_replace('\\', '/', $logFile);
    $root = str_replace('\\', '/', LOGS_PATH) . '/';
    if (strncmp($file, $root, strlen($root)) === 0) {
        $file = 'logs/' . substr($file, strlen($root));
    } else {
        $file = basename($file);
    }
    $what = (string) ($entry['command'] ?? $entry['event'] ?? '');
    $what = substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $what), 0, 64);
    error_log('QuickSite log: an entry (' . ($what === '' ? 'unnamed' : $what) . ') was not written to '
        . $file . ': ' . $why);
    return false;
}

/**
 * Each entry of a day file, in the order written: every whole line (one that ends
 * with its newline) that decodes to an object. A last line without its newline is
 * a write in progress and is left; a line that does not decode (one a write cut
 * short) is skipped. Read without the lock: an append never changes a whole line.
 *
 * @return Generator<int, array>
 */
function qs_log_read_day(string $file): Generator {
    $h = @fopen($file, 'rb');
    if ($h === false) {
        return;
    }
    try {
        while (($line = fgets($h)) !== false) {
            if (substr($line, -1) !== "\n") {
                break;
            }
            $entry = json_decode($line, true);
            if (is_array($entry)) {
                yield $entry;
            }
        }
    } finally {
        fclose($h);
    }
}

/** How much of a day file is read at once from its end, in bytes. */
const QS_LOG_BACK_BLOCK = 65536;

/**
 * The entries of the end of a day file, the last written first: those of its last `$most` bytes, read a block at a time
 * and only as far back as they are asked for. The file is never read whole, so what this costs does not grow with the day.
 *
 * A last line without its newline is a write in progress and is left; no lock is taken, and what is appended meanwhile is not
 * looked at. The line the first byte read
 * falls in is left too, since its beginning is not known: a line longer than `$most` hides those before it.
 *
 * @param callable(string): ?array $read what is wanted of a line, its newline left out, or null to pass it over:
 *                                       json_decode() reads it whole, qs_log_line_ends() without what was sent
 * @return Generator<int, array>
 */
function qs_log_read_day_back(string $file, int $most, callable $read): Generator {
    $h = @fopen($file, 'rb');
    if ($h === false) {
        return;
    }
    try {
        $at = (int) (@fstat($h)['size'] ?? 0);
        $stop = max(0, $at - $most);
        $held = null;       // what was read of a line whose beginning is further back; null before the last newline is met
        while ($at > $stop) {
            $size = min(QS_LOG_BACK_BLOCK, $at - $stop);
            $at -= $size;
            $block = fseek($h, $at) === 0 ? fread($h, $size) : false;
            if ($block === false || strlen($block) !== $size) {
                return;     // cut shorter meanwhile: not a file that is only appended to
            }
            $lines = explode("\n", $block);
            if ($held === null) {
                if (count($lines) === 1) {
                    continue;
                }
                array_pop($lines);
            } else {
                $lines[] = array_pop($lines) . $held;
            }
            $held = $at === 0 ? '' : array_shift($lines);
            foreach (array_reverse($lines) as $line) {
                $entry = $read($line);
                if (is_array($entry)) {
                    yield $entry;
                }
            }
        }
    } finally {
        fclose($h);
    }
}

/**
 * A line of the command log without what was sent: its id, its time and its command, which stand before the parameters and
 * the body, and all that stands after them, from who ran it on (createLogEntry()). Null for a line of another shape.
 *
 * The body is not decoded, whatever its size and whatever it says of itself: text within it holds its quotes escaped, and
 * a member of its own named as one of these stands before the line's, which is the last.
 *
 * ⚠ OF A WHOLE LINE. One that a write cut short may end within its body, and the last is then what somebody sent. Whoever
 * believes what an end says asks json_validate() of the line first: it reads all of it, and builds nothing.
 */
function qs_log_line_ends(string $line): ?array {
    $sent = strpos($line, ',"method":');
    $who = strrpos($line, ',"publisher":');
    $entry = $sent === false || $who === false || $who < $sent ? null : json_decode(substr($line, 0, $sent) . substr($line, $who), true);
    return is_array($entry) ? $entry : null;
}

/** How many whole lines a day file holds: its entries, read a block at a time. */
function qs_log_count_lines(string $file): int {
    $h = @fopen($file, 'rb');
    if ($h === false) {
        return 0;
    }
    $count = 0;
    while (!feof($h)) {
        $block = fread($h, 1048576);
        if ($block === false || $block === '') {
            break;
        }
        $count += substr_count($block, "\n");
    }
    fclose($h);
    return $count;
}

/**
 * The day files of one kind in a log folder, by date, oldest first: each name
 * qs_log_day_of() reads as a day of `$kind`, and nothing else in the folder. From
 * one date to another, both included, when they are given.
 *
 * @return array<string, string> date => absolute path
 */
function qs_log_day_files(string $dir, string $kind, ?string $from = null, ?string $to = null): array {
    $days = [];
    foreach (@scandir($dir) ?: [] as $name) {
        $date = qs_log_day_of($name, $kind);
        if ($date !== null && $date >= ($from ?? $date) && $date <= ($to ?? $date) && is_file($dir . '/' . $name)) {
            $days[$date] = $dir . '/' . $name;
        }
    }
    ksort($days);
    return $days;
}

/**
 * Log a command execution (main entry point).
 *
 * A PERSON'S LINES: each command that succeeded, and the refusal that says they may not
 * run one (qs_authz_logged_codes()). They read any other refusal on their screen as it
 * happens.
 *
 * AN AGENT'S LINES: each command that succeeded, as a person's; and each that did not,
 * whatever the reason and whatever the command, since nobody reads an agent's refusals
 * unless they are written. Of those a line holds nothing that was sent
 * (qs_log_refused_entry()).
 *
 * REFUSED LINES HAVE A BOUND. A refusal counts in no window of the write rate, so a
 * script may ask for ever: a person, and each of their agents, has so many lines an hour
 * (qs_refused_line_place(), quota.php). The one that takes the last place says so,
 * `last_of_hour`, and the following ones are not written.
 *
 * @param string $userId The caller's user id, '' for nobody
 * @param array|null $agent The agent that called for them (qs_caller_agent()), or null
 */
function logCommand(
    string $command,
    string $method,
    array $body,
    string $userId,
    int $httpStatus,
    string $responseCode,
    float $startTime,
    ?string $project = null,
    array $urlParams = [],
    array $query = [],
    ?array $agent = null
): bool {
    // Determine if this is a success response (2xx status codes)
    $isSuccess = $httpStatus >= 200 && $httpStatus < 300;
    $agentRefused = $agent !== null && !$isSuccess;

    // Skip logging for read-only GET commands that don't modify anything
    // We still log them if they're successful for audit trail
    
    // Skip logging the getCommandHistory command itself to avoid recursion. One an
    // agent is refused has read nothing, and is written.
    if ($command === 'getCommandHistory' && !$agentRefused) {
        return true;
    }

    // A global-scope READ headed for the reader-less `_global` bucket.
    // ⚠ Gated on the bucket, not on the name alone: if one of these ever became
    // project-scoped, its records would belong in a project's history — which a
    // person actually reads — and dropping them there would be a silent loss.
    if (($project === null || $project === '') && !$agentRefused
        && in_array($command, QS_LOG_SKIP_GLOBAL_COMMANDS, true)) {
        return true;
    }

    // Successful commands, plus the refusal that says an authenticated caller
    // was not allowed to run this on this project; and whatever an agent is refused.
    //
    // ⚠ THESE NAMES MUST BE THE CODES THE ENGINE ACTUALLY EMITS. This gate
    // previously listed `auth.invalid_token`, `auth.missing_token` and
    // `auth.permission_denied`, none of which exists anywhere in the tree — so
    // no refusal was ever recorded while the API documentation promised they
    // were. A rename introduces that silently: nothing errors, a branch simply
    // stops being taken. `qs_authz_logged_codes()` exists so the list can be
    // checked against the emitting sites.
    //
    // `auth.unauthorized` is deliberately NOT here: an unauthenticated caller
    // has no user and no project, so the command log has no bucket for it that
    // anyone can read. Those go to the security log instead (securityLog.php),
    // which is installation-wide and is where the operator looks for them.
    $shouldLog = $isSuccess || $agentRefused || in_array($responseCode, qs_authz_logged_codes(), true);

    if (!$shouldLog) {
        return true; // Not an error, just nothing to log
    }

    // A refused line takes one of the hour's places, once there is a file for it to go
    // to: a project that was asked by a name no project can have has none.
    $place = 'write';
    if (!$isSuccess) {
        if (getLogFilePath(null, $project) === null) {
            return false;
        }
        require_once __DIR__ . '/quota.php';
        $place = qs_refused_line_place($userId, $agent['id'] ?? null);
        if ($place === 'none') {
            return true;
        }
    }

    $entry = $agentRefused
        ? qs_log_refused_entry($command, $method, $userId, $httpStatus, $responseCode, $startTime, $agent)
        : createLogEntry(
            $command, $method, $body, $userId, $httpStatus, $responseCode, $startTime,
            $urlParams, $query, $agent
        );
    if ($place === 'last') {
        $entry['last_of_hour'] = true;
    }
    $written = writeLogEntry($entry, $project);
    if ($agent !== null && $isSuccess) {
        require_once __DIR__ . '/quota.php';
        if (qs_command_weight($command) > 0) {
            qs_rate_agent_goes_on($userId, $agent['id'], (int) strtotime($entry['timestamp']));
        }
    }
    return $written;
}

/**
 * The most day files one question of the history reads, a leap year's: each is read
 * whole to count what the filters keep, so a question's time grows with them. The days
 * of its range that have no file cost nothing and count for nothing.
 */
const QS_LOG_HISTORY_MAX_DAYS = 366;

/**
 * The day files one question of a project's history reads, by date, oldest first: of
 * the days from start_date (seven days ago when it is not given) to end_date (today),
 * those a file is there for.
 *
 * @return array<string, string> date => absolute path
 */
function qs_log_history_days(array $filters, string $project): array {
    $dir = qs_log_dir($project);
    return $dir === null ? [] : qs_log_day_files($dir, 'commands',
        $filters['start_date'] ?? date('Y-m-d', strtotime('-7 days')), $filters['end_date'] ?? date('Y-m-d'));
}

/**
 * Get command history for ONE project, with optional filters.
 *
 * The days read are those a file is there for (qs_log_history_days()), never every day
 * of the range, and one day at a time, the newest first: each is read line by line
 * (qs_log_read_day()), only the entries the filters keep are held, and only until the
 * page asked for is full. How many days one question may read is the command's to hold
 * (QS_LOG_HISTORY_MAX_DAYS). Newest first: by time, and within one second the line
 * written later first.
 *
 * Who ran each is answered as `{user_id, name}`: the line keeps the id alone, and
 * the user interface is asked once for the names the people of the page answered
 * have now (qs_person_names()), null for one whose account is gone. A name an older
 * line still holds is never answered. A line an agent called for a person has one
 * member more, `agent`, `{id, name}`: as the line holds it, whether or not the agent
 * has ended, nothing being asked for it.
 *
 * @param array $filters start_date, end_date, command (part of its name; its whole
 *                       name when exact is true, capitals aside in both), status
 *                       (success or error), user_id (exact), agent (its id, exact),
 *                       changes_only (true: without the commands that only read,
 *                       those the write rate does not count; a name that is no
 *                       command today counts, so its line stays), page, limit
 * @param string $project The AUTHORIZED projectId (the caller has already passed
 *                        the `history` category check for it). Empty → no
 *                        history at all: there is no installation-wide view.
 * @return array{entries: array, pagination: array{page: int, limit: int, total: int, pages: int}}
 *         `pagination.page` and `pagination.limit` are the values applied.
 */
function getCommandHistory(array $filters = [], string $project = ''): array {
    // Fail closed. A missing project must never widen into "every project".
    if ($project === '' || qs_log_dir($project) === null) {
        return [
            'entries'    => [],
            'pagination' => ['page' => 1, 'limit' => 0, 'total' => 0, 'pages' => 0],
        ];
    }

    $command = (string) ($filters['command'] ?? '');
    $exact = ($filters['exact'] ?? false) === true;
    $status = strtolower((string) ($filters['status'] ?? ''));
    $publisher = (string) ($filters['user_id'] ?? '');
    $agent = (string) ($filters['agent'] ?? '');
    $changesOnly = ($filters['changes_only'] ?? false) === true;
    require_once __DIR__ . '/quota.php';
    $keep = static function (array $entry) use ($command, $exact, $status, $publisher, $agent, $changesOnly): bool {
        $name = (string) ($entry['command'] ?? '');
        if ($command !== '' && ($exact ? strcasecmp($name, $command) !== 0 : stripos($name, $command) === false)) {
            return false;
        }
        if ($status !== '') {
            $http = $entry['result']['http_status'] ?? null;
            $isSuccess = is_int($http) && $http >= 200 && $http < 300;
            if ($isSuccess !== ($status === 'success')) {
                return false;
            }
        }
        if ($publisher !== '' && ($entry['publisher']['user_id'] ?? null) !== $publisher) {
            return false;
        }
        if ($agent !== '' && ($entry['publisher']['agent']['id'] ?? null) !== $agent) {
            return false;
        }
        return !$changesOnly || qs_write_rate_counts($name);
    };

    // Pagination
    $page = max(1, intval($filters['page'] ?? 1));
    $limit = min(500, max(1, intval($filters['limit'] ?? 100)));
    $offset = ($page - 1) * $limit;

    // The newest day first, each in the order written. Past the page, a day is counted
    // and nothing of it held.
    $logs = [];
    $total = 0;
    foreach (array_reverse(qs_log_history_days($filters, $project)) as $logFile) {
        $day = [];
        $kept = 0;
        $holding = count($logs) < $limit;
        foreach (qs_log_read_day($logFile) as $entry) {
            if ($keep($entry)) {
                $kept++;
                if ($holding) {
                    $day[] = $entry;
                }
            }
        }
        if ($holding && $total + $kept > $offset) {
            // Newest first. Reversed, then sorted by time: the sort keeps the order of
            // equal times, so within one second the later line stays first.
            $day = array_reverse($day);
            usort($day, static fn($a, $b) => strcmp((string) ($b['timestamp'] ?? ''), (string) ($a['timestamp'] ?? '')));
            array_push($logs, ...array_slice($day, max(0, $offset - $total), $limit - count($logs)));
        }
        $total += $kept;
    }

    // Who ran each, by the name they have now.
    require_once __DIR__ . '/userInterface.php';
    $publishers = array_map(static function (array $entry): ?string {
        $id = $entry['publisher']['user_id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }, $logs);
    qs_person_names(array_filter($publishers, 'is_string'));
    foreach ($logs as $i => $entry) {
        $calledFor = $entry['publisher']['agent'] ?? null;
        $logs[$i]['publisher'] = qs_person_ref($publishers[$i]) + (is_array($calledFor) ? ['agent' => $calledFor] : []);
    }

    return [
        'entries' => $logs,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'pages' => intdiv($total + $limit - 1, $limit),
        ]
    ];
}

/**
 * Clear ONE project's command history before a specific date.
 *
 * Scoped by DIRECTORY, so the deletion can only ever touch the caller's own
 * project (an unlink across the whole installation would let any self-minted
 * project owner erase the entire audit log).
 *
 * Each day goes with its lock, under that lock taken without waiting, as
 * `log-prune` removes one: a day a writer holds stays, and is not counted.
 *
 * @param string $project The AUTHORIZED projectId. Empty → deletes nothing.
 */
function clearCommandHistory(string $beforeDate, string $project = ''): array {
    $deleted = 0;
    $entries = 0;
    $bytes = 0;

    // Fail closed — never fall back to the installation-wide sweep.
    $dir = ($project === '') ? null : qs_log_dir($project);
    if ($dir !== null && is_dir($dir)) {
        foreach (qs_log_day_files($dir, 'commands') as $date => $file) {
            if ($date >= $beforeDate) {
                continue;
            }
            $removed = qs_log_remove_day($file);
            if ($removed !== null) {
                $deleted++;
                $entries += $removed['entries'];
                $bytes += $removed['bytes'];
            }
        }
    }

    return [
        'deleted_files' => $deleted,
        'deleted_entries' => $entries,
        'space_freed_bytes' => $bytes,
        'space_freed_kb' => round($bytes / 1024, 2)
    ];
}

/**
 * Remove one day file and its lock, under that lock taken without waiting; the
 * lock goes while it is held. Null when a writer holds the lock, or the file
 * could not be removed.
 *
 * @return array{entries: int, bytes: int}|null
 */
function qs_log_remove_day(string $file): ?array {
    $lockPath = $file . '.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        return null;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return null;
    }
    try {
        clearstatcache(true, $file);
        $entries = qs_log_count_lines($file);
        $bytes = (int) @filesize($file);
        if (!@unlink($file)) {
            return null;
        }
        @unlink($lockPath);
        return ['entries' => $entries, 'bytes' => $bytes];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Get list of available log dates for ONE project, newest first: each day's
 * entries (its whole lines) and its size.
 *
 * @param string $project The AUTHORIZED projectId. Empty → no dates.
 */
function getLogDates(string $project = ''): array {
    $dir = ($project === '') ? null : qs_log_dir($project);
    if ($dir === null || !is_dir($dir)) {
        return [];
    }

    $dates = [];
    foreach (array_reverse(qs_log_day_files($dir, 'commands'), true) as $date => $file) {
        $dates[] = [
            'date' => $date,
            'entries' => qs_log_count_lines($file),
            'size_bytes' => (int) @filesize($file)
        ];
    }
    return $dates;
}

// ============================================================================
// The prune's rules — read by the operator's `log-prune` (secure/tools/), which
// walks the log folders and removes, each day file under its own lock: a day
// past its age, a lock left without its day file, and the folder of a project
// that no longer exists. Nothing here removes anything.
// ============================================================================

/** How many days of the command log `log-prune` keeps when no --days is given. */
const QS_LOG_PRUNE_DAYS = 90;

/**
 * The days on either side of today a prune never touches, whatever its age:
 * a day file is named by the date of the PHP that writes it, and the command
 * line's PHP may keep another time zone than the web server's, so "today" can
 * be either neighbour of the tool's own today.
 */
const QS_LOG_PRUNE_MARGIN_DAYS = 1;

/**
 * The date in a day file's name, or null for any other name: `<kind>_YYYY-MM-DD.jsonl`
 * (`commands`, `security`; QS_LOG_DAY_EXT), or its lock with `$lock`. A date that is no
 * day of the calendar is no day file's. The one reading of a day file's name: the
 * history, its clearing and `log-prune` all go through it.
 */
function qs_log_day_of(string $name, string $kind, bool $lock = false): ?string {
    $tail = $lock ? QS_LOG_DAY_EXT . '.lock' : QS_LOG_DAY_EXT;
    $head = $kind . '_';
    if (strlen($name) !== strlen($head) + 10 + strlen($tail)
        || strncmp($name, $head, strlen($head)) !== 0 || substr($name, -strlen($tail)) !== $tail) {
        return null;
    }
    $date = substr($name, strlen($head), 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return null;
    }
    return $date;
}

/** The day `$days` before the day of `$now`, in this PHP's time zone: a day file dated before it is past its age. */
function qs_log_prune_cutoff(int $days, int $now): string {
    return date('Y-m-d', strtotime(date('Y-m-d', $now) . ' -' . $days . ' days'));
}

/** Whether a date is within QS_LOG_PRUNE_MARGIN_DAYS of the day of `$now`, on either side, or after it. */
function qs_log_day_is_recent(string $date, int $now): bool {
    return $date >= qs_log_prune_cutoff(QS_LOG_PRUNE_MARGIN_DAYS, $now);
}

/**
 * Whether a folder of `logs/p/` is the log of a project that no longer exists: a
 * name a project could have, with neither a project folder nor one set aside
 * during deletion. A command of a project that is gone is logged to `_global`
 * (writeLogEntry()), so nothing writes there again.
 */
function qs_log_project_vanished(string $name): bool {
    return is_valid_project_name($name)
        && !is_dir(SECURE_FOLDER_PATH . '/projects/' . $name)
        && !is_dir(qs_project_removing_path($name));
}
