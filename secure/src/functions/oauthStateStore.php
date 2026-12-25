<?php
/**
 * oauthStateStore.php — Server-side storage for the OAuth flow.
 *
 * Thin abstraction layer over the chosen storage medium. Current
 * implementation: PHP sessions (by design — see
 * docs/DESIGN_DECISIONS.md "OAuth state + session storage"). The
 * interface is intentionally tiny so a future swap to a file-based or
 * encrypted-at-rest backend stays a one-file change.
 *
 *
 * Two timescales:
 *
 *   Pre-auth state (~10 min, single-use)
 *     Generated at /auth/oauth/:provider/start, validated + consumed at
 *     /auth/oauth/:provider/callback. Stores the state token, PKCE
 *     verifier, provider id, and the requested returnTo URL.
 *
 *   Post-auth session (hours to days)
 *     Created after a successful callback. Maps an opaque sessionId
 *     (the value in the user's HttpOnly cookie) to the user record +
 *     provider tokens kept server-side. Tokens never reach JavaScript —
 *     this is the BFF (Backend-For-Frontend) custody pattern, by design
 *     (DESIGN_DECISIONS.md "OAuth token custody").
 *
 *
 * Lazy session_start():
 *
 *   PHP sessions activate globally on session_start(). We call it ONLY
 *   inside this helper, so non-auth page renders pay no cost. The
 *   internal helper _oauthEnsureSession() does the one-time setup
 *   (cookie attrs, session name) and short-circuits on repeat calls
 *   within the same request.
 *
 *
 * Function-level guard so commands can include this alongside other
 * helpers without double-declaration errors.
 */
// Only qs_project_cookie_name() is needed; it lives in requestRuntime.php so
// this file can travel into a production build.
require_once __DIR__ . '/requestRuntime.php'; // qs_project_cookie_name, QS_OAUTH_COOKIE


if (!defined('QS_OAUTH_STORE_FOLDER')) {
    /**
     * Where the store's session files are kept inside an installation, from the secure folder: a folder of the
     * store's own, which nothing else writes. A built site keeps them where its PHP keeps sessions.
     */
    define('QS_OAUTH_STORE_FOLDER', 'tmp/visitor-sessions');
    /**
     * How long a file of that folder may sit unused before it is removed (PHP's own collector, or the
     * installation's session-sweep tool): thirty days, longer than the longest record the store is handed.
     */
    define('QS_OAUTH_STORE_KEEP_SECONDS', 30 * 86400);
}

if (!function_exists('storeOAuthState')) {

/**
 * Ensure a PHP session is active for OAuth-related storage. Lazy: only
 * calls session_start() on the first invocation per request. Sets
 * cookie attrs to HttpOnly + Secure + SameSite=Lax so the session
 * cookie itself isn't a CSRF or XSS vector.
 *
 * The session name is namespaced (`qs_oauth_session`) so we don't
 * collide with any other session usage on the same host.
 *
 * Answers whether the store is open. It is not when PHP cannot open the session's
 * file: what is written in it then is kept nowhere (qs_oauth_store_open()).
 */
function _oauthEnsureSession(): bool {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    // Inside an installation (a project previewed at /p/<id>/) the files go to the store's own folder, with the
    // rules a session id is taken under pinned here: PHP's shared folder is collected at another application's
    // pace, and an id comes from the cookie alone, never from an address, and is never one a caller invented.
    if (defined('SECURE_FOLDER_PATH') && !defined('QS_BUILD_VERSION')) {
        $folder = SECURE_FOLDER_PATH . '/' . QS_OAUTH_STORE_FOLDER;
        if (!is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        if (is_dir($folder)) {
            session_save_path($folder);
            ini_set('session.gc_maxlifetime', (string) QS_OAUTH_STORE_KEEP_SECONDS);
        } else {
            // Kept in PHP's own folder then, where a sign-in still works: said in the log.
            _oauthStoreClosed();
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
    }
    session_name(QS_OAUTH_SESSION_COOKIE);
    session_set_cookie_params([
        'lifetime' => 0,       // session cookie (cleared on browser close;
                                // server-side TTL is independent and longer)
        'path'     => '/',
        'secure'   => _oauthIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $open = session_start();
    if (!$open) {
        _oauthStoreClosed();
    }
    // Initialise the two top-level buckets so callers can blind-write.
    if (!isset($_SESSION['oauth_state']) || !is_array($_SESSION['oauth_state'])) {
        $_SESSION['oauth_state'] = [];
    }
    if (!isset($_SESSION['oauth_session']) || !is_array($_SESSION['oauth_session'])) {
        $_SESSION['oauth_session'] = [];
    }
    return $open;
}

/**
 * Whether the store can keep a record: asked before a visitor is sent to a provider, whose
 * answer is checked against what the store kept, and when they come back.
 */
function qs_oauth_store_open(): bool {
    return _oauthEnsureSession();
}

/** Says in PHP's error log that PHP's account cannot use the folder the store is kept in. */
function _oauthStoreClosed(): void {
    // A build carries no dataFolders.php, and has no setup script to name.
    if (defined('SECURE_FOLDER_PATH') && !defined('QS_BUILD_VERSION')) {
        require_once __DIR__ . '/dataFolders.php'; // qs_data_folder_note
        qs_data_folder_note(QS_OAUTH_STORE_FOLDER);
        return;
    }
    error_log('QuickSite: PHP could not open a session for a visitor\'s sign-in, so nothing of it can be kept: give the account PHP runs as the right to write in the folder PHP keeps its sessions in (session.save_path).');
}

/**
 * Detect whether the current request arrived over HTTPS: the direct
 * `$_SERVER['HTTPS']` + port 443 signals, and a reverse proxy's
 * `X-Forwarded-Proto: https` only where the deployment declares QS_HTTPS_ONLY.
 *
 * Used to gate the `Secure` cookie attribute — browsers SILENTLY DROP
 * cookies marked `Secure` when the connection is plain HTTP, which
 * breaks the OAuth session round-trip in dev (state stored at /start
 * vanishes because the cookie was never accepted). Auto-detect keeps
 * dev (`http://local.quicksite`) working without sacrificing the
 * `Secure` attribute in production.
 *
 * The test itself is the served page's one scheme test, qs_request_is_https() (requestRuntime.php).
 */
function _oauthIsHttps(): bool {
    return qs_request_is_https();
}

/**
 * Which project owns the records written during THIS request.
 *
 * The store is one PHP session — `qs_oauth_session`, `path=/`, one save path —
 * so every site served from the same origin opens the same session file. Two
 * built sites deployed side by side therefore share this store. Isolation used
 * to rest entirely on each site reading only its own project-namespaced cookie
 * (`qsp_<id>_qs_oauth_user`): isolation by lookup key, never verified against the
 * record. Stamping the owner into the record and checking it on read gives that
 * boundary a second, explicit check.
 *
 * Path-scoping the cookie instead was considered and rejected: a built site
 * lives at `/`, so a path scope would only ever work
 * on the preview surface and would reintroduce a preview/production split.
 */
function _oauthProjectId(): string {
    return defined('PROJECT_NAME') ? (string) PROJECT_NAME : 'default';
}

/**
 * Does a stored record belong to the project serving this request?
 *
 * A record written before this binding existed carries no `project` key. It is
 * treated as belonging to nobody and refused, which logs those visitors out
 * once; the alternative — accepting an unstamped record — would leave exactly
 * the hole this closes open for the lifetime of every existing session.
 */
function _oauthRecordBelongsHere($entry): bool {
    return is_array($entry)
        && isset($entry['project'])
        && is_string($entry['project'])
        && $entry['project'] === _oauthProjectId();
}

/**
 * Store a pre-auth state record. Identified by `$id` (the value sent to
 * the provider as `state`); cleared on first read.
 */
function storeOAuthState(string $id, array $data, int $ttlSeconds): void {
    _oauthEnsureSession();
    $_SESSION['oauth_state'][$id] = [
        'data'       => $data,
        'expires_at' => time() + max(1, $ttlSeconds),
        'project'    => _oauthProjectId(),
    ];
}

/**
 * Read AND clear (single-use) a pre-auth state record. Returns null if
 * unknown, expired, or already consumed.
 */
function consumeOAuthState(string $id): ?array {
    _oauthEnsureSession();
    if (!isset($_SESSION['oauth_state'][$id])) {
        return null;
    }
    $entry = $_SESSION['oauth_state'][$id];
    // Another project's record is not ours to read OR to consume: consuming it
    // would let a co-tenant burn a neighbour's single-use CSRF state.
    if (!_oauthRecordBelongsHere($entry)) {
        return null;
    }
    unset($_SESSION['oauth_state'][$id]);
if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) < time()) {
        return null;
    }
    return is_array($entry['data'] ?? null) ? $entry['data'] : null;
}

/**
 * Create a post-auth session record. The caller owns `$sessionId`
 * generation (it becomes the value in the user's session cookie).
 * `$userData` is whatever the caller wants stored — typically `sub`,
 * `email`, `provider`, and the provider tokens.
 */
function storeOAuthSession(string $sessionId, array $userData, int $ttlSeconds): void {
    _oauthEnsureSession();
    $_SESSION['oauth_session'][$sessionId] = [
        'user'       => $userData,
        'expires_at' => time() + max(1, $ttlSeconds),
        'project'    => _oauthProjectId(),
    ];
}

/**
 * Look up a post-auth session by its id. Returns null if unknown or
 * expired. Does NOT consume — sessions persist until explicit clear
 * or expiry.
 */
function getOAuthSession(string $sessionId): ?array {
    _oauthEnsureSession();
    if (!isset($_SESSION['oauth_session'][$sessionId])) {
        return null;
    }
    $entry = $_SESSION['oauth_session'][$sessionId];
    // Belongs to another project on this origin: invisible here, and NOT
    // deleted — evicting a neighbour's record would let any co-tenant log out
    // the other site's visitors.
    if (!_oauthRecordBelongsHere($entry)) {
        return null;
    }
    if ((int) ($entry['expires_at'] ?? 0) < time()) {
        unset($_SESSION['oauth_session'][$sessionId]);
        return null;
    }
    return is_array($entry['user'] ?? null) ? $entry['user'] : null;
}

/**
 * Clear a post-auth session (logout). Idempotent — clearing a non-
 * existent session is not an error.
 */
function clearOAuthSession(string $sessionId): void {
    _oauthEnsureSession();
    // Only this project's own record. Logout must not be a way to evict a
    // co-tenant's session by guessing or replaying its id.
    if (isset($_SESSION['oauth_session'][$sessionId])
        && !_oauthRecordBelongsHere($_SESSION['oauth_session'][$sessionId])) {
        return;
    }
    unset($_SESSION['oauth_session'][$sessionId]);
}

/**
 * Template/PHP-side helper: does this request belong to a logged-in
 * OAuth user? Reads the project's namespaced OAuth cookie (the opaque sessionId set
 * by handleCallback), looks up the matching server-side record via
 * getOAuthSession, returns true when a non-expired record exists.
 *
 * Cheap to call repeatedly within a request — only loads the PHP
 * session once (lazy _oauthEnsureSession). Returns false on missing
 * cookie, missing record, or expired record.
 */
function isOAuthLoggedIn(): bool {
    // Namespaced per project — see qs_project_cookie_name().
    $__qsc     = qs_project_cookie_name(QS_OAUTH_COOKIE);
    $sessionId = isset($_COOKIE[$__qsc]) ? (string) $_COOKIE[$__qsc] : '';
    if ($sessionId === '') {
        return false;
    }
    return getOAuthSession($sessionId) !== null;
}

/**
 * Template/PHP-side helper: return the logged-in user's identity
 * fields, or null if no active OAuth session.
 *
 * **Identity-only exposure** — by design. The returned
 * array contains ONLY the fields a template legitimately needs to
 * render personalisation (`provider`, `sub`, `email`, `name`). The
 * access_token, refresh_token, token_expires_at, and scope are STRIPPED
 * before return: provider tokens stay in BFF custody (server-side
 * session record only), never reach the template layer. Templates that
 * need to act on the user's behalf (call a provider API, etc.) request
 * the action via a server-side endpoint that uses the token directly —
 * the token never has to leave the server.
 *
 * @return array{provider:string,sub:string,email:?string,name:?string}|null
 */
function getOAuthUser(): ?array {
    // Namespaced per project — see qs_project_cookie_name().
    $__qsc     = qs_project_cookie_name(QS_OAUTH_COOKIE);
    $sessionId = isset($_COOKIE[$__qsc]) ? (string) $_COOKIE[$__qsc] : '';
    if ($sessionId === '') {
        return null;
    }
    $record = getOAuthSession($sessionId);
    if ($record === null) {
        return null;
    }
    return [
        'provider' => isset($record['provider']) ? (string) $record['provider'] : '',
        'sub'      => isset($record['sub'])      ? (string) $record['sub']      : '',
        'email'    => isset($record['email'])    ? (string) $record['email']    : null,
        'name'     => isset($record['name'])     ? (string) $record['name']     : null,
    ];
}

/**
 * Prune any expired entries from both buckets. Best-effort housekeeping;
 * called opportunistically by storeOAuthState to keep the session record
 * from growing unbounded across long-running browser sessions.
 */
function _oauthPruneExpired(): void {
    _oauthEnsureSession();
    $now = time();
    foreach (['oauth_state', 'oauth_session'] as $bucket) {
        foreach ($_SESSION[$bucket] as $id => $entry) {
            if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) < $now) {
                unset($_SESSION[$bucket][$id]);
            }
        }
    }
}

} // end if (!function_exists('storeOAuthState'))
