/**
 * ADASI AG Grid Community Core Factory & Bootstrapper.
 *
 * Loaded lazily via dynamic `import('./grid/adasi-ag-grid')` in `resources/js/app.js`
 * ONLY when `[data-adasi-ag-grid]` is present in the DOM.
 *
 * Strictly zero `innerHTML`/`outerHTML`/`insertAdjacentHTML`/`eval`.
 */

import {
    ModuleRegistry, createGrid as agCreateGrid, themeQuartz,
    ClientSideRowModelModule, ClientSideRowModelApiModule, InfiniteRowModelModule,
    ColumnApiModule, ColumnAutoSizeModule, TextFilterModule, NumberFilterModule,
    DateFilterModule, CustomFilterModule, RowSelectionModule, PinnedRowModule,
    CellStyleModule, RowStyleModule, LocaleModule, ScrollApiModule,
    RenderApiModule, RowApiModule, ValidationModule,
} from 'ag-grid-community';

import { applyViewportHeight, createGridUiController, formatTemplate } from './adasi-ag-dom.js';
import {
    createAdasiAgTheme, extractStyleNonce, isCoarsePointer, normalizeGridVariant,
    observeRootThemeAndDensity, resolveDensityKey, resolveDensityMetrics, syncGridDensity,
} from './adasi-ag-theme.js';
import { createAdasiAgPager } from './adasi-ag-pager.js';
import { createAdasiAgDateInputClass } from './adasi-ag-date-input.js';
import {
    MAX_SORT_COLUMNS, bindOperatorIconDecorator, bindQbeCommitOnBlur, ensureFloatingFilterLabels, mapAgFilterModelToGridFilters,
    mapColumnStateToGridSort, syncQbeFilterChips, withOperatorSymbols,
} from './adasi-ag-qbe.js';
import {
    buildColumnDefs, buildColumnDictionaries, buildPinnedTotalsRow,
    readExternalFilterBarState, readGridConfig, readGridI18n, suppressGridHeaderKeyboardEvent, suppressGridTabTrap,
} from './adasi-ag-columns.js';
import { createGridTransport } from './adasi-ag-transport.js';
import { buildBulkRowSelectionConfig, createGridBulkController } from './adasi-ag-bulk.js';
import {
    autoBindDeclarativeBulkActions, bindBulkFormSubmission,
    bindDrpTransferExport, openDynamicMarkPaidModal,
} from './adasi-ag-bulk-actions.js';
import {
    bindExternalFilterBar, bindGlobalGridShortcuts, bootGridPersonalization,
    clearGridQbeFilters, createInitialLoadScheduler, createMmtSatelliteLoader,
    createShortcutsDialogController, isContainerInHiddenTabPanel, observeExternalFilterChips,
    openSmartPanelForGrid, removeGridQbeFilter, resetExternalFilterBarFields,
    resolveVisiblePrimaryGridId, shouldIgnoreGridShortcut, wireMmtWorkspaceSplitter,
} from './adasi-ag-interactions.js';

export { buildColumnDefs, readGridConfig, readGridI18n, shouldIgnoreGridShortcut, suppressGridHeaderKeyboardEvent, suppressGridTabTrap };

const GRID_SELECTOR = '[data-adasi-ag-grid]';
const INTERACTIVE_CLICK_SELECTOR = 'a, button, input, select, textarea, label, [role="button"], [data-ui-dropdown-trigger], [data-ui-modal-open], [popovertarget], [data-mmt-ignore]';

let modulesRegistered = false;
const instancesByElement = new WeakMap();
const instancesById = new Map();

export function registerAdasiAgGridModules() {
    if (modulesRegistered) return;
    modulesRegistered = true;
    const modules = [
        ClientSideRowModelModule, ClientSideRowModelApiModule, InfiniteRowModelModule,
        ColumnApiModule, ColumnAutoSizeModule, TextFilterModule, NumberFilterModule,
        DateFilterModule, CustomFilterModule, RowSelectionModule, PinnedRowModule,
        CellStyleModule, RowStyleModule, LocaleModule, ScrollApiModule, RenderApiModule, RowApiModule,
    ];
    if (import.meta.env && import.meta.env.DEV) modules.push(ValidationModule);
    ModuleRegistry.registerModules(modules);
}

/**
 * Create and mount an ADASI AG Grid instance on a `[data-adasi-ag-grid]` container.
 */
export function createAdasiAgGrid(container, options = {}) {
    if (!container) {
        throw new TypeError('createAdasiAgGrid requires a valid container element.');
    }

    if (instancesByElement.has(container)) {
        return instancesByElement.get(container);
    }

    const doc = options.doc || container.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const win = options.win || doc?.defaultView || (typeof window !== 'undefined' ? window : null);
    const rootEl = doc?.documentElement || null;
    const createGridFn = options.createGridImpl || agCreateGrid;
    const themeBase = options.themeBase || themeQuartz;
    const fetchFn = options.fetchImpl || win?.fetch?.bind(win) || (typeof fetch === 'function' ? fetch : null);

    if (!options.createGridImpl) {
        registerAdasiAgGridModules();
    }

    const declarativeConfig = readGridConfig(container);
    const config = { ...declarativeConfig, ...options };
    const i18n = { ...readGridI18n(container, doc), ...(options.i18n || {}) };

    const gridId = String(config.id || container.id || `adasi-grid-${instancesById.size + 1}`);
    const variant = normalizeGridVariant(config.variant || container.dataset?.gridVariant || 'index');
    const mode = String(config.mode || container.dataset?.gridMode || 'paginated').toLowerCase() === 'infinite'
        ? 'infinite'
        : 'paginated';
    const dataUrl = String(config.dataUrl || container.dataset?.gridUrl || '').trim();
    const columns = Array.isArray(config.columns) ? config.columns : [];
    const selectable = Boolean(config.selectable) && mode === 'paginated';
    const qbeEnabled = config.qbe !== false;
    const pageSizes = Array.isArray(config.pageSizes) && config.pageSizes.length > 0 ? config.pageSizes : [10, 25, 50, 100];

    const viewportEl = container.querySelector('[data-adasi-ag-grid-viewport]');
    const footerEl = container.querySelector('[data-adasi-grid-footer]');
    const liveRegionEl = container.querySelector('[data-adasi-grid-live]');
    const progressEl = container.querySelector('[data-adasi-grid-progress]');
    const errorEl = container.querySelector('[data-adasi-grid-error]');
    const errorMsgEl = container.querySelector('[data-adasi-grid-error-message]');
    const retryBtnEl = container.querySelector('[data-adasi-grid-retry]');
    const emptyEl = container.querySelector('[data-adasi-grid-empty]');
    const emptyTitleEl = container.querySelector('[data-adasi-grid-empty-title]');
    const emptyDescEl = container.querySelector('[data-adasi-grid-empty-description]');
    const clearFiltersBtnEl = container.querySelector('[data-adasi-grid-clear-filters]');
    const qbeToggleBtnEl = container.querySelector('[data-adasi-grid-qbe-toggle]');
    const refreshBtnEl = container.querySelector('[data-adasi-grid-refresh]');
    const shortcutsBtnEl = container.querySelector('[data-adasi-grid-shortcuts-trigger]');
    const shortcutsDialogEl = container.querySelector('[data-adasi-grid-shortcuts-dialog]');
    const bulkBarEl = container.querySelector('[data-adasi-grid-bulk-bar]');
    const bulkCountEl = container.querySelector('[data-adasi-grid-bulk-count]');
    const bulkTotalEl = container.querySelector('[data-adasi-grid-bulk-total]');
    const bulkClearBtnEl = container.querySelector('[data-adasi-grid-bulk-clear]');
    const localQbeChipsEl = container.querySelector('[data-adasi-grid-qbe-chips]');

    const filterBarEl = config.filterBarSelector ? doc?.querySelector?.(config.filterBarSelector) : null;
    const externalChipsEl = config.filterChipsSelector
        ? doc?.querySelector?.(config.filterChipsSelector)
        : filterBarEl?.querySelector?.('[data-filter-bar-chips]') || null;
    const chipsHostEl = externalChipsEl || localQbeChipsEl;

    const mmtWorkspaceEl = config.mmtWorkspaceSelector
        ? doc?.querySelector?.(config.mmtWorkspaceSelector)
        : container.closest?.('[data-mmt-workspace]') || null;

    const { columnLabels, columnMetaMap, columnValueLabels } = buildColumnDictionaries(columns);

    const state = {
        page: Math.max(1, Number(config.initialPagination?.page) || 1),
        perPage: Math.min(100, Math.max(10, Number(config.pageSize || config.initialPagination?.per_page || win?.AdasiPreferences?.pageSize) || 25)),
        total: Math.max(0, Number(config.initialPagination?.total) || 0),
        lastPage: Math.max(1, Number(config.initialPagination?.last_page) || 1),
        from: Math.max(0, Number(config.initialPagination?.from) || 0),
        to: Math.max(0, Number(config.initialPagination?.to) || 0),
        sort: Array.isArray(config.initialSort) ? config.initialSort.slice(0, MAX_SORT_COLUMNS) : [],
        filters: {},
        search: typeof config.initialSearch === 'string' ? config.initialSearch.trim() : '',
        extraParams: config.initialExtraParams && typeof config.initialExtraParams === 'object' ? { ...config.initialExtraParams } : {},
        // Filter row is open by default; a grid opts out with :qbe-open="false".
        qbeVisible: Boolean((config.qbeOpen ?? true) && qbeEnabled),
        hasStackedCells: columns.some((col) => col?.stacked === true),
        userResizedCols: new Set(),
        loading: false,
        destroyed: false,
        activeAbortController: null,
        qbeTimer: null,
        mmtTimer: null,
        lastMmtUrl: null,
        activeMmtRowId: null,
        infiniteGeneration: 0,
        infiniteAbortControllers: new Set(),
        infinitePendingCount: 0,
        infiniteLoadedCount: 0,
    };

    let gridApi = null;
    let suppressFilterChanged = false;
    let syncingQbeChips = false;
    let applyingViewState = false;
    let personalization = null;
    const persistViewLayout = () => {
        if (!applyingViewState) personalization?.persistWorkingCache?.({ dirty: true });
    };

    applyViewportHeight(viewportEl, config.height);

    const { announce, setLoadingState, showErrorState, clearErrorState, syncEmptyState } = createGridUiController({
        container, viewportEl, liveRegionEl, progressEl, errorEl, errorMsgEl,
        emptyEl, emptyTitleEl, emptyDescEl, clearFiltersBtnEl, refreshBtnEl,
        config, state, i18n, win, getGridApi: () => gridApi,
    });

    const bulk = createGridBulkController({
        container, viewportEl, gridId, bulkBarEl, bulkCountEl, bulkTotalEl,
        getGridApi: () => gridApi, i18n, win,
    });
    const syncBulkBar = (opts) => bulk.sync(opts);

    const openSmartPanel = (url, triggerEl = null) => openSmartPanelForGrid(url, { container, doc, win, triggerEl });

    const loadMmtSatelliteForRow = createMmtSatelliteLoader({
        container,
        gridId,
        mmtWorkspaceEl,
        state,
        doc,
        win,
        onActiveRowChange: (nextRowId) => {
            viewportEl?.querySelectorAll?.('.ag-row[row-id]')?.forEach?.((rowEl) => {
                rowEl.classList?.toggle?.('ui-ag-row--mmt-active', Boolean(nextRowId) && rowEl.getAttribute('row-id') === String(nextRowId));
            });
        },
    });

    const pager = createAdasiAgPager({
        footerEl,
        hostEl: container,
        gridId,
        gridTitle: config.title || config.ariaLabel || '',
        i18n,
        pageSizes,
        doc,
        win,
        onPageChange: (nextPage) => {
            if (nextPage === state.page) return;
            state.page = nextPage;
            void transport.fetchPaginatedPage({ announcePage: true });
        },
        onPageSizeChange: (nextPerPage) => {
            if (nextPerPage === state.perPage) return;
            state.perPage = nextPerPage;
            state.page = 1;
            persistViewLayout();
            void transport.reload({ resetPage: true });
        },
    });

    const transport = createGridTransport({
        container,
        gridId,
        dataUrl,
        mode,
        state,
        i18n,
        pager,
        win,
        fetchFn,
        getGridApi: () => gridApi,
        setLoadingState,
        showErrorState,
        clearErrorState,
        syncEmptyState,
        syncBulkBar,
        onDataReset: () => bulk.resetOnDataReload(),
        announce,
        onDataLoaded: (rows) => {
            if (!mmtWorkspaceEl || !state.activeMmtRowId) return;
            const stillPresent = Array.isArray(rows) && rows.some((r) => r?.id === state.activeMmtRowId);
            if (!stillPresent) {
                state.activeMmtRowId = null;
                state.lastMmtUrl = null;
                win?.AdasiServerTabs?.clearMmtSelection?.(mmtWorkspaceEl);
            }
        },
        onStackedDetected: () => {
            if (state.hasStackedCells) return;
            state.hasStackedCells = true;
            if (gridApi) {
                syncGridDensity(gridApi, resolveDensityKey(rootEl), { stacked: true, coarsePointer: isCoarsePointer(win) });
            }
        },
        fetchTimeoutMs: options.fetchTimeoutMs,
    });

    const clearAllQbeFilters = () => clearGridQbeFilters({
        gridApi, state, mode, syncQbeChips, persistViewLayout, transport, syncEmptyState,
    });

    // Floating-filter aria-labels + operator badge (active operator, else the column default).
    // Re-applied after filter/visibility changes and column virtualization re-creates header cells.
    const decorateFloatingFilters = () => {
        if (state.destroyed || !state.qbeVisible) return;
        ensureFloatingFilterLabels(viewportEl, columnLabels, i18n?.qbe?.filter_column || 'Filter :column', {
            activeFilters: state.filters,
            columnMetaMap,
            i18n,
        });
    };

    const syncQbeChips = () => {
        decorateFloatingFilters();
        if (!chipsHostEl || syncingQbeChips) return;
        syncingQbeChips = true;
        try {
            syncQbeFilterChips({
                chipsHostEl,
                activeFilters: state.filters,
                columnLabels,
                columnValueLabels,
                i18n,
                doc,
                onRemoveFilter: (colKey) => removeGridQbeFilter({
                    colKey, gridApi, state, mode, syncQbeChips, persistViewLayout, transport, syncEmptyState,
                }),
                onClearAllQbe: () => clearAllQbeFilters(),
            });
        } finally {
            syncingQbeChips = false;
        }
    };

    const clearAllFilters = () => {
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
        }

        const hadAgFilters = Boolean(gridApi && Object.keys(gridApi.getFilterModel?.() || {}).length > 0);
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

        suppressFilterChanged = true;
        try {
            gridApi?.setFilterModel?.(null);
        } finally {
            suppressFilterChanged = false;
        }
        void transport.reload({ resetPage: true });
    };

    const buildCurrentColumnDefs = (qbeVisible) => buildColumnDefs(columns, {
        variant,
        mode,
        qbeVisible,
        initialSort: state.sort,
        hostEl: container,
        gridId,
        i18n,
        onActionComplete: () => void transport.reload({ resetPage: false }),
        onOpenSmartPanel: openSmartPanel,
        doc,
        win,
        fetchImpl: fetchFn,
    });

    const setQbeVisible = (visible, { silent = false } = {}) => {
        if (!qbeEnabled) return;
        const next = Boolean(visible);
        state.qbeVisible = next;
        container.dataset.qbeOpen = next ? 'true' : 'false';
        if (qbeToggleBtnEl) {
            qbeToggleBtnEl.setAttribute('aria-pressed', next ? 'true' : 'false');
        }
        if (gridApi) {
            const prevFilterModel = typeof gridApi.getFilterModel === 'function' ? (gridApi.getFilterModel() || {}) : {};
            const hasPrevFilters = Object.keys(prevFilterModel).length > 0;
            suppressFilterChanged = true;
            try {
                gridOptions.defaultColDef = { ...gridOptions.defaultColDef, floatingFilter: next };
                gridApi.setGridOption('defaultColDef', gridOptions.defaultColDef);
                if (hasPrevFilters && typeof gridApi.setFilterModel === 'function') {
                    gridApi.setFilterModel(prevFilterModel);
                }
            } finally {
                suppressFilterChanged = false;
            }
            if (state.isEmpty) {
                // Re-evaluate the empty state: an open filter row keeps the header visible.
                syncEmptyState(true);
            }
            if (next) {
                const applyLabels = () => {
                    decorateFloatingFilters();
                    if (state.isEmpty) syncEmptyState(true);
                };
                if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(() => setTimeout(applyLabels, 0));
                else setTimeout(applyLabels, 0);
            }
        }
        if (!silent) {
            announce(next
                ? (i18n?.a11y?.filters_shown || 'Column filter row shown')
                : (i18n?.a11y?.filters_hidden || 'Column filter row hidden'));
        }
    };

    const toggleQbe = () => setQbeVisible(!state.qbeVisible);
    const shortcutsDialog = createShortcutsDialogController(shortcutsDialogEl, win);

    if (filterBarEl) {
        const initialExt = readExternalFilterBarState(filterBarEl);
        state.search = initialExt.search || state.search;
        state.extraParams = { ...state.extraParams, ...initialExt.extraParams };
    }

    const densityMetrics = resolveDensityMetrics(resolveDensityKey(rootEl), {
        stacked: state.hasStackedCells,
        coarsePointer: isCoarsePointer(win),
    });
    const styleNonce = extractStyleNonce(doc);
    const popupParent = container?.closest?.('dialog') || doc?.body || null;

    const gridOptions = {
        theme: createAdasiAgTheme({ themeBase, variant, rootEl, stacked: state.hasStackedCells }),
        loadThemeGoogleFonts: false,
        ...(styleNonce ? { styleNonce } : {}),
        ...(doc?.head ? { themeStyleContainer: doc.head } : {}),
        rowModelType: mode === 'infinite' ? 'infinite' : 'clientSide',
        enableFilterHandlers: true,
        components: { agDateInput: createAdasiAgDateInputClass({ hostEl: container, i18n, doc, win }) },
        ...(popupParent ? { popupParent: popupParent } : {}),
        columnDefs: buildCurrentColumnDefs(state.qbeVisible),
        defaultColDef: {
            sortable: true,
            resizable: true,
            filter: false,
            floatingFilter: state.qbeVisible,
            suppressHeaderKeyboardEvent: suppressGridHeaderKeyboardEvent,
            suppressKeyboardEvent: suppressGridTabTrap,
            minWidth: 96,
        },
        rowHeight: densityMetrics.rowHeight,
        headerHeight: densityMetrics.headerHeight,
        floatingFiltersHeight: densityMetrics.floatingFiltersHeight,
        domLayout: config.height === 'auto' && mode === 'paginated' ? 'autoHeight' : 'normal',
        animateRows: false,
        alwaysMultiSort: false,
        suppressCellFocus: false,
        suppressNoRowsOverlay: true,
        suppressLoadingOverlay: true,
        localeText: withOperatorSymbols(i18n?.locale) || undefined,
        ...(mode === 'paginated' ? { getRowId: (params) => String(params.data?.id ?? '') } : {}),
        getRowClass: (params) => {
            if (params?.node?.rowPinned === 'bottom') return 'ui-ag-row--totals';
            if (state.activeMmtRowId && params?.data?.id === state.activeMmtRowId) return 'ui-ag-row--mmt-active';
            return undefined;
        },
        ...(selectable ? { rowSelection: buildBulkRowSelectionConfig() } : {}),
        ...(mode === 'infinite'
            ? {
                cacheBlockSize: state.perPage,
                maxBlocksInCache: 10,
                ...(!config.tableKey && !isContainerInHiddenTabPanel(container) && config.autoLoad !== false
                    ? { datasource: transport.createInfiniteDatasource() }
                    : {}),
            }
            : {
                rowData: Array.isArray(config.initialRows) ? config.initialRows : [],
                pinnedBottomRowData: buildPinnedTotalsRow(config.initialTotals),
            }),
        onGridReady: () => {
            decorateFloatingFilters();
        },
        onVirtualColumnsChanged: () => decorateFloatingFilters(),
        onSortChanged: (event) => {
            if (applyingViewState) return;
            const rawColumnState = event.api?.getColumnState?.() || [];
            const sortedCols = rawColumnState
                .filter((col) => col && (col.sort === 'asc' || col.sort === 'desc'))
                .sort((a, b) => (a.sortIndex ?? 99) - (b.sortIndex ?? 99));

            if (sortedCols.length > MAX_SORT_COLUMNS && typeof event.api?.applyColumnState === 'function') {
                const keptIds = new Set(sortedCols.slice(0, MAX_SORT_COLUMNS).map((c) => c.colId));
                event.api.applyColumnState({
                    state: rawColumnState.map((col) => (
                        col.sort && !keptIds.has(col.colId)
                            ? { colId: col.colId, sort: null, sortIndex: null }
                            : { colId: col.colId, sort: col.sort ?? null, sortIndex: col.sortIndex ?? null }
                    )),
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
                const tpl = primary.dir === 'desc'
                    ? (i18n?.a11y?.sorted_desc || 'Sorted by :column descending')
                    : (i18n?.a11y?.sorted_asc || 'Sorted by :column ascending');
                announce(formatTemplate(tpl, { column: colLabel }));
            }

            if (mode === 'infinite') {
                transport.abortInfiniteGeneration();
                syncEmptyState(false);
                return;
            }

            void transport.reload({ resetPage: true });
        },
        onFilterChanged: (event) => {
            if (suppressFilterChanged || applyingViewState) return;
            const rawModel = event.api?.getFilterModel?.() || {};
            const nextFilters = mapAgFilterModelToGridFilters(rawModel, columnMetaMap);
            if (JSON.stringify(state.filters) === JSON.stringify(nextFilters)) return;

            state.filters = nextFilters;
            syncQbeChips();
            persistViewLayout();
            if (mode === 'infinite') {
                transport.abortInfiniteGeneration();
                syncEmptyState(false);
                return;
            }
            transport.scheduleDebouncedReload();
        },
        onRowSelected: (event) => {
            if (selectable) bulk.handleRowSelected(event);
        },
        onSelectionChanged: () => {
            const summary = bulk.sync({ emitEvent: true });
            announce(summary.count > 0
                ? formatTemplate(i18n?.a11y?.rows_selected || ':count rows selected', { count: summary.count })
                : (i18n?.a11y?.selection_cleared || 'Row selection cleared'));
        },
        onColumnMoved: (event) => { if (event?.finished) persistViewLayout(); },
        onColumnResized: (event) => {
            if (!event?.finished || event?.source !== 'uiColumnResized') return;
            const resizedCols = event.columns?.length ? event.columns : (event.column ? [event.column] : []);
            for (const colObj of resizedCols) {
                const colId = colObj?.getColId?.() || colObj?.colId || colObj?.field || '';
                if (colId) state.userResizedCols.add(String(colId));
            }
            persistViewLayout();
        },
        onColumnVisible: () => persistViewLayout(),
        onColumnPinned: () => persistViewLayout(),
        onRowClicked: (event) => {
            if (!mmtWorkspaceEl || event?.node?.rowPinned) return;
            if (event?.event?.target?.closest?.(INTERACTIVE_CLICK_SELECTOR)) return;
            loadMmtSatelliteForRow(event.data);
        },
        onCellFocused: (event) => {
            if (!mmtWorkspaceEl || event?.rowPinned || typeof event?.rowIndex !== 'number') return;
            const node = event.api?.getDisplayedRowAtIndex?.(event.rowIndex);
            if (node?.data) loadMmtSatelliteForRow(node.data);
        },
    };

    gridApi = createGridFn(viewportEl, gridOptions);

    const disconnectThemeObserver = observeRootThemeAndDensity({
        rootEl,
        win,
        onDensityChange: (nextDensity) => {
            syncGridDensity(gridApi, nextDensity, { stacked: state.hasStackedCells, coarsePointer: isCoarsePointer(win) });
            if (state.isEmpty) syncEmptyState(true);
        },
        onThemeChange: () => gridApi?.setGridOption?.('theme', createAdasiAgTheme({ themeBase, variant, rootEl, stacked: state.hasStackedCells })),
    });

    const mmtSplitter = wireMmtWorkspaceSplitter({
        mmtWorkspaceEl,
        i18n,
        win,
        onChange: () => persistViewLayout(),
    });

    const cleanups = [
        disconnectThemeObserver,
        () => bulk.destroy(),
        () => mmtSplitter?.destroy?.(),
        () => personalization?.destroy?.(),
        observeExternalFilterChips({
            externalChipsEl,
            state,
            win,
            isSyncing: () => syncingQbeChips,
            onResync: () => syncQbeChips(),
        }),
    ];

    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };

    bindQbeCommitOnBlur({ viewportEl, listen, win });
    cleanups.push(bindOperatorIconDecorator({ popupParent, win }));
    listen(qbeToggleBtnEl, 'click', () => toggleQbe());
    listen(refreshBtnEl, 'click', () => void transport.reload({ resetPage: false }));
    listen(retryBtnEl, 'click', () => void transport.reload({ resetPage: false }));
    listen(clearFiltersBtnEl, 'click', () => clearAllFilters());
    listen(shortcutsBtnEl, 'click', () => shortcutsDialog.open());
    listen(bulkClearBtnEl, 'click', () => {
        bulk.resetOnDataReload();
    });

    const initialLoader = createInitialLoadScheduler({
        container, doc, listen, mode, config, dataUrl, state, getGridApi: () => gridApi, transport, syncEmptyState,
    });
    const reloadIfReady = (opts) => (
        initialLoader.hasStarted() || (!isContainerInHiddenTabPanel(container) && !config.tableKey)
            ? transport.reload(opts)
            : Promise.resolve()
    );

    bindExternalFilterBar({
        filterBarEl,
        state,
        listen,
        scheduleDebouncedReload: () => {
            if (initialLoader.hasStarted() || (!isContainerInHiddenTabPanel(container) && !config.tableKey)) {
                transport.scheduleDebouncedReload();
            }
        },
        reload: reloadIfReady,
    });

    bindGlobalGridShortcuts({
        doc,
        container,
        gridId,
        state,
        qbeEnabled,
        filterBarEl,
        shortcutsDialogEl,
        shortcutsDialog,
        getPrimaryGridId: () => resolveVisiblePrimaryGridId(instancesById),
        listen,
        toggleQbe,
        reload: reloadIfReady,
    });

    if (config.tableKey) {
        void bootGridPersonalization({
            container, gridId, mode, config, columns, columnMetaMap, i18n, doc, win, fetchFn, state,
            getGridApi: () => gridApi, mmtSplitter,
            setApplyingView: (flag) => { applyingViewState = Boolean(flag); },
            syncQbeChips, setQbeVisible, reload: reloadIfReady, announce,
            onReady: (instance) => { personalization = instance; },
        }).catch(() => null).finally(() => initialLoader.schedule());
    } else {
        initialLoader.schedule();
    }

    const controller = Object.freeze({
        id: gridId,
        element: container,
        api: gridApi,
        mode,
        variant,
        reload: reloadIfReady,
        ensureLoaded: initialLoader.ensureLoaded,
        setExtraParams(nextParams = {}, { reload = true } = {}) {
            state.extraParams = nextParams && typeof nextParams === 'object' ? { ...nextParams } : {};
            if (reload) void reloadIfReady({ resetPage: true });
        },
        setSearch(nextSearch = '', { reload = true } = {}) {
            state.search = String(nextSearch ?? '').trim();
            if (reload) void reloadIfReady({ resetPage: true });
        },
        toggleQbe,
        setQbeVisible,
        clearFilters: clearAllFilters,
        getColumnState: () => gridApi?.getColumnState?.() || [],
        applyColumnState: (params) => gridApi?.applyColumnState?.(params) ?? false,
        resetColumnState: () => gridApi?.resetColumnState?.(),
        getSelectedRows: () => gridApi?.getSelectedRows?.() || [],
        getSelectionSummary: () => bulk.getSelectionSummary(),
        setBulkBusy: (busy, extraControls) => bulk.setBulkBusy(busy, extraControls),
        isBulkBusy: () => bulk.isBulkBusy(),
        registerBulkBusyControl: (el) => bulk.registerBusyControl(el),
        clearSelection: () => bulk.resetOnDataReload(),
        getQueryState: () => ({
            mode,
            page: state.page,
            perPage: state.perPage,
            total: state.total,
            lastPage: state.lastPage,
            sort: [...state.sort],
            filters: { ...state.filters },
            search: state.search,
            extraParams: { ...state.extraParams },
        }),
        openSmartPanel,
        destroy() {
            if (state.destroyed) return;
            state.destroyed = true;
            if (state.qbeTimer) clearTimeout(state.qbeTimer);
            if (state.mmtTimer) clearTimeout(state.mmtTimer);
            state.activeAbortController?.abort?.();
            transport.abortInfiniteGeneration();
            for (const fn of cleanups) {
                try { fn(); } catch { /* ignore cleanup error */ }
            }
            pager.destroy();
            gridApi?.destroy?.();
            instancesByElement.delete(container);
            instancesById.delete(gridId);
        },
    });

    cleanups.push(autoBindDeclarativeBulkActions({ container, controller, i18n, doc, win, fetchImpl: fetchFn }));

    instancesByElement.set(container, controller);
    instancesById.set(gridId, controller);

    const ReadyEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
    if (ReadyEvt && typeof container.dispatchEvent === 'function') {
        container.dispatchEvent(new ReadyEvt('adasi:ag-grid:ready', { bubbles: true, detail: { gridId, controller } }));
    }

    return controller;
}

export function bootAdasiAgGrids(root = typeof document !== 'undefined' ? document : null) {
    if (!root) return [];
    const containers = [];
    if (root.matches?.(GRID_SELECTOR)) {
        containers.push(root);
    }
    if (typeof root.querySelectorAll === 'function') {
        root.querySelectorAll(GRID_SELECTOR).forEach((el) => containers.push(el));
    }
    return containers.map((el) => createAdasiAgGrid(el));
}

export function getAdasiAgGrid(idOrEl) {
    if (!idOrEl) return null;
    if (typeof idOrEl === 'string') {
        const cleanId = idOrEl.startsWith('#') ? idOrEl.slice(1) : idOrEl;
        return instancesById.get(cleanId) || null;
    }
    return instancesByElement.get(idOrEl) || null;
}

export function destroyAdasiAgGrid(idOrEl) {
    getAdasiAgGrid(idOrEl)?.destroy?.();
}

export const AdasiAgBulk = Object.freeze({
    bindDrpTransferExport,
    bindBulkFormSubmission,
    openDynamicMarkPaidModal,
});

export const AdasiAgGrid = Object.freeze({
    create: createAdasiAgGrid,
    boot: bootAdasiAgGrids,
    initialize: bootAdasiAgGrids,
    get: getAdasiAgGrid,
    destroy: destroyAdasiAgGrid,
    getAll: () => [...instancesById.values()],
    bulk: AdasiAgBulk,
});

if (typeof window !== 'undefined') {
    window.AdasiAgGrid = AdasiAgGrid;
    window.AdasiAgBulk = AdasiAgBulk;
}
