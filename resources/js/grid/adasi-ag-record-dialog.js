/**
 * Record zoom for ADASI AG Grid (`<x-ui.ag-grid record-dialog>`, Flush / Infor Unified only).
 *
 * One displayed row as an Infor LN label / value form inside `<x-ui.ag-grid-record-dialog>`
 * (`#{gridId}-record`). The values are the grid's own formatted cell text for the visible columns
 * (same columns, order and text the user sees), so nothing is fetched and nothing new is exposed.
 *
 * - Opens from the toolbar "Record Details" command on the one checked row (else the last focused row,
 *   so grids without checkboxes can zoom too), or from a row double-click / Enter when the row has no
 *   primary action (wired in adasi-ag-row-commands.js).
 * - First / Previous / Next / Last (and PageUp / PageDown / Home / End) walk the displayed rows,
 *   skipping pinned and totals rows. When the zoomed row was checked, the check follows the record.
 * - The position is the record's number in the whole result: server grids (paginated / records) only
 *   hold a page or window, so the offset and total come from the grid's `loaded` / `records-sync` events.
 * - Open Detail Page runs the row's drill action when the grid has one.
 * - Closing returns focus to the grid cell of the record last shown when opened from the grid.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { resolveRowContextLabel } from './adasi-ag-actions.js';
import { formatTemplate, isSameOriginGridUrl, toSameOriginGridPath } from './adasi-ag-dom.js';
import { findDrillAction } from './adasi-ag-drill.js';
import { cellText, printableColumns } from './adasi-ag-print.js';
import { putRecordDetailJob } from './record-detail-store.js';

const TOTALS_ROW_ID = '__adasi_totals__';

/** True for a displayed data row (not pinned, not the totals row, not a group). */
export function isRecordNode(node) {
    return Boolean(node?.data) && !node.rowPinned && !node.group && String(node.data.id ?? '') !== TOTALS_ROW_ID;
}

/** The single checked data row, or null for zero or several rows. */
export function resolveRecordTarget(rows) {
    const list = Array.isArray(rows) ? rows.filter((row) => row && String(row.id ?? '') !== TOTALS_ROW_ID) : [];
    return list.length === 1 ? list[0] : null;
}

/** Label / value pairs for the record, in the grid's displayed column order. */
export function recordFields(row, columns) {
    return (Array.isArray(columns) ? columns : []).map((col) => {
        const value = cellText(row, col.field).trim();
        return { id: col.id, label: col.label, value: value === '' ? '—' : value, numeric: col.align === 'right' };
    });
}

/** The heading line: the server reference, else the first visible value, else any cell. */
export function recordContextLabel(row, fields) {
    const ref = typeof row?.meta?.mmt_ref === 'string' ? row.meta.mmt_ref.trim() : '';
    if (ref) return ref;
    const first = (Array.isArray(fields) ? fields : []).find((field) => field.value && field.value !== '—');
    return first ? first.value.split('\n')[0] : resolveRowContextLabel(row);
}

/**
 * Window of a server grid from an `adasi:ag-grid:loaded` detail: `{ offset, total }`, or null for local
 * grids (filtered client-side, so the displayed rows are the whole set) and payloads without a total.
 */
export function serverWindowFromLoaded(detail) {
    const pagination = detail?.pagination;
    if (!pagination || detail?.mode === 'local') return null;
    const total = Number(pagination.total);
    if (!Number.isFinite(total) || total < 0) return null;
    const from = Number(pagination.from);
    const offset = Number.isFinite(from) && from > 0
        ? from - 1
        : Math.max(0, (Number(pagination.page) || 1) - 1) * Math.max(0, Number(pagination.per_page) || 0);
    return { offset, total };
}

/** `{ current, total }` (1-based) of the node at `index` among `count` displayed records. */
export function recordPosition(index, count, serverWindow = null) {
    if (index < 0) return null;
    const offset = serverWindow ? serverWindow.offset : 0;
    const total = serverWindow ? Math.max(serverWindow.total, offset + count) : count;
    return { current: offset + index + 1, total };
}

/** Displayed data rows of the grid, in display order. */
export function displayedRecordNodes(gridApi) {
    const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
    const nodes = [];
    for (let i = 0; i < count; i += 1) {
        const node = gridApi.getDisplayedRowAtIndex?.(i);
        if (isRecordNode(node)) nodes.push(node);
    }
    return nodes;
}

export function createRecordDialogController({
    container, viewportEl = null, gridId, doc, win, getGridApi = () => null, drillKey = null, runAction, listen,
}) {
    const dialog = doc?.getElementById?.(`${gridId}-record`);
    if (!dialog || typeof listen !== 'function') return null;

    const openBtn = container?.querySelector?.('[data-adasi-grid-record-open]') || null;
    const q = (selector) => dialog.querySelector(selector);
    const contextEl = q('[data-record-dialog-context]');
    const fieldsEl = q('[data-record-dialog-fields]');
    const emptyEl = q('[data-record-dialog-empty]');
    const windowHintEl = q('[data-record-dialog-window-hint]');
    const positionEl = q('[data-record-dialog-position]');
    const statusEl = q('[data-record-dialog-status]');
    const detailBtn = q('[data-record-dialog-detail]');
    const navBtns = Array.from(dialog.querySelectorAll('[data-record-dialog-nav]'));
    if (detailBtn) detailBtn.hidden = !drillKey;

    let selectedRow = null;
    let focusedNode = null;
    let serverWindow = null;
    let currentNode = null;
    let followCheck = false;
    let openedFromGrid = false;

    const api = () => getGridApi?.();
    const setDisabled = (el, disabled) => el?.setAttribute('aria-disabled', disabled ? 'true' : 'false');
    const isOpen = () => Boolean(dialog.open);

    const render = (announce = false) => {
        const row = currentNode?.data || null;
        const columns = printableColumns(api(), 'visible');
        const fields = row ? recordFields(row, columns) : [];

        fieldsEl?.replaceChildren();
        for (const field of fields) {
            const wrap = doc.createElement('div');
            wrap.className = 'ui-ag-record-dialog__field';
            const dt = doc.createElement('dt');
            dt.textContent = field.label;
            const dd = doc.createElement('dd');
            if (field.numeric) dd.className = 'ui-tabular-nums';
            dd.textContent = field.value;
            wrap.append(dt, dd);
            fieldsEl?.appendChild(wrap);
        }
        if (emptyEl) emptyEl.hidden = fields.length > 0;
        if (contextEl) contextEl.textContent = row ? recordContextLabel(row, fields) : '';

        const nodes = displayedRecordNodes(api());
        const index = nodes.indexOf(currentNode);
        const where = recordPosition(index, nodes.length, serverWindow);
        const position = where && positionEl?.dataset?.template ? formatTemplate(positionEl.dataset.template, where) : '';
        if (positionEl) positionEl.textContent = position;
        for (const btn of navBtns) {
            const where = btn.dataset.recordDialogNav;
            const atStart = index <= 0;
            const atEnd = index < 0 || index >= nodes.length - 1;
            setDisabled(btn, where === 'first' || where === 'previous' ? atStart : atEnd);
        }
        if (windowHintEl) {
            const atWindowEdge = index >= 0 && (index === 0 || index === nodes.length - 1);
            windowHintEl.hidden = !(where && atWindowEdge && where.total > nodes.length
                && ((index === 0 && where.current > 1) || (index === nodes.length - 1 && where.current < where.total)));
        }
        setDisabled(detailBtn, !findDrillAction(row, drillKey));
        if (announce && statusEl) {
            const hint = windowHintEl && !windowHintEl.hidden ? windowHintEl.textContent.trim() : '';
            statusEl.textContent = [contextEl?.textContent, position].filter(Boolean).join(', ') + (hint ? `. ${hint}` : '');
        }
    };

    const show = () => {
        if (isOpen()) return;
        const modal = win?.AdasiModal?.getOrCreateInstance?.(dialog);
        if (modal) modal.show();
        else dialog.showModal?.();
    };

    const hide = () => {
        if (!isOpen()) return;
        const modal = win?.AdasiModal?.getInstance?.(dialog);
        if (modal) modal.hide();
        else dialog.close?.();
    };

    const openNode = (node, { fromGrid = false } = {}) => {
        if (!isRecordNode(node)) return false;
        currentNode = node;
        followCheck = Boolean(node.isSelected?.());
        openedFromGrid = fromGrid;
        if (statusEl) statusEl.textContent = '';
        render(false);
        show();
        return true;
    };

    const goTo = (where) => {
        const nodes = displayedRecordNodes(api());
        const index = nodes.indexOf(currentNode);
        if (index < 0) return false;
        const targetIndex = { first: 0, previous: index - 1, next: index + 1, last: nodes.length - 1 }[where];
        const target = nodes[targetIndex];
        if (!target || target === currentNode) return false;
        if (followCheck) {
            currentNode.setSelected?.(false);
            target.setSelected?.(true);
        }
        api()?.ensureIndexVisible?.(target.rowIndex);
        currentNode = target;
        render(true);
        return true;
    };

    for (const btn of navBtns) {
        listen(btn, 'click', () => {
            if (btn.getAttribute('aria-disabled') === 'true') return;
            goTo(btn.dataset.recordDialogNav);
            // At an edge the pressed button disables: move focus to the nearest step back the other way.
            if (btn.getAttribute('aria-disabled') === 'true') {
                const where = btn.dataset.recordDialogNav;
                const back = where === 'next' || where === 'last' ? 'previous' : 'next';
                const target = navBtns.find((other) => other.dataset.recordDialogNav === back);
                if (target && target.getAttribute('aria-disabled') !== 'true') target.focus?.();
            }
        });
    }

    listen(dialog, 'keydown', (event) => {
        if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) return;
        const where = { PageUp: 'previous', PageDown: 'next', Home: 'first', End: 'last' }[event.key];
        if (where && goTo(where)) event.preventDefault();
    });

    if (detailBtn) {
        listen(detailBtn, 'click', () => {
            if (detailBtn.getAttribute('aria-disabled') === 'true') return;
            const row = currentNode?.data;
            const drill = findDrillAction(row, drillKey);
            if (!drill) return;
            hide();
            runAction?.(drill, row, openBtn || container);
        });
    }

    // Back in the grid, focus the record that was last shown, not the one the zoom started from.
    listen(dialog, 'adasi:modal-hidden', () => {
        if (!openedFromGrid || !currentNode) return;
        const gridApi = api();
        const colId = gridApi?.getAllDisplayedColumns?.()
            ?.map((col) => col?.getColId?.())
            .find((id) => id && id !== 'ag-Grid-SelectionColumn');
        if (typeof currentNode.rowIndex !== 'number' || currentNode.rowIndex < 0 || !colId) return;
        gridApi.ensureIndexVisible?.(currentNode.rowIndex);
        gridApi.setFocusedCell?.(currentNode.rowIndex, colId);
    });

    // The checked row wins; without one, the row the user last focused in the grid.
    const toolbarTarget = () => {
        if (selectedRow) return api()?.getRowNode?.(String(selectedRow.id)) || null;
        return isRecordNode(focusedNode) && typeof focusedNode.rowIndex === 'number' && focusedNode.rowIndex >= 0 ? focusedNode : null;
    };
    const syncOpenBtn = () => setDisabled(openBtn, !toolbarTarget());

    if (viewportEl) {
        listen(viewportEl, 'focusin', (event) => {
            const rowEl = event.target?.closest?.('.ag-row[row-index]:not(.ag-row-pinned)');
            const index = rowEl ? Number(rowEl.getAttribute('row-index')) : NaN;
            if (!Number.isInteger(index) || index < 0) return;
            const node = api()?.getDisplayedRowAtIndex?.(index);
            if (!isRecordNode(node) || node === focusedNode) return;
            focusedNode = node;
            syncOpenBtn();
        });
    }

    syncOpenBtn();

    // Registered before the row commands' own `loaded` listener, so refresh() already sees the new window.
    if (container?.addEventListener) {
        listen(container, 'adasi:ag-grid:loaded', (event) => {
            serverWindow = serverWindowFromLoaded(event?.detail);
        });
        listen(container, 'adasi:ag-grid:records-sync', (event) => {
            const offset = event?.detail?.offset;
            if (serverWindow && event?.detail?.pending !== true && Number.isInteger(offset) && offset >= 0) {
                serverWindow = { ...serverWindow, offset };
            }
        });
    }

    if (openBtn) {
        listen(openBtn, 'click', () => {
            if (openBtn.getAttribute('aria-disabled') === 'true') return;
            openNode(toolbarTarget());
        });
    }

    return Object.freeze({
        /** Opens the zoom on a displayed row node (double-click / Enter fallback). */
        openNode: (node) => openNode(node, { fromGrid: true }),
        close: hide,
        isOpen,
        syncSelection(rows) {
            selectedRow = resolveRecordTarget(rows);
            syncOpenBtn();
        },
        /** After a reload: drops a focused row that is gone and re-renders an open zoom. */
        refresh() {
            syncOpenBtn();
            if (!isOpen() || !currentNode) return;
            if (!isRecordNode(currentNode) || typeof currentNode.rowIndex !== 'number' || currentNode.rowIndex < 0) {
                hide();
                return;
            }
            render(false);
        },
    });
}

/**
 * Create the record-detail / zoom launcher bound to grid drill rows.
 */
export function createRecordDetailLauncher({
    config = {},
    win = null,
    getGridApi = () => null,
    getRowCommands = () => null,
    getRecordDetailWindow = () => null,
} = {}) {
    const isEmbeddedWorkspaceFrame = () => {
        try {
            return Boolean(win?.self !== win?.top && win?.parent?.AdasiWorkspaceShell);
        } catch {
            return false;
        }
    };

    return (rowNode, _triggerEl = null, opts = {}) => {
        const gridApi = getGridApi();
        if (!gridApi) return false;
        const nodes = displayedRecordNodes(gridApi);
        if (nodes.length === 0) return false;
        let idx = nodes.indexOf(rowNode);
        if (idx < 0 && rowNode?.data?.id !== undefined) {
            idx = nodes.findIndex((n) => String(n.data?.id ?? '') === String(rowNode.data.id));
        }
        if (idx < 0) idx = 0;

        const targetNode = nodes[idx];
        const inShell = isEmbeddedWorkspaceFrame();
        if (!inShell && getRowCommands()?.openRecordZoom?.(targetNode)) {
            return true;
        }

        const columns = printableColumns(gridApi, 'visible');
        const rowsSnapshot = nodes.map((n) => {
            const fields = recordFields(n.data, columns);
            const label = recordContextLabel(n.data, fields);
            const actions = Array.isArray(n.data?.actions) ? n.data.actions : [];
            const detail = actions.find((a) => a && typeof a === 'object' && String(a.method || 'GET').toUpperCase() === 'GET' && a.disabled !== true && isSameOriginGridUrl(a.url, win));
            return {
                id: n.data?.id ?? '',
                label,
                fields,
                detailUrl: detail ? toSameOriginGridPath(detail.url, win) : null,
                detailLabel: detail ? String(detail.label || '') : '',
            };
        });

        const currentSnap = rowsSnapshot[idx] || rowsSnapshot[0];
        const jobId = putRecordDetailJob(win, {
            title: currentSnap?.label || config.title || '',
            parentTitle: config.title || '',
            sourceUrl: win?.location?.href || '',
            rows: rowsSnapshot,
            currentIndex: idx,
            serverWindow: getRecordDetailWindow(),
        }, { persistStandalone: !inShell });

        if (!jobId || !config.recordDetailUrl) return false;
        const detailUrl = `${config.recordDetailUrl.replace('recordjobplaceholder', jobId)}?title=${encodeURIComponent(currentSnap?.label || config.title || '')}`;

        if (!opts?.newTab && typeof win?.AdasiDrillNavigate === 'function') {
            win.AdasiDrillNavigate(detailUrl, { label: currentSnap?.label || config.title || '', replaceAtChildDepth: true });
            return true;
        }
        if (typeof win?.AdasiNavigateUrl === 'function') {
            win.AdasiNavigateUrl(detailUrl, { newWorkspace: Boolean(opts?.newTab) });
            return true;
        }
        win?.location?.assign?.(detailUrl);
        return true;
    };
}
