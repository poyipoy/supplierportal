/**
 * ADASI AG Grid Community Core Factory & Bootstrapper.
 *
 * Loaded lazily via dynamic `import('./grid/adasi-ag-grid')` in `resources/js/app.js`
 * ONLY when `[data-adasi-ag-grid]` is present in the DOM.
 *
 * Strictly zero `innerHTML`/`outerHTML`/`insertAdjacentHTML`/`eval`.
 */

import { agCreateGrid, registerAdasiAgGridModules, themeQuartz } from './adasi-ag-modules.js';

import { applyViewportHeight, createGridUiController, formatTemplate, queryGridContainerRefs, syncFilterToggleIcons } from './adasi-ag-dom.js';
import {
    createAdasiAgTheme, extractStyleNonce, isCoarsePointer, normalizeGridVariant,
    observeRootThemeAndDensity, resolveDensityKey, resolveDensityMetrics, syncGridDensity,
} from './adasi-ag-theme.js';
import { createAdasiAgPager } from './adasi-ag-pager.js';
import { createAdasiAgDateInputClass } from './adasi-ag-date-input.js';
import { bindOperatorIconDecorator, bindQbeCommitOnBlur } from './adasi-ag-qbe.js';
import { createOperatorMenuController } from './adasi-ag-operator-menu.js';
import {
    buildColumnDefs, buildColumnDictionaries, buildPinnedTotalsRow, createGridLocaleController,
    readExternalFilterBarState, readGridConfig, readGridI18n, stripDefaultPinnedColumns,
    suppressGridHeaderKeyboardEvent, suppressGridTabTrap,
} from './adasi-ag-columns.js';
import { MAX_NON_VIRTUAL_COLUMNS, bindEdgeToEdgeColumns, buildAutoSizeStrategy, clearUserSizedFlags, createAutoSizeScheduler, createViewportWidthResizeObserver, reapplyLeadOrderPreservingUserWidths } from './adasi-ag-autosize.js';
import { createGridTransport, rowsContainStackedSubtitle } from './adasi-ag-transport.js';
import { createLocalGridTransport, replaceLocalRows, setGridColumnsVisible } from './adasi-ag-local.js';
import { buildBulkRowSelectionConfig, buildSelectionColumnDef, createGridBulkController } from './adasi-ag-bulk.js';
import { autoBindDeclarativeBulkActions, bindBulkFormSubmission, bindDrpTransferExport, openDynamicMarkPaidModal } from './adasi-ag-bulk-actions.js';
import {
    bindExternalFilterBar, bindGlobalGridShortcuts, bootGridPersonalization,
    createInitialLoadScheduler, createMmtSatelliteLoader,
    createShortcutsDialogController, isContainerInHiddenTabPanel, observeExternalFilterChips,
    openSmartPanelForGrid, resetExternalFilterBarFields,
    resolveVisiblePrimaryGridId, shouldIgnoreGridShortcut, wireMmtWorkspaceSplitter,
} from './adasi-ag-interactions.js';
import { bindGridCommands, chipFiltersFor } from './adasi-ag-commands.js';
import { applyInitialGridFilters, sanitizeInitialFilters } from './adasi-ag-deeplink.js';
import { createRecordsController, resolveGridMode } from './adasi-ag-records.js';
import { askForFirstWindow, initialListQuery, takeFirstWindow } from './adasi-ag-first-window.js';
import { createViewportScrollbar } from './adasi-ag-scrollbar.js';
import { bindCellFocusDismiss, createGridQbeUiSync, createSortFilterHandlers } from './adasi-ag-grid-events.js';
import { buildSelectionDrillOverrides, createActionsColumnSync, sanitizeDrillKey, setRecordDetailHandler, withDrillColumn, withLeadColumnsFirst, withoutDrillColumnState } from './adasi-ag-drill.js';
import { createRecordDetailLauncher, serverWindowFromLoaded } from './adasi-ag-record-dialog.js';
import { applyGridColumnSearchFilter, clearGridAllFiltersAndSearch } from './adasi-ag-search-dialog.js';
import { createCornerFilterController } from './adasi-ag-corner-filter.js';
import { createRowCommandsController } from './adasi-ag-row-commands.js';
import { createInlineGridController } from './adasi-ag-inline-controller.js';
import { createInlineDateEditorClass, createInlineInputEditorClass, createInlineSelectEditorClass } from './adasi-ag-inline-editors.js';
import { showMmtDialog } from './adasi-ag-mmt-dialog.js';
import { areSingleKeyShortcutsEnabled, createGridToolbar } from './adasi-ag-toolbar.js';
import { createGridCopyController, hasActiveTextSelection } from './adasi-ag-copy.js';

export {
    buildColumnDefs,
    readGridConfig,
    readGridI18n,
    registerAdasiAgGridModules,
    shouldIgnoreGridShortcut,
    suppressGridHeaderKeyboardEvent,
    suppressGridTabTrap,
};

const GRID_SELECTOR = '[data-adasi-ag-grid]';
const INTERACTIVE_CLICK_SELECTOR = 'a, button, input, select, textarea, label, [role="button"], [data-ui-dropdown-trigger], [data-ui-modal-open], [popovertarget], [data-mmt-ignore], [col-id="ag-Grid-SelectionColumn"], .ag-selection-checkbox, .ag-checkbox-input-wrapper, [col-id="__drill"], [data-ag-drill]';

const instancesByElement = new WeakMap();
const instancesById = new Map();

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

    // Both are fetched while the grid is built.
    askForFirstWindow(container, { config, doc, win, fetchFn });
    if (config.tableKey) import('./adasi-ag-personalize.js').catch(() => {});
    const gridId = String(config.id || container.id || `adasi-grid-${instancesById.size + 1}`);
    const variant = normalizeGridVariant(config.variant || container.dataset?.gridVariant || 'index');
    const mode = resolveGridMode({ container, config, doc }); // auto -> records for a sole index grid
    const dataUrl = String(config.dataUrl || container.dataset?.gridUrl || '').trim();
    const rawColumns = Array.isArray(config.columns) ? config.columns : [];
    const columns = config.unpinDataColumns ? stripDefaultPinnedColumns(rawColumns) : rawColumns;
    const selectable = Boolean(config.selectable) && mode !== 'infinite';
    const enforceRowSelectable = config.enforceRowSelectable !== undefined ? Boolean(config.enforceRowSelectable) : true;
    const hideActionsColumn = Boolean(config.hideActionsColumn);
    const demotePrimaryLink = Boolean(config.demotePrimaryLink);
    const useCornerFilter = Boolean(config.cornerFilter) && config.qbe !== false;
    const qbeEnabled = config.qbe !== false;
    const pageSizes = Array.isArray(config.pageSizes) && config.pageSizes.length > 0 ? config.pageSizes : [10, 25, 50, 100];

    const {
        viewportEl, footerEl, liveRegionEl, progressEl, errorEl, errorMsgEl, retryBtnEl,
        emptyEl, emptyTitleEl, emptyDescEl, clearFiltersBtnEl, qbeToggleBtnEl, refreshBtnEl,
        shortcutsBtnEl, shortcutsDialogEl, bulkBarEl, bulkCountEl, bulkTotalEl, bulkClearBtnEl,
        statusSelectionEl, filterBarEl, externalChipsEl, chipsHostEl, mmtWorkspaceEl,
    } = queryGridContainerRefs(container, config, doc);

    const { columnLabels, columnMetaMap, columnValueLabels } = buildColumnDictionaries(columns);

    const state = {
        ...initialListQuery({ config, filterBarEl, win }),
        total: Math.max(0, Number(config.initialPagination?.total) || 0),
        lastPage: Math.max(1, Number(config.initialPagination?.last_page) || 1),
        from: Math.max(0, Number(config.initialPagination?.from) || 0),
        to: Math.max(0, Number(config.initialPagination?.to) || 0),
        // Filter row is open by default; a grid opts out with :qbe-open="false".
        qbeVisible: Boolean((config.qbeOpen ?? true) && qbeEnabled),
        hasCornerFilter: useCornerFilter,
        // Rows that came with the page decide the row height before the first draw.
        hasStackedCells: columns.some((col) => col?.stacked === true) || rowsContainStackedSubtitle(config.initialRows),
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
    const pendingOperators = new Map();
    let suppressFilterChanged = false;
    let applyingViewState = false;
    const setApplyingView = (flag) => { applyingViewState = Boolean(flag); };
    let personalization = null;
    const persistViewLayout = () => {
        if (!applyingViewState) personalization?.persistWorkingCache?.({ dirty: true });
    };

    applyViewportHeight(viewportEl, config.height);

    const { announce, setLoadingState, showErrorState, clearErrorState, syncEmptyState } = createGridUiController({
        container, viewportEl, liveRegionEl, progressEl, errorEl, errorMsgEl,
        emptyEl, emptyTitleEl, emptyDescEl, clearFiltersBtnEl, refreshBtnEl,
        config, mode, state, i18n, win, getGridApi: () => gridApi,
    });

    const bulk = createGridBulkController({
        container, viewportEl, gridId, bulkBarEl, bulkCountEl, bulkTotalEl,
        statusSelectionEl, persistAcrossWindows: mode === 'records', enforceRowSelectable,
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

    const cleanups = [];
    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };
    const inlineController = createInlineGridController({
        container, viewportEl, gridId, config, columns, i18n, doc, win, fetchFn,
        getGridApi: () => gridApi, getPrimaryGridId: () => resolveVisiblePrimaryGridId(instancesById),
        announce, listen, onRowsUpdated: (rows) => rowCommands?.syncCapabilities?.(rows),
    });
    if (inlineController) cleanups.push(() => inlineController.destroy());

    const pager = mode === 'local'
        ? Object.freeze({ render() {}, destroy() {} })
        : createAdasiAgPager({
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
                const run = () => { state.page = nextPage; void transport.fetchPaginatedPage({ announcePage: true }); };
                if (inlineController?.isDirty?.()) { void inlineController.guardTransition(run); return; }
                run();
            },
            onPageSizeChange: (nextPerPage) => {
                if (nextPerPage === state.perPage) return;
                const run = () => { state.perPage = nextPerPage; state.page = 1; persistViewLayout(); void transport.reload({ resetPage: true }); };
                if (inlineController?.isDirty?.()) { void inlineController.guardTransition(run); return; }
                run();
            },
        });

    const transportShared = {
        container, gridId, mode, state, i18n, win, getGridApi: () => gridApi,
        setLoadingState, showErrorState, clearErrorState, syncEmptyState, syncBulkBar,
        onBeforeRowsApplied: (rows) => inlineController?.hydrateRows?.(rows),
        onDataReset: () => bulk.resetOnDataReload(),
        onWindowRowsApplied: () => bulk.rehydrateSelection(),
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
        onRowSpaceChanged: () => records?.remeasure(),
        onRowsDrawn: () => autoSizer.fitFirstRows(),
        takeFirstWindow: () => takeFirstWindow(container),
    };
    const transport = mode === 'local'
        ? createLocalGridTransport({ ...transportShared, columns, columnMetaMap, config, footerEl, doc })
        : createGridTransport({ ...transportShared, dataUrl, pager, fetchFn, fetchTimeoutMs: options.fetchTimeoutMs });

    const autoSizer = createAutoSizeScheduler({
        getGridApi: () => gridApi, getColumns: () => columns, userResizedCols: state.userResizedCols, state, viewportEl, win,
    });

    let cornerFilter = null;
    const qbeUi = createGridQbeUiSync({
        container, viewportEl, chipsHostEl, state, i18n, doc, pendingOperators,
        columnLabels, columnValueLabels, columnMetaMap, mode, persistViewLayout,
        transport, syncEmptyState, chipFiltersFor,
        getGridApi: () => gridApi,
        getCornerFilter: () => cornerFilter,
    });
    const { decorateFloatingFilters, syncQbeChips } = qbeUi;
    const gridLocale = createGridLocaleController({ gridId, columns, columnLabels, columnValueLabels, i18n, getGridApi: () => gridApi, hasDirtyInline: () => inlineController?.isDirty?.(), syncQbeChips });

    const clearAllFilters = () => clearGridAllFiltersAndSearch({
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
        setSuppressFilterChanged: (flag) => { suppressFilterChanged = Boolean(flag); },
    });

    // Column widths never depend on whether the filter row is shown: a grid that has one always reserves
    // the QBE input width floors, so toggling the row (`defaultColDef.floatingFilter`) moves no column.
    // `initialWidth`, not `width`: a later option update (the filter-row toggle sets `defaultColDef`) would
    // otherwise snap every column back to its def width for a frame and drop drag-resized widths.
    const toInitialWidths = (defs) => defs.map(({ width, children, ...def }) => ({
        ...def,
        ...(width !== undefined && def.initialWidth === undefined ? { initialWidth: width } : {}),
        ...(Array.isArray(children) ? { children: toInitialWidths(children) } : {}),
    }));
    const drillKey = sanitizeDrillKey(config.drillAction);
    let recordDetailWindow = null;
    const openRecordDetailForNode = createRecordDetailLauncher({
        config,
        win,
        getGridApi: () => gridApi,
        getRowCommands: () => rowCommands,
        getRecordDetailWindow: () => recordDetailWindow,
    });
    const hasRecordDetailArrow = Boolean(config.recordDetailDrill && !drillKey);
    if (hasRecordDetailArrow) {
        setRecordDetailHandler(container, openRecordDetailForNode);
    }
    const syncActionsColumn = hideActionsColumn ? () => {} : createActionsColumnSync({ drillKey, columns, container });
    const buildCurrentColumnDefs = () => toInitialWidths(withDrillColumn(buildColumnDefs(columns, {
        variant, mode, qbeVisible: qbeEnabled, initialSort: state.sort, hostEl: container, gridId, i18n,
        onActionComplete: () => void transport.reload({ resetPage: false }), onOpenSmartPanel: openSmartPanel,
        doc, win, fetchImpl: fetchFn, skipActionKeys: drillKey ? [drillKey] : [], hideActionsColumn, demotePrimaryLink, drillKey, inlineController,
    }), { drillKey, hostEl: container, i18n, doc, win, inSelectionColumn: selectable })).map((definition) => ({
        ...definition,
        headerValueGetter: () => columnLabels[definition.colId] ?? definition.headerName ?? '',
    }));

    const setQbeVisible = (visible, { silent = false } = {}) => {
        if (!qbeEnabled) return;
        const next = Boolean(visible);
        state.qbeVisible = next;
        container.dataset.qbeOpen = next ? 'true' : 'false';
        const qbeToggles = container.querySelectorAll?.('[data-adasi-grid-qbe-toggle]');
        const syncToggle = (btn) => {
            btn.setAttribute(btn.getAttribute('role') === 'menuitemcheckbox' ? 'aria-checked' : 'aria-pressed', next ? 'true' : 'false');
            syncFilterToggleIcons(btn, next);
        };
        if (qbeToggles?.forEach) {
            qbeToggles.forEach(syncToggle);
        } else if (qbeToggleBtnEl) {
            syncToggle(qbeToggleBtnEl);
        }
        syncQbeChips();
        if (gridApi) {
            const prevFilterModel = typeof gridApi.getFilterModel === 'function' ? (gridApi.getFilterModel() || {}) : {};
            const hasPrevFilters = Object.keys(prevFilterModel).length > 0;
            suppressFilterChanged = true;
            setApplyingView(true);
            try {
                gridOptions.defaultColDef = { ...gridOptions.defaultColDef, floatingFilter: next };
                gridApi.setGridOption('defaultColDef', gridOptions.defaultColDef);
                if (hasPrevFilters && typeof gridApi.setFilterModel === 'function') {
                    gridApi.setFilterModel(prevFilterModel);
                }
            } finally {
                setApplyingView(false);
                suppressFilterChanged = false;
            }
            decorateFloatingFilters();
            cornerFilter?.sync?.();
            if (state.isEmpty) syncEmptyState(true);
            const afterQbeLayout = () => {
                if (state.destroyed) return;
                if (next) decorateFloatingFilters();
                cornerFilter?.sync?.();
                if (state.isEmpty) syncEmptyState(true);
            };
            if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(() => setTimeout(afterQbeLayout, 0));
            else setTimeout(afterQbeLayout, 0);
        }
        if (!silent) {
            announce(next
                ? (i18n?.a11y?.filters_shown || 'Column filter row shown')
                : (i18n?.a11y?.filters_hidden || 'Column filter row hidden'));
        }
    };

    const toggleQbe = () => setQbeVisible(!state.qbeVisible);
    const shortcutsDialog = createShortcutsDialogController(shortcutsDialogEl, win);

    const densityMetrics = resolveDensityMetrics(resolveDensityKey(rootEl), {
        stacked: state.hasStackedCells,
        coarsePointer: isCoarsePointer(win),
    });
    const styleNonce = extractStyleNonce(doc);
    const popupParent = container?.closest?.('dialog') || doc?.body || null;

    const sortFilterHandlers = createSortFilterHandlers({
        state, mode, i18n, columnLabels, columnMetaMap, pendingOperators, transport, announce,
        syncEmptyState, syncQbeChips, persistViewLayout, autoSizer,
        isApplyingViewState: () => applyingViewState,
        setApplyingViewState: setApplyingView,
        isFilterChangeSuppressed: () => suppressFilterChanged,
        setFilterChangeSuppressed: (flag) => { suppressFilterChanged = flag; },
        getGridApi: () => gridApi, inlineController,
    });

    const inlineEditorShared = inlineController ? inlineController.getEditorSharedParams() : {};
    const gridOptions = {
        theme: createAdasiAgTheme({ themeBase, variant, rootEl, stacked: state.hasStackedCells }),
        loadThemeGoogleFonts: false,
        ...(styleNonce ? { styleNonce } : {}),
        ...(doc?.head ? { themeStyleContainer: doc.head } : {}),
        rowModelType: mode === 'infinite' ? 'infinite' : 'clientSide',
        enableFilterHandlers: true,
        components: {
            agDateInput: createAdasiAgDateInputClass({ hostEl: container, i18n, doc, win }),
            ...(inlineController ? {
                adasiInlineText: createInlineInputEditorClass({ numeric: false, ...inlineEditorShared }),
                adasiInlineNumber: createInlineInputEditorClass({ numeric: true, ...inlineEditorShared }),
                adasiInlineSelect: createInlineSelectEditorClass(inlineEditorShared),
                adasiInlineDate: createInlineDateEditorClass(inlineEditorShared),
            } : {}),
        },
        ...(popupParent ? { popupParent: popupParent } : {}),
        columnDefs: buildCurrentColumnDefs(),
        autoSizeStrategy: buildAutoSizeStrategy({ mode, columns, shouldAutoSizeColumns: autoSizer.shouldAutoSizeColumns }),
        suppressColumnVirtualisation: columns.length <= MAX_NON_VIRTUAL_COLUMNS,
        defaultColDef: {
            sortable: true,
            resizable: true,
            filter: false,
            suppressHeaderFilterButton: true,
            floatingFilter: state.qbeVisible,
            suppressHeaderKeyboardEvent: suppressGridHeaderKeyboardEvent,
            suppressKeyboardEvent: suppressGridTabTrap,
            minWidth: 96,
        },
        ...(inlineController ? {
            stopEditingWhenCellsLoseFocus: true,
            tabToNextCell: inlineController.handleTabToNextCell,
            onCellEditingStarted: () => inlineController.onCellEditingStarted(),
            onCellEditingStopped: () => inlineController.onCellEditingStopped(),
        } : {}),
        rowHeight: densityMetrics.rowHeight,
        headerHeight: densityMetrics.headerHeight,
        floatingFiltersHeight: densityMetrics.floatingFiltersHeight,
        domLayout: config.height === 'auto' && (mode === 'paginated' || mode === 'local') ? 'autoHeight' : 'normal',
        alwaysShowHorizontalScroll: mode === 'records' || rootEl?.dataset?.surface === 'flush' || container.classList?.contains?.('ui-ag-grid--flush'),
        animateRows: false,
        suppressColumnMoveAnimation: mode !== 'infinite', // until the first rows are drawn (fitFirstRows)
        alwaysMultiSort: false,
        suppressCellFocus: false,
        enableCellTextSelection: true, // lets users select and copy text inside cells
        suppressNoRowsOverlay: true,
        suppressLoadingOverlay: true,
        getLocaleText: gridLocale.getLocaleText,
        ...(mode !== 'infinite' ? { getRowId: (params) => String(params.data?.id ?? '') } : {}),
        getRowClass: (params) => {
            if (params?.node?.rowPinned === 'bottom') return 'ui-ag-row--totals';
            if (state.activeMmtRowId && params?.data?.id === state.activeMmtRowId) return 'ui-ag-row--mmt-active';
            return undefined;
        },
        ...(selectable ? { rowSelection: buildBulkRowSelectionConfig({ enforceRowSelectable }), selectionColumnDef: buildSelectionColumnDef(buildSelectionDrillOverrides({ drillKey, hostEl: container, i18n, doc, win })) } : {}),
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
        onGridReady: (event) => {
            const readyApi = event?.api || gridApi;
            if (selectable) reapplyLeadOrderPreservingUserWidths(readyApi, state.userResizedCols);
            decorateFloatingFilters();
            if (mode === 'infinite') autoSizer.schedule();
        },
        onFirstDataRendered: () => {
            decorateFloatingFilters();
            if (mode === 'infinite') autoSizer.schedule();
        },
        onModelUpdated: (event) => {
            syncActionsColumn(event?.api);
            if (mode === 'infinite') autoSizer.schedule();
        },
        onVirtualColumnsChanged: () => decorateFloatingFilters(),
        onSortChanged: sortFilterHandlers.onSortChanged,
        onFilterChanged: sortFilterHandlers.onFilterChanged,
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
        // MMT opens as a dialog: Infor Unified grids use the toolbar's Record Details (one checked row);
        // the card surface (no command bar) keeps opening it from a row click.
        onRowClicked: (event) => {
            const colId = String(event?.column?.getColId?.() || event?.column?.colId || '');
            if (hideActionsColumn || colId === 'ag-Grid-SelectionColumn' || colId === '__drill' || hasActiveTextSelection(win)) return;
            if (!mmtWorkspaceEl || event?.node?.rowPinned || event?.event?.target?.closest?.(INTERACTIVE_CLICK_SELECTOR) || !event?.data?.meta?.mmt_url) return;
            showMmtDialog(mmtWorkspaceEl.querySelector('[data-mmt-dialog]'), win);
            loadMmtSatelliteForRow(event.data);
        },
    };

    gridApi = createGridFn(viewportEl, gridOptions);

    const disconnectThemeObserver = observeRootThemeAndDensity({
        rootEl,
        win,
        onDensityChange: (nextDensity) => {
            syncGridDensity(gridApi, nextDensity, { stacked: state.hasStackedCells, coarsePointer: isCoarsePointer(win) });
            autoSizer.schedule();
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

    cleanups.push(
        () => autoSizer.cancel(),
        () => takeFirstWindow(container)?.controller?.abort(),
        bindEdgeToEdgeColumns({ api: gridApi, rootEl: viewportEl, win }),
        disconnectThemeObserver,
        () => bulk.destroy(),
        () => mmtSplitter?.destroy?.(),
        () => personalization?.destroy?.(),
        observeExternalFilterChips({
            externalChipsEl,
            state,
            win,
            isSyncing: qbeUi.isSyncing,
            onResync: () => syncQbeChips(),
        }),
    );

    bindQbeCommitOnBlur({ viewportEl, listen, win });
    bindCellFocusDismiss({ doc, viewportEl, listen, getGridApi: () => gridApi });
    listen(doc, 'adasi:tab-shown', () => {
        if (!state.destroyed && !isContainerInHiddenTabPanel(container)) autoSizer.schedule();
    });
    if (mode === 'infinite') {
        cleanups.push(createViewportWidthResizeObserver({ viewportEl, win, state, shouldRun: () => !isContainerInHiddenTabPanel(container), onWidthChange: () => autoSizer.schedule() }));
    }
    const operatorMenu = createOperatorMenuController({
        container, viewportEl, doc, win, i18n, columnMetaMap, pendingOperators,
        getGridApi: () => gridApi, listen, onPendingChange: () => decorateFloatingFilters(),
    });
    cleanups.push(() => operatorMenu.destroy(), bindOperatorIconDecorator({ popupParent, win }));
    container.querySelectorAll?.('[data-adasi-grid-qbe-toggle]')?.forEach?.((btn) => {
        syncFilterToggleIcons(btn, state.qbeVisible);
        listen(btn, 'click', () => toggleQbe());
    });
    listen(retryBtnEl, 'click', () => void transport.reload({ resetPage: false }));
    listen(clearFiltersBtnEl, 'click', () => clearAllFilters());
    listen(shortcutsBtnEl, 'click', () => shortcutsDialog.open());
    listen(bulkClearBtnEl, 'click', () => bulk.resetOnDataReload());

    // Deep-link column filters land after the saved view so the link shows exactly what it promised.
    const deepLinkFilters = sanitizeInitialFilters(config.initialFilters, columnMetaMap);
    const applyDeepLink = () => applyInitialGridFilters({
        filters: deepLinkFilters, state, getGridApi: () => gridApi, columnMetaMap, setQbeVisible, syncQbeChips, setApplyingView,
    });
    const initialLoader = createInitialLoadScheduler({
        container, doc, listen, mode, config, dataUrl, state, deepLinkFilters, getGridApi: () => gridApi, transport, syncEmptyState,
    });
    const reloadIfReady = (opts) => {
        if (!(initialLoader.hasStarted() || (!isContainerInHiddenTabPanel(container) && !config.tableKey))) return Promise.resolve();
        if (inlineController?.isDirty?.() && !opts?.bypassInlineGuard) {
            return inlineController.guardTransition(() => transport.reload(opts));
        }
        return transport.reload(opts);
    };
    listen(refreshBtnEl, 'click', () => void reloadIfReady({ resetPage: false }));
    listen(container, 'adasi:ag-grid:refresh', (event) => void reloadIfReady({ resetPage: Boolean(event?.detail?.resetPage) }));

    listen(win, 'adasi:locale-changed', gridLocale.commit);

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

    const records = mode === 'records' ? createRecordsController({ container, viewportEl, config, state, i18n, doc, win, getGridApi: () => gridApi, transport, listen, onWindowRowsApplied: () => bulk.rehydrateSelection(), inlineController }) : null;
    cleanups.push(() => records?.destroy());
    if (useCornerFilter) {
        cornerFilter = createCornerFilterController({
            container, viewportEl, state, i18n, doc, win, toggleQbe, clearAllFilters,
            hasActiveFilters: () => Boolean(state.search || Object.keys(state.filters || {}).length > 0),
            onHeaderResize: () => { if (!state.destroyed && state.isEmpty) syncEmptyState(true); },
            listen,
        });
        cleanups.push(() => cornerFilter?.destroy?.());
    }
    if (container?.addEventListener) {
        listen(container, 'adasi:ag-grid:loaded', (event) => {
            recordDetailWindow = serverWindowFromLoaded(event?.detail);
        });
        listen(container, 'adasi:ag-grid:records-sync', (event) => {
            const offset = event?.detail?.offset;
            if (recordDetailWindow && event?.detail?.pending !== true && Number.isInteger(offset) && offset >= 0) {
                recordDetailWindow = { ...recordDetailWindow, offset };
            }
        });
    }
    const shouldYieldToInlineEdit = (event) => Boolean(inlineController && (inlineController.isEditing() || inlineController.isCellEditableEvent(event)));
    const rowCommands = hideActionsColumn
        ? createRowCommandsController({ container, viewportEl, gridId, drillKey, i18n, doc, win, fetchImpl: fetchFn, getGridApi: () => gridApi, onActionComplete: () => void transport.reload({ resetPage: false }), onOpenSmartPanel: openSmartPanel, printConfig: config.print, mmtWorkspaceEl, loadMmtSatellite: mmtWorkspaceEl ? loadMmtSatelliteForRow : null, recordDialog: config.recordDialog === true, shouldYieldToInlineEdit, announce, listen })
        : null;
    if (rowCommands) {
        if (Array.isArray(config.initialRows) && config.initialRows.length > 0) rowCommands.syncCapabilities(config.initialRows);
        cleanups.push(() => rowCommands.destroy());
    }
    const copy = createGridCopyController({ container, viewportEl, doc, win, i18n, getGridApi: () => gridApi, announce, listen });
    const toolbar = createGridToolbar({
        container, viewportEl, doc, win, i18n, mode, state, transport, records, getGridApi: () => gridApi,
        setQbeVisible, toggleQbe, reload: reloadIfReady, shortcutsDialog, announce, listen,
        rowCommandsActions: rowCommands?.actions,
        onAutofit: () => { state.userResizedCols.clear(); clearUserSizedFlags(gridApi, state.userResizedCols); autoSizer.schedule(); },
        onResetCols: () => { state.userResizedCols.clear(); gridApi?.resetColumnState?.(); reapplyLeadOrderPreservingUserWidths(gridApi, state.userResizedCols); autoSizer.schedule(); },
        onClearSelection: () => bulk.resetOnDataReload(),
        onCopySelected: copy.copySelectedRows,
        shouldYieldToInlineEdit,
    });
    const viewportScrollbar = (mode !== 'records' && config.unpinDataColumns)
        ? createViewportScrollbar({ container, viewportEl, mode, state, navigator: toolbar.navigator, getGridApi: () => gridApi, getRowHeight: () => densityMetrics.rowHeight, i18n, doc, win, listen })
        : null;
    cleanups.push(() => viewportScrollbar?.destroy?.());
    bindGlobalGridShortcuts({
        doc, container, gridId, state, qbeEnabled, filterBarEl, shortcutsDialogEl, shortcutsDialog, actions: toolbar.actions, isSingleKeyEnabled: () => areSingleKeyShortcutsEnabled(win),
        getPrimaryGridId: () => resolveVisiblePrimaryGridId(instancesById), listen, toggleQbe, reload: reloadIfReady,
    });

    if (config.tableKey) {
        void bootGridPersonalization({
            container, gridId, mode, config, columns, columnMetaMap, i18n, doc, win, fetchFn, state,
            getGridApi: () => gridApi, mmtSplitter, setApplyingView,
            syncQbeChips, setQbeVisible, reload: reloadIfReady, announce,
            onLayoutApplied: () => { if (!state.destroyed && !isContainerInHiddenTabPanel(container)) autoSizer.schedule(); },
            onReady: (instance) => { personalization = instance; },
        }).catch(() => null).then(applyDeepLink).catch(() => null).finally(() => initialLoader.schedule());
    } else if (deepLinkFilters) {
        void applyDeepLink().catch(() => null).finally(() => initialLoader.schedule());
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
        previewLocale: gridLocale.preview,
        setExtraParams(nextParams = {}, { reload = true } = {}) {
            state.extraParams = nextParams && typeof nextParams === 'object' ? { ...nextParams } : {};
            if (reload) void reloadIfReady({ resetPage: true });
        },
        setSearch(nextSearch = '', { reload = true } = {}) {
            state.search = String(nextSearch ?? '').trim();
            const findInput = container?.querySelector?.('[data-adasi-grid-find-input]');
            if (findInput) findInput.value = state.search;
            if (reload) void reloadIfReady({ resetPage: true });
        },
        setColumnSearchFilter: (colKey, criterion = null) => applyGridColumnSearchFilter({
            colKey,
            criterion,
            gridApi,
            columnMetaMap,
            pendingOperators,
            state,
            syncQbeChips,
            persistViewLayout,
            reloadIfReady,
        }),
        getSearchMeta: () => ({ columns, columnMetaMap, dataUrl: config.dataUrl || '', fetchFn, state }),
        // Local mode only: replace the SSR source rows with a fresh zero-HTML payload ({ rows }) from the page.
        setLocalRows: (payload) => replaceLocalRows({ mode, destroyed: state.destroyed, transport }, payload),
        setColumnsVisible: (fields, visible) => setGridColumnsVisible(gridApi, fields, visible),
        toggleQbe,
        setQbeVisible,
        clearFilters: clearAllFilters,
        getColumnState: () => withoutDrillColumnState(gridApi?.getColumnState?.(), container),
        applyColumnState: (params) => gridApi?.applyColumnState?.(withLeadColumnsFirst(params, gridApi)) ?? false,
        resetColumnState: () => gridApi?.resetColumnState?.(),
        getSelectedRows: () => bulk.getSelectionSummary().selectedRows,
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
    cleanups.push(bindGridCommands({ container, controller, doc, win, i18n, announce }));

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
