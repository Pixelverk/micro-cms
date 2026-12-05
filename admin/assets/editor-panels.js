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

            selected?.querySelector('details')?.setAttribute('open', '');
        }
    };

    const sectionPanel = panels.find((candidate) => candidate.dataset.editorPanel === 'section');
    const sectionTabs = Array.from(root.querySelectorAll('[data-editor-section-view]'));

    const setSectionView = (view) => {
        if (!sectionPanel) return;

        sectionPanel.dataset.sectionView = view;

        sectionTabs.forEach((button) => {
            button.classList.toggle('is-active', button.dataset.editorSectionView === view);
        });
    };

    sectionTabs.forEach((button) => {
        button.addEventListener('click', () => setSectionView(button.dataset.editorSectionView));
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

    show(mode === 'rich-text' ? 'content' : 'page');

    // Add-section tiles.
    root.querySelectorAll('[data-editor-add-component]').forEach((tile) => {
        tile.addEventListener('click', () => {
            window.cmsEditor?.add(
                tile.dataset.editorAddComponent,
                window.cmsEditor?.selected?.() || null
            );
        });
    });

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

            button.append(handle, text);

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
    });

    document.addEventListener('cms-editor:changed', renderList);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && currentPanel === 'section') {
            show('sections');
        }
    });
}
