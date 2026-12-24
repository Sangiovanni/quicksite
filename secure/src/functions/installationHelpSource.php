<?php

/** The installation command used by live pages and builds running inside their installation. */
function qs_installation_help_file(): ?string {
    if (!defined('QS_SITE_BOOT')) {
        return SECURE_FOLDER_PATH . '/management/command/help.php';
    }
    return defined('QS_INSTALLATION_HELP_FILE') ? QS_INSTALLATION_HELP_FILE : null;
}

function qs_prepare_installation_help(array $inputs, array $context): array {
    $file = qs_installation_help_file();
    if ($file === null) {
        // A visitor's page reads it as a source that is down; whoever moved the site reads the cause here.
        error_log('QuickSite: a page reads the help of the installation that built this site, and the site does not run inside'
            . ' that installation: it shows none. Build the site again inside its installation, or have the page read an API.');
        return ['state' => 'error', 'result' => [
            'ok' => false, 'status' => 0, 'data' => null, 'down' => true,
            'error' => 'Installation help requires a registry endpoint on another server',
        ]];
    }
    // No API, no address and no name to look up: each project that reads it keeps its own copy.
    $cache = qs_server_fetch_cache(QS_INSTALLATION_HELP, $inputs, [], $context, 'none');
    $kept = qs_server_fetch_kept($cache);
    if ($kept !== null) {
        return $kept;
    }
    ['cacheTTL' => $ttl, 'cacheStatus' => $status, 'budget' => $budget] = $cache;

    $result = ['ok' => false, 'status' => 0, 'data' => null, 'down' => true,
        'error' => 'Installation help is unavailable'];
    if (!is_file($file)) {
        error_log("QuickSite: installation help could not be read: the installation has no {$file}.");
    } else {
        ob_start();
        try {
            qs_opcache_invalidate($file);
            $qsHelpResolverLoad = true;
            require_once $file;
            $command = $inputs['command'] ?? null;
            $answer = __command_help([], $command === null ? [] : [(string) $command]);
            $body = json_encode($answer->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $bytes = strlen($body);
            $httpStatus = $answer->getStatus();
            if ($budget !== null && !$budget->reserve($bytes, $bytes)) {
                $result = qs_server_fetch_size_error();
            } else {
                $result = _serverFetchParseResponse($body, $httpStatus);
                if ($budget !== null) {
                    $budget->finish($bytes, $result['ok']);
                }
                if ($cache['slot'] !== null && $result['ok']) {
                    writeResolverCache($cache['slot'], $result, $ttl, $bytes);
                }
            }
        } catch (Throwable $e) {
            error_log('QuickSite: installation help could not be read: ' . $e->getMessage());
        } finally {
            ob_end_clean();
        }
    }
    if ($result['down'] ?? false) {
        $copy = qs_server_fetch_last_copy($cache);
        if ($copy !== null) {
            $result = $copy;
            $status = 'stale';
        }
    }
    return ['state' => 'hit', 'cacheStatus' => $status, 'result' => $result];
}
