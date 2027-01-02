<?php
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
/**
 * downloadExport Command
 * 
 * Downloads a previously exported project ZIP file.
 *
 * An archive that holds a file of the project's keys goes only to somebody who may
 * set each kind it holds, as a build that carries them does: somebody else saved it
 * with the keys, and exporting a project is not reading its secrets. It is read from
 * the archive itself; one that cannot be opened is taken as holding every kind.
 * 
 * @method GET
 * @route /management/p/<projectId>/downloadExport
 * @auth required (project.data)
 * 
 * @param string $file Export filename (required)
 * 
 * @return void Streams file download
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectContainment.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectKeyFiles.php'; // qs_key_kinds_in_archive

/**
 * Command function for internal execution via CommandRunner or direct PHP call
 * 
 * @param array $params Query parameters
 * @param array $urlParams URL segments (unused)
 * @return ApiResponse
 */
function __command_downloadExport(array $params = [], array $urlParams = []): ApiResponse {
    // Merge query parameters for GET requests
    $params = array_merge($_GET, $params);

    // CONTAINMENT: the archive is read from the PROJECT'S OWN exports directory,
    // bound to the URL marker the dispatcher authorized. A shared
    // installation-wide exports folder, even behind the traversal guard below, is
    // not partitioned by project — whoever exports one project could name and stream
    // another project's full archive (which carries its data/ tree,
    // api-endpoints.json included).
    $bound = qs_bind_marker_project($params, 'downloadExport');
    if ($bound['refusal'] !== null) {
        return $bound['refusal'];
    }
    $projectName = $bound['project'];

    // qs_param_string: `?file[]=x` would reach trim() as a TypeError.
    $filename = trim(qs_param_string($params, 'file', ''));

    if (empty($filename)) {
        return ApiResponse::create(400, 'validation.missing_field')
            ->withMessage('Export filename is required')
            ->withErrors(['file' => 'Required field']);
    }
    
    // Security: validate filename format (no path traversal)
    if (preg_match('/[\/\\\\]/', $filename) || strpos($filename, '..') !== false) {
        return ApiResponse::create(400, 'validation.invalid_filename')
            ->withMessage('Invalid filename')
            ->withErrors(['file' => 'Filename cannot contain path separators']);
    }

    // The characters a saved export's name is made of (exportClaimName()), and so the only ones its
    // download is named with.
    if (preg_match('/^[A-Za-z0-9._-]+$/D', $filename) !== 1) {
        return ApiResponse::create(400, 'validation.invalid_filename')
            ->withMessage('Invalid filename')
            ->withErrors(['file' => 'Letters, digits, dots, hyphens and underscores only']);
    }
    
    // Must be a zip file
    if (pathinfo($filename, PATHINFO_EXTENSION) !== 'zip') {
        return ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage('Only ZIP files can be downloaded')
            ->withErrors(['file' => 'Must be a .zip file']);
    }
    
    // Check the project's own exports directory
    $exportDir = qs_project_exports_dir($projectName);
    $filePath = $exportDir . '/' . $filename;
    
    if (!is_file($filePath)) {
        return ApiResponse::create(404, 'resource.not_found')
            ->withMessage('Export file not found')
            ->withData([
                'filename' => $filename,
                'hint' => 'Five newer exports replace an export, and clearExports removes them'
            ]);
    }

    // An empty file is a name exportProject has claimed and not yet filled: the
    // archive is moved over the claim once it is whole. Nothing to download yet.
    if ((int) @filesize($filePath) === 0) {
        return ApiResponse::create(409, 'export.not_ready')
            ->withMessage('This export is still being saved. Try again in a moment.')
            ->withData(['filename' => $filename]);
    }

    $beyond = qs_key_kinds_not_callers(qs_key_kinds_in_archive($filePath));
    if ($beyond !== []) {
        return ApiResponse::create(403, 'auth.forbidden')
            ->withMessage('This export holds the project\'s ' . qs_key_kinds_named($beyond) . ': only someone who may set them may download it')
            ->withData(['command' => 'downloadExport', 'filename' => $filename, 'kinds' => $beyond]);
    }
    
    // Opened before a header is sent: one that cannot be read is said, not sent empty.
    $archive = @fopen($filePath, 'rb');
    if ($archive === false) {
        require_once SECURE_FOLDER_PATH . '/src/functions/dataFolders.php';
        qs_data_folder_note('projects/' . $projectName . '/exports');
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage('The export could not be read on the server')
            ->withData(['filename' => $filename]);
    }

    // Stream the file
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . fstat($archive)['size']);
    // As every answer of the API: no browser and no proxy keeps an archive, which can hold keys.
    header('Cache-Control: no-store');
    header('Expires: 0');
    
    qs_project_door_leave(); // projectRestore.php: a restore never waits for who receives it
    fpassthru($archive);
    exit;
}


// Execute command if called directly via API (not internal call)
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_downloadExport($trimParams->params(), $trimParams->additionalParams())->send();
}