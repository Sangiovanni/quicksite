<?php

/**
 * ZIP Archive Utilities
 * 
 * Helper functions for creating and manipulating ZIP archives, and for the temporary file of a request
 * (qs_temp_file_arm()), an archive or another.
 */

require_once __DIR__ . '/FileSystem.php'; // qs_delete_tree_leads_elsewhere

/**
 * Recursively add a directory and all its contents to a ZIP archive. A link inside it
 * (a Windows junction included) is left out, its target never read: a walker that
 * follows one puts whatever it leads to in the archive.
 *
 * @param ZipArchive $zip The ZIP archive object
 * @param string $dir Directory path to add
 * @param string $baseDir Base directory path for ZIP internal structure (optional)
 * @return void
 */
function addDirectoryToZip(ZipArchive $zip, string $dir, string $baseDir = ''): void {
    $realDir = realpath($dir);
    $files = scandir($dir);
    foreach ($files as $file) {
        if ($file === '.' || $file === '..') continue;

        $filePath = $dir . '/' . $file;
        $zipPath = $baseDir . '/' . $file;

        if (qs_delete_tree_leads_elsewhere($dir, $file, $filePath, $realDir)) continue;

        if (is_dir($filePath)) {
            $zip->addEmptyDir($zipPath);
            addDirectoryToZip($zip, $filePath, $zipPath);
        } else {
            $zip->addFile($filePath, $zipPath);
        }
    }
}

/**
 * A temporary file of a request: an archive it builds, streams and removes (an export streamed
 * without saving, a build's download), or an asset it holds until it is checked and moved
 * (uploadMedia). Arm it as soon as its file exists: however the request ends from then on — the
 * archive sent whole, the client gone mid-transfer (the web server stops the script inside the
 * send), a fatal error or a limit of PHP's while the file is made, or a refusal — the file is
 * removed. One that was moved away is no longer there to remove: its name is drawn at random,
 * so that nobody else's file takes it meanwhile. Whoever writes or streams the file opens it with
 * qs_temp_file_open(), and the removal closes that handle first: Windows refuses to remove a
 * file that is still open.
 *
 * $zip is the archive as PHP makes it. One that a fatal error leaves open writes its file
 * when PHP frees it, after the removal has run: so the removal drops what it was to hold
 * and closes it, and nothing of it is left on the disk.
 */
function qs_temp_file_arm(string $path, ?ZipArchive $zip = null): void {
    $GLOBALS['__qs_temp_files'][$path] = null;
    register_shutdown_function(static function () use ($path, $zip): void {
        $handle = $GLOBALS['__qs_temp_files'][$path] ?? null;
        if (is_resource($handle)) {
            @fclose($handle);
        }
        try {
            $zip?->unchangeAll();
            $zip?->close();
        } catch (\ValueError $alreadyClosed) {
            // Closed by the request, or never opened: it has nothing to write.
        }
        if (is_file($path)) {
            @unlink($path);
        }
    });
}

/**
 * Open an armed temporary file (qs_temp_file_arm()), which closes it before it removes it.
 *
 * @return resource|false
 */
function qs_temp_file_open(string $path, string $mode) {
    $handle = @fopen($path, $mode);
    $GLOBALS['__qs_temp_files'][$path] = $handle ?: null;
    return $handle;
}

/**
 * Stream an armed temporary archive as the download $filename, remove it and end the
 * request. Returns false, having sent nothing, when the archive cannot be opened; the
 * caller answers that, and the armed removal still runs.
 */
function qs_temp_archive_send(string $path, string $filename): bool {
    $handle = qs_temp_file_open($path, 'rb');
    if ($handle === false) {
        return false;
    }
    $stat = fstat($handle);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (is_array($stat) ? (int) $stat['size'] : (int) @filesize($path)));
    // As every answer of the API: no browser and no proxy keeps an archive, which can hold keys.
    header('Cache-Control: no-store');
    header('Expires: 0');
    require_once __DIR__ . '/projectRestore.php';
    qs_project_door_leave(); // the archive is made: a restore never waits for who receives it
    fpassthru($handle);
    fclose($handle);
    @unlink($path);
    exit;
}
