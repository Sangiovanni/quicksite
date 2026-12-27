<?php

/**
 * Lock Management Utilities
 * 
 * Generic file-based locking mechanism for preventing concurrent operations.
 * Provides mutual exclusion for critical sections across PHP processes.
 *
 * The lock files stand in <secure>/tmp/, one of the data folders: on a Linux
 * server the account PHP runs as writes nowhere else in the installation, the
 * folder it stands in included.
 *
 * A build's stands there, and the lock of each project (projectLock.php), which
 * takes its file's name from here and nothing else: it is waited for, and a file
 * somebody may wait on is not removed as releaseLock() removes one.
 */

/**
 * The file a lock is held on.
 *
 * @param string      $lockFileName the lock's name
 * @param string|null $folder       the folder it stands in, <secure>/tmp unless named
 */
function lockFilePath(string $lockFileName, ?string $folder = null): string {
    $folder ??= (defined('SECURE_FOLDER_PATH') ? SECURE_FOLDER_PATH : dirname(__DIR__, 2)) . '/tmp';
    return $folder . DIRECTORY_SEPARATOR . '.' . $lockFileName . '.lock';
}

/**
 * Acquire an exclusive lock for an operation
 * 
 * @param string $lockFileName Name of the lock file (e.g., 'build', 'backup')
 * @param string|null $folder The folder the lock's file stands in (<secure>/tmp unless named)
 * @return array|false Returns ['handle' => resource, 'file' => string] on success, false on failure
 */
function acquireLock(string $lockFileName, ?string $folder = null) {
    $lockFile = lockFilePath($lockFileName, $folder);
    $lockFolder = dirname($lockFile);
    if (!is_dir($lockFolder)) {
        @mkdir($lockFolder, 0700, true);
    }
    
    $lockHandle = @fopen($lockFile, 'c');
    if (!$lockHandle) {
        error_log('The lock ' . basename($lockFile) . ' could not be opened: the account PHP runs as must be able to write in <secure>/tmp/. '
            . 'On a Linux server, sudo ./setup.sh gives it its data folders.');
        return false;
    }
    
    // Try to acquire exclusive lock (non-blocking)
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        return false;
    }
    
    return [
        'handle' => $lockHandle,
        'file' => $lockFile
    ];
}

/**
 * Release a previously acquired lock
 * 
 * @param array $lock Lock array returned by acquireLock()
 * @return bool True on success, false on failure
 */
function releaseLock(array $lock): bool {
    if (!isset($lock['handle']) || !isset($lock['file'])) {
        return false;
    }
    
    flock($lock['handle'], LOCK_UN);
    fclose($lock['handle']);
    @unlink($lock['file']);
    
    return true;
}

/**
 * Check if a lock is currently held
 * 
 * @param string $lockFileName Name of the lock file
 * @param string|null $folder The folder the lock's file stands in (<secure>/tmp unless named)
 * @return bool True if locked, false if available
 */
function isLocked(string $lockFileName, ?string $folder = null): bool {
    $lockFile = lockFilePath($lockFileName, $folder);
    
    if (!file_exists($lockFile)) {
        return false;
    }
    
    $lockHandle = @fopen($lockFile, 'r');
    if (!$lockHandle) {
        return false;
    }
    
    $canLock = flock($lockHandle, LOCK_EX | LOCK_NB);
    if ($canLock) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        return false;
    }
    
    fclose($lockHandle);
    return true;
}
