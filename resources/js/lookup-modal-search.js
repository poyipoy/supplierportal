/**
 * Search dialog wiring for `<x-ui.lookup-modal>` (`<x-ui.infor-search-dialog id="adasiLookupSearchDialog">`).
 *
 * Extracted from `lookup-modal.js` so the main modal orchestrator remains concise (<800 lines).
 */

import { createInforSearchDialog } from './infor-search-dialog.js';
import { buildLookupQueryUrl, buildLookupSearchFields, isSafeLookupUrl, renderLookupSearchChip } from './lookup-modal-helpers.js';
import { normalizeZoomCellText } from './infor-search-zoom.js';
import { createZoomOperatorMenuController, isZoomCriterionActive, normalizeZoomCriterion } from './zoom-operator-menu.js';

export function syncLookupSearchUi({
    searchToggle,
    searchChipsEl,
    state,
    i18n,
    reload,
    syncToolbarAndStatus,
} = {}) {
    const fieldCrit = state.lastSearchField !== '__all__'
        ? normalizeZoomCriterion(state.filters[state.lastSearchField])
        : null;
    const searchPressed = state.search.trim() !== '' || Boolean(fieldCrit && (fieldCrit.val || isZoomCriterionActive(fieldCrit)));
    searchToggle?.setAttribute('aria-pressed', searchPressed ? 'true' : 'false');
    renderLookupSearchChip(searchChipsEl, state.search, i18n, () => {
        state.search = '';
        syncToolbarAndStatus();
        void reload();
        searchToggle?.focus?.();
    });
}

export function createLookupSearchController({
    modalEl,
    searchDialogEl,
    titleEl,
    state,
    i18n,
    renderHeader,
    syncToolbarAndStatus,
    reload,
} = {}) {
    if (!searchDialogEl) return null;

    return createInforSearchDialog({
        dialogEl: searchDialogEl,
        getTitle: () => titleEl?.textContent || i18n.default_title || 'Browse',
        getFields: () => buildLookupSearchFields(state.columns),
        getInitialState: () => {
            const fields = buildLookupSearchFields(state.columns);
            if (state.lastSearchField !== '__all__' && fields.some((f) => f.key === state.lastSearchField)) {
                const crit = normalizeZoomCriterion(state.filters[state.lastSearchField]);
                const val = crit?.val || '';
                if (val !== '') {
                    return { field: state.lastSearchField, value: val, exact: state.exactCols.has(state.lastSearchField) || crit?.op === 'eq' };
                }
            }
            if (state.search.trim() !== '') {
                return { field: '__all__', value: state.search.trim(), exact: false };
            }
            for (const field of fields) {
                const crit = normalizeZoomCriterion(state.filters[field.key]);
                const val = crit?.val || '';
                if (val !== '') {
                    return { field: field.key, value: val, exact: state.exactCols.has(field.key) || crit?.op === 'eq' };
                }
            }
            return { field: '__all__', value: '', exact: false };
        },
        onApply: ({ field, value, exact }) => {
            state.lastSearchField = field;
            if (field === '__all__') {
                state.search = value;
            } else if (value === '') {
                delete state.filters[field];
                state.exactCols.delete(field);
                state.pendingOps?.delete?.(field);
                renderHeader();
            } else {
                state.filters[field] = { op: exact ? 'eq' : 'contains', val: value };
                state.exactCols.delete(field);
                state.pendingOps?.delete?.(field);
                renderHeader();
            }
            syncToolbarAndStatus();
            void reload();
        },
        getZoomItems: async ({ field, query = '', filters: zoomFilters = {}, search: zoomSearch = '', sortCol = '', sortDir = 'asc', signal } = {}) => {
            const visibleCols = (Array.isArray(state.columns) ? state.columns : []).filter((col) => col && col.key);
            const primaryKey = visibleCols[0]?.key || '';
            let rawRows = Array.isArray(state.rows) ? state.rows : [];
            const winObj = typeof window !== 'undefined' ? window : null;
            const fetchImpl = winObj?.fetch?.bind(winObj) || (typeof fetch === 'function' ? fetch : null);
            if (state.url) {
                if (!isSafeLookupUrl(state.url, winObj)) {
                    throw new Error('Invalid lookup URL');
                }
                if (!fetchImpl) {
                    throw new Error('Lookup fetch unavailable');
                }
                const cleanFilters = {};
                Object.entries(zoomFilters || {}).forEach(([k, v]) => {
                    if (Array.isArray(v)) {
                        const items = v.map((entry) => normalizeZoomCellText(entry)).filter(Boolean);
                        if (items.length === 1) cleanFilters[k] = { op: 'eq', val: items[0] };
                        else if (items.length > 1) cleanFilters[k] = { op: 'in', values: items };
                        return;
                    }
                    if (v && typeof v === 'object') {
                        const norm = normalizeZoomCriterion(v);
                        if (norm) cleanFilters[k] = norm;
                        return;
                    }
                    const txt = normalizeZoomCellText(v);
                    if (txt) cleanFilters[k] = txt;
                });
                const qText = normalizeZoomCellText(query);
                const hasFieldZoomFilter = zoomFilters && typeof zoomFilters === 'object' && Object.prototype.hasOwnProperty.call(zoomFilters, field);
                if (field && field !== '__all__' && qText && !hasFieldZoomFilter) {
                    cleanFilters[field] = qText;
                }
                const searchStr = field === '__all__' ? normalizeZoomCellText(zoomSearch || qText) : '';
                const reqUrl = buildLookupQueryUrl(state.url, {
                    search: searchStr,
                    filters: cleanFilters,
                    exactCols: new Set(),
                    sortCol: sortCol || state.sortCol,
                    sortDir: sortCol ? sortDir : state.sortDir,
                    page: 1,
                    perPage: 50,
                    context: state.context,
                    valueKey: state.valueKey,
                    exclude: state.exclude,
                });
                if (!isSafeLookupUrl(reqUrl, winObj)) {
                    throw new Error('Invalid lookup URL');
                }
                let res;
                try {
                    res = await fetchImpl(reqUrl, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                        signal,
                    });
                } catch (err) {
                    if (err?.name === 'AbortError') throw err;
                    if (!rawRows.length) throw err;
                    res = null;
                }
                if (res) {
                    if (res.status === 401 || res.status === 419) {
                        winObj?.AdasiSessionSync?.handleActionResponse?.(res);
                        throw Object.assign(new Error('session'), { name: 'AbortError' });
                    }
                    if (!res.ok) throw new Error(`HTTP ${res.status}`);
                    const payload = await res.json();
                    if (
                        !payload
                        || typeof payload !== 'object'
                        || Array.isArray(payload)
                        || !Array.isArray(payload.rows)
                        || !payload.rows.every((item) => item !== null && typeof item === 'object' && !Array.isArray(item))
                    ) {
                        throw new Error('Invalid lookup response');
                    }
                    rawRows = payload.rows;
                }
            }
            const rows = rawRows.map((row) => {
                const targetVal = (!field || field === '__all__')
                    ? ((primaryKey ? normalizeZoomCellText(row?.cells?.[primaryKey]) : '')
                        || normalizeZoomCellText(row?.label)
                        || normalizeZoomCellText(row?.value))
                    : normalizeZoomCellText(row?.cells?.[field]);
                return {
                    value: targetVal,
                    label: row?.label || targetVal,
                    cells: row?.cells && typeof row.cells === 'object' ? { ...row.cells } : {},
                    cellMeta: row?.cellMeta && typeof row.cellMeta === 'object' ? { ...row.cellMeta } : {},
                };
            });
            return { columns: visibleCols, rows };
        },
        doc: modalEl?.ownerDocument,
        win: typeof window !== 'undefined' ? window : null,
    });
}

export function createLookupOperatorMenu({
    modalEl,
    state,
    i18n,
    renderHeader,
    syncToolbarAndStatus,
    reload,
} = {}) {
    return createZoomOperatorMenuController({
        hostDialogEl: modalEl,
        doc: modalEl?.ownerDocument || (typeof document !== 'undefined' ? document : null),
        win: typeof window !== 'undefined' ? window : null,
        i18n: { locale: i18n?.locale || {}, qbe: i18n?.qbe || {}, calendar: i18n?.calendar || {} },
        getColumns: () => state.columns,
        getFilters: () => state.filters,
        getPendingOps: () => state.pendingOps,
        onApplyCriterion: (colKey, critOrNull) => {
            clearTimeout(state.filterTimer);
            state.exactCols.delete(colKey);
            if (!critOrNull) delete state.filters[colKey];
            else state.filters[colKey] = critOrNull;
            renderHeader();
            syncToolbarAndStatus();
            void reload();
        },
        onPendingOpChange: () => {
            renderHeader();
            syncToolbarAndStatus();
        },
    });
}
