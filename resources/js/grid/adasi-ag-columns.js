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
import { GRID_TO_AG_OP, createAdasiSelectFloatingFilterClass, resolveColumnFilterType, resolveColumnOperators, withOperatorSymbols } from './adasi-ag-qbe.js';
import { createAdasiStatusMultiFilterClass } from './adasi-ag-status-filter.js';
import {
    LONG_TEXT_AUTO_SIZE_MAX_WIDTH,
    buildAutoSizeColumnLimits,
    buildAutoSizeStrategy,
    isLongTextColumn,
} from './adasi-ag-autosize.js';

export {
    LONG_TEXT_AUTO_SIZE_MAX_WIDTH,
    buildAutoSizeColumnLimits,
    buildAutoSizeStrategy,
    isLongTextColumn,
};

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

export function stripDefaultPinnedColumns(columns = []) {
    if (!Array.isArray(columns)) return [];
    return columns.map((col) => {
        if (!col || typeof col !== 'object') return col;
        const field = String(col.field || col.colId || '');
        const type = String(col.type || 'text').toLowerCase();
        if (type === 'actions' || field === 'actions' || field === 'ag-Grid-SelectionColumn' || field === '__drill') return col;
        const { pinned: _p, lockPinned: _lp, lockPosition: _lpos, ...rest } = col;
        return rest;
    });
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

export function createGridLocaleController({ gridId, columns, columnLabels, columnValueLabels, i18n, getGridApi, hasDirtyInline, syncQbeChips }) {
    let localeText = withOperatorSymbols(i18n.locale) || {};

    function swapColumnLabels(target, expected = columnLabels) {
        const previous = {};
        const applied = {};
        for (const [key, label] of Object.entries(target)) {
            if (!Object.hasOwn(columnLabels, key) || columnLabels[key] !== expected[key] || columnLabels[key] === label) continue;
            previous[key] = columnLabels[key];
            applied[key] = label;
            columnLabels[key] = label;
        }
        if (Object.keys(applied).length) getGridApi()?.refreshHeader?.();
        return () => swapColumnLabels(previous, applied);
    }

    return {
        getLocaleText: ({ key, defaultValue }) => localeText[key] ?? defaultValue,
        preview(localizedDoc) {
            const localizedGrid = localizedDoc?.getElementById?.(gridId);
            if (!localizedGrid) return null;
            return swapColumnLabels(buildColumnDictionaries(readGridConfig(localizedGrid).columns || []).columnLabels);
        },
        commit(event) {
            const localizedDoc = event.detail?.document;
            const localizedGrid = localizedDoc?.getElementById?.(gridId);
            if (!localizedGrid) return;
            Object.assign(i18n, readGridI18n(localizedGrid, localizedDoc));
            localeText = withOperatorSymbols(i18n.locale) || {};
            const translated = buildColumnDictionaries(readGridConfig(localizedGrid).columns || []);
            const previousLabels = { ...columnValueLabels };
            for (const column of columns) {
                const key = String(column.colId || column.field || '');
                const next = translated.columnMetaMap[key];
                if (!next) continue;
                column.headerName = next.headerName;
                columnLabels[key] = translated.columnLabels[key];
                if (Array.isArray(next.filterOptions)) {
                    column.filterOptions = next.filterOptions;
                    columnValueLabels[key] = translated.columnValueLabels[key];
                }
            }

            // Match status text by its machine value; leave business values and grid state intact.
            const api = getGridApi();
            api?.forEachNode?.((node) => {
                for (const [field, cell] of Object.entries(node.data?.cells || {})) {
                    if (cell?.type !== 'status') continue;
                    const raw = String(cell.raw ?? '');
                    const previous = previousLabels[field]?.[raw];
                    const next = columnValueLabels[field]?.[raw];
                    if (previous && next && cell.label === previous) {
                        cell.label = next;
                        if (cell.formatted === previous) cell.formatted = next;
                    }
                }
            });
            api?.refreshHeader?.();
            if (!hasDirtyInline()) api?.refreshCells?.({ force: true });
            syncQbeChips();
        },
    };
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
        const isOpenPopover = (() => {
            try {
                if (target.closest('[popover]:popover-open')) return true;
            } catch {
                // Older environments without :popover-open selector support.
            }
            return Boolean(target.closest('[data-adasi-select-popover][data-ui-select-open="true"]'));
        })();

        if (isOpenPopover) {
            return POPOVER_PASSTHROUGH_KEYS.has(event.key);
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
        if (
            event.key !== 'Enter'
            && event.key !== 'F2'
            && event.key !== 'Tab'
            && event.key !== ' '
            && !event.ctrlKey
            && !event.metaKey
            && !event.altKey
            && !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown', 'Escape'].includes(event.key)
            && params?.colDef?.inline?.editable === true
        ) {
            // Prevent printable command-mode shortcuts (j/k/s/e/z/f/etc.) or Backspace/Del from auto-starting AG Grid edit mode.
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

/**
 * Prevent AG Grid header/floating-filter key navigation (`AbstractHeaderCellCtrl`) from intercepting
 * combobox/listbox navigation keys inside QBE `AdasiSelect` triggers and open popovers.
 * `Tab` still falls through to AG Grid so horizontal stepping between QBE columns works seamlessly.
 */
export function suppressGridHeaderKeyboardEvent(params) {
    const event = params?.event;
    if (!event) return false;

    const target = event.target;
    if (!target || typeof target.closest !== 'function') return false;

    const isOpenPopover = (() => {
        try {
            if (target.closest('[popover]:popover-open')) return true;
        } catch {
            // Older environments without :popover-open selector support.
        }
        return Boolean(target.closest('[data-adasi-select-popover][data-ui-select-open="true"], .ui-ag-operator-menu[data-ui-op-menu-open="true"], [data-ui-status-filter-open="true"]'));
    })();

    const selectTrigger = target.closest('.ui-custom-select__trigger');
    const statusTrigger = target.closest('.ui-ag-status-filter__trigger');
    const opTrigger = target.closest('.ag-floating-filter-button-button');
    const isOpenSelectTrigger = Boolean(
        selectTrigger?.getAttribute?.('data-ui-select-open') === 'true'
        || statusTrigger?.getAttribute?.('data-ui-status-filter-open') === 'true'
    );
    const isPrintable = typeof event.key === 'string' && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey;

    if (isOpenPopover || isOpenSelectTrigger) {
        if (event.key === 'Tab') return false;
        return POPOVER_PASSTHROUGH_KEYS.has(event.key) || isPrintable;
    }

    if (opTrigger && (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter' || event.key === ' ')) {
        return true;
    }

    if (selectTrigger || statusTrigger) {
        if (
            event.key === 'ArrowDown'
            || event.key === 'ArrowUp'
            || event.key === 'Home'
            || event.key === 'End'
            || event.key === 'Enter'
            || event.key === ' '
        ) {
            return true;
        }
        return isPrintable;
    }

    return false;
}

export const MIN_DATE_QBE_WIDTH = 196;
export const MIN_QBE_INPUT_WIDTH = 140;

/**
 * Text/number QBE filters commit on Enter (AG Grid applies a floating filter only on Enter when the
 * parent filter has an Apply button) or on blur (`bindQbeCommitOnBlur` in adasi-ag-grid.js), never
 * while the user is still typing. Date filters keep committing when a date is picked.
 */
export const QBE_COMMIT_BUTTONS = Object.freeze(['apply', 'reset']);

function buildFilterDefForColumn(col, { hostEl, i18n, doc, win, mode = 'paginated' }) {
    const filterType = resolveColumnFilterType(col);
    if (!filterType) return { filter: false, floatingFilter: false };

    const debounceMs = mode === 'infinite' ? 300 : 0;
    const textPlaceholder = i18n?.qbe?.text_placeholder || i18n?.locale?.filterOoo || 'Filter...';
    const numberPlaceholder = i18n?.qbe?.number_placeholder || i18n?.locale?.filterOoo || 'Filter...';
    const restrictedGridOps = Array.isArray(col.operators) && col.operators.length > 0
        ? resolveColumnOperators(col)
        : null;
    const toAgFilterOptions = (defaults) => {
        if (!restrictedGridOps || restrictedGridOps.length === 0) return defaults;
        const mapped = restrictedGridOps.map((op) => GRID_TO_AG_OP[op]).filter(Boolean);
        return mapped.length > 0 ? mapped : defaults;
    };

    if (filterType === 'select') {
        const colType = String(col.type || 'text').toLowerCase();
        const options = Array.isArray(col.filterOptions) ? col.filterOptions : [];
        const floatingFilterComponent = colType === 'status'
            ? createAdasiStatusMultiFilterClass({ hostEl, i18n, doc, win })
            : createAdasiSelectFloatingFilterClass({ hostEl, i18n, doc });
        return {
            filter: {
                component: 'agTextColumnFilter',
                doesFilterPass: () => true,
            },
            suppressFloatingFilterButton: true,
            suppressHeaderFilterButton: true,
            floatingFilterComponent,
            floatingFilterComponentParams: {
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
            suppressHeaderFilterButton: true,
            floatingFilterComponentParams: {
                filterPlaceholder: numberPlaceholder,
            },
            filterParams: {
                maxNumConditions: 1,
                buttons: [...QBE_COMMIT_BUTTONS],
                closeOnApply: true,
                filterOptions: toAgFilterOptions(['equals', 'notEqual', 'greaterThan', 'greaterThanOrEqual', 'lessThan', 'lessThanOrEqual', 'inRange', 'blank', 'notBlank']),
            },
        };
    }

    if (filterType === 'date') {
        return {
            filter: {
                component: 'agDateColumnFilter',
                doesFilterPass: () => true,
            },
            suppressHeaderFilterButton: true,
            filterParams: {
                debounceMs,
                maxNumConditions: 1,
                buttons: ['reset'],
                includeTime: false,
                filterOptions: toAgFilterOptions(['equals', 'notEqual', 'lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual', 'inRange', 'blank', 'notBlank']),
            },
        };
    }

    return {
        filter: {
            component: 'agTextColumnFilter',
            doesFilterPass: () => true,
        },
        suppressHeaderFilterButton: true,
        floatingFilterComponentParams: {
            filterPlaceholder: textPlaceholder,
        },
        filterParams: {
            maxNumConditions: 1,
            buttons: [...QBE_COMMIT_BUTTONS],
            closeOnApply: true,
            filterOptions: toAgFilterOptions(['contains', 'notContains', 'equals', 'notEqual', 'startsWith', 'endsWith', 'blank', 'notBlank']),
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
    skipActionKeys = [],
    hideActionsColumn = false,
    demotePrimaryLink = false,
    drillKey = null,
    inlineController = null,
} = {}) {
    const resolvedVariant = normalizeGridVariant(variant);
    const rawList = Array.isArray(columns) ? columns : [];
    const list = hideActionsColumn
        ? rawList.filter((col) => {
            const field = String(col?.field || col?.colId || '');
            const type = String(col?.type || 'text').toLowerCase();
            return type !== 'actions' && field !== 'actions';
        })
        : rawList;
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
        const inlineCfg = col?.inline && typeof col.inline === 'object' && col.inline.editable === true ? col.inline : null;
        if (inlineCfg) {
            headerClasses.push('ui-ag-header--inline-editable');
            if (inlineCfg.required) {
                headerClasses.push('ui-ag-header--inline-required');
            }
        }
        if (typeof col.headerClass === 'string' && col.headerClass.trim()) {
            headerClasses.push(col.headerClass.trim());
        }

        const isFilterable = !isActions && !isOrderQty && Boolean(col.filter);
        const resolvedFilterType = isFilterable ? resolveColumnFilterType(col) : null;
        const isDateQbe = resolvedFilterType === 'date';
        const isInputQbe = resolvedFilterType === 'text' || resolvedFilterType === 'number';
        // Apply QBE width floors only when the filter row is open so collapsed grids shrink-fit dates cleanly.
        const qbeMinFloor = qbeVisible ? (isDateQbe ? MIN_DATE_QBE_WIDTH : (isInputQbe ? MIN_QBE_INPUT_WIDTH : 0)) : 0;
        const filterConfig = (isActions || isOrderQty) ? { filter: false, floatingFilter: false } : buildFilterDefForColumn(col, { hostEl, i18n, doc, win, mode });
        const initSort = (!isActions && !isOrderQty) ? (sortByCol.get(colId) || sortByCol.get(field) || null) : null;
        const explicitWidth = Number.isFinite(Number(col.width)) ? Number(col.width) : undefined;
        const explicitMinWidth = Number.isFinite(Number(col.minWidth)) ? Number(col.minWidth) : undefined;
        const baseMinWidth = explicitMinWidth ?? (isActions ? 132 : (isOrderQty ? 176 : 96));
        const resolvedMinWidth = qbeMinFloor > 0 ? Math.max(baseMinWidth, qbeMinFloor) : baseMinWidth;
        const resolvedWidth = explicitWidth !== undefined
            ? (qbeMinFloor > 0 ? Math.max(explicitWidth, qbeMinFloor) : explicitWidth)
            : undefined;

        const heatClassRules = col.heatScale === true
            ? {
                'ui-heat-1': (params) => Number(resolveCellPayload(params, field)?.heat_bucket) === 1,
                'ui-heat-2': (params) => Number(resolveCellPayload(params, field)?.heat_bucket) === 2,
                'ui-heat-3': (params) => Number(resolveCellPayload(params, field)?.heat_bucket) === 3,
                'ui-heat-4': (params) => Number(resolveCellPayload(params, field)?.heat_bucket) === 4,
                'ui-heat-5': (params) => Number(resolveCellPayload(params, field)?.heat_bucket) === 5,
            }
            : null;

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
            width: resolvedWidth,
            minWidth: resolvedMinWidth,
            // Long-text 350px cap lives in autoSizeStrategy.columnLimits so user drag-resize stays unlocked.
            maxWidth: Number.isFinite(Number(col.maxWidth)) && Number(col.maxWidth) > 0 ? Number(col.maxWidth) : undefined,
            cellClass: cellClasses.length ? cellClasses.join(' ') : undefined,
            headerClass: headerClasses.length ? headerClasses.join(' ') : undefined,
            valueGetter: isActions
                ? () => ''
                : (params) => {
                    const rowId = params?.data?.id !== undefined && params?.data?.id !== null ? String(params.data.id) : '';
                    const baseCell = resolveCellPayload(params, field);
                    const cell = inlineController ? inlineController.buildDraftCellOverlay(rowId, colId, baseCell).cell : baseCell;
                    return cell?.formatted ?? cell?.label ?? cell?.raw ?? '';
                },
            ...(inlineCfg && inlineController ? {
                inline: inlineCfg,
                editable: (params) => Boolean(!params?.node?.rowPinned && inlineController.isCellEditable(params?.data?.id, colId)),
                cellEditor: ({ number: 'adasiInlineNumber', decimal: 'adasiInlineNumber', select: 'adasiInlineSelect', date: 'adasiInlineDate' }[inlineCfg.editor] || 'adasiInlineText'),
                cellEditorParams: () => ({
                    inlineConfig: inlineCfg,
                    getInitialEditValue: (rId, cKey) => inlineController.getValue(rId, cKey),
                    getCellError: (rId, cKey) => inlineController.getCellError(rId, cKey),
                    getBaselineMeta: (rId) => inlineController.getBaselineMeta(rId),
                }),
                valueSetter: (params) => {
                    inlineController.onCellValueCommitted({
                        rowId: params?.data?.id !== undefined && params?.data?.id !== null ? String(params.data.id) : '',
                        colKey: colId,
                        newValue: params?.newValue,
                    });
                    return false;
                },
                cellClassRules: {
                    ...(heatClassRules || {}),
                    'ui-ag-cell--editable': (params) => Boolean(!params?.node?.rowPinned && inlineController.isCellEditable(params?.data?.id, colId)),
                    'ui-ag-cell--editable-select': (params) => Boolean(!params?.node?.rowPinned && inlineCfg.editor === 'select' && inlineController.isCellEditable(params?.data?.id, colId)),
                    'ui-ag-cell--dirty': (params) => Boolean(!params?.node?.rowPinned && inlineController.isCellDirty(params?.data?.id, colId)),
                    'ui-ag-cell--inline-error': (params) => Boolean(!params?.node?.rowPinned && inlineController.getCellError(params?.data?.id, colId)),
                    'ui-ag-cell--inline-conflict': (params) => Boolean(!params?.node?.rowPinned && inlineController.getRowErrors(params?.data?.id)?.type === 'conflict'),
                    'ui-ag-cell--inline-readonly': (params) => Boolean(!params?.node?.rowPinned && !inlineController.isCellEditable(params?.data?.id, colId)),
                },
            } : (inlineController ? {
                cellClassRules: {
                    ...(heatClassRules || {}),
                    'ui-ag-cell--inline-readonly': (params) => Boolean(!params?.node?.rowPinned),
                },
            } : (heatClassRules ? { cellClassRules: heatClassRules } : {}))),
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
                skipActionKeys: isActions ? skipActionKeys : [],
                demotePrimaryLink,
                drillKey,
                inlineController,
            }),
            ...filterConfig,
            ...(!isFilterable ? { floatingFilter: false } : {}),
        };
    });
}
