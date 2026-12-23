/**
 * Workspace interactions for ADASI AG Grid Community:
 * - MMT Master-Detail satellite sync (180ms debounced + AbortController + AdasiServerTabs)
 * - Smart Panel drillback
 * - External `<x-ui.filter-bar>` binding (single search input; never duplicates quickFilter)
 * - Guarded global keyboard shortcuts (`/`, `f`, `r`, `?`) + shortcuts `<dialog>`
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { formatTemplate, isSafeGridUrl, setElHidden } from './adasi-ag-dom.js';
import { readExternalFilterBarState } from './adasi-ag-columns.js';
import { MMT_DEFAULT_SPLIT_RATIO, MMT_FIT_RATIO, bindMmtSplitter } from '../splitter.js';

/**
 * Saved/cached MMT ratio to apply. Absent means fit-to-page; so does exactly the old fixed default (55),
 * which earlier builds wrote into every cached and saved view even when nobody had moved the splitter.
 */
export function resolveMmtViewRatio(value) {
    const ratio = Number(value);
    return Number.isFinite(ratio) && ratio > 0 && ratio !== MMT_DEFAULT_SPLIT_RATIO ? ratio : MMT_FIT_RATIO;
}
import { withLeadColumnsFirst, withoutDrillColumnState } from './adasi-ag-drill.js';
import { clearUserSizedFlags } from './adasi-ag-autosize.js';

const GRID_SELECTOR = '[data-adasi-ag-grid]';
const MMT_FOCUS_DEBOUNCE_MS = 180;

/**
 * Detect whether a grid container currently lives inside a hidden tab panel.
 * Prevents wasted initial AJAX fetches and 0px hidden-layout renders on inactive tabs.
 */
export function isContainerInHiddenTabPanel(container) {
    if (!container) return false;
    let cur = container;
    while (cur) {
        const isPanel = cur.getAttribute?.('role') === 'tabpanel' || cur.classList?.contains?.('tab-pane');
        if (isPanel && (cur.hidden === true || cur.hasAttribute?.('hidden'))) {
            return true;
        }
        cur = cur.parentNode || cur.parentElement || null;
    }
    return false;
}

/**
 * Resolve the primary visible grid ID for global single-key shortcuts (`/`, `f`, `r`, `?`).
 */
export function resolveVisiblePrimaryGridId(instancesById) {
    if (!instancesById) return null;
    let firstId = null;
    for (const instance of instancesById.values()) {
        if (!firstId) firstId = instance.id;
        if (!isContainerInHiddenTabPanel(instance.element)) {
            return instance.id;
        }
    }
    return firstId;
}

/**
 * Defer initial grid fetch when the grid sits inside a `hidden` `.tab-pane`,
 * triggering the first fetch automatically when `adasi:tab-shown` reveals the pane.
 */
export function createInitialLoadScheduler({
    container,
    doc,
    listen,
    mode,
    config,
    dataUrl,
    state,
    deepLinkFilters = null,
    getGridApi,
    transport,
    syncEmptyState,
}) {
    let hasStarted = mode === 'infinite' && !config.tableKey && !isContainerInHiddenTabPanel(container) && config.autoLoad !== false;

    const runInitialLoad = () => {
        if (state.destroyed || hasStarted) return;
        hasStarted = true;

        if (mode === 'local') {
            void transport.reload({ resetPage: true });
            return;
        }

        if (mode === 'infinite') {
            if (dataUrl && config.autoLoad !== false) {
                const api = getGridApi();
                api?.setGridOption?.('cacheBlockSize', state.perPage);
                api?.setGridOption?.('datasource', transport.createInfiniteDatasource());
            }
            return;
        }

        if (Array.isArray(config.initialRows) && config.initialPagination) {
            const initialSortSlice = Array.isArray(config.initialSort) ? config.initialSort.slice(0, 3) : [];
            const hasSavedFilterOverride = Object.entries(state.filters || {}).some(([key, criterion]) => {
                const deepCriterion = deepLinkFilters?.[key];
                return !deepCriterion || JSON.stringify(criterion) !== JSON.stringify(deepCriterion);
            });
            const hasSavedQueryOverride = hasSavedFilterOverride
                || JSON.stringify(state.sort || []) !== JSON.stringify(initialSortSlice)
                || (Number(config.initialPagination?.per_page) > 0 && Number(state.perPage) !== Number(config.initialPagination.per_page));
            if (hasSavedQueryOverride && dataUrl && config.autoLoad !== false) {
                void transport.fetchPaginatedPage({ announcePage: false });
            } else {
                transport.applyPaginatedPayload({
                    data: config.initialRows,
                    pagination: config.initialPagination,
                    totals: config.initialTotals || {},
                });
            }
        } else if (dataUrl && config.autoLoad !== false) {
            void transport.fetchPaginatedPage({ announcePage: false });
        } else {
            syncEmptyState((config.initialRows || []).length === 0);
        }
    };

    const schedule = () => {
        if (state.destroyed) return;
        if (isContainerInHiddenTabPanel(container)) {
            listen(doc, 'adasi:tab-shown', () => {
                if (!state.destroyed && !isContainerInHiddenTabPanel(container)) {
                    runInitialLoad();
                }
            });
            return;
        }
        runInitialLoad();
    };

    return {
        hasStarted: () => hasStarted,
        schedule,
        ensureLoaded: runInitialLoad,
    };
}

/**
 * Guard global grid shortcuts (`/`, `f`, `r`, `?`, `j`, `k`, ...) against IME composition,
 * modifier chords, open modals/popovers, and editable inputs/comboboxes.
 */
export function shouldIgnoreGridShortcut(event, doc = typeof document !== 'undefined' ? document : null) {
    if (!event || event.defaultPrevented) return true;
    if (event.isComposing || event.keyCode === 229) return true;
    if (event.ctrlKey || event.metaKey || event.altKey) return true;

    const target = event.target;
    const tag = String(target?.tagName || '').toUpperCase();
    if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
        return true;
    }
    if (target?.isContentEditable || target?.getAttribute?.('contenteditable') === 'true') {
        return true;
    }
    if (target?.closest?.('input, select, textarea, [contenteditable="true"], [role="combobox"]')) {
        return true;
    }

    if (doc?.querySelector) {
        if (doc.querySelector('dialog[open]')) return true;
        try {
            if (doc.querySelector('[popover]:popover-open')) return true;
        } catch {
            // Older environments without :popover-open selector support.
        }
        if (doc.querySelector('[data-smart-panel]:not(.tw\\:hidden):not([hidden])')) return true;
        if (doc.querySelector('.ui-calendar-panel:not([hidden]), .ag-popup-child, .ag-cell-inline-editing, .ag-custom-component-popup, [data-adasi-select-popover][data-ui-select-open="true"], .ui-ag-operator-menu[data-ui-op-menu-open="true"], [data-ui-status-filter-open="true"]')) return true;
    }

    return false;
}

export function openSmartPanelForGrid(url, { container, doc, win, triggerEl = null }) {
    if (!isSafeGridUrl(url)) return;
    if (typeof win?.AdasiSmartPanel?.open === 'function') {
        win.AdasiSmartPanel.open(url, triggerEl);
        return;
    }
    if (doc?.createElement) {
        const proxy = doc.createElement('button');
        proxy.type = 'button';
        proxy.hidden = true;
        proxy.setAttribute('data-smart-panel-trigger', 'true');
        proxy.setAttribute('data-smart-panel-url', url);
        container.appendChild(proxy);
        proxy.click();
        proxy.remove();
    }
}

export function createMmtSatelliteLoader({ container, gridId, mmtWorkspaceEl, state, doc, win, onActiveRowChange = null }) {
    return (rowData) => {
        if (!mmtWorkspaceEl || !rowData?.meta?.mmt_url) return;
        const rawUrl = String(rowData.meta.mmt_url).trim();
        if (!isSafeGridUrl(rawUrl) || rawUrl === state.lastMmtUrl) return;

        if (state.mmtTimer) {
            clearTimeout(state.mmtTimer);
            state.mmtTimer = null;
        }

        state.mmtTimer = setTimeout(() => {
            state.mmtTimer = null;
            if (state.destroyed) return;

            state.lastMmtUrl = rawUrl;
            const prevRowId = state.activeMmtRowId;
            state.activeMmtRowId = rowData.id || null;
            if (prevRowId !== state.activeMmtRowId && typeof onActiveRowChange === 'function') {
                onActiveRowChange(state.activeMmtRowId, prevRowId);
            }

            const refBadge = mmtWorkspaceEl.querySelector('[data-mmt-active-ref]');
            const refBar = mmtWorkspaceEl.querySelector('[data-mmt-ref-bar]');
            const refText = String(rowData.meta?.mmt_ref || '').trim();
            if (refBadge) {
                refBadge.textContent = refText;
                setElHidden(refBadge, !refText);
                if (refBar) refBar.hidden = !refText;
            }

            const targetSelector = mmtWorkspaceEl.dataset?.mmtSatelliteTarget;
            const satellitePane = (targetSelector && doc?.querySelector?.(targetSelector))
                || mmtWorkspaceEl.querySelector('[data-mmt-satellite][data-server-tabs-container]');

            if (satellitePane?.id && typeof win?.AdasiServerTabs?.navigate === 'function') {
                let resolved = rawUrl;
                try {
                    const origin = win?.location?.origin || 'http://localhost';
                    const parsed = new URL(rawUrl, origin);
                    const activeTab = satellitePane.querySelector('[data-server-tab][aria-current="page"]')?.dataset?.tabName;
                    if (activeTab && !parsed.searchParams.has('tab')) {
                        parsed.searchParams.set('tab', activeTab);
                    }
                    resolved = parsed.toString();
                } catch {
                    resolved = rawUrl;
                }
                win.AdasiServerTabs.navigate(`#${satellitePane.id}`, resolved, { pushHistory: false });
            }

            const CustomEvt = win?.CustomEvent || (typeof CustomEvent !== 'undefined' ? CustomEvent : null);
            if (CustomEvt) {
                container.dispatchEvent(new CustomEvt('adasi:ag-grid:mmt-select', {
                    bubbles: true,
                    detail: { gridId, row: rowData, url: rawUrl },
                }));
            }
        }, MMT_FOCUS_DEBOUNCE_MS);
    };
}

export function bindExternalFilterBar({ filterBarEl, state, listen, scheduleDebouncedReload, reload }) {
    if (!filterBarEl) return;

    const ownsSearchInput = Boolean(filterBarEl.querySelector?.('input[type="search"], input[name="search"], input[name="q"]'));
    const computeSig = (snap) => JSON.stringify([ownsSearchInput ? (snap.search || '') : '', snap.extraParams || {}]);
    let lastSig = computeSig({ search: state.search, extraParams: state.extraParams });

    const syncExternalFilterState = ({ immediate = false, force = false } = {}) => {
        const next = readExternalFilterBarState(filterBarEl);
        const nextSig = computeSig(next);
        if (ownsSearchInput) {
            state.search = next.search;
        }
        state.extraParams = next.extraParams;
        if (state.resettingExternal) {
            lastSig = nextSig;
            return;
        }
        if (!force && nextSig === lastSig) {
            return;
        }
        lastSig = nextSig;
        if (immediate) {
            if (state.qbeTimer) {
                clearTimeout(state.qbeTimer);
                state.qbeTimer = null;
            }
            void reload({ resetPage: true });
            return;
        }
        scheduleDebouncedReload();
    };

    listen(filterBarEl, 'input', (e) => {
        const tag = String(e.target?.tagName || '').toUpperCase();
        if (tag === 'INPUT' || tag === 'TEXTAREA') {
            syncExternalFilterState({ immediate: false });
        }
    });

    listen(filterBarEl, 'search', () => syncExternalFilterState({ immediate: true }));
    listen(filterBarEl, 'change', () => syncExternalFilterState({ immediate: false }));
    listen(filterBarEl, 'adasi:filter-bar:change', (e) => {
        const reason = String(e?.detail?.reason || '');
        const immediate = reason === 'remove' || reason === 'reset' || reason === 'enter' || reason === 'search' || reason === 'change';
        syncExternalFilterState({ immediate });
    });

    listen(filterBarEl, 'submit', (e) => {
        e.preventDefault();
        syncExternalFilterState({ immediate: true, force: true });
    });

    const extResetBtn = filterBarEl.querySelector('[data-filter-bar-reset]');
    listen(extResetBtn, 'click', () => {
        setTimeout(() => {
            syncExternalFilterState({ immediate: true });
        }, 0);
    });
}

export function removeGridQbeFilter({ colKey, gridApi, state, mode, syncQbeChips, persistViewLayout, transport, syncEmptyState }) {
    if (!gridApi) return;
    const model = { ...(gridApi.getFilterModel?.() || {}) };
    const hadInAg = Object.prototype.hasOwnProperty.call(model, colKey);
    if (hadInAg) {
        delete model[colKey];
        gridApi.setFilterModel?.(model);
    }
    if (!hadInAg && Object.prototype.hasOwnProperty.call(state.filters, colKey)) {
        const next = { ...state.filters };
        delete next[colKey];
        state.filters = next;
        syncQbeChips();
        persistViewLayout();
        void transport.reload({ resetPage: true });
    }
}

export function clearGridQbeFilters({ gridApi, state, syncQbeChips, persistViewLayout, transport }) {
    const hadAgFilters = Object.keys(gridApi?.getFilterModel?.() || {}).length > 0;
    gridApi?.setFilterModel?.(null);
    if (!hadAgFilters && Object.keys(state.filters).length > 0) {
        state.filters = {};
        syncQbeChips();
        persistViewLayout();
        void transport.reload({ resetPage: true });
    }
}

export function resetExternalFilterBarFields(filterBarEl, win) {
    if (!filterBarEl) return;
    win?.AdasiFilterBar?.reset?.(filterBarEl);
    filterBarEl.querySelectorAll('input, select, textarea').forEach((el) => {
        const type = String(el.getAttribute?.('type') || '').toLowerCase();
        if (
            type === 'button'
            || type === 'submit'
            || type === 'reset'
            || type === 'file'
            || el.getAttribute?.('name') === '_token'
            || el.getAttribute?.('data-filter-bar-preserve') === 'true'
        ) {
            return;
        }
        if (type === 'checkbox' || type === 'radio') {
            el.checked = false;
        } else {
            el.value = el.getAttribute?.('data-default-value') ?? '';
        }
        if (String(el.tagName || '').toUpperCase() === 'SELECT') {
            win?.AdasiSelect?.sync?.(el);
        }
    });
    const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
    if (CustomEvt && typeof filterBarEl.querySelectorAll === 'function') {
        filterBarEl.querySelectorAll('[data-ui-browse-hidden-bag]').forEach((bag) => bag.replaceChildren?.());
        filterBarEl.querySelectorAll('[data-ui-browse-field]').forEach((fieldEl) => {
            if (fieldEl.dataset?.lookupMode === 'multi') {
                fieldEl.dataset.lookupMultiValues = '[]';
                fieldEl.dataset.lookupMultiLabels = '{}';
            }
            const disp = fieldEl.querySelector?.('[data-ui-browse-display]');
            disp?.removeAttribute?.('title');
            disp?.removeAttribute?.('data-ui-tooltip');
        });
        filterBarEl.querySelectorAll('[data-ui-browse-clear]').forEach((btn) => { btn.hidden = true; });
        filterBarEl.querySelectorAll('[data-adasi-date-range]').forEach((pickerEl) => {
            pickerEl.dispatchEvent?.(new CustomEvt('adasi:calendar-reset'));
        });
    }
}

/**
 * Preserve active QBE chips whenever an external `<x-ui.filter-bar>` re-renders shared `[data-filter-bar-chips]`.
 */
export function observeExternalFilterChips({ externalChipsEl, state, win, isSyncing, onResync }) {
    if (!externalChipsEl) return () => {};
    const ObserverCtor = win?.MutationObserver || (typeof MutationObserver !== 'undefined' ? MutationObserver : null);
    if (typeof ObserverCtor !== 'function') return () => {};

    const observer = new ObserverCtor(() => {
        if (isSyncing() || state.destroyed) return;
        if (Object.keys(state.filters).length === 0) return;
        const missingQbe = !externalChipsEl.querySelector?.('[data-ag-qbe-chip]');
        const hiddenWithQbe = externalChipsEl.hidden || externalChipsEl.classList?.contains?.('tw:hidden');
        if (missingQbe || hiddenWithQbe) {
            onResync();
        }
    });
    observer.observe(externalChipsEl, {
        childList: true,
        attributes: true,
        attributeFilter: ['class', 'hidden'],
    });
    return () => observer.disconnect();
}

export function createShortcutsDialogController(shortcutsDialogEl, win) {
    return {
        open() {
            if (!shortcutsDialogEl) return;
            if (typeof win?.AdasiModal?.show === 'function') {
                win.AdasiModal.show(shortcutsDialogEl);
            } else if (typeof shortcutsDialogEl.showModal === 'function') {
                if (!shortcutsDialogEl.open) shortcutsDialogEl.showModal();
            } else {
                shortcutsDialogEl.setAttribute('open', '');
            }
        },
        close() {
            if (!shortcutsDialogEl) return;
            if (typeof win?.AdasiModal?.hide === 'function') {
                win.AdasiModal.hide(shortcutsDialogEl);
            } else if (typeof shortcutsDialogEl.close === 'function' && shortcutsDialogEl.open) {
                shortcutsDialogEl.close();
            } else {
                shortcutsDialogEl.removeAttribute('open');
            }
        },
    };
}

/**
 * Infor LN keyboard shortcuts for the primary grid (or the grid that holds focus):
 * u/r refresh, c new, f find, - filter row, / first filter cell, p print (export), b bookmark,
 * j/k next/previous record, g t toolbar, ? help; Home/End/PageUp/PageDown move between record sets
 * while focus is on the grid but outside the cells (inside the cells AG Grid and the records
 * controller own those keys). Single-key shortcuts obey the user's on/off switch (WCAG 2.1.4).
 */
export function bindGlobalGridShortcuts({
    doc,
    container,
    gridId,
    state,
    qbeEnabled,
    filterBarEl,
    shortcutsDialogEl,
    shortcutsDialog,
    getPrimaryGridId,
    listen,
    toggleQbe,
    reload,
    actions = {},
    isSingleKeyEnabled = () => true,
}) {
    if (!doc) return;
    let chordStartedAt = 0;

    const focusSearchFallback = () => {
        const searchInput = filterBarEl?.querySelector?.('input[type="search"], input[name="search"], input[name="q"]')
            || doc.querySelector('[data-adasi-filter-bar] input[type="search"], [data-adasi-filter-bar] input[name="search"]');
        if (searchInput && typeof searchInput.focus === 'function') {
            searchInput.focus();
            return true;
        }
        return false;
    };

    listen(doc, 'keydown', (event) => {
        if (state.destroyed) return;

        const focusedGrid = event.target?.closest?.(GRID_SELECTOR);
        if (focusedGrid && focusedGrid !== container) return;
        if (!focusedGrid && getPrimaryGridId() !== gridId) return;

        if (event.key === '?' && shortcutsDialogEl?.open) {
            event.preventDefault();
            shortcutsDialog.close();
            return;
        }

        if (shouldIgnoreGridShortcut(event, doc)) return;

        const key = event.key;
        const run = (fn) => {
            if (typeof fn !== 'function') return false;
            const result = fn();
            if (result === false) return false;
            event.preventDefault();
            return true;
        };

        // Set navigation keys act only while focus is on this grid but outside its cells and inputs.
        if (key === 'Home' || key === 'End' || key === 'PageUp' || key === 'PageDown') {
            if (focusedGrid !== container || event.target?.closest?.('.ag-root')) return;
            const map = { Home: actions.firstSet, End: actions.lastSet, PageUp: actions.previousSet, PageDown: actions.nextSet };
            run(map[key]);
            return;
        }

        if (key === 'Delete') {
            run(actions.deleteSelected);
            return;
        }

        if (key.length !== 1 || !isSingleKeyEnabled()) return;

        if (chordStartedAt && Date.now() - chordStartedAt < 1500) {
            chordStartedAt = 0;
            if (key === 't') {
                run(actions.focusToolbar);
                return;
            }
        }
        chordStartedAt = 0;

        switch (key) {
            case 'g':
                chordStartedAt = Date.now();
                break;
            case '/':
                if (qbeEnabled && run(actions.focusFilterRow)) break;
                if (!run(actions.find) && focusSearchFallback()) event.preventDefault();
                break;
            case 'f':
                if (run(actions.find)) break;
                if (focusSearchFallback()) {
                    event.preventDefault();
                } else if (qbeEnabled) {
                    event.preventDefault();
                    toggleQbe();
                }
                break;
            case '-':
                if (qbeEnabled) {
                    event.preventDefault();
                    toggleQbe();
                }
                break;
            case 'r':
            case 'u':
                event.preventDefault();
                void reload({ resetPage: false });
                break;
            case 'c':
                run(actions.create);
                break;
            case 'd':
                run(actions.duplicate);
                break;
            case 'p':
                run(actions.print);
                break;
            case 'b':
                run(actions.bookmark);
                break;
            case 'j':
                run(actions.nextRecord);
                break;
            case 'k':
                run(actions.previousRecord);
                break;
            case '?':
                event.preventDefault();
                shortcutsDialog.open();
                break;
            default:
                break;
        }
    });
}

/**
 * Bind resizable `<x-ui.mmt-workspace>` splitter when `data-mmt-resizable="true"`.
 */
export function wireMmtWorkspaceSplitter({ mmtWorkspaceEl, i18n, win, onChange = () => {} }) {
    if (!mmtWorkspaceEl || mmtWorkspaceEl.dataset?.mmtResizable !== 'true') {
        return null;
    }

    const splitterT = i18n?.splitter || {};
    // No saved ratio ("fit" or absent) => the master grid fills the visible page until the user resizes.
    const initialRatio = resolveMmtViewRatio(mmtWorkspaceEl.dataset?.mmtInitialRatio);
    const initialOrientation = mmtWorkspaceEl.dataset?.mmtInitialOrientation || 'vertical';

    return bindMmtSplitter({
        workspaceEl: mmtWorkspaceEl,
        windowRef: win,
        initialRatio,
        initialOrientation,
        onChange,
        formatValueText: (ratio) => formatTemplate(splitterT.ratio_value || ':ratio% master pane', { ratio }),
        formatAnnouncement: (ratio) => formatTemplate(splitterT.ratio_announcement || 'Master pane resized to :ratio%', { ratio }),
        resetAnnouncement: (ratio) => formatTemplate(splitterT.reset_announcement || 'Split pane reset to default (:ratio%)', { ratio }),
        orientationAnnouncements: {
            horizontal: splitterT.orientation_horizontal || 'Switched to side-by-side layout',
            vertical: splitterT.orientation_vertical || 'Switched to top-bottom layout',
        },
        toggleLabels: {
            toHorizontal: splitterT.toggle_horizontal || 'Side-by-side split',
            toVertical: splitterT.toggle_vertical || 'Top-bottom split',
        },
    });
}

/**
 * Lazily import and attach `adasi-ag-personalize.js` ONLY when `config.tableKey` is configured.
 * Resolves initial view (SSR default vs per-user cache) and applies it before initial data fetch.
 */
export async function bootGridPersonalization({
    container,
    gridId,
    mode = 'paginated',
    config,
    columns,
    columnMetaMap,
    i18n,
    doc,
    win,
    fetchFn,
    state,
    getGridApi,
    mmtSplitter,
    setApplyingView,
    syncQbeChips,
    setQbeVisible,
    reload,
    announce,
    onLayoutApplied = null,
    onReady,
}) {
    const mod = await import('./adasi-ag-personalize.js');
    if (state.destroyed) return null;

    const defaultPageSize = Number(config.pageSize || win?.AdasiPreferences?.pageSize) || 25;
    const defaultSort = Array.isArray(config.initialSort) ? config.initialSort.slice(0, 3) : [];

    const applyViewState = (viewState = {}, { triggerReload = true } = {}) => {
        const api = getGridApi();
        const safeView = viewState && typeof viewState === 'object' && !Array.isArray(viewState) ? viewState : {};
        setApplyingView(true);
        try {
            state.perPage = typeof safeView.page_length === 'number' && mod.ALLOWED_PAGE_LENGTHS.includes(safeView.page_length)
                ? safeView.page_length
                : defaultPageSize;
            if (mode === 'infinite') {
                api?.setGridOption?.('cacheBlockSize', state.perPage);
            }
            state.sort = Array.isArray(safeView.sort)
                ? safeView.sort.slice(0, 3)
                : defaultSort.map((entry) => ({ ...entry }));
            if (safeView.qbe_filters && typeof safeView.qbe_filters === 'object' && !Array.isArray(safeView.qbe_filters)) {
                state.filters = { ...safeView.qbe_filters };
                if (Object.keys(state.filters).length > 0 && !state.qbeVisible) {
                    setQbeVisible(true, { silent: true });
                }
                const agModel = mod.gridFiltersToAgFilterModel(state.filters, columnMetaMap);
                api?.setFilterModel?.(Object.keys(agModel).length > 0 ? agModel : null);
                syncQbeChips();
            } else {
                state.filters = {};
                api?.setFilterModel?.(null);
                syncQbeChips();
            }

            if (state.userResizedCols instanceof Set) {
                state.userResizedCols.clear();
                if (safeView.columns_widths && typeof safeView.columns_widths === 'object') {
                    for (const colKey of Object.keys(safeView.columns_widths)) {
                        state.userResizedCols.add(colKey);
                    }
                }
            }

            clearUserSizedFlags(api, state.userResizedCols);
            if (api && typeof api.applyColumnState === 'function') {
                const colState = mod.buildAgColumnStateFromViewState({ ...safeView, sort: state.sort }, columns);
                if (colState.length > 0) {
                    api.applyColumnState(withLeadColumnsFirst({ state: colState, applyOrder: true }, api));
                }
            }

            if (mmtSplitter) {
                mmtSplitter.setState({
                    ratio: resolveMmtViewRatio(safeView.mmt_split_ratio),
                    orientation: safeView.mmt_orientation !== undefined ? safeView.mmt_orientation : 'vertical',
                }, { notify: false });
            }
        } finally {
            setApplyingView(false);
        }
        onLayoutApplied?.();

        if (triggerReload) {
            void reload({ resetPage: true });
        }
    };

    const resetToDefault = () => {
        const api = getGridApi();
        setApplyingView(true);
        try {
            state.perPage = defaultPageSize;
            if (mode === 'infinite') {
                api?.setGridOption?.('cacheBlockSize', state.perPage);
            }
            state.sort = defaultSort.map((entry) => ({ ...entry }));
            state.filters = {};
            state.userResizedCols?.clear?.();
            api?.setFilterModel?.(null);
            syncQbeChips();
            api?.resetColumnState?.();
            clearUserSizedFlags(api, state.userResizedCols);
            const defaultColState = mod.buildAgColumnStateFromViewState({ sort: state.sort }, columns);
            if (defaultColState.length > 0 && typeof api?.applyColumnState === 'function') {
                api.applyColumnState(withLeadColumnsFirst({ state: defaultColState, applyOrder: true }, api));
            }
            mmtSplitter?.setState?.({ ratio: MMT_FIT_RATIO, orientation: 'vertical' }, { notify: false });
        } finally {
            setApplyingView(false);
        }
        onLayoutApplied?.();
        void reload({ resetPage: true });
    };

    const rawDefaultPinnedLeft = Array.isArray(config.columns)
        ? config.columns.filter((c) => c && c.pinned === 'left').map((c) => String(c.colId || c.field || '').trim()).filter(Boolean)
        : [];
    const stripStaleDefaultPins = (viewState, { force = false } = {}) => {
        if (!config.unpinDataColumns || !viewState || typeof viewState !== 'object') return viewState;
        if (!force || !Array.isArray(viewState.pinned_left) || viewState.pinned_left.length === 0) return viewState;
        const staleSet = new Set(rawDefaultPinnedLeft);
        const filtered = viewState.pinned_left.filter((key) => !staleSet.has(key));
        return filtered.length === viewState.pinned_left.length ? viewState : { ...viewState, pinned_left: filtered };
    };

    const storage = win?.localStorage || (typeof localStorage !== 'undefined' ? localStorage : null);
    const { userId, portalScope } = mod.resolveGridUserContext(doc, win);
    const cacheKey = mod.buildGridViewCacheKey({ userId, portalScope, tableKey: config.tableKey });
    const cached = mod.readCachedGridView(cacheKey, storage);
    const resolved = mod.resolveInitialViewResolution({
        initialView: config.initialView || null,
        savedViews: config.savedViews || [],
        cached,
    });
    const cleanedPins = stripStaleDefaultPins(resolved.state, { force: cached?.pinSchema !== 2 });
    const resolvedState = (resolved.source === 'cache' && cached?.pinSchema !== 2 && cleanedPins?.columns_widths)
        ? { ...cleanedPins, columns_widths: {} }
        : cleanedPins;

    if (resolvedState && Object.keys(resolvedState).length > 0) {
        applyViewState(resolvedState, { triggerReload: false });
    }

    const personalization = mod.attachGridPersonalization({
        container,
        gridId,
        tableKey: config.tableKey,
        viewsEndpoint: config.viewsEndpoint || null,
        initialView: resolved.activeViewId
            ? { id: resolved.activeViewId, state: resolvedState }
            : (config.initialView || null),
        savedViews: config.savedViews || [],
        canShareTeamViews: Boolean(config.canShareTeamViews),
        columns,
        i18n,
        doc,
        win,
        fetchFn,
        getColumnState: () => withoutDrillColumnState(getGridApi()?.getColumnState?.(), container),
        applyViewState: (viewState) => applyViewState(viewState, { triggerReload: true }),
        applyColumnState: (params) => getGridApi()?.applyColumnState?.(withLeadColumnsFirst(params, getGridApi())),
        resetToDefault,
        captureCurrentState: () => mod.captureGridViewState({
            columnState: withoutDrillColumnState(getGridApi()?.getColumnState?.(), container),
            columns,
            queryState: { perPage: state.perPage, sort: state.sort, filters: state.filters },
            mmtState: mmtSplitter?.getState?.() || null,
            userResizedCols: state.userResizedCols instanceof Set ? state.userResizedCols : null,
        }),
        announce,
    });

    if (typeof onReady === 'function') {
        onReady(personalization);
    }

    return personalization;
}
