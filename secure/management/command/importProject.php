<?php
/**
 * importProject Command (Secure Version)
 * 
 * Imports a project from an uploaded ZIP file with secure rebuild approach.
 * PHP files in the ZIP are IGNORED - all PHP is rebuilt from JSON structures.
 * 
 * Security measures:
 * - PHP files in ZIP are refused by the extension allowlist (listed in the response)
 * - config.php rebuilt from validated config.json
 * - routes.php rebuilt from validated routes.json
 * - Page PHP wrappers rebuilt from JSON using JsonToHtmlRenderer (dev mode)
 * 
 * @method POST
 * @route /management/importProject
 * @auth required (projects.create: asked of the user interface, with no
 *       project; as shipped it grants it to anybody signed in)
 * 
 * @param file $file Uploaded ZIP file (required via multipart/form-data)
 * @param string $name The new project's name (optional: the archive's name —
 *                     its config/project.json, else its folder's name). The
 *                     project's id is always drawn (qs_project_id_claim()).
 * @param bool $switch_to Switch to imported project (optional, default: false)
 *                        Not followed for an agent (qs_switch_to_asked()).
 * 
 * @return ApiResponse Import result
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/uploadLimits.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php'; // qs_space_changed
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';
// The keys an import takes from config.json (security: an allowlist) are
// QS_PROJECT_SETTING_KEYS — the list exportProject exports — and each value is
// checked against the rule its writers follow (importFirstInvalidSetting()).
require_once SECURE_FOLDER_PATH . '/src/functions/projectSettings.php';
require_once SECURE_FOLDER_PATH . '/src/functions/languageRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/FileSystem.php'; // qs_delete_tree_rollback
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/** What a person does about an archive refused for the name of a route, a page or a component, or for a snippet's category. */
const IMPORT_NAME_WAY_OUT = 'Rename it in the project it comes from, export that project again, and import the new archive.';

/** The same, for an alias: no command renames one. */
const IMPORT_ALIAS_WAY_OUT = 'Delete it in the project it comes from (deleteAlias), or the page it hides, export that project again, and import the new archive.';

// The extension gate is an ALLOWLIST in filePolicy.php, not a blocklist here.
// A blocklist had to enumerate every dangerous spelling, and missed three: it
// matched '.htaccess' case-sensitively (so '.HTACCESS' passed, and both name
// the same file on a case-insensitive filesystem), and it had never heard of
// '.phtm' or 'web.config'. It also validated no content at all, so an entry
// named '.png' could hold anything.

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Body parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_importProject(array $params = [], array $urlParams = []): ApiResponse {
    
    require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
    // The upload's place in the caller's window is taken here, and given back as the
    // request ends unless the import is made (qs_quota_upload_keep(), below).
    $quotaUserId = (string) qs_caller_id();
    $rateWait = qs_quota_upload_admit($quotaUserId);
    if ($rateWait > 0) {
        return ApiResponse::create(429, 'quota.rate_limited')
            ->withMessage(qs_quota_rate_message($rateWait))
            ->withData(['retry_after' => $rateWait]);
    }

    // Without its extension PHP opens no archive.
    $refusal = qs_extension_refusal('zip');
    if ($refusal !== null) {
        return $refusal;
    }
    
    // Check for uploaded file
    $uploadedFile = null;
    $zipPath = null;
    
    // Method 1: Check $_FILES for uploaded file
    if (!empty($_FILES['file'])) {
        $file = $_FILES['file'];
        
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $uploadError = getUploadErrorMessage($file['error']);
            return ApiResponse::create(400, 'upload.failed')
                ->withMessage("File upload failed: $uploadError")
                ->withData(['error_code' => $file['error'], 'error' => $uploadError]);
        }
        
        // Validate file type
        $mimeType = mime_content_type($file['tmp_name']);
        $allowedMimes = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
        
        if (!in_array($mimeType, $allowedMimes) && pathinfo($file['name'], PATHINFO_EXTENSION) !== 'zip') {
            return ApiResponse::create(400, 'validation.invalid_type')
                ->withMessage('File must be a ZIP archive')
                ->withData(['received_type' => $mimeType]);
        }
        
        $zipPath = $file['tmp_name'];
        $uploadedFile = $file['name'];
    }
    // An uploaded file is the ONLY way an archive gets in.
    else {
        // Same distinction uploadAsset draws: an archive PHP discarded for
        // exceeding post_max_size arrives here looking exactly like no archive
        // at all. An import ZIP is the one upload most likely to be big, so this
        // is the surface where the wrong answer costs the most.
        $breach = qs_post_body_discarded();
        if ($breach !== null) {
            return ApiResponse::create(413, 'request.body_too_large')
                ->withMessage(qs_post_too_large_message($breach))
                ->withData(qs_post_too_large_data($breach));
        }

        // transport_max, not effective_max: an archive is not an asset and has
        // no per-category cap, so the ceiling that applies to it is the server's.
        $limits = qs_upload_limits();
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage('No file uploaded')
            ->withData([
                'max_file_size'       => $limits['transport_max'],
                'max_file_size_human' => qs_format_size($limits['transport_max']),
            ])
            ->withErrors(['file' => 'Required. Upload a ZIP file as multipart/form-data.']);
    }
    // The name sent, checked before the archive is opened; '' or absent takes the
    // archive's name below.
    $sentName = null;
    $rawName = $params['name'] ?? null;
    if ($rawName !== null && !(is_string($rawName) && trim($rawName) === '')) {
        $problem = qs_project_name_problem($rawName, $sentName);
        if ($problem !== null) {
            return qs_project_name_refusal($problem);
        }
    }
    $switchTo = qs_switch_to_asked($params);
    
    // Open and validate ZIP
    $zip = new ZipArchive();
    $result = $zip->open($zipPath);
    
    if ($result !== true) {
        return ApiResponse::create(400, 'validation.invalid_zip')
            ->withMessage('Invalid or corrupted ZIP file')
            ->withData(['error_code' => $result]);
    }

    // SECURITY — resource limits, enforced from the archive's own
    // central directory BEFORE a single byte is extracted. getFromIndex()
    // reads an entry fully into memory, so without a cap an uploaded archive
    // is an unbounded allocation and an unbounded number of files on disk.
    $archiveBytes = 0;
    $limitBreach = checkArchiveLimits($zip, $archiveBytes);
    if ($limitBreach !== null) {
        $zip->close();
        return ApiResponse::create(413, 'validation.size_limit_exceeded')
            ->withMessage($limitBreach['message'])
            ->withData($limitBreach['data']);
    }

    // The STORAGE axis. The archive's UNCOMPRESSED total is what will land on
    // disk, and checkArchiveLimits has just walked the central directory to
    // compute it — so this costs nothing beyond the comparison. Checked before
    // the project directory is created, so a refusal leaves nothing behind.
    $refusal = qs_storage_refusal(null, $archiveBytes);
    if ($refusal !== null) {
        $zip->close();
        return $refusal;
    }

    // Find project folder in ZIP
    $projectFolder = findProjectFolderInZip($zip);
    
    if ($projectFolder === null) {
        $zip->close();
        return ApiResponse::create(400, 'validation.invalid_structure')
            ->withMessage('Invalid project structure in ZIP')
            ->withErrors(['structure' => 'ZIP must contain a project folder with config.json, routes.json, or templates/model/json/']);
    }

    // A drawing is written as it is cleaned: with one in the archive, and nothing to clean it with, no project is made.
    $refusal = qs_extension_refusal('dom');
    if ($refusal !== null && importHoldsDrawing($zip, $projectFolder['prefix'])) {
        $zip->close();
        return $refusal;
    }
    
    // Every entry's name, and every file the site is read from — pages,
    // components, menu, footer, snippets, settings, routes, translations, data —
    // is checked before the project directory exists, and the first one that
    // fails refuses the WHOLE import: a name that is not a clean relative path, a
    // file that cannot be read, does not parse, or is refused by the archive
    // content check, and a structure that carries an unsafe attribute, a blocked
    // tag or an invalid component reference. Importing the rest would ship a
    // project with a hole in it — a dropped page's route survives and 404s, a
    // dropped translation leaves a language showing raw keys. A refused import
    // creates nothing.
    $archiveFailure = importFirstStructureFailure($zip, $projectFolder['prefix']);
    if ($archiveFailure !== null) {
        $zip->close();
        return qs_unsafe_structure_param_response($archiveFailure);
    }

    $metadata = $zip->getFromName($projectFolder['prefix'] . 'export_info.json');
    $metadata = is_string($metadata) ? json_decode($metadata, true) : null;
    $sourceId = $metadata['project']['id'] ?? null;

    // The new project's name: the one sent, else the archive's own.
    $projectDisplayName = $sentName ?? importArchiveName($zip, $projectFolder);
    if ($projectDisplayName === null) {
        $zip->close();
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage('The archive names no project name this installation can use; send one as name.')
            ->withErrors([['field' => 'name', 'reason' => 'required', 'max_length' => QS_PROJECT_NAME_MAX]]);
    }

    // The id is never the archive's: it is drawn as the project folder is made,
    // so an import can neither take nor reassign an id — a project's identity and
    // its browser-storage namespace.
    // Create the project directory under a drawn id (exclusively), then its structure
    $projectName = qs_project_id_claim();
    if ($projectName === null) {
        $zip->close();
        return ApiResponse::create(500, 'server.directory_create_failed')
            ->withMessage('Failed to create project directory');
    }
    $projectPath = SECURE_FOLDER_PATH . '/projects/' . $projectName;
    $finishCreation = qs_project_creation_guard($projectPath);
    
    // Create required subdirectories
    $requiredDirs = [
        '/templates',
        '/templates/pages',
        '/templates/components',
        '/templates/model',
        '/templates/model/json',
        '/templates/model/json/pages',
        '/templates/model/json/components',
        '/config',
        '/translate',
        '/data',
        '/public',
        '/public/assets',
        '/public/style'
    ];
    foreach ($requiredDirs as $dir) {
        @mkdir($projectPath . $dir, 0755, true);
    }
    
    // Extract files (allowlisted extensions + content validation; refusals tracked)
    // No 'skipped_php' bucket: the allowlist refuses every executable spelling
    // before a blocklist would have seen it, so a separate PHP counter could
    // only ever report 0 while files were in fact being refused — a misleading
    // signal on a security-relevant response. 'skipped_disallowed' replaces it
    // and names the reason for each refusal.
    $stats = ['files' => 0, 'directories' => 0, 'total_size' => 0,
              'skipped_unsafe' => [], 'skipped_disallowed' => []];
    $extractResult = extractProjectFromZipSecure($zip, $projectFolder['prefix'], $projectPath, $stats);
    
    $zip->close();
    
    if (!$extractResult['success']) {
        qs_delete_tree_rollback($projectPath, 'importProject');
        return ApiResponse::create(500, 'server.extract_failed')
            ->withMessage('Failed to extract project files')
            ->withData(['error' => $extractResult['error']]);
    }

    // The key files the archive carried are written at the default mode: they are made
    // readable by the server's own user only, as their writer leaves them.
    require_once SECURE_FOLDER_PATH . '/src/functions/projectKeyFiles.php';
    qs_project_key_files_protect($projectPath);

    // Rebuild PHP files from JSON (secure approach)
    $rebuildResult = rebuildPhpFromJson($projectPath);
    
    if (!$rebuildResult['success']) {
        qs_delete_tree_rollback($projectPath, 'importProject');
        return ApiResponse::create(500, 'server.rebuild_failed')
            ->withMessage('Failed to rebuild PHP files from JSON')
            ->withData(['error' => $rebuildResult['error']]);
    }
    
    // Validate imported project has required files
    $validation = validateImportedProject($projectPath);

    if (!$validation['valid']) {
        qs_delete_tree_rollback($projectPath, 'importProject');
        return ApiResponse::create(400, 'validation.incomplete_project')
            ->withMessage('Imported project is incomplete')
            ->withErrors($validation['errors']);
    }

    // The project's name, in its own file: written over whatever name file the
    // archive carried.
    if (!qs_project_name_write($projectPath, $projectDisplayName)) {
        qs_delete_tree_rollback($projectPath, 'importProject');
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write the project name');
    }
    
    if (is_string($sourceId) && is_valid_project_name($sourceId)) {
        require_once SECURE_FOLDER_PATH . '/src/functions/consentLayerHelpers.php';
        $policyRefusal = rebindCopiedCookiePolicy($projectPath, $sourceId, $projectName);
        if ($policyRefusal !== null) {
            qs_delete_tree_rollback($projectPath, 'importProject');
            return $policyRefusal;
        }
    }

    // Nothing an archive holds says who belongs to a project: a file of it that once did
    // is a file like another, read by nothing. The importer owns the project, since the
    // user interface is told that they created it (below).
    $importerId = $quotaUserId !== '' ? $quotaUserId : null;
    if ($importerId === null) {
        qs_delete_tree_rollback($projectPath, 'importProject');
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to initialise imported project membership');
    }

    // The project's generated scripts (its API client registry, its enums, its route table), which an archive never
    // carries: made now from the imported data, as the panel makes them, so the project is whole on disk before anyone
    // opens it. They are derived files, so one that cannot be written does not fail the import: a page of the project
    // makes a missing one before it is served (surfaceB.php).
    require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
    qs_regenerate_project_scripts($projectPath, $projectName);

    // Load project info
    $projectInfo = getImportedProjectInfo($projectPath);

    $result = [
        'project' => $projectName,
        'name' => $projectDisplayName,
        'path' => QS_PATH_SECURE . '/projects/' . $projectName,
        'imported' => true,
        'source_file' => $uploadedFile,
        'files_count' => $stats['files'],
        'directories_count' => $stats['directories'],
        'total_size' => qs_format_size((int) $stats['total_size']),
        'routes_count' => $projectInfo['routes_count'],
        'languages' => $projectInfo['languages'],
        'switched_to' => false,
        'security' => [
            'format' => 'v2.0-secure',
            'php_rebuilt_from_json' => true,
            // Entries whose folder the filesystem would not create (a reserved
            // device name on Windows, say). An entry whose NAME escapes the
            // project, or is not a clean relative path, never gets this far:
            // importFirstStructureFailure() refuses the whole archive for it.
            'skipped_unsafe_paths' => count($stats['skipped_unsafe']),
            'skipped_unsafe' => $stats['skipped_unsafe'],
            // Entries refused by the hidden-path rule, the extension allowlist or
            // content validation. Reported rather than fatal: one stray file must
            // not block an otherwise legitimate import, but it must never be
            // silent. A file the site reads, or a stylesheet, is never listed here —
            // importFirstStructureFailure() refuses the whole archive for it instead.
            'skipped_disallowed_files' => count($stats['skipped_disallowed']),
            'skipped_disallowed' => $stats['skipped_disallowed'],
            'membership' => 'importer set as sole owner, whatever the archive holds'
        ],
        'rebuild_stats' => $rebuildResult['stats'] ?? []
    ];
    
    // The user interface is told last, when nothing of the project can fail any more;
    // should that fault, the folder goes, and the request ends on the crash answer.
    $finishCreation();
    qs_user_tell(
        static fn (\QuickSite\People $people) => $people->projectCreated($projectName, $importerId),
        static function () use ($projectPath): void {
            qs_delete_tree_rollback($projectPath, 'importProject');
        }
    );
    // Its size is told once the request ends; a measure left under the same id is not this project's.
    qs_space_changed($projectName);
    // The import is on disk, so it counts in the caller's window, whatever comes after.
    qs_quota_upload_keep();
    // The words that were none (a yes, a no, a null), each by its language and its key: an answer without the field left none out.
    $wordsLeftOut = $stats['words_left_out'] ?? [];
    if ($wordsLeftOut !== []) {
        $result['words_left_out'] = $wordsLeftOut;
    }

    // With switch_to, the project the importer edits in the panel becomes this one, and
    // nobody else's, as in createProject.
    if ($switchTo) {
        qs_user_ask(static fn (\QuickSite\People $people) => $people->selectProject($importerId, $projectName));
        $result['switched_to'] = true;
    }
    $result['owner_user_id'] = $importerId;

    return ApiResponse::create(201, 'resource.imported')
        ->withMessage("Project '$projectDisplayName #$projectName' imported successfully (secure rebuild)"
            . ($wordsLeftOut === [] ? '' : ', but for ' . count($wordsLeftOut) . ' translation(s) whose value is neither a text nor a number (words_left_out)'))
        ->withData($result);
}

/**
 * Enforce archive resource limits from the ZIP's central directory.
 *
 * Reads only the per-entry headers (statIndex), so a bomb is refused without
 * decompressing anything. Limits and their defaults live in filePolicy.php.
 *
 * @param int|null $totalBytes OUT: uncompressed total of every entry, set only
 *                             when the archive passes. The walk needed to reach
 *                             that number is the walk this function already
 *                             does, so the storage question reuses it
 *                             rather than opening the central directory twice.
 * @return array{message:string, data:array}|null Null when the archive is within limits
 */
function checkArchiveLimits(ZipArchive $zip, ?int &$totalBytes = null): ?array {
    $limits = qs_archive_limits();
    $totalBytes = 0;

    if ($zip->numFiles > $limits['max_entries']) {
        return ['message' => 'Archive contains too many entries', 'data' => [
            'entries' => $zip->numFiles,
            'max_entries' => $limits['max_entries'],
        ]];
    }

    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false) {
            continue;
        }
        $size = (int)($stat['size'] ?? 0);
        $comp = (int)($stat['comp_size'] ?? 0);

        if ($size > $limits['max_entry_bytes']) {
            return ['message' => 'Archive contains an entry that is too large', 'data' => [
                'entry' => (string)($stat['name'] ?? ''),
                'uncompressed_bytes' => $size,
                'max_entry_bytes' => $limits['max_entry_bytes'],
            ]];
        }

        // A high uncompressed:compressed ratio is the signature of a
        // decompression bomb. Tiny entries are exempt: a few hundred bytes
        // expanding from a dozen is ordinary compression, not an attack.
        if ($comp > 0 && $size > 1024 && intdiv($size, $comp) > $limits['max_ratio']) {
            return ['message' => 'Archive contains an entry compressed beyond the allowed ratio (raise max_ratio in ' . QS_PATH_SECURE . '/management/config/import-policy.php)', 'data' => [
                'entry' => (string)($stat['name'] ?? ''),
                'ratio' => intdiv($size, $comp) . ':1',
                'max_ratio' => $limits['max_ratio'] . ':1',
            ]];
        }

        $total += $size;
        if ($total > $limits['max_total_bytes']) {
            return ['message' => 'Archive total uncompressed size is too large', 'data' => [
                'uncompressed_bytes_so_far' => $total,
                'max_total_bytes' => $limits['max_total_bytes'],
            ]];
        }
    }

    $totalBytes = $total;
    return null;
}

/**
 * Find the project folder in the archive, as exportProject writes it: the folder
 * holding config.json, routes.json or templates/model/json/, or the archive's
 * root. Whether the folder holds what an import requires is the archive gate's
 * question (importFirstStructureFailure()), which names what is missing.
 */
function findProjectFolderInZip(ZipArchive $zip): ?array {
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $parts = explode('/', $name);

        $filename = basename($name);

        if ($filename === 'config.json' || $filename === 'routes.json') {
            if (count($parts) === 1) {
                return ['name' => 'imported_project', 'prefix' => ''];
            } elseif (count($parts) === 2) {
                return ['name' => $parts[0], 'prefix' => $parts[0] . '/'];
            }
        }

        if (strpos($name, 'templates/model/json/') !== false) {
            // Extract project folder name from path
            $jsonPos = strpos($name, '/templates/model/json/');
            if ($jsonPos > 0) {
                $projectFolder = substr($name, 0, $jsonPos);
                $firstSlash = strpos($projectFolder, '/');
                if ($firstSlash === false) {
                    return ['name' => $projectFolder, 'prefix' => $projectFolder . '/'];
                }
            }
        }
    }

    return null;
}

/**
 * Extract project from ZIP (secure: skip PHP files)
 */
function extractProjectFromZipSecure(ZipArchive $zip, string $prefix, string $destPath, array &$stats): array {
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $relativePath = $name === false ? null : importEntryRelativePath($name, $prefix);
        if ($relativePath === null) {
            continue;
        }
        $isDirectory = substr($name, -1) === '/';

        // SECURITY — the entry name is fully attacker-controlled, and it is about
        // to become a filesystem path: 'proj/../../../evil.json' would resolve
        // OUTSIDE the new project directory, and 'templates//model/…' would land on
        // a real page under a spelling no check recognises. The extension filter
        // below does NOT stop either — a .json written to the wrong place is still
        // an escape. importFirstStructureFailure() refused every name that is not a
        // clean relative path before the project directory existed, so one here
        // means that gate is broken; the import then fails whole, like the other
        // second layers below.
        $nameRefusal = importEntryNameRefusal($relativePath, $isDirectory);
        if ($nameRefusal !== null) {
            return ['success' => false, 'error' => "$relativePath: $nameRefusal"];
        }

        // Skip export_info.json (metadata file)
        if ($relativePath === 'export_info.json') {
            continue;
        }

        $destFilePath = $destPath . '/' . $relativePath;
        $siteData = importIsSiteData($relativePath);

        // If directory (ends with /)
        if ($isDirectory) {
            // A directory name that the OS refuses (a reserved device name,
            // invalid characters) is the archive's problem, not the import's.
            // Skip and report it under skipped_unsafe rather than failing the
            // whole import over one folder.
            if (!is_dir($destFilePath) && !@mkdir($destFilePath, 0755, true) && !is_dir($destFilePath)) {
                $stats['skipped_unsafe'][] = $relativePath . ' (unusable directory name)';
                continue;
            }
            $stats['directories']++;
            continue;
        }

        // SECURITY — no HIDDEN segment anywhere in the path. An
        // archive carries a website, not a working tree: `.git/`, `.svn/` and
        // `.idea/` are tooling leftovers, and a published `.git/` discloses the
        // whole source history. The extension allowlist alone did not stop them
        // — `.git/config.json` and `.idea/workspace.xml` have permitted
        // extensions. Deployment-owned hidden paths (a `/.well-known/` TLS
        // challenge, server config) belong in the deployment's own web root.
        if (qs_policy_has_hidden_segment($relativePath)) {
            $stats['skipped_disallowed'][] = $relativePath . ' (hidden path segment)';
            continue;
        }

        // SECURITY — ALLOWLIST. Anything whose extension is not
        // explicitly permitted is refused, so a spelling nobody predicted
        // ('.phtm', 'web.config') and a case variant of one that was
        // ('.HTACCESS') are both refused by default rather than by enumeration.
        // A file the site reads was already held to it by the gate, so a refusal
        // here fails whole, like every other second layer.
        if (!qs_import_allows_extension($relativePath)) {
            if ($siteData) {
                return ['success' => false, 'error' => "$relativePath: the import policy does not allow this file type"];
            }
            $stats['skipped_disallowed'][] = $relativePath;
            continue;
        }

        // Ensure parent directory exists
        $parentDir = dirname($destFilePath);
        if (!is_dir($parentDir) && !@mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
            $stats['skipped_unsafe'][] = $relativePath . ' (unusable directory name)';
            continue;
        }

        // Extract file
        $content = $zip->getFromIndex($i);
        if ($content === false) {
            return ['success' => false, 'error' => "Failed to read file from ZIP: $relativePath"];
        }

        // SECURITY — the name must not lie about the content. An allowed
        // extension is necessary but not sufficient: '.png' holding PHP source
        // passes any extension check ever written. SVG comes back sanitised, so
        // write what the validator returns, not the raw bytes. A refused entry is
        // skipped and reported while the rest imports — unless it is a file the
        // site reads or a stylesheet, which the gate checked the same way: a
        // refusal of one here fails the whole import (the second layer). The files
        // the site reads are also the only entries the check treats as never
        // served, which exempts their text from the PHP-opening-tag rule — see
        // importIsSiteData().
        $verdict = qs_import_validate_content($relativePath, $content, $siteData);
        if (!$verdict['ok']) {
            if ($siteData || importIsStylesheet($relativePath)) {
                return ['success' => false, 'error' => "$relativePath: {$verdict['reason']}"];
            }
            $stats['skipped_disallowed'][] = $relativePath . ' (' . $verdict['reason'] . ')';
            continue;
        }
        $content = $verdict['content'];

        // SECURITY — the structure gates' SECOND LAYER. Every gate above
        // constrains an entry's PATH, EXTENSION or CONTENT SHAPE; none of them
        // looks at a tag name or a component reference inside a well-formed
        // structure, which is how an archive would put a node the renderer
        // refuses ('script', or anything off the allowlist) or a reference that
        // walks out of the components directory straight into stored data. The
        // same shared policies the write-side writers use — one helper, one answer.
        //
        // importFirstStructureFailure() ran the content check and both of these
        // over the same entries before the project directory existed, and refused
        // the WHOLE archive on any failure — so an archive that got this far
        // passes them, and a failure here means that gate is broken. The answer
        // is then the gate's own: the import fails whole and is rolled back.
        // Skipping the entry instead would ship a project with a hole in it.
        $badTag = importFirstUnrenderableTag($relativePath, $content);
        if ($badTag !== null) {
            return ['success' => false, 'error' => "$relativePath: blocked tag '$badTag'"];
        }
        $badRef = importFirstInvalidComponentReference($relativePath, $content);
        if ($badRef !== null) {
            return ['success' => false, 'error' => "$relativePath: invalid component reference '$badRef'"];
        }

        // A language's words, held to what setTranslationKeys holds them to: what is no word is left out, and named.
        require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php'; // qs_translation_keep_words
        if (preg_match('#^translate/([^/]+)\.json$#Di', $relativePath, $words) === 1) {
            $noWords = [];
            $kept = qs_translation_keep_words((array) json_decode($content, true), $noWords);
            if ($noWords !== []) {
                $content = (string) json_encode($kept === [] ? new stdClass() : $kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                foreach ($noWords as $one) {
                    $stats['words_left_out'][] = ['language' => $words[1]] + $one;
                }
            }
        }

        if (strtolower($relativePath) === 'data/aliases.json') {
            $content = importAliasesAsStored($content);
        }

        if (file_put_contents($destFilePath, $content) === false) {
            return ['success' => false, 'error' => "Failed to write file: $relativePath"];
        }

        $stats['files']++;
        $stats['total_size'] += strlen($content);
    }

    return ['success' => true];
}

/**
 * An archive entry's path inside the project folder, `/`-separated — the one
 * derivation the archive gate and the extraction share, so they judge the same
 * string — or null for an entry the import does not extract: one outside the
 * project folder, and the project folder's own directory entry.
 *
 * @param string $name   the entry's name in the archive
 * @param string $prefix the project folder's name plus `/`, or '' for an archive
 *                       whose project sits at its root
 */
function importEntryRelativePath(string $name, string $prefix): ?string {
    if ($prefix !== '' && strpos($name, $prefix) !== 0) {
        return null;
    }
    $relativePath = str_replace('\\', '/', substr($name, strlen($prefix)));
    return $relativePath === '' ? null : $relativePath;
}

/**
 * Why an archive entry's name is not a clean relative path, or null when it is.
 *
 * Every check an import makes reads the entry's NAME — a page is a `.json` under
 * `templates/model/json/` — while the extraction writes it at `<project>/<name>`
 * and lets the filesystem resolve that. The two agree only when the name has one
 * spelling. `templates//model/json/…` and `templates/./model/json/…` land on the
 * real page path on every OS, and on Windows `templates./…` can too — a trailing
 * dot or space is not part of a Windows folder name. None of them starts with
 * `templates/model/json/`, so a check that reads the name would pass a page it
 * never looked at, or skip one the site needs. `..` walks out of the project. So a
 * clean name is relative (no leading slash, no drive letter), holds no NUL byte,
 * and is made of segments that are neither empty, `.` nor `..`, and do not end in
 * a dot or a space.
 *
 * Case is a spelling too. The engine reads `config.json`, `routes.json` and the
 * folders `config/`, `translate/`, `data/`, `snippets/`, `public/` and
 * `templates/model/json/`, with its `pages/` and `components/`, by those exact names; on Windows `CONFIG.JSON` or
 * `Templates/` lands on them, on Linux it is another file the engine never reads.
 * So a name that matches one of them only when case is ignored is not clean
 * either, and an archive imports the same way on every system.
 *
 * exportProject never writes another shape — every name it carries is one the
 * engine chose or validated — so a name that fails comes from an archive built
 * some other way, and the whole archive is refused for it.
 *
 * @param string $relativePath the entry's path inside the project folder (importEntryRelativePath())
 * @param bool   $isDirectory  a directory entry, whose name ends in the one `/` the format gives it
 * @return string|null the refusal message, or null for a clean name
 */
function importEntryNameRefusal(string $relativePath, bool $isDirectory): ?string {
    if (strpos($relativePath, "\0") !== false) {
        return 'Not a clean path: it contains a NUL byte.';
    }
    if ($isDirectory && substr($relativePath, -1) === '/') {
        $relativePath = substr($relativePath, 0, -1);
    }
    if ($relativePath !== '' && ($relativePath[0] === '/' || preg_match('#^[a-zA-Z]:#', $relativePath))) {
        return 'Not a clean path: it is absolute.';
    }
    foreach (explode('/', $relativePath) as $segment) {
        if ($segment === '') {
            return 'Not a clean path: it has an empty segment (two slashes in a row).';
        }
        if ($segment === '.' || $segment === '..') {
            return "Not a clean path: it has a '.' or '..' segment.";
        }
        $last = substr($segment, -1);
        if ($last === '.' || $last === ' ') {
            return 'Not a clean path: a segment ends in a dot or a space.';
        }
    }
    $probe = $isDirectory ? $relativePath . '/' : $relativePath;
    foreach (['config.json', 'routes.json', 'config/', QS_PROJECT_NAME_FILE, 'translate/', 'data/', 'snippets/', 'public/',
              'templates/', 'templates/model/', 'templates/model/json/', 'templates/model/json/pages/',
              'templates/model/json/components/'] as $fixed) {
        $spelled = substr($fixed, -1) === '/' ? substr($probe, 0, strlen($fixed)) : $probe;
        if ($spelled !== $fixed && strcasecmp($spelled, $fixed) === 0) {
            return "Not a clean path: '{$spelled}' must be spelled '{$fixed}', the one spelling the engine reads.";
        }
    }
    return null;
}

/**
 * Why an entry names a page or a component as no command could, or null when it
 * does not, or names neither.
 *
 * A page is `templates/model/json/pages/` and its route, a component
 * `templates/model/json/components/` and its name, so an archive's file names ARE
 * names: the panel lists them, writes them into its own addresses and sends them
 * to the commands. Each is held to the rule every command that opens one asks: a
 * page's qs_page_name_shape_error(), a component's qs_is_valid_component_reference().
 * A `:name` part of a route is `__name` on disk (paramRoutePathToFs()), so a `:`
 * in a file's name is not one the engine writes. What is at a hidden path is never
 * written, and any other kind of file in the two folders is no page and no component.
 *
 * @param string $relativePath the entry's path inside the project folder, a clean one
 * @param bool   $isDirectory  a directory entry: a page's folder, whose name is judged as the page's
 * @return string|null the refusal message, naming the part at fault
 */
function importNameRefusal(string $relativePath, bool $isDirectory): ?string {
    if (qs_policy_has_hidden_segment($relativePath) || (!$isDirectory && importStructureKind($relativePath) !== 'model')) {
        return null;
    }
    $name = $isDirectory ? rtrim($relativePath, '/') . '/' : substr($relativePath, 0, -5);
    $pages = 'templates/model/json/pages/';
    $components = 'templates/model/json/components/';
    if (str_starts_with($name, $pages) && strlen($name) > strlen($pages)) {
        $page = rtrim(substr($name, strlen($pages)), '/');
        $shape = qs_page_name_shape_error($page);
        if ($shape !== null || $page !== paramRoutePathToFs($page)) {
            return "No page can be named '{$page}'. " . ($shape['message'] ?? "A route's ':name' part is stored as '__name'") . '. ' . IMPORT_NAME_WAY_OUT;
        }
    }
    if (!$isDirectory && str_starts_with($name, $components)) {
        $component = substr($name, strlen($components));
        if (!qs_is_valid_component_reference($component)) {
            return "No component can be named '{$component}'. " . RegexPatterns::getDescription('component_name') . '. ' . IMPORT_NAME_WAY_OUT;
        }
    }
    return null;
}


/**
 * The first route of an archive's routes.json that no command could have named, or
 * null. Each key is one part of a route and each value the object of the routes
 * under it, whatever the depth; a whole route is held to the rule of a page's name
 * (qs_page_name_shape_error()).
 *
 * @param array  $routes routes.json decoded, or the routes under $parent
 * @return array{value:string, message:string}|null
 */
function importFirstInvalidRoute(array $routes, string $parent = ''): ?array {
    foreach ($routes as $part => $under) {
        $part = (string) $part;
        $route = $parent . $part;
        $shape = qs_page_name_shape_error($route);
        if ($part === '' || strpos($part, '/') !== false || $shape !== null) {
            return ['value' => $route, 'message' => "No route can be named '{$route}'. "
                . ($shape['message'] ?? "Each part of a route is a name of its own, holding the routes under it") . '. ' . IMPORT_NAME_WAY_OUT];
        }
        if (!is_array($under)) {
            return ['value' => $route, 'message' => "The route '{$route}' must hold the object of the routes under it, empty when it has none."];
        }
        $inner = importFirstInvalidRoute($under, $route . '/');
        if ($inner !== null) {
            return $inner;
        }
    }
    return null;
}

/**
 * The first route of an archive that leads to the page file of another one, or null. A route's page is
 * `<route>/<last part>.json`, else `<route>.json` (resolvePageJsonPath()), so a route named as its parent that has no
 * page of its own shows its parent's; `:name` and `__name` are one name on the disk; and two routes that differ by case
 * alone are one on a disk that ignores it, whichever server the archive is opened on. Editing or deleting one of the
 * two would touch the other's page.
 *
 * @param list<string>        $routes the archive's routes, each whole
 * @param array<string, true> $pages  its page files, by their path under pages/, in lower case
 * @return array{value:string, message:string}|null
 */
function importFirstSharedPage(array $routes, array $pages): ?array {
    $taken = [];
    foreach ($routes as $route) {
        $path = strtolower(paramRoutePathToFs($route));
        $own = $path . '/' . basename($path) . '.json';
        $file = isset($pages[$own]) || !isset($pages["{$path}.json"]) ? $own : "{$path}.json";
        if (isset($taken[$file])) {
            return ['value' => $route, 'message' => "The routes '{$taken[$file]}' and '{$route}' lead to one page file, so a change of one page would change the other. "
                . IMPORT_NAME_WAY_OUT];
        }
        $taken[$file] = $route;
    }
    return null;
}

/**
 * The first alias that cannot be stored, or null: its name (qs_alias_name_problem()), written
 * as it is stored, the way it leads, and a target that is an address of a site. An archive can hold addresses the router skips,
 * since adding a language or another alias can change which addresses a visitor reaches.
 *
 * @param array $aliases data/aliases.json decoded
 * @param array $routes  the archive's routes
 * @return array{value:string, message:string}|null
 */
function importFirstInvalidAlias(array $aliases, array $routes): ?array {
    require_once SECURE_FOLDER_PATH . '/src/functions/aliasPolicy.php';
    foreach ($aliases as $alias => $info) {
        $alias = (string) $alias;
        $target = is_array($info) ? ($info['target'] ?? null) : null;
        $problem = qs_alias_path($alias) !== $alias ? "The alias '{$alias}' is not written as an address: one slash before it, none after"
            : (qs_alias_name_problem($alias, $routes, stored: true)['message'] ?? null);
        if ($problem === null && (!is_string($target) || qs_alias_path($target) !== $target || qs_alias_target($target) === $alias
            || (qs_page_name_shape_error(trim(qs_alias_target($target), '/')) !== null && !RegexPatterns::match('url_alias', $target)))) {
            $problem = "The alias '{$alias}' has no target that is another address of the site";
        }
        if ($problem === null && !in_array($info['type'] ?? 'redirect', QS_ALIAS_TYPES, true)) {
            $problem = "The alias '{$alias}' leads in no way there is: its type is one of " . implode(', ', QS_ALIAS_TYPES);
        }
        if ($problem !== null) {
            return ['value' => $alias, 'message' => $problem . '. ' . IMPORT_ALIAS_WAY_OUT];
        }
    }
    return null;
}

/**
 * An archive's data/aliases.json as createAlias stores one: each target as qs_alias_target() gives it. The archive's own
 * text when that changes none.
 *
 * @param string $content the entry's text, which importFirstInvalidAlias() accepted
 */
function importAliasesAsStored(string $content): string {
    require_once SECURE_FOLDER_PATH . '/src/functions/aliasPolicy.php';
    $aliases = json_decode($content, true);
    $stored = $aliases;
    foreach ($aliases as $alias => $info) {
        $stored[$alias]['target'] = qs_alias_target($info['target']);
    }
    return $stored === $aliases ? $content : json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/**
 * Which archive entries hold STRUCTURE — the one definition the archive gate,
 * the two site predicates below and the extraction share, so they can never
 * disagree about which entries they walk.
 *
 * Deliberately narrow. A structure walk follows `children` and trips on a `tag`
 * or a `component` key — which is exactly right for a page/component/menu/footer
 * tree, and exactly WRONG for the author's own data. A `data/items.json` holding
 * `[{"tag":"newsletter",...}]` is legitimate content, not markup, and gating it
 * would refuse a file the site depends on. So an entry holds structure only when
 * it is a `.json` file in one of the two places structure lives:
 *   - templates/model/json/  — pages, components, menu.json, footer.json;
 *     the file IS the tree.
 *   - snippets/              — a snippet wraps its tree under `structure`, and
 *     insertSnippet copies that tree into a page.
 * and not at a hidden path: the extraction never writes one (see
 * qs_policy_has_hidden_segment()), so nothing there is ever read as structure,
 * and a tooling leftover such as a `._about.json` is skipped like any other.
 * Paths are matched case-insensitively: NTFS resolves 'Templates/' and
 * 'templates/' to one directory, so a case variant must not slip the gate. The
 * name is a clean one by the time this is asked (importEntryNameRefusal()), so
 * its spelling is the place it lands.
 *
 * @param string $relativePath the entry's path inside the project folder, `/`-separated
 * @return string|null 'model' or 'snippet', or null when the entry holds no structure
 */
function importStructureKind(string $relativePath): ?string {
    $lower = strtolower($relativePath);
    if (substr($lower, -5) !== '.json' || qs_policy_has_hidden_segment($relativePath)) {
        return null;
    }
    if (strpos($lower, 'templates/model/json/') === 0) {
        return 'model';
    }
    if (strpos($lower, 'snippets/') === 0) {
        return 'snippet';
    }
    return null;
}

/**
 * Is this entry one of the JSON files the site is read from — the project's own
 * data? The one definition the archive gate, the extraction and the content
 * check's never-served exemption share.
 *
 * Every structure file (importStructureKind()), and every other `.json` file the
 * project is read from:
 *   - config.json and routes.json at the project root — the import rebuilds
 *     config.php and routes.php from them;
 *   - config/   — per-project settings (route layout, sitemap, …);
 *   - translate/ — every language's text;
 *   - data/     — aliases, API endpoints, asset metadata and the rest.
 * Not at a hidden path, for the reason importStructureKind() gives.
 *
 * Two rules follow from being one of them. A file the site reads that cannot be
 * read or used refuses the whole archive, because importing the rest ships a
 * project with a hole in it: a route whose page is missing, a language showing
 * raw keys, settings and routes silently replaced by the defaults. And none of
 * them is ever served — a web server reaches only a project's `public/` — so the
 * content check lets their text show a PHP opening tag: every path from these
 * files into generated PHP (`config.php`, `routes.php`, a build's compiled pages)
 * writes values as string literals, never as code.
 *
 * @param string $relativePath the entry's path inside the project folder, `/`-separated
 */
function importIsSiteData(string $relativePath): bool {
    if (importStructureKind($relativePath) !== null) {
        return true;
    }
    $lower = strtolower($relativePath);
    if (substr($lower, -5) !== '.json' || qs_policy_has_hidden_segment($relativePath)) {
        return false;
    }
    if ($lower === 'config.json' || $lower === 'routes.json') {
        return true;
    }
    foreach (['config/', 'translate/', 'data/'] as $folder) {
        if (strpos($lower, $folder) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Is this entry a STYLESHEET — any `.css` file, wherever the archive puts it, not
 * at a hidden path (which the import never writes)?
 *
 * A stylesheet the content check refuses — it opens a PHP block, or holds a
 * construct every command that writes a stylesheet refuses (qs_css_first_danger())
 * — refuses the whole archive rather than being skipped: a project imported
 * without its stylesheet is a site with its styling missing, and the same text is
 * refused however it would arrive.
 *
 * @param string $relativePath the entry's path inside the project folder, `/`-separated
 */
function importIsStylesheet(string $relativePath): bool {
    return qs_policy_extension($relativePath) === 'css' && !qs_policy_has_hidden_segment($relativePath);
}

/**
 * The tag gate's SITE predicate: given an archive entry, return the first tag the
 * render/compile layers would refuse, or null when this entry carries no
 * renderable structure at all (see importStructureKind() for which entries do).
 *
 * @return string|null the offending tag, or null when the entry is clean/irrelevant
 */
function importFirstUnrenderableTag(string $relativePath, string $content): ?string {
    $kind = importStructureKind($relativePath);
    if ($kind === null) {
        return null;
    }
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return null;
    }
    $structure = $kind === 'snippet' ? ($data['structure'] ?? null) : $data;

    return qs_first_unrenderable_tag($structure);
}

/**
 * The component-reference gate's SITE predicate — the exact twin of
 * importFirstUnrenderableTag() above, over the same entries: the author's own
 * data files may legitimately contain a `component` key that means something
 * else entirely.
 *
 * @return string|null the offending reference, or null when the entry is clean
 */
function importFirstInvalidComponentReference(string $relativePath, string $content): ?string {
    $kind = importStructureKind($relativePath);
    if ($kind === null) {
        return null;
    }
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return null;
    }
    $structure = $kind === 'snippet' ? ($data['structure'] ?? null) : $data;

    return qs_first_invalid_component_reference($structure);
}

/**
 * The first item of an archive's storage registry (data/storage.json) that no command
 * could have written, or null when every one is valid: each item is checked by
 * validateStorageItem(), the rule addStorageItem and editStorageItem apply — its key
 * included, never `__proto__`. A description written into an item is not part of its
 * shape (descriptions live in the translation files) and is not checked here.
 *
 * @return array|null ['key' => the item's key, 'message' => the rule it breaks]
 */
function importFirstInvalidStorageItem(array $registry): ?array {
    $items = $registry['items'] ?? [];
    if (!is_array($items)) {
        return ['key' => 'items', 'message' => 'The storage registry\'s items must be a JSON object.'];
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/storageHelpers.php';
    foreach ($items as $id => $item) {
        $id = (string) $id;
        if (!is_array($item)) {
            return ['key' => $id, 'message' => "Storage item '{$id}' must be a JSON object."];
        }
        unset($item['description']);
        $errors = validateStorageItem($id, $item)['errors'];
        if ($errors !== []) {
            $first = $errors[0];
            return ['key' => $id, 'message' => "Storage item '{$id}': "
                . ($first['hint'] ?? "its {$first['field']} is {$first['reason']}" . (isset($first['expected']) ? " (expected {$first['expected']})" : '') . '.')];
        }
    }
    return null;
}

/**
 * The first setting in an archive's config.json that this installation would
 * refuse, or null when every one is valid. config.php is rebuilt from these values
 * and the router, the translator and every language command read them — a
 * language code becomes part of a translation file's path — so a value no command
 * could have written refuses the whole archive.
 *
 * An archive must name its languages: LANGUAGES_SUPPORTED is the one setting it
 * cannot leave out, checked first. The import never chooses a language for a
 * project — an archive without its list is not one exportProject wrote.
 *
 * Then each setting follows the one rule its writers follow,
 * qs_project_setting_error() in projectSettings.php. And every language the
 * archive brings must be in this installation's language list, as a language
 * addLang adds must be: an import adds languages to the installation's projects.
 *
 * Any other setting that is absent (or null) is not checked: the rebuild gives it
 * its default — the default language is the list's first. A key that is not a
 * setting is not imported, so it is not checked either — an archive's language
 * names included: a project stores codes only.
 *
 * @return array|null ['key' => the setting, 'message' => the rule it breaks]
 */
function importFirstInvalidSetting(array $config): ?array {
    if (!isset($config['LANGUAGES_SUPPORTED'])) {
        return ['key' => 'LANGUAGES_SUPPORTED',
                'message' => "LANGUAGES_SUPPORTED is missing, so the archive names no language. It must list the project's languages, each one in this installation's language list."];
    }
    $bad = qs_project_settings_first_error($config);
    if ($bad !== null) {
        return $bad;
    }
    foreach ($config['LANGUAGES_SUPPORTED'] as $code) {
        if (!qs_language_is_listed($code)) {
            // The setting's rule has already made every entry 2 or 3 lowercase
            // letters, so the code is safe to name.
            return ['key' => 'LANGUAGES_SUPPORTED',
                    'message' => "LANGUAGES_SUPPORTED holds '{$code}', which is not in this installation's language list."];
        }
    }
    return null;
}

/**
 * The ARCHIVE GATE: every entry the import would extract is checked before the
 * project directory is created, and the first one that fails refuses the WHOLE
 * archive. A project imported with one page dropped keeps that page's route, and
 * the route 404s; a refused import leaves nothing on disk.
 *
 * First the NAMES, read from the archive's directory before any entry is
 * decompressed. Every entry's name must be a clean relative path — `unsafe_path`
 * otherwise (importEntryNameRefusal()), because only a clean name lands where its
 * spelling says. A page's or a component's must be one a command could have given
 * it — `invalid_name` otherwise (importNameRefusal()).
 * And the project folder must hold `config.json` — `missing_file`
 * otherwise: it is where an archive names its languages, and the import never
 * chooses them for it. So must it `routes.json` when it holds a page beside the
 * first one and the special ones: it is where a page has its address.
 *
 * Then every file the site reads (importIsSiteData()) is checked, per entry the
 * first of:
 *   1. `invalid_json` — the entry cannot be read, does not parse, or does not
 *      decode to a JSON array or object; the site could not read it either;
 *   2. `disallowed_content` — the import policy's extension allowlist or the
 *      archive content check refuses it, as it would at extraction;
 * and the root config.json also `invalid_setting` — no language list, a setting
 * the command that writes it would refuse, or a language this installation's
 * language list does not hold (importFirstInvalidSetting()), named in `value`;
 * and routes.json also `invalid_name`, a route no command could have named
 * (importFirstInvalidRoute()) or one that leads to another's page file
 * (importFirstSharedPage()), in `value`;
 * and data/aliases.json also `invalid_name`, an alias that cannot be stored (importFirstInvalidAlias()), in `value`;
 * and a snippet also `invalid_type`, a part of another kind than createSnippet
 * stores, and `invalid_name`, a category that is none of QuickSite's, an id that is
 * not its file's name or one another snippet of the archive has, in `value`;
 * and a structure file (importStructureKind()) also the first of:
 *   3. `unsafe_value` — an attribute the write gate refuses, naming the node and
 *      the attribute;
 *   4. `blocked_tag` — a tag the renderer refuses;
 *   5. `invalid_component_reference` — a reference the resolver refuses.
 * Every stylesheet (importIsStylesheet()) the import policy allows is checked
 * too, and one that cannot be read or fails the content check — which for a
 * stylesheet includes the scan every stylesheet writer runs — answers
 * `disallowed_content`.
 * Every other entry keeps the extraction's per-entry rule: an asset, a stray file
 * or anything at a hidden path is skipped and reported when refused, while the
 * rest imports.
 *
 * @return array|null the first failure, for qs_unsafe_structure_param_response():
 *                    `file` names the entry and `reason` the check it failed
 */
function importFirstStructureFailure(ZipArchive $zip, string $prefix): ?array {
    $components = [];
    $pages = [];
    $routes = [];
    $snippets = [];
    $hasConfig = false;
    $hasRoutes = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $relativePath = $name === false ? null : importEntryRelativePath($name, $prefix);
        if ($relativePath === null) {
            continue;
        }
        $isDirectory = substr($name, -1) === '/';
        $nameRefusal = importEntryNameRefusal($relativePath, $isDirectory);
        if ($nameRefusal !== null) {
            return ['file' => $relativePath, 'reason' => 'unsafe_path', 'message' => $nameRefusal];
        }
        $nameRefusal = importNameRefusal($relativePath, $isDirectory);
        if ($nameRefusal !== null) {
            return ['file' => $relativePath, 'reason' => 'invalid_name', 'message' => $nameRefusal];
        }
        if (!$isDirectory && $relativePath === 'config.json') {
            $hasConfig = true;
        }
        if (!$isDirectory && str_starts_with($relativePath, 'templates/model/json/components/')) {
            $components[$relativePath] = $i;
        }
        if (!$isDirectory && str_starts_with($relativePath, 'templates/model/json/pages/')) {
            $pages[strtolower(substr($relativePath, strlen('templates/model/json/pages/')))] = true;
        }
        if (!$isDirectory && $relativePath === 'routes.json') {
            // The aliases are judged among the routes, whichever comes first in the archive.
            $routes = json_decode((string) $zip->getFromIndex($i), true);
            $routes = is_array($routes) ? $routes : [];
            $hasRoutes = true;
        }
    }
    if (!$hasRoutes) {
        // A page of an archive with no list of routes would have no address: only the first page needs none.
        foreach (array_keys($pages) as $page) {
            if (substr($page, -5) === '.json' && !in_array(explode('/', substr($page, 0, -5))[0], [...SPECIAL_PAGES, 'home'], true)) {
                return ['file' => 'routes.json', 'reason' => 'missing_file',
                        'message' => "The archive has no routes.json, so its pages have no address ({$page}). Export the project again: an export carries it."];
            }
        }
    }
    if (!$hasConfig) {
        return ['file' => 'config.json', 'reason' => 'missing_file',
                'message' => 'The archive has no config.json, so it names no language. An archive must carry config.json with LANGUAGES_SUPPORTED listing its languages.'];
    }

    $readComponent = static function (string $name) use ($components, $zip): ?array {
        $index = $components["templates/model/json/components/{$name}.json"] ?? null;
        $content = $index === null ? false : $zip->getFromIndex($index);
        $template = $content === false ? null : json_decode($content, true);
        return is_array($template) ? $template : null;
    };
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $relativePath = $name === false ? null : importEntryRelativePath($name, $prefix);
        if ($relativePath === null || substr($name, -1) === '/') {
            continue;
        }
        if (importIsStylesheet($relativePath)) {
            // A type the import policy does not allow is skipped at extraction,
            // a stylesheet included; there is nothing to check then.
            if (!qs_import_allows_extension($relativePath)) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            if ($content === false) {
                return ['file' => $relativePath, 'reason' => 'disallowed_content',
                        'message' => 'The entry cannot be read from the archive (it is damaged or encrypted).'];
            }
            $verdict = qs_import_validate_content($relativePath, $content);
            if (!$verdict['ok']) {
                return ['file' => $relativePath, 'reason' => 'disallowed_content',
                        'message' => ucfirst($verdict['reason']) . '.'];
            }
            continue;
        }
        if (!importIsSiteData($relativePath)) {
            continue;
        }
        $kind = importStructureKind($relativePath);

        $content = $zip->getFromIndex($i);
        if ($content === false) {
            return ['file' => $relativePath, 'reason' => 'invalid_json',
                    'message' => 'The entry cannot be read from the archive (it is damaged or encrypted).'];
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            $message = $kind !== null
                ? 'Not a structure: the file must hold a JSON array or object.'
                : 'The file must hold a JSON array or object.';
            if (json_last_error() !== JSON_ERROR_NONE) {
                $message = 'Not valid JSON (' . json_last_error_msg() . ').';
                // A byte-order mark is invisible in an editor, so "Syntax error"
                // on JSON that looks right says nothing useful. Named only when it
                // is the one thing wrong: without it the rest must decode.
                if (strncmp($content, "\xEF\xBB\xBF", 3) === 0 && is_array(json_decode(substr($content, 3), true))) {
                    $message = 'Not valid JSON: the file starts with a byte-order mark (BOM). Save it as UTF-8 without a BOM.';
                }
            }
            return ['file' => $relativePath, 'reason' => 'invalid_json', 'message' => $message];
        }
        if (!qs_import_allows_extension($relativePath)) {
            return ['file' => $relativePath, 'reason' => 'disallowed_content',
                    'message' => 'The import policy does not allow this file type.'];
        }
        $verdict = qs_import_validate_content($relativePath, $content, true);
        if (!$verdict['ok']) {
            return ['file' => $relativePath, 'reason' => 'disallowed_content',
                    'message' => ucfirst($verdict['reason']) . '.'];
        }
        if (strtolower($relativePath) === 'config.json') {
            $badSetting = importFirstInvalidSetting($data);
            if ($badSetting !== null) {
                return ['file' => $relativePath, 'reason' => 'invalid_setting', 'value' => $badSetting['key'],
                        'message' => $badSetting['message']];
            }
        }
        if (strtolower($relativePath) === 'routes.json') {
            $badRoute = importFirstInvalidRoute($data) ?? importFirstSharedPage(flattenRoutes($data), $pages);
            if ($badRoute !== null) {
                return ['file' => $relativePath, 'reason' => 'invalid_name', 'value' => $badRoute['value'],
                        'message' => $badRoute['message']];
            }
        }
        if (strtolower($relativePath) === 'data/aliases.json') {
            $badAlias = importFirstInvalidAlias($data, $routes);
            if ($badAlias !== null) {
                return ['file' => $relativePath, 'reason' => 'invalid_name', 'value' => $badAlias['value'],
                        'message' => $badAlias['message']];
            }
        }
        if (strtolower($relativePath) === 'data/route-resolvers.json') {
            require_once SECURE_FOLDER_PATH . '/src/functions/resolverHelpers.php';
            foreach ($data as $route => $entry) {
                foreach (qs_resolver_normalize_entry($entry) as $index => $config) {
                    $error = qs_resolver_delivery_error($config);
                    if ($error !== null) {
                        return ['file' => $relativePath, 'reason' => 'invalid_resolver_delivery',
                                'value' => "{$route}.r{$index}", 'message' => $error['hint']];
                    }
                }
            }
        }
        if (strtolower($relativePath) === 'data/storage.json') {
            $badItem = importFirstInvalidStorageItem($data);
            if ($badItem !== null) {
                return ['file' => $relativePath, 'reason' => 'invalid_storage_item', 'value' => $badItem['key'],
                        'message' => $badItem['message']];
            }
        }
        if (strtolower($relativePath) === 'data/social-preview.json') {
            // Only as setSocialPreview could have written it: its two parts, each value's shape.
            require_once SECURE_FOLDER_PATH . '/src/functions/socialPreviewHelpers.php';
            $badSocial = qs_social_import_problem($data);
            if ($badSocial !== null) {
                return ['file' => $relativePath, 'reason' => 'invalid_social_value', 'value' => $badSocial['key'],
                        'message' => $badSocial['message']];
            }
        }
        if ($kind === null) {
            continue;
        }

        require_once SECURE_FOLDER_PATH . '/src/functions/repeatPolicy.php';
        foreach ($kind === 'snippet' ? ['id' => false, 'name' => false, 'description' => false, 'structure' => true, 'translations' => true] : [] as $part => $listed) {
            // Each of a snippet's parts is of the kind createSnippet stores.
            if (isset($data[$part]) && is_array($data[$part]) !== $listed) {
                return ['file' => $relativePath, 'reason' => 'invalid_type', 'value' => $part,
                        'message' => "A snippet's {$part} is " . ($listed ? 'an object' : 'a text') . ', not ' . qs_shape_name($data[$part]) . '.'];
            }
        }
        if ($kind === 'snippet' && isset($data['category'])) {
            // A snippet's category is the folder a copy of it is written in: one of QuickSite's, as createSnippet takes it.
            require_once SECURE_FOLDER_PATH . '/src/functions/SnippetManagement.php';
            if (qs_snippet_category_refusal($data['category']) !== null) {
                $category = is_scalar($data['category']) ? (string) $data['category'] : gettype($data['category']);
                return ['file' => $relativePath, 'reason' => 'invalid_name', 'value' => $category,
                        'message' => "No snippet can have the category '{$category}'. Use one of: " . implode(', ', qs_snippet_categories())
                            . '. ' . IMPORT_NAME_WAY_OUT];
            }
        }
        if ($kind === 'snippet' && isset($data['id'])) {
            // A snippet is found by its id and written under it: one whose file has another name would be written over by a
            // new snippet of that name, and of two with one id the second is never found.
            $file = basename($relativePath, '.json');
            if ($data['id'] !== $file || isset($snippets[$file])) {
                return ['file' => $relativePath, 'reason' => 'invalid_name', 'value' => $data['id'],
                        'message' => ($data['id'] !== $file ? "The snippet '{$data['id']}' is in a file named '{$file}'; its file has its id for name"
                            : "The snippets {$snippets[$file]} and {$relativePath} have one id, '{$file}'") . '. ' . IMPORT_NAME_WAY_OUT];
            }
            $snippets[$file] = $relativePath;
        }
        $failure = qs_first_unsafe_structure_param(
            $kind === 'snippet' ? ($data['structure'] ?? null) : $data,
            qs_repeat_is_page_file($relativePath),
            false,
            $readComponent
        );
        if ($failure !== null) {
            return $failure + ['file' => $relativePath, 'reason' => 'unsafe_value'];
        }
        $badTag = importFirstUnrenderableTag($relativePath, $content);
        if ($badTag !== null) {
            return ['file' => $relativePath, 'reason' => 'blocked_tag', 'value' => $badTag,
                    'message' => "Tag '{$badTag}' is not allowed (security restriction)."];
        }
        $badRef = importFirstInvalidComponentReference($relativePath, $content);
        if ($badRef !== null) {
            return ['file' => $relativePath, 'reason' => 'invalid_component_reference', 'value' => $badRef,
                    'message' => "Component reference '{$badRef}' is not allowed (security restriction)."];
        }
    }
    return null;
}

/**
 * Rebuild PHP files from JSON structures
 */
function rebuildPhpFromJson(string $projectPath): array {
    $stats = [
        'config_rebuilt' => false,
        'routes_rebuilt' => false,
        'pages_rebuilt' => 0,
        'menu_rebuilt' => false,
        'footer_rebuilt' => false
    ];
    
    // 1. Rebuild config.php from config.json. The archive gate refused an archive
    // with no config.json, or one that lists no language, before anything was
    // written; either one here means that gate is broken, and the import then
    // fails whole and is rolled back, like the extraction's second layers.
    $configJsonPath = $projectPath . '/config.json';
    $configJson = is_file($configJsonPath) ? json_decode((string) file_get_contents($configJsonPath), true) : null;
    if (!is_array($configJson)) {
        return ['success' => false, 'error' => 'config.json is missing or not a JSON object'];
    }
    if (!isset($configJson['LANGUAGES_SUPPORTED'])) {
        return ['success' => false, 'error' => 'config.json lists no language'];
    }

    // Validate and filter config keys
    $validConfig = [];
    foreach (QS_PROJECT_SETTING_KEYS as $key) {
        if (isset($configJson[$key])) {
            $validConfig[$key] = $configJson[$key];
        }
    }

    // Defaults for the settings an archive may leave out. Its list has passed its
    // setting's rule in the archive gate — a non-empty list — so its first
    // language is always there to be the default.
    if (!isset($validConfig['LANGUAGE_DEFAULT'])) {
        $validConfig['LANGUAGE_DEFAULT'] = $validConfig['LANGUAGES_SUPPORTED'][0];
    }

    $configPhp = "<?php\n/**\n * Site Configuration\n * Rebuilt from JSON on import: " . date('Y-m-d H:i:s') . "\n */\n\nreturn " . var_export($validConfig, true) . ";\n";

    // Through the one writer of the file (qs_config_write()): the project is this command's own.
    if (!qs_config_write($projectPath . '/config.php', $configPhp)) {
        return ['success' => false, 'error' => 'Failed to write config.php'];
    }

    $stats['config_rebuilt'] = true;

    // Remove config.json after successful rebuild
    unlink($configJsonPath);
    
    // 2. Rebuild routes.php from routes.json
    $routesJsonPath = $projectPath . '/routes.json';
    if (file_exists($routesJsonPath)) {
        $routesJson = json_decode(file_get_contents($routesJsonPath), true);
        if ($routesJson === null) {
            return ['success' => false, 'error' => 'Invalid routes.json format'];
        }
        
        // Validate routes structure (should be nested array)
        if (!is_array($routesJson)) {
            return ['success' => false, 'error' => 'routes.json must be an array'];
        }
        
        $routesPhp = "<?php\n/**\n * Route Definitions\n * Rebuilt from JSON on import: " . date('Y-m-d H:i:s') . "\n */\n\nreturn " . varExportNested($routesJson) . ";\n";
        
        if (file_put_contents($projectPath . '/routes.php', $routesPhp) === false) {
            return ['success' => false, 'error' => 'Failed to write routes.php'];
        }
        
        $stats['routes_rebuilt'] = true;
        
        // Remove routes.json after successful rebuild
        unlink($routesJsonPath);
    } else {
        // Create default routes if no routes.json
        $defaultRoutes = ['home' => []];
        $routesPhp = "<?php\n/**\n * Route Definitions (default)\n * Created on import: " . date('Y-m-d H:i:s') . "\n */\n\nreturn " . varExportNested($defaultRoutes) . ";\n";
        file_put_contents($projectPath . '/routes.php', $routesPhp);
        $stats['routes_rebuilt'] = true;
    }
    
    // 3. Rebuild page PHP files as development wrappers (use JsonToHtmlRenderer)
    $pagesJsonDir = $projectPath . '/templates/model/json/pages';
    
    if (is_dir($pagesJsonDir)) {
        $result = rebuildPageWrappers($pagesJsonDir, $projectPath . '/templates/pages', $stats);
        if (!$result['success']) {
            return $result;
        }
    }
    
    // Menu, footer, and components don't need compiled PHP in development mode.
    // JsonToHtmlRenderer handles them dynamically from JSON at runtime.
    $stats['menu_rebuilt'] = true;
    $stats['footer_rebuilt'] = true;
    
    return ['success' => true, 'stats' => $stats];
}

/** Whether an archive holds a drawing (.svg) the import would write, and so clean. */
function importHoldsDrawing(ZipArchive $zip, string $prefix): bool {
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $relativePath = $name === false ? null : importEntryRelativePath($name, $prefix);
        if ($relativePath !== null && qs_policy_extension($relativePath) === 'svg' && qs_import_allows_extension($relativePath)) {
            return true;
        }
    }
    return false;
}

/**
 * Generate development page wrapper PHP files.
 * Each page gets a thin wrapper that delegates rendering to JsonToHtmlRenderer,
 * which reads the JSON structure at runtime and adds data-qs-* attributes
 * needed by the visual editor.
 */
function rebuildPageWrappers(string $jsonDir, string $phpDir, array &$stats, string $prefix = ''): array {
    $items = scandir($jsonDir);
    
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        
        $jsonPath = $jsonDir . '/' . $item;
        
        if (is_dir($jsonPath)) {
            $expectedJsonFile = $item . '.json';
            $hasMatchingJson = file_exists($jsonPath . '/' . $expectedJsonFile);
            $currentRoute = $prefix ? $prefix . '/' . $item : $item;
            
            $subPhpDir = $phpDir . '/' . $item;
            @mkdir($subPhpDir, 0755, true);
            
            if ($hasMatchingJson) {
                $phpPath = $subPhpDir . '/' . $item . '.php';
                if (file_put_contents($phpPath, generatePageWrapper($currentRoute, $item)) === false) {
                    return ['success' => false, 'error' => "Failed to write: $item.php at $phpPath"];
                }
                $stats['pages_rebuilt']++;
            }
            
            // Recurse for nested routes
            $result = rebuildPageWrappers($jsonPath, $subPhpDir, $stats, $currentRoute);
            if (!$result['success']) {
                return $result;
            }
        } elseif (pathinfo($item, PATHINFO_EXTENSION) === 'json') {
            // Inside a route's folder, <route>.json is that folder's own page, and
            // the directory branch one level up has already written its wrapper.
            // Any other .json here is a page stored flat — `pages/<route>.json`,
            // which resolvePageJsonPath() also reads.
            if ($prefix !== '' && $item === basename($jsonDir) . '.json') {
                continue;
            }
            $routeName = pathinfo($item, PATHINFO_FILENAME);
            $currentRoute = $prefix ? $prefix . '/' . $routeName : $routeName;
            
            $pageDir = $phpDir . '/' . $routeName;
            @mkdir($pageDir, 0755, true);
            
            $phpPath = $pageDir . '/' . $routeName . '.php';
            if (file_put_contents($phpPath, generatePageWrapper($currentRoute, $routeName)) === false) {
                return ['success' => false, 'error' => "Failed to write: $routeName.php"];
            }
            $stats['pages_rebuilt']++;
        }
    }
    
    return ['success' => true];
}

/**
 * Generate the development page wrapper PHP code.
 *
 * SECURITY: `$routePath`/`$pageName` are ARCHIVE ENTRY NAMES —
 * `rebuildPageWrappers()` derives them from `scandir()` of the just-extracted
 * upload, so they are fully attacker-authored. The former body interpolated the
 * name into an `<<<PHP` (interpolating) heredoc inside a single-quoted literal
 * (`renderPage('$routePath')`); an entry named `x');<php>;#.json` closed the
 * literal and the tail became live PHP in a wrapper that `public/p/index.php`
 * later `require_once`s — authenticated RCE, reachable via the any-auth
 * importProject. The import gates check an entry's path/extension/content
 * but never its name's character set, and a name never becomes content, so none
 * of them caught it.
 *
 * The wrapper is route-AGNOSTIC by design: it reads the route from
 * `TrimParameters` at request time. So there is nothing to bake in — delegate
 * to the single canonical generator (`generate_page_template`, the one
 * createProject uses), which is a nowdoc that interpolates NOTHING. This also
 * retires a stale second copy: importProject's old inline form predated the
 * route-agnostic bootstrap and omitted the renderer options array.
 * `$routePath`/`$pageName` are intentionally unused now (the canonical generator
 * ignores its argument); the signature is kept so the two call sites are
 * untouched.
 */
function generatePageWrapper(string $routePath, string $pageName): string {
    return generate_page_template($routePath);
}

/**
 * Validate imported project structure
 */
function validateImportedProject(string $projectPath): array {
    $errors = [];
    
    // Check for config.php (should have been rebuilt)
    if (!file_exists($projectPath . '/config.php')) {
        $errors['config'] = 'config.php missing (rebuild failed)';
    }
    
    // Check for routes.php (should have been rebuilt)
    if (!file_exists($projectPath . '/routes.php')) {
        $errors['routes'] = 'routes.php missing (rebuild failed)';
    }
    
    // Check templates directory exists
    if (!is_dir($projectPath . '/templates')) {
        $errors['templates'] = 'templates directory missing';
    }
    
    return [
        'valid' => empty($errors),
        'errors' => $errors
    ];
}

/**
 * The name an archive gives its project when the import is sent none: the name in
 * its name file (config/project.json), else its folder's name (an export's folder
 * is the exported project's id), each only when the name rule takes it. Null when
 * neither is usable. Read from the archive's central directory and one entry; the
 * archive's limits were checked before this is asked.
 *
 * @param array{name: string, prefix: string} $projectFolder findProjectFolderInZip()
 */
function importArchiveName(ZipArchive $zip, array $projectFolder): ?string {
    $raw = $zip->getFromName($projectFolder['prefix'] . QS_PROJECT_NAME_FILE);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data) && qs_project_name_problem($data['name'] ?? null, $name) === null) {
        return $name;
    }
    if (qs_project_name_problem($projectFolder['name'], $name) === null) {
        return $name;
    }
    return null;
}

/**
 * Get info from imported project
 */
function getImportedProjectInfo(string $projectPath): array {
    $info = [
        'routes_count' => 0,
        'languages' => []
    ];

    // Count routes (recursive for nested)
    if (file_exists($projectPath . '/routes.php')) {
        $routes = require $projectPath . '/routes.php';
        $info['routes_count'] = countRoutesRecursive($routes);
    }
    
    // The project's languages are those its settings list; an archive may carry the words of others.
    if (file_exists($projectPath . '/config.php')) {
        $info['languages'] = array_values((require $projectPath . '/config.php')['LANGUAGES_SUPPORTED'] ?? []);
    }
    
    return $info;
}

/**
 * Count routes recursively
 */
function countRoutesRecursive(array $routes): int {
    $count = 0;
    foreach ($routes as $name => $children) {
        $count++;
        if (is_array($children) && !empty($children)) {
            $count += countRoutesRecursive($children);
        }
    }
    return $count;
}

/**
 * Get upload error message
 */
function getUploadErrorMessage(int $errorCode): string {
    $limits = qs_upload_limits();

    $messages = [
        // The number, not the directive name — see uploadAsset for the same
        // correction. "File exceeds upload_max_filesize" told a caller which
        // config key to blame and never what the ceiling actually is.
        UPLOAD_ERR_INI_SIZE => 'The archive is larger than this server accepts for a single upload ('
            . qs_format_size($limits['upload_max_filesize']) . ', PHP upload_max_filesize). '
            . 'The largest file this server will carry is ' . qs_format_size($limits['transport_max']) . '.',
        UPLOAD_ERR_FORM_SIZE => 'The archive exceeds the MAX_FILE_SIZE limit declared by the form',
        UPLOAD_ERR_PARTIAL => 'The archive was only partially uploaded — the connection ended early',
        UPLOAD_ERR_NO_FILE => 'No file uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary upload folder configured',
        UPLOAD_ERR_CANT_WRITE => 'The server could not write the upload to disk',
        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload'
    ];
    
    return $messages[$errorCode] ?? 'Unknown error';
}

// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_importProject($trimParams->params(), $trimParams->additionalParams())->send();
}
