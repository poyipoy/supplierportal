/**
 * Sort and QBE filter change handlers for `createAdasiAgGrid`.
 *
 * Extracted from `adasi-ag-grid.js` so the grid factory stays under the
 * 800-line module limit. Behaviour is unchanged: sorts are capped at
 * MAX_SORT_COLUMNS, announced through the live region and persisted; filter
 * changes apply pending QBE operators, then reload (debounced) or abort the
 * infinite generation. Mutable factory flags are read through getters so the
 * handlers always see the current value.
 */

import {
    MAX_SORT_COLUMNS,
    ensureFloatingFilterLabels,
    gridFiltersToAgFilterModel,
    mapAgFilterModelToGridFilters,
    mapColumnStateToGridSort,
    syncQbeFilterChips,
} from './adasi-ag-qbe.js';
import { syncHeaderEditableIndicators, syncHeaderFilterIndicators } from './adasi-ag-qbe-indicators.js';
import { applyPendingOperatorsOnFilterChange } from './adasi-ag-operator-menu.js';
import { clearGridQbeFilters, removeGridQbeFilter } from './adasi-ag-interactions.js';
import { formatTemplate } from './adasi-ag-dom.js';

export function createSortFilterHandlers({
    state,
    mode,
    i18n,
    columnLabels,
    columnMetaMap,
    pendingOperators,
    transport,
    announce,
    syncEmptyState,
    syncQbeChips,
    persistViewLayout,
    autoSizer,
    isApplyingViewState,
    setApplyingViewState = null,
    isFilterChangeSuppressed,
    setFilterChangeSuppressed,
    getGridApi = null,
    inlineController = null,
}) {
    let lastCommittedRawFilterModel = {};
    const onSortChanged = (event) => {
        if (isApplyingViewState()) return;
        const api = event.api || getGridApi?.();
        const rawColumnState = api?.getColumnState?.() || [];
        const sortedCols = rawColumnState
            .filter((col) => col && (col.sort === 'asc' || col.sort === 'desc'))
            .sort((a, b) => (a.sortIndex ?? 99) - (b.sortIndex ?? 99));

        if (sortedCols.length > MAX_SORT_COLUMNS && typeof api?.applyColumnState === 'function') {
            const keptIds = new Set(sortedCols.slice(0, MAX_SORT_COLUMNS).map((c) => c.colId));
            api.applyColumnState({
                state: rawColumnState.map((col) => (col.sort && !keptIds.has(col.colId)
                    ? { colId: col.colId, sort: null, sortIndex: null }
                    : { colId: col.colId, sort: col.sort ?? null, sortIndex: col.sortIndex ?? null })),
            });
        }

        const nextSort = mapColumnStateToGridSort(rawColumnState);
        if (JSON.stringify(state.sort) === JSON.stringify(nextSort)) return;

        const prevSort = Array.isArray(state.sort) ? [...state.sort] : [];
        const applyAndReloadSort = () => {
            state.sort = nextSort;
            persistViewLayout();
            if (nextSort.length === 0) {
                announce(i18n?.a11y?.sort_cleared || 'Sorting cleared');
            } else {
                const primary = nextSort[0];
                const colLabel = columnLabels[primary.col] || primary.col;
                const tpl = primary.dir === 'desc' ? (i18n?.a11y?.sorted_desc || 'Sorted by :column descending') : (i18n?.a11y?.sorted_asc || 'Sorted by :column ascending');
                announce(formatTemplate(tpl, { column: colLabel }));
            }

            if (mode === 'infinite') { transport.abortInfiniteGeneration(); syncEmptyState(false); return; }
            void transport.reload({ resetPage: true });
        };

        if (inlineController?.isDirty?.()) {
            const prevColState = rawColumnState.map((col) => {
                const prevEntry = prevSort.find((s) => s.col === col.colId);
                return { colId: col.colId, sort: prevEntry?.dir || null, sortIndex: prevEntry ? prevSort.indexOf(prevEntry) : null };
            });
            void inlineController.guardTransition(applyAndReloadSort, {
                onCancel: () => {
                    setApplyingViewState?.(true);
                    try { api?.applyColumnState?.({ state: prevColState }); } finally { setApplyingViewState?.(false); }
                },
            });
            return;
        }
        applyAndReloadSort();
    };

    const onFilterChanged = (event) => {
        if (isFilterChangeSuppressed() || isApplyingViewState()) return;
        const api = event.api || getGridApi?.();
        const rawModel = applyPendingOperatorsOnFilterChange({
            api,
            rawModel: api?.getFilterModel?.() || {},
            columnMetaMap,
            pendingOperators,
            withSuppressedFilterChanged: (fn) => { setFilterChangeSuppressed(true); try { fn(); } finally { setFilterChangeSuppressed(false); } },
        });
        const nextFilters = mapAgFilterModelToGridFilters(rawModel, columnMetaMap);
        if (JSON.stringify(state.filters) === JSON.stringify(nextFilters)) return;

        const prevFilters = { ...state.filters };
        const applyAndReloadFilter = () => {
            state.filters = nextFilters;
            lastCommittedRawFilterModel = Object.keys(nextFilters).length > 0 && rawModel && typeof rawModel === 'object'
                ? JSON.parse(JSON.stringify(rawModel))
                : {};
            syncQbeChips();
            persistViewLayout();
            if (!state.qbeVisible) autoSizer.schedule();
            if (mode === 'infinite') {
                transport.abortInfiniteGeneration();
                syncEmptyState(false);
                return;
            }
            transport.scheduleDebouncedReload();
        };

        if (inlineController?.isDirty?.()) {
            void inlineController.guardTransition(applyAndReloadFilter, {
                onCancel: () => {
                    setFilterChangeSuppressed(true);
                    try {
                        let rollbackModel = null;
                        if (Object.keys(prevFilters).length > 0) {
                            const matchesLastRaw = Object.keys(lastCommittedRawFilterModel).length > 0
                                && JSON.stringify(mapAgFilterModelToGridFilters(lastCommittedRawFilterModel, columnMetaMap)) === JSON.stringify(prevFilters);
                            rollbackModel = matchesLastRaw
                                ? JSON.parse(JSON.stringify(lastCommittedRawFilterModel))
                                : gridFiltersToAgFilterModel(prevFilters, columnMetaMap);
                        }
                        api?.setFilterModel?.(rollbackModel);
                    } finally {
                        setFilterChangeSuppressed(false);
                    }
                    syncQbeChips();
                },
            });
            return;
        }
        applyAndReloadFilter();
    };

    return { onSortChanged, onFilterChanged };
}

/**
 * Synchronizes floating-filter aria-labels, Infor 3-bar active markers, collapsed header icons,
 * and QBE filter chips for `createAdasiAgGrid`.
 */
export function createGridQbeUiSync({
    container,
    viewportEl,
    chipsHostEl,
    state,
    i18n,
    doc,
    pendingOperators,
    columnLabels,
    columnValueLabels,
    columnMetaMap,
    mode,
    persistViewLayout,
    transport,
    syncEmptyState,
    chipFiltersFor,
    getGridApi,
    getCornerFilter,
} = {}) {
    let syncingQbeChips = false;

    const decorateFloatingFilters = () => {
        if (state.destroyed) return;
        syncHeaderFilterIndicators(viewportEl, {
            qbeVisible: state.qbeVisible,
            activeFilters: state.filters,
            hostEl: container,
            i18n,
            doc,
        });
        syncHeaderEditableIndicators(viewportEl, {
            columnMetaMap,
            hostEl: container,
            doc,
        });
        if (state.qbeVisible) {
            ensureFloatingFilterLabels(viewportEl, columnLabels, i18n?.qbe?.filter_column || 'Filter :column', {
                activeFilters: state.filters,
                pendingOperators,
                columnMetaMap,
                i18n,
                hostEl: container,
                qbeVisible: true,
            });
        }
    };

    const syncQbeChips = () => {
        const gridApi = getGridApi();
        decorateFloatingFilters();
        getCornerFilter()?.sync?.();
        if (!chipsHostEl || syncingQbeChips) return;
        syncingQbeChips = true;
        try {
            syncQbeFilterChips({
                chipsHostEl,
                activeFilters: chipFiltersFor({ container, state, gridApi }),
                columnLabels,
                columnValueLabels,
                i18n,
                doc,
                onRemoveFilter: (colKey) => {
                    pendingOperators.delete(colKey);
                    removeGridQbeFilter({ colKey, gridApi, state, mode, syncQbeChips, persistViewLayout, transport, syncEmptyState });
                },
                onClearAllQbe: () => {
                    pendingOperators.clear();
                    return clearGridQbeFilters({ gridApi, state, mode, syncQbeChips, persistViewLayout, transport, syncEmptyState });
                },
            });
        } finally {
            syncingQbeChips = false;
        }
    };

    return {
        decorateFloatingFilters,
        syncQbeChips,
        isSyncing: () => syncingQbeChips,
    };
}

const ACTIVE_EDITOR_POPUP_SELECTOR = '.ag-custom-component-popup, .ag-popup-child, .ui-ag-inline-select-popover, .ui-ag-calendar-panel, .ui-ag-operator-menu, [data-adasi-select-popover]';
const CELL_INTERACTIVE_CHILD_SELECTOR = 'a, button, input, select, textarea, .ag-selection-checkbox, .ag-checkbox-input-wrapper';

/**
 * Dismiss active cell highlight and commit open inline edits when the user clicks
 * randomly outside the active cell/editor (empty space, toolbar, headers, outside page).
 */
export function bindCellFocusDismiss({ doc, viewportEl, listen, getGridApi }) {
    if (!doc || !viewportEl || typeof listen !== 'function') return;

    const resolveCellFrom = (node) => {
        const el = node?.nodeType === 3 ? node.parentElement : node;
        const cell = el?.closest?.('.ag-cell');
        return cell && viewportEl.contains?.(cell) ? cell : null;
    };

    listen(doc, 'pointerdown', (event) => {
        if (event?.button !== undefined && event.button !== 0) return;
        const api = getGridApi?.();
        if (!api) return;

        const editingDomCell = viewportEl.querySelector?.('.ag-cell.ag-cell-inline-editing') || null;
        const isEditing = (api.getEditingCells?.()?.length || 0) > 0 || Boolean(editingDomCell);
        const focusedCell = api.getFocusedCell?.() || null;
        const activeEl = doc.activeElement;
        const activeCellEl = resolveCellFrom(activeEl);
        if (!isEditing && !focusedCell && !activeCellEl) return;

        const rawTarget = event?.target;
        const targetEl = rawTarget?.nodeType === 3 ? rawTarget.parentElement : rawTarget;
        if (!targetEl || typeof targetEl.closest !== 'function') return;

        const editingCellEl = targetEl.closest('.ag-cell.ag-cell-inline-editing');
        if (editingCellEl && viewportEl.contains?.(editingCellEl)) return;
        if (isEditing && targetEl.closest(ACTIVE_EDITOR_POPUP_SELECTOR)) return;

        const clickedCell = targetEl.closest('.ag-cell');
        const clickedSiblingCell = Boolean(clickedCell && viewportEl.contains?.(clickedCell));

        if (!clickedSiblingCell) {
            if (isEditing) api.stopEditing?.(false);
            api.clearFocusedCell?.();
            if (activeCellEl && typeof activeEl?.blur === 'function') {
                activeEl.blur();
            }
            return;
        }

        if (isEditing && targetEl.closest('.ag-selection-checkbox, .ag-checkbox-input-wrapper')) {
            api.stopEditing?.(false);
        }

        if (!isEditing && activeEl && (activeEl === clickedCell || clickedCell.contains?.(activeEl))) {
            if (!targetEl.closest(CELL_INTERACTIVE_CHILD_SELECTOR)) {
                clickedCell.blur?.();
            }
        }
    }, true);
}
