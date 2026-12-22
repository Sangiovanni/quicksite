<?php

require_once __DIR__ . '/opcacheHygiene.php';

/**
 * Load the command CATEGORY map (categories.php — the trust-coherent authz map).
 * category => ['scope'=>'project'|'global', 'access'?=>'any'|'grant', 'commands'=>[]].
 *
 * Read once per request and kept for the rest of it: the access check, help and the
 * dispatcher ask for it many times in one request (a page of the panel asks about
 * every command), and it is the same file throughout. Each request reads it
 * afresh, past OPcache, so an edit to categories.php is seen by the next request. A
 * long-running process (a setup tool, a CLI script) that changes categories.php while
 * it runs is not a case this serves: it keeps the map it read first.
 *
 * @return array
 */
function loadCategoriesConfig(): array {
    static $categories = null;
    if ($categories !== null) {
        return $categories;
    }
    $configPath = dirname(__DIR__, 2) . '/management/config/categories.php';

    if (!file_exists($configPath)) {
        return [];
    }

    // Past the opcode cache, so the request reads the file as it is now.
    qs_opcache_invalidate($configPath);

    $categories = require $configPath;
    return $categories;
}
