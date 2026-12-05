<!-- The add-section dialog. It lists sections only: the CMS inserts complete
     sections, not layout or block fragments. A card selects; Add commits. -->
<?php
$pickerAfter = admin_trans('editor_picker_placement_after');
$pickerEnd   = admin_trans('editor_picker_placement_end');
?>
<div id="component-picker"
     class="modal-backdrop"
     role="dialog"
     aria-modal="true"
     aria-labelledby="component-picker-title"
     data-section-picker
     data-placement-after="<?= e($pickerAfter) ?>"
     data-placement-end="<?= e($pickerEnd) ?>"
     hidden>
    <div class="modal modal-picker" tabindex="-1">
        <div class="modal-header">
            <div>
                <h3 id="component-picker-title"><?= e(admin_trans('editor_panel_add')) ?></h3>
                <p class="section-picker-help"><?= e(admin_trans('editor_picker_help')) ?></p>
            </div>
            <button type="button" class="close-modal" data-section-picker-cancel aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>

        <div class="section-picker-body">
            <label class="off-screen" for="section-picker-search"><?= e(admin_trans('editor_picker_search')) ?></label>
            <input class="field-input section-picker-search"
                   id="section-picker-search"
                   type="search"
                   placeholder="<?= e(admin_trans('editor_picker_search')) ?>"
                   data-section-picker-search>

            <p class="section-picker-placement" data-section-picker-placement><?= e($pickerEnd) ?></p>

            <div class="component-picker-grid" data-section-picker-grid>
                <?php foreach ($availableComponents as $name => $availableComponent): ?>
                    <button type="button"
                            class="component-tile"
                            data-editor-add-component="<?= e($name) ?>"
                            data-section-picker-card
                            aria-pressed="false">
                        <span class="component-tile-preview">
                            <?php if ($availableComponent['preview'] !== ''): ?>
                                <img src="<?= e($availableComponent['preview']) ?>" alt="" loading="lazy">
                            <?php endif; ?>
                        </span>
                        <span class="component-tile-label"><?= e($availableComponent['label']) ?></span>
                        <?php if ($availableComponent['description'] !== ''): ?>
                            <span class="component-tile-description"><?= e($availableComponent['description']) ?></span>
                        <?php endif; ?>
                        <span class="component-tile-check" aria-hidden="true">&#10003;</span>
                    </button>
                <?php endforeach; ?>
            </div>

            <p class="section-picker-empty" data-section-picker-empty hidden><?= e(admin_trans('editor_picker_empty')) ?></p>
        </div>

        <div class="section-picker-footer">
            <button type="button" class="btn-muted" data-section-picker-cancel><?= e(admin_trans('editor_picker_cancel')) ?></button>
            <button type="button" class="btn-primary" data-section-picker-add disabled><?= e(admin_trans('editor_picker_add')) ?></button>
        </div>
    </div>
</div>
