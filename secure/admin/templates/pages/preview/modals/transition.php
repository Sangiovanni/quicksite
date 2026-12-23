<!-- Transition Editor Modal
     UI PATH: Style tool → Selectors → pick a selector → [Animate]
     (#selector-animate-btn in contextual-style.php). The interface calls this
     modal "State & Animation Editor" and never says "transition editor" — the
     file name and the label differ, so write test steps from this file.
     A box the panel's one modal (QuickSiteUtils.openModal) shows.
     Wired by: public/admin/assets/js/pages/preview/preview-transition-editor.js -->
<div class="preview-keyframe-modal__content transition-editor__content" id="transition-editor-modal" role="dialog" aria-modal="true" aria-labelledby="transition-editor-title" hidden>
    <div class="preview-keyframe-modal__header">
        <div class="preview-keyframe-modal__title-group">
            <h3 id="transition-editor-title"><?= adminEscape(__admin('preview.stateAnimationEditor')) ?></h3>
            <span class="transition-editor__selector" id="transition-editor-selector">.selector</span>
            <span class="preview-rule-media" id="transition-editor-media" hidden></span>
        </div>
        <button type="button" class="admin-modal__close" id="transition-editor-close" data-qs-icon="close" aria-label="<?= adminAttr(__admin('common.close')) ?>" title="<?= adminAttr(__admin('common.close')) ?>"></button>
    </div>
    
    <div class="preview-keyframe-modal__body transition-editor__body" tabindex="0">
        <!-- Split View: Base State vs Trigger State -->
        <div class="transition-editor__states">
            <!-- Base State Panel -->
            <div class="transition-editor__state-panel">
                <div class="transition-editor__state-header">
                    <span class="transition-editor__state-label"><?= adminEscape(__admin('preview.baseState')) ?></span>
                    <code class="transition-editor__state-selector" id="transition-base-selector">.selector</code>
                </div>
                <div class="transition-editor__state-properties" id="transition-base-properties">
                    <!-- Base state properties will be rendered here -->
                    <div class="transition-editor__empty"><?= adminEscape(__admin('preview.selectSelectorFirst')) ?></div>
                </div>
                <!-- Inline Add Property Form for Base State -->
                <div class="transition-editor__add-property" id="transition-base-add-property">
                    <button type="button" class="transition-editor__add-property-toggle" id="transition-base-add-toggle">
                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                        </svg>
                        <?= adminEscape(__admin('preview.addProperty')) ?>
                    </button>
                    <div class="transition-editor__add-property-form" id="transition-base-add-form" style="display: none;">
                        <div id="transition-base-prop-selector"></div>
                        <div class="transition-editor__add-property-row">
                            <div class="transition-editor__value-container" id="transition-base-value-container"></div>
                        </div>
                        <div class="transition-editor__add-property-actions">
                            <button type="button" class="admin-btn admin-btn--ghost" id="transition-base-add-cancel"><?= adminEscape(__admin('common.cancel')) ?></button>
                            <button type="button" class="admin-btn admin-btn--primary" id="transition-base-add-confirm">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                                    <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                                </svg>
                                <?= adminEscape(__admin('common.add')) ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Arrow -->
            <div class="transition-editor__arrow">
                <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="5" y1="12" x2="19" y2="12"/>
                    <polyline points="12 5 19 12 12 19"/>
                </svg>
            </div>
            
            <!-- Trigger State Panel -->
            <div class="transition-editor__state-panel">
                <div class="transition-editor__state-header">
                    <span class="transition-editor__state-label" id="transition-trigger-label"><?= adminEscape(__admin('preview.triggerState')) ?></span>
                    <select class="transition-editor__pseudo-select" id="transition-pseudo-select">
                        <option value=":hover">:hover</option>
                        <option value=":focus">:focus</option>
                        <option value=":active">:active</option>
                        <option value=":focus-visible">:focus-visible</option>
                        <option value=":focus-within">:focus-within</option>
                    </select>
                </div>
                <div class="transition-editor__state-properties" id="transition-hover-properties">
                    <!-- Trigger state properties will be rendered here -->
                    <div class="transition-editor__empty"><?= adminEscape(__admin('preview.noTriggerStyles')) ?></div>
                </div>
                <!-- Inline Add Property Form for Trigger State -->
                <div class="transition-editor__add-property" id="transition-trigger-add-property">
                    <button type="button" class="transition-editor__add-property-toggle" id="transition-trigger-add-toggle">
                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                        </svg>
                        <span id="transition-trigger-add-text"><?= adminEscape(__admin('preview.addProperty')) ?></span>
                    </button>
                    <div class="transition-editor__add-property-form" id="transition-trigger-add-form" style="display: none;">
                        <div id="transition-trigger-prop-selector"></div>
                        <div class="transition-editor__add-property-row">
                            <div class="transition-editor__value-container" id="transition-trigger-value-container"></div>
                        </div>
                        <div class="transition-editor__add-property-actions">
                            <button type="button" class="admin-btn admin-btn--ghost" id="transition-trigger-add-cancel"><?= adminEscape(__admin('common.cancel')) ?></button>
                            <button type="button" class="admin-btn admin-btn--primary" id="transition-trigger-add-confirm">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                                    <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                                </svg>
                                <?= adminEscape(__admin('common.add')) ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Transition Settings -->
        <div class="transition-editor__settings">
            <div class="transition-editor__settings-header">
                <h4 class="transition-editor__settings-title"><?= adminEscape(__admin('preview.transitionSettings')) ?></h4>
                <span class="transition-editor__settings-hint" title="<?= adminAttr(__admin('preview.transitionHint')) ?>">
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>
                    </svg>
                </span>
            </div>
            <p class="transition-editor__settings-description"><?= adminEscape(__admin('preview.transitionDescription')) ?></p>
            
            <div class="transition-editor__settings-grid">
                <!-- Properties to Transition -->
                <div class="transition-editor__setting">
                    <label><?= adminEscape(__admin('preview.transitionProperty')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                    <select class="transition-editor__property-select" id="transition-property-select">
                        <option value="all"><?= adminEscape(__admin('preview.allProperties')) ?></option>
                        <option value="specific"><?= adminEscape(__admin('preview.specificProperties')) ?></option>
                    </select>
                </div>
                
                <!-- Duration, Delay and Timing Function: All Properties' one set (each Specific row has its own) -->
                <div class="transition-editor__setting transition-editor__all-setting">
                    <label><?= adminEscape(__admin('preview.transitionDuration')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                    <div class="transition-editor__input-group">
                        <input type="number" id="transition-duration" class="admin-input" value="0.3" min="0" max="60" step="0.1">
                        <select class="transition-editor__unit-select" id="transition-duration-unit">
                            <option value="s">s</option>
                            <option value="ms">ms</option>
                        </select>
                    </div>
                </div>
                
                <!-- Delay -->
                <div class="transition-editor__setting transition-editor__all-setting">
                    <label><?= adminEscape(__admin('preview.transitionDelay')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                    <div class="transition-editor__input-group">
                        <input type="number" id="transition-delay" class="admin-input" value="0" min="0" max="60" step="0.1">
                        <select class="transition-editor__unit-select" id="transition-delay-unit">
                            <option value="s">s</option>
                            <option value="ms">ms</option>
                        </select>
                    </div>
                </div>
                
                <!-- Timing Function -->
                <div class="transition-editor__setting transition-editor__setting--wide transition-editor__all-setting">
                    <label><?= adminEscape(__admin('preview.timingFunction')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                    <div class="transition-editor__timing-row">
                        <select class="transition-editor__timing-select" id="transition-timing-select">
                            <option value="ease">ease</option>
                            <option value="linear">linear</option>
                            <option value="ease-in">ease-in</option>
                            <option value="ease-out">ease-out</option>
                            <option value="ease-in-out">ease-in-out</option>
                            <option value="cubic-bezier"><?= adminEscape(__admin('preview.customCubicBezier')) ?></option>
                        </select>
                        <div class="transition-editor__cubic-bezier" id="transition-cubic-bezier" style="display: none;">
                            <span>cubic-bezier(</span>
                            <input type="number" id="transition-bezier-x1" class="admin-input admin-input--mini" data-bezier="x1" value="0.4" min="0" max="1" step="0.1">
                            <span>,</span>
                            <input type="number" id="transition-bezier-y1" class="admin-input admin-input--mini" data-bezier="y1" value="0" step="0.1">
                            <span>,</span>
                            <input type="number" id="transition-bezier-x2" class="admin-input admin-input--mini" data-bezier="x2" value="0.2" min="0" max="1" step="0.1">
                            <span>,</span>
                            <input type="number" id="transition-bezier-y2" class="admin-input admin-input--mini" data-bezier="y2" value="1" step="0.1">
                            <span>)</span>
                        </div>
                    </div>
                </div>

                <!-- Specific Properties: a row per property, each with its own duration, delay and timing, each field under its name -->
                <div class="transition-editor__setting transition-editor__setting--wide" id="transition-specific-props" style="display: none;">
                    <div class="transition-editor__rows" id="transition-rows"></div>
                    <button type="button" class="transition-editor__add-property-toggle" id="transition-add-row">
                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                        </svg>
                        <?= adminEscape(__admin('preview.addProperty')) ?>
                    </button>
                </div>
            </div>

            <!-- One Specific Properties row: the script clones it for each property, mounts the
                 property picker in its first cell, and finds each control by its transition-editor__row- class -->
            <template id="transition-row-template">
                <div class="transition-editor__row">
                    <div class="transition-editor__row-fields">
                        <div class="transition-editor__row-field transition-editor__row-field--property">
                            <span class="transition-editor__row-label"><?= adminEscape(__admin('preview.addTransitionProperty')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                            <div class="transition-editor__row-property"></div>
                        </div>
                        <div class="transition-editor__row-field">
                            <span class="transition-editor__row-label"><?= adminEscape(__admin('preview.transitionDuration')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                            <div class="transition-editor__input-group">
                                <input type="number" class="admin-input transition-editor__row-duration" value="0.3" min="0" max="60" step="0.1" title="<?= adminAttr(__admin('preview.transitionDuration')) ?>">
                                <select class="transition-editor__unit-select transition-editor__row-duration-unit" title="<?= adminAttr(__admin('preview.transitionDuration')) ?>">
                                    <option value="s">s</option>
                                    <option value="ms">ms</option>
                                </select>
                            </div>
                        </div>
                        <div class="transition-editor__row-field">
                            <span class="transition-editor__row-label"><?= adminEscape(__admin('preview.transitionDelay')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                            <div class="transition-editor__input-group">
                                <input type="number" class="admin-input transition-editor__row-delay" value="0" min="0" max="60" step="0.1" title="<?= adminAttr(__admin('preview.transitionDelay')) ?>">
                                <select class="transition-editor__unit-select transition-editor__row-delay-unit" title="<?= adminAttr(__admin('preview.transitionDelay')) ?>">
                                    <option value="s">s</option>
                                    <option value="ms">ms</option>
                                </select>
                            </div>
                        </div>
                        <div class="transition-editor__row-field transition-editor__row-field--timing">
                            <span class="transition-editor__row-label"><?= adminEscape(__admin('preview.timingFunction')) ?><?= adminEscape(__admin('common.join.colon')) ?></span>
                            <select class="transition-editor__timing-select transition-editor__row-timing" title="<?= adminAttr(__admin('preview.timingFunction')) ?>">
                                <option value="ease">ease</option>
                                <option value="linear">linear</option>
                                <option value="ease-in">ease-in</option>
                                <option value="ease-out">ease-out</option>
                                <option value="ease-in-out">ease-in-out</option>
                                <option value="cubic-bezier"><?= adminEscape(__admin('preview.customCubicBezier')) ?></option>
                            </select>
                        </div>
                        <div class="transition-editor__cubic-bezier transition-editor__row-bezier" style="display: none;">
                            <span>cubic-bezier(</span>
                            <input type="number" class="admin-input admin-input--mini" data-bezier="x1" value="0.4" min="0" max="1" step="0.1">
                            <span>,</span>
                            <input type="number" class="admin-input admin-input--mini" data-bezier="y1" value="0" step="0.1">
                            <span>,</span>
                            <input type="number" class="admin-input admin-input--mini" data-bezier="x2" value="0.2" min="0" max="1" step="0.1">
                            <span>,</span>
                            <input type="number" class="admin-input admin-input--mini" data-bezier="y2" value="1" step="0.1">
                            <span>)</span>
                        </div>
                    </div>
                    <button type="button" class="admin-row-remove transition-editor__row-remove" data-qs-icon="row" aria-label="<?= adminAttr(__admin('common.remove')) ?>" title="<?= adminAttr(__admin('common.remove')) ?>"></button>
                </div>
            </template>
            
            <!-- Transition Preview String -->
            <div class="transition-editor__preview-value">
                <label><?= adminEscape(__admin('preview.transitionValue')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                <code id="transition-preview-code">all 0.3s ease</code>
            </div>
        </div>
        
        <!-- Animation Sections -->
        <div class="transition-editor__animations">
            <div class="transition-editor__animations-info">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>
                </svg>
                <span><?= adminEscape(__admin('preview.animationsIndependent')) ?></span>
            </div>
            
            <div class="transition-editor__animations-row">
            <!-- Base Animation (plays on load) -->
            <div class="transition-editor__animation-section">
                <div class="transition-editor__animation-header">
                    <span class="transition-editor__animation-label">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                            <polygon points="5 3 19 12 5 21 5 3"/>
                        </svg>
                        <?= adminEscape(__admin('preview.baseAnimation')) ?>
                    </span>
                    <span class="transition-editor__animation-hint"><?= adminEscape(__admin('preview.playsOnLoad')) ?></span>
                </div>
                <div class="transition-editor__animation-content" id="transition-base-animation">
                    <div class="transition-editor__animation-empty" id="transition-base-animation-empty">
                        <?= adminEscape(__admin('preview.noAnimationSet')) ?>
                    </div>
                    <div class="transition-editor__animation-config" id="transition-base-animation-config" style="display: none;">
                        <div class="transition-editor__animation-name">
                            <span id="transition-base-animation-name">@keyframes name</span>
                            <button type="button" class="transition-editor__animation-preview" id="transition-base-animation-preview-btn" title="<?= adminAttr(__admin('preview.previewAnimation')) ?>">
                                <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                                    <polygon points="5 3 19 12 5 21 5 3"/>
                                </svg>
                            </button>
                            <button type="button" class="admin-btn admin-btn--ghost admin-action admin-action--delete" id="transition-base-animation-remove" data-qs-icon="trash"
                                    aria-label="<?= adminAttr(__admin('common.remove')) ?>" title="<?= adminAttr(__admin('common.remove')) ?>"></button>
                        </div>
                        <div class="transition-editor__animation-settings">
                            <div class="transition-editor__anim-setting">
                                <label><?= adminEscape(__admin('preview.animDuration')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                                <input type="number" id="transition-base-anim-duration" class="admin-input admin-input--mini" value="1000" min="0" step="100">
                                <span>ms</span>
                            </div>
                            <div class="transition-editor__anim-setting">
                                <label><?= adminEscape(__admin('preview.iterations')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                                <input type="number" id="transition-base-anim-iterations" class="admin-input admin-input--mini" value="1" min="1" max="100">
                                <label class="transition-editor__anim-checkbox">
                                    <input type="checkbox" id="transition-base-anim-infinite">
                                    <?= adminEscape(__admin('preview.infinite')) ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <button type="button" class="transition-editor__animation-add" id="transition-base-animation-add">
                    <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                    </svg>
                    <?= adminEscape(__admin('preview.addAnimation')) ?>
                </button>
            </div>
            
            <!-- Trigger Animation (plays on hover/focus/etc) -->
            <div class="transition-editor__animation-section">
                <div class="transition-editor__animation-header">
                    <span class="transition-editor__animation-label">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M5.52 19c.64-2.2 1.84-3 3.22-3h6.52c1.38 0 2.58.8 3.22 3"/>
                            <circle cx="12" cy="10" r="3"/>
                            <circle cx="12" cy="12" r="10"/>
                        </svg>
                        <span id="transition-trigger-animation-label"><?= adminEscape(__admin('preview.triggerAnimation')) ?></span>
                    </span>
                    <span class="transition-editor__animation-hint" id="transition-trigger-animation-hint"><?= adminEscape(__admin('preview.playsOnTrigger')) ?></span>
                </div>
                <div class="transition-editor__animation-content" id="transition-trigger-animation">
                    <div class="transition-editor__animation-empty" id="transition-trigger-animation-empty">
                        <?= adminEscape(__admin('preview.noAnimationSet')) ?>
                    </div>
                    <div class="transition-editor__animation-config" id="transition-trigger-animation-config" style="display: none;">
                        <div class="transition-editor__animation-name">
                            <span id="transition-trigger-animation-name">@keyframes name</span>
                            <button type="button" class="transition-editor__animation-preview" id="transition-trigger-animation-preview-btn" title="<?= adminAttr(__admin('preview.previewAnimation')) ?>">
                                <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                                    <polygon points="5 3 19 12 5 21 5 3"/>
                                </svg>
                            </button>
                            <button type="button" class="admin-btn admin-btn--ghost admin-action admin-action--delete" id="transition-trigger-animation-remove" data-qs-icon="trash"
                                    aria-label="<?= adminAttr(__admin('common.remove')) ?>" title="<?= adminAttr(__admin('common.remove')) ?>"></button>
                        </div>
                        <div class="transition-editor__animation-settings">
                            <div class="transition-editor__anim-setting">
                                <label><?= adminEscape(__admin('preview.animDuration')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                                <input type="number" id="transition-trigger-anim-duration" class="admin-input admin-input--mini" value="1000" min="0" step="100">
                                <span>ms</span>
                            </div>
                            <div class="transition-editor__anim-setting">
                                <label><?= adminEscape(__admin('preview.iterations')) ?><?= adminEscape(__admin('common.join.colon')) ?></label>
                                <input type="number" id="transition-trigger-anim-iterations" class="admin-input admin-input--mini" value="1" min="1" max="100">
                                <label class="transition-editor__anim-checkbox">
                                    <input type="checkbox" id="transition-trigger-anim-infinite">
                                    <?= adminEscape(__admin('preview.infinite')) ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <button type="button" class="transition-editor__animation-add" id="transition-trigger-animation-add">
                    <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>
                    </svg>
                    <?= adminEscape(__admin('preview.addAnimation')) ?>
                </button>
            </div>
            </div><!-- end animations-row -->
        </div>
    </div>
    
    <div class="preview-keyframe-modal__footer">
        <div>
            <button type="button" class="admin-btn" id="transition-preview-btn">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                    <polygon points="5 3 19 12 5 21 5 3"/>
                </svg>
                <?= adminEscape(__admin('preview.previewHover')) ?>
            </button>
        </div>
        <div class="preview-keyframe-modal__footer-right">
            <button type="button" class="admin-btn admin-btn--ghost" id="transition-cancel"><?= adminEscape(__admin('common.cancel')) ?></button>
            <button type="button" class="admin-btn admin-btn--primary" id="transition-save"><?= adminEscape(__admin('common.save')) ?></button>
        </div>
    </div>
</div>
