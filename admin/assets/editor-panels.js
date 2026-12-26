/*
 * Editor sidebar panels.
 *
 * The form is rendered once by PHP. This module moves each `data-editor-group`
 * fieldset into its panel before content-editor.js builds the component cards,
 * so the fields keep their names, listeners and order while the sidebar shows
 * one panel at a time.
 */

const root = document.querySelector('[data-editor-root]');

if (root) {
    const panels = Array.from(root.querySelectorAll('[data-editor-panel]'));
    const navButtons = Array.from(root.querySelectorAll('[data-editor-panel-target]'));
    const mode = root.dataset.editorMode || 'components';

    let currentPanel = null;

    const show = (name) => {
        const panel = panels.find((candidate) => candidate.dataset.editorPanel === name);

        if (!panel) return;

        panels.forEach((candidate) => {
            candidate.hidden = candidate !== panel;
        });

        navButtons.forEach((button) => {
            const active = button.dataset.editorPanelTarget === name;
            button.classList.toggle('is-active', active);

            if (active) {
                button.setAttribute('aria-current', 'page');
            } else {
                button.removeAttribute('aria-current');
            }
        });

        currentPanel = name;

        document.querySelector('.editor-panel')?.scrollTo({ top: 0 });

        if (name === 'section') {
            const selected = root.querySelector('#components-container > .component.is-selected');
            const heading = root.querySelector('[data-editor-section-heading]');

            selected?.querySelector('details')?.setAttribute('open', '');
            if (heading) heading.textContent = selected?.querySelector('.component-title')?.dataset.baseLabel || selected?.querySelector('.component-title')?.textContent?.trim() || '';
        }
    };

    const sectionPanel = panels.find((candidate) => candidate.dataset.editorPanel === 'section');
    const sectionTabs = Array.from(root.querySelectorAll('[data-editor-section-view]'));

    const setSectionView = (view) => {
        if (!sectionPanel) return;

        sectionPanel.dataset.sectionView = view;

        sectionTabs.forEach((button) => {
            const active = button.dataset.editorSectionView === view;

            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    };

    sectionTabs.forEach((button) => {
        button.addEventListener('click', () => setSectionView(button.dataset.editorSectionView));
    });

    // The sidebar becomes a drawer below 900px. Keep the focus on something
    // visible when it opens or closes.
    const drawerToggle = root.querySelector('[data-editor-drawer-toggle]');
    const drawerBackdrop = root.querySelector('.editor-drawer-backdrop');
    const drawerClosers = Array.from(root.querySelectorAll('[data-editor-drawer-close]'));

    const setDrawer = (open, returnFocus = false) => {
        root.classList.toggle('is-drawer-open', open);
        drawerToggle?.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (drawerBackdrop) drawerBackdrop.hidden = !open;

        if (open) {
            window.requestAnimationFrame(() => root.querySelector('[data-editor-drawer-close]')?.focus());
        } else if (returnFocus) {
            drawerToggle?.focus();
        }
    };

    drawerToggle?.addEventListener('click', () => setDrawer(true));
    drawerClosers.forEach((button) => button.addEventListener('click', () => setDrawer(false, true)));

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !root.classList.contains('is-drawer-open')) return;
        if (event.defaultPrevented) return;
        if (document.querySelector('.modal-backdrop:not([hidden])')) return;

        event.preventDefault();
        setDrawer(false, true);
    });

    window.addEventListener('resize', () => {
        if (window.innerWidth > 900) setDrawer(false);
    });

    window.cmsEditorPanels = {
        show,
        current: () => currentPanel,
        setSectionView,
    };

    navButtons.forEach((button) => {
        button.addEventListener('click', () => show(button.dataset.editorPanelTarget));
    });

    // The server-rendered groups become the panel bodies. Remove the now-empty
    // two-column wrapper once its children have moved.
    const groups = Array.from(root.querySelectorAll('[data-editor-group]'))
        .sort((a, b) => Number(a.dataset.editorOrder || 0) - Number(b.dataset.editorOrder || 0));

    groups.forEach((group) => {
        const panel = panels.find((candidate) => candidate.dataset.editorPanel === group.dataset.editorGroup);

        if (panel) {
            panel.appendChild(group);
        }
    });

    root.querySelector('.editor-columns')?.remove();

    // Move each panel's back link to the end of its content so the visual
    // order and the tab order both finish at the back action.
    panels.forEach((panel) => {
        const back = Array.from(panel.children).find((child) => child.classList.contains('editor-section-back'));

        if (back) panel.append(back);
    });

    show(mode === 'rich-text' ? 'content' : 'menu');

    // Add-section dialog. A card only selects; the footer button inserts.
    const picker = document.getElementById('component-picker');

    if (picker) {
        const pickerSearch = picker.querySelector('[data-section-picker-search]');
        const pickerCards = Array.from(picker.querySelectorAll('[data-section-picker-card]'));
        const pickerAdd = picker.querySelector('[data-section-picker-add]');
        const pickerPlacement = picker.querySelector('[data-section-picker-placement]');
        const pickerEmpty = picker.querySelector('[data-section-picker-empty]');
        let pickerType = null;

        const pickerSelectedLabel = () => {
            const path = window.cmsEditor?.selected?.();

            if (!path) return '';

            const card = document.querySelector(`#components-container > .component[data-path="${path}"]`);

            return card?.querySelector('.component-title')?.textContent?.trim() || '';
        };

        const pickerPlacementText = () => {
            const label = pickerSelectedLabel();

            return label === ''
                ? picker.dataset.placementEnd
                : picker.dataset.placementAfter.replace('{section}', label);
        };

        const clearPickerSelection = () => {
            pickerType = null;
            pickerAdd.disabled = true;

            pickerCards.forEach((card) => {
                card.classList.remove('is-selected');
                card.setAttribute('aria-pressed', 'false');
            });
        };

        const filterPicker = () => {
            const query = (pickerSearch?.value || '').trim().toLowerCase();
            let shown = 0;

            pickerCards.forEach((card) => {
                const matches = query === '' || card.textContent.toLowerCase().includes(query);
                card.hidden = !matches;
                if (matches) shown++;
            });

            if (pickerEmpty) pickerEmpty.hidden = shown > 0;
        };

        const openPicker = (trigger) => {
            clearPickerSelection();
            if (pickerSearch) pickerSearch.value = '';
            filterPicker();
            if (pickerPlacement) pickerPlacement.textContent = pickerPlacementText();

            openDialog(picker, trigger);
            window.requestAnimationFrame(() => pickerSearch?.focus());
        };

        root.querySelectorAll('[data-section-picker-open]').forEach((button) => {
            button.addEventListener('click', () => openPicker(button));
        });

        pickerCards.forEach((card) => {
            card.addEventListener('click', () => {
                pickerType = card.dataset.editorAddComponent;

                pickerCards.forEach((candidate) => {
                    const selected = candidate === card;
                    candidate.classList.toggle('is-selected', selected);
                    candidate.setAttribute('aria-pressed', selected ? 'true' : 'false');
                });

                pickerAdd.disabled = false;
            });
        });

        pickerSearch?.addEventListener('input', filterPicker);

        picker.querySelectorAll('[data-section-picker-cancel]').forEach((button) => {
            button.addEventListener('click', () => closeDialog(picker));
        });

        picker.addEventListener('click', (event) => {
            if (event.target === picker) closeDialog(picker);
        });

        pickerAdd?.addEventListener('click', () => {
            if (pickerType === null) return;

            const after = window.cmsEditor?.selected?.() || null;
            window.cmsEditor?.add(pickerType, after);
            closeDialog(picker);

            const back = document.querySelector('[data-editor-panel="section"] [data-editor-panel-target="sections"]');
            back?.focus();
        });
    }

    // The ordered section list mirrors the top-level cards. It is rebuilt when
    // the editor adds, removes, duplicates or renumbers one.
    const container = document.getElementById('components-container');
    const list = root.querySelector('[data-editor-section-list]');
    const empty = root.querySelector('[data-editor-section-empty]');

    const topCards = () => container
        ? Array.from(container.querySelectorAll(':scope > .component'))
        : [];

    const renderList = () => {
        if (!list) return;

        const cards = topCards();
        list.innerHTML = '';

        cards.forEach((card) => {
            const path = card.dataset.path || '';
            const label = card.querySelector('.component-title')?.textContent?.trim()
                || card.dataset.type
                || '';
            const button = document.createElement('button');

            button.type = 'button';
            button.className = 'editor-section-row';
            button.dataset.sectionPath = path;
            button.draggable = true;
            button.classList.toggle('is-active', window.cmsEditor?.selected?.() === path);

            const handle = document.createElement('span');
            handle.className = 'editor-drag-handle';
            handle.textContent = '⋮⋮';
            handle.setAttribute('aria-hidden', 'true');

            const text = document.createElement('span');
            text.className = 'editor-section-label';
            text.textContent = label;

            const chevron = document.createElement('span');
            chevron.className = 'editor-menu-chevron';
            chevron.setAttribute('aria-hidden', 'true');
            chevron.textContent = '›';

            button.append(handle, text, chevron);

            button.addEventListener('click', () => {
                window.cmsEditor?.select(path);
            });

            button.addEventListener('dragstart', (event) => {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('application/x-cms-section', path);
                event.dataTransfer.setData('text/plain', path);
                button.classList.add('is-dragging');
            });

            const clearDrop = () => {
                list.querySelectorAll('.is-drop-before, .is-drop-after').forEach((row) => {
                    row.classList.remove('is-drop-before', 'is-drop-after');
                });
            };

            button.addEventListener('dragend', () => {
                button.classList.remove('is-dragging');
                clearDrop();
            });

            button.addEventListener('dragover', (event) => {
                if (!Array.from(event.dataTransfer?.types || []).includes('application/x-cms-section')) {
                    return;
                }

                event.preventDefault();

                const rect = button.getBoundingClientRect();
                const after = event.clientY > rect.top + rect.height / 2;

                button.classList.toggle('is-drop-before', !after);
                button.classList.toggle('is-drop-after', after);
            });

            button.addEventListener('dragleave', () => {
                button.classList.remove('is-drop-before', 'is-drop-after');
            });

            button.addEventListener('drop', (event) => {
                event.preventDefault();

                const from = event.dataTransfer?.getData('application/x-cms-section') || '';
                const rect = button.getBoundingClientRect();
                const after = event.clientY > rect.top + rect.height / 2;
                const index = Array.from(list.children).indexOf(button);
                const target = index + (after ? 1 : 0);

                clearDrop();
                window.cmsEditor?.moveTo(from, target);
            });

            list.appendChild(button);
        });

        if (empty) {
            empty.hidden = cards.length > 0;
        }
    };

    if (container) {
        new MutationObserver(renderList).observe(container, { childList: true });
        renderList();
    }

    document.addEventListener('cms-editor:selected', (event) => {
        list?.querySelectorAll('.editor-section-row').forEach((button) => {
            button.classList.toggle('is-active', button.dataset.sectionPath === event.detail?.path);
        });

        const heading = root.querySelector('[data-editor-section-heading]');
        const selected = root.querySelector('#components-container > .component.is-selected');

        if (heading && currentPanel === 'section') {
            heading.textContent = selected?.querySelector('.component-title')?.dataset.baseLabel || selected?.querySelector('.component-title')?.textContent?.trim() || '';
        }
    });

    document.addEventListener('cms-editor:changed', renderList);

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || currentPanel !== 'section') return;
        if (event.defaultPrevented) return;
        if (document.querySelector('.modal-backdrop:not([hidden])')) return;

        show('sections');
    });
}
