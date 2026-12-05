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

        const restoreScroll = () => {
            try {
                frame.contentWindow?.scrollTo(0, savedScroll);
            } catch (error) {
                // A cross-origin document cannot happen here; ignore anyway.
            }

            layout();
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

                frame.addEventListener('load', restoreScroll, { once: true });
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
        // DOM without emitting an input event.
        new MutationObserver(schedule).observe(form, { childList: true, subtree: true });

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

        setDevice('desktop');
        setSaveState(LABELS.saved, false);
        setStatus(LABELS.loading);
        requestAnimationFrame(refresh);
    }
}
