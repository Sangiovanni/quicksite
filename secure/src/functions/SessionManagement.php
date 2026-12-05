<?php
/**
 * Session Lifecycle Management — the PHP session IS the session.
 *
 * You log in on arrival and the browser session holds the login. There is no
 * access token, no refresh token, no rotation, no family, and no server-side
 * token store: `$_SESSION` holds the user id, the user's session GENERATION
 * (the kill switch — see AuthManagement's qs_user_generation) and one
 * per-session TOKEN. Everything a session needs is in the session file PHP
 * already keys by its own cookie.
 *
 * THE PER-SESSION TOKEN is not a credential on its own. The cookie identifies
 * the session; the token proves the caller could READ a page of this session
 * (it is embedded at render time and sent back as `Authorization: Bearer`).
 * That pairing is what keeps the cookie-authenticated management API safe from
 * cross-site request forgery: a foreign page can make the browser SEND the
 * cookie, but it cannot read the token, and it cannot set an Authorization
 * header on a cross-origin request without a preflight this install refuses.
 * A leaked token alone therefore grants nothing — the old access token did.
 *
 * Cookie: name QSSESSID, HttpOnly, SameSite=Lax, path '/' so `/p/<id>/` (surface
 * B) receives it on the same origin, and Secure whenever the request reached the
 * site over HTTPS by the one scheme test (qs_request_is_https(): behind a proxy
 * ending HTTPS, the server's `HTTPS on` or the deployment's QS_HTTPS_ONLY). Lax rather than
 * Strict so arriving from a bookmark or an external link does not look like
 * being signed out; cross-site POSTs carry no cookie, and the Authorization
 * pairing above is the actual CSRF gate.
 *
 * Storage: PHP's own session files, in an install-local directory
 * (`secure/tmp/sessions`) rather than the shared system path — otherwise any
 * OTHER application on the same host garbage-collects QuickSite's sessions at
 * ITS gc_maxlifetime and users are signed out mid-work for no visible reason.
 *
 * OWNING the save path is also what makes the two hygiene rules below sound.
 *
 *   1. A READ never mints. `session.use_strict_mode=1` closes session fixation
 *      (an id the caller invented is never adopted) but it does not mean "no
 *      session" — it means "mint a fresh one instead", and minting WRITES A
 *      FILE. A client that ignores Set-Cookie therefore left one empty session
 *      file per request behind, with no account and no credential: an
 *      unauthenticated disk-consumption primitive. So a read-mode boot now
 *      declines outright unless the id names a file that already exists.
 *   2. QuickSite sweeps its own store. PHP's GC cannot: it runs on 0.1% of
 *      session starts and its lifetime is pinned to the LONGEST thing this
 *      install promises (remember-me, 30 days), because one gc_maxlifetime has
 *      to cover every session here. QuickSite knows a session is dead long
 *      before that — its own idle check is what actually expires one — so it
 *      collects on its own rule (qs_session_sweep).
 *
 * Both rules read the store as `sess_<id>` files, which is PHP's `files`
 * handler and nothing else. That coupling is deliberate and checked at the one
 * place it matters (qs_session_file_path returns null for any other handler, and
 * both rules degrade to their pre-existing behaviour when it does).
 *
 * This file ALSO holds the login-attempt and registration flood controls. They
 * are brute-force protection, entirely independent of how a session is carried,
 * and they were never part of the token machinery — deleting them with it would
 * remove the only backstop against password guessing.
 */

// The one scheme test (qs_request_is_https()), which every cookie's Secure asks.
require_once __DIR__ . '/requestRuntime.php';

/** The session cookie name — deliberately not PHP's default. */
const QS_SESSION_COOKIE = 'QSSESSID';

/**
 * The two notes the admin panel's account-creating forms leave in the visitor's
 * session for the login page. Each holds a username, and both end at the next
 * sign-in in that browser (qs_session_establish). They differ in what the login
 * page does with them before that:
 *
 *   QS_REGISTER_FLASH — the username self-registration ASSIGNED. The person never
 *     chose it, so the login page shows it on every visit until a sign-in
 *     succeeds: a reload or a mistyped password must not lose the only copy. It
 *     also ends QS_REGISTER_FLASH_TTL after it was written, on a clock of its own
 *     (QS_REGISTER_FLASH_AT, the time it was written): a sign-in made in another
 *     browser cannot leave it showing indefinitely, and no visit makes it last
 *     longer. See qs_register_note().
 *   QS_SETUP_FLASH — the username the first-run page created. The operator typed
 *     it, so the login page shows it once.
 *
 * Both are written into a session id minted for the purpose — the forms
 * regenerate the id first — so no id that anyone held before can read one.
 */
const QS_REGISTER_FLASH    = 'qs_register_flash';
const QS_REGISTER_FLASH_AT = 'qs_register_flash_at';
const QS_SETUP_FLASH       = 'qs_setup_flash';

/**
 * How long the assigned-username note lives after the registration that wrote
 * it: 24 hours. A convention, not a setting — long enough to come back to the
 * login page later the same day, short enough that a browser someone walked away
 * from stops showing it.
 */
const QS_REGISTER_FLASH_TTL = 86400;

/**
 * Session knobs from auth.php (all optional, safe defaults).
 *
 * idle_ttl     — seconds of inactivity after which a session stops being
 *                accepted (the session's own lifetime; sliding, refreshed as
 *                the caller works).
 * remember_ttl — how long the "remember me" cookie survives a browser restart.
 *                Without it the cookie dies with the browser session.
 * sweep_divisor — 1-in-N chance that a login also sweeps the session store
 *                (0 = never; the operator CLI still works). Logins are rare and
 *                already write to disk, which is why the sweep rides one rather
 *                than every request — PHP's own gc_probability/gc_divisor idiom,
 *                with a divisor sized for logins instead of session starts. The
 *                sweep runs once the login has been answered, never before it
 *                (qs_session_sweep_maybe).
 *
 * Every key is optional and absent means the default: an auth.php written
 * before a key existed keeps working.
 *
 * @return array{idle_ttl:int, remember_ttl:int, sweep_divisor:int}
 */
function qs_session_config(): array {
    $cfg = loadAuthConfig()['authentication']['session'] ?? [];
    return [
        'idle_ttl'      => max(300, (int)($cfg['idle_ttl'] ?? 86400)),
        'remember_ttl'  => max(3600, (int)($cfg['remember_ttl'] ?? 2592000)),
        'sweep_divisor' => max(0, (int)($cfg['sweep_divisor'] ?? 10)),
    ];
}

/** Where PHP writes this install's session files (see the file header). */
function qs_session_save_path(): string {
    return SECURE_FOLDER_PATH . '/tmp/sessions';
}

/**
 * The file PHP would keep session $id in, or null when this install is not
 * using the `files` handler.
 *
 * The null case is the whole point of the function existing. Reading the store
 * as files is an assumption, and an assumption that is wrong in a way nobody
 * would notice quickly: if a deployment sets session.save_handler to redis or
 * memcached, "no file" would mean "no session" and EVERY caller would be
 * treated as signed out. Callers therefore ask, and fall back to the old
 * unconditional behaviour when the answer is null.
 *
 * $id is already shape-checked by qs_session_id_shape_ok — no dots, no
 * separators — so it cannot compose a path of its own.
 */
function qs_session_file_path(string $id): ?string {
    if (ini_get('session.save_handler') !== 'files') {
        return null;
    }
    return qs_session_save_path() . '/sess_' . $id;
}

/**
 * Is this cookie value shaped like a session id at all? A junk value would make
 * PHP mint (and write) a brand-new empty session for a caller who has none —
 * cheap litter, but avoidable. Matches PHP's own id alphabets across the
 * supported hash/bits-per-character settings, plus the ',' and '-' used by
 * base64-ish ids.
 */
function qs_session_id_shape_ok(string $id): bool {
    return preg_match('/^[A-Za-z0-9,-]{16,128}$/D', $id) === 1;
}

/**
 * Configure and start the session. Returns false when there is nothing to open
 * (read mode with no session behind the cookie) — the caller is simply
 * anonymous.
 *
 * $forWrite=false starts with read_and_close: the data is read and the session
 * file is released immediately, so concurrent admin requests never serialize
 * behind each other's session lock, AND session_status() falls back to NONE so
 * a later session on the same request (the author's-site OAuth state store
 * names its own) can start cleanly.
 *
 * A READ NEVER MINTS. Reading a session that does not exist has no result worth
 * having — there is nothing to read — but session_start() would still create
 * one, write its file and send a Set-Cookie, because strict mode's answer to an
 * unknown id is "mint a fresh one", not "decline". So read mode declines here
 * instead, and only a deliberate write (logging in, storing a language choice,
 * setting a one-shot flash) ever creates a session. See the file header.
 *
 * WRITE mode is unchanged: it must be able to create, and every caller that
 * wants "open it, but do not invent one" asks qs_session_present() first.
 */
function qs_session_boot(bool $forWrite): bool {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true; // already open for this request (admin page flow)
    }
    if (!$forWrite && !qs_session_present()) {
        return false;
    }

    $knobs = qs_session_config();
    $dir   = qs_session_save_path();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir)) {
        session_save_path($dir);
    }
    // PHP's own GC must outlive the longest thing we promise; our own idle
    // check below is what actually expires a session.
    ini_set('session.gc_maxlifetime', (string)max($knobs['idle_ttl'], $knobs['remember_ttl']));
    ini_set('session.use_strict_mode', '1'); // never adopt a caller-invented id
    // The id travels in the cookie and nowhere else — pinned rather than taken
    // from php.ini. A host that accepted ids from the URL would let a plain link
    // hand a visitor a session its sender holds, and the sender would then read
    // whatever the panel writes into it (the login page's notes, for one).
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name(QS_SESSION_COOKIE);
    session_set_cookie_params(qs_session_cookie_params(0));

    // Silenced deliberately: a stray PHP warning (headers already sent on a
    // late call) would land INSIDE a JSON response body. Failure is reported by
    // the return value, which every caller checks.
    $opened = @session_start($forWrite ? [] : ['read_and_close' => true]);
    if ($opened && $forWrite) {
        qs_session_remember_refresh();
    }
    return $opened;
}

/**
 * Send the session cookie for the open session: $lifetime seconds from now, or
 * 0 for a cookie that dies with the browser session. Sent again with the same
 * name, it replaces the browser's copy — a browser keeps the last one it is
 * given.
 */
function qs_session_cookie_send(int $lifetime): void {
    if (headers_sent()) {
        return;
    }
    $params = qs_session_cookie_params($lifetime);
    $params['expires'] = $lifetime > 0 ? time() + $lifetime : 0;
    unset($params['lifetime']);
    setcookie(QS_SESSION_COOKIE, session_id(), $params);
}

/**
 * Keep a "remember me" cookie's lifetime when its session is opened for writing.
 *
 * PHP sends the session cookie again when one request opens the session a
 * second time — every panel page reads the session to see who is signed in,
 * then opens it for writing (the admin language) — and it sends it with the
 * lifetime the session was started with, 0. Without this, a remembered sign-in
 * held a browser-session cookie from the first page after it, and "remember me"
 * never survived a browser restart.
 *
 * So an open session that was remembered, and is still within its idle limit,
 * gets its cookie again after PHP's, with remember_ttl from now: the cookie
 * lasts that long after the last visit. A session past idle_ttl is refused
 * anyway, and its cookie is not renewed. Nothing on the server changes: the
 * session's own idle limit is the same.
 */
function qs_session_remember_refresh(): void {
    if (empty($_SESSION['qs_remember']) || !isset($_SESSION['qs_uid'])) {
        return;
    }
    $knobs = qs_session_config();
    $seen  = (int)($_SESSION['qs_seen'] ?? 0);
    if ($seen <= 0 || time() - $seen > $knobs['idle_ttl']) {
        return;
    }
    qs_session_cookie_send($knobs['remember_ttl']);
}

/**
 * Is there a session to open at all? A write-mode boot creates one when there
 * is not, which is right for login and wrong for everything else — destroy,
 * touch, restamp and every read use this so they never mint an empty session
 * (and a Set-Cookie) for a caller who has none.
 *
 * "Has none" means BOTH halves: no cookie, a cookie that is not shaped like a
 * session id, or a cookie naming a session that does not exist on disk. The
 * third case is the one that mattered — it is the only one a caller can produce
 * over and over, since a browser adopts the id it is handed and stops asking,
 * while a script that ignores Set-Cookie asks forever.
 */
function qs_session_present(): bool {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    $cookie = $_COOKIE[QS_SESSION_COOKIE] ?? null;
    if (!is_string($cookie) || !qs_session_id_shape_ok($cookie)) {
        return false;
    }
    $file = qs_session_file_path($cookie);
    // Non-files handler: we cannot see the store, so answer as before and let
    // session_start() decide. Never report "absent" on a store we cannot read.
    return $file === null || is_file($file);
}

/**
 * The session cookie's attributes. $lifetime 0 = dies with the browser session
 * ("remember me" off).
 */
function qs_session_cookie_params(int $lifetime): array {
    return [
        'lifetime' => $lifetime,
        'path'     => '/', // surface B lives at /p/<id>/ on the same origin
        'secure'   => qs_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/** Drop the memoised snapshot after anything that changes the session. */
function qs_session_cache_reset(): void {
    $GLOBALS['__qs_session_snapshot'] = null;
    unset($GLOBALS['__qs_session_snapshot_done']);
}

/**
 * The current session's QuickSite state, or null when there is none.
 *
 * Read-only and side-effect-free for the caller: when the session was not
 * already open it is read with read_and_close and $_SESSION is put back exactly
 * as it was found, so a page that later runs its OWN session (the author's-site
 * OAuth store) is unaffected.
 *
 * @return array{uid:string, gen:int, token:string, seen:int, remember:bool}|null
 */
function qs_session_snapshot(): ?array {
    if (!empty($GLOBALS['__qs_session_snapshot_done'])) {
        return $GLOBALS['__qs_session_snapshot'];
    }
    $GLOBALS['__qs_session_snapshot_done'] = true;
    $GLOBALS['__qs_session_snapshot'] = null;

    if (session_status() === PHP_SESSION_ACTIVE) {
        $GLOBALS['__qs_session_snapshot'] = qs_session_extract($_SESSION);
        return $GLOBALS['__qs_session_snapshot'];
    }

    $hadSession = isset($GLOBALS['_SESSION']);
    $prior      = $hadSession ? $_SESSION : null;
    if (!qs_session_boot(false)) {
        return null;
    }
    $GLOBALS['__qs_session_snapshot'] = qs_session_extract($_SESSION);
    // read_and_close leaves $_SESSION populated with OUR data; hand the global
    // back in the state we found it.
    if ($hadSession) {
        $_SESSION = $prior;
    } else {
        unset($GLOBALS['_SESSION']);
    }
    return $GLOBALS['__qs_session_snapshot'];
}

/**
 * Pull the QuickSite keys out of a session array, or null when it holds no
 * login. Shape-checked: a half-written session is not a login.
 */
function qs_session_extract(array $data): ?array {
    $uid   = $data['qs_uid'] ?? null;
    $token = $data['qs_token'] ?? null;
    if (!is_string($uid) || $uid === '' || !is_string($token) || $token === '') {
        return null;
    }
    return [
        'uid'      => $uid,
        'gen'      => (int)($data['qs_gen'] ?? 0),
        'token'    => $token,
        'seen'     => (int)($data['qs_seen'] ?? 0),
        'remember' => !empty($data['qs_remember']),
    ];
}

/**
 * Log a user in: a fresh session id (never reuse the pre-login one — that is
 * the session-fixation rule), the identity, the generation stamp that the kill
 * switch compares against, and the per-session token the pages embed.
 *
 * @return string the per-session token
 */
function qs_session_establish(string $userId, int $generation, bool $remember): string {
    qs_session_boot(true);
    session_regenerate_id(true); // fresh id on privilege change; old file deleted

    // A sign-in ends the login page's notes (see QS_REGISTER_FLASH), whichever
    // door it comes through — the panel form or the `login` command — as long as
    // it carries this browser's session. Regenerating the id carries $_SESSION
    // over, so without this a signed-in session would keep a username it no
    // longer needs, and would show it again on the login page if it later idled
    // out instead of being signed out.
    unset($_SESSION[QS_REGISTER_FLASH], $_SESSION[QS_REGISTER_FLASH_AT], $_SESSION[QS_SETUP_FLASH]);

    $token = bin2hex(random_bytes(32));
    $_SESSION['qs_uid']      = $userId;
    $_SESSION['qs_gen']      = $generation;
    $_SESSION['qs_token']    = $token;
    $_SESSION['qs_seen']     = time();
    $_SESSION['qs_remember'] = $remember;

    // session_regenerate_id already emitted the cookie with the params the
    // session was started with (lifetime 0). "Remember me" needs a longer one,
    // and session_set_cookie_params refuses to run while a session is active —
    // so re-emit the cookie explicitly. Same name and id: the browser keeps the
    // last Set-Cookie for a name, which is this one. Later requests keep that
    // lifetime through qs_session_remember_refresh().
    qs_session_cookie_send($remember ? qs_session_config()['remember_ttl'] : 0);

    qs_session_cache_reset();

    // Opportunistic housekeeping, on a die (qs_session_sweep_maybe). A login is
    // the right host: infrequent, already writing, and it needs nothing an
    // operator has to remember. A hit only SCHEDULES the sweep: it runs at the
    // end of the request, once this session is saved and the response is
    // complete, so it can neither delay nor change the login that triggered it.
    qs_session_sweep_maybe();

    return $token;
}

/**
 * Leave the username self-registration assigned for this browser's login page,
 * with the time it was written — the note's own clock (see QS_REGISTER_FLASH).
 * The caller holds a write session whose id it has just regenerated.
 */
function qs_register_note_set(string $username): void {
    $_SESSION[QS_REGISTER_FLASH]    = $username;
    $_SESSION[QS_REGISTER_FLASH_AT] = time();
}

/**
 * The username self-registration left for the login page, or '' when there is
 * none to show.
 *
 * A note older than QS_REGISTER_FLASH_TTL is dropped here instead of shown, and
 * so is one without a readable time — a note of unknown age is not shown. Its
 * clock is the time written beside it, which nothing but a new registration
 * rewrites: visiting the login page, however often, does not make it last
 * longer. (The session FILE is re-dated by every visit that opens it for
 * writing; only the store's sweep reads that date.)
 */
function qs_register_note(): string {
    $username = $_SESSION[QS_REGISTER_FLASH] ?? null;
    $written  = $_SESSION[QS_REGISTER_FLASH_AT] ?? null;
    if (is_string($username) && $username !== ''
        && is_int($written) && time() - $written <= QS_REGISTER_FLASH_TTL) {
        return $username;
    }
    unset($_SESSION[QS_REGISTER_FLASH], $_SESSION[QS_REGISTER_FLASH_AT]);
    return '';
}

/**
 * Re-stamp THIS session with a new generation, so a bump that was meant to end
 * the user's OTHER sessions does not also end the one that asked for it. This
 * is the "revoke my other sessions but not the one I am using" half of a
 * password change: bump, then re-stamp.
 */
function qs_session_restamp(int $generation): void {
    if (!qs_session_present()) {
        return;
    }
    $alreadyOpen = session_status() === PHP_SESSION_ACTIVE;
    if (!$alreadyOpen && !qs_session_boot(true)) {
        return;
    }
    if (isset($_SESSION['qs_uid'])) {
        $_SESSION['qs_gen'] = $generation;
    }
    if (!$alreadyOpen) {
        session_write_close();
    }
    qs_session_cache_reset();
}

/**
 * End THIS session: data, file and cookie. Other sessions of the same user are
 * untouched — bumping the user's generation is what ends those (see
 * qs_user_bump_generation).
 */
function qs_session_destroy(): void {
    // The cookie name rather than session_name(): this has to be able to expire
    // a cookie without a session ever being opened (the case just below), and
    // boot() always names the session after the same constant anyway.
    $expireCookie = static function (): void {
        if (headers_sent()) {
            return;
        }
        $params = qs_session_cookie_params(0);
        $params['expires'] = time() - 3600;
        unset($params['lifetime']);
        setcookie(QS_SESSION_COOKIE, '', $params);
    };

    if (!qs_session_present() || !qs_session_boot(true)) {
        // Nothing to destroy. If the caller presented a cookie anyway it names
        // a session that is gone — swept, expired, or never real — so expire it
        // rather than leaving the browser to keep sending a dead pointer.
        if (isset($_COOKIE[QS_SESSION_COOKIE])) {
            $expireCookie();
        }
        return;
    }
    $_SESSION = [];
    $expireCookie();
    @session_destroy();
    qs_session_cache_reset();
}

/**
 * Slide the idle window forward. Called lazily — only once the stamp is older
 * than a tenth of the idle TTL — so an ordinary request stays a lock-free read
 * and a long working session still never expires under the user.
 *
 * @return bool whether the idle window was pushed back
 */
function qs_session_touch(): bool {
    if (headers_sent() || !qs_session_present()) {
        return false; // a write here could need a Set-Cookie we can no longer send
    }
    $alreadyOpen = session_status() === PHP_SESSION_ACTIVE;
    if (!$alreadyOpen && !qs_session_boot(true)) {
        return false;
    }
    if (!isset($_SESSION['qs_uid'])) {
        return false;
    }
    $_SESSION['qs_seen'] = time();
    if (!$alreadyOpen) {
        session_write_close();
    }
    qs_session_cache_reset();
    return true;
}

// ============================================================================
// Session store sweep — QuickSite collects on ITS OWN rule (see the file
// header for why PHP's GC cannot). Two entries, by design:
//   - opportunistically after a LOGIN has been answered, on a 1-in-N die
//     (qs_session_sweep_maybe);
//   - explicitly from the operator's script (secure/tools/session-sweep.php).
//
// NOT a routed command, deliberately. Clearing the session store is
// installation-wide and has no principal to authorize it: a per-project role
// cannot mean "sign out everyone on this server", and there is no
// installation-wide tier, on purpose. The credential for this is filesystem
// access, which is strictly more power than any role could grant.
// ============================================================================

/** A 0-byte session file is only ever transient for the instant between
 *  creation and first write. This grace is that instant, generously rounded —
 *  it exists so a session being created right now is never swept, and for no
 *  other reason. */
const QS_SESSION_SWEEP_EMPTY_GRACE = 3600;

/** Safety valve, not a tuning knob: bounds one pass over a pathologically large
 *  store (the 5393 files that prompted this work would fit ~4 times over). A
 *  capped pass records how far it got (QS_SESSION_SWEEP_POSITION_FILE) and the
 *  next pass starts there, so successive passes reach every file however many
 *  there are. */
const QS_SESSION_SWEEP_MAX_FILES = 20000;

/** How far through the store the last pass got, kept in the store itself. Its
 *  name does not start with `sess_`, so neither PHP's own collector nor the sweep
 *  ever takes it for a session. It is also the lock that lets one pass run at a
 *  time, and it is read and written only while that lock is held. */
const QS_SESSION_SWEEP_POSITION_FILE = 'sweep-position.json';

/**
 * Delete session files this install can prove are worthless, and leave
 * everything else alone. Returns a report; never throws.
 *
 * THREE RULES, each with its own reason to be sound:
 *
 *  1. EMPTY (0 bytes), older than the grace above → gone. An empty file holds
 *     no session for anybody, QuickSite or otherwise. This is the litter the
 *     read-mode fix stops producing, and the only rule that acts quickly.
 *  2. Holds a QUICKSITE LOGIN (a `qs_uid` key), last seen longer ago than
 *     `idle_ttl` → gone. This is not a new policy: it is exactly the session
 *     qs_session_auth() already refuses. The file is the last thing left of a
 *     session that stopped being accepted.
 *  3. Holds NO QuickSite login (an anonymous language preference, or another
 *     component's session sharing this save path — the author's-site OAuth
 *     state store starts its own session and inherits the path when QuickSite
 *     booted first), last WRITTEN longer ago than max(idle_ttl, remember_ttl)
 *     → gone. That bar is the longest lifetime this install promises anything,
 *     and it is exactly the gc_maxlifetime PHP is configured with here — so
 *     this rule only ever collects what PHP itself already considers
 *     collectable, and can never outrace a foreign session's own expiry.
 *
 * Anything else is left alone. The sweep is allowed to be slow to notice; it is
 * not allowed to be wrong.
 *
 * CHEAP BY CONSTRUCTION. Every file costs one stat. Contents are read only for
 * a file already stale by mtime, which on a healthy store is none of them:
 * `qs_seen` is written into the file, so the file's mtime is never older than
 * its own `qs_seen`, and a fresh mtime therefore proves a fresh session without
 * opening it.
 *
 * NEVER RACES A LIVE WRITE. A candidate is only removed while this process
 * holds a non-blocking exclusive flock on it — the same lock PHP's own files
 * handler takes for the duration of a write-mode request — and its stats are
 * re-read under that lock, so a file that was rewritten between the scan and
 * the delete is re-judged rather than removed on stale evidence.
 *
 * EACH PASS CONTINUES THE LAST. A pass examines at most
 * QS_SESSION_SWEEP_MAX_FILES files. One that stops there records how many files
 * it walked past and left in place, and the next pass skips that many — by
 * name, without a stat — before it examines anything; a pass that reaches the
 * end of the listing records 0, so the one after starts at the top again. On a
 * store under the cap every pass therefore covers the whole store, and above it
 * successive passes reach every file, wherever it sits in the listing. Files
 * other processes create or delete meanwhile can shift a pass's starting point
 * by as many files; whatever one cycle steps over, the next cycle reaches.
 * Which files a pass examines never changes what it removes: the three rules
 * above decide that, file by file.
 *
 * ONE PASS AT A TIME. The position file is also the pass's lock, taken without
 * waiting: a pass that finds it held does nothing and reports `busy`, because
 * another pass is already doing this work. A store whose position file cannot be
 * opened is swept from the top, as if it had none. A dry run reads the position
 * and never moves it; it writes nothing at all, so it creates no position file
 * either, and it shares the lock with other dry runs.
 *
 * @param bool     $dryRun report what would go, delete nothing
 * @param int|null $now    injectable clock (tests); null = time()
 * @return array{examined:int, removed:int, bytes:int, empty:int, idle:int,
 *               foreign:int, locked:int, capped:bool, busy:bool, from:int,
 *               next:int, seconds:float, removed_files:array<int,string>}
 *               `from` is where this pass started (files skipped), `next` where
 *               the next one will.
 */
function qs_session_sweep(bool $dryRun = false, ?int $now = null): array {
    $started = microtime(true);
    $now     = $now ?? time();
    $knobs   = qs_session_config();
    $idleTtl = $knobs['idle_ttl'];
    $longest = max($knobs['idle_ttl'], $knobs['remember_ttl']);

    $report = ['examined' => 0, 'removed' => 0, 'bytes' => 0, 'empty' => 0,
               'idle' => 0, 'foreign' => 0, 'locked' => 0, 'capped' => false,
               'busy' => false, 'from' => 0, 'next' => 0,
               'seconds' => 0.0, 'removed_files' => []];

    $dir = qs_session_save_path();
    // Only this install's own store, and only the files handler. A store we
    // cannot read as files is a store we must not guess about.
    if (ini_get('session.save_handler') !== 'files' || !is_dir($dir)) {
        $report['seconds'] = round(microtime(true) - $started, 4);
        return $report;
    }

    // One pass at a time (see the docblock): the position file is the lock. A
    // dry run changes nothing, not even by creating that file: it opens an
    // existing one read-only and shares the lock.
    $position = $dir . '/' . QS_SESSION_SWEEP_POSITION_FILE;
    if ($dryRun) {
        $state = is_file($position) ? @fopen($position, 'rb') : false;
    } else {
        $state = @fopen($position, 'c+');
    }
    if ($state !== false && !@flock($state, ($dryRun ? LOCK_SH : LOCK_EX) | LOCK_NB)) {
        fclose($state);
        $report['busy'] = true;
        $report['seconds'] = round(microtime(true) - $started, 4);
        return $report;
    }
    $from = $state !== false ? qs_session_sweep_position($state) : 0;
    $report['from'] = $from;

    $dh = @opendir($dir);
    if ($dh === false) {
        if ($state !== false) {
            flock($state, LOCK_UN);
            fclose($state);
        }
        $report['seconds'] = round(microtime(true) - $started, 4);
        return $report;
    }

    $skipped = 0;
    while (($entry = readdir($dh)) !== false) {
        if (strncmp($entry, 'sess_', 5) !== 0) {
            continue; // not a session file (the position file, ., ..)
        }
        if ($skipped < $from) {
            $skipped++; // examined by an earlier pass of this cycle
            continue;
        }
        if ($report['examined'] >= QS_SESSION_SWEEP_MAX_FILES) {
            $report['capped'] = true;
            break;
        }
        $report['examined']++;

        $file  = $dir . '/' . $entry;
        $size  = @filesize($file);
        $mtime = @filemtime($file);
        if ($size === false || $mtime === false) {
            continue; // vanished mid-scan, or unreadable — not ours to force
        }

        // Pre-filter on mtime alone: a file written within the idle window
        // cannot hold an idle-dead session (mtime >= qs_seen, always), and a
        // 0-byte file inside the grace may be one being created right now.
        if ($size === 0) {
            if ($now - $mtime <= QS_SESSION_SWEEP_EMPTY_GRACE) {
                continue;
            }
        } elseif ($now - $mtime <= $idleTtl) {
            continue;
        }

        $verdict = qs_session_sweep_consider($file, $now, $idleTtl, $longest, $dryRun);
        if ($verdict === null) {
            $report['foreign']++;  // alive, or not ours to judge
            continue;
        }
        if ($verdict === 'locked') {
            $report['locked']++;
            continue;
        }
        $report[$verdict]++; // 'empty' | 'idle'
        $report['bytes'] += $size;
        $report['removed']++;
        if (count($report['removed_files']) < 20) {
            $report['removed_files'][] = $entry;
        }
    }
    closedir($dh);

    // Where the next pass starts: past every file this cycle has walked and
    // left in place, or back at the top once a pass has reached the end.
    $report['next'] = $report['capped']
        ? $skipped + $report['examined'] - $report['removed']
        : 0;
    if ($state !== false) {
        if (!$dryRun) {
            ftruncate($state, 0);
            rewind($state);
            fwrite($state, (string) json_encode(['next' => $report['next']]));
            fflush($state);
        }
        flock($state, LOCK_UN);
        fclose($state);
    }

    $report['seconds'] = round(microtime(true) - $started, 4);
    return $report;
}

/**
 * The position a pass starts from, read from the open, locked position file.
 * Anything but a positive whole number — a new file, an empty one, one a crash
 * cut short — reads as 0: the pass starts at the top, which costs one pass and
 * never skips a file that would otherwise be reached.
 *
 * @param resource $state
 */
function qs_session_sweep_position($state): int {
    rewind($state);
    $data = json_decode((string) stream_get_contents($state), true);
    $next = is_array($data) ? ($data['next'] ?? 0) : 0;
    return is_int($next) && $next > 0 ? $next : 0;
}

/**
 * Judge one candidate under an exclusive lock and, unless this is a dry run,
 * remove it there and then. Returns 'empty' or 'idle' when the file was judged
 * dead, 'locked' when another process owns it, and null when it is alive or not
 * ours to judge.
 *
 * Judging and deleting are one step on purpose: the lock is what makes the
 * verdict current, so acting on it anywhere else would be acting on evidence
 * about a moment that has passed. The scan's own stats are re-read here for the
 * same reason.
 *
 * The unlink is attempted while the lock is held — on POSIX that is the version
 * with no window between deciding and acting. Windows refuses to unlink a file
 * this process still has open, so it gets a second attempt after the handle is
 * closed; that window is bounded by the fact that the file was already judged
 * dead by content AND by age.
 */
function qs_session_sweep_consider(
    string $file, int $now, int $idleTtl, int $longest, bool $dryRun
): ?string {
    $fh = @fopen($file, 'rb');
    if ($fh === false) {
        return null; // gone, or held open in a way we may not touch
    }
    if (!@flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'locked'; // a request owns this session right now
    }

    $verdict = null;
    clearstatcache(true, $file);
    $size  = @filesize($file);
    $mtime = @filemtime($file);
    if ($size !== false && $mtime !== false) {
        if ($size === 0) {
            // Rule 1 — holds nothing, for anybody.
            $verdict = ($now - $mtime > QS_SESSION_SWEEP_EMPTY_GRACE) ? 'empty' : null;
        } else {
            $raw = @stream_get_contents($fh);
            if (is_string($raw) && $raw !== '') {
                if (strpos($raw, 'qs_uid') === false) {
                    // Rule 3 — no QuickSite login in it. Only collectable past
                    // the longest lifetime this install promises anything.
                    $verdict = ($now - $mtime > $longest) ? 'idle' : null;
                } else {
                    // Rule 2 — QuickSite's own idle rule, read off the session.
                    // Tolerant of the serialize_handler in use: the `php`
                    // default writes the key then `i:123;`, `php_serialize`
                    // quotes the key, `php_binary` length-prefixes it. An
                    // unparseable stamp falls back to mtime, so a session is
                    // never deleted on a guess.
                    $seen = $mtime;
                    if (preg_match('/qs_seen[^0-9-]{0,6}i:(-?\d+)/', $raw, $m) === 1
                        && (int)$m[1] > 0) {
                        $seen = (int)$m[1];
                    }
                    $verdict = ($now - $seen > $idleTtl) ? 'idle' : null;
                }
            }
        }
    }

    $removed = false;
    if ($verdict !== null && !$dryRun) {
        $removed = @unlink($file);
    }
    @flock($fh, LOCK_UN);
    fclose($fh);
    if ($verdict !== null && !$dryRun && !$removed && is_file($file)) {
        @unlink($file); // Windows: the handle had to be closed first
    }
    return $verdict;
}

/**
 * Roll the 1-in-N die for a login and, on a hit, schedule one sweep for the end
 * of this request (qs_session_sweep_after_response). Called by
 * qs_session_establish(): a login is the right host — infrequent, already
 * writing to disk, and it needs no scheduler, no cron entry and nothing for an
 * operator to remember. `sweep_divisor` = 0 disables it entirely (the CLI entry
 * still works).
 *
 * It never sweeps here. The login it rides is waiting for its answer, and a
 * pass over a large store takes seconds.
 */
function qs_session_sweep_maybe(): void {
    $divisor = qs_session_config()['sweep_divisor'];
    if ($divisor <= 0) {
        return;
    }
    if ($divisor > 1 && random_int(1, $divisor) !== 1) {
        return;
    }
    if (!empty($GLOBALS['__qs_session_sweep_scheduled'])) {
        return; // one sweep per request, however many logins it holds
    }
    $GLOBALS['__qs_session_sweep_scheduled'] = true;
    register_shutdown_function('qs_session_sweep_after_response');
}

/**
 * The scheduled sweep, run as a shutdown function: after the login's response
 * has been written, and only once it is complete. In this order:
 *
 *  1. The session the login opened is saved and released. PHP would do that
 *     only after every shutdown function, so the browser's next request — the
 *     page a panel sign-in redirects to — would wait on the session's lock for
 *     the whole sweep.
 *  2. The response is completed (qs_session_response_complete).
 *  3. The sweep.
 *
 * A response that cannot be completed first is not swept behind: the login
 * keeps its answer, and the next login rolls the die again. Nothing the sweep
 * does can reach a response completed before it — it writes no output, and an
 * error raised in it comes after the caller already has its answer.
 */
function qs_session_sweep_after_response(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (!qs_session_response_complete()) {
        return;
    }
    ignore_user_abort(true);
    qs_session_sweep();
}

/**
 * Hand the client the whole of this request's response now, while the script
 * goes on running. True when that was done, false when it cannot be.
 *
 *  - PHP-FPM: fastcgi_finish_request(); LiteSpeed: litespeed_finish_request().
 *    Each ends the request for the client and keeps the script running.
 *  - Any other server (mod_php, CGI), only while nothing has been sent: the
 *    whole response is then still in PHP's output buffers, so its exact length
 *    is known. It goes out with that `Content-Length` and `Connection: close`,
 *    and the client has its complete answer once those bytes arrive. Refused
 *    when a buffer changes what passes through it (compression, a callback) or
 *    cannot be removed — the length would then be the wrong one.
 *  - Otherwise false: a response already written straight out, with no length
 *    (ApiResponse::send() writes that way), ends only when the request does.
 */
function qs_session_response_complete(): bool {
    if (function_exists('fastcgi_finish_request')) {
        return fastcgi_finish_request();
    }
    if (function_exists('litespeed_finish_request')) {
        return litespeed_finish_request();
    }
    if (headers_sent()) {
        return false;
    }
    foreach (ob_get_status(true) as $buffer) {
        if (($buffer['name'] ?? '') !== 'default output handler'
            || !((int)($buffer['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE)) {
            return false;
        }
    }
    $body = '';
    while (ob_get_level() > 0) {
        $body = (string)ob_get_contents() . $body; // innermost first
        ob_end_clean();
    }
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    flush();
    return true;
}

// ============================================================================
// Login throttle (brute-force backoff) — a small state file with flock +
// temp/rename discipline, holding two counts. One is keyed by sha256 of the
// lowercased login identifier (the USERNAME): the raw identifier never sits in
// the state file. A plain digest, so it hides a name from a glance, not from
// enumeration — the file's reader is whoever can already read users.php. The
// other is keyed by the caller's ADDRESS (qs_client_address_key(), hashed the
// same way), so one machine trying many usernames is slowed as well.
//
// Independent of the session model: this is what makes password guessing
// expensive, and every attempt is admitted through it before any credential is
// checked.
// ============================================================================

/** Hash a throttle key. Keys are identifiers and IPs — never stored in clear. */
function qs_throttle_hash(string $value): string {
    return hash('sha256', $value);
}

function qs_login_throttle_path(): string {
    return SECURE_FOLDER_PATH . '/management/config/login-throttle.json';
}

/**
 * The seconds an attempt waits while its throttle's store cannot be read or
 * written, the sign-in's before its credential is checked and the
 * registration's before it runs (qs_throttle_unavailable()). A fixed figure
 * (ruled with the per-address count): long enough that a broken store is no
 * open door to guessing or flooding, short enough that a person barely notices.
 */
const QS_THROTTLE_BROKEN_WAIT = 2;

/**
 * The one way a throttle's store changes, the sign-in's and the registration's
 * alike. $fn(array &$data): mixed — return false to leave the file untouched
 * (nothing to record); $prune(array &$data): void drops what has expired before
 * the store is written. Returns what $fn returned, false when it declined, or
 * null when the store cannot be used: its lock cannot be taken, the file is
 * there and cannot be read, or the new contents cannot be written (the caller
 * then hands the attempt to qs_throttle_unavailable()).
 *
 * EVERY READ OF A STORE HAPPENS HERE, under its lock, refusals included. A
 * reader outside the lock holds the file open while a writer swaps it, and on
 * Windows a rename cannot replace a file another process has open: the swap
 * fails, the attempt it was counting goes unrecorded, and the next attempt is
 * admitted as if it had never happened — which is how a burst gets through.
 * (Measured on both interpreters: against one process looping on reads, most
 * swaps fail; with no outside reader, none.) A swap that still fails — an
 * antivirus scan holding the file — is retried once, as the users.php writer's is.
 */
function qs_throttle_store_mutate(string $path, callable $fn, callable $prune) {
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false) {
        return null;
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        return null;
    }
    try {
        $data = [];
        if (is_file($path)) {
            // There and unreadable is a broken store, never counted over as if empty.
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return null;
            }
            $data = json_decode($raw, true);
        }
        if (!is_array($data)) {
            $data = [];
        }
        $result = $fn($data);
        if ($result === false) {
            return false;
        }
        $prune($data);
        $tmp = $path . '.tmp' . getmypid();
        // Encode checked separately from the write: `false . ''` writes an EMPTY
        // file and file_put_contents returns 0, not false, so a check on the
        // write alone lets a failed encode truncate the store. A store holds
        // only hashed keys and integers, so nothing unrepresentable can reach it
        // today — checked because a throttle store that silently emptied itself
        // would disable brute-force protection without a trace.
        $json = json_encode($data, JSON_PRETTY_PRINT);
        if ($json === false || @file_put_contents($tmp, $json) === false) {
            @unlink($tmp);
            return null;
        }
        if (!@rename($tmp, $path)) {
            usleep(50000);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                return null;
            }
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * The sign-in's store, through qs_throttle_store_mutate(): an entry is pruned
 * once idle for a day, counted from its last attempt or from the end of the
 * wait or window it still holds, whichever is later.
 */
function qs_login_throttle_mutate(callable $fn) {
    return qs_throttle_store_mutate(qs_login_throttle_path(), $fn, static function (array &$data): void {
        $cutoff = time() - 86400;
        foreach ($data as $key => $entry) {
            $lastUse = max((int)($entry['last'] ?? 0), (int)($entry['until'] ?? 0), (int)($entry['ends'] ?? 0));
            if ($lastUse < $cutoff) {
                unset($data[$key]);
            }
        }
    });
}

/**
 * The per-address sign-in limit from auth.php `authentication.login.throttle`
 * (both optional): at most per_ip_failures failed attempts from one address
 * (qs_client_address_key()) in per_ip_window_minutes, then refused until that
 * window ends. Defaults 20 and 15; either at 0 turns the count off. The
 * username's own count is not configurable (qs_login_throttle_admit()).
 *
 * @return array{per_ip_failures:int, per_ip_window_minutes:int}
 */
function qs_login_throttle_config(): array {
    $login = loadAuthConfig()['authentication']['login'] ?? [];
    $throttle = is_array($login) && is_array($login['throttle'] ?? null) ? $login['throttle'] : [];
    return [
        'per_ip_failures'       => max(0, (int)($throttle['per_ip_failures'] ?? 20)),
        'per_ip_window_minutes' => max(0, (int)($throttle['per_ip_window_minutes'] ?? 15)),
    ];
}

/**
 * Admit one attempt for this login identifier, counting it — in ONE locked
 * step, before any credential is checked. Returns 0 when the attempt may go
 * ahead (it is already counted as a failure), or the seconds the caller must
 * still wait (nothing counted).
 *
 * TWO COUNTS, ONE STEP. The username's: 5 free attempts, then a doubling
 * cooldown (30s, 60s, 120s, … capped at 1h), started by the attempt that crosses
 * the line — which is itself admitted. The address's (qs_login_throttle_config()):
 * a window opened by its first counted attempt, holding at most per_ip_failures
 * attempts; past them every attempt from that address is refused until the
 * window ends, whatever username it names. Either count refusing refuses.
 *
 * WHY COUNT FIRST. A throttle that reads the count, checks the password, and
 * only then records the failure lets through every request that arrives while
 * the others are still checking: K simultaneous guesses are K verifications,
 * whatever the count said. Counted under the store's lock before anything is
 * verified, each attempt sees the ones admitted before it, so a burst gets the
 * attempts that remain and no more. A success gives back, through
 * qs_login_throttle_clear(), its username's every attempt, and to its address
 * its own attempt alone.
 *
 * A refusal is decided under the same lock and writes nothing (see
 * qs_login_throttle_mutate for why no read of this store may happen outside
 * it). A store that cannot be read or written neither refuses nor admits at
 * once: the attempt waits QS_THROTTLE_BROKEN_WAIT seconds and goes ahead,
 * logged each time (qs_throttle_unavailable()), since a broken store must not
 * lock every account out, nor leave guessing unlimited.
 *
 * $starts receives the wait an admitted attempt starts — the seconds its
 * failure leaves the next attempt to wait, 0 when it starts none or nothing
 * was recorded — so the refusal that starts a wait can say so, instead of the
 * next attempt being the first to hear of it.
 */
function qs_login_throttle_admit(string $identifier, ?int &$starts = null): int {
    $key     = qs_throttle_hash(strtolower($identifier));
    $cfg     = qs_login_throttle_config();
    $address = $cfg['per_ip_failures'] > 0 && $cfg['per_ip_window_minutes'] > 0
        ? ['key'    => 'ip:' . qs_throttle_hash(qs_client_address_key()),
           'limit'  => $cfg['per_ip_failures'],
           'window' => $cfg['per_ip_window_minutes'] * 60]
        : null;
    $wait    = 0; // set inside the lock
    $pending = 0;
    $counted = null; // the address window this attempt was counted in
    $recorded = qs_login_throttle_mutate(function (array &$data) use ($key, $address, &$wait, &$pending, &$counted) {
        $now   = time();
        $entry = is_array($data[$key] ?? null) ? $data[$key] : [];
        $wait  = max(0, (int)($entry['until'] ?? 0) - $now);
        $open  = null;
        if ($address !== null) {
            $held  = is_array($data[$address['key']] ?? null) ? $data[$address['key']] : [];
            $start = (int)($held['start'] ?? 0);
            $open  = $start > 0 && $now < $start + $address['window']
                ? ['start' => $start, 'fails' => max(0, (int)($held['fails'] ?? 0))]
                : ['start' => $now, 'fails' => 0];
            if ($open['fails'] >= $address['limit']) {
                $wait = max($wait, $open['start'] + $address['window'] - $now);
            }
        }
        if ($wait > 0) {
            return false; // refused: nothing to record
        }
        $fails   = (int)($entry['fails'] ?? 0) + 1;
        $pending = $fails >= 5 ? min(3600, 30 * (2 ** ($fails - 5))) : 0;
        $data[$key] = [
            'fails' => $fails,
            'last'  => $now,
            'until' => $pending > 0 ? $now + $pending : 0,
        ];
        if ($open !== null) {
            $open['fails']++;
            $data[$address['key']] = [
                'fails' => $open['fails'],
                'start' => $open['start'],
                'ends'  => $open['start'] + $address['window'],
                'last'  => $now,
            ];
            if ($open['fails'] >= $address['limit']) {
                $pending = max($pending, $open['start'] + $address['window'] - $now);
            }
            $counted = [$address['key'], $open['start']];
        }
        return true;
    });
    if ($recorded === null) {
        qs_throttle_unavailable('login');
        $GLOBALS['__qs_login_throttle_counted'] = null;
        $starts = 0;
        return 0;
    }
    $GLOBALS['__qs_login_throttle_counted'] = $recorded === true ? $counted : null;
    $starts = $recorded === true ? $pending : 0;
    return $wait;
}

/**
 * A throttle's store cannot be read or written ($store: 'login' or
 * 'registration'): the attempt goes ahead after a fixed wait
 * (QS_THROTTLE_BROKEN_WAIT), and each occurrence goes to PHP's error log and
 * to the security trail (`auth.throttle_unavailable`, its `store` naming
 * which), so a store left broken is seen.
 */
function qs_throttle_unavailable(string $store): void {
    $registration = $store === 'registration';
    $what = $registration ? 'registration' : 'sign-in';
    error_log("QuickSite: the {$what} throttle's store (<secure>/management/config/"
        . ($registration ? 'registration-throttle.json' : 'login-throttle.json')
        . ") cannot be read or written: each {$what} attempt waits " . QS_THROTTLE_BROKEN_WAIT
        . ' seconds until it can be again.');
    require_once __DIR__ . '/securityLog.php';
    qs_security_log(QS_SEC_THROTTLE_UNAVAILABLE, ['store' => $registration ? 'registration' : 'login']);
    sleep(QS_THROTTLE_BROKEN_WAIT);
}

/**
 * A successful attempt clears the identifier's counter: its own admitted
 * attempt and every failure before it. Its address gets back that one attempt
 * alone, and only inside the window it was counted in: the failures before it
 * stay counted, so a machine holding one valid account cannot sign in again and
 * again to wipe its guesses at the others.
 */
function qs_login_throttle_clear(string $identifier): void {
    $key = qs_throttle_hash(strtolower($identifier));
    $counted = $GLOBALS['__qs_login_throttle_counted'] ?? null;
    $GLOBALS['__qs_login_throttle_counted'] = null;
    qs_login_throttle_mutate(function (array &$data) use ($key, $counted) {
        unset($data[$key]);
        if (is_array($counted)) {
            [$addressKey, $start] = $counted;
            $held = $data[$addressKey] ?? null;
            if (is_array($held) && (int)($held['start'] ?? 0) === $start && (int)($held['fails'] ?? 0) > 0) {
                $data[$addressKey]['fails'] = (int)$held['fails'] - 1;
            }
        }
        return true;
    });
}

// ============================================================================
// Registration policy + flood control — the knobs live in auth.php
// `authentication.registration`; the counters in registration-throttle.json
// (same flock + temp/rename discipline, hashed IP keys — the raw address never
// sits in the state file).
// ============================================================================

/**
 * Registration policy knobs from auth.php (all optional, secure defaults —
 * flag OFF, min password 12, no user cap, 3 attempts/IP/minute, 1,000 successful
 * registrations/hour install-wide; 0 disables a limit). The hourly cap is sized
 * for a launch day rather than for a quiet install: it is the ceiling on a
 * flood of accounts, and the per-IP limit is what slows any one caller.
 *
 * @return array{allow_self_registration:bool, min_password_length:int,
 *               max_users:int, per_ip_per_minute:int, global_per_hour:int}
 */
function qs_registration_config(): array {
    $cfg = loadAuthConfig()['authentication']['registration'] ?? [];
    $throttle = is_array($cfg['throttle'] ?? null) ? $cfg['throttle'] : [];
    return [
        'allow_self_registration' => (bool)($cfg['allow_self_registration'] ?? false),
        'min_password_length'     => max(1, (int)($cfg['min_password_length'] ?? 12)),
        'max_users'               => max(0, (int)($cfg['max_users'] ?? 0)),
        'per_ip_per_minute'       => max(0, (int)($throttle['per_ip_per_minute'] ?? 3)),
        'global_per_hour'         => max(0, (int)($throttle['global_per_hour'] ?? 1000)),
    ];
}

/**
 * The caller's network address for rate limiting. Deliberately REMOTE_ADDR
 * only — X-Forwarded-For is caller-controlled (spoofable) and QuickSite does
 * not know which proxies to trust. Behind a reverse proxy the server restores
 * the visitor's address from the proxy it trusts (nginx's real_ip module,
 * Apache's mod_remoteip) before PHP sees it; an installation that cannot sets
 * the per-address sign-in count to 0, as every visitor would share the proxy's.
 */
function qs_client_ip(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/**
 * The address a per-address limit counts (the sign-in's and registration's):
 * a whole IPv4 address, or the first 64 bits of an IPv6 one, written
 * `<prefix>::/64` — a single IPv6 machine is usually handed a whole /64 and can
 * draw a fresh address from it for every attempt. An IPv4 address written as
 * IPv6 (`::ffff:a.b.c.d`, how a dual-stack server may report one) counts as
 * that IPv4 address: its first 64 bits are the same for every IPv4 visitor.
 * Anything that is not an address (none, under the command line) is kept as
 * it is.
 */
function qs_client_address_key(): string {
    $ip = qs_client_ip();
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return $ip;
    }
    if (strlen($packed) === 16) {
        if (strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return (string) inet_ntop($packed);
}

function qs_registration_throttle_path(): string {
    return SECURE_FOLDER_PATH . '/management/config/registration-throttle.json';
}

/**
 * The registration's store, through qs_throttle_store_mutate(). Shape:
 * ['ips' => [sha256(address) => {minute, count, last}], 'global' => {hour, count}]
 * — `global.count` is this hour's successful registrations plus the ones still
 * in flight (see qs_registration_throttle_admit). An address entry is pruned
 * once idle for an hour: its minute window is long over.
 */
function qs_registration_throttle_mutate(callable $fn) {
    return qs_throttle_store_mutate(qs_registration_throttle_path(), static function (array &$data) use ($fn) {
        $data['ips'] = is_array($data['ips'] ?? null) ? $data['ips'] : [];
        $data['global'] = is_array($data['global'] ?? null) ? $data['global'] : [];
        return $fn($data);
    }, static function (array &$data): void {
        $cutoff = time() - 3600;
        foreach ($data['ips'] as $key => $entry) {
            if ((int)($entry['last'] ?? 0) < $cutoff) {
                unset($data['ips'][$key]);
            }
        }
    });
}

/**
 * Admit one registration, counting it — in ONE locked step, for the reason
 * qs_login_throttle_admit gives: a check that only reads, followed by writes
 * made later, lets every simultaneous request through. Returns 0 when admitted,
 * or the seconds the caller must wait (nothing counted). Checks the per-IP
 * minute window, then the install-wide hourly cap. The IP is the address as
 * every per-address limit counts it (qs_client_address_key(): an IPv6 one by
 * its first 64 bits).
 *
 * Admitting does two things. It counts the attempt against the caller's IP —
 * every attempt counts, whether or not it creates an account. And it RESERVES a
 * place in the hourly cap, which counts successful registrations only: a
 * registration that ends without creating an account hands its place back
 * (qs_registration_throttle_release), so a burst of failed attempts never fills
 * the hour for everyone else, while registrations still in flight already hold
 * theirs. $hour receives the window the place was reserved in (null when
 * nothing was).
 *
 * A refusal is decided under the store's lock and writes nothing, and a store
 * that cannot be read or written makes the registration wait
 * QS_THROTTLE_BROKEN_WAIT seconds before it runs, logged each time
 * (qs_throttle_unavailable()) — both as in qs_login_throttle_admit.
 */
function qs_registration_throttle_admit(array $cfg, ?int &$hour = null): int {
    $hour  = null;
    $ipKey = qs_throttle_hash(qs_client_address_key());
    $wait  = 0; // set inside the lock
    $written = qs_registration_throttle_mutate(function (array &$data) use ($cfg, $ipKey, &$wait, &$hour) {
        $now       = time();
        $minute    = intdiv($now, 60);
        $thisHour  = intdiv($now, 3600);
        $ip        = $data['ips'][$ipKey] ?? null;
        $ipCount   = (is_array($ip) && (int)($ip['minute'] ?? -1) === $minute) ? (int)($ip['count'] ?? 0) : 0;
        $hourCount = ((int)($data['global']['hour'] ?? -1) === $thisHour) ? (int)($data['global']['count'] ?? 0) : 0;
        if ($cfg['per_ip_per_minute'] > 0 && $ipCount >= $cfg['per_ip_per_minute']) {
            $wait = 60 - ($now % 60);
            return false; // refused: nothing to record
        }
        if ($cfg['global_per_hour'] > 0 && $hourCount >= $cfg['global_per_hour']) {
            $wait = 3600 - ($now % 3600);
            return false;
        }
        $data['ips'][$ipKey] = ['minute' => $minute, 'count' => $ipCount + 1, 'last' => $now];
        $data['global']      = ['hour' => $thisHour, 'count' => $hourCount + 1];
        $hour = $thisHour;
        return true;
    });
    if ($written === null) {
        qs_throttle_unavailable('registration');
        $hour = null;
        return 0;
    }
    if ($written !== true) {
        // Refused, or admitted without the store being written: either way no
        // place is on disk, so there is none to hand back — releasing one here
        // would take back a real registration's.
        $hour = null;
    }
    return $wait;
}

/**
 * Hand back the hourly place qs_registration_throttle_admit reserved, because
 * the registration created no account. A place reserved in an hour that has
 * since turned is left alone: that window is over, and the new one never held
 * it. The IP count is not handed back — every attempt counts.
 */
function qs_registration_throttle_release(?int $hour): void {
    if ($hour === null) {
        return;
    }
    qs_registration_throttle_mutate(function (array &$data) use ($hour) {
        if ((int)($data['global']['hour'] ?? -1) !== $hour || (int)($data['global']['count'] ?? 0) <= 0) {
            return false; // that window is over, or holds nothing to hand back
        }
        $data['global']['count'] = (int)$data['global']['count'] - 1;
        return true;
    });
}
