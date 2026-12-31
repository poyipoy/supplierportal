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

const DIALOG_STATUS_MS = 4000;

export function getChartTableDataRows(rootEl) {
    if (!rootEl || typeof rootEl.querySelector !== 'function') return [];
    const tbody = rootEl.querySelector('[data-adasi-chart-table-body]')
        || rootEl.querySelector('.ui-chart-table-wrap tbody')
        || rootEl.querySelector('tbody');
    if (!tbody || typeof tbody.querySelectorAll !== 'function') return [];

    return [...tbody.querySelectorAll('tr')].filter((tr) => {
        if (!tr) return false;
        if (tr.hidden || tr.hasAttribute?.('hidden')) return false;
        if (tr.hasAttribute?.('data-chart-table-placeholder') || tr.hasAttribute?.('data-chart-table-empty-row')) {
            return false;
        }
        if (tr.style?.display === 'none') return false;
        const cells = typeof tr.querySelectorAll === 'function' ? [...tr.querySelectorAll('th, td')] : [];
        if (cells.length === 0) return false;
        if (cells.length === 1 && Number(cells[0].getAttribute?.('colspan') || 1) > 1) return false;
        return true;
    });
}

function formatTableRowCount(count, countEl) {
    const zero = countEl?.dataset?.rowsZero || countEl?.dataset?.templateZero || '0 rows';
    const one = countEl?.dataset?.rowsOne || countEl?.dataset?.templateOne || '1 row';
    const other = countEl?.dataset?.rowsOther || countEl?.dataset?.templateOther || ':count rows';
    if (count <= 0) return zero;
    if (count === 1) return one;
    return String(other).replace(':count', String(count));
}

export function serializeTableToTsv(tableEl) {
    if (!tableEl || typeof tableEl.querySelectorAll !== 'function') return '';
    const cleanCell = (cell) => String(cell?.textContent ?? '')
        .replace(/[\r\n\t]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    const bodyRows = getChartTableDataRows(tableEl);
    if (bodyRows.length === 0) return '';

    const headerRows = [...tableEl.querySelectorAll('thead tr')].filter((tr) => (
        tr && !tr.hidden && !tr.hasAttribute?.('hidden') && tr.style?.display !== 'none'
    ));
    const headerLines = headerRows
        .map((tr) => [...(tr.querySelectorAll?.('th, td') || [])].map(cleanCell).join('\t'))
        .filter(Boolean);
    const bodyLines = bodyRows
        .map((tr) => [...(tr.querySelectorAll?.('th, td') || [])].map(cleanCell).join('\t'))
        .filter(Boolean);

    return [...headerLines, ...bodyLines].join('\n');
}

export function printChartTableDialog(dialogEl, win = (typeof window !== 'undefined' ? window : null)) {
    if (!dialogEl || typeof win?.print !== 'function') return false;
    const docEl = dialogEl.ownerDocument?.documentElement || win.document?.documentElement;
    if (!docEl || typeof docEl.setAttribute !== 'function') return false;

    let cleaned = false;
    const printMedia = typeof win.matchMedia === 'function' ? win.matchMedia('print') : null;
    const onMediaChange = (event) => {
        if (!event?.matches) cleanup();
    };
    const onWindowFocus = () => {
        if (!printMedia?.matches) cleanup();
    };
    const cleanup = () => {
        if (cleaned) return;
        cleaned = true;
        docEl.removeAttribute?.('data-chart-table-printing');
        dialogEl.removeAttribute?.('data-chart-table-printing');
        win.removeEventListener?.('afterprint', cleanup);
        win.removeEventListener?.('focus', onWindowFocus);
        dialogEl.removeEventListener?.('close', cleanup);
        if (printMedia) {
            if (typeof printMedia.removeEventListener === 'function') {
                printMedia.removeEventListener('change', onMediaChange);
            } else if (typeof printMedia.removeListener === 'function') {
                printMedia.removeListener(onMediaChange);
            }
        }
    };

    docEl.setAttribute('data-chart-table-printing', 'true');
    dialogEl.setAttribute?.('data-chart-table-printing', 'true');
    win.addEventListener?.('afterprint', cleanup, { once: true });
    win.addEventListener?.('focus', onWindowFocus, { once: true });
    dialogEl.addEventListener?.('close', cleanup, { once: true });
    if (printMedia) {
        if (typeof printMedia.addEventListener === 'function') {
            printMedia.addEventListener('change', onMediaChange);
        } else if (typeof printMedia.addListener === 'function') {
            printMedia.addListener(onMediaChange);
        }
    }

    try {
        win.print();
        return true;
    } catch {
        cleanup();
        return false;
    }
}

export function syncChartTableDialog(frameEl, { hasCsvData } = {}) {
    const dialogEl = frameEl?.querySelector?.('dialog[data-adasi-chart-table-dialog]');
    if (!dialogEl) return 0;

    const rows = getChartTableDataRows(dialogEl);
    const count = rows.length;

    const countEl = dialogEl.querySelector?.('[data-chart-table-count]');
    if (countEl) {
        countEl.textContent = formatTableRowCount(count, countEl);
    }

    const scopeEl = dialogEl.querySelector?.('[data-chart-table-scope]');
    if (scopeEl) {
        const liveScope = frameEl.querySelector?.('[data-adasi-chart-scope]')?.textContent?.trim() || '';
        if (liveScope) {
            scopeEl.textContent = liveScope;
        } else if (!String(scopeEl.textContent || '').trim() && frameEl.dataset?.chartSubtitle) {
            scopeEl.textContent = frameEl.dataset.chartSubtitle;
        }
    }

    const wrapEl = dialogEl.querySelector?.('[data-chart-table-wrap]') || dialogEl.querySelector?.('.ui-chart-table-wrap');
    const emptyEl = dialogEl.querySelector?.('[data-chart-table-empty]');
    const chartState = frameEl.dataset?.chartState || '';

    if (count === 0) {
        if (wrapEl) wrapEl.hidden = true;
        if (emptyEl) {
            if (chartState === 'loading') {
                emptyEl.textContent = emptyEl.dataset?.loadingText || 'Loading table data...';
            } else if (chartState === 'error') {
                emptyEl.textContent = frameEl.dataset?.errorFallback
                    || emptyEl.dataset?.errorText
                    || 'Could not load the latest data.';
            } else {
                emptyEl.textContent = emptyEl.dataset?.emptyText || 'No data rows available.';
            }
            emptyEl.hidden = false;
        }
    } else {
        if (wrapEl) wrapEl.hidden = false;
        if (emptyEl) emptyEl.hidden = true;
    }

    const copyBtn = dialogEl.querySelector?.('[data-chart-action="copy-table"]');
    if (copyBtn) copyBtn.setAttribute('aria-disabled', count > 0 ? 'false' : 'true');
    const printBtn = dialogEl.querySelector?.('[data-chart-action="print-table"]');
    if (printBtn) printBtn.setAttribute('aria-disabled', count > 0 ? 'false' : 'true');
    const csvBtn = dialogEl.querySelector?.('[data-chart-action="export-csv"]');
    if (csvBtn && hasCsvData !== undefined) {
        csvBtn.setAttribute('aria-disabled', hasCsvData ? 'false' : 'true');
    }

    return count;
}

export function bootChartToolbar(frameEl, handlers = {}) {
    if (!frameEl || frameEl.dataset.adasiChartToolbarBooted === 'true') return;
    frameEl.dataset.adasiChartToolbarBooted = 'true';

    installPopoverHintFallback();

    const toolbar = frameEl.querySelector?.('.ui-chart-aa__toolbar[role="toolbar"]') || null;
    const liveRegion = frameEl.querySelector?.('[data-adasi-chart-live]') || null;
    const scheduleFrame = (fn) => (typeof requestAnimationFrame === 'function' ? requestAnimationFrame(fn) : fn());
    const announce = (msg) => {
        if (!liveRegion || !msg) return;
        liveRegion.textContent = '';
        scheduleFrame(() => {
            liveRegion.textContent = msg;
        });
    };

    const dialogStatusTimers = new WeakMap();
    const setDialogStatus = (dialogEl, msg) => {
        const statusEl = dialogEl?.querySelector?.('[data-chart-table-status]');
        if (!statusEl) return;
        clearTimeout(dialogStatusTimers.get(dialogEl));
        if (!msg) {
            statusEl.textContent = '';
            return;
        }
        statusEl.textContent = '';
        scheduleFrame(() => {
            statusEl.textContent = msg;
        });
        dialogStatusTimers.set(dialogEl, setTimeout(() => {
            statusEl.textContent = '';
        }, DIALOG_STATUS_MS));
    };

    // Roving-tabindex fallback only when native focusgroup is unavailable.
    if (toolbar && typeof HTMLElement !== 'undefined' && !('focusGroup' in HTMLElement.prototype)) {
        // Items inside a popover menu have their own arrow keys (AdasiDropdown), so they are not toolbar stops.
        const getItems = () => [...toolbar.querySelectorAll('button:not([hidden]), [role="button"]:not([hidden])')]
            .filter((btn) => !btn.closest('[popover]'));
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
    (frameEl.querySelectorAll?.('[popover]') || []).forEach((panel) => {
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

    const tableDialog = frameEl.querySelector?.('dialog[data-adasi-chart-table-dialog]') || null;
    const syncDialog = () => syncChartTableDialog(frameEl, {
        hasCsvData: typeof handlers.hasCsvData === 'function' ? handlers.hasCsvData() : undefined,
    });
    if (tableDialog) {
        tableDialog.addEventListener?.('adasi:modal-show', syncDialog);
        tableDialog.addEventListener?.('adasi:modal-hidden', () => {
            setDialogStatus(tableDialog, '');
        });
        syncDialog();
    }

    const copyTimers = new WeakMap();

    frameEl.addEventListener('click', async (event) => {
        const btn = typeof event.target?.closest === 'function'
            ? event.target.closest('[data-chart-action]')
            : null;
        if (!btn || !frameEl.contains?.(btn)) return;
        if (btn.disabled || btn.getAttribute?.('aria-disabled') === 'true') {
            event.preventDefault?.();
            return;
        }

        const win = typeof window !== 'undefined' ? window : globalThis;
        const action = btn.dataset?.chartAction;
        if (action === 'copy-link') {
            const url = resolveShareableViewUrl(win);
            const ok = await copyTextToClipboard(url, { environment: win, anchorEl: btn });
            const msg = ok
                ? (btn.dataset.feedbackOk || 'Copied view link.')
                : (btn.dataset.feedbackFail || 'Could not copy link.');
            announce(msg);
            if (ok) {
                win.AdasiToast?.success?.(msg);
                clearTimeout(copyTimers.get(btn));
                btn.dataset.copied = 'true';
                copyTimers.set(btn, setTimeout(() => {
                    delete btn.dataset.copied;
                }, COPIED_FEEDBACK_MS));
            } else {
                win.AdasiToast?.error?.(msg);
            }
        } else if (action === 'export-png' && typeof handlers.onExportPng === 'function') {
            const ok = await handlers.onExportPng();
            announce(ok ? (btn.dataset.feedbackOk || 'Downloaded chart PNG.') : (btn.dataset.feedbackFail || 'Chart export failed.'));
        } else if (action === 'export-csv' && typeof handlers.onExportCsv === 'function') {
            const ok = handlers.onExportCsv() !== false;
            const msg = ok
                ? (btn.dataset.feedbackOk || 'Downloaded CSV data.')
                : (btn.dataset.feedbackFail || 'Chart export failed.');
            announce(msg);
            if (tableDialog?.contains?.(btn)) {
                setDialogStatus(tableDialog, msg);
            }
        } else if (action === 'copy-table') {
            const dialog = btn.closest?.('dialog[data-adasi-chart-table-dialog]') || tableDialog;
            const tsv = serializeTableToTsv(dialog?.querySelector?.('table'));
            if (!tsv) {
                const emptyMsg = btn.dataset.feedbackEmpty || 'No rows are available to copy.';
                announce(emptyMsg);
                setDialogStatus(dialog, emptyMsg);
                return;
            }
            const ok = await copyTextToClipboard(tsv, { environment: win, anchorEl: btn });
            const msg = ok
                ? (btn.dataset.feedbackOk || 'Copied table data.')
                : (btn.dataset.feedbackFail || 'Could not copy table data.');
            announce(msg);
            setDialogStatus(dialog, msg);
            if (ok) {
                clearTimeout(copyTimers.get(btn));
                btn.dataset.copied = 'true';
                copyTimers.set(btn, setTimeout(() => {
                    delete btn.dataset.copied;
                }, COPIED_FEEDBACK_MS));
            }
        } else if (action === 'print-table') {
            const dialog = btn.closest?.('dialog[data-adasi-chart-table-dialog]') || tableDialog;
            printChartTableDialog(dialog, win);
        }
    });
}
