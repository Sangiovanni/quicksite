<?php
/**
 * Fatal-error hygiene for the request dispatchers.
 *
 * A PHP fatal happens outside every `try` an application can write: it is not
 * an exception, nothing catches it, and whatever the interpreter prints goes
 * straight to the client. With `display_errors` on — which is the default in
 * many stacks and was on in the install this was measured on — that print
 * includes the ABSOLUTE PATH of the failing file and its line number, under
 * whatever status code was already set. A dispatcher that has not yet failed
 * has status 200, so the caller receives a 200 whose body is a PHP error.
 *
 * `/management` already converted fatals into a clean 500 envelope. `/admin/api`
 * had no equivalent, and the measured difference on the SAME fatal was:
 *
 *     /management   500  {"status":500,"code":"server.internal_error",…}   0 paths
 *     /admin/api    200  <b>Parse error</b>: … in <b>C:\…\config.php</b>    1 path
 *
 * This is that logic, extracted rather than copied: seven hand-copied marker
 * binds were unified into one, and an eighth copy of anything would be the
 * same drift. One implementation, four response shapes, one
 * place where the development gate is consulted.
 *
 * The third shape is for the third caller: the admin PAGE surface
 * (`public/admin/index.php`) also had no fatal handling, so the identical
 * defect was live there — an admin page answering 200 with a stack trace and
 * absolute paths in its body. A page cannot answer with a JSON envelope, hence
 * QS_FATAL_SHAPE_HTML: same status, same redaction, same development gate,
 * different content type. The function is named for what it does (register a
 * fatal handler) rather than for one of the shapes it can emit — a
 * `..._json_handler` that returns HTML is how a fourth hand-rolled copy gets
 * written.
 *
 * The fourth shape and the fourth caller are a BUILT site's front controller.
 * A build had no fatal handling at all, so the identical defect was live on a
 * surface whose visitor is the general public: a fatal reached the page body as
 * a raw error with absolute server paths, at HTTP 200. It gets its own shape
 * rather than reusing the admin one because the audience is different — a
 * visitor cannot "ask whoever administers this installation", and the page must
 * read as the site's, not as a panel's. Everything else is shared: the same
 * status, the same redaction, the same one development gate.
 *
 * Not a general error handler: it deliberately handles ONLY the fatal classes
 * (E_ERROR / E_PARSE / E_CORE_ERROR / E_COMPILE_ERROR / E_USER_ERROR). Warnings
 * and notices are left to PHP's own logging, exactly as before.
 */

require_once __DIR__ . '/environment.php';

/** Response shapes the three dispatchers use. */
const QS_FATAL_SHAPE_ENVELOPE = 'envelope';   // /management — ApiResponse's {status,code,message,errors}
const QS_FATAL_SHAPE_ERROR    = 'error';      // /admin/api  — its own {error: …}
const QS_FATAL_SHAPE_HTML     = 'html';       // /admin      — the panel's page surface
const QS_FATAL_SHAPE_SITE     = 'site';       // a BUILT site — the author's public website

/**
 * Register the fatal → 500 converter for the current request.
 *
 * Safe to call more than once per request; only the first registration takes
 * effect, so a dispatcher that includes another cannot double-emit.
 *
 * @param string $shape One of the QS_FATAL_SHAPE_* constants.
 */
function qs_register_fatal_handler(string $shape = QS_FATAL_SHAPE_ENVELOPE): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    // The shutdown handler below deliberately bails once
    // headers_sent() is true — after that point the status and Content-Type are on
    // the wire and nothing can be repaired. A fatal raised INSIDE that window is
    // therefore uncoverable, and with display_errors on the interpreter prints the
    // error — absolute path included — straight into an already-200 body. Turning
    // the print off closes the DISCLOSURE even where the handler cannot reach;
    // the error still goes to the log, which is where it belongs in production.
    //
    // A JSON answer is JSON alone on a development install too: a warning printed
    // in front of it leaves its reader (the panel, a script) with no answer at
    // all, and the error log has the warning. The two HTML shapes keep PHP's own
    // output there, where a person reads the page.
    //
    // Lives here rather than in each dispatcher because both of them enter through
    // this one call, and hand-copied duplicates drift.
    require_once __DIR__ . '/environment.php';
    if (!qs_is_development() || $shape === QS_FATAL_SHAPE_ENVELOPE || $shape === QS_FATAL_SHAPE_ERROR) {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }

    register_shutdown_function(static function () use ($shape) {
        $error = error_get_last();
        if ($error === null
            || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }

        qs_fatal_respond($shape, qs_fatal_type_name($error['type']), (string) $error['message'], (string) $error['file'], (int) $error['line']);
    });
}

/**
 * Answer the 500 a request that cannot be completed gets, in its surface's own
 * shape, and nothing about what went wrong.
 *
 * The one writer of that answer. The fatal handler above calls it for a PHP
 * fatal, and the user interface's caller for an implementation it cannot use or
 * an answer that does not keep the contract (qs_user_crash()), so a client
 * reads the same thing whichever of the two stopped the request.
 *
 * @param string $shape   One of the QS_FATAL_SHAPE_* constants.
 * @param string $type    What failed, as the development block names it.
 * @param string $message Its message. Shown ONLY on an install that declares
 *                        itself a development install, like the file and line.
 */
function qs_fatal_respond(string $shape, string $type, string $message, string $file, int $line): void
{
    // Discard whatever the failing request had already produced —
    // a half-written JSON body, a PHP error already printed into the
    // buffer, or stray bytes from a require. The same discipline
    // ApiResponse::send() applies on the success path.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // headers_sent() is the one case nothing can repair: the status and
    // content-type are already on the wire. Emitting a JSON body after a
    // PHP error has been flushed would append confusion to a leak rather
    // than replacing it, so stop instead — the error log still has it.
    if (headers_sent()) {
        return;
    }

    http_response_code(500);
    header('Cache-Control: no-store');

    // The ONLY place any of this detail is allowed out, and only when the
    // install has deliberately declared itself a development install.
    // function_exists() because a fatal early enough to beat the require at
    // the top of this file must still produce the SAFE body.
    $debug = (function_exists('qs_is_development') && qs_is_development())
        ? [
            'type'    => $type,
            'message' => $message,
            'file'    => $file,
            'line'    => $line,
        ]
        : null;

    if ($shape === QS_FATAL_SHAPE_HTML || $shape === QS_FATAL_SHAPE_SITE) {
        header('Content-Type: text/html; charset=utf-8');
        echo $shape === QS_FATAL_SHAPE_SITE
            ? qs_fatal_site_page($debug)
            : qs_fatal_html_page($debug);
        return;
    }

    header('Content-Type: application/json');
    $body = $shape === QS_FATAL_SHAPE_ERROR
        ? ['error' => 'Internal server error']
        : [
            'status'  => 500,
            'code'    => 'server.internal_error',
            'message' => 'A fatal error occurred while processing the request',
            'errors'  => [],
        ];
    if ($debug !== null) {
        $body['debug'] = $debug;
    }

    echo json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/**
 * The admin page surface's fatal body.
 *
 * Deliberately a self-contained string rather than a template: by the time this
 * runs the request has already died, and the layout/translation machinery it
 * would have to load is one of the things that can have died with it. It
 * therefore reads no constant, requires no file and calls no helper — the same
 * reason the JSON shapes hand-build their arrays.
 *
 * Inline CSS because the panel's stylesheet is served from a URL this function
 * cannot derive without BASE_URL (which a fatal in init.php would have left
 * undefined) — and because an error page that depends on a second request to
 * look right is an error page that can fail twice.
 *
 * @param array|null  $debug The type/message/file/line quadruple, or null in
 *                           production — the argument is the gate's *result*,
 *                           so the decision stays in one place above.
 * @param string|null $said  What to say in place of the two sentences below, when
 *                           the reason is known and may be told (dataFolders.php).
 */
function qs_fatal_html_page(?array $debug, ?string $said = null): string
{
    $page = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>Something went wrong</title>'
        . '<style>body{margin:0;padding:3rem 1.5rem;background:#12141a;color:#e6e8ee;'
        . 'font:16px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:38rem;margin:0 auto}h1{font-size:1.4rem;margin:0 0 .75rem}'
        . 'p{margin:0 0 .75rem;color:#a9b0c0}'
        . 'pre{white-space:pre-wrap;word-break:break-all;background:#1b1e27;border:1px solid #2c3040;'
        . 'border-radius:6px;padding:1rem;font-size:.85rem;color:#e6e8ee}</style></head><body><main>'
        . '<h1>Something went wrong</h1>'
        . ($said !== null
            ? '<p>' . htmlspecialchars($said, ENT_QUOTES, 'UTF-8') . '</p>'
            : '<p>This page could not be completed. The error has been recorded in the server log.</p>'
                . '<p>Go back and try again. If it keeps happening, ask whoever administers this'
                . ' installation to check the PHP error log.</p>');

    if ($debug !== null) {
        $page .= '<p><strong>Development mode</strong> — details below are shown because this'
            . ' install declares <code>environment.php</code> as development.</p><pre>'
            . htmlspecialchars(
                $debug['type'] . ': ' . $debug['message'] . "\n"
                . $debug['file'] . ':' . $debug['line'],
                ENT_QUOTES,
                'UTF-8'
            )
            . '</pre>';
    }

    return $page . '</main></body></html>';
}

/**
 * A BUILT site's fatal body — the author's public website, not a control panel.
 *
 * Written for a visitor, which is the whole reason it is not the admin page
 * above: someone who followed a link to a shop or a blog cannot check a PHP
 * error log and should not be told to. So it says only that the page could not
 * be shown, and offers the one thing a visitor can act on — try again, or go to
 * the home page.
 *
 * Same rules as every other shape: no filesystem detail unless the DEPLOYMENT
 * declares itself development (the caller passes the gate's result, so the
 * decision stays in one place), `noindex` so a transient failure is not
 * indexed, and self-contained markup — by the time this runs the site's own
 * stylesheet may be exactly what failed, and an error page that needs a second
 * request to look right can fail twice.
 *
 * The voice matches `qs_site_fail()` in the front controller, which covers the
 * other half of the same problem: that one answers a site that cannot BOOT
 * (logging the path, printing none), this one answers a site that booted and
 * then died.
 *
 * Its words are QuickSite's, in the visitor's language as far as it is known
 * when the request died: the address's when it names one of the site's
 * languages, else the site's default (qs_resolve_project_language(), once the
 * front controller has bound the site's settings), else English. The build
 * resolved them for each of its site's languages (QS_BUILD_WORDS, defined from
 * its parameters before this handler is registered), so reading them loads
 * nothing. The development note below is the deployer's and stays English, as
 * the front controller's own pages for a deployer do.
 *
 * @param array|null $debug type/message/file/line, or null in production.
 */
function qs_fatal_site_page(?array $debug): string
{
    // The site's own root, which is '/<space>/' when the build is mounted under
    // one. Guarded rather than assumed: a fatal early enough to beat the front
    // controller's constants must still produce a page, and '/' is the right
    // answer for the build layout that has no space.
    $home = htmlspecialchars(
        defined('QS_PUBLIC_BASE') ? (string) QS_PUBLIC_BASE : '/',
        ENT_QUOTES,
        'UTF-8'
    );

    $lang = 'en';
    $words = null;
    try {
        if (function_exists('qs_resolve_project_language')) {
            $lang = qs_resolve_project_language();
        }
        $set = (defined('QS_BUILD_WORDS') && is_array(QS_BUILD_WORDS)) ? (QS_BUILD_WORDS[$lang]['fatal'] ?? null) : null;
        if (is_array($set)) {
            $words = $set;
            foreach (['title', 'heading', 'message', 'retry', 'homeLink'] as $name) {
                if (!is_string($set[$name] ?? null) || $set[$name] === '') {
                    $words = null;
                    break;
                }
            }
        }
    } catch (\Throwable $e) {
        $words = null;
    }
    // The page must never fail. When the words cannot be read (the request died
    // before the site's parameters were read, or the build carries none for the
    // language), it is this English, the one copy of these words in code, and
    // the page says it is English.
    if ($words === null) {
        $lang = 'en';
        $words = [
            'title'    => 'Page unavailable',
            'heading'  => 'This page is temporarily unavailable',
            'message'  => 'Something went wrong while building this page. Nothing you did caused it.',
            'retry'    => 'Please try again in a moment, or return to the {{home}}.',
            'homeLink' => 'home page',
        ];
    }
    $text = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $retry = str_replace(
        '{{home}}',
        '<a href="' . $home . '">' . $text($words['homeLink']) . '</a>',
        $text($words['retry'])
    );

    $page = '<!DOCTYPE html><html lang="' . $text($lang) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . $text($words['title']) . '</title>'
        . '<style>body{margin:0;padding:4rem 1.5rem;background:#fff;color:#1c1e24;'
        . 'font:16px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:34rem;margin:0 auto}h1{font-size:1.5rem;margin:0 0 .75rem}'
        . 'p{margin:0 0 .75rem;color:#4b5060}a{color:inherit}'
        . 'pre{white-space:pre-wrap;word-break:break-all;background:#f4f5f8;'
        . 'border:1px solid #dfe2ea;border-radius:6px;padding:1rem;font-size:.85rem;'
        . 'color:#1c1e24}</style></head><body><main>'
        . '<h1>' . $text($words['heading']) . '</h1>'
        . '<p>' . $text($words['message']) . '</p>'
        . '<p>' . $retry . '</p>';

    if ($debug !== null) {
        $page .= '<p><strong>Development mode</strong> — details below are shown because this'
            . ' deployment sets <code>QS_ENVIRONMENT=development</code>.</p><pre>'
            . htmlspecialchars(
                $debug['type'] . ': ' . $debug['message'] . "\n"
                . $debug['file'] . ':' . $debug['line'],
                ENT_QUOTES,
                'UTF-8'
            )
            . '</pre>';
    }

    return $page . '</main></body></html>';
}

/** Human-readable name for a fatal error constant. */
function qs_fatal_type_name(int $type): string
{
    switch ($type) {
        case E_ERROR:         return 'E_ERROR';
        case E_PARSE:         return 'E_PARSE';
        case E_CORE_ERROR:    return 'E_CORE_ERROR';
        case E_COMPILE_ERROR: return 'E_COMPILE_ERROR';
        case E_USER_ERROR:    return 'E_USER_ERROR';
        default:              return 'UNKNOWN';
    }
}

/**
 * Redact an exception message that is about to reach a response body.
 *
 * PHP's own messages routinely embed absolute paths —
 * `file_get_contents(C:\wamp64\...\x.json): Failed to open stream` — so a
 * handler that helpfully forwards `$e->getMessage()` publishes the install
 * layout without ever intending to. In development the message passes through
 * unchanged; in production the caller gets a fixed string and the real message
 * goes to the error log, where the operator can still find it.
 *
 * @param string $context Short label recorded in the log line.
 */
function qs_safe_error_message(Throwable $e, string $context = ''): string
{
    require_once __DIR__ . '/environment.php';
    if (qs_is_development()) {
        return $e->getMessage();
    }
    error_log(
        'QuickSite' . ($context !== '' ? ' [' . $context . ']' : '')
        . ': ' . get_class($e) . ' — ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine()
    );
    return 'An internal error occurred while processing the request';
}

/**
 * Copy a file, keeping PHP's own warning out of the response.
 *
 * Returns null on success, or a REDACTED diagnosis on failure.
 *
 * `copy()` emits a `Warning` carrying the absolute source path when it fails.
 * Callers that already test the return value still leak that warning wherever
 * display_errors is on — which is every page of a development install, since
 * qs_register_fatal_handler forces it off only in production and where the
 * answer is JSON. Suppressing the
 * warning loses nothing: the failure is still
 * detected, and the reason now travels through the same redaction policy as
 * every other message that reaches a response body.
 *
 * @param string $context Short label recorded in the log line on production.
 * @return string|null null when the copy succeeded
 */
function qs_safe_copy(string $source, string $destination, string $context = 'copy'): ?string
{
    if (@copy($source, $destination)) {
        return null;
    }

    $last = error_get_last();
    $raw  = is_array($last) && isset($last['message']) ? (string) $last['message'] : '';

    return qs_safe_error_message(
        new ErrorException(
            $raw !== '' ? $raw : 'copy() failed',
            0,
            E_WARNING,
            is_array($last) && isset($last['file']) ? (string) $last['file'] : __FILE__,
            is_array($last) && isset($last['line']) ? (int) $last['line'] : 0
        ),
        $context
    );
}
