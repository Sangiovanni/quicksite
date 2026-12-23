<?php
/**
 * What the Members and My memberships pages say, in place of all they hold, where the
 * installation's user interface keeps no members (AdminRouter::keepsMembers()).
 *
 * @var string $__title the key of the page's title
 */
?>
<div class="admin-page-header">
    <h1 class="admin-page-header__title"><?= adminEscape(__admin($__title)) ?></h1>
</div>
<div class="admin-alert admin-alert--info" role="status"><?= adminEscape(__admin('membershipAnswers.memberships.not_kept')) ?></div>
