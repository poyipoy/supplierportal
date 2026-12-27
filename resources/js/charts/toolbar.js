const COPIED_FEEDBACK_MS = 2000;

/**
 * Strip the internal Workspace Shell embed parameter so copied view links open cleanly top-level
 * while preserving filters, sort parameters, and hash fragments.
 */
export function resolveShareableViewUrl(win = (typeof window !== 'undefined' ? window : null)) {
    const rawHref = win?.location?.href;
    if (!rawHref) return '';
    try {
        const parsed = new URL(rawHref, win?.location?.origin || rawHref);
        parsed.searchParams.delete('_embed');
        return parsed.toString();
    } catch {
        return String(rawHref);
    }
}

/**
 * Copy text using the Async Clipboard API in secure contexts, falling back synchronously
 * to an off-screen read-only textarea + execCommand('copy') on plain HTTP origins (e.g. .test)
 * or when Clipboard API permission is denied.
 */
export async function copyTextToClipboard(text, { environment = globalThis, anchorEl = null } = {}) {
    if (!text) return false;

    if (environment?.isSecureContext && environment?.navigator?.clipboard?.writeText) {
        try {
            await environment.navigator.clipboard.writeText(text);
            return true;
        } catch {
            // Fall through to selectable textarea fallback.
        }
    }

    const doc = environment?.document;
    if (!doc?.createElement || !doc?.body) return false;

    const previous = doc.activeElement;
    const mountRoot = anchorEl?.closest?.('dialog') || doc.body;
    let area = null;
    try {
        area = doc.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.setAttribute('aria-hidden', 'true');
        area.tabIndex = -1;
        area.style.position = 'fixed';
        area.style.top = '0';
        area.style.left = '-9999px';
        area.style.opacity = '0';
        mountRoot.appendChild(area);
        area.focus();
        area.select();
        area.setSelectionRange?.(0, text.length);
        return doc.execCommand?.('copy') === true;
    } catch {
        return false;
    } finally {
        area?.remove?.();
        try {
            previous?.focus?.({ preventScroll: true });
        } catch {
            // Best-effort focus restoration.
        }
    }
}

/**
 * Pure positioning fallback for anchored popovers when CSS Anchor Positioning is absent.
 */
export function computeFallbackAnchorPosition(triggerRect, panelRect, viewport) {
    const gap = 4;
    const fitsBelow = triggerRect.bottom + gap + panelRect.height <= viewport.height;
    const top = fitsBelow
        ? triggerRect.bottom + gap
        : Math.max(4, triggerRect.top - gap - panelRect.height);
    const maxLeft = Math.max(4, viewport.width - panelRect.width - 4);
    const left = Math.max(4, Math.min(triggerRect.right - panelRect.width, maxLeft));
    return { top: Math.round(top), left: Math.round(left) };
}

let hintDowngradeInstalled = false;

function installPopoverHintFallback() {
    if (hintDowngradeInstalled || typeof document === 'undefined') return;
    hintDowngradeInstalled = true;

    // Downgrade popover="hint" toggletips to "auto" in beforetoggle on browsers without hint (Safari).
    const probe = document.createElement('div');
    if (!('popover' in probe)) return;
    probe.popover = 'hint';
    if (probe.popover !== 'hint') {
        document.addEventListener('beforetoggle', (event) => {
            const target = event.target;
            if (!(target instanceof HTMLElement)) return;
            if (event.newState !== 'open' || target.getAttribute('popover') !== 'hint') return;
            if (target.id && document.querySelector(`[popovertarget="${CSS.escape(target.id)}"]`)) {
                target.popover = 'auto';
            }
        }, true);
    }
}

export function bootChartToolbar(frameEl, handlers = {}) {
    if (!frameEl || frameEl.dataset.adasiChartToolbarBooted === 'true') return;
    frameEl.dataset.adasiChartToolbarBooted = 'true';

    installPopoverHintFallback();

    const toolbar = frameEl.querySelector('[role="toolbar"]');
    const liveRegion = frameEl.querySelector('[data-adasi-chart-live]');
    const announce = (msg) => {
        if (!liveRegion || !msg) return;
        liveRegion.textContent = '';
        requestAnimationFrame(() => {
            liveRegion.textContent = msg;
        });
    };

    // Roving-tabindex fallback only when native focusgroup is unavailable.
    if (toolbar && typeof HTMLElement !== 'undefined' && !('focusGroup' in HTMLElement.prototype)) {
        const getItems = () => [...toolbar.querySelectorAll('button:not([hidden]), [role="button"]:not([hidden])')];
        const syncTabStops = (active = null) => {
            const visible = getItems();
            const target = visible.includes(active) ? active : visible[0];
            visible.forEach((btn) => {
                btn.tabIndex = btn === target ? 0 : -1;
            });
            toolbar.querySelectorAll('button[hidden], [role="button"][hidden]').forEach((btn) => {
                btn.tabIndex = -1;
            });
        };
        syncTabStops();
        toolbar.addEventListener('focusin', ({ target }) => {
            const visible = getItems();
            if (visible.includes(target)) {
                syncTabStops(target);
            }
        });
        toolbar.addEventListener('keydown', (event) => {
            const items = getItems();
            if (items.length === 0) return;
            const idx = items.indexOf(document.activeElement);
            if (idx < 0) return;
            const rtl = getComputedStyle(toolbar).direction === 'rtl';
            const step = event.key === 'ArrowRight' ? (rtl ? -1 : 1)
                : event.key === 'ArrowLeft' ? (rtl ? 1 : -1)
                    : 0;
            let nextIdx = -1;
            if (step !== 0) nextIdx = (idx + step + items.length) % items.length;
            else if (event.key === 'Home') nextIdx = 0;
            else if (event.key === 'End') nextIdx = items.length - 1;
            if (nextIdx >= 0) {
                event.preventDefault();
                syncTabStops(items[nextIdx]);
                items[nextIdx].focus();
            }
        });
    }

    // Sync aria-expanded and anchor fallback positioning on methodology toggletips / popovers.
    frameEl.querySelectorAll('[popover]').forEach((panel) => {
        if (!panel.id) return;
        const triggers = [...frameEl.querySelectorAll(`[popovertarget="${CSS.escape(panel.id)}"]`)];
        panel.addEventListener('toggle', (event) => {
            const isOpen = event.newState === 'open';
            triggers.forEach((btn) => btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false'));
            if (!isOpen) return;
            if (typeof CSS !== 'undefined' && CSS.supports?.('position-area', 'block-end')) return;
            const anchor = triggers[0];
            if (!anchor) return;
            const pos = computeFallbackAnchorPosition(
                anchor.getBoundingClientRect(),
                panel.getBoundingClientRect(),
                { width: window.innerWidth, height: window.innerHeight },
            );
            panel.style.top = `${pos.top}px`;
            panel.style.left = `${pos.left}px`;
        });
    });

    // Keep toolbar toggle-table button aria-pressed synchronized when users click <summary> directly.
    const tableDisclosure = frameEl.querySelector('details[data-adasi-chart-table-disclosure]');
    if (tableDisclosure) {
        tableDisclosure.addEventListener('toggle', () => {
            const toggleBtn = frameEl.querySelector('[data-chart-action="toggle-table"]');
            if (toggleBtn) {
                toggleBtn.setAttribute('aria-pressed', tableDisclosure.open ? 'true' : 'false');
            }
        });
    }

    const copyTimers = new WeakMap();

    frameEl.addEventListener('click', async (event) => {
        const btn = event.target instanceof Element ? event.target.closest('[data-chart-action]') : null;
        if (!btn || !frameEl.contains(btn)) return;
        if (btn.getAttribute('aria-disabled') === 'true') {
            event.preventDefault();
            return;
        }

        const action = btn.dataset.chartAction;
        if (action === 'copy-link') {
            const url = resolveShareableViewUrl(window);
            const ok = await copyTextToClipboard(url, { environment: window, anchorEl: btn });
            const msg = ok
                ? (btn.dataset.feedbackOk || 'Link copied')
                : (btn.dataset.feedbackFail || 'Copy failed');
            announce(msg);
            if (ok) {
                window.AdasiToast?.success?.(msg);
                clearTimeout(copyTimers.get(btn));
                btn.dataset.copied = 'true';
                copyTimers.set(btn, setTimeout(() => {
                    delete btn.dataset.copied;
                }, COPIED_FEEDBACK_MS));
            } else {
                window.AdasiToast?.error?.(msg);
            }
        } else if (action === 'export-png' && typeof handlers.onExportPng === 'function') {
            const ok = await handlers.onExportPng();
            announce(ok ? (btn.dataset.feedbackOk || 'PNG exported') : (btn.dataset.feedbackFail || 'Export failed'));
        } else if (action === 'export-csv' && typeof handlers.onExportCsv === 'function') {
            handlers.onExportCsv();
            announce(btn.dataset.feedbackOk || 'CSV exported');
        } else if (action === 'toggle-table') {
            const details = frameEl.querySelector('details[data-adasi-chart-table-disclosure]');
            if (details) {
                details.open = !details.open;
                btn.setAttribute('aria-pressed', details.open ? 'true' : 'false');
            }
        }
    });
}
