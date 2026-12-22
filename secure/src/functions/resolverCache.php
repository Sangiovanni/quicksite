<?php
require_once __DIR__ . '/jsonIo.php'; // qs_json_write — NOT the whole utility drawer: this file runs on every served page, built ones included
/**
 * resolverCache.php — File-based response cache for the server-side
 * data resolver.
 *
 * Per-route opt-in via resolver.cacheTTL (seconds). Per-request default
 * = no cache. Keeps the no-deps rule — no Redis, no Memcached, just
 * JSON files in a gitignored directory.
 *
 * Cache key: sha256(endpointRef + canonicalised inputs). Inputs are
 * ksort'd before JSON-encoding so key order in the resolver config
 * doesn't fragment the cache.
 *
 * Entry shape:
 *   {
 *       "endpoint":   "@apiId/endpointId",  // for endpoint/api-targeted clears
 *       "stored_at":  <unix timestamp>,
 *       "expires_at": <unix timestamp>,
 *       "response":   { ok, status, data, error? }  // raw serverFetch envelope
 *   }
 *
 * Auth-cacheable rule (LOCKED):
 *   - `none` → cacheable (no user identity)
 *   - `apiKey` → cacheable (server-side shared secret, not per-user)
 *   - `bearer` / `cookie` / `basic` → NOT cacheable. The response is
 *     scoped to whoever's session was authenticated; sharing across
 *     users would cross-leak data.
 *
 * Invalidation in v1:
 *   - TTL controls when a response is refreshed; an expired copy can serve during an outage.
 *   - Auto-clear on editApi (by design): when an endpoint's config
 *     changes, walk the cache + delete entries for that endpoint /
 *     API so authors don't see stale data.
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

function getResolverCachePath(): string {
    return SECURE_FOLDER_PATH . '/cache/resolver';
}

/**
 * Canonicalise inputs + endpoint into a stable cache key. Sorting keys
 * before json_encode avoids fragmentation from different config orderings
 * producing different hashes for semantically-identical inputs.
 */
function _resolverCacheKey(string $endpointRef, array $inputs): string {
    ksort($inputs);
    $serialised = $endpointRef . '|' . json_encode($inputs, JSON_UNESCAPED_SLASHES);
    return hash('sha256', $serialised);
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

/** Read the last successful response, retaining expiry and retry metadata. */
function qs_read_resolver_cache_entry(string $endpointRef, array $inputs, ?QsRepeatAnswerBudget $budget): ?array {
    $path = getResolverCachePath() . '/' . _resolverCacheKey($endpointRef, $inputs) . '.json';
    $file = @fopen($path, 'rb');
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
function qs_resolver_cache_defer(string $endpointRef, array $inputs, array $stale,
    ?QsRepeatAnswerBudget $budget): void {
    $path = getResolverCachePath() . '/' . _resolverCacheKey($endpointRef, $inputs) . '.json';
    $file = @fopen($path, 'r+b');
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
 */
function writeResolverCache(string $endpointRef, array $inputs, array $response, int $ttl, ?int $bodyBytes = null): bool {
    if ($ttl <= 0) return false;
    $dir = getResolverCachePath();
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('[resolver-cache] mkdir failed: ' . $dir);
            return false;
        }
    }
    $path = $dir . '/' . _resolverCacheKey($endpointRef, $inputs) . '.json';
    $now = time();
    $entry = [
        'body_bytes' => $bodyBytes,
        'endpoint'   => $endpointRef,
        'stored_at'  => $now,
        'expires_at' => $now + $ttl,
        'response'   => $response,
    ];
    if (!qs_json_write($path, $entry, QS_RESOLVER_ENTRY_FLAGS, LOCK_EX)) {
        error_log('[resolver-cache] write failed: ' . $path);
        return false;
    }
    return true;
}

/**
 * Delete all cache entries matching an exact endpoint reference.
 * Used when an endpoint's config changes (editApi auto-clear).
 *
 * @return int Number of entries deleted.
 */
function clearResolverCacheForEndpoint(string $endpointRef): int {
    $dir = getResolverCachePath();
    if (!is_dir($dir)) return 0;
    $files = glob($dir . '/*.json') ?: [];
    $count = 0;
    foreach ($files as $file) {
        $content = @file_get_contents($file);
        if ($content === false) continue;
        $entry = json_decode($content, true);
        if (!is_array($entry)) continue;
        if (($entry['endpoint'] ?? '') === $endpointRef) {
            if (@unlink($file)) $count++;
        }
    }
    return $count;
}

/**
 * Delete all cache entries belonging to an API (any endpoint under
 * @apiId/*). Used when the API itself changes (editApi auto-clear).
 *
 * @return int Number of entries deleted.
 */
function clearResolverCacheForApi(string $apiId): int {
    $dir = getResolverCachePath();
    if (!is_dir($dir)) return 0;
    $prefix = '@' . $apiId . '/';
    $files = glob($dir . '/*.json') ?: [];
    $count = 0;
    foreach ($files as $file) {
        $content = @file_get_contents($file);
        if ($content === false) continue;
        $entry = json_decode($content, true);
        if (!is_array($entry)) continue;
        $endpoint = (string) ($entry['endpoint'] ?? '');
        if (strpos($endpoint, $prefix) === 0) {
            if (@unlink($file)) $count++;
        }
    }
    return $count;
}

/**
 * THE judge of one cache entry, from what reading its file gave ($content, false
 * when it could not be read): 'unreadable'; 'malformed' (not a JSON object);
 * 'expired' (past the retention window); 'retained' (expired within it); else 'fresh'. Shared by
 * the sweep below (cleanResolverCache) and the operator's `cache-prune`, which
 * acts on the same answer differently: the sweep deletes a malformed entry, and
 * an unreadable one after a week; the tool removes only an expired entry, and
 * reports the others.
 */
function qs_resolver_cache_entry_state($content, int $now): string {
    if (!is_string($content)) return 'unreadable';
    $entry = json_decode($content, true);
    if (!is_array($entry)) return 'malformed';
    $expires = (int) ($entry['expires_at'] ?? 0);
    if ($expires >= $now) return 'fresh';
    return $expires <= $now - QS_RESOLVER_EXPIRED_RETENTION ? 'expired' : 'retained';
}

/** Whether a name in the cache folder is an entry's: its key (_resolverCacheKey()) and `.json`. */
function qs_resolver_cache_file_is_ours(string $name): bool {
    return (bool) preg_match('/^[0-9a-f]{64}\.json$/D', $name);
}

/**
 * Sweep entries based on the criteria:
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
    if (!is_dir($dir)) return 0;
    $files = glob($dir . '/*.json') ?: [];
    $now = time();
    $count = 0;
    foreach ($files as $file) {
        $content = @file_get_contents($file);
        $state = qs_resolver_cache_entry_state($content, $now);
        if ($state === 'unreadable') {
            // Unreadable — delete if it's older than a week (best-effort cleanup)
            if (@filemtime($file) < $now - 7 * 86400) {
                if (@unlink($file)) $count++;
            }
            continue;
        }
        if ($state === 'malformed') {
            // Malformed — delete unconditionally
            if (@unlink($file)) $count++;
            continue;
        }
        if ($beforeTimestamp !== null) {
            $entry = json_decode($content, true);
            if ((int) ($entry['stored_at'] ?? 0) < $beforeTimestamp) {
                if (@unlink($file)) $count++;
            }
        } elseif ($state === 'expired') {
            if (@unlink($file)) $count++;
        }
    }
    return $count;
}

/**
 * Nuclear option — delete every entry in the cache dir. Used by
 * cleanResolverCache when `all=true`.
 *
 * @return int Number of entries deleted.
 */
function clearAllResolverCache(): int {
    $dir = getResolverCachePath();
    if (!is_dir($dir)) return 0;
    $files = glob($dir . '/*.json') ?: [];
    $count = 0;
    foreach ($files as $file) {
        if (@unlink($file)) $count++;
    }
    return $count;
}
