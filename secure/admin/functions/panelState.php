<?php
/**
 * The admin panel's own per-user state.
 *
 * NOT COMMANDS. By design the command surface is a CLI for
 * DEVELOPING a project; which project a person's panel happens to have open is
 * a fact about the panel, not about any project, so it is served here and
 * reached at `/admin/state/…` rather than through `/management`.
 *
 * Three values of one person, which the user interface's example keeps for them
 * (qs_panel_choices(), qs_panel_choose()): the project the panel edits, the
 * projects they starred, which come first in each of their project lists, and the
 * menu they chose, simple or advanced.
 *
 * Answers are ApiResponse envelopes — the same shape `/management` returns — so
 * the panel's existing error handling reads them unchanged.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/PathManagement.php';
// Every answer here is said in the panel's words (answers.panelState), in the
// language of the panel that asked (qs_admin_json_boot()).
require_once SECURE_FOLDER_PATH . '/admin/functions/AdminTranslation.php';

if (!function_exists('qs_admin_set_selected_project')) {
    /**
     * Set THIS caller's selected project — the project their panel
     * EDITS (the header picker/badge, the visual editor's marker, the preview).
     * Which project a DEPLOYMENT serves is a web-server mapping, and nothing
     * here touches it.
     *
     * It is a UX default, NEVER an authz input: the dispatcher asks about the
     * project each request names. We still refuse selecting a project you are not
     * a MEMBER of, so the panel never opens a project it cannot edit.
     *
     * @param string $userId  the authenticated caller's user id
     * @param string $project project id to make their editing target
     */
    function qs_admin_set_selected_project(string $userId, string $project): ApiResponse {
        $project = trim($project);
        if ($project === '') {
            return ApiResponse::create(400, 'validation.missing_field')
                ->withMessage(__admin('answers.common.projectRequired'))
                ->withErrors(['project' => __admin('answers.common.requiredField')]);
        }
        // The value becomes a directory selector downstream (path safety).
        if (!is_valid_project_name($project)) {
            return ApiResponse::create(400, 'project.invalid')
                ->withMessage(__admin('answers.common.invalidProject'));
        }

        if ($userId === '') {
            return ApiResponse::create(401, 'auth.required')
                ->withMessage(__admin('answers.common.authRequired'));
        }

        // Must be a member, by the roster. Same refusal whether the project does
        // not exist or the caller is simply not a member — no membership oracle.
        if (getUserRoleForProject($userId, $project) === null) {
            return ApiResponse::create(403, 'authz.not_a_member')
                ->withMessage(__admin('answers.common.notMember'));
        }

        if (!qs_panel_choose($userId, static fn (array $choices): array => ['selected' => $project] + $choices)) {
            return ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage(__admin('answers.panelState.selectionNotSaved'));
        }

        return ApiResponse::create(200, 'operation.success')
            ->withMessage(__admin('answers.panelState.nowEditing', ['project' => $project]))
            ->withData([
                'selected_project' => $project,
                'role'             => getUserRoleForProject($userId, $project),
            ]);
    }
}

if (!function_exists('qs_admin_starred_projects')) {
    /**
     * THIS caller's starred projects: project ids, each once. A list in the panel stars
     * only a project it lists, so a star on a project the caller has left, or one since
     * deleted, shows nowhere — and the writer below drops it the next time it writes.
     *
     * @param string $userId the caller's user id; an id no account has reads as nothing starred
     * @return string[]
     */
    function qs_admin_starred_projects(string $userId): array {
        $ids = [];
        foreach (qs_panel_choices($userId)['stars'] as $id) {
            if (is_string($id) && is_valid_project_name($id) && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }
}

if (!function_exists('qs_admin_set_project_star')) {
    /**
     * Star or unstar a project for THIS caller. A star is a display preference: it orders
     * the caller's own project lists and decides nothing else.
     *
     * Starring a project the caller is not a member of is refused, as selecting one
     * is; unstarring always goes through, so a star left on a project the caller no
     * longer belongs to can be taken off. Every write also drops the stars of the
     * projects the caller no longer belongs to.
     *
     * @param string $userId  the authenticated caller's user id
     * @param string $project project id
     * @param mixed  $starred true to star, false to unstar (anything else is refused)
     */
    function qs_admin_set_project_star(string $userId, string $project, $starred): ApiResponse {
        $project = trim($project);
        if ($project === '') {
            return ApiResponse::create(400, 'validation.missing_field')
                ->withMessage(__admin('answers.common.projectRequired'))
                ->withErrors(['project' => __admin('answers.common.requiredField')]);
        }
        if (!is_bool($starred)) {
            return ApiResponse::create(400, 'validation.invalid_type')
                ->withMessage(__admin('answers.panelState.starredNotBoolean'))
                ->withErrors(['starred' => __admin('answers.panelState.mustBeBoolean')]);
        }
        // The value becomes a directory selector downstream (path safety).
        if (!is_valid_project_name($project)) {
            return ApiResponse::create(400, 'project.invalid')
                ->withMessage(__admin('answers.common.invalidProject'));
        }

        if ($userId === '') {
            return ApiResponse::create(401, 'auth.required')
                ->withMessage(__admin('answers.common.authRequired'));
        }

        // The same refusal whether the project does not exist or the caller is not
        // a member — no membership oracle.
        if ($starred && getUserRoleForProject($userId, $project) === null) {
            return ApiResponse::create(403, 'authz.not_a_member')
                ->withMessage(__admin('answers.common.notMember'));
        }

        $starredNow = [];
        $written = qs_panel_choose($userId, static function (array $choices) use ($userId, $project, $starred, &$starredNow): array {
            foreach (array_unique($choices['stars']) as $id) {
                if ($id !== $project && getUserRoleForProject($userId, $id) !== null) {
                    $starredNow[] = $id;
                }
            }
            if ($starred) {
                $starredNow[] = $project;
            }
            return ['stars' => $starredNow] + $choices;
        });
        if (!$written) {
            return ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage(__admin('answers.panelState.starNotSaved'));
        }

        return ApiResponse::create(200, 'operation.success')
            ->withMessage($starred
                ? __admin('answers.panelState.starred', ['project' => $project])
                : __admin('answers.panelState.unstarred', ['project' => $project]))
            ->withData([
                'project'          => $project,
                'starred'          => $starred,
                'starred_projects' => $starredNow,
            ]);
    }
}

/**
 * The menus a person can choose: `simple` shows the pages a beginner needs, `advanced` every page (the
 * definition is panelMenu.php's). Somebody without the preference has chosen nothing yet.
 *
 * ⚠ THE MODE IS NOT A PERMISSION. It decides which entries the menu draws, and a line at the top of a page of the
 * advanced menu opened in simple; nothing else: no page, no
 * command and no control is refused because of it, here or anywhere. A page left out of the simple menu
 * opens at its address for anyone whose role allows it, as it always did.
 */
const QS_PANEL_MODES = ['simple', 'advanced'];

/** The name of the preference that holds the menu a person chose. */
const QS_PANEL_MODE_PREFERENCE = 'menu_mode';

if (!function_exists('qs_admin_panel_mode')) {
    /**
     * THIS caller's mode, or null when they have chosen none. A value that is not one
     * of the modes reads as none, so the panel asks again rather than guess.
     *
     * @param string $userId the caller's user id; an id no account has reads as no mode chosen
     */
    function qs_admin_panel_mode(string $userId): ?string {
        $mode = qs_panel_choices($userId)['preferences'][QS_PANEL_MODE_PREFERENCE] ?? null;
        return in_array($mode, QS_PANEL_MODES, true) ? $mode : null;
    }
}

if (!function_exists('qs_admin_set_panel_mode')) {
    /**
     * Set THIS caller's mode. The chooser and the account menu's Mode row both write it. A display
     * preference, like a star: it decides which entries the menu draws, and grants or refuses nothing.
     *
     * @param string $userId the authenticated caller's user id
     * @param mixed $mode 'simple' or 'advanced' (anything else is refused)
     */
    function qs_admin_set_panel_mode(string $userId, $mode): ApiResponse {
        if (!in_array($mode, QS_PANEL_MODES, true)) {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage(__admin('answers.panelState.modeInvalid'))
                ->withErrors(['mode' => __admin('answers.panelState.mustBeMode')]);
        }

        if ($userId === '') {
            return ApiResponse::create(401, 'auth.required')
                ->withMessage(__admin('answers.common.authRequired'));
        }

        $written = qs_panel_choose($userId, static fn (array $choices): array => [
            'preferences' => [QS_PANEL_MODE_PREFERENCE => $mode] + $choices['preferences'],
        ] + $choices);
        if (!$written) {
            return ApiResponse::create(500, 'server.file_write_failed')
                ->withMessage(__admin('answers.panelState.modeNotSaved'));
        }

        return ApiResponse::create(200, 'operation.success')
            ->withMessage(__admin('answers.panelState.modeSet', ['mode' => $mode]))
            ->withData(['panel_mode' => $mode]);
    }
}
