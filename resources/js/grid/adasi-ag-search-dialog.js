/**
 * Adapter bridging `<x-ui.ag-grid>` columns & QBE state with the shared Infor LN Search Modal.
 *
 * Keeps `adasi-ag-grid.js` and `adasi-ag-commands.js` concise (<800 lines) while supporting
 * column-specific exact/contains search and All Fields keyword search uniformly.
 */

import { resolveColumnFilterType, serializeGridQueryParams } from './adasi-ag-qbe.js';
import { gridCriterionToAgModel } from './adasi-ag-filter-model.js';
import { isSameOriginGridUrl } from './adasi-ag-dom.js';
import { resolveCellPayload } from './adasi-ag-renderers.js';
import { normalizeZoomCellText } from '../infor-search-zoom.js';

const SKIP_FIELDS = new Set(['ag-Grid-SelectionColumn', '__drill', 'actions']);

/**
 * Extract Search-by field descriptors from grid column definitions in display order.
 */
export function buildGridSearchFields(columns = [], { localMode = false } = {}) {
    if (!Array.isArray(columns)) return [];
    const fields = [];
    const seen = new Set();

    for (const col of columns) {
        if (!col || typeof col !== 'object') continue;
        const key = String(col.field || col.colId || '').trim();
        const colType = String(col.type || 'text').toLowerCase();
        if (!key || SKIP_FIELDS.has(key) || colType === 'actions' || col.hide === true) continue;
        if (seen.has(key)) continue;

        const filterType = resolveColumnFilterType(col);
        const supportsExact = Boolean(filterType);
        const canSearch = supportsExact || col.searchable === true || localMode;
        if (!canSearch) continue;

        seen.add(key);
        const options = Array.isArray(col.filterOptions) ? col.filterOptions : [];
        let inputType = 'text';
        if (options.length > 0) {
            inputType = 'select';
        } else if (filterType === 'date' || colType === 'date' || colType === 'datetime') {
            inputType = 'date';
        } else if (filterType === 'number' || colType === 'number' || colType === 'money') {
            inputType = 'number';
        }

        fields.push({
            key,
            label: String(col.headerName || key).trim() || key,
            type: inputType,
            options,
            supportsExact,
        });
    }

    return fields;
}

/**
 * Determine initial operator for a column when "Exact Match" is unchecked vs checked.
 */
export function resolveGridSearchOperator(colMeta = {}, exact = false) {
    if (exact) return 'eq';
    const filterType = resolveColumnFilterType(colMeta);
    if (filterType === 'number' || filterType === 'date' || filterType === 'select') {
        return 'eq';
    }
    return 'contains';
}

/**
 * Derive initial modal field/value/exact state from the grid's active query state.
 */
export function resolveInitialGridSearchState({ queryState = {}, fields = [], lastFieldKey = null } = {}) {
    const validKeys = new Set(fields.map((f) => f.key));
    const search = String(queryState?.search || '').trim();
    const filters = queryState?.filters && typeof queryState.filters === 'object' ? queryState.filters : {};

    if (search !== '' && (!lastFieldKey || lastFieldKey === '__all__')) {
        return { field: '__all__', value: search, exact: false };
    }

    if (lastFieldKey && lastFieldKey !== '__all__' && validKeys.has(lastFieldKey)) {
        const crit = filters[lastFieldKey];
        if (crit && typeof crit === 'object') {
            const val = crit.op === 'in' && Array.isArray(crit.values)
                ? String(crit.values[0] || '')
                : String(crit.val || '');
            return { field: lastFieldKey, value: val, exact: crit.op === 'eq' };
        }
    }

    for (const [colKey, crit] of Object.entries(filters)) {
        if (!validKeys.has(colKey) || !crit || typeof crit !== 'object') continue;
        if (crit.op === 'empty' || crit.op === 'not_empty' || crit.op === 'between') continue;
        const val = crit.op === 'in' && Array.isArray(crit.values)
            ? String(crit.values[0] || '')
            : String(crit.val || '');
        if (val !== '') {
            return { field: colKey, value: val, exact: crit.op === 'eq' };
        }
    }

    if (search !== '') {
        return { field: '__all__', value: search, exact: false };
    }

    return { field: '__all__', value: '', exact: false };
}

/**
 * Apply or clear a single column search criterion into AG Grid's FilterModel (or headless state).
 */
export function applyGridColumnSearchFilter({
    colKey,
    criterion = null,
    gridApi = null,
    columnMetaMap = {},
    pendingOperators = null,
    state,
    syncQbeChips = () => {},
    persistViewLayout = () => {},
    reloadIfReady = () => {},
} = {}) {
    pendingOperators?.delete?.(colKey);
    const colMeta = columnMetaMap[colKey] || {};
    const agModel = { ...(gridApi?.getFilterModel?.() || {}) };
    if (!criterion) {
        delete agModel[colKey];
    } else {
        const entry = gridCriterionToAgModel(criterion, colMeta);
        if (!entry) return;
        agModel[colKey] = entry;
    }
    if (gridApi?.setFilterModel) {
        gridApi.setFilterModel(Object.keys(agModel).length > 0 ? agModel : null);
    } else if (state) {
        if (criterion) state.filters = { ...state.filters, [colKey]: criterion };
        else { const next = { ...state.filters }; delete next[colKey]; state.filters = next; }
        syncQbeChips();
        persistViewLayout();
        void reloadIfReady({ resetPage: true });
    }
}

/**
 * Clear external filter bar, search modal input, QBE filter model, and reload the grid.
 */
export function clearGridAllFiltersAndSearch({
    container,
    filterBarEl,
    state,
    pendingOperators,
    gridApi,
    mode,
    transport,
    win,
    resetExternalFilterBarFields,
    readExternalFilterBarState,
    syncQbeChips,
    syncEmptyState,
    setSuppressFilterChanged,
} = {}) {
    if (state.qbeTimer) {
        clearTimeout(state.qbeTimer);
        state.qbeTimer = null;
    }
    if (filterBarEl) {
        state.resettingExternal = true;
        try {
            resetExternalFilterBarFields(filterBarEl, win);
        } finally {
            state.resettingExternal = false;
        }
        const preservedState = readExternalFilterBarState(filterBarEl);
        state.search = preservedState.search;
        state.extraParams = preservedState.extraParams;
    } else {
        state.search = '';
    }
    const dialogFindInput = container?.querySelector?.('[data-adasi-grid-find-input]');
    if (dialogFindInput) dialogFindInput.value = '';

    const hadAgFilters = Boolean(gridApi && Object.keys(gridApi.getFilterModel?.() || {}).length > 0);
    pendingOperators?.clear?.();
    state.filters = {};
    state.page = 1;
    syncQbeChips();

    if (mode === 'infinite') {
        syncEmptyState(false);
        if (hadAgFilters) {
            transport.abortInfiniteGeneration();
            gridApi?.setFilterModel?.(null);
        } else {
            void transport.reload({ resetPage: true });
        }
        return;
    }

    setSuppressFilterChanged(true);
    try {
        gridApi?.setFilterModel?.(null);
    } finally {
        setSuppressFilterChanged(false);
    }
    void transport.reload({ resetPage: true });
}

function readGridRowFieldValue(row, colKey, colMeta = {}) {
    const payload = resolveCellPayload({ data: row }, colKey);
    if (!payload) return '';
    const colType = String(colMeta.type || '').toLowerCase();
    const hasSelect = Array.isArray(colMeta.filterOptions) && colMeta.filterOptions.length > 0;
    if ((colType === 'number' || colType === 'money' || colType === 'date' || colType === 'datetime' || colType === 'status' || hasSelect) && payload.raw !== null && payload.raw !== undefined) {
        const rawText = normalizeZoomCellText(payload.raw);
        if (rawText) return rawText;
    }
    return normalizeZoomCellText(payload.formatted) || normalizeZoomCellText(payload.raw);
}

function readGridDisplayCell(row, colKey) {
    const payload = resolveCellPayload({ data: row }, colKey);
    if (!payload) return '';
    return normalizeZoomCellText(payload.formatted) || normalizeZoomCellText(payload.label) || normalizeZoomCellText(payload.raw);
}

function resolveZoomFilterType(col, hasSelect) {
    const colType = String(col?.type || 'text').toLowerCase();
    const declaredFilter = col?.filter === true ? '' : String(col?.filter || '').toLowerCase();
    if (colType === 'status' || declaredFilter === 'status') return hasSelect ? 'status' : 'text';
    if (hasSelect || declaredFilter === 'select') return 'select';
    if (colType === 'date' || colType === 'datetime' || declaredFilter === 'date') return 'date';
    if (colType === 'number' || colType === 'money' || declaredFilter === 'number') return 'number';
    return 'text';
}

function resolveCanonicalSelectValue(rawText, colMeta = {}) {
    const needle = String(rawText ?? '').trim().toLowerCase();
    if (!needle) return '';
    const opts = Array.isArray(colMeta?.filterOptions) ? colMeta.filterOptions : [];
    const hit = opts.find((opt) => {
        if (!opt || typeof opt !== 'object') return false;
        return String(opt.value ?? '').trim().toLowerCase() === needle
            || String(opt.label ?? '').trim().toLowerCase() === needle;
    });
    return hit ? String(hit.value) : String(rawText).trim();
}

/**
 * Create a Zoom data fetcher for `<x-ui.ag-grid>` returning `{ columns, rows }` compatible with
 * the `#adasiLookupModal`-styled multi-column Zoom window.
 */
export function buildAgGridZoomItemsFetcher({ controller, isLocalFind = false, win = null } = {}) {
    return async ({ field, query = '', filters: zoomFilters = {}, search: zoomSearch = '', sortCol = '', sortDir = 'asc', signal } = {}) => {
        const meta = controller?.getSearchMeta?.() || {};
        const columns = Array.isArray(meta.columns) ? meta.columns : [];
        const columnMetaMap = meta.columnMetaMap && typeof meta.columnMetaMap === 'object' ? meta.columnMetaMap : {};
        const displayCols = columns.filter((col) => {
            const key = String(col?.colId || col?.field || '').trim();
            const type = String(col?.type || 'text').toLowerCase();
            return key && !SKIP_FIELDS.has(key) && type !== 'actions' && col?.hide !== true;
        });

        const zoomColumns = displayCols.map((col, idx) => {
            const key = String(col.colId || col.field || '');
            const colType = String(col.type || 'text').toLowerCase();
            const hasSelect = Array.isArray(col.filterOptions) && col.filterOptions.length > 0;
            return {
                key,
                label: String(col.headerName || key).trim() || key,
                type: colType,
                filterable: true,
                sortable: true,
                filter_type: resolveZoomFilterType(col, hasSelect),
                filter_options: hasSelect ? col.filterOptions : [],
                align: (colType === 'number' || colType === 'money') ? 'right' : 'left',
                width: col.width || ((colType === 'number' || colType === 'money') ? 130 : (colType === 'date' || colType === 'datetime' ? 190 : 170)),
                grow: idx === displayCols.length - 1 || colType === 'text' || colType === 'link',
            };
        });

        let rawRows = [];
        const dataUrl = String(meta.dataUrl || '').trim();
        const resolvedWin = win ?? (typeof window !== 'undefined' ? window : null);
        const fetchFn = meta.fetchFn || resolvedWin?.fetch?.bind(resolvedWin);
        if (dataUrl && !isLocalFind) {
            if (!isSameOriginGridUrl(dataUrl, resolvedWin)) {
                throw new Error('Invalid grid URL');
            }
            if (typeof fetchFn !== 'function') {
                throw new Error('Grid fetch unavailable');
            }
            const serverFilters = {};
            const mergedFilters = zoomFilters && typeof zoomFilters === 'object' ? { ...zoomFilters } : {};
            const fallbackQ = normalizeZoomCellText(query);
            if (field && field !== '__all__' && fallbackQ && !mergedFilters[field]) {
                mergedFilters[field] = fallbackQ;
            }
            for (const [colKey, rawVal] of Object.entries(mergedFilters)) {
                const colMeta = columnMetaMap[colKey] || {};
                const hasSelect = Array.isArray(colMeta.filterOptions) && colMeta.filterOptions.length > 0;
                const zoomFilterType = resolveZoomFilterType(colMeta, hasSelect);
                if (Array.isArray(rawVal)) {
                    const cleanArr = rawVal.map((v) => String(v ?? '').trim()).filter(Boolean);
                    if (cleanArr.length === 1) serverFilters[colKey] = { op: 'eq', val: cleanArr[0] };
                    else if (cleanArr.length > 1) serverFilters[colKey] = { op: 'in', values: cleanArr };
                    continue;
                }
                if (rawVal && typeof rawVal === 'object') {
                    const critOp = String(rawVal.op ?? '').trim();
                    if (critOp === 'empty' || critOp === 'not_empty') {
                        serverFilters[colKey] = { op: critOp };
                        continue;
                    }
                    if (critOp === 'in' && Array.isArray(rawVal.values)) {
                        const cleanArr = rawVal.values.map((v) => String(v ?? '').trim()).filter(Boolean);
                        if (cleanArr.length === 1) serverFilters[colKey] = { op: 'eq', val: cleanArr[0] };
                        else if (cleanArr.length > 1) serverFilters[colKey] = { op: 'in', values: cleanArr };
                        continue;
                    }
                    const critVal = normalizeZoomCellText(rawVal.val);
                    if (!critVal) continue;
                    if (critOp === 'between') {
                        const critValTo = normalizeZoomCellText(rawVal.val_to);
                        if (!critValTo) continue;
                        if (zoomFilterType === 'date' && (!/^\d{4}-\d{2}-\d{2}$/.test(critVal) || !/^\d{4}-\d{2}-\d{2}$/.test(critValTo))) {
                            continue;
                        }
                        if (zoomFilterType === 'number' && (!/^-?\d+(?:\.\d+)?$/.test(critVal) || !/^-?\d+(?:\.\d+)?$/.test(critValTo))) {
                            continue;
                        }
                        serverFilters[colKey] = { op: 'between', val: critVal, val_to: critValTo };
                        continue;
                    }
                    if (zoomFilterType === 'date') {
                        if (/^\d{4}-\d{2}-\d{2}$/.test(critVal)) {
                            serverFilters[colKey] = { op: critOp || 'eq', val: critVal };
                        }
                        continue;
                    }
                    if (hasSelect) {
                        const canonical = resolveCanonicalSelectValue(critVal, colMeta);
                        if (canonical) serverFilters[colKey] = { op: critOp || 'eq', val: canonical };
                        continue;
                    }
                    if (zoomFilterType === 'select') {
                        continue;
                    }
                    const finalOp = critOp || resolveGridSearchOperator(colMeta, false);
                    if (zoomFilterType === 'number' && !/^-?\d+(?:\.\d+)?$/.test(critVal)) {
                        continue;
                    }
                    serverFilters[colKey] = { op: finalOp, val: critVal };
                    continue;
                }
                const vText = normalizeZoomCellText(rawVal);
                if (!vText) continue;
                if (zoomFilterType === 'date') {
                    if (/^\d{4}-\d{2}-\d{2}$/.test(vText)) {
                        serverFilters[colKey] = { op: 'eq', val: vText };
                    }
                    continue;
                }
                if (hasSelect) {
                    const canonical = resolveCanonicalSelectValue(vText, colMeta);
                    if (canonical) serverFilters[colKey] = { op: 'eq', val: canonical };
                    continue;
                }
                if (zoomFilterType === 'select') {
                    continue;
                }
                const op = resolveGridSearchOperator(colMeta, false);
                if (op !== 'eq' || /^-?\d+(?:\.\d+)?$/.test(vText)) {
                    serverFilters[colKey] = { op, val: vText };
                }
            }

            const searchStr = field === '__all__'
                ? normalizeZoomCellText(zoomSearch || fallbackQ)
                : '';

            const params = serializeGridQueryParams({
                mode: 'paginated',
                page: 1,
                perPage: 100,
                sort: sortCol ? [{ col: sortCol, dir: sortDir }] : (Array.isArray(meta.state?.sort) ? meta.state.sort : []),
                filters: serverFilters,
                search: searchStr,
                extraParams: meta.state?.extraParams || {},
            });
            const sep = dataUrl.includes('?') ? '&' : '?';
            const res = await fetchFn(`${dataUrl}${sep}${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal,
            });
            if (res.status === 401 || res.status === 419) {
                resolvedWin?.AdasiSessionSync?.handleActionResponse?.(res);
                throw Object.assign(new Error('session'), { name: 'AbortError' });
            }
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const payload = await res.json();
            if (
                !payload
                || typeof payload !== 'object'
                || Array.isArray(payload)
                || !Array.isArray(payload.data)
                || !payload.data.every((item) => item !== null && typeof item === 'object' && !Array.isArray(item))
            ) {
                throw new Error('Invalid grid response');
            }
            rawRows = payload.data;
        } else {
            controller?.api?.forEachNode?.((node) => {
                if (node && !node.rowPinned && node.data) rawRows.push(node.data);
            });
        }

        const primaryKey = zoomColumns[0]?.key || '';
        const rows = rawRows.map((row) => {
            const cells = {};
            const rawCells = {};
            const cellMeta = {};
            for (const col of zoomColumns) {
                const payload = resolveCellPayload({ data: row }, col.key);
                cells[col.key] = readGridDisplayCell(row, col.key);
                rawCells[col.key] = readGridRowFieldValue(row, col.key, columnMetaMap[col.key] || {});
                if (payload && (col.type === 'status' || payload.type === 'status' || payload.tone)) {
                    cellMeta[col.key] = {
                        type: col.type === 'status' ? 'status' : (payload.type || 'status'),
                        tone: payload.tone || null,
                        icon: payload.icon || null,
                        label: payload.label || cells[col.key] || '',
                        tooltip: payload.tooltip || null,
                    };
                }
            }
            let targetVal = '';
            if (!field || field === '__all__') {
                if (primaryKey) targetVal = rawCells[primaryKey] || cells[primaryKey] || '';
                if (!targetVal) {
                    for (const col of zoomColumns) {
                        const candidate = rawCells[col.key] || cells[col.key] || '';
                        if (candidate) { targetVal = candidate; break; }
                    }
                }
            } else {
                targetVal = rawCells[field] || cells[field] || '';
            }
            return {
                value: targetVal,
                label: cells[primaryKey] || targetVal,
                cells,
                rawCells,
                cellMeta,
            };
        });

        return { columns: zoomColumns, rows };
    };
}
