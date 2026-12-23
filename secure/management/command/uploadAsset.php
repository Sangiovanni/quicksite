<?php
require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/SvgSanitizer.php';
require_once SECURE_FOLDER_PATH . '/src/classes/AssetMetadataManager.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_asset_write_failed
require_once SECURE_FOLDER_PATH . '/src/classes/OutboundUrlPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/uploadLimits.php';
require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';
require_once SECURE_FOLDER_PATH . '/src/functions/spaceUsage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';

/**
 * Upload Asset Command
 * 
 * Uploads files to assets folders with auto-detected category.
 * Category is resolved from the file extension using filePolicy.php's asset taxonomy.
 * Supports three sources:
 *   1. Multipart file upload ($_FILES['file'])
 *   2. HTTPS URL download (url parameter); a file upload wins over it
 *   3. A WebP, JPEG, PNG, AVIF or SVG QuickSite ships for its site templates (templatePhoto),
 *      copied from that one folder with no network; refused beside either of the other two
 * Category passed via POST/multipart form data.
 * Optional description for AI context.
 */

/**
 * Download a URL to a temporary file with SSRF protection.
 * Resolves hostname before each request and blocks private/reserved IPs.
 * Handles up to 3 redirects, re-validating each hop.
 *
 * @return array{tmpFile: string, finalUrl: string}|array{error: string}
 */
function downloadUrlToTemp(string $url, int $maxSize, string $tmpDir): array
{
    $maxRedirects = 3;
    $currentUrl = $url;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        if (filter_var($currentUrl, FILTER_VALIDATE_URL) === false) {
            return ['error' => 'Invalid URL format'];
        }

        $parsed = parse_url($currentUrl);

        // Asset downloads are HTTPS-only (stricter than the shared policy,
        // which allows http+https) — keep this explicit.
        $scheme = strtolower($parsed['scheme'] ?? '');
        if ($scheme !== 'https') {
            return ['error' => 'Only HTTPS URLs are allowed'];
        }

        $host = $parsed['host'] ?? '';
        if (empty($host)) {
            return ['error' => 'URL has no hostname'];
        }

        // SSRF guard: block loopback/private/metadata and
        // pin the resolved IP so curl connects to exactly the address we
        // validated — this closes the DNS-rebind gap the old code had (it
        // validated gethostbyname() but then handed curl the hostname to
        // re-resolve) and adds the private-range block it was missing
        // (FILTER_FLAG_NO_RES_RANGE alone allowed 10./172.16./192.168.).
        // Runs on EVERY hop, so a redirect to an internal address is refused.
        // In 'development' the range block is lifted (see OutboundUrlPolicy).
        $ssrf = OutboundUrlPolicy::check($currentUrl);
        if (!$ssrf['ok']) {
            return ['error' => $ssrf['error']];
        }

        $tmpFile = tempnam($tmpDir, 'asset_');
        if ($tmpFile === false) {
            return ['error' => 'Could not create temporary file'];
        }

        $fp = fopen($tmpFile, 'wb');
        if (!$fp) {
            @unlink($tmpFile);
            return ['error' => 'Could not write to temporary file'];
        }

        $responseHeaders = [];
        $ch = curl_init();
        $curlOpts = [
            CURLOPT_URL            => $currentUrl,
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => false, // Handle redirects manually for SSRF safety
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_MAXFILESIZE    => $maxSize,
            CURLOPT_USERAGENT      => 'QuickSite/1.0',
            CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$responseHeaders) {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($header);
            },
        ];

        // The certificate is always checked, by the one rule every outbound fetch shares.
        curl_setopt_array($ch, $curlOpts + OutboundUrlPolicy::tlsOptions());
        if (!empty($ssrf['resolve'])) {
            curl_setopt($ch, CURLOPT_RESOLVE, $ssrf['resolve']); // pin the checked IP
        }

        curl_exec($ch);
        $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno    = curl_errno($ch);
        $curlError    = curl_error($ch);
        $verifyResult = (int) curl_getinfo($ch, CURLINFO_SSL_VERIFYRESULT);
        curl_close($ch);
        fclose($fp);

        if ($curlErrno !== 0 || $curlError !== '') {
            @unlink($tmpFile);
            $certificate = OutboundUrlPolicy::tlsFailure($curlErrno, $curlError, $verifyResult, $host);
            return ['error' => $certificate ?? ('Download failed: ' . $curlError)];
        }

        // Handle redirect — re-validate the next hop
        if ($httpCode >= 300 && $httpCode < 400) {
            @unlink($tmpFile);
            $location = $responseHeaders['location'] ?? null;
            if (empty($location)) {
                return ['error' => 'Redirect with no Location header'];
            }
            // Resolve relative redirect URLs
            if (!str_starts_with($location, 'http')) {
                $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
                $location = $parsed['scheme'] . '://' . $host . $port . $location;
            }
            $currentUrl = $location;
            continue;
        }

        if ($httpCode !== 200) {
            @unlink($tmpFile);
            return ['error' => 'Server returned HTTP ' . $httpCode];
        }

        return ['tmpFile' => $tmpFile, 'finalUrl' => $currentUrl];
    }

    return ['error' => 'Too many redirects (maximum ' . $maxRedirects . ')'];
}

// Get parameters from POST/JSON (handles multipart form-data)
$params = $trimParametersManagement->params();
$description = $params['description'] ?? null;
$alt = $params['alt'] ?? null;

// Initialize AssetMetadataManager for category resolution and metadata storage
$metaManager = new AssetMetadataManager(PROJECT_PATH . '/data');

// Validate description if provided (optional parameter)
if ($description !== null) {
    if (!is_string($description)) {
        ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage('The description parameter must be a string.')
            ->withErrors([
                ['field' => 'description', 'reason' => 'invalid_type', 'expected' => 'string']
            ])
            ->send();
    }
    
    // Limit description to 500 characters
    if (strlen($description) > 500) {
        ApiResponse::create(400, 'validation.invalid_length')
            ->withMessage('The description parameter must not exceed 500 characters.')
            ->withErrors([
                ['field' => 'description', 'max_length' => 500, 'actual_length' => strlen($description)]
            ])
            ->send();
    }
    
    // Trim the description
    $description = trim($description);
}

// Validate alt if provided (optional parameter)
if ($alt !== null) {
    if (!is_string($alt)) {
        ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage('The alt parameter must be a string.')
            ->withErrors([
                ['field' => 'alt', 'reason' => 'invalid_type', 'expected' => 'string']
            ])
            ->send();
    }
    
    if (strlen($alt) > 250) {
        ApiResponse::create(400, 'validation.invalid_length')
            ->withMessage('The alt parameter must not exceed 250 characters.')
            ->withErrors([
                ['field' => 'alt', 'max_length' => 250, 'actual_length' => strlen($alt)]
            ])
            ->send();
    }
    
    $alt = trim($alt);
}

// ============================================================
// Determine file source: multipart upload or URL download
// ============================================================
$url = $params['url'] ?? null;
$sourceType = null;
$cleanupTmpFile = null; // Temp file to delete on error (URL downloads only)

// QuickSite's own per-category ceilings. They live in uploadLimits.php so the
// admin panel can SHOW the same numbers this command ENFORCES — they used to
// exist only here, which is why the upload zone could not name a limit it was
// about to refuse you on.
//
// These are the policy caps only. They are not the whole story for a multipart
// upload, where the server's post_max_size / upload_max_filesize can bind first
// (and on a server with post_max_size == upload_max_filesize, always do) —
// qs_upload_limits()['effective'] is the combined figure. A URL download is not
// a POST body, so it is bounded by the category cap alone, which is why this
// path keeps using the raw numbers.
$sizeLimits = qs_asset_size_limits();

// ============================================================
// Per-user resource limits (quota.php — absent file = no limits)
// ============================================================
// The RATE axis is checked here, before either source is touched: a caller at
// their limit should be refused before QuickSite dials out to a URL on their
// behalf. Nothing is spent by this check — the counter is incremented only by a
// write that actually succeeded, further down.
$quotaUserId = (string) qs_caller_id();

// ⚠ TWO DIFFERENT ACCOUNTS, DELIBERATELY.
//   $quotaUserId  — the CALLER. Bounds the upload RATE, which is about what one
//                   actor does, so it follows the actor.
//   $quotaOwnerId — the OWNER of the project being written to. Bounds STORAGE,
//                   which is about whose disk grows. These are the same account
//                   most of the time and are NOT the same when a member uploads
//                   into somebody else's project: charging the caller there
//                   measured the caller's own projects, found them small, and
//                   let the write through — so any member could push an owner
//                   past their quota without spending any of their own.
// Falls back to the caller for a project nobody owns, so that the limit always
// holds somebody (qs_quota_storage_owner).
$quotaOwnerId = qs_quota_storage_owner(defined('PROJECT_NAME') ? PROJECT_NAME : '', $quotaUserId);

$rateWait = qs_quota_rate_wait($quotaUserId);
if ($rateWait > 0) {
    ApiResponse::create(429, 'quota.rate_limited')
        ->withMessage(qs_quota_rate_message($rateWait))
        ->withData(['retry_after' => $rateWait])
        ->send();
}

// Priority: multipart file upload > URL
$hasFileUpload = isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

// A shipped template photo is a source of its own: named beside a file or a url, it is
// refused rather than silently losing to them.
$templatePhoto = $params['templatePhoto'] ?? null;
$hasTemplatePhoto = $templatePhoto !== null && $templatePhoto !== '';
if ($hasTemplatePhoto && ($hasFileUpload || !empty($url))) {
    ApiResponse::create(400, 'validation.conflict')
        ->withMessage('Send one file source: a file, a url or a templatePhoto.')
        ->withErrors([['field' => 'templatePhoto', 'reason' => 'conflict']])
        ->send();
}

if ($hasFileUpload) {
    // ---- SOURCE: Multipart file upload ----
    $sourceType = 'upload';
    $file = $_FILES['file'];
    
    // Check for upload errors
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $limits = qs_upload_limits();

        // UPLOAD_ERR_INI_SIZE used to answer "File exceeds upload_max_filesize
        // directive in php.ini" — the name of a directive in a file the caller
        // probably cannot open, and no number. Say how big the file was, how big
        // it may be, and where that ceiling comes from.
        $errorMessages = [
            UPLOAD_ERR_INI_SIZE => 'The file is larger than this server accepts for a single upload. '
                . 'The limit is ' . qs_format_size($limits['upload_max_filesize'])
                . ' (PHP upload_max_filesize); the largest file you can upload here is '
                . qs_format_size($limits['effective_max']) . '.',
            UPLOAD_ERR_FORM_SIZE => 'The file exceeds the MAX_FILE_SIZE limit declared by the form.',
            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded — the connection ended early. Try again.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary upload folder configured.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.'
        ];

        $errorMsg = $errorMessages[$file['error']] ?? 'Unknown upload error';

        ApiResponse::create(400, 'asset.upload_failed')
            ->withMessage($errorMsg)
            ->withData([
                'error_code'          => $file['error'],
                'upload_max_filesize' => $limits['upload_max_filesize'],
                'post_max_size'       => $limits['post_max_size'],
                'max_file_size'       => $limits['effective_max'],
                'max_file_size_human' => qs_format_size($limits['effective_max']),
            ])
            ->send();
    }
    
    // Validate file has a name
    if (empty($file['name']) || !is_string($file['name'])) {
        ApiResponse::create(400, 'validation.invalid_file')
            ->withMessage('Invalid or missing filename')
            ->send();
    }
    
    // Validate tmp_name exists and is uploaded file
    if (!is_uploaded_file($file['tmp_name'])) {
        ApiResponse::create(400, 'asset.invalid_upload')
            ->withMessage('File was not uploaded via HTTP POST')
            ->send();
    }

} elseif (!empty($url)) {
    // ---- SOURCE: URL download ----
    $sourceType = 'url';
    
    // Validate url parameter type
    if (!is_string($url)) {
        ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage('The url parameter must be a string.')
            ->withErrors([['field' => 'url', 'reason' => 'invalid_type', 'expected' => 'string']])
            ->send();
    }
    
    // Length limit
    if (strlen($url) > 2048) {
        ApiResponse::create(400, 'validation.invalid_length')
            ->withMessage('URL must not exceed 2048 characters.')
            ->send();
    }
    
    // Pre-extract filename from URL to resolve category and size limit before downloading
    $urlPath = parse_url($url, PHP_URL_PATH);
    $urlFilename = $urlPath ? basename($urlPath) : '';
    if (empty($urlFilename) || $urlFilename === '/') {
        ApiResponse::create(400, 'validation.invalid_file')
            ->withMessage('Could not determine filename from URL. URL must point to a file with a recognized extension.')
            ->send();
    }
    
    // Resolve category from URL filename extension
    $urlCategory = $metaManager->resolveCategory($urlFilename);
    if ($urlCategory === null) {
        $urlExt = strtolower(pathinfo($urlFilename, PATHINFO_EXTENSION));
        ApiResponse::create(400, 'validation.invalid_extension')
            ->withMessage("Unrecognized file extension '.{$urlExt}' in URL — cannot determine asset category")
            ->withErrors([['field' => 'url', 'reason' => 'unknown_extension', 'extension' => $urlExt]])
            ->send();
    }
    
    // Ensure tmp directory exists
    $tmpDir = SECURE_FOLDER_PATH . '/tmp';
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0750, true);
    }
    
    // Download with SSRF protection (use category-specific size limit)
    $downloadResult = downloadUrlToTemp($url, $sizeLimits[$urlCategory], $tmpDir);
    
    if (isset($downloadResult['error'])) {
        ApiResponse::create(400, 'asset.url_download_failed')
            ->withMessage('URL download failed: ' . $downloadResult['error'])
            ->send();
    }
    
    $cleanupTmpFile = $downloadResult['tmpFile'];
    
    // Use final URL filename (may differ after redirects)
    $finalUrlPath = parse_url($downloadResult['finalUrl'], PHP_URL_PATH);
    $finalUrlFilename = $finalUrlPath ? basename($finalUrlPath) : $urlFilename;
    if (empty($finalUrlFilename) || $finalUrlFilename === '/') {
        $finalUrlFilename = $urlFilename;
    }
    
    // Build a $file array matching the $_FILES shape for unified validation
    $file = [
        'tmp_name' => $downloadResult['tmpFile'],
        'name'     => $finalUrlFilename,
        'size'     => filesize($downloadResult['tmpFile']),
        'error'    => UPLOAD_ERR_OK,
    ];

} elseif ($hasTemplatePhoto) {
    // ---- SOURCE: a photo shipped for the site templates ----
    // Read from one folder of the engine, never fetched: the same on a server and on a
    // local install. Past this block it is an upload like the others, every check included.
    $sourceType = 'templatePhoto';

    if (!is_string($templatePhoto)) {
        ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage('The templatePhoto parameter must be a string.')
            ->withErrors([['field' => 'templatePhoto', 'reason' => 'invalid_type', 'expected' => 'string']])
            ->send();
    }

    if (!qs_is_template_photo_name($templatePhoto)) {
        ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('The templatePhoto parameter is the file name of a photo shipped for the site templates: lowercase letters, digits and hyphens, then .webp, .jpg, .jpeg, .png, .avif or .svg.')
            ->withErrors([['field' => 'templatePhoto', 'reason' => 'invalid_format']])
            ->send();
    }

    // The real paths, compared: a name that is not a file of that very folder is refused,
    // a link or a junction there that leads elsewhere included.
    $photosDir = realpath(SECURE_FOLDER_PATH . '/admin/workflows/templates/photos');
    $photoPath = $photosDir !== false ? realpath($photosDir . DIRECTORY_SEPARATOR . $templatePhoto) : false;
    if ($photoPath === false || !is_file($photoPath) || dirname($photoPath) !== $photosDir) {
        ApiResponse::create(404, 'asset.template_photo_not_found')
            ->withMessage('No photo of that name is shipped for the site templates.')
            ->withErrors([['field' => 'templatePhoto', 'reason' => 'not_found']])
            ->send();
    }

    // The same photo already in the project (a template run again on it) is answered as it
    // is: nothing written, no quota spent, no second copy under another name.
    $photoCategory = $metaManager->resolveCategory($templatePhoto);
    $existing = $photoCategory !== null ? PUBLIC_CONTENT_PATH . '/assets/' . $photoCategory . '/' . $templatePhoto : null;
    $photoHash = false;
    $svgMime = null;
    if ($existing !== null && is_file($existing)) {
        if (str_ends_with($templatePhoto, '.svg')) {
            // Compare the bytes an upload would store, leaving any edits in the project visible.
            $photoSize = filesize($photoPath);
            if ($photoSize !== false && $photoSize <= $sizeLimits[$photoCategory]) {
                $photoMime = qs_asset_detect_mime($photoPath, $templatePhoto);
                if ($photoMime === 'image/svg+xml' && in_array($photoMime, qs_asset_mime_types()[$photoCategory], true)) {
                    $svgMime = $photoMime;
                    $rawSvg = file_get_contents($photoPath);
                    $sanitized = $rawSvg !== false ? SvgSanitizer::sanitize($rawSvg) : false;
                    if ($sanitized !== false) {
                        $photoHash = hash('sha256', $sanitized);
                    }
                }
            }
        } else {
            $photoHash = hash_file('sha256', $photoPath);
        }
    }
    if ($photoHash !== false && hash_file('sha256', $existing) === $photoHash) {
        $reused = [
            'filename' => $templatePhoto,
            'category' => $photoCategory,
            'path' => '/assets/' . $photoCategory . '/' . $templatePhoto,
            'size' => filesize($existing),
        ];
        if ($svgMime !== null) {
            $reused['mime_type'] = $svgMime;
            $existingInfo = $metaManager->detectFileInfo($existing);
            if (isset($existingInfo['dimensions'])) {
                $reused['dimensions'] = $existingInfo['dimensions'];
            }
        } else {
            $existingInfo = @getimagesize($existing);
            if ($existingInfo) {
                $reused['mime_type'] = $existingInfo['mime'];
                $reused['dimensions'] = $existingInfo[0] . 'x' . $existingInfo[1];
            }
        }
        $reused['reused'] = true;
        ApiResponse::create(200, 'operation.success')
            ->withMessage('This photo is already in the project: nothing was added.')
            ->withData($reused)
            ->send();
    }

    // Copied, never moved: the shipped photo stays for the next run.
    $tmpDir = SECURE_FOLDER_PATH . '/tmp';
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0750, true);
    }
    $tmpFile = tempnam($tmpDir, 'asset_');
    if ($tmpFile === false || !copy($photoPath, $tmpFile)) {
        if ($tmpFile !== false) @unlink($tmpFile);
        ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('The photo could not be copied for the upload.')
            ->send();
    }
    $cleanupTmpFile = $tmpFile;

    $file = [
        'tmp_name' => $tmpFile,
        'name'     => $templatePhoto,
        'size'     => filesize($tmpFile),
        'error'    => UPLOAD_ERR_OK,
    ];

} else {
    // "You sent no file" and "PHP threw your file away" are indistinguishable
    // from inside the command — both arrive as an empty $_FILES. The dispatcher
    // already separates them, but this command is also reachable without it
    // (CommandRunner, a direct include), and answering the wrong one of the two
    // is what sent Sangio hunting for a bug in a form that was correct.
    $breach = qs_post_body_discarded();
    if ($breach !== null) {
        ApiResponse::create(413, 'request.body_too_large')
            ->withMessage(qs_post_too_large_message($breach))
            ->withData(qs_post_too_large_data($breach))
            ->send();
    }

    $limits = qs_upload_limits();
    ApiResponse::create(400, 'validation.missing_field')
        ->withMessage('No file source provided. Upload a file, or provide a url or a templatePhoto parameter.')
        ->withData([
            'accepted_sources'    => ['file (multipart)', 'url (HTTPS)', 'templatePhoto (a photo shipped for the site templates)'],
            'max_file_size'       => $limits['effective_max'],
            'max_file_size_human' => qs_format_size($limits['effective_max']),
        ])
        ->send();
}

// ============================================================
// Resolve category from file extension (auto-detect)
// ============================================================

// Sanitize and validate filename
$originalName = basename($file['name']); // Remove any path components

// Additional security: check for empty filename after basename
if (empty($originalName)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_file')
        ->withMessage('Invalid filename provided')
        ->send();
}

// Extract filename components safely
$pathInfo = pathinfo($originalName);
$extension = isset($pathInfo['extension']) ? strtolower($pathInfo['extension']) : '';
$filenameOnly = $pathInfo['filename'] ?? '';

// Validate extension exists and is not empty
if (empty($extension)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_file')
        ->withMessage('File must have a valid extension')
        ->send();
}

// Additional security: block dangerous extensions regardless of category
$dangerousExtensions = ['php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'sh', 'bat', 'cmd', 'com', 'htaccess'];
if (in_array($extension, $dangerousExtensions, true)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.forbidden_extension')
        ->withMessage('Executable file types are not allowed')
        ->withData(['extension' => $extension])
        ->send();
}

// Auto-detect category from file extension
$category = $metaManager->resolveCategory($originalName);
if ($category === null) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_extension')
        ->withMessage("Unrecognized file extension '.{$extension}' — cannot determine asset category")
        ->withErrors([['field' => 'file', 'reason' => 'unknown_extension', 'extension' => $extension, 'allowed' => $metaManager->getAllExtensions()]])
        ->send();
}

// Validate file size (category-specific limits)
if ($file['size'] > $sizeLimits[$category]) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'asset.file_too_large')
        ->withMessage("File exceeds maximum size of " . ($sizeLimits[$category] / 1024 / 1024) . "MB for category '{$category}'")
        ->withData([
            'max_size_mb' => $sizeLimits[$category] / 1024 / 1024,
            'actual_size_mb' => round($file['size'] / 1024 / 1024, 2)
        ])
        ->send();
}

// The STORAGE axis, once the incoming size is known. Checked as
// "usage + this file", so the configured number is a ceiling the total never
// crosses rather than a threshold it overshoots by one file. Costs nothing —
// not even a disk walk — on an install with no quota file.
// Storage is charged to the OWNER; the caller is passed so the refusal can be
// generic when they are not that owner (see qs_quota_check_storage). The project
// the file lands in is measured afresh.
$quotaBreach = qs_quota_check_storage($quotaOwnerId, (int)$file['size'], $quotaUserId,
    ['project' => defined('PROJECT_NAME') ? PROJECT_NAME : null]);
if ($quotaBreach !== null) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(507, 'quota.storage_exceeded')
        ->withMessage($quotaBreach['message'])
        ->withData($quotaBreach['data'])
        ->send();
}

// Validate MIME type based on resolved category. The list lives with the
// extension taxonomy in filePolicy.php so the two halves of the same decision
// cannot drift: an extension the taxonomy allows through the door needs a MIME
// entry here or the upload is refused after passing every other check, which is
// exactly how .ttf and .otf uploads were silently impossible.
$allowedMimes = qs_asset_mime_types();

// Get actual MIME type (server-side detection, not client-provided)
$mimeType = qs_asset_detect_mime($file['tmp_name'], $originalName);

// Validate MIME type detected
if ($mimeType === false || empty($mimeType)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_file')
        ->withMessage('Could not determine file type')
        ->send();
}

if (!in_array($mimeType, $allowedMimes[$category], true)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_mime_type')
        ->withMessage("File type '{$mimeType}' not allowed for category '{$category}'")
        ->withData([
            'detected_mime' => $mimeType,
            'allowed_mimes' => $allowedMimes[$category]
        ])
        ->send();
}

// ============================================================
// SVG Sanitization (remove scripts, event handlers, etc.)
// ============================================================
// Before the file enters the public folder: one that is refused never stands
// there, nor one whose cleaning a time or memory limit stops.
// The name decides: what is stored under .svg is served as a drawing. A drawing
// sent under another picture's name is cleaned as well.
if ($extension === 'svg' || $mimeType === 'image/svg+xml') {
    if (!SvgSanitizer::sanitizeFile($file['tmp_name'])) {
        if ($cleanupTmpFile) @unlink($cleanupTmpFile);
        ApiResponse::create(400, 'validation.invalid_file')
            ->withMessage('This SVG was not kept, because it cannot be cleaned: ' . SvgSanitizer::WHY_REFUSED . '. Save it again as plain SVG from a drawing program, and upload that file.')
            ->send();
    }
    // The cleaned file is the one that is moved, and its size the one compared after the move.
    clearstatcache(true, $file['tmp_name']);
    $file['size'] = filesize($file['tmp_name']);
    $mimeType = 'image/svg+xml';
}

// Validate filename is not empty
if (empty($filenameOnly)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_file')
        ->withMessage('Filename cannot be empty')
        ->send();
}

// Sanitize filename - only alphanumeric, hyphens, underscores
// This prevents: path traversal, special chars, unicode attacks
$basename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $filenameOnly);

// Check if sanitization resulted in empty string
if (empty($basename)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_format')
        ->withMessage('Filename contains only invalid characters')
        ->send();
}

// Enforce 100 character limit for filename (consistent with other commands)
if (strlen($basename . '.' . $extension) > 100) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(400, 'validation.invalid_length')
        ->withMessage('Filename must not exceed 100 characters.')
        ->withErrors([
            ['field' => 'filename', 'max_length' => 100, 'actual_length' => strlen($basename . '.' . $extension)]
        ])
        ->send();
}

// Build target path (use PUBLIC_FOLDER_ROOT not PUBLIC_FOLDER_PATH)
$targetDir = PUBLIC_CONTENT_PATH . '/assets/' . $category . '/';

// A missing category folder is made, as the project made it (createProject: 0755): a copy that keeps no empty folder
// (a mirror, a git checkout) leaves one out. The category was checked against the list above; the project's public
// folder must be there, and nothing is made above it. A folder that cannot be made is an error, and leaves nothing.
if (!is_dir($targetDir)) {
    $assetsDir = PUBLIC_CONTENT_PATH . '/assets';
    $assetsMade = is_dir(PUBLIC_CONTENT_PATH) && !is_dir($assetsDir);
    if (!is_dir(PUBLIC_CONTENT_PATH) || (!@mkdir($targetDir, 0755, true) && !is_dir($targetDir))) {
        if ($assetsMade && is_dir($assetsDir)) @rmdir($assetsDir);
        if ($cleanupTmpFile) @unlink($cleanupTmpFile);
        ApiResponse::create(500, 'server.directory_create_failed')
            ->withMessage("Could not create the folder /assets/{$category}/")
            ->send();
    }
}

// Validate target directory is writable
if (!is_writable($targetDir)) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(500, 'server.permission_denied')
        ->withMessage("Target directory is not writable")
        ->send();
}

$targetFile = $targetDir . $basename . '.' . $extension;

// Check if file already exists and generate unique name
$finalFilename = $basename . '.' . $extension;
$counter = 1;

// Limit counter to prevent infinite loops
while (file_exists($targetFile) && $counter < 1000) {
    $finalFilename = $basename . '_' . $counter . '.' . $extension;
    $targetFile = $targetDir . $finalFilename;
    
    // Re-check 100 char limit with counter
    if (strlen($finalFilename) > 100) {
        ApiResponse::create(400, 'validation.invalid_length')
            ->withMessage('Filename with uniqueness counter exceeds 100 characters. Please use a shorter filename.')
            ->withErrors([
                ['field' => 'filename', 'max_length' => 100, 'actual_length' => strlen($finalFilename)]
            ])
            ->send();
    }
    
    $counter++;
}

// Safeguard: if we hit 1000 duplicates, something is wrong
if ($counter >= 1000) {
    ApiResponse::create(500, 'server.too_many_duplicates')
        ->withMessage('Unable to generate unique filename after 1000 attempts')
        ->send();
}

// Move file to destination (source-aware)
if ($sourceType === 'upload') {
    $moveSuccess = move_uploaded_file($file['tmp_name'], $targetFile);
} else {
    $moveSuccess = rename($file['tmp_name'], $targetFile);
    $cleanupTmpFile = null; // File was moved, no longer needs cleanup
}

if (!$moveSuccess) {
    if ($cleanupTmpFile) @unlink($cleanupTmpFile);
    ApiResponse::create(500, 'server.file_move_failed')
        ->withMessage("Failed to move file to destination")
        ->withData([
            'target' => '/assets/' . $category . '/' . $finalFilename
        ])
        ->send();
}

// Verify file was actually created
if (!file_exists($targetFile)) {
    ApiResponse::create(500, 'server.file_verification_failed')
        ->withMessage("File upload failed: file not found after move")
        ->send();
}

$actualSize = filesize($targetFile);

// Size mismatch check (only for multipart uploads where we can compare)
if ($sourceType === 'upload' && $actualSize !== $file['size']) {
    @unlink($targetFile);
    ApiResponse::create(500, 'server.file_corrupted')
        ->withMessage("File upload failed: size mismatch (possible corruption)")
        ->withData([
            'expected_size' => $file['size'],
            'actual_size' => $actualSize
        ])
        ->send();
}

// ============================================================
// Artifact placement — the project folder is the one copy
// ============================================================
// The write above targets PUBLIC_CONTENT_PATH, which IS the bound project's own
// public/, so this resolves to a self-copy and is skipped. It is kept as the single
// declared placement point: every generated/uploaded public artifact goes through
// qs_copy_public_artifact, so if placement ever gains a second target again it gains
// it here rather than in twenty callers. Runs AFTER SVG sanitization so the bytes are
// the sanitized ones. Advisory: a failure does not fail the upload (the authoritative
// copy is already written + verified).
require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
qs_copy_public_artifact($targetFile, 'assets/' . $category . '/' . $finalFilename);

// ============================================================
// Store Asset Metadata (via AssetMetadataManager)
// ============================================================

// Build metadata for this asset
$assetMeta = [
    'uploaded' => date('c'), // ISO 8601 format
    'mime_type' => $mimeType,
    'size' => $actualSize
];

// Add description if provided
if (!empty($description)) {
    $assetMeta['description'] = $description;
}

// Add alt if provided
if (!empty($alt)) {
    $assetMeta['alt'] = $alt;
}

// Auto-detect dimensions for images
$fileInfo = $metaManager->detectFileInfo($targetFile);
if (isset($fileInfo['width'])) {
    $assetMeta['width'] = $fileInfo['width'];
    $assetMeta['height'] = $fileInfo['height'];
    $assetMeta['dimensions'] = $fileInfo['dimensions'];
}

// Store metadata. A save that fails takes the stored file back: an asset with
// no metadata entry is not kept. A size check's refusal is answered as itself.
$metaManager->set($category, $finalFilename, $assetMeta);
if (!$metaManager->save()) {
    @unlink($targetFile);
    qs_small_write_send_refusal();
    qs_asset_write_failed('The file could not be added to the asset list; it was not kept.', [
        'filename' => $finalFilename,
        'category' => $category
    ])->send();
}

// ============================================================
// Per-user resource limits — record what this upload consumed
// ============================================================
// AFTER the write, not before: an upload refused for any reason has consumed
// nothing and must not spend the caller's allowance. The cache drop is what
// keeps the NEXT quota check honest — without it a burst of uploads would all
// compare against the same pre-burst measurement for five minutes. Both are
// no-ops on an install with no quota file, except the cache drop, which is
// wanted regardless: the dashboard's figure now moves as soon as you upload.
qs_invalidate_space_cache(defined('PROJECT_NAME') ? PROJECT_NAME : '');
qs_quota_record_upload($quotaUserId);

// Build response data
$responseData = [
    'filename' => $finalFilename,
    'category' => $category,
    'path' => '/assets/' . $category . '/' . $finalFilename,
    'size' => $actualSize,
    'mime_type' => $mimeType
];

// Include dimensions in response for images
if (isset($assetMeta['dimensions'])) {
    $responseData['dimensions'] = $assetMeta['dimensions'];
}

// Include description if provided
if (!empty($description)) {
    $responseData['description'] = $description;
}

// Include alt if provided
if (!empty($alt)) {
    $responseData['alt'] = $alt;
}

// Success response
ApiResponse::create(201, 'operation.success')
    ->withMessage("File uploaded successfully")
    ->withData($responseData)
    ->send();