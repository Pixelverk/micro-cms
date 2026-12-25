// ----------------------------
// Content Editor JS
// ----------------------------

const t = (key, fallback) => window.adminTranslations?.[key] || fallback;

// A page icon for the rich-text "Link to content" toolbar button. Quill reads
// its icons from this registry while building each toolbar.
if (typeof Quill !== 'undefined') {
    const quillIcons = Quill.import('ui/icons');

    quillIcons['content-link'] = '<svg viewBox="0 0 18 18" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 2.5h6l4 4v9H4z"/><path d="M10 2.5v4h4"/><path d="M7 10.5h4M7 13h4"/></svg>';
}

// Value changes made by a picker or Quill do not emit a native event. The
// canvas (and the unsaved-state indicator) listens for one, so announce it.
function notifyEditorChange(input) {
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

const container = document.getElementById('components-container');
const availableComponents = window.availableComponents || {};
const initialComponents = window.initialComponents || [];

function appendComponent(node) {
    if (!container) return;

    container.appendChild(node);
}

// Templates
const componentTemplate = document.getElementById('component-template');
const fieldTemplate = document.getElementById('field-template');
const textareaTemplate = document.getElementById('textarea-template');
const numberTemplate = document.getElementById('number-template');
const colorTemplate = document.getElementById('color-template');
const checkboxTemplate = document.getElementById('checkbox-template');
const urlTemplate = document.getElementById('url-template');
const emailTemplate = document.getElementById('email-template');
const quillTemplate = document.getElementById('quill-editor-template');
const selectTemplate = document.getElementById('select-template');
const imageTemplate = document.getElementById('image-template');
const iconTemplate = document.getElementById('icon-template');

// The icon browser's tiles are the inline SVGs themselves. Collect them up
// front, because the components on the page are built before the dialog is
// wired and each icon field paints its current glyph immediately.
const iconGlyphs = {};

document.querySelectorAll('#icon-picker [data-icon]').forEach(tile => {
    iconGlyphs[tile.dataset.icon] = tile.querySelector('svg')?.outerHTML || '';
});

// ----------------------------
// Create a component from schema + data
// ----------------------------
function createComponent(type, data = {}) {
    if (!availableComponents[type]) {
        console.warn(`Unknown component type "${type}"`);
        return document.createComment(`Unknown component: ${type}`);
    }

    const node = componentTemplate.content.firstElementChild.cloneNode(true);
    node.dataset.type = type;

    const titleEl = node.querySelector('.component-title');
    const label = availableComponents[type]?.label || type.replace(/-/g, ' ');
    titleEl.dataset.baseLabel = label;

    const typeInput = node.querySelector('.component-type');
    typeInput.value = type;
    typeInput.name = `components[][type]`;

    // Fields
    const fieldsContainer = node.querySelector('.component-fields');
    const schema = availableComponents[type] || {};
    const fieldSchema = schema.schema || {};
    const props = data.props || {};

    // Section design values. They live on the node, not in props.
    const design = {
        variant: typeof data.variant === 'string' ? data.variant : '',
        class: typeof data['class'] === 'string' ? data['class'] : '',
        html_id: typeof data.html_id === 'string' ? data.html_id : '',
    };
    const variants = schema.variants || {};
    const variantSelect = node.querySelector('.design-variant');
    const knownVariant = Object.prototype.hasOwnProperty.call(variants, design.variant);
    const defaultVariant = document.createElement('option');

    defaultVariant.value = '';
    defaultVariant.textContent = design.variant !== '' && !knownVariant
        ? t('editor_design_variant_unavailable', 'Theme default (saved variant unavailable)')
        : t('editor_design_variant_default', 'Theme default');
    variantSelect.appendChild(defaultVariant);

    Object.entries(variants).forEach(([key, label]) => {
        const option = document.createElement('option');
        option.value = key;
        option.textContent = label;
        variantSelect.appendChild(option);
    });

    variantSelect.value = knownVariant ? design.variant : '';
    node.querySelector('.design-class').value = design.class;
    node.querySelector('.design-html-id').value = design.html_id;

    // 
    for (const [name, field] of Object.entries(fieldSchema)) {
        const value = props[name] ?? field.default ?? '';
        const fieldType = field.type || 'string';
        let tpl;

        // check field type
        switch (fieldType) {
            case 'textarea': tpl = textareaTemplate; break;
            case 'number': tpl = numberTemplate; break;
            case 'color': tpl = colorTemplate; break;
            case 'checkbox': tpl = checkboxTemplate; break;
            case 'url': tpl = urlTemplate; break;
            case 'email': tpl = emailTemplate; break;
            case 'quill': tpl = quillTemplate; break;
            case 'select': tpl = selectTemplate; break;
            case 'image': tpl = imageTemplate; break;
            case 'icon': tpl = iconTemplate; break;
            default: tpl = fieldTemplate;
        }

        const fieldNode = tpl.content.firstElementChild.cloneNode(true);
        fieldNode.querySelector('.field-label').textContent = field.label || name;
        const input = fieldNode.querySelector('.field-input');

        // How much of the row the field takes. The schema value is normalised
        // server-side, so it is one of the classes the stylesheet knows; a field
        // that declares nothing is left to the grid.
        if (field.span) fieldNode.classList.add(`field-span-${field.span}`);

        // A rich-text field's hidden input carries the submitted HTML; Quill is
        // built over it by bootstrapQuillEditors() once the component is added.
        if (fieldType === 'quill') {
            const hiddenInput = fieldNode.querySelector('.quill-hidden');

            hiddenInput.name = `components[][props][${name}]`;
            hiddenInput.value = value || '';

            fieldsContainer.appendChild(fieldNode);
            continue;
        }

        // select logic
        if (fieldType === 'select') {
            input.innerHTML = '';

            if (field.required) {
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = t('editor_select_placeholder', '-- Select --');
                input.appendChild(placeholder);
            }

            const options = field.options || {};

            for (const [optValue, label] of Object.entries(options)) {
                const opt = document.createElement('option');
                opt.value = optValue;
                opt.textContent = label;
                input.appendChild(opt);
            }

            if (value !== undefined && value !== '') {
                input.value = value;
            }
        }

        // image picker
        if (fieldType === 'image') {
            input.name = `components[][props][${name}]`;
            input.value = value || '';

            showImagePickerPreview(input);

            fieldNode.querySelector('.select-image-btn').addEventListener('click', (event) => openImagePicker(input, event.currentTarget));
            fieldNode.querySelector('.clear-image-btn').addEventListener('click', () => clearImagePicker(input));

            fieldsContainer.appendChild(fieldNode);
            continue;
        }

        // icon picker
        if (fieldType === 'icon') {
            input.name = `components[][props][${name}]`;
            input.value = value || '';

            showIconPreview(input);

            fieldNode.querySelector('.select-icon-btn').addEventListener('click', (event) => openIconPicker(input, event.currentTarget));
            fieldNode.querySelector('.clear-icon-btn').addEventListener('click', () => clearIconPicker(input));

            fieldsContainer.appendChild(fieldNode);
            continue;
        }

        // regular fields
        if (fieldType === 'checkbox') input.checked = !!value;
        else input.value = value;

        input.name = `components[][props][${name}]`; // renumber later
        fieldsContainer.appendChild(fieldNode);
    }

    // Children
    const noChildren = node.querySelector('.no-children');
    const addBtn = node.querySelector('.add-child-btn');
    const select = node.querySelector('.allowed-children-select');

    const childrenSetting = schema.children || 'any';
    const allowedChildren = schema.allowed_children || [];

    if (childrenSetting !== 'none') {
        noChildren.style.display = 'none';
        addBtn.disabled = true;

        if (select) {
            select.addEventListener('change', () => { addBtn.disabled = !select.value; });
            select.innerHTML = '<option value="">-- Child Component --</option>';

            let childOptions = [];
            if (childrenSetting === 'any') childOptions = Object.keys(availableComponents);
            else if (childrenSetting === 'some') childOptions = allowedChildren.filter(c => availableComponents[c]);

            childOptions.forEach(childType => {
                const option = document.createElement('option');
                option.value = childType;
                option.textContent = availableComponents[childType]['label'];
                select.appendChild(option);
            });
        }
    } else {
        addBtn.style.display = 'none';
        select.style.display = 'none';
    }

    const childrenContainer = node.querySelector('.children-container');
    
    // if child components are allowed, they should be sortable
    if (allowedChildren.length > 0 || childrenSetting == 'any') {       
        // Bind Sortable for this component's children container
        if (childrenContainer) {
            bindSortable(childrenContainer);
        }
    }

    // recurse to create existing child components
    if (Array.isArray(data.children)) {
        data.children.forEach(childData => {
            const childNode = createComponent(childData.type, childData);
            childrenContainer.appendChild(childNode);
        });
    }

    return node;
}

// ----------------------------
// Rich text fields
// ----------------------------
// Every rich-text field, whether it belongs to a component or is the only field
// on the page, is built from #quill-editor-template and initialised by
// bootstrapQuillEditors() below. The content type's field carries its saved
// HTML in window.richTextField; a component's is already on its hidden input.
function initRichTextField() {
    const field = window.richTextField;
    const host = document.getElementById('rich-text-container');

    if (!field || !host) return;

    const node = quillTemplate.content.firstElementChild.cloneNode(true);
    const hiddenInput = node.querySelector('.quill-hidden');

    // The component's type travels with the field, like any other component's.
    node.dataset.type = field.component;
    node.insertBefore(Object.assign(document.createElement('input'), {
        type: 'hidden',
        className: 'component-type',
        name: 'components[0][type]',
        value: field.component,
    }), node.firstChild);

    hiddenInput.name = field.name;
    hiddenInput.value = field.value || '';

    host.appendChild(node);
}

// Every rich-text field, whether it belongs to a component or is the only field
// on the page, is initialised once: the hidden input it submits through is a
// sibling, and the marker keeps a re-run from building a second toolbar.
function bootstrapQuillEditors(root = document) {
    if (typeof Quill === 'undefined') return;

    root.querySelectorAll('.quill-editor').forEach(editorEl => {
        if (editorEl.dataset.quillBound) return;

        editorEl.dataset.quillBound = '1';

        const hiddenInput = editorEl.parentElement?.querySelector('.quill-hidden');
        const quill = new Quill(editorEl, {
            theme: 'snow',
            modules: {
                toolbar: {
                    // The default Snow toolbar, with the media-library image
                    // action in place of Quill's file upload.
                    container: [
                        [{ header: ['1', '2', '3', false] }],
                        ['bold', 'italic', 'underline', 'link', 'content-link'],
                        [{ list: 'ordered' }, { list: 'bullet' }],
                        ['image'],
                        ['clean'],
                    ],
                    handlers: {
                        image: function () {
                            openRichTextImagePicker(this.quill);
                        },
                        'content-link': function () {
                            openContentLinkPicker(this.quill);
                        },
                    },
                },
            },
        });

        const contentLinkButton = quill.getModule('toolbar')?.container?.querySelector('.ql-content-link');

        if (contentLinkButton) {
            const label = t('editor_link_content', 'Link to content');
            contentLinkButton.setAttribute('title', label);
            contentLinkButton.setAttribute('aria-label', label);
        }

        if (!hiddenInput) return;

        quill.root.innerHTML = hiddenInput.value;

        quill.on('text-change', () => {
            hiddenInput.value = quill.root.innerHTML;
            notifyEditorChange(hiddenInput);
        });
    });
}

// Component mode builds the list from what the body holds; a rich-text-only
// content type has no list, so it only builds its one field.
if (container) {
    // ----------------------------
    // Load initial components
    // ----------------------------
    if (Array.isArray(initialComponents)) {
        initialComponents.forEach(data => {
            appendComponent(createComponent(data.type, data));
        });
    } else if (initialComponents && typeof initialComponents === 'object') {
        Object.values(initialComponents).forEach(data => {
            appendComponent(createComponent(data.type, data));
        });
    }

    renumberComponents();
} else {
    initRichTextField();
}

bootstrapQuillEditors();

// ----------------------------
// Event delegation (remove, add-child, move, duplicate)
// ----------------------------
if (container) container.addEventListener('click', async e => {
    const comp = e.target.closest('.component');
    if (!comp) return;

    // Remove
    if (e.target.classList.contains('remove-btn')) {
        const type = comp.dataset.type;
        const hasChildren = comp.querySelector('.children-container')?.children.length > 0;

        let message = t('editor_remove_confirm', 'Remove ":type" component?').replace(':type', type);
        if (hasChildren) message = t('editor_remove_confirm_children', 'Remove ":type" and child components?').replace(':type', type);

        const ok = await confirmModal({
            title: t('editor_remove_component', 'Remove component'),
            message: message,
        });

        if (!ok) return;

        comp.remove();
        renumberComponents();
        return;
    }

    // Add child
    if (e.target.classList.contains('add-child-btn')) {
        const controls = e.target.closest('.actions-left');
        const parent = e.target.closest('.component');
        const childrenContainer = parent.querySelector('.children-container');
        const select = controls.querySelector('.allowed-children-select');

        const type = select.value;

        if (!type || !availableComponents[type]) {
            await window.confirmModal({
                title: t('editor_invalid_component', 'Invalid component'),
                message: t('editor_invalid_component_help', 'Please select a valid child component.'),
                simple: true,
            });
            return;
        }

        childrenContainer.appendChild(createComponent(type));
        renumberComponents();
        select.value = '';
    }

    // Move up
    if (e.target.classList.contains('move-up')) {
        const prev = comp.previousElementSibling;
        if (prev && prev.classList.contains('component')) prev.before(comp);
        renumberComponents();
        return;
    }

    // Move down. The Add area is the last child of the same container, and a
    // component never moves below it.
    if (e.target.classList.contains('move-down')) {
        const next = comp.nextElementSibling;
        if (next && next.classList.contains('component')) next.after(comp);
        renumberComponents();
        return;
    }

    // Duplicate
    if (e.target.classList.contains('duplicate-btn')) {
        duplicateComponent(comp);
        return;
    }
});

// ----------------------------
// Duplicate
// ----------------------------
function extractComponentData(compEl) {
    const type = compEl.dataset.type;
    const props = {};
    const children = [];

    compEl.querySelectorAll('.component-fields input[name], .component-fields textarea[name]').forEach(input => {
        const nameMatch = input.name.match(/\[([^\]]+)\]$/);
        if (!nameMatch) return;
        const propName = nameMatch[1];
        if (input.type === 'checkbox') props[propName] = input.checked;
        else if (input.type === 'number') props[propName] = input.value !== '' ? parseFloat(input.value) : '';
        else props[propName] = input.value;
    });

    const childrenContainer = compEl.querySelector('.children-container');
    if (childrenContainer) {
        childrenContainer.querySelectorAll(':scope > .component').forEach(child => {
            children.push(extractComponentData(child));
        });
    }

    return {
        type,
        variant: compEl.querySelector('.design-variant')?.value || '',
        class: compEl.querySelector('.design-class')?.value || '',
        html_id: compEl.querySelector('.design-html-id')?.value || '',
        props,
        children,
    };
}

function duplicateComponent(compEl) {
    const data = extractComponentData(compEl);
    const clone = createComponent(data.type, data);

    // A copied section may keep its variant and classes, but an HTML id must
    // stay unique on the page.
    clone.querySelector('.design-html-id').value = '';

    compEl.after(clone);
    renumberComponents();
}

// ----------------------------
// Renumber
// ----------------------------
function renumberComponents() {
    if (!container) return;

    renumberContainer(container, '');
}

function renumberContainer(parent, prefix) {
    parent.querySelectorAll(':scope > .component').forEach((comp, i) => {

        const path = prefix === '' ? String(i) : `${prefix}-${i}`;
        comp.dataset.path = path;

        // update title
        const titleEl = comp.querySelector('.component-title');
        if (titleEl) {
            const label = titleEl.dataset.baseLabel || comp.dataset.type;
            titleEl.textContent = `${formatPath(path)} – ${label}`;
        }

        // type input
        const typeInput = comp.querySelector('.component-type');
        if (typeInput) typeInput.name = `components[${path}][type]`;

        // fields
        comp.querySelectorAll('.field-input').forEach(input => {
            const nameMatch = input.name.match(/\[([^\]]+)\]$/);
            if (!nameMatch) return;
            const propName = nameMatch[1];
            input.name = `components[${path}][props][${propName}]`;
        });

        // section design values
        comp.querySelectorAll('.component-design [data-design-key]').forEach(input => {
            input.name = `components[${path}][${input.dataset.designKey}]`;
        });

        // recursive children
        const childrenContainer = comp.querySelector('.children-container');
        if (childrenContainer && childrenContainer.children.length > 0) renumberContainer(childrenContainer, path);
    });

}

function formatPath(path) {
    // "0-1-2" → "1.2.3"
    return path
        .split('-')
        .map(n => Number(n) + 1)
        .join('.');
}

// ----------------------------
// Slug auto-generation
// ----------------------------
// Matches the server-side sanitize_slug(): strip diacritics, then keep
// lowercase letters, digits and dashes.
function slugify(value) {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim()
        .replace(/[\s_]+/g, '-')
        .replace(/[^a-z0-9-]/g, '')
        .replace(/-+/g, '-')
        .replace(/^-+|-+$/g, '');
}

const titleInput = document.getElementById('title');
const slugInput  = document.getElementById('slug');

if (titleInput && slugInput) {
    // Flag to prevent overwriting manually entered slug
    let slugTouched = slugInput.value.trim() !== '';

    // User manually edits slug
    slugInput.addEventListener('input', () => {
        slugTouched = true;
        slugInput.value = slugify(slugInput.value);
    });

    // Auto-update slug from title if not manually touched
    titleInput.addEventListener('input', () => {
        if (!slugTouched) {
            slugInput.value = slugify(titleInput.value);
        }
    });

    // Optional: if slug is empty on page load, populate from title
    if (!slugInput.value && titleInput.value) {
        slugInput.value = slugify(titleInput.value);
    }
}

// clear timedate input if draft or publish status selected
document.addEventListener('DOMContentLoaded', () => {
    const statusSelect = document.querySelector('select[name="status"]');
    const scheduledContainer = document.getElementById('scheduled-container');
    const scheduledInput = scheduledContainer?.querySelector('input[name="scheduled_at"]');

    // A translation editor hides the shared status and schedule fields.
    if (!statusSelect || !scheduledContainer || !scheduledInput) return;

    function updateScheduledVisibility() {
        if (statusSelect.value === 'scheduled') {
            scheduledContainer.style.display = '';
        } else {
            scheduledContainer.style.display = 'none';
            scheduledInput.value = ''; // clear input if hidden
        }
    }

    // Initial check on page load
    updateScheduledVisibility();

    // Update whenever the status changes
    statusSelect.addEventListener('change', updateScheduledVisibility);
});

// sorting of components 
function bindSortable(el) {
    if (!el) return;

    new Sortable(el, {
        handle: '.component-title',
        // The Add area is a child too, and must stay last: only components sort.
        draggable: '.component',
        animation: 150,
        ghostClass: 'sortable-ghost',
        onEnd: () => {
            renumberComponents();
        },
    });
}

// bind sortable on initial page load
bindSortable(container);

// ----------------------------
// Image Picker Modal Logic
// ----------------------------
const imagePickerModal = document.getElementById('image-picker-modal');
const imageGrid = document.getElementById('image-grid');
const imageSearch = document.getElementById('image-search');
let currentImageChoice = null;

// Open modal for a given input
function openImagePicker(fieldInput, trigger = null) {
    openMediaPicker((image) => {
        fieldInput.value = image.id; // save DB id
        showImagePickerPreview(fieldInput);
        notifyEditorChange(fieldInput);
    }, trigger);
}

// The rich-text toolbar uses the same dialog and inserts the picked image at
// the caret with the server-built URL, alt text and dimensions.
function openRichTextImagePicker(quill) {
    const range = quill.getSelection(true);
    const index = range ? range.index : Math.max(0, quill.getLength() - 1);

    openMediaPicker((media) => {
        if (!media.url) return;

        quill.insertEmbed(index, 'image', media.url, 'user');

        const formats = {};

        if (media.alt) formats.alt = media.alt;
        if (media.width > 0) formats.width = String(media.width);
        if (media.height > 0) formats.height = String(media.height);

        if (Object.keys(formats).length) {
            quill.formatText(index, 1, formats, 'user');
        }

        quill.setSelection(index + 1, 0, 'user');
        quill.focus();
    }, quill.root);
}

// Opened for an input field or for the rich-text toolbar; the callback decides
// what the chosen media becomes.
function openMediaPicker(onChoose, trigger = null) {
    currentImageChoice = onChoose;
    renderImageGrid(window.mediaImages || []);
    openDialog(imagePickerModal, trigger);
    imageSearch.value = '';
}

// Close modal
function closeImagePicker() {
    closeDialog(imagePickerModal);
    currentImageChoice = null;
}

// Render images in modal
function renderImageGrid(images) {
    imageGrid.innerHTML = '';

    images.forEach(img => {
        const el = document.createElement('img');
        if (img.url) el.src = img.url;
        el.alt = img.original_name;
        el.title = img.original_name;
        el.dataset.id = img.id;

        // Clickable-only would strand keyboard users, so it is also a button.
        el.tabIndex = 0;
        el.setAttribute('role', 'button');
        el.setAttribute('aria-label', img.original_name);

        const choose = () => {
            const onChoose = currentImageChoice;

            if (!onChoose) return;

            closeImagePicker();
            onChoose(img);
        };

        el.addEventListener('click', choose);
        el.addEventListener('keydown', event => {
            if (event.key !== 'Enter' && event.key !== ' ') return;

            event.preventDefault();
            choose();
        });

        imageGrid.appendChild(el);
    });
}

// Search filter
imageSearch.addEventListener('input', () => {
    const query = imageSearch.value.toLowerCase();
    const filtered = Object.values(window.mediaImages || {}).filter(img =>
        img.original_name.toLowerCase().includes(query)
    );
    renderImageGrid(filtered);
});

// Close modal
imagePickerModal.querySelector('.close-modal').addEventListener('click', closeImagePicker);

// ----------------------------
// Attach the picker to image fields that ship their own markup
// ----------------------------
// The component image template and the meta image fields render their own
// buttons, so this only wires them up and shows the current value. A gallery
// row added later re-runs it, so the binding is tracked on the input.
function attachImagePicker() {
    document.querySelectorAll('.field-input[type="text"][data-image-picker]').forEach(input => {
        if (input.dataset.imagePickerBound) return;
        input.dataset.imagePickerBound = '1';

        const wrapper = input.closest('.image-picker-wrapper');

        wrapper?.querySelector('.select-image-btn')?.addEventListener('click', (event) => openImagePicker(input, event.currentTarget));
        wrapper?.querySelector('.clear-image-btn')?.addEventListener('click', () => clearImagePicker(input));

        showImagePickerPreview(input);
    });
}

// Show the value's media in the preview, or the empty state when cleared.
// Clearing drops src entirely so the alt text is what shows.
function showImagePickerPreview(input) {
    const preview = input.closest('.image-picker-wrapper')?.querySelector('.image-preview');
    if (!preview) return;

    const media = (window.mediaImages || []).find(m => String(m.id) === String(input.value));

    if (media) {
        const url = getPreviewUrl(media);

        // A media row with no usable format has nothing to show, and an empty
        // src draws the browser's broken-image placeholder.
        if (url) {
            preview.src = url;
        } else {
            preview.removeAttribute('src');
        }

        preview.alt = media.original_name;
    } else {
        preview.removeAttribute('src');
        // No library match: name whatever the field holds (a theme filename or a
        // URL), so a filled input is not labelled "No image selected".
        preview.alt = input.value || t('media_no_image', 'No image selected');
    }
}

function clearImagePicker(input) {
    input.value = '';
    showImagePickerPreview(input);
    notifyEditorChange(input);
}

// helper to get preview URL
function getPreviewUrl(img) {
    return img?.url || '';
}

// initial attach
attachImagePicker();

// ----------------------------
// Link to content dialog
// ----------------------------
const contentLinkModal = document.getElementById('content-link-modal');
const contentLinkSearch = document.getElementById('content-link-search');
const contentLinkList = document.getElementById('content-link-list');
let currentContentLinkChoice = null;
let contentLinkRequest = 0;
let contentLinkTimer = null;

function openContentLinkPicker(quill) {
    const range = quill.getSelection(true);
    const selection = range
        ? { index: range.index, length: range.length }
        : { index: Math.max(0, quill.getLength() - 1), length: 0 };

    openContentLinkDialog((item) => {
        if (!item.url) return;

        if (selection.length > 0) {
            quill.formatText(selection.index, selection.length, 'link', item.url, 'user');
            quill.setSelection(selection.index + selection.length, 0, 'user');
        } else {
            const title = item.title || item.url;

            quill.insertText(selection.index, title, { link: item.url }, 'user');
            quill.setSelection(selection.index + title.length, 0, 'user');
        }

        quill.focus();
    }, quill.root);
}

function openContentLinkDialog(onChoose, trigger = null) {
    if (!contentLinkModal || !contentLinkSearch || !contentLinkList) return;

    currentContentLinkChoice = onChoose;
    contentLinkSearch.value = '';
    openDialog(contentLinkModal, trigger);
    contentLinkSearch.focus();
    loadContentLinks('');
}

function closeContentLinkDialog() {
    window.clearTimeout(contentLinkTimer);
    contentLinkRequest++;
    currentContentLinkChoice = null;
    closeDialog(contentLinkModal);
}

function contentLinkMessage(text, className = 'text-muted') {
    const message = document.createElement('p');
    message.className = className;
    message.textContent = text;

    return message;
}

function renderContentLinkList(items) {
    contentLinkList.replaceChildren();

    if (!items.length) {
        contentLinkList.appendChild(contentLinkMessage(t('editor_link_empty', 'No content matches your search.')));
        return;
    }

    items.forEach(item => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'content-link-item';

        const title = document.createElement('span');
        title.className = 'content-link-item-title';
        title.textContent = item.title || item.url || '';

        const meta = document.createElement('span');
        meta.className = 'content-link-item-meta';
        meta.textContent = [item.type_label || item.type, item.url].filter(Boolean).join(' · ');

        button.append(title, meta);
        button.addEventListener('click', () => {
            const onChoose = currentContentLinkChoice;

            if (!onChoose) return;

            closeContentLinkDialog();
            onChoose(item);
        });

        contentLinkList.appendChild(button);
    });
}

function loadContentLinks(query) {
    if (!contentLinkModal || !contentLinkList || !contentLinkModal.dataset.searchUrl) return;

    const request = ++contentLinkRequest;
    const url = new URL(contentLinkModal.dataset.searchUrl, window.location.href);

    if (contentLinkModal.dataset.locale) {
        url.searchParams.set('locale', contentLinkModal.dataset.locale);
    }

    if (query !== '') {
        url.searchParams.set('q', query);
    }

    contentLinkList.replaceChildren(contentLinkMessage(t('editor_link_loading', 'Loading content…')));

    fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    })
        .then(response => {
            if (!response.ok) throw new Error('content link search failed');
            return response.json();
        })
        .then(data => {
            if (request !== contentLinkRequest) return;
            renderContentLinkList(Array.isArray(data.items) ? data.items : []);
        })
        .catch(() => {
            if (request !== contentLinkRequest) return;
            contentLinkList.replaceChildren(contentLinkMessage(
                t('editor_link_error', 'Could not load content.'),
                'field-error'
            ));
        });
}

if (contentLinkModal) {
    contentLinkModal.querySelector('.close-modal')?.addEventListener('click', closeContentLinkDialog);

    contentLinkSearch?.addEventListener('input', () => {
        window.clearTimeout(contentLinkTimer);
        contentLinkTimer = window.setTimeout(() => loadContentLinks(contentLinkSearch.value.trim()), 200);
    });
}

// ----------------------------
// Icon picker
// ----------------------------
// The browser's tiles carry the inline SVG, so the glyph is copied rather than
// fetched, and the field beside it names the icon the editor chose.
const iconPickerModal = document.getElementById('icon-picker');
let currentIconField = null;

if (iconPickerModal) {
    iconPickerModal.querySelectorAll('[data-icon]').forEach(tile => {
        tile.addEventListener('click', () => chooseIcon(tile.dataset.icon));
    });

    iconPickerModal.querySelectorAll('.close-modal').forEach(button => {
        button.addEventListener('click', () => closeDialog(iconPickerModal));
    });

    iconPickerModal.addEventListener('click', event => {
        if (event.target === iconPickerModal) closeDialog(iconPickerModal);
    });
}

function openIconPicker(fieldInput, trigger = null) {
    currentIconField = fieldInput;
    openDialog(iconPickerModal, trigger);
}

function chooseIcon(name) {
    if (!currentIconField) return;

    currentIconField.value = name;
    showIconPreview(currentIconField);
    notifyEditorChange(currentIconField);
    closeDialog(iconPickerModal);
    currentIconField = null;
}

function clearIconPicker(input) {
    input.value = '';
    showIconPreview(input);
    notifyEditorChange(input);
}

// Paint the stored icon, or say so when there is none. A name the theme does not
// ship (content written for another icon set, or a file the theme dropped) shows
// its name rather than nothing, so it can be corrected.
function showIconPreview(input) {
    const wrapper = input.closest('.icon-picker-wrapper');
    if (!wrapper) return;

    const name = input.value || '';

    wrapper.querySelector('.icon-preview').innerHTML = iconGlyphs[name] || '';
    wrapper.querySelector('.icon-name').textContent = name || t('editor_no_icon', 'No icon');
}

// ----------------------------
// Repeatable gallery meta fields
// ----------------------------
// The rows live in the page markup (they carry the field name), so removing
// one and binding its picker is all this needs to do. Removing every row still
// sends the empty sentinel the markup renders, which clears the field.
function attachGalleryFields() {
    document.querySelectorAll('.add-gallery-image').forEach(btn => {
        if (btn.dataset.galleryBound) return;
        btn.dataset.galleryBound = '1';

        btn.addEventListener('click', () => {
            const rows = document.getElementById(btn.dataset.gallery);
            const template = document.getElementById('gallery-row-template');

            if (!rows || !template) return;

            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelector('input[data-image-picker]').name = rows.dataset.galleryName || '';

            rows.appendChild(row);
            attachImagePicker();
        });
    });
}

document.addEventListener('click', event => {
    const remove = event.target.closest('.remove-gallery-image');

    if (remove) remove.closest('.gallery-row')?.remove();
});

attachGalleryFields();

// ----------------------------
// Autosave and unsaved-changes warning
// ----------------------------
document.addEventListener('DOMContentLoaded', () => {
    const editorForm = document.getElementById('save');

    // An autosave is a version of an existing item; there is nothing to attach
    // one to until the first real save has created the item.
    if (!editorForm || !editorForm.querySelector('input[name="id"]')) return;

    const autosaveEnabled = editorForm.dataset.autosave !== 'off';

    // Compare the whole form with its state on load, so adding, removing or
    // reordering components counts as unsaved work just like typing does.
    const serialize = () => new URLSearchParams(new FormData(editorForm)).toString();
    const initialState = serialize();
    const isDirty = () => serialize() !== initialState;

    let submitting = false;

    // Saving navigates away on purpose; anything else with unsaved edits warns.
    editorForm.addEventListener('submit', () => { submitting = true; });

    window.addEventListener('beforeunload', event => {
        if (submitting || !isDirty()) return;

        event.preventDefault();
        event.returnValue = '';
    });

    async function autosave() {
        if (!autosaveEnabled || submitting || !isDirty()) return;

        const body = new FormData(editorForm);
        body.set('autosave', '1');

        try {
            await fetch(editorForm.action, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
        } catch (error) {
            // A failed autosave must never interrupt editing.
        }
    }

    if (autosaveEnabled) {
        window.setInterval(autosave, 60000);
    }
});

// ----------------------------
// SEO preview
// ----------------------------
/* The search snippet and the social card follow the fields as they are typed.
   The fallbacks the form cannot show — the site title, the site description and
   the default social image — arrive as data attributes already resolved by
   seo_metadata(); the title chain below mirrors that function's rule. */
const seoPreview = document.querySelector('[data-seo-preview]');

if (seoPreview) {
    const seoField = name => document.getElementById('seo-' + name);
    const pageTitleField = document.getElementById('title');
    const slugField = document.getElementById('slug');

    const fieldValue = el => (el && el.value ? el.value : '').trim();

    const setText = (selector, value) => {
        const el = seoPreview.querySelector(selector);
        if (el) el.textContent = value;
    };

    // The URL a search result shows: the canonical override when there is one,
    // else the address this item is about to have. Shown without the scheme,
    // the way a search result prints it.
    function previewUrl() {
        const canonical = fieldValue(seoField('canonical'));
        const origin = seoPreview.dataset.siteUrl || '';
        const path = (seoPreview.dataset.urlBase || '/') + fieldValue(slugField);

        return (canonical || origin + path).replace(/^https?:\/\//, '');
    }

    function syncPreviewImage() {
        const wrap = seoPreview.querySelector('[data-preview-image]');
        if (!wrap) return;

        const picked = seoField('og_image')
            ?.closest('.image-picker-wrapper')
            ?.querySelector('.image-preview')
            ?.getAttribute('src');

        const src = picked || seoPreview.dataset.defaultImage || '';
        const shown = wrap.querySelector('img');

        if (src !== '') {
            if (shown) {
                shown.src = src;
            } else {
                wrap.replaceChildren(Object.assign(document.createElement('img'), { src, alt: '' }));
            }

            return;
        }

        if (shown) {
            const empty = document.createElement('span');
            empty.className = 'seo-card-image-empty';
            empty.textContent = seoPreview.dataset.noImage || '';

            wrap.replaceChildren(empty);
        }
    }

    function syncSeoPreview() {
        const siteTitle = seoPreview.dataset.siteTitle || '';
        const suffix = seoPreview.dataset.titleSuffix || '';
        const title = fieldValue(pageTitleField);

        let fallbackTitle = siteTitle;

        if (suffix !== '') {
            fallbackTitle = title !== '' ? `${title} ${suffix}` : suffix;
        } else if (title !== '' && seoPreview.dataset.home !== '1') {
            fallbackTitle = `${title} - ${siteTitle}`;
        }

        const seoTitle = fieldValue(seoField('seo_title')) || fallbackTitle;
        const description = fieldValue(seoField('description')) || seoPreview.dataset.defaultDescription || '';
        const url = previewUrl();

        setText('[data-preview-url]', url);
        setText('[data-preview-title]', seoTitle);
        setText('[data-preview-description]', description);
        setText('[data-preview-card-title]', fieldValue(seoField('og_title')) || seoTitle);
        setText('[data-preview-card-description]', fieldValue(seoField('og_description')) || description);
        setText('[data-preview-domain]', url.split('/')[0]);

        syncPreviewImage();
    }

    [pageTitleField, slugField, seoField('seo_title'), seoField('description'), seoField('canonical'), seoField('og_title'), seoField('og_description')]
        .forEach(field => field && field.addEventListener('input', syncSeoPreview));

    // The media picker writes the field itself, so its choice is read after the
    // fact instead of from an event on the field.
    document.getElementById('image-grid')?.addEventListener('click', () => setTimeout(syncSeoPreview, 0));

    seoField('og_image')
        ?.closest('.image-picker-wrapper')
        ?.querySelectorAll('.clear-image-btn')
        .forEach(button => button.addEventListener('click', () => setTimeout(syncSeoPreview, 0)));

    syncSeoPreview();
}

// ----------------------------
// Canvas API
// ----------------------------
// The canvas and the section list are separate modules. They get a narrow API
// rather than reaching into this module's top-level functions.
let selectedSectionPath = null;

function sectionCard(path) {
    if (!container) return null;

    return Array.from(container.querySelectorAll(':scope > .component'))
        .find(card => card.dataset.path === path) || null;
}

function selectSection(path) {
    const card = sectionCard(path);

    if (!card) return;

    selectedSectionPath = path;

    container.querySelectorAll(':scope > .component').forEach(candidate => {
        candidate.classList.toggle('is-selected', candidate === card);
    });

    window.cmsEditorPanels?.show('section');
    window.cmsEditorPanels?.setSectionView?.('content');
    card.querySelector('details')?.setAttribute('open', '');
    document.querySelector('.editor-panel')?.scrollTo({ top: 0 });
    document.dispatchEvent(new CustomEvent('cms-editor:selected', { detail: { path } }));
}

function announceChange() {
    document.dispatchEvent(new CustomEvent('cms-editor:changed'));
}

// A card can disappear while it is selected (canvas remove, delete button).
// Keep the section panel pointing at a card that still exists.
function reconcileSelection() {
    if (!container || !selectedSectionPath) return;

    if (container.querySelector(':scope > .component.is-selected')) return;

    const first = container.querySelector(':scope > .component');

    if (first) {
        selectSection(first.dataset.path);
        return;
    }

    selectedSectionPath = null;
    window.cmsEditorPanels?.show('sections');
}

window.cmsEditor = {
    mode: container ? 'components' : 'rich-text',

    selected: () => selectedSectionPath,

    select: selectSection,

    move(path, delta) {
        const card = sectionCard(path);
        if (!card) return;

        const siblings = Array.from(container.querySelectorAll(':scope > .component'));
        const index = siblings.indexOf(card);
        const target = siblings[index + delta];

        if (!target) return;

        if (delta < 0) {
            target.before(card);
        } else {
            target.after(card);
        }

        renumberComponents();
        selectSection(card.dataset.path);
        announceChange();
    },

    // Insert before the card currently at `insertBefore` (or at the end when
    // that index is past the list). The index is measured in the list as it is
    // before the card moves, which is what both drop targets calculate.
    moveTo(path, insertBefore) {
        const card = sectionCard(path);
        if (!card) return;

        const cards = Array.from(container.querySelectorAll(':scope > .component'));
        let target = Number(insertBefore);

        if (!Number.isInteger(target) || target < 0) target = cards.length;
        if (target > cards.length) target = cards.length;

        const reference = cards[target] || null;

        if (reference === card) return;

        if (reference) {
            reference.before(card);
        } else {
            container.appendChild(card);
        }

        renumberComponents();
        selectSection(card.dataset.path);
        announceChange();
    },

    duplicate(path) {
        const card = sectionCard(path);
        if (!card) return;

        duplicateComponent(card);

        const copy = card.nextElementSibling;

        if (copy?.classList.contains('component')) {
            selectSection(copy.dataset.path);
        }

        announceChange();
    },

    remove(path) {
        const card = sectionCard(path);
        if (!card) return;

        // Reuses the component card's own confirmation flow.
        card.querySelector('.remove-btn')?.click();
    },

    add(type, afterPath = selectedSectionPath) {
        const node = createComponent(type);

        if (!node || node.nodeType !== 1) return;

        const reference = afterPath ? sectionCard(afterPath) : null;

        if (reference) {
            reference.after(node);
        } else {
            appendComponent(node);
        }

        renumberComponents();
        bootstrapQuillEditors(node);
        selectSection(node.dataset.path);
        announceChange();
    },

    renumber() {
        renumberComponents();
        announceChange();
    },

    refresh: announceChange,
};

if (container) {
    new MutationObserver(() => {
        reconcileSelection();
        announceChange();
    }).observe(container, { childList: true });
}
