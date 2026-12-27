<?php
require_once __DIR__ . '/jsonIo.php'; // qs_json_file_bytes — NOT the whole utility drawer: this file runs on every served page, built ones included
require_once __DIR__ . '/projectKeyFiles.php'; // qs_on_installation
/**
 * resolverCache.php — the answers a project's pages keep from the sources
 * they read on the server (serverFetch.php).
 *
 * Per-route opt-in via resolver.cacheTTL (seconds). Per-request default
 * = no cache. Keeps the no-deps rule — no Redis, no Memcached, just
 * JSON files in a gitignored directory.
 *
 * A FOLDER A PROJECT: <secure>/cache/resolver/<projectId>/<key>.json. An
 * API's id says nothing across projects, so an answer is a project's own,
 * and whatever clears answers works inside one folder: it cannot reach
 * another project's, whatever it is asked. With no project bound, nothing
 * is kept.
 *
 * The key is a hash of all an answer depends on (qs_resolver_cache_slot()):
 * the project, the endpoint by its whole name, what the request is made of,
 * and the values. A registry that changes, by a command or by a restore or
 * a hand, so asks its new server at once. The key an API asks for is in no
 * part of it: saving one forgets the API's answers instead (setApiKey).
 *
 * Entry shape:
 *   {
 *       "body_bytes": <size of the answer, or null>,  // first: read before the rest
 *       "expires_at": <unix timestamp>,               // second: read alone by the limit
 *       "stored_at":  <unix timestamp>,
 *       "internal":   <bool>,               // it came from an address of the server's own network
 *       "project":    "<projectId>",
 *       "endpoint":   "@apiId/endpointId",  // for endpoint/api-targeted clears
 *       "response":   { ok, status, data }  // raw serverFetch envelope
 *   }
 *
 * `internal` is what the address check knew when it let the call out
 * (OutboundUrlPolicy). An answer that came from a public address is shown
 * without asking the name service again; any other one waits for that
 * check, and is shown on a development installation alone
 * (qs_server_fetch_kept()).
 *
 * Auth-cacheable rule (LOCKED):
 *   - `none` → cacheable (no user identity)
 *   - `apiKey` → cacheable (server-side shared secret, not per-user)
 *   - `bearer` / `cookie` / `basic` → NOT cacheable. The response is
 *     scoped to whoever's session was authenticated; sharing across
 *     users would cross-leak data.
 *
 * How many: whoever visits a page whose resolver takes a value from the
 * address chooses that value, and each value is an answer. A project keeps
 * at most qs_resolver_cache_limit() of them; at the limit the ones whose
 * time is over make room, and with none over a new answer is shown and not
 * kept.
 *
 * Invalidation:
 *   - TTL controls when a response is refreshed; an expired copy can serve during an outage.
 *   - editApi, deleteApi and setApiKey (the preview key) forget the API's
 *     answers in their project; deleteProject removes the project's folder.
 *   - Manual: cleanResolverCache command (all / before-timestamp / expired).
 *
 * Broader invalidation hooks (mutation broadcast, related-data
 * triggers, etc.) are not implemented.
 *
 * Per-call observability (by design): a call's cache status is one of:
 *   'stale'     — an expired answer served during an outage
 *   'hit'       — cache satisfied the request
 *   'miss'      — eligible to cache but no entry; will fetch + write
 *   'skip'      — TTL=0 (resolver config didn't opt in)
 *   'disabled'  — TTL>0 but auth-type forbids caching (per-user)
 * serverFetchMulti() collects them in $GLOBALS['__qs_resolver_cache_statuses'],
 * and qs_resolve_route_data() sends them as the X-QS-Resolver-Cache header
 * so the user can watch cache behaviour in DevTools.
 */

/** Where every project's kept answers are: a folder a project. */
function qs_resolver_cache_root(): string {
    return SECURE_FOLDER_PATH . '/cache/resolver';
}

/** The bound project's own folder of kept answers, or null when no project is bound. */
function getResolverCachePath(): ?string {
    return defined('PROJECT_NAME') && PROJECT_NAME !== '' ? qs_resolver_cache_root() . '/' . PROJECT_NAME : null;
}

/**
 * Where the answer to one call is kept: its file, and the endpoint it is an
 * answer of. Null when no project is bound.
 *
 * The values are sorted by name, so two resolvers that write them in another
 * order share an answer, and hashed as PHP holds them: a value that is no
 * valid text is told from another one like it.
 *
 * @param string $endpoint the endpoint's whole name, `@api/endpoint`, also when the resolver wrote less
 * @param array  $inputs   the values of the call, by name
 * @param array  $asked    what the request is made of: the API's address, the endpoint's path, method,
 *                         parameters and headers, and what its authentication means. Never a key
 * @return array{path: string, endpoint: string}|null
 */
function qs_resolver_cache_slot(string $endpoint, array $inputs, array $asked = []): ?array {
    $dir = getResolverCachePath();
    if ($dir === null) {
        return null;
    }
    ksort($inputs);
    $key = hash('sha256', serialize([PROJECT_NAME, $endpoint, $asked, $inputs]));
    return ['path' => $dir . '/' . $key . '.json', 'endpoint' => $endpoint];
}

/**
 * Decide whether an endpoint's auth type is safe to cache. Per-user
 * auth (bearer / cookie / basic) cannot be cached server-side without
 * risking cross-user data leaks. apiKey is a server-side shared secret;
 * none has no identity to leak. Both safe.
 */
function isResolverAuthCacheable(string $authType): bool {
    return in_array($authType, ['none', 'apiKey'], true);
}

// Preserve the JSON number type so a row renders identically on a cache hit.
const QS_RESOLVER_ENTRY_FLAGS = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
const QS_RESOLVER_STALE_RETRY_SECONDS = 60;
const QS_RESOLVER_EXPIRED_RETENTION = 30 * 86400;
/** The most answers one project keeps, where the installation's quota.php names no other number. */
const QS_RESOLVER_ANSWERS_MAX = 2000;

/** Read the last successful response, retaining expiry and retry metadata. */
function qs_read_resolver_cache_entry(array $slot, ?QsRepeatAnswerBudget $budget): ?array {
    $file = @fopen($slot['path'], 'rb');
    if ($file === false) {
        return null;
    }
    try {
        $content = flock($file, LOCK_SH) ? qs_read_resolver_cache_body($file, $budget) : false;
        $entry = is_string($content) ? json_decode($content, true, flags: JSON_BIGINT_AS_STRING) : null;
        return is_array($entry) && is_int($entry['expires_at'] ?? null) && is_array($entry['response'] ?? null)
            ? $entry : null;
    } finally {
        fclose($file);
    }
}

/** Check measured bytes and cap the encoded envelope before reading it. */
function qs_read_resolver_cache_body($file, ?QsRepeatAnswerBudget $budget): string|false {
    if ($budget === null) {
        return stream_get_contents($file);
    }
    $prefix = fread($file, 48);
    if (!is_string($prefix) || !preg_match('/^\{"body_bytes":([0-9]+),/', $prefix, $match)) {
        return false;
    }
    $bytes = (int) $match[1];
    if (!$budget->fits($bytes, $bytes)) {
        return false;
    }
    // JSON strings may escape a byte using up to six bytes in the envelope.
    $cap = 6 * $bytes + 4096;
    $stat = fstat($file);
    if ($stat === false || $stat['size'] > $cap) {
        return false;
    }
    rewind($file);
    return stream_get_contents($file, $cap + 1);
}

function qs_resolver_cache_take(array $entry, ?QsRepeatAnswerBudget $budget): bool {
    return $budget === null || (is_int($entry['body_bytes'] ?? null)
        && $budget->take($entry['body_bytes'], $entry['body_bytes']));
}

/** Defer retries without refreshing expiry or replacing a concurrent good write. */
function qs_resolver_cache_defer(array $slot, array $stale, ?QsRepeatAnswerBudget $budget): void {
    $file = @fopen($slot['path'], 'r+b');
    if ($file === false) {
        return;
    }
    try {
        if (!flock($file, LOCK_EX)) {
            return;
        }
        $content = qs_read_resolver_cache_body($file, $budget);
        $entry = is_string($content) ? json_decode($content, true, flags: JSON_BIGINT_AS_STRING) : null;
        $now = time();
        if (!is_array($entry) || ($entry['expires_at'] ?? null) !== $stale['expires_at']
            || $entry['expires_at'] >= $now || ($entry['retry_at'] ?? 0) > $now) {
            return;
        }
        $entry['retry_at'] = $now + QS_RESOLVER_STALE_RETRY_SECONDS;
        $encoded = qs_json_file_bytes($entry, QS_RESOLVER_ENTRY_FLAGS);
        if ($encoded !== null) {
            rewind($file);
            if (fwrite($file, $encoded) === strlen($encoded)) {
                ftruncate($file, strlen($encoded));
            }
        }
    } finally {
        fclose($file);
    }
}

/**
 * Write a cache entry. Best-effort — filesystem rare-failures (full
 * disk, permission denied) log + continue. Returns true on success,
 * false otherwise. The caller doesn't need to surface failure to the
 * user; the next request just re-fetches.
 *
 * @param bool $internal whether the answer came from an address of the server's own network
 */
function writeResolverCache(array $slot, array $response, int $ttl, ?int $bodyBytes = null, bool $internal = false): bool {
    if ($ttl <= 0) return false;
    $dir = dirname($slot['path']);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('[resolver-cache] mkdir failed: ' . $dir);
            return false;
        }
    }
    if (!is_file($slot['path']) && !qs_resolver_cache_make_room($dir)) {
        return false;
    }
    $now = time();
    $entry = [
        'body_bytes' => $bodyBytes,
        'expires_at' => $now + $ttl,
        'stored_at'  => $now,
        'internal'   => $internal,
        'project'    => PROJECT_NAME,
        'endpoint'   => $slot['endpoint'],
        'response'   => $response,
    ];
    // Where it stands, under the lock of its own that its readers take (qs_read_resolver_cache_entry()): it is no file
    // of the project, and a page waits for it.
    $bytes = qs_json_file_bytes($entry, QS_RESOLVER_ENTRY_FLAGS);
    if ($bytes === null || @file_put_contents($slot['path'], $bytes, LOCK_EX) === false) {
        error_log('[resolver-cache] write failed: ' . $slot['path']);
        return false;
    }
    return true;
}

/**
 * The most answers one project keeps: `max_kept_answers` of the installation's quota.php, and
 * QS_RESOLVER_ANSWERS_MAX where that file names no whole number; 0 keeps any number, as the
 * other limits of that file read it. A built site has no such file, and keeps the default.
 */
function qs_resolver_cache_limit(): int {
    if (!qs_on_installation()) {
        return QS_RESOLVER_ANSWERS_MAX;
    }
    require_once __DIR__ . '/quota.php';
    return qs_quota_config()['max_kept_answers'];
}

/**
 * Whether one more answer may be kept in a project's folder. At the limit, room is made among the
 * answers whose time is over, the one over for the longest first, and for several at once: a page
 * asked with ever new values so reads the folder now and then, not at each visit. False when none is over.
 */
function qs_resolver_cache_make_room(string $dir): bool {
    $limit = qs_resolver_cache_limit();
    if ($limit === 0) {
        return true;
    }
    $names = qs_resolver_cache_names($dir);
    $excess = count($names) + 1 - $limit;
    if ($excess <= 0) {
        return true;
    }
    $now = time();
    $over = [];
    foreach ($names as $name) {
        $head = (string) @file_get_contents($dir . '/' . $name, false, null, 0, 96);
        if (preg_match('/^\{"body_bytes":(?:[0-9]+|null),"expires_at":([0-9]+),/', $head, $m) === 1 && (int) $m[1] < $now) {
            $over[$name] = (int) $m[1];
        }
    }
    asort($over);
    foreach (array_slice(array_keys($over), 0, max($excess, intdiv($limit, 10))) as $name) {
        $excess -= @unlink($dir . '/' . $name) ? 1 : 0;
    }
    return $excess <= 0;
}

/** The entries of one project's folder, by their names; none when it has no folder. */
function qs_resolver_cache_names(?string $dir): array {
    return $dir === null || !is_dir($dir) ? [] : array_values(array_filter(@scandir($dir) ?: [], 'qs_resolver_cache_file_is_ours'));
}

/**
 * Delete the project's entries whose endpoint $matches: how many went.
 *
 * @param callable(string): bool $matches is handed an entry's endpoint
 */
function qs_resolver_cache_clear_where(callable $matches): int {
    $dir = getResolverCachePath();
    $count = 0;
    foreach (qs_resolver_cache_names($dir) as $name) {
        $content = @file_get_contents($dir . '/' . $name);
        $entry = $content === false ? null : json_decode($content, true);
        if (is_array($entry) && is_string($entry['endpoint'] ?? null) && $matches($entry['endpoint'])) {
            $count += @unlink($dir . '/' . $name) ? 1 : 0;
        }
    }
    return $count;
}

/**
 * Delete all the project's entries matching an exact endpoint reference.
 *
 * @return int Number of entries deleted.
 */
function clearResolverCacheForEndpoint(string $endpointRef): int {
    return qs_resolver_cache_clear_where(static fn (string $endpoint): bool => $endpoint === $endpointRef);
}

/**
 * Delete all the project's entries belonging to an API (any endpoint under
 * @apiId/*). Used when the API itself changes (editApi), goes (deleteApi),
 * or is read with another key (setApiKey).
 *
 * @return int Number of entries deleted.
 */
function clearResolverCacheForApi(string $apiId): int {
    $prefix = '@' . $apiId . '/';
    return qs_resolver_cache_clear_where(static fn (string $endpoint): bool => strncmp($endpoint, $prefix, strlen($prefix)) === 0);
}

/**
 * THE judge of one cache entry, from what reading its file gave ($content, false
 * when it could not be read): 'unreadable'; 'malformed' (not a JSON object);
 * 'expired' (past the retention window); 'retained' (expired within it); else 'fresh'. Shared by
 * the sweep below (cleanResolverCache) and the operator's `cache-prune`, which
 * acts on the same answer differently: the sweep deletes a malformed entry
 * (qs_resolver_cache_remove_malformed()), and an unreadable one after a week; the
 * tool removes only an expired entry, and reports the others.
 */
function qs_resolver_cache_entry_state($content, int $now): string {
    if (!is_string($content)) return 'unreadable';
    $entry = json_decode($content, true);
    if (!is_array($entry)) return 'malformed';
    $expires = (int) ($entry['expires_at'] ?? 0);
    if ($expires >= $now) return 'fresh';
    return $expires <= $now - QS_RESOLVER_EXPIRED_RETENTION ? 'expired' : 'retained';
}

/** Whether a name in a project's cache folder is an entry's: its key (qs_resolver_cache_slot()) and `.json`. */
function qs_resolver_cache_file_is_ours(string $name): bool {
    return (bool) preg_match('/^[0-9a-f]{64}\.json$/D', $name);
}

/**
 * Remove an entry that is no JSON object, as a write that was cut leaves one. An
 * entry being written looks the same: its writer opens the file, then locks it, and
 * between the two the file is empty and free. So it goes only when nobody wrote to
 * it for a minute, under its own lock, taken without waiting, once its content read
 * again under that lock still says so.
 */
function qs_resolver_cache_remove_malformed(string $path, int $now): bool {
    clearstatcache(true, $path);
    if ((int) @filemtime($path) > $now - 60) {
        return false;
    }
    $file = @fopen($path, 'r');
    if ($file === false) {
        return false;
    }
    try {
        return flock($file, LOCK_EX | LOCK_NB)
            && qs_resolver_cache_entry_state(stream_get_contents($file), $now) === 'malformed'
            && @unlink($path);
    } finally {
        fclose($file);
    }
}

/**
 * Sweep the project's entries based on the criteria:
 *   - $beforeTimestamp !== null → delete entries with stored_at < timestamp, fresh,
 *     retained or expired alike
 *   - $beforeTimestamp === null → delete the entries expired for longer than the
 *     retention window (default housekeeping)
 *
 * Malformed / unreadable entries get deleted as housekeeping too
 * (qs_resolver_cache_entry_state()).
 *
 * @return int Number of entries deleted.
 */
function sweepResolverCache(?int $beforeTimestamp = null): int {
    $dir = getResolverCachePath();
    $now = time();
    $count = 0;
    foreach (qs_resolver_cache_names($dir) as $name) {
        $file = $dir . '/' . $name;
        $content = @file_get_contents($file);
        $state = qs_resolver_cache_entry_state($content, $now);
        if ($state === 'malformed') {
            $count += qs_resolver_cache_remove_malformed($file, $now) ? 1 : 0;
            continue;
        }
        if ($state === 'unreadable') {
            // Unreadable — delete if it's older than a week (best-effort cleanup)
            $goes = @filemtime($file) < $now - 7 * 86400;
        } elseif ($beforeTimestamp !== null) {
            $goes = (int) (json_decode($content, true)['stored_at'] ?? 0) < $beforeTimestamp;
        } else {
            $goes = $state === 'expired';
        }
        $count += $goes && @unlink($file) ? 1 : 0;
    }
    return $count;
}

/**
 * Nuclear option — delete every entry of the project. Used by
 * cleanResolverCache when `all=true`.
 *
 * @return int Number of entries deleted.
 */
function clearAllResolverCache(): int {
    $dir = getResolverCachePath();
    $count = 0;
    foreach (qs_resolver_cache_names($dir) as $name) {
        $count += @unlink($dir . '/' . $name) ? 1 : 0;
    }
    return $count;
}
