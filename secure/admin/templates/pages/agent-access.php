<?php
/**
 * Agent access: where a person connects an AI assistant to their account, sees what is connected and ends it.
 *
 * Like My account it is about the person, so it asks no right of a project. Every operation is one of the account
 * door's (docs/COMMAND_API.md, Connecting an agent), which acts on the caller alone; each part is drawn only while
 * the user interface offers what it needs (qs_user_offered()).
 *
 *   the list           what waits for the person first, then what is connected, then what has ended
 *   Connect an agent   the form: a name and the projects, the rest folded with its values said on the fold's line; and the
 *                      dialog of the three moments (agent-access.js): the text to give, the number to compare, connected
 *   My defaults        what the form starts from, kept with the person's account
 *
 * ⚠ NO TOKEN COMES HERE: it goes from the installation to the program that asked for it. The page holds a connection
 * code while its dialog shows the text that carries it, and nowhere else: no storage, no attribute, no variable left.
 *
 * Lean PHP shell: the sections and the forms live here; the rows, the choices and the dialog are drawn by
 * agent-access.js, with createElement and _render* helpers, from the one answer the router asked for (agentAccess()).
 */

$baseUrl = rtrim(BASE_URL, '/');

// qs_user_offered(): which of the door's operations this page may draw.
require_once SECURE_FOLDER_PATH . '/src/functions/userInterface.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectIdentity.php'; // qs_project_display_name

$__agents = $router->agentAccess();
// The list is the implementation's own answer: one that lacks what the page is drawn from can't be read.
$__drawn  = $__agents['offered'] && is_array($__agents['list']['allows'] ?? null) && is_array($__agents['list']['defaults'] ?? null);
$__offers = [];
foreach (['createAgentToken', 'confirmAgent', 'refuseAgent', 'revokeAgentToken', 'reconnectAgentToken', 'removeAgentToken', 'setAgentBudget', 'setAgentDefaults'] as $__name) {
    $__offers[$__name] = $__drawn && qs_user_offered($__name);
}

// The person's projects as the form offers them, in the header's order: their role in each where it is told, and
// whether they may read its history and save a backup of it.
$__projects = [];
if ($__drawn) {
    $__roles = array_column($router->myMemberships()['memberships'] ?? [], 'role', 'project');
    $__may = adminAccess()['projects'];
    foreach ($router->myProjectIds() as $__id) {
        $__projects[] = [
            'id'      => $__id,
            'name'    => qs_project_display_name($__id),
            'role'    => is_string($__roles[$__id] ?? null) ? $__roles[$__id] : null,
            'history' => in_array('getCommandHistory', $__may[$__id] ?? [], true),
            'backup'  => in_array('backupProject', $__may[$__id] ?? [], true),
        ];
    }
}
?>

<?php if ($__drawn): ?>
<script>
window.QS_AGENT_ACCESS = <?= qs_inline_script_json([
    // An agent's name is 64 characters at most by the contract, which nothing holds another implementation's answer to.
    'list'       => ['agents' => array_map(static fn (mixed $agent): mixed => is_array($agent) && is_string($agent['name'] ?? null) ? ['name' => mb_substr($agent['name'], 0, 64, 'UTF-8')] + $agent : $agent, $__agents['list']['agents'])] + $__agents['list'],
    'spent'      => (object) $__agents['spent'],
    'offers'     => $__offers,
    'projects'   => $__projects,
    'editing'    => $router->getCurrentProject(),
    'historyUrl' => $router->url('history'),
    // The text a person gives their assistant, the same on every installation: its values are filled in the browser.
    'text'       => $__offers['createAgentToken'] ? (string) file_get_contents(SECURE_FOLDER_PATH . '/admin/texts/agent-short-text.txt') : '',
]) ?>;
</script>
<?= __adminWords(['agentAccess', 'dashboard.storage.noMatch']) ?>
<script src="<?= $baseUrl ?>/admin/assets/js/pages/agent-access.js?v=<?= filemtime(ADMIN_ASSET_ROOT . '/admin/assets/js/pages/agent-access.js') ?>"></script>
<?php endif; ?>

<div class="admin-page-header">
    <h1 class="admin-page-header__title">
        <svg class="admin-page-header__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path d="M9 2v6"/>
            <path d="M15 2v6"/>
            <path d="M6 8h12v3a6 6 0 0 1-12 0z"/>
            <path d="M12 17v5"/>
        </svg>
        <?= adminEscape(__admin('agentAccess.title')) ?>
    </h1>
    <?php if ($__drawn): ?>
    <p class="admin-page-header__subtitle"><?= adminEscape(__admin('agentAccess.subtitle')) ?></p>
    <?php endif; ?>
</div>

<?php if (!$__drawn): ?>
<div class="admin-alert admin-alert--<?= $__agents['offered'] ? 'warning' : 'info' ?>" role="status"><?= adminEscape(__admin($__agents['offered'] ? 'agentAccess.unreadable' : 'agentAccess.notOffered')) ?></div>
<?php return; endif; ?>

<div class="agents-lead">
    <p><?= adminEscape(__admin('agentAccess.lead')) ?></p>
    <p><?= adminEscape(__admin('agentAccess.steer')) ?></p>
    <?php if (qs_hosts() === null): // one address for the panel and every project's pages, as adminTrustWord() says it elsewhere ?>
    <p><?= adminEscape(__admin('agentAccess.oneAddress') . ' ' . __admin('agentAccess.oneAddressAgent')) ?></p>
    <?php endif; ?>
</div>

<!-- What waits for the person, what is connected, what has ended: agent-access.js draws the rows. -->
<section class="admin-section" id="agents-list-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('agentAccess.list.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body" id="agents-list" tabindex="-1"></div>
    </div>
</section>

<?php if ($__offers['createAgentToken']): ?>
<section class="admin-section" id="agents-connect-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('agentAccess.form.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
        <?php if ($__projects === []): ?>
        <p class="admin-hint"><?= adminEscape(__admin('agentAccess.form.noProjects')) ?></p>
        <?php else: ?>
        <form id="agents-form" novalidate>
            <p class="agents-can"><strong><?= adminEscape(__admin('agentAccess.form.canTitle')) ?></strong> <?= adminEscape(__admin('agentAccess.form.can')) ?></p>
            <div class="agents-form">
                <div class="admin-form-group">
                    <label class="admin-label admin-label--required" for="agents-name"><?= adminEscape(__admin('agentAccess.form.name')) ?></label>
                    <input type="text" id="agents-name" class="admin-input" maxlength="64" autocomplete="off" aria-describedby="agents-name-hint">
                    <p class="admin-hint" id="agents-name-hint"><?= adminEscape(__admin('agentAccess.form.nameHint')) ?></p>
                </div>
                <!-- Past a few projects a search over them, and the ones ticked above the list: agent-access.js shows both (drawProjects()). -->
                <div class="admin-form-group" role="group" aria-labelledby="agents-projects-label">
                    <span class="admin-label" id="agents-projects-label"><?= adminEscape(__admin('agentAccess.form.projects')) ?></span>
                    <div class="agents-search" id="agents-search-wrap" hidden>
                        <input type="search" id="agents-search" class="admin-input" autocomplete="off" aria-describedby="agents-found"
                               placeholder="<?= adminAttr(__admin('dashboard.storage.searchProjects')) ?>"
                               aria-label="<?= adminAttr(__admin('dashboard.storage.searchProjectsLabel')) ?>">
                    </div>
                    <div class="agents-projects agents-projects--ticked" id="agents-ticked" hidden></div>
                    <div class="agents-projects" id="agents-projects"></div>
                    <p class="admin-hint" id="agents-found" role="status" hidden></p>
                </div>
            </div>
            <details class="admin-details agents-options" id="agents-options">
                <summary class="admin-details__summary"><span><?= adminEscape(__admin('agentAccess.form.more')) ?></span> <span class="agents-options__now" id="agents-options-now"></span></summary>
                <div>
                    <div class="agents-form">
                        <div class="admin-form-group">
                            <label class="admin-label" for="agents-role"><?= adminEscape(__admin('agentAccess.form.role')) ?></label>
                            <select id="agents-role" class="admin-input admin-select" aria-describedby="agents-role-hint"></select>
                            <p class="admin-hint" id="agents-role-hint"><?= adminEscape(__admin('agentAccess.form.roleHint')) ?></p>
                        </div>
                        <div class="admin-form-group">
                            <label class="admin-label" for="agents-idle"><?= adminEscape(__admin('agentAccess.form.idle')) ?></label>
                            <select id="agents-idle" class="admin-input admin-select" aria-describedby="agents-idle-hint"></select>
                            <p class="admin-hint" id="agents-idle-hint"></p>
                        </div>
                        <div class="admin-form-group">
                            <label class="admin-label" for="agents-changes"><?= adminEscape(__admin('agentAccess.form.changes')) ?></label>
                            <input type="number" id="agents-changes" class="admin-input" min="0" step="1" inputmode="numeric" aria-describedby="agents-changes-hint">
                            <p class="admin-hint" id="agents-changes-hint"><?= adminEscape(__admin('agentAccess.form.changesHint')) ?></p>
                        </div>
                    </div>
                    <label class="admin-checkbox agents-same-address">
                        <input type="checkbox" id="agents-same-address" autocomplete="off">
                        <span><?= adminEscape(__admin('agentAccess.form.sameAddress')) ?> <small class="agents-aside"><?= adminEscape(__admin('agentAccess.form.sameAddressHint')) ?></small></span>
                    </label>
                </div>
            </details>
            <button type="submit" id="agents-connect" class="admin-btn admin-btn--primary agents-submit"><?= adminEscape(__admin('agentAccess.form.submit')) ?></button>
        </form>
        <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($__offers['setAgentDefaults']): ?>
<section class="admin-section" id="agents-defaults-section">
    <h2 class="admin-section__title"><?= adminEscape(__admin('agentAccess.defaults.title')) ?></h2>
    <div class="admin-card">
        <div class="admin-card__body">
        <form id="agents-defaults" novalidate>
            <p class="agents-note"><?= adminEscape(__admin('agentAccess.defaults.hint')) ?></p>
            <div class="agents-form">
                <div class="admin-form-group">
                    <label class="admin-label" for="agents-default-idle"><?= adminEscape(__admin('agentAccess.defaults.idle')) ?></label>
                    <select id="agents-default-idle" class="admin-input admin-select"></select>
                </div>
                <div class="admin-form-group">
                    <label class="admin-label" for="agents-default-changes"><?= adminEscape(__admin('agentAccess.defaults.changes')) ?></label>
                    <input type="number" id="agents-default-changes" class="admin-input" min="0" step="1" inputmode="numeric">
                </div>
            </div>
            <button type="submit" class="admin-btn admin-btn--outline agents-submit"><?= adminEscape(__admin('common.save')) ?></button>
        </form>
        </div>
    </div>
</section>
<?php endif; ?>
