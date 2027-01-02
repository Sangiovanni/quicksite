<?php
/**
 * listMedia - List all uploaded media files by category
 * 
 * @method GET
 * @url /management/listMedia
 * @url /management/listMedia/{category}
 * @auth required
 * @permission content.read
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body parameters (unused for this command)
 * @param array $urlParams URL segments [category?]
 * @return ApiResponse
 */
function __command_listMedia(array $params = [], array $urlParams = []): ApiResponse {
    $category = $urlParams[0] ?? null;
    $starredOnly = false;

    // Handle "starred" as a virtual filter segment
    if ($category === 'starred') {
        $starredOnly = true;
        $category = null;
    }

    // Validate category if provided
    $validCategories = require SECURE_FOLDER_PATH . '/management/config/assetCategories.php';

    // Load asset metadata
    $metadataPath = PROJECT_PATH . '/data/assets_metadata.json';
    $allMetadata = [];
    if (file_exists($metadataPath)) {
        $metadataContent = file_get_contents($metadataPath);
        $allMetadata = json_decode($metadataContent, true) ?: [];
    }

    // If category is provided, validate it
    if ($category !== null) {
        // Type validation - category must be string
        if (!is_string($category)) {
            return ApiResponse::create(400, 'validation.invalid_type')
                ->withMessage('The category parameter must be a string.')
                ->withErrors([
                    ['field' => 'category', 'reason' => 'invalid_type', 'expected' => 'string']
                ]);
        }

        // Dynamic length validation based on longest valid category
        $maxCategoryLength = max(array_map('strlen', $validCategories));
        if (strlen($category) > $maxCategoryLength) {
            return ApiResponse::create(400, 'validation.invalid_length')
                ->withMessage("The category parameter must not exceed {$maxCategoryLength} characters.")
                ->withErrors([
                    ['field' => 'category', 'value' => $category, 'max_length' => $maxCategoryLength]
                ]);
        }

        // Check if category is in whitelist
        if (!in_array($category, $validCategories, true)) {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage("Category must be one of: " . implode(', ', $validCategories))
                ->withErrors([
                    ['field' => 'category', 'value' => $category, 'allowed' => $validCategories]
                ]);
        }
    }

    $assetsPath = PUBLIC_CONTENT_PATH . '/assets/';
    $result = [];

    // Determine which categories to scan
    $categoriesToScan = $category !== null ? [$category] : $validCategories;

    foreach ($categoriesToScan as $cat) {
        $categoryPath = $assetsPath . $cat . '/';
        
        if (!is_dir($categoryPath)) {
            continue;
        }
        
        $files = array_diff(scandir($categoryPath), ['.', '..', 'index.php']);
        $fileList = [];
        
        foreach ($files as $file) {
            $filePath = $categoryPath . $file;
            
            // Skip directories and non-files
            if (!is_file($filePath)) {
                continue;
            }
            
            // Build file info
            $fileInfo = [
                'filename' => $file,
                'size' => filesize($filePath),
                'modified' => date('Y-m-d H:i:s', filemtime($filePath)),
                'path' => '/assets/' . $cat . '/' . $file
            ];
            
            // Merge metadata if available
            $assetKey = $cat . '/' . $file;
            if (isset($allMetadata[$assetKey])) {
                $meta = $allMetadata[$assetKey];
                
                // Add description if available
                if (!empty($meta['description'])) {
                    $fileInfo['description'] = $meta['description'];
                }
                
                // Add alt text if available
                if (!empty($meta['alt'])) {
                    $fileInfo['alt'] = $meta['alt'];
                }
                
                // Add dimensions for images
                if (isset($meta['dimensions'])) {
                    $fileInfo['dimensions'] = $meta['dimensions'];
                    $fileInfo['width'] = $meta['width'];
                    $fileInfo['height'] = $meta['height'];
                }
                
                // Add mime type if stored
                if (isset($meta['mime_type'])) {
                    $fileInfo['mime_type'] = $meta['mime_type'];
                }
                
                // Add upload date if available
                if (isset($meta['uploaded'])) {
                    $fileInfo['uploaded'] = $meta['uploaded'];
                }

                // Add starred flag if set
                if (!empty($meta['starred'])) {
                    $fileInfo['starred'] = true;
                }
            }

            // If starred filter is active, skip non-starred assets
            if ($starredOnly && empty($fileInfo['starred'])) {
                continue;
            }
            
            $fileList[] = $fileInfo;
        }
        
        // Sort by filename
        usort($fileList, function($a, $b) {
            return strcmp($a['filename'], $b['filename']);
        });
        
        $result[$cat] = $fileList;
    }

    // Cap starred results at 15 to keep AI prompts concise
    if ($starredOnly) {
        $allStarred = [];
        foreach ($result as $cat => $files) {
            foreach ($files as $file) {
                $allStarred[] = $file;
            }
        }
        if (count($allStarred) > 15) {
            $allStarred = array_slice($allStarred, 0, 15);
            // Rebuild result from capped list
            $result = [];
            foreach ($allStarred as $file) {
                $cat = pathinfo($file['path'], PATHINFO_DIRNAME);
                $cat = basename($cat);
                $result[$cat][] = $file;
            }
        }
    }

    // Success response
    $message = $starredOnly
        ? "Starred media files retrieved"
        : ($category !== null 
            ? "Media files retrieved for category '{$category}'"
            : "All media files retrieved");

    // The favicon POINTER, so a caller can render which asset is selected
    // without a second round trip. Reported as the bare filename (never a path)
    // when it names a media file in this project's assets/images/, so the media
    // page can match it against a filename directly; null otherwise, which
    // covers both "no favicon chosen" and "the pointer names something outside
    // the asset folder, such as an absolute URL".
    $faviconFile = null;
    $faviconPath = (defined('CONFIG') && isset(CONFIG['FAVICON_PATH'])) ? (string) CONFIG['FAVICON_PATH'] : '';
    if (strpos($faviconPath, '/assets/images/') === 0) {
        $candidate = substr($faviconPath, strlen('/assets/images/'));
        if ($candidate !== '' && $candidate === basename($candidate)) {
            $faviconFile = $candidate;
        }
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage($message)
        ->withData([
            'media' => $result,
            'favicon' => $faviconFile,
            'favicon_path' => $faviconPath !== '' ? $faviconPath : null,
            'total_categories' => count($result),
            'total_files' => array_sum(array_map('count', $result))
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    $urlSegments = $trimParametersManagement->additionalParams();
    __command_listMedia([], $urlSegments)->send();
}