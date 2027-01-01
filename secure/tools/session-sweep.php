<?php
/**
 * session-sweep.php — the deployer's entry to the session sweep. One of the
 * deployer's tools in this folder (see its README.md); the launcher, tools.php,
 * lists it by the three lines below.
 *
 * @qs-tool   session-sweep
 * @qs-line   Remove the sessions the installation already refuses, the agents that ended long ago, its sites' visitor sessions and its previews' passes past their time
 * @qs-usage  [--dry-run] [--quiet]
 *
 *   php secure/tools/session-sweep.php              sweep now
 *   php secure/tools/session-sweep.php --dry-run    report what would go, delete nothing
 *   php secure/tools/session-sweep.php --quiet      exit code only (for cron)
 *
 * WHY THIS IS A SCRIPT AND NOT A COMMAND. Clearing a session store is
 * installation-wide and has no principal to authorize it. QuickSite's
 * permissions are per-project — a role cannot express "remove sessions on this
 * server" — and there is no installation-wide tier, on purpose, because a
 * global permission plus an account-creation path is an escalation ladder. The
 * credential for an installation-wide action is filesystem access to the
 * server, which is strictly more power than any role could grant. So the gate
 * here is "you can run PHP on this box", enforced by living outside the web
 * root and refusing to run under a web SAPI.
 *
 * FOUR STORES, each swept by its own rule:
 *
 *   1. The sessions of the people who sign in to the panel, kept by the
 *      shipped example of the user interface (<secure>/data/user-examples/sessions/).
 *      The example itself says which it already refuses: past its idle limit
 *      or its lifetime, of an account that is gone, of a generation its
 *      account has passed. Their files go; every session that still lives
 *      stays. The example also runs this pass on one sign-in in `sweep_one_in`
 *      (its settings), once that sign-in is answered, where the server lets
 *      PHP answer first (PHP-FPM): this script is for every other server, and
 *      for a deployer who wants it done now.
 *      When the installation runs a deployer's own implementation
 *      (<secure>/user/implementation.php), its sessions are its own: nothing of
 *      it is read or touched here.
 *
 *   2. The agents people connected to their accounts, programs that call for
 *      them, kept by the same example (<secure>/data/user-examples/agents/,
 *      one file a person): one that ended is kept thirty days, so that its
 *      person can read how it ended, then leaves its file; so do those of an
 *      account that is gone. One that lives, or waits to be connected, stays.
 *      The pass also writes down each end that nobody had seen, with its line in
 *      the security trail; its count is of those that left alone.
 *      The example runs this pass beside the first.
 *
 *   3. The session files of the visitors of the sites previewed here, kept by
 *      the OAuth state store (<secure>/tmp/visitor-sessions/, oauthStateStore.php):
 *      a file not written for QS_OAUTH_STORE_KEEP_SECONDS goes. PHP's own
 *      collector does the same on servers that run it; many run none in a
 *      folder that is not PHP's own.
 *
 *   4. The passes to the previews (<secure>/tmp/preview-passes/,
 *      previewPass.php), a person's where the installation declares its hosts,
 *      an agent's everywhere: a pass past its end, a ticket past its minute,
 *      what is noted of an agent that calls no more, and what a stopped
 *      request left half written.
 *      The engine also does it by itself, for one ticket spent in
 *      QS_PASS_SWEEP_ONE_IN and at an agent's first call.
 *
 * Exit codes: 0 = swept (or nothing to do), 1 = refused to run (a web request,
 * root), or a store could not be swept.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The engine folder is this script's parent, whatever setup renamed it to.
define('SECURE_FOLDER_PATH', dirname(__DIR__));
define('SECURE_FOLDER_NAME', basename(SECURE_FOLDER_PATH));
define('SERVER_ROOT', dirname(SECURE_FOLDER_PATH));
require __DIR__ . '/lib/cli.php'; // qs_tool_refuse_root()

$argvList = $argv ?? [];
$dryRun   = in_array('--dry-run', $argvList, true);
$quiet    = in_array('--quiet', $argvList, true);

if (in_array('--help', $argvList, true) || in_array('-h', $argvList, true)) {
    echo "QuickSite — session sweep\n\n"
       . "  php " . basename(__FILE__) . "              sweep now\n"
       . "  php " . basename(__FILE__) . " --dry-run    report only, delete nothing\n"
       . "  php " . basename(__FILE__) . " --quiet      exit code only\n\n"
       . "Removes the panel sessions the shipped example of the user interface\n"
       . "already refuses, the agents of its people that ended more than thirty\n"
       . "days ago, the session files of previewed sites' visitors that were not\n"
       . "written for thirty days, and the passes to the previews past their time.\n"
       . "Leaves everything else alone.\n"
       . "Run it as the account PHP runs as, never as root.\n";
    exit(0);
}
qs_tool_refuse_root(__FILE__, array_slice($argvList, 1));

$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo $line, "\n";
    }
};
$verb = $dryRun ? 'would remove' : 'removed';
$failed = false;

$say('QuickSite session sweep' . ($dryRun ? ' (dry run)' : ''));

// 1 and 2. The panel's sessions and people's agents: the shipped example's, unless the deployer runs an implementation of their own.
if (file_exists(SECURE_FOLDER_PATH . '/user/implementation.php') || is_link(SECURE_FOLDER_PATH . '/user/implementation.php')) {
    $say('  panel      this installation runs its own implementation of the user interface');
    $say('             (<secure>/user/implementation.php): its sessions and its agents are its own, nothing was read');
} else {
    try {
        require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
        $example = require SECURE_FOLDER_PATH . '/user-examples/implementation.php';
        $held = $example->sessionCount();
        $removed = 0;
        do {
            $pass = $example->sweepSessions($dryRun);
            $removed += $pass;
        } while (!$dryRun && $pass >= \QuickSite\UserExamples\Sessions::SWEEP_MOST);
        $say(sprintf('  panel      %d session file%s in <secure>/data/user-examples/sessions', $held, $held === 1 ? '' : 's'));
        $say(sprintf('             %s %d%s (past a limit, of an account gone, or of a generation passed)',
            $verb, $removed, $dryRun && $removed >= \QuickSite\UserExamples\Sessions::SWEEP_MOST ? ' or more' : ''));
        $held = $example->agentFiles();
        $left = $example->sweepAgents($dryRun);
        $say(sprintf('  agents     %d file%s in <secure>/data/user-examples/agents, one a person', $held, $held === 1 ? '' : 's'));
        $say(sprintf('             %s %d agent%s (ended more than %d days ago, or of an account gone)', $verb, $left, $left === 1 ? '' : 's', intdiv(\QuickSite\UserExamples\AgentTokens::ENDED_KEPT, 86400)));
    } catch (Throwable $fault) {
        // The example says in PHP's error log which file stopped it; its message may name a path.
        $failed = true;
        $say('  panel      could not be swept (' . get_debug_type($fault) . '): see PHP\'s error log');
    }
}

// 3. The visitors' session files of the sites previewed here.
require_once SECURE_FOLDER_PATH . '/src/functions/oauthStateStore.php';
$folder = SECURE_FOLDER_PATH . '/' . QS_OAUTH_STORE_FOLDER;
if (!is_dir($folder)) {
    $say('  visitors   no session file: <secure>/' . QS_OAUTH_STORE_FOLDER . ' does not exist yet');
} else {
    $cutoff = time() - QS_OAUTH_STORE_KEEP_SECONDS;
    $files = glob($folder . '/sess_*') ?: [];
    $removed = 0;
    foreach ($files as $file) {
        $written = is_file($file) && !is_link($file) ? @filemtime($file) : false;
        if ($written === false || $written >= $cutoff) {
            continue;
        }
        if ($dryRun || @unlink($file)) {
            $removed++;
        } else {
            $failed = true;
        }
    }
    $say(sprintf('  visitors   %d session file%s in <secure>/%s', count($files), count($files) === 1 ? '' : 's', QS_OAUTH_STORE_FOLDER));
    $say(sprintf('             %s %d (not written for %d days)', $verb, $removed, intdiv(QS_OAUTH_STORE_KEEP_SECONDS, 86400)));
    if ($failed) {
        $say('             a file could not be removed: check the folder\'s permissions');
    }
}

// 4. The passes to the previews: there is no folder until the first ticket.
require_once SECURE_FOLDER_PATH . '/src/functions/previewPass.php';
if (!is_dir(SECURE_FOLDER_PATH . '/' . QS_PASS_FOLDER)) {
    $say('  previews   no pass: <secure>/' . QS_PASS_FOLDER . ' does not exist');
} else {
    $swept = qs_passes_sweep($dryRun);
    $say(sprintf('  previews   %d pass%s or ticket%s in <secure>/%s', $swept['held'], $swept['held'] === 1 ? '' : 'es', $swept['held'] === 1 ? '' : 's', QS_PASS_FOLDER));
    $say(sprintf('             %s %d (past their time, or left half written)', $verb, $swept['removed']));
    if ($swept['left'] > 0) {
        $failed = true;
        $say('             ' . $swept['left'] . ' could not be removed: check the folder\'s permissions');
    }
}

exit($failed ? 1 : 0);
