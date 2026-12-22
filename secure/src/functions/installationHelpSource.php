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
        return ['state' => 'error', 'result' => [
            'ok' => false, 'status' => 0, 'data' => null, 'down' => true,
            'error' => 'Installation help requires a registry endpoint on another server',
        ]];
    }
    $cache = qs_server_fetch_cache_lookup(QS_INSTALLATION_HELP, $inputs, $context, 'none');
    if (isset($cache['state'])) {
        return $cache;
    }
    ['cacheTTL' => $ttl, 'cacheable' => $cacheable, 'cacheStatus' => $status,
        'stale' => $stale, 'budget' => $budget] = $cache;

    $result = ['ok' => false, 'status' => 0, 'data' => null, 'down' => true,
        'error' => 'Installation help is unavailable'];
    if (is_file($file)) {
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
                if ($cacheable && $result['ok']) {
                    writeResolverCache(QS_INSTALLATION_HELP, $inputs, $result, $ttl, $bytes);
                }
            }
        } catch (Throwable $e) {
            error_log('QuickSite: installation help could not be read: ' . $e->getMessage());
        } finally {
            ob_end_clean();
        }
    }
    if ($result['down'] ?? false) {
        $copy = qs_server_fetch_last_copy(QS_INSTALLATION_HELP, $inputs, $stale, $budget);
        if ($copy !== null) {
            $result = $copy;
            $status = 'stale';
        }
    }
    return ['state' => 'hit', 'cacheStatus' => $status, 'result' => $result];
}
