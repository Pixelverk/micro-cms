<!-- Link to content modal -->
<div id="content-link-modal" class="modal-backdrop" role="dialog" aria-modal="true"
     aria-labelledby="content-link-title"
     data-search-url="<?= e(url('admin/content/link-search')) ?>"
     data-locale="<?= e($editorLocale ?? '') ?>" hidden>
    <div class="modal modal-lg" tabindex="-1">
        <div class="modal-header">
            <h3 id="content-link-title"><?= e(admin_trans('editor_link_content')) ?></h3>
            <button type="button" class="close-modal" aria-label="<?= e(admin_trans('common_close')) ?>">&times;</button>
        </div>
        <div class="modal-body">
            <label class="off-screen" for="content-link-search"><?= e(admin_trans('editor_link_search')) ?></label>
            <input type="search" id="content-link-search" class="image-search"
                   placeholder="<?= e(admin_trans('editor_link_search')) ?>">
            <div id="content-link-list" class="content-link-list"></div>
        </div>
    </div>
</div>
