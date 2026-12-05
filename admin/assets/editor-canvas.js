/*
 * Content editor canvas.
 *
 * The form in the sidebar is the source of truth. Each debounced change is
 * posted to the preview endpoint, which renders the same page save would write
 * without writing it. The response is loaded into a same-origin iframe, so the
 * editor sees the real theme at the chosen device width.
 */

const root = document.querySelector('[data-editor-root]');

if (root) {
    const form = document.getElementById('save');
    const frame = root.querySelector('[data-editor-frame]');
    const viewport = root.querySelector('[data-editor-viewport]');
    const status = root.querySelector('[data-editor-preview-status]');
    const saveState = root.querySelector('[data-editor-save-state]');

    if (form && frame && viewport) {
        const LABELS = {
            loading: root.dataset.previewLoading || 'Loading preview…',
            updating: root.dataset.previewUpdating || 'Updating preview…',
            ready: root.dataset.previewReady || 'Preview updated',
            failed: root.dataset.previewFailed || 'Preview unavailable — save and reload',
            saved: root.dataset.saveStateSaved || 'All changes saved',
            dirty: root.dataset.saveStateDirty || 'Unsaved changes',
        };

        const WIDTHS = { desktop: 1120, tablet: 768, mobile: 390 };

        let device = 'desktop';
        let scaleMode = 'auto';
        let refreshTimer = null;
        let controller = null;
        let generation = 0;
        let savedScroll = 0;
        let pendingScrollPath = null;

        const setStatus = (text, className = '') => {
            if (!status) return;

            status.textContent = text;
            status.classList.toggle('is-error', className === 'is-error');
            status.classList.toggle('is-ready', className === 'is-ready');
        };

        const setSaveState = (text, dirty) => {
            if (!saveState) return;

            saveState.textContent = text;
            saveState.classList.toggle('is-dirty', dirty);
        };

        const layout = () => {
            const availableWidth = viewport.clientWidth;
            const availableHeight = viewport.clientHeight;

            if (availableWidth <= 0 || availableHeight <= 0) return;

            const targetWidth = WIDTHS[device] || WIDTHS.desktop;
            const scale = scaleMode === 'auto'
                ? availableWidth / targetWidth
                : Math.max(0.1, Number(scaleMode) / 100);

            frame.style.width = `${targetWidth}px`;
            frame.style.height = `${availableHeight / scale}px`;
            frame.style.transform = `scale(${scale})`;
            frame.style.transformOrigin = 'top left';
            frame.style.marginLeft = `${Math.max(0, (availableWidth - targetWidth * scale) / 2)}px`;

            viewport.dataset.previewDevice = device;
            viewport.dataset.canvasScale = scaleMode;
        };

        const t = (key, fallback) => window.adminTranslations?.[key] || fallback;
        const mode = root.dataset.editorMode || 'components';
        const sectionElements = (doc) => Array.from(doc?.querySelectorAll('[data-component-path]') || []);
        const sectionByPath = (doc, path) => sectionElements(doc)
            .find((element) => element.dataset.componentPath === String(path)) || null;
        const sectionRail = () => root.querySelector('[data-editor-rail]');

        const applySelection = () => {
            const doc = frame.contentDocument;
            const path = window.cmsEditor?.selected?.();

            sectionElements(doc).forEach((element) => {
                if (path && element.dataset.componentPath === String(path)) {
                    element.setAttribute('data-editor-selected', '');
                } else {
                    element.removeAttribute('data-editor-selected');
                }
            });
        };

        const ensureSelection = (doc) => {
            if (mode !== 'components') return;

            const editor = window.cmsEditor;
            const selected = editor?.selected?.();

            if (!selected || sectionByPath(doc, selected)) return;

            const first = sectionElements(doc)[0];

            if (first) {
                editor?.select?.(first.dataset.componentPath);
            } else {
                window.cmsEditorPanels?.show('sections');
            }
        };

        const scrollToSection = (path) => {
            const doc = frame.contentDocument;
            const section = sectionByPath(doc, path);

            if (!doc || !section) return;

            const top = section.getBoundingClientRect().top + (doc.defaultView?.scrollY ?? 0);

            doc.defaultView?.scrollTo({
                top,
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
            });
        };

        const updateRailActive = () => {
            const rail = sectionRail();
            const doc = frame.contentDocument;

            if (!rail || !doc) return;

            let active = null;
            let first = null;

            sectionElements(doc).forEach((section) => {
                const dot = Array.from(rail.querySelectorAll('[data-section-path]'))
                    .find((candidate) => candidate.dataset.sectionPath === section.dataset.componentPath);

                if (!dot) return;

                first ??= dot;

                if (section.getBoundingClientRect().top <= 96) {
                    active = dot;
                }
            });

            const root = doc.documentElement;

            if (root.scrollHeight > root.clientHeight + 2
                && root.scrollTop + root.clientHeight >= root.scrollHeight - 2) {
                const dots = rail.querySelectorAll('[data-section-path]');
                active = dots[dots.length - 1] || active;
            }

            active ??= first;

            rail.querySelectorAll('[data-section-path]').forEach((dot) => {
                const isActive = dot === active;

                dot.classList.toggle('is-active', isActive);

                if (isActive) {
                    dot.setAttribute('aria-current', 'true');
                } else {
                    dot.removeAttribute('aria-current');
                }
            });
        };

        const buildRail = () => {
            const canvas = root.querySelector('.editor-canvas');
            if (!canvas) return;

            let rail = sectionRail();

            if (mode !== 'components') {
                rail?.remove();
                return;
            }

            const sections = sectionElements(frame.contentDocument);

            if (!sections.length) {
                rail?.remove();
                return;
            }

            if (!rail) {
                rail = document.createElement('nav');
                rail.className = 'editor-section-rail';
                rail.dataset.editorRail = '';
                rail.setAttribute('aria-label', t('editor_section_rail', 'Jump to section'));
                canvas.append(rail);
            }

            rail.innerHTML = '';

            sections.forEach((section) => {
                const label = section.dataset.componentLabel || t('editor_panel_sections', 'Section');
                const dot = document.createElement('button');

                dot.type = 'button';
                dot.className = 'editor-rail-dot';
                dot.dataset.sectionPath = section.dataset.componentPath || '';
                dot.title = label;
                dot.setAttribute('aria-label', label);
                dot.addEventListener('click', () => scrollToSection(dot.dataset.sectionPath));

                rail.append(dot);
            });

            updateRailActive();
        };

        let draggingPath = null;

        const dropLine = (doc) => {
            let line = doc.querySelector('.cms-editor-drop-line');

            if (!line) {
                line = doc.createElement('div');
                line.className = 'cms-editor-drop-line';
                line.hidden = true;
                doc.body.append(line);
            }

            return line;
        };

        const hideDropLine = (doc) => {
            const line = doc.querySelector('.cms-editor-drop-line');

            if (line) line.hidden = true;
        };

        const dropIndex = (doc, clientY) => {
            const sections = sectionElements(doc);
            let index = sections.length;
            let y = null;

            sections.forEach((section, candidate) => {
                if (index !== sections.length) return;

                const rect = section.getBoundingClientRect();

                if (clientY < rect.top + rect.height / 2) {
                    index = candidate;
                    y = Math.max(0, rect.top);
                }
            });

            if (y === null && sections.length > 0) {
                y = Math.max(0, sections[sections.length - 1].getBoundingClientRect().bottom);
            }

            if (y !== null) {
                const line = dropLine(doc);
                line.style.top = `${y}px`;
                line.hidden = false;
            }

            return index;
        };

        const autoScroll = (doc, clientY) => {
            const win = doc.defaultView;
            if (!win) return;

            const edge = 64;

            if (clientY < edge) {
                win.scrollBy(0, -18);
            } else if (clientY > win.innerHeight - edge) {
                win.scrollBy(0, 18);
            }
        };

        const endDrag = (doc, section) => {
            section?.classList.remove('is-dragging');
            draggingPath = null;
            hideDropLine(doc);
        };

        const injectTools = (doc) => {
            if (mode !== 'components') return;

            sectionElements(doc).forEach((section) => {
                if (section.querySelector(':scope > .cms-editor-tools')) return;

                const path = section.dataset.componentPath || '';
                const tools = doc.createElement('div');
                tools.className = 'cms-editor-tools';

                const handle = doc.createElement('button');
                handle.type = 'button';
                handle.className = 'cms-editor-tool cms-editor-drag';
                handle.textContent = '⋮⋮';
                handle.draggable = true;
                handle.title = t('editor_drag_section', 'Drag to reorder');
                handle.setAttribute('aria-label', t('editor_drag_section', 'Drag to reorder'));
                handle.addEventListener('dragstart', (event) => {
                    event.stopPropagation();
                    draggingPath = path;
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('application/x-cms-section', path);
                    event.dataTransfer.setData('text/plain', path);
                    section.classList.add('is-dragging');
                });
                handle.addEventListener('dragend', () => endDrag(doc, section));
                tools.append(handle);

                const make = (glyph, label, action) => {
                    const button = doc.createElement('button');

                    button.type = 'button';
                    button.className = 'cms-editor-tool';
                    button.textContent = glyph;
                    button.title = label;
                    button.setAttribute('aria-label', label);
                    button.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();

                        if (action === 'select') window.cmsEditor?.select(path);
                        if (action === 'up') window.cmsEditor?.move(path, -1);
                        if (action === 'down') window.cmsEditor?.move(path, 1);
                        if (action === 'duplicate') window.cmsEditor?.duplicate(path);
                        if (action === 'remove') window.cmsEditor?.remove(path);
                    });

                    tools.append(button);
                };

                make('✎', t('common_edit', 'Edit'), 'select');
                make('↑', t('editor_move_up', 'Move up'), 'up');
                make('↓', t('editor_move_down', 'Move down'), 'down');
                make('⧉', t('editor_duplicate', 'Duplicate'), 'duplicate');
                make('×', t('common_remove', 'Remove'), 'remove');

                section.append(tools);
            });
        };

        const bindFrame = (doc) => {
            if (!doc || doc.documentElement.dataset.cmsEditorBound === '1') return;

            doc.documentElement.dataset.cmsEditorBound = '1';

            doc.addEventListener('click', (event) => {
                if (event.target.closest('.cms-editor-tools')) return;

                const section = event.target.closest('[data-component-path]');

                if (!section) return;

                event.preventDefault();

                if (mode === 'rich-text') {
                    window.cmsEditorPanels?.show('content');
                    return;
                }

                window.cmsEditor?.select(section.dataset.componentPath);
            }, true);

            if (mode === 'components') {
                const isInternalDrag = (event) => draggingPath !== null
                    || Array.from(event.dataTransfer?.types || []).includes('application/x-cms-section');

                doc.addEventListener('dragover', (event) => {
                    if (!isInternalDrag(event)) return;

                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';
                    dropIndex(doc, event.clientY);
                    autoScroll(doc, event.clientY);
                });

                doc.addEventListener('dragleave', (event) => {
                    if (event.relatedTarget === null) {
                        hideDropLine(doc);
                    }
                });

                doc.addEventListener('drop', (event) => {
                    if (!isInternalDrag(event)) return;

                    event.preventDefault();

                    const path = draggingPath
                        || event.dataTransfer?.getData('application/x-cms-section')
                        || '';
                    const index = dropIndex(doc, event.clientY);

                    hideDropLine(doc);
                    draggingPath = null;
                    doc.querySelectorAll('.is-dragging').forEach((section) => section.classList.remove('is-dragging'));

                    if (path !== '') {
                        window.cmsEditor?.moveTo(path, index);
                    }
                });
            }

            doc.addEventListener('submit', (event) => event.preventDefault(), true);

            doc.defaultView?.addEventListener('scroll', updateRailActive, { passive: true });
        };

        const onFrameLoad = () => {
            const doc = frame.contentDocument;

            if (!doc) return;

            bindFrame(doc);

            if (mode === 'components') {
                ensureSelection(doc);
                injectTools(doc);
            }

            buildRail();
            applySelection();

            if (pendingScrollPath && sectionByPath(doc, pendingScrollPath)) {
                scrollToSection(pendingScrollPath);
                pendingScrollPath = null;
            } else {
                try {
                    frame.contentWindow?.scrollTo(0, savedScroll);
                } catch (error) {
                    // A cross-origin document cannot happen here; ignore anyway.
                }
            }

            layout();
            updateRailActive();
        };

        const refresh = async () => {
            const previewUrl = root.dataset.previewUrl || '';

            if (previewUrl === '') return;

            controller?.abort();
            controller = new AbortController();

            const thisGeneration = ++generation;

            setStatus(LABELS.updating);

            try {
                const response = await fetch(previewUrl, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        Accept: 'text/html',
                    },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok || response.redirected) {
                    throw new Error('preview failed');
                }

                const html = await response.text();

                if (thisGeneration !== generation) return;

                try {
                    savedScroll = frame.contentWindow?.scrollY ?? 0;
                } catch (error) {
                    savedScroll = 0;
                }

                frame.addEventListener('load', onFrameLoad, { once: true });
                frame.srcdoc = html;

                setStatus(LABELS.ready, 'is-ready');
            } catch (error) {
                if (error.name === 'AbortError') return;

                setStatus(LABELS.failed, 'is-error');
            }
        };

        const schedule = () => {
            setSaveState(LABELS.dirty, true);

            clearTimeout(refreshTimer);
            refreshTimer = setTimeout(refresh, 500);
        };

        const setDevice = (next) => {
            device = next;

            root.querySelectorAll('[data-editor-device]').forEach((button) => {
                button.setAttribute('aria-pressed', button.dataset.editorDevice === device ? 'true' : 'false');
            });

            layout();
        };

        form.addEventListener('input', schedule);
        form.addEventListener('change', schedule);
        form.addEventListener('submit', () => {
            setSaveState(LABELS.saved, false);
        });

        // Adding, removing, duplicating or reordering a component changes the
        // DOM without emitting an input event. Watch the component container,
        // not the whole form: the section list is rebuilt inside the form too
        // and must not trigger another preview.
        const componentContainer = document.getElementById('components-container');

        if (componentContainer) {
            new MutationObserver(schedule).observe(componentContainer, { childList: true, subtree: true });
        }

        root.querySelectorAll('[data-editor-device]').forEach((button) => {
            button.addEventListener('click', () => setDevice(button.dataset.editorDevice));
        });

        const scale = root.querySelector('[data-editor-scale]');

        scale?.addEventListener('change', () => {
            scaleMode = scale.value;
            layout();
        });

        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(layout).observe(viewport);
        }

        window.addEventListener('resize', layout);

        document.addEventListener('cms-editor:selected', () => {
            const selected = window.cmsEditor?.selected?.();
            const doc = frame.contentDocument;
            const section = selected ? sectionByPath(doc, selected) : null;

            if (selected && !section) {
                pendingScrollPath = selected;
            } else if (section) {
                const rect = section.getBoundingClientRect();

                if (rect.top < 0 || rect.bottom > (doc.defaultView?.innerHeight ?? 0)) {
                    scrollToSection(selected);
                }
            }

            applySelection();
            updateRailActive();
        });

        setDevice('desktop');
        setSaveState(LABELS.saved, false);
        setStatus(LABELS.loading);
        requestAnimationFrame(refresh);
    }
}
