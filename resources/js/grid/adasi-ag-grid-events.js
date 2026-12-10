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

import { MAX_SORT_COLUMNS, mapAgFilterModelToGridFilters, mapColumnStateToGridSort } from './adasi-ag-qbe.js';
import { applyPendingOperatorsOnFilterChange } from './adasi-ag-operator-menu.js';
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
    isFilterChangeSuppressed,
    setFilterChangeSuppressed,
}) {
    const onSortChanged = (event) => {
        if (isApplyingViewState()) return;
        const rawColumnState = event.api?.getColumnState?.() || [];
        const sortedCols = rawColumnState
            .filter((col) => col && (col.sort === 'asc' || col.sort === 'desc'))
            .sort((a, b) => (a.sortIndex ?? 99) - (b.sortIndex ?? 99));

        if (sortedCols.length > MAX_SORT_COLUMNS && typeof event.api?.applyColumnState === 'function') {
            const keptIds = new Set(sortedCols.slice(0, MAX_SORT_COLUMNS).map((c) => c.colId));
            event.api.applyColumnState({
                state: rawColumnState.map((col) => (col.sort && !keptIds.has(col.colId)
                    ? { colId: col.colId, sort: null, sortIndex: null }
                    : { colId: col.colId, sort: col.sort ?? null, sortIndex: col.sortIndex ?? null })),
            });
        }

        const nextSort = mapColumnStateToGridSort(rawColumnState);
        if (JSON.stringify(state.sort) === JSON.stringify(nextSort)) return;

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

    const onFilterChanged = (event) => {
        if (isFilterChangeSuppressed() || isApplyingViewState()) return;
        const rawModel = applyPendingOperatorsOnFilterChange({
            api: event.api,
            rawModel: event.api?.getFilterModel?.() || {},
            columnMetaMap,
            pendingOperators,
            withSuppressedFilterChanged: (fn) => { setFilterChangeSuppressed(true); try { fn(); } finally { setFilterChangeSuppressed(false); } },
        });
        const nextFilters = mapAgFilterModelToGridFilters(rawModel, columnMetaMap);
        if (JSON.stringify(state.filters) === JSON.stringify(nextFilters)) return;

        state.filters = nextFilters;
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

    return { onSortChanged, onFilterChanged };
}
