/**
 * Column definition builder, declarative config readers, and non-trapping Tab handler
 * for ADASI AG Grid Community.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import {
    findFocusableOutsideViewport,
    getFocusableControlsInCell,
    parseJsonScript,
} from './adasi-ag-dom.js';
import { normalizeGridVariant } from './adasi-ag-theme.js';
import { createAgCellRendererClass, resolveCellPayload } from './adasi-ag-renderers.js';
import { createAdasiSelectFloatingFilterClass } from './adasi-ag-qbe.js';

export function readGridI18n(container, doc = typeof document !== 'undefined' ? document : null) {
    const localScript = container?.querySelector?.('script[data-adasi-grid-i18n]');
    const globalScript = doc?.querySelector?.('script[data-adasi-grid-i18n]');
    return parseJsonScript(localScript) || parseJsonScript(globalScript) || {};
}

export function readGridConfig(container) {
    const configScript = container?.querySelector?.('script[data-adasi-grid-config]');
    const parsed = parseJsonScript(configScript);
    if (parsed && typeof parsed === 'object') {
        return parsed;
    }
    return {};
}

export function buildColumnDictionaries(columns) {
    const columnLabels = {};
    const columnMetaMap = {};
    const columnValueLabels = {};

    for (const col of columns) {
        const key = String(col.colId || col.field || '');
        if (!key) continue;
        columnLabels[key] = String(col.headerName || key);
        columnMetaMap[key] = col;
        if (Array.isArray(col.filterOptions)) {
            columnValueLabels[key] = {};
            for (const opt of col.filterOptions) {
                if (opt && typeof opt === 'object' && opt.value !== undefined) {
                    columnValueLabels[key][String(opt.value)] = String(opt.label ?? opt.value);
                }
            }
        }
    }

    return { columnLabels, columnMetaMap, columnValueLabels };
}

export function buildPinnedTotalsRow(totals) {
    if (!totals || typeof totals !== 'object' || Object.keys(totals).length === 0) {
        return [];
    }
    return [{
        id: '__adasi_totals__',
        cells: totals,
        meta: { selectable: false, mmt_url: null, mmt_ref: null, smart_panel_url: null },
        actions: [],
    }];
}

export function readExternalFilterBarState(filterBarEl) {
    if (!filterBarEl || typeof filterBarEl.querySelectorAll !== 'function') {
        return { search: '', extraParams: {} };
    }

    let search = '';
    const extraParams = {};
    const fields = filterBarEl.querySelectorAll('input, select, textarea');

    fields.forEach((field) => {
        if (field.disabled) return;
        const tag = String(field.tagName || '').toUpperCase();
        const type = String(field.getAttribute('type') || '').toLowerCase();
        if (type === 'button' || type === 'submit' || type === 'reset' || type === 'file') return;

        const name = String(field.getAttribute('name') || field.dataset?.filterParam || '').trim();
        if (name === '_token') return;

        if (type === 'checkbox' || type === 'radio') {
            if (!field.checked) return;
        }

        const value = String(field.value ?? '').trim();
        if (!value) return;

        if (name === 'search' || name === 'q' || (tag === 'INPUT' && type === 'search')) {
            search = value;
            return;
        }

        if (!name) return;

        if (name.endsWith('[]')) {
            const cleanKey = name.slice(0, -2);
            if (!Array.isArray(extraParams[cleanKey])) {
                extraParams[cleanKey] = [];
            }
            extraParams[cleanKey].push(value);
        } else {
            extraParams[name] = value;
        }
    });

    return { search, extraParams };
}

/**
 * Non-trapping WAI-ARIA Tab handler for AG Grid `defaultColDef.suppressKeyboardEvent`.
 *
 * - Arrow keys navigate across cells/rows inside the grid.
 * - `Tab` steps through any focusable controls inside the CURRENT cell only, then exits the
 *   grid viewport directly to the next outside focusable control (e.g., external pagination footer)
 *   in a single keypress — never trapping users across hundreds of rows.
 * - `Shift+Tab` steps backward out of the cell directly to the preceding control (e.g., toolbar).
 */
const POPOVER_PASSTHROUGH_KEYS = new Set([
    'ArrowDown',
    'ArrowUp',
    'ArrowLeft',
    'ArrowRight',
    'Home',
    'End',
    'PageUp',
    'PageDown',
    'Enter',
    ' ',
    'Escape',
    'Tab',
]);

export function suppressGridTabTrap(params) {
    const event = params?.event;
    if (!event) return false;
    if (params?.editing) return false;

    const target = event.target;
    if (target && typeof target.closest === 'function') {
        try {
            if (target.closest('[popover]:popover-open')) {
                return POPOVER_PASSTHROUGH_KEYS.has(event.key);
            }
        } catch {
            // Older environments without :popover-open selector support.
        }

        if (
            (event.key === 'ArrowDown' || event.key === 'ArrowUp')
            && target.closest('[data-ui-dropdown-trigger]')
        ) {
            return true;
        }

        if (event.key !== 'Tab' && target.closest('[data-order-qty-control]')) {
            return true;
        }
    }

    if (event.key !== 'Tab') return false;

    if (!target || typeof target.closest !== 'function') {
        return true;
    }

    const viewportEl = target.closest('[data-adasi-ag-grid-viewport]');
    const cellEl = target.closest('.ag-cell');
    if (!viewportEl || !cellEl) {
        return true;
    }

    const controls = getFocusableControlsInCell(cellEl);
    const controlIndex = controls.indexOf(target);

    if (!event.shiftKey) {
        if (target === cellEl && controls.length > 0) {
            event.preventDefault();
            controls[0].focus();
            return true;
        }
        if (controlIndex !== -1 && controlIndex < controls.length - 1) {
            event.preventDefault();
            controls[controlIndex + 1].focus();
            return true;
        }
        const nextOutside = findFocusableOutsideViewport(viewportEl, 'after', viewportEl.ownerDocument);
        if (nextOutside) {
            event.preventDefault();
            nextOutside.focus();
        }
        return true;
    }

    if (controlIndex > 0) {
        event.preventDefault();
        controls[controlIndex - 1].focus();
        return true;
    }
    if (controlIndex === 0 && typeof cellEl.focus === 'function') {
        event.preventDefault();
        cellEl.focus();
        return true;
    }

    const prevOutside = findFocusableOutsideViewport(viewportEl, 'before', viewportEl.ownerDocument);
    if (prevOutside) {
        event.preventDefault();
        prevOutside.focus();
    }
    return true;
}

function buildFilterDefForColumn(col, { i18n, doc, mode = 'paginated' }) {
    if (!col.filter) return { filter: false, floatingFilter: false };

    const debounceMs = mode === 'infinite' ? 300 : 0;
    const filterType = col.filter === true
        ? (col.type === 'number' || col.type === 'money' ? 'number'
            : (col.type === 'date' || col.type === 'datetime' ? 'date' : 'text'))
        : String(col.filter).toLowerCase();

    if (filterType === 'select') {
        const options = Array.isArray(col.filterOptions) ? col.filterOptions : [];
        return {
            filter: {
                component: 'agTextColumnFilter',
                doesFilterPass: () => true,
            },
            floatingFilterComponent: createAdasiSelectFloatingFilterClass({ i18n, doc }),
            floatingFilterComponentParams: {
                suppressFilterButton: true,
                filterParams: { options },
            },
            filterParams: {
                maxNumConditions: 1,
                options,
                buttons: ['reset'],
            },
        };
    }

    if (filterType === 'number') {
        return {
            filter: {
                component: 'agNumberColumnFilter',
                doesFilterPass: () => true,
            },
            filterParams: {
                debounceMs,
                maxNumConditions: 1,
                buttons: ['reset'],
                filterOptions: ['equals', 'notEqual', 'greaterThan', 'greaterThanOrEqual', 'lessThan', 'lessThanOrEqual', 'inRange', 'blank', 'notBlank'],
            },
        };
    }

    if (filterType === 'date') {
        return {
            filter: {
                component: 'agDateColumnFilter',
                doesFilterPass: () => true,
            },
            filterParams: {
                debounceMs,
                maxNumConditions: 1,
                buttons: ['reset'],
                includeTime: col.type === 'datetime',
                filterOptions: ['equals', 'notEqual', 'lessThan', 'greaterThan', 'inRange', 'blank', 'notBlank'],
            },
        };
    }

    return {
        filter: {
            component: 'agTextColumnFilter',
            doesFilterPass: () => true,
        },
        filterParams: {
            debounceMs,
            maxNumConditions: 1,
            buttons: ['reset'],
            filterOptions: ['contains', 'notContains', 'equals', 'notEqual', 'startsWith', 'endsWith', 'blank', 'notBlank'],
        },
    };
}

export function buildColumnDefs(columns = [], {
    variant = 'index',
    mode = 'paginated',
    qbeVisible = false,
    initialSort = [],
    hostEl = null,
    gridId = 'adasi-grid',
    i18n = {},
    onActionComplete = null,
    onOpenSmartPanel = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    const resolvedVariant = normalizeGridVariant(variant);
    const list = Array.isArray(columns) ? columns : [];
    const sortByCol = new Map();
    if (Array.isArray(initialSort)) {
        initialSort.slice(0, 3).forEach((entry, index) => {
            if (!entry || typeof entry.col !== 'string') return;
            const dir = entry.dir === 'desc' ? 'desc' : (entry.dir === 'asc' ? 'asc' : null);
            if (dir && !sortByCol.has(entry.col)) {
                sortByCol.set(entry.col, { sort: dir, sortIndex: index });
            }
        });
    }

    return list.map((col) => {
        const field = String(col.field || col.colId || '');
        const colId = String(col.colId || field);
        const type = String(col.type || 'text').toLowerCase();
        const isNumeric = type === 'money' || type === 'number' || col.align === 'right' || col.align === 'end';
        const isActions = type === 'actions' || field === 'actions';
        const isOrderQty = type === 'order_qty';

        const cellClasses = [];
        if (resolvedVariant === 'detail' && col.nameColumn === true) {
            cellClasses.push('ui-col-data-name');
        }
        if (isNumeric) {
            cellClasses.push('ui-ag-cell--numeric', 'ui-tabular-nums');
        }
        if (typeof col.cellClass === 'string' && col.cellClass.trim()) {
            cellClasses.push(col.cellClass.trim());
        }

        const headerClasses = [];
        if (isNumeric) {
            headerClasses.push('ui-ag-header--numeric');
        }
        if (typeof col.headerClass === 'string' && col.headerClass.trim()) {
            headerClasses.push(col.headerClass.trim());
        }

        const filterConfig = (isActions || isOrderQty) ? { filter: false, floatingFilter: false } : buildFilterDefForColumn(col, { i18n, doc, mode });
        const initSort = (!isActions && !isOrderQty) ? (sortByCol.get(colId) || sortByCol.get(field) || null) : null;

        return {
            colId,
            field: field || undefined,
            headerName: String(col.headerName || field),
            sortable: (isActions || isOrderQty) ? false : Boolean(col.sortable !== false),
            ...(initSort ? { sort: initSort.sort, sortIndex: initSort.sortIndex } : {}),
            // Server-side sort is authoritative; neutral comparator prevents CSRM re-sorting page rows.
            comparator: () => 0,
            resizable: col.resizable !== false,
            suppressMovable: Boolean(col.suppressMovable || isActions),
            lockPinned: Boolean(col.lockPinned || isActions),
            lockPosition: col.lockPosition || (isActions ? 'right' : undefined),
            pinned: col.pinned || (isActions ? 'right' : undefined),
            hide: Boolean(col.hide),
            ...(col.autoHeight === true || isOrderQty ? { autoHeight: true } : {}),
            width: Number.isFinite(Number(col.width)) ? Number(col.width) : undefined,
            minWidth: Number.isFinite(Number(col.minWidth)) ? Number(col.minWidth) : (isActions ? 132 : (isOrderQty ? 176 : 96)),
            maxWidth: Number.isFinite(Number(col.maxWidth)) ? Number(col.maxWidth) : undefined,
            flex: Number.isFinite(Number(col.flex)) ? Number(col.flex) : undefined,
            cellClass: cellClasses.length ? cellClasses.join(' ') : undefined,
            headerClass: headerClasses.length ? headerClasses.join(' ') : undefined,
            valueGetter: isActions
                ? () => ''
                : (params) => {
                    const cell = resolveCellPayload(params, field);
                    return cell?.formatted ?? cell?.label ?? cell?.raw ?? '';
                },
            cellRenderer: createAgCellRendererClass({
                type: isActions ? 'actions' : type,
                field,
                hostEl,
                gridId,
                i18n,
                onActionComplete,
                onOpenSmartPanel,
                doc,
                win,
                fetchImpl,
            }),
            ...filterConfig,
            floatingFilter: Boolean(qbeVisible && !isActions && !isOrderQty && col.filter),
        };
    });
}
