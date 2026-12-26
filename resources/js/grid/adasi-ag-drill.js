/**
 * Infor LN drill-down arrow column for ADASI AG Grid Community.
 *
 * Opt-in per grid (`<x-ui.ag-grid drill-action="detail">`, flush surface only). The column is pinned
 * left, carries one GET link per row built from the server's `GridAction` (never a client-built URL),
 * and the actions column skips that action so the row does not show the same command twice.
 *
 * Plain left click goes through `AdasiNavigateUrl` (workspace shell navigation); middle click and
 * Ctrl/Cmd/Shift/Alt click keep native browser behaviour, and `target: _blank` is honoured.
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { buildContextualActionLabel, resolveRowContextLabel } from './adasi-ag-actions.js';
import { cloneGridIcon, isSafeGridUrl, isSameOriginGridUrl } from './adasi-ag-dom.js';

export const DRILL_COL_ID = '__drill';
export const SELECTION_COL_ID = 'ag-Grid-SelectionColumn';
export const DRILL_COLUMN_WIDTH = 36;

const DRILL_KEY_RE = /^[A-Za-z0-9_.-]{1,64}$/;

const TOTALS_ROW_ID = '__adasi_totals__';
const recordDetailHandlers = new WeakMap();

/** Register a client-side record-detail drill handler for a grid container (for grids without a server show URL). */
export function setRecordDetailHandler(hostEl, handler) {
    if (!hostEl || typeof hostEl !== 'object') return;
    if (typeof handler === 'function') recordDetailHandlers.set(hostEl, handler);
    else recordDetailHandlers.delete(hostEl);
}

/** Resolve any registered client-side record-detail drill handler for a grid container. */
export function getRecordDetailHandler(hostEl) {
    return hostEl && typeof hostEl === 'object' ? (recordDetailHandlers.get(hostEl) || null) : null;
}

/** Returns the configured drill action key, or null when absent/invalid. */
export function sanitizeDrillKey(value) {
    return typeof value === 'string' && DRILL_KEY_RE.test(value) ? value : null;
}

/** The row's drill action: a GET, not disabled, with a safe URL. Anything else gives no arrow. */
export function findDrillAction(rowData, drillKey) {
    const key = sanitizeDrillKey(drillKey);
    if (!key || !Array.isArray(rowData?.actions)) return null;
    const action = rowData.actions.find((a) => a && typeof a === 'object' && a.key === key);
    if (!action) return null;
    const method = String(action.method || 'GET').toUpperCase();
    if (method !== 'GET' || action.disabled === true || !isSafeGridUrl(action.url)) return null;
    return action;
}

/** Enabled non-GET drill command (e.g. row-edit modal trigger) matching the configured drillKey. */
export function findCommandDrillAction(rowData, drillKey) {
    const key = sanitizeDrillKey(drillKey);
    if (!key || !Array.isArray(rowData?.actions)) return null;
    const action = rowData.actions.find((a) => a && typeof a === 'object' && a.key === key);
    if (!action) return null;
    const method = String(action.method || 'GET').toUpperCase();
    if (method === 'GET' || action.disabled === true || !isSafeGridUrl(action.url)) return null;
    return action;
}

/** Build the drill cell: an `<a>` with a contextual name, a button for universal record detail, or an empty `aria-hidden` span. */
export function createDrillCellElement({ rowData, rowNode = null, drillKey, onRecordDetail = null, hostEl = null, i18n = {}, doc, win }) {
    const action = findDrillAction(rowData, drillKey);
    if (action) {
        const link = doc.createElement('a');
        link.className = 'ui-ag-drill ui-focus-ring';
        link.setAttribute('href', action.url);
        link.setAttribute('data-ag-drill', 'true');
        link.setAttribute('data-mmt-ignore', 'true');
        const rowLabel = resolveRowContextLabel(rowData);
        link.setAttribute('aria-label', buildContextualActionLabel(
            String(i18n?.a11y?.open_record || action.label || 'Open'),
            rowLabel,
            i18n?.a11y?.action_with_context || ':action — :row',
        ));

        if (action.target === '_blank') {
            link.setAttribute('target', '_blank');
            link.setAttribute('rel', 'noopener noreferrer');
        } else if (isSameOriginGridUrl(action.url, win)) {
            if (typeof win?.AdasiDrillNavigate === 'function') {
                link.addEventListener('click', (event) => {
                    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                        return;
                    }
                    event.preventDefault();
                    win.AdasiDrillNavigate(action.url, { label: rowLabel, replaceAtChildDepth: true });
                });
            } else if (typeof win?.AdasiNavigateUrl === 'function') {
                link.addEventListener('click', (event) => {
                    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                        return;
                    }
                    event.preventDefault();
                    win.AdasiNavigateUrl(action.url);
                });
            }
        }

        const icon = cloneGridIcon(hostEl, 'arrow-right', doc);
        if (icon) link.appendChild(icon);

        return link;
    }

    const commandAction = findCommandDrillAction(rowData, drillKey);
    if (commandAction) {
        const button = doc.createElement('button');
        button.type = 'button';
        button.className = 'ui-ag-drill ui-focus-ring';
        button.setAttribute('data-ag-drill', 'action');
        button.setAttribute('data-ag-action-key', String(commandAction.key || ''));
        button.setAttribute('data-mmt-ignore', 'true');
        const rowLabel = resolveRowContextLabel(rowData);
        const visibleLabel = String(commandAction.label || commandAction.key || 'Open').trim();
        button.setAttribute('aria-label', buildContextualActionLabel(
            visibleLabel,
            rowLabel,
            i18n?.a11y?.action_with_context || ':action - :row',
        ));
        button.setAttribute('data-ui-tooltip', visibleLabel);
        button.addEventListener('click', (event) => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            event.stopPropagation();
            const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (hostEl && typeof hostEl.dispatchEvent === 'function' && CustomEventCtor) {
                hostEl.dispatchEvent(new CustomEventCtor('adasi:ag-grid:action', {
                    bubbles: true,
                    cancelable: true,
                    detail: {
                        action: commandAction,
                        rowData,
                        rowNode: rowNode || { data: rowData },
                        buttonEl: button,
                    },
                }));
            }
        });
        const icon = cloneGridIcon(hostEl, 'arrow-right', doc);
        if (icon) button.appendChild(icon);

        return button;
    }

    const detailHandler = typeof onRecordDetail === 'function' ? onRecordDetail : getRecordDetailHandler(hostEl);
    if (detailHandler && rowData && String(rowData.id ?? '') !== TOTALS_ROW_ID) {
        const button = doc.createElement('button');
        button.type = 'button';
        button.className = 'ui-ag-drill ui-focus-ring';
        button.setAttribute('data-ag-drill', 'record-detail');
        button.setAttribute('data-mmt-ignore', 'true');
        const rowLabel = resolveRowContextLabel(rowData);
        button.setAttribute('aria-label', buildContextualActionLabel(
            String(i18n?.a11y?.open_record || 'Open'),
            rowLabel,
            i18n?.a11y?.action_with_context || ':action — :row',
        ));
        button.addEventListener('click', (event) => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            detailHandler(rowNode || { data: rowData }, button, { newTab: Boolean(event.ctrlKey || event.metaKey) });
        });
        const icon = cloneGridIcon(hostEl, 'arrow-right', doc);
        if (icon) button.appendChild(icon);

        return button;
    }

    const empty = doc.createElement('span');
    empty.className = 'ui-ag-cell ui-ag-cell--drill';
    empty.setAttribute('aria-hidden', 'true');
    return empty;
}

/** AG Grid column definition for the drill arrow, pinned left and excluded from personalisation. */
export function buildDrillColumnDef({ drillKey, onRecordDetail = null, hostEl = null, i18n = {}, doc = null, win = null }) {
    return {
        colId: DRILL_COL_ID,
        headerName: String(i18n?.a11y?.drill_column || 'Open record'),
        headerClass: 'ui-ag-header--drill',
        cellClass: 'ui-ag-cell-drill-host',
        pinned: 'left',
        lockPinned: true,
        lockPosition: 'left',
        suppressMovable: true,
        resizable: false,
        sortable: false,
        filter: false,
        floatingFilter: false,
        suppressHeaderMenuButton: true,
        suppressSizeToFit: true,
        width: DRILL_COLUMN_WIDTH,
        minWidth: DRILL_COLUMN_WIDTH,
        maxWidth: DRILL_COLUMN_WIDTH,
        comparator: () => 0,
        valueGetter: () => '',
        cellRenderer: createDrillCellRendererClass({ drillKey, onRecordDetail, hostEl, i18n, doc, win }),
    };
}

/** Cell renderer class drawing the row's drill arrow (empty for pinned rows or rows without the action). */
export function createDrillCellRendererClass({ drillKey, onRecordDetail = null, hostEl = null, i18n = {}, doc = null, win = null }) {
    return class AdasiAgDrillCellRenderer {
        init(params) {
            const ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            const ownerWin = win || ownerDoc?.defaultView || null;
            this.gui = params?.node?.rowPinned
                ? ownerDoc.createElement('span')
                : createDrillCellElement({
                    rowData: params?.data || null,
                    rowNode: params?.node || null,
                    drillKey,
                    onRecordDetail,
                    hostEl,
                    i18n,
                    doc: ownerDoc,
                    win: ownerWin,
                });
        }

        getGui() {
            return this.gui;
        }

        refresh() {
            return false;
        }
    };
}

export const SELECTION_DRILL_COLUMN_WIDTH = 64;

/**
 * Infor LN lead cell: checkbox and drill arrow share one column. Overrides for the AG Grid selection
 * column (`selectionColumnDef`); AG Grid inserts the checkbox before this renderer's output.
 */
export function buildSelectionDrillOverrides({ drillKey, onRecordDetail = null, hostEl = null, i18n = {}, doc = null, win = null } = {}) {
    const key = sanitizeDrillKey(drillKey);
    const detailHandler = typeof onRecordDetail === 'function' ? onRecordDetail : getRecordDetailHandler(hostEl);
    if (!key && !detailHandler) return {};
    return {
        width: SELECTION_DRILL_COLUMN_WIDTH,
        minWidth: SELECTION_DRILL_COLUMN_WIDTH,
        maxWidth: SELECTION_DRILL_COLUMN_WIDTH,
        cellClass: 'ui-ag-cell-select-drill',
        headerClass: 'ui-ag-header--select-drill',
        valueGetter: () => '',
        cellRenderer: createDrillCellRendererClass({ drillKey: key, onRecordDetail: detailHandler, hostEl, i18n, doc, win }),
    };
}

/** Prepend the drill column when the grid opted in; otherwise return the defs untouched. */
export function withDrillColumn(columnDefs, { drillKey, onRecordDetail = null, hostEl = null, i18n = {}, doc = null, win = null, inSelectionColumn = false } = {}) {
    const key = sanitizeDrillKey(drillKey);
    const detailHandler = typeof onRecordDetail === 'function' ? onRecordDetail : getRecordDetailHandler(hostEl);
    if ((!key && !detailHandler) || inSelectionColumn || !Array.isArray(columnDefs)) return columnDefs;
    return [buildDrillColumnDef({ drillKey: key, onRecordDetail: detailHandler, hostEl, i18n, doc, win }), ...columnDefs];
}

/**
 * Column state without the drill column, so saved views and personalisation never store it. An actions
 * column that was hidden only because every row's actions moved to the drill column reads as visible.
 */
export function withoutDrillColumnState(columnState, container = null) {
    if (!Array.isArray(columnState)) return [];
    const autoHidden = new Set(String(container?.dataset?.actionsAutoHidden || '').split(',').filter(Boolean));
    return columnState
        .filter((entry) => entry?.colId !== DRILL_COL_ID && entry?.colId !== SELECTION_COL_ID)
        .map((entry) => (autoHidden.has(entry?.colId) ? { ...entry, hide: false } : entry));
}

/**
 * `applyColumnState()` params with the selection and drill columns kept at the very front.
 *
 * Saved views and the personalise dialog work on `withoutDrillColumnState()`, which leaves both
 * columns out; with `applyOrder: true` AG Grid then moves them behind every column the view pins
 * left (PO | checkbox | arrow instead of checkbox | arrow | PO). Only ordered applies are touched.
 */
export function withLeadColumnsFirst(params, gridApi) {
    if (!params?.applyOrder || !Array.isArray(params.state)) return params;
    const leadIds = [SELECTION_COL_ID, DRILL_COL_ID].filter((id) => gridApi?.getColumn?.(id));
    if (leadIds.length === 0) return params;
    const given = new Map(params.state.filter((entry) => leadIds.includes(entry?.colId)).map((entry) => [entry.colId, entry]));
    return {
        ...params,
        state: [
            ...leadIds.map((colId) => ({ ...(given.get(colId) || {}), colId, pinned: 'left' })),
            ...params.state.filter((entry) => !leadIds.includes(entry?.colId)),
        ],
    };
}

/** Whether a row still has something to show in the actions column once the drill action is skipped. */
export function rowHasOtherActions(rowData, drillKey) {
    const actions = Array.isArray(rowData?.actions) ? rowData.actions : [];
    if (actions.some((a) => a && typeof a === 'object' && a.key !== drillKey && isSafeGridUrl(a.url))) return true;
    return isSafeGridUrl(rowData?.meta?.smart_panel_url) || isSafeGridUrl(rowData?.meta?.items_preview_url);
}

/**
 * Hide the actions column while no loaded row has an action left besides the drill arrow, and show it
 * again when one does. Only a column this sync hid is re-shown, so a column the user hid stays hidden.
 */
export function createActionsColumnSync({ drillKey, columns = [], container = null } = {}) {
    const key = sanitizeDrillKey(drillKey);
    const ids = key
        ? columns.filter((c) => c && (String(c.type || '').toLowerCase() === 'actions' || c.field === 'actions'))
            .map((c) => String(c.colId || c.field))
        : [];
    let autoHidden = false;

    return (api) => {
        if (ids.length === 0 || typeof api?.forEachNode !== 'function') return;
        let rows = 0;
        let any = false;
        api.forEachNode((node) => {
            if (!node?.data || node.rowPinned) return;
            rows += 1;
            if (!any && rowHasOtherActions(node.data, key)) any = true;
        });
        if (rows === 0) return;
        if (!any && !autoHidden) {
            autoHidden = true;
            if (container?.dataset) container.dataset.actionsAutoHidden = ids.join(',');
            api.setColumnsVisible?.(ids, false);
        } else if (any && autoHidden) {
            autoHidden = false;
            if (container?.dataset) delete container.dataset.actionsAutoHidden;
            api.setColumnsVisible?.(ids, true);
        }
    };
}
