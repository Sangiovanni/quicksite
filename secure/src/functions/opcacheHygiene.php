<?php
/**
 * Invalidate cached PHP configuration so the next require reads the current
 * settings. QuickSite writes project configuration and routes, and reads
 * deployment settings such as the operator's roles.php.
 *
 * Force invalidation so the change takes effect regardless of timestamp
 * validation. Invalidation is best effort because OPcache availability and
 * the cache shared with the reader depend on the PHP process.
 *
 * The environment loader uses this helper in live installations and builds.
 */

if (!function_exists('qs_opcache_invalidate')) {
    /**
     * Drop a file from OPcache so the next `require` reads what is on disk.
     *
     * @param string $path Absolute path to the PHP file that was just written
     * @return bool True when OPcache accepted the invalidation; false when
     *              OPcache is unavailable, disabled, or did not hold the file.
     */
    function qs_opcache_invalidate(string $path): bool
    {
        if (!function_exists('opcache_invalidate')) {
            return false;
        }
        // force=true, so it applies whether or not timestamp validation is on.
        return (bool) @opcache_invalidate($path, true);
    }
}
