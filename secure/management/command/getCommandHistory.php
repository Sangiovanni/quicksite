<?php
/**
 * getCommandHistory - Retrieves command execution history
 * 
 * @method GET
 * @url /management/p/<projectId>/getCommandHistory
 * @auth required
 * @permission history
 * 
 * Retrieves command execution history with optional filtering and pagination.
 * Useful for audit trails, debugging, and AI context.
 * 
 * Query Parameters (for HTTP) / Body Parameters (for internal):
 *   - start_date: Filter from date (YYYY-MM-DD), default: 7 days ago
 *   - end_date: Filter to date (YYYY-MM-DD), default: today
 *   - command: Filter by specific command name
 *   - status: Filter by result status (success, error)
 *   - user_id: Filter by who ran the command, by their user id (publisher.user_id, exact)
 *   - page: Page number (default: 1)
 *   - limit: Entries per page (default: 100, max: 500)
 *   - dates_only: If true, only return list of available log dates
 */

require_once SECURE_FOLDER_PATH . '/src/functions/LoggingManagement.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_type_refusal

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body/query parameters (filters)
 * @param array $urlParams URL segments (unused for this command)
 * @return ApiResponse
 */
function __command_getCommandHistory(array $params = [], array $urlParams = []): ApiResponse {
    // History is PER-PROJECT. The project is the dispatcher's
    // authorized URL marker (PROJECT_NAME), never a body parameter: the caller
    // passed the `history` category check for exactly this project. Without a
    // bound project there is nothing to show — there is no installation-wide view.
    $project = defined('PROJECT_NAME') ? (string)PROJECT_NAME : '';
    if ($project === '') {
        return ApiResponse::create(400, 'project.required')
            ->withMessage('This command is project-scoped. Target a project with /management/p/<projectId>/getCommandHistory');
    }

    // Check if user only wants list of dates
    if (isset($params['dates_only']) && ($params['dates_only'] === 'true' || $params['dates_only'] === '1' || $params['dates_only'] === true)) {
        $dates = getLogDates($project);

        $totalEntries = array_sum(array_column($dates, 'entries'));
        $totalSize = array_sum(array_column($dates, 'size_bytes'));
        
        return ApiResponse::create(200, 'operation.success')
            ->withMessage('Log dates retrieved successfully')
            ->withData([
                'project' => $project,
                'dates' => $dates,
                'summary' => [
                    'total_days' => count($dates),
                    'total_entries' => $totalEntries,
                    'total_size_bytes' => $totalSize,
                    'total_size_kb' => round($totalSize / 1024, 2)
                ]
            ]);
    }

    // Build filters from params
    $filters = [
        'start_date' => $params['start_date'] ?? null,
        'end_date' => $params['end_date'] ?? null,
        'command' => $params['command'] ?? null,
        'status' => $params['status'] ?? null,
        'user_id' => $params['user_id'] ?? null,
        'page' => $params['page'] ?? 1,
        'limit' => $params['limit'] ?? 100
    ];

    // Remove null values
    $filters = array_filter($filters, fn($v) => $v !== null);

    // Validate date formats
    // A filter of another kind is refused: read as a text, it would match no entry and answer an empty history.
    $refusal = qs_param_type_refusal($filters, ['command', 'status', 'user_id']);
    if ($refusal !== null) {
        return $refusal;
    }
    if (isset($filters['start_date']) && !RegexPatterns::match('date_iso', $filters['start_date'])) {
        return ApiResponse::create(400, 'validation.invalid_date')
            ->withMessage('Invalid start_date format')
            ->withErrors([RegexPatterns::validationError('date_iso', 'start_date', $filters['start_date'])]);
    }

    if (isset($filters['end_date']) && !RegexPatterns::match('date_iso', $filters['end_date'])) {
        return ApiResponse::create(400, 'validation.invalid_date')
            ->withMessage('Invalid end_date format')
            ->withErrors([RegexPatterns::validationError('date_iso', 'end_date', $filters['end_date'])]);
    }

    // Get command history — scoped to the authorized project
    $result = getCommandHistory($filters, $project);

    // The page and the limit as applied: numbers, the same as the pagination's
    // (a query string sends them as text, and a limit past 500 is held at 500).
    $filters['page'] = $result['pagination']['page'];
    $filters['limit'] = $result['pagination']['limit'];

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Command history retrieved successfully')
        ->withData([
            'project' => $project,
            'entries' => $result['entries'],
            'pagination' => $result['pagination'],
            'filters_applied' => $filters
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    // Use $_GET for HTTP query parameters
    __command_getCommandHistory($_GET, [])->send();
}
