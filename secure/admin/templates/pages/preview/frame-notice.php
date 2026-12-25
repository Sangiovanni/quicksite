<?php
/**
 * Why the editor shows no page, in the frame's place. There only where the installation declares its hosts
 * (previewHosts.php; main-area.php includes it then): on one address the frame opens by the session itself.
 *
 * One part for each reason, named by `data-why` as core/preview-pass.js and core/editor-bridge.js name it; preview.js
 * shows the parts of the reason it is told, with the server's own sentence where one came.
 */
$__noticeHost = qs_project_origin((string) $previewProject);
$__noticeCheck = $__noticeHost . (PUBLIC_FOLDER_SPACE === '' ? '' : '/' . PUBLIC_FOLDER_SPACE) . '/p/qs_routes_check';
$__noticeWord = static fn (string $key, array $values = []): string => adminEscape(__admin('previewNotice.' . $key, $values));
?>
            <div class="preview-notice" id="preview-notice" role="status" hidden>
                <div class="preview-notice__box">
                    <div data-why="address" hidden>
                        <h2 class="admin-empty__title"><?= $__noticeWord('address.title') ?></h2>
                        <p><?= $__noticeWord('address.message', ['host' => $__noticeHost]) ?></p>
                        <ul>
                            <li><?= $__noticeWord('address.name') ?></li>
                            <li><?= $__noticeWord('address.server') ?></li>
                            <li><?= $__noticeWord('address.certificate') ?></li>
                        </ul>
                        <p><?= $__noticeWord('address.check') ?>
                            <a href="<?= adminAttr($__noticeCheck) ?>" class="admin-link" target="_blank" rel="noopener"><?= adminEscape($__noticeCheck) ?></a></p>
                    </div>
                    <div data-why="browser" hidden>
                        <h2 class="admin-empty__title"><?= $__noticeWord('browser.title') ?></h2>
                        <p><?= $__noticeWord('browser.message', ['host' => $__noticeHost]) ?></p>
                    </div>
                    <div data-why="id" hidden>
                        <h2 class="admin-empty__title"><?= $__noticeWord('id.title') ?></h2>
                        <p><?= $__noticeWord('id.message', ['id' => (string) $previewProject]) ?></p>
                    </div>
                    <div data-why="notYours" hidden>
                        <h2 class="admin-empty__title"><?= $__noticeWord('notYours.title') ?></h2>
                        <p><?= $__noticeWord('notYours.message') ?></p>
                    </div>
                    <div data-why="refused" hidden>
                        <h2 class="admin-empty__title"><?= $__noticeWord('refused.title') ?></h2>
                        <p id="preview-notice-said" data-otherwise="<?= $__noticeWord('refused.message') ?>"></p>
                    </div>
                    <div class="preview-notice__actions">
                        <button type="button" class="admin-btn admin-btn--primary" id="preview-notice-again" data-why="address browser refused" hidden><?= $__noticeWord('again') ?></button>
                        <a class="admin-btn admin-btn--ghost" id="preview-notice-tab" data-why="browser" target="_blank" rel="noopener" hidden><?= $__noticeWord('tab') ?></a>
                    </div>
                </div>
            </div>
