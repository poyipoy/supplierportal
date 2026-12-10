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
import { cloneGridIcon, isSafeGridUrl } from './adasi-ag-dom.js';

export const DRILL_COL_ID = '__drill';
export const DRILL_COLUMN_WIDTH = 36;

const DRILL_KEY_RE = /^[A-Za-z0-9_.-]{1,64}$/;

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

/** Build the drill cell: an `<a>` with a contextual name, or an empty `aria-hidden` span. */
export function createDrillCellElement({ rowData, drillKey, hostEl = null, i18n = {}, doc, win }) {
    const action = findDrillAction(rowData, drillKey);
    if (!action) {
        const empty = doc.createElement('span');
        empty.className = 'ui-ag-cell ui-ag-cell--drill';
        empty.setAttribute('aria-hidden', 'true');
        return empty;
    }

    const link = doc.createElement('a');
    link.className = 'ui-ag-drill ui-focus-ring';
    link.setAttribute('href', action.url);
    link.setAttribute('data-ag-drill', 'true');
    link.setAttribute('data-mmt-ignore', 'true');
    link.setAttribute('aria-label', buildContextualActionLabel(
        String(i18n?.a11y?.open_record || action.label || 'Open'),
        resolveRowContextLabel(rowData),
        i18n?.a11y?.action_with_context || ':action — :row',
    ));

    if (action.target === '_blank') {
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer');
    } else if (typeof win?.AdasiNavigateUrl === 'function' && action.url.startsWith('/')) {
        link.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            win.AdasiNavigateUrl(action.url);
        });
    }

    const icon = cloneGridIcon(hostEl, 'arrow-right', doc);
    if (icon) link.appendChild(icon);

    return link;
}

/** AG Grid column definition for the drill arrow, pinned left and excluded from personalisation. */
export function buildDrillColumnDef({ drillKey, hostEl = null, i18n = {}, doc = null, win = null }) {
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
        cellRenderer: class AdasiAgDrillCellRenderer {
            init(params) {
                const ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
                const ownerWin = win || ownerDoc?.defaultView || null;
                this.gui = params?.node?.rowPinned
                    ? ownerDoc.createElement('span')
                    : createDrillCellElement({ rowData: params?.data || null, drillKey, hostEl, i18n, doc: ownerDoc, win: ownerWin });
            }

            getGui() {
                return this.gui;
            }

            refresh() {
                return false;
            }
        },
    };
}

/** Prepend the drill column when the grid opted in; otherwise return the defs untouched. */
export function withDrillColumn(columnDefs, { drillKey, hostEl = null, i18n = {}, doc = null, win = null } = {}) {
    const key = sanitizeDrillKey(drillKey);
    if (!key || !Array.isArray(columnDefs)) return columnDefs;
    return [buildDrillColumnDef({ drillKey: key, hostEl, i18n, doc, win }), ...columnDefs];
}

/**
 * Column state without the drill column, so saved views and personalisation never store it. An actions
 * column that was hidden only because every row's actions moved to the drill column reads as visible.
 */
export function withoutDrillColumnState(columnState, container = null) {
    if (!Array.isArray(columnState)) return [];
    const autoHidden = new Set(String(container?.dataset?.actionsAutoHidden || '').split(',').filter(Boolean));
    return columnState
        .filter((entry) => entry?.colId !== DRILL_COL_ID)
        .map((entry) => (autoHidden.has(entry?.colId) ? { ...entry, hide: false } : entry));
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
