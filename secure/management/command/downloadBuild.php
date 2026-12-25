<?php
/**
 * downloadBuild - Streams the project's build as a ZIP archive
 *
 * @method GET
 * @url /management/downloadBuild
 * @auth required
 *
 * Takes no parameters. Retention is N = 1, so there is one build or none.
 *
 * Builds live outside public/, where no URL reaches them, and this command is the
 * only way to fetch one, so a download goes through the dispatcher's
 * authentication. (A static archive under a project's public/ would be served whole
 * to anonymous callers of a public project.)
 *
 * The archive is built ON DEMAND into a temporary file, streamed, and removed.
 * Nothing is stored: the expanded folder is the only copy of a build on disk,
 * so a download can never be stale against the build it claims to be. What a
 * build holds (manifest, sizes, file listing) is getBuild's answer.
 *
 * A build made with include_secrets holds the project's real keys, so it goes
 * only to somebody who may set each kind of key it holds.
 */
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/ZipUtilities.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/buildSiteRuntime.php'; // QS_BUILD_INSTALLATION_RECORD

/** Prefix for the on-demand archives, so the sweep below can recognise its own. */
const QS_BUILD_DOWNLOAD_TMP_PREFIX = '.qs-download-';

/**
 * Remove archives a previous download left behind.
 *
 * The happy path unlinks its own file and a shutdown hook covers an aborted
 * transfer, but neither survives the process being killed outright. Sweeping
 * on entry means a leftover costs one download's delay rather than living in
 * the project's quota forever. Only files older than the grace period go, so a
 * concurrent download in progress is never pulled out from under itself.
 */
function qs_build_sweep_stale_downloads(int $graceSeconds = 900): void
{
    $root = qs_build_root();
    if (!is_dir($root)) {
        return;
    }
    foreach ((array) @scandir($root) as $entry) {
        if (!is_string($entry) || strpos($entry, QS_BUILD_DOWNLOAD_TMP_PREFIX) !== 0) {
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . $entry;
        if (is_file($path) && (time() - (int) @filemtime($path)) > $graceSeconds) {
            @unlink($path);
        }
    }
}

$buildName = qs_build_current();

if ($buildName === null) {
    ApiResponse::create(404, 'build.not_found')
        ->withMessage('This project has no build to download')
        ->withData([
            'exists' => false,
            'hint'   => 'Run build to create one.'
        ])
        ->send();
}

// An incomplete build is refused rather than shipped. A partial carries no
// build_manifest.json, would not deploy, and handing one to the user as a zip
// is how a broken deliverable gets mistaken for a good one.
if (!qs_build_is_complete($buildName)) {
    ApiResponse::create(409, 'build.incomplete')
        ->withMessage('This build is incomplete and cannot be downloaded')
        ->withData([
            'build' => $buildName,
            'hint'  => 'It carries no build_manifest.json, so it did not finish. Remove it with deleteBuild and run build again.'
        ])
        ->send();
}

$buildFolder = qs_build_path($buildName);

// A build made with include_secrets holds the project's real keys: it goes only to
// someone who may set each kind it holds, the rule that lets a caller ask for one
// (build.php).
$refuseKinds = static function (array $held) use ($buildName): void {
    $beyond = qs_key_kinds_not_callers($held);
    if ($beyond !== []) {
        ApiResponse::create(403, 'auth.forbidden')
            ->withMessage('This build carries the project\'s real ' . qs_key_kinds_named($beyond) . ': only someone who may set them may download it')
            ->withData(['command' => 'downloadBuild', 'build' => $buildName, 'kinds' => $beyond])
            ->send();
    }
};
$refuseKinds(qs_build_secret_kinds($buildName));

qs_extension_refusal('zip')?->send();

qs_build_sweep_stale_downloads();

// The temporary archive lives in qs_build/ — the same volume as its source (no
// cross-device copy), outside public/ (no URL reaches it), and inside the
// project's own space rather than a shared system temp directory. Armed before it
// exists, so it is removed however the request ends (qs_temp_file_arm()), and
// readable by the server's own user only, as it can hold keys.
$tmpZip = qs_build_root() . DIRECTORY_SEPARATOR
        . QS_BUILD_DOWNLOAD_TMP_PREFIX . bin2hex(random_bytes(8)) . '.zip';
$zip = new ZipArchive();
qs_temp_file_arm($tmpZip, $zip);
@touch($tmpZip);
@chmod($tmpZip, 0600);

if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage('Failed to create the download archive')
        ->withData(['build' => $buildName])
        ->send();
}

addDirectoryToZip($zip, $buildFolder, $buildName);
// The installation a build was made in stays on the server (QS_BUILD_INSTALLATION_RECORD): the archive that leaves names
// nothing of its layout. A build downloaded and put back by hand is built again where it runs.
$record = $buildName . '/' . QS_BUILD_INSTALLATION_RECORD;
if ($zip->locateName($record) !== false && !$zip->deleteName($record)) {
    @unlink($tmpZip);
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage('Failed to leave the installation record out of the download archive')
        ->withData(['build' => $buildName])
        ->send();
}

if (!$zip->close() || !is_file($tmpZip)) {
    @unlink($tmpZip);
    ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage('Failed to finalise the download archive')
        ->withData(['build' => $buildName])
        ->send();
}

@chmod($tmpZip, 0600);

// Asked again of the archive itself, now that it is closed: while it was made, a key can have been written
// into the build's folder, or the build made again under its name.
$refuseKinds(qs_key_kinds_in_archive($tmpZip));

// The name comes from a directory listing, not from request input, so `build`'s
// own charset validation is not in force on it — a directory created out of band
// could carry a quote or a newline and reach Content-Disposition. Reduce it to
// the charset `build` accepts and fall back to a fixed name if nothing survives.
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $buildName);
if ($safeName === null || $safeName === '' || $safeName[0] === '.') {
    $safeName = 'build';
}
$filename = $safeName . '.zip';

// Stream it, then remove it (the armed removal covers a transfer the client cuts).
if (!qs_temp_archive_send($tmpZip, $filename)) {
    ApiResponse::create(500, 'server.file_read_failed')
        ->withMessage('Failed to read the download archive')
        ->withData(['build' => $buildName])
        ->send();
}
