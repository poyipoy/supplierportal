/**
 * Shared Infor LN "<Field> - Zoom" picker modal controller (`<x-ui.infor-search-zoom-dialog>`).
 *
 * Parity with `<x-ui.lookup-modal>` (`#adasiLookupModal`):
 * - Uses the same `.ui-lookup-modal` chrome, toolbar, corner filter, inline `[A]`/`=` QBE column
 *   header filters, hollow triangle `◁` pick button + selection checkbox, 6-button vertical record rail,
 *   and bottom status bar.
 * - Pure DOM (`createElement`, `textContent`, template cloning); zero `innerHTML`, `outerHTML`,
 *   `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { syncFilterToggleIcons } from './grid/adasi-ag-dom.js';
import {
    cloneTemplateEl,
    fmt,
    renderLookupSearchChip,
    renderLookupSortMenu,
    syncLookupCellTitles,
    syncLookupColumnGroup,
} from './lookup-modal-helpers.js';
import {
    buildZoomTheadRows,
    isZoomStatusColumn,
    renderZoomCellContent,
} from './infor-search-zoom-qbe.js';
import {
    bindLookupRecordInput,
    clampLookupOffset,
    computeLookupWindowSize,
    syncLookupWindowRail,
} from './lookup-modal-window.js';
import {
    closePopoverSafely,
    extractDistinctZoomItems,
    filterAndSortZoomRows,
    filterZoomItems,
    formatZoomTitle,
    hideZoomDialog,
    normalizeZoomCellText,
    normalizeZoomPayload,
    parseZoomI18n,
    queryZoomRefs,
    replaceChildrenCompat,
    safeFocus,
    showZoomDialog,
} from './infor-search-zoom-model.js';
import {
    createZoomOperatorMenuController,
    isZoomCriterionActive,
    normalizeZoomCriterion,
    resolveZoomDefaultOp,
} from './zoom-operator-menu.js';

export {
    extractDistinctZoomItems,
    filterAndSortZoomRows,
    filterZoomItems,
    formatZoomTitle,
    normalizeZoomCellText,
    normalizeZoomPayload,
};

const FILTER_DEBOUNCE_MS = 220;
const FALLBACK_WINDOW_SIZE = 12;
const ROW_HEIGHT_PX = 29;
const MIN_THUMB_PX = 22;

const staticShellBindings = new WeakMap();
let activeSessionTeardown = null;

function ensureStaticShellBindings(dialogEl, refs, win) {
    if (staticShellBindings.has(dialogEl)) return staticShellBindings.get(dialogEl);
    const delegate = {
        getState: () => null,
        getWindowSize: () => FALLBACK_WINDOW_SIZE,
        getMaxOffset: () => 0,
        goTo: () => false,
        step: () => false,
        syncRail: () => {},
        syncHeaderMetrics: () => {},
        renderColumnsAndTitles: () => {},
    };

    bindLookupRecordInput({
        railButtons: refs.railButtons,
        railTrack: refs.railTrack,
        gridWrap: refs.gridWrap,
        tableScroll: refs.tableScroll,
        nav: {
            offset: () => delegate.getState()?.offset || 0,
            maxOffset: () => delegate.getMaxOffset(),
            windowSize: () => delegate.getWindowSize(),
            goTo: (off, edge) => delegate.goTo(off, edge),
            step: (delta, edge) => delegate.step(delta, edge),
        },
    });

    refs.tableScroll?.addEventListener?.('scroll', () => delegate.syncRail(), { passive: true });
    if (typeof win?.ResizeObserver === 'function' && refs.tableScroll) {
        new win.ResizeObserver(() => {
            if (!dialogEl.open) return;
            delegate.renderColumnsAndTitles();
            delegate.syncHeaderMetrics();
            delegate.syncRail();
        }).observe(refs.tableScroll);
    }

    staticShellBindings.set(dialogEl, delegate);
    return delegate;
}

/**
 * Open the singleton Zoom modal aligned with `<x-ui.lookup-modal>` chrome and interaction contracts.
 */
export function openSearchZoomModal({
    dialogEl = null,
    title = '',
    valueColumnLabel = '',
    fieldKey = '__all__',
    initialFilter = '',
    fetchItems = async () => [],
    onPick = () => {},
    triggerEl = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    const resolvedDialog = dialogEl || doc?.querySelector?.('[data-adasi-search-zoom-dialog]') || null;
    if (!resolvedDialog || !doc) return null;

    if (typeof activeSessionTeardown === 'function') {
        activeSessionTeardown(false);
        activeSessionTeardown = null;
    }

    const refs = queryZoomRefs(resolvedDialog);
    const t = parseZoomI18n(resolvedDialog);
    const cleanInitial = normalizeZoomCellText(initialFilter);
    const isSpecificField = Boolean(fieldKey && fieldKey !== '__all__');

    if (refs.titleEl) {
        refs.titleEl.textContent = formatZoomTitle(title, t.title || ':field - Zoom', t.title_generic || 'Zoom');
    }
    if (refs.fieldTagEl) {
        refs.fieldTagEl.textContent = isSpecificField
            ? (normalizeZoomCellText(valueColumnLabel) || fieldKey)
            : (t.all_fields || 'All Fields (Keyword)');
    }

    const state = {
        fieldKey: fieldKey || '__all__',
        columns: [],
        rawRows: [],
        filteredRows: [],
        windowRows: [],
        filters: isSpecificField && cleanInitial ? { [fieldKey]: cleanInitial } : {},
        pendingOps: new Map(),
        search: !isSpecificField ? cleanInitial : '',
        sortCol: '',
        sortDir: 'asc',
        offset: 0,
        windowSize: FALLBACK_WINDOW_SIZE,
        qbeVisible: true,
        activeIndex: -1,
        selectedRow: null,
        loading: true,
        error: '',
    };

    let loadSeq = 0;
    let activeAbort = null;
    let debounceTimer = null;
    let closed = false;
    let initialFocusPending = true;
    const cleanups = [];
    const qbeCleanups = [];

    const clearQbeCleanups = () => {
        qbeCleanups.splice(0).forEach((fn) => {
            try { fn(); } catch { /* ignore QBE cleanup error */ }
        });
    };

    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };

    const announce = (msg) => {
        if (refs.liveEl && msg) refs.liveEl.textContent = String(msg);
    };

    const closeOpenMenus = () => {
        operatorMenu?.close?.({ restoreFocus: false });
        closePopoverSafely(refs.sortMenu);
        closePopoverSafely(refs.refreshBtn?.closest?.('[popover]'));
        closePopoverSafely(refs.clearFiltersBtn?.closest?.('[popover]'));
    };

    const measureWindowSize = () => {
        if (!refs.tableScroll || !refs.tableScroll.clientHeight) return FALLBACK_WINDOW_SIZE;
        const bodyH = refs.tableScroll.clientHeight - (refs.theadEl?.offsetHeight || 0);
        const rowH = refs.tbodyEl?.querySelector?.('.ui-lookup-modal__row')?.offsetHeight || ROW_HEIGHT_PX;
        const size = computeLookupWindowSize(bodyH, rowH);
        return size > 0 ? size : FALLBACK_WINDOW_SIZE;
    };

    const windowSize = () => state.windowSize || FALLBACK_WINDOW_SIZE;
    const maxOffset = () => Math.max(0, state.filteredRows.length - windowSize());

    const syncHeaderMetrics = () => {
        if (!refs.gridWrap || !refs.theadEl) return;
        const headRowH = refs.theadEl.querySelector?.('.ui-lookup-modal__head-row')?.offsetHeight || 30;
        const totalHeadH = refs.theadEl.offsetHeight || headRowH;
        const hScrollH = refs.tableScroll ? Math.max(0, refs.tableScroll.offsetHeight - refs.tableScroll.clientHeight) : 0;
        refs.gridWrap.style?.setProperty?.('--ui-lookup-head-row-h', `${headRowH}px`);
        refs.gridWrap.style?.setProperty?.('--ui-ag-records-top', `${totalHeadH}px`);
        refs.gridWrap.style?.setProperty?.('--ui-lookup-hscroll-h', `${hScrollH}px`);
    };

    const syncRail = () => syncLookupWindowRail({
        railEl: refs.railEl,
        railButtons: refs.railButtons,
        railTrack: refs.railTrack,
        railThumb: refs.railThumb,
        offset: state.offset,
        maxOffset: maxOffset(),
        windowSize: windowSize(),
        total: state.filteredRows.length,
        minThumbPx: MIN_THUMB_PX,
    });

    const hasActiveFilters = () => state.search.trim() !== ''
        || Object.entries(state.filters).some(([colKey, v]) => {
            const col = state.columns.find((c) => c.key === colKey);
            return isZoomCriterionActive(v, col);
        });

    const clearDebounce = () => {
        if (!debounceTimer) return;
        const clearT = win?.clearTimeout || clearTimeout;
        clearT(debounceTimer);
        debounceTimer = null;
    };

    const syncToolbarAndStatus = () => {
        if (refs.okBtn) refs.okBtn.setAttribute('aria-disabled', state.selectedRow ? 'false' : 'true');
        const filtered = hasActiveFilters();
        if (refs.filterStatusEl) refs.filterStatusEl.hidden = !filtered;
        if (refs.cornerDot) refs.cornerDot.hidden = !filtered;
        if (refs.clearFiltersBtn) refs.clearFiltersBtn.setAttribute('aria-disabled', filtered ? 'false' : 'true');
        if (refs.cornerFilterBtn) {
            refs.cornerFilterBtn.setAttribute('aria-pressed', state.qbeVisible ? 'true' : 'false');
            syncFilterToggleIcons(refs.cornerFilterBtn, state.qbeVisible);
        }

        renderLookupSearchChip(refs.chipsEl, state.search, t, () => {
            state.search = '';
            state.offset = 0;
            applyRowsAndRender();
            void runFetch({ showLoading: false });
        });

        if (refs.summaryEl) {
            const total = state.filteredRows.length;
            const from = total > 0 && state.windowRows.length ? state.offset + 1 : 0;
            const to = total > 0 ? state.offset + state.windowRows.length : 0;
            refs.summaryEl.textContent = fmt(t.records_summary || 'Records :from-:to of :total', { from, to, total });
        }
    };

    const clearFilters = () => {
        if (!hasActiveFilters() && state.pendingOps.size === 0) return;
        clearDebounce();
        state.filters = {};
        state.pendingOps.clear();
        state.search = '';
        state.offset = 0;
        closeOpenMenus();
        renderHeader();
        applyRowsAndRender();
        void runFetch({ showLoading: false });
    };

    const renderSortMenu = () => renderLookupSortMenu({
        sortMenu: refs.sortMenu,
        sortTrigger: refs.sortTrigger,
        columns: state.columns,
        sortCol: state.sortCol,
        sortDir: state.sortDir,
        checkTemplate: refs.checkTemplate,
        i18n: t,
        doc,
        onPick: (colKey, dir) => {
            state.sortCol = colKey;
            state.sortDir = dir;
            state.offset = 0;
            closeOpenMenus();
            renderSortMenu();
            applyRowsAndRender();
            void runFetch({ showLoading: false });
        },
    });

    const selectRow = (row, index) => {
        state.activeIndex = index;
        state.selectedRow = row || null;
        renderBody();
        syncToolbarAndStatus();
    };

    const commitSelection = (row = state.selectedRow) => {
        const picked = row || state.windowRows[state.activeIndex] || null;
        if (!picked?.value) return;
        const val = picked.value;
        teardown(false);
        hideZoomDialog(resolvedDialog, win, 'ok');
        try { resolvedDialog.returnValue = ''; } catch { /* ignore */ }
        onPick(val);
        safeFocus(triggerEl);
    };

    const focusEdgeRow = (edge) => {
        if (!refs.tbodyEl) return;
        const rowEl = edge === 'last' ? refs.tbodyEl.lastElementChild : refs.tbodyEl.firstElementChild;
        if (rowEl?.classList?.contains?.('ui-lookup-modal__row')) safeFocus(rowEl);
    };

    const goTo = (offset, focusEdge = null) => {
        const next = clampLookupOffset(offset, state.filteredRows.length, windowSize());
        if (next === state.offset && state.windowRows.length > 0) return false;
        state.offset = next;
        sliceWindow(focusEdge);
        return true;
    };
    const step = (delta, focusEdge = null) => goTo(state.offset + delta, focusEdge);

    const renderHeader = () => {
        if (!refs.theadEl) return;
        clearQbeCleanups();
        const cols = state.columns;
        const { headerNodes, cleanups: nextQbeCleanups } = buildZoomTheadRows({
            columns: cols,
            qbeVisible: state.qbeVisible,
            filters: state.filters,
            pendingOps: state.pendingOps,
            rows: state.rawRows,
            hostDialogEl: resolvedDialog,
            i18n: t,
            doc,
            win,
            onFilterChange: (colKey, val, immediate) => {
                const col = state.columns.find((c) => c.key === colKey);
                const prevCrit = normalizeZoomCriterion(state.filters[colKey], col);
                const nextCrit = normalizeZoomCriterion(val, col, state.pendingOps.get(colKey) || null);
                if (!nextCrit) {
                    if (prevCrit && prevCrit.op !== resolveZoomDefaultOp(col) && prevCrit.op !== 'between' && prevCrit.op !== 'empty' && prevCrit.op !== 'not_empty') {
                        state.pendingOps.set(colKey, prevCrit.op);
                    }
                    delete state.filters[colKey];
                } else {
                    state.filters[colKey] = Array.isArray(val) ? val : nextCrit;
                }
                state.offset = 0;
                applyRowsAndRender();
                clearDebounce();
                if (immediate) {
                    void runFetch({ showLoading: false });
                    return;
                }
                const setT = win?.setTimeout || setTimeout;
                debounceTimer = setT(() => void runFetch({ showLoading: false }), FILTER_DEBOUNCE_MS);
            },
            onKeyDown: (event) => {
                if (event.key === 'ArrowDown' && state.windowRows.length > 0) {
                    event.preventDefault();
                    selectRow(state.windowRows[0], 0);
                    focusEdgeRow('first');
                }
            },
        });
        qbeCleanups.push(...nextQbeCleanups);

        replaceChildrenCompat(refs.theadEl, headerNodes);
        syncLookupColumnGroup({
            tableEl: refs.tableEl,
            colgroupEl: refs.colgroupEl,
            columns: cols,
            tableScroll: refs.tableScroll,
            theadEl: refs.theadEl,
        });
        syncHeaderMetrics();
        syncRail();
    };

    const renderStateRow = (message, { actionLabel = '', onAction = null, isError = false } = {}) => {
        const colSpan = Math.max(
            Math.max(1, state.columns.length) + 2,
            refs.colgroupEl?.children?.length || 0,
            refs.theadEl?.querySelector?.('tr')?.children?.length || 0,
        );
        const tr = doc.createElement('tr');
        const td = doc.createElement('td');
        td.colSpan = colSpan;
        td.className = `ui-lookup-modal__state${isError ? ' tw:text-error' : ''}`;
        td.textContent = message;
        if (actionLabel && typeof onAction === 'function') {
            const wrap = doc.createElement('span');
            wrap.className = 'ui-search-zoom__state-actions';
            const btn = doc.createElement('button');
            btn.type = 'button';
            btn.className = 'ui-btn ui-btn--secondary ui-btn--sm ui-focus-ring';
            btn.textContent = actionLabel;
            btn.setAttribute('data-zoom-state-action', isError ? 'retry' : 'clear');
            btn.addEventListener('click', onAction);
            wrap.appendChild(btn);
            td.appendChild(wrap);
        }
        tr.appendChild(td);
        replaceChildrenCompat(refs.tbodyEl, [tr]);
        syncHeaderMetrics();
        syncRail();
    };

    const renderBody = () => {
        if (!refs.tbodyEl) return;
        const activeEl = doc.activeElement || null;
        const restoreFocus = Boolean(refs.tbodyEl.contains?.(activeEl));
        const restoreCheckboxFocus = restoreFocus && activeEl?.type === 'checkbox';

        if (state.loading) { renderStateRow(t.loading || 'Loading records...'); return; }
        if (state.error) {
            renderStateRow(state.error, {
                actionLabel: t.retry || 'Retry',
                isError: true,
                onAction: () => void runFetch({ showLoading: true }),
            });
            return;
        }
        if (state.windowRows.length === 0) {
            renderStateRow(t.empty || 'No matching records found.', hasActiveFilters()
                ? { actionLabel: t.clear_filters || 'Clear Filters', onAction: clearFilters }
                : {});
            return;
        }

        const rowNodes = state.windowRows.map((row, index) => {
            const isSelected = Boolean(state.selectedRow && state.selectedRow.value.toLowerCase() === row.value.toLowerCase());
            const isActive = index === state.activeIndex;
            const tr = doc.createElement('tr');
            tr.className = `ui-lookup-modal__row${isSelected ? ' is-selected' : ''}${isActive ? ' is-active' : ''}`;
            tr.setAttribute('data-zoom-row', String(index));
            tr.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tr.tabIndex = isActive || (state.activeIndex < 0 && index === 0) ? 0 : -1;

            const pickTd = doc.createElement('td');
            pickTd.className = 'ui-lookup-modal__col-pick';
            const pickBtn = doc.createElement('button');
            pickBtn.type = 'button';
            pickBtn.className = 'ui-lookup-modal__pick-btn ui-focus-ring';
            pickBtn.setAttribute('aria-label', fmt(t.pick_record || 'Select :label', { label: row.label || row.value }));
            const iconEl = cloneTemplateEl(refs.pickTemplate);
            if (iconEl) pickBtn.appendChild(iconEl);
            else pickBtn.textContent = '<';
            pickBtn.addEventListener('click', (event) => {
                event.stopPropagation();
                state.selectedRow = row;
                commitSelection(row);
            });
            pickTd.appendChild(pickBtn);
            tr.appendChild(pickTd);

            const checkTd = doc.createElement('td');
            checkTd.className = 'ui-lookup-modal__col-check';
            const cb = doc.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'ui-check';
            cb.checked = isSelected;
            cb.setAttribute('aria-label', `${t.select_row || 'Select'} ${row.label || row.value}`);
            cb.addEventListener('click', (event) => event.stopPropagation());
            cb.addEventListener('change', () => {
                if (cb.checked) selectRow(row, index);
                else {
                    state.selectedRow = null;
                    renderBody();
                    syncToolbarAndStatus();
                }
            });
            checkTd.appendChild(cb);
            tr.appendChild(checkTd);

            state.columns.forEach((col) => {
                const td = doc.createElement('td');
                renderZoomCellContent({ td, col, row, hostDialogEl: resolvedDialog, doc });
                tr.appendChild(td);
            });

            tr.addEventListener('click', () => selectRow(row, index));
            tr.addEventListener('dblclick', () => commitSelection(row));
            tr.addEventListener('keydown', (event) => {
                if (event.target !== tr && event.key === ' ') return;
                if (event.key === 'Enter') {
                    if (event.isComposing || event.keyCode === 229) return;
                    event.preventDefault();
                    event.stopPropagation();
                    commitSelection(row);
                    return;
                }
                if (event.key === ' ') {
                    event.preventDefault();
                    selectRow(row, index);
                    return;
                }
                const keyNav = {
                    ArrowDown: () => (tr.nextElementSibling ? safeFocus(tr.nextElementSibling) : step(1, 'last')),
                    ArrowUp: () => {
                        if (tr.previousElementSibling) {
                            safeFocus(tr.previousElementSibling);
                        } else if (!step(-1, 'first')) {
                            const firstQbe = refs.theadEl?.querySelector?.('[data-zoom-qbe-col]');
                            if (firstQbe) safeFocus(firstQbe);
                        }
                    },
                    PageDown: () => step(windowSize(), 'last') || safeFocus(refs.tbodyEl.lastElementChild),
                    PageUp: () => step(-windowSize(), 'first') || safeFocus(refs.tbodyEl.firstElementChild),
                    Home: () => goTo(0, 'first') || safeFocus(refs.tbodyEl.firstElementChild),
                    End: () => goTo(maxOffset(), 'last') || safeFocus(refs.tbodyEl.lastElementChild),
                };
                const fn = keyNav[event.key];
                if (fn) {
                    event.preventDefault();
                    fn();
                }
            });

            return tr;
        });

        replaceChildrenCompat(refs.tbodyEl, rowNodes);
        syncLookupCellTitles(refs.tbodyEl);
        syncRail();
        if (restoreFocus && state.activeIndex >= 0 && rowNodes[state.activeIndex]) {
            const targetRow = rowNodes[state.activeIndex];
            const cbTarget = restoreCheckboxFocus ? targetRow.querySelector?.('input[type="checkbox"]') : null;
            safeFocus(cbTarget || targetRow);
        }
    };

    const sliceWindow = (focusEdge = null) => {
        const size = measureWindowSize();
        state.windowSize = size;
        state.offset = clampLookupOffset(state.offset, state.filteredRows.length, size);
        state.windowRows = state.filteredRows.slice(state.offset, state.offset + size);

        if (state.windowRows.length === 0) {
            state.activeIndex = -1;
            state.selectedRow = null;
        } else {
            const matchedIdx = state.selectedRow
                ? state.windowRows.findIndex((r) => r.value.toLowerCase() === state.selectedRow.value.toLowerCase())
                : -1;
            if (focusEdge === 'last') state.activeIndex = state.windowRows.length - 1;
            else if (focusEdge === 'first') state.activeIndex = 0;
            else state.activeIndex = matchedIdx >= 0 ? matchedIdx : 0;
            state.selectedRow = state.windowRows[state.activeIndex] || null;
        }

        renderBody();
        syncToolbarAndStatus();
        if (focusEdge) focusEdgeRow(focusEdge);
    };

    const focusInitialTarget = () => {
        if (!initialFocusPending || closed) return;
        initialFocusPending = false;
        const focusNow = () => {
            if (closed) return;
            const prefilled = isSpecificField
                ? refs.theadEl?.querySelector?.(`[data-zoom-qbe-col="${fieldKey}"]`)
                : null;
            safeFocus(prefilled || refs.theadEl?.querySelector?.('[data-zoom-qbe-col]') || refs.okBtn);
        };
        if (typeof win?.requestAnimationFrame === 'function') {
            win.requestAnimationFrame(focusNow);
        } else {
            focusNow();
        }
    };

    const applyRowsAndRender = ({ columnsChanged = false } = {}) => {
        state.filteredRows = filterAndSortZoomRows(state.rawRows, {
            columns: state.columns,
            fieldKey: state.fieldKey,
            search: state.search,
            filters: state.filters,
            sortCol: state.sortCol,
            sortDir: state.sortDir,
            doc,
            win,
        });
        const needsDerivedStatusUpgrade = state.qbeVisible
            && state.rawRows.length > 0
            && state.columns.some((col) => {
                if (!col.filterable || !isZoomStatusColumn(col)) return false;
                const qbeEl = refs.theadEl?.querySelector?.(`[data-zoom-qbe-col="${col.key}"]`);
                return qbeEl && !qbeEl.classList?.contains?.('ui-ag-status-filter__trigger');
            });
        if (columnsChanged || !refs.theadEl?.childElementCount || needsDerivedStatusUpgrade) {
            renderHeader();
            renderSortMenu();
        }
        sliceWindow();
        focusInitialTarget();
        announce(refs.summaryEl?.textContent || '');
    };

    const runFetch = async ({ showLoading = false } = {}) => {
        const seq = ++loadSeq;
        activeAbort?.abort?.();
        const AbortCtor = win?.AbortController || (typeof AbortController === 'function' ? AbortController : null);
        activeAbort = AbortCtor ? new AbortCtor() : null;

        state.error = '';
        if (showLoading) {
            state.loading = true;
            renderBody();
        }

        try {
            const fieldCol = state.columns.find((c) => c.key === state.fieldKey);
            const primaryCrit = isSpecificField ? normalizeZoomCriterion(state.filters[state.fieldKey], fieldCol) : null;
            const primaryQuery = isSpecificField ? (primaryCrit?.val || '') : state.search;
            const raw = await fetchItems({
                fieldKey: state.fieldKey,
                query: normalizeZoomCellText(primaryQuery),
                filters: { ...state.filters },
                search: state.search,
                sortCol: state.sortCol,
                sortDir: state.sortDir,
                signal: activeAbort?.signal,
            });
            if (closed || seq !== loadSeq) return;
            const normalized = normalizeZoomPayload(raw, {
                fieldKey: state.fieldKey,
                fallbackValueLabel: normalizeZoomCellText(valueColumnLabel) || 'Value',
            });
            const prevKeys = state.columns.map((c) => c.key).join('|');
            const nextKeys = normalized.columns.map((c) => c.key).join('|');
            state.columns = normalized.columns;
            state.rawRows = normalized.rows;
            state.loading = false;
            applyRowsAndRender({ columnsChanged: prevKeys !== nextKeys });
        } catch (err) {
            if (closed || seq !== loadSeq || err?.name === 'AbortError') return;
            state.loading = false;
            state.rawRows = [];
            state.filteredRows = [];
            state.windowRows = [];
            state.selectedRow = null;
            state.error = t.error || 'Could not load values right now.';
            renderBody();
            syncToolbarAndStatus();
        }
    };

    const teardown = (restoreFocus = true) => {
        if (closed) return;
        closed = true;
        clearDebounce();
        activeAbort?.abort?.();
        clearQbeCleanups();
        closeOpenMenus();
        operatorMenu?.destroy?.();
        cleanups.splice(0).forEach((fn) => {
            try { fn(); } catch { /* ignore cleanup error */ }
        });
        try { resolvedDialog.returnValue = ''; } catch { /* ignore */ }
        if (activeSessionTeardown === teardown) activeSessionTeardown = null;
        if (restoreFocus) safeFocus(triggerEl);
    };

    const operatorMenu = createZoomOperatorMenuController({
        hostDialogEl: resolvedDialog,
        doc,
        win,
        i18n: { locale: t.locale || {}, qbe: t.qbe || {}, calendar: t.calendar || {} },
        getColumns: () => state.columns,
        getFilters: () => state.filters,
        getPendingOps: () => state.pendingOps,
        onApplyCriterion: (colKey, critOrNull) => {
            if (!critOrNull) delete state.filters[colKey];
            else state.filters[colKey] = critOrNull;
            state.offset = 0;
            renderHeader();
            applyRowsAndRender();
            clearDebounce();
            void runFetch({ showLoading: false });
        },
        onPendingOpChange: () => {
            renderHeader();
            syncToolbarAndStatus();
        },
    });

    const delegate = ensureStaticShellBindings(resolvedDialog, refs, win);
    delegate.getState = () => state;
    delegate.getWindowSize = windowSize;
    delegate.getMaxOffset = maxOffset;
    delegate.goTo = goTo;
    delegate.step = step;
    delegate.syncRail = syncRail;
    delegate.syncHeaderMetrics = syncHeaderMetrics;
    delegate.renderColumnsAndTitles = () => {
        if (!state.columns.length) return;
        syncLookupColumnGroup({
            tableEl: refs.tableEl,
            colgroupEl: refs.colgroupEl,
            columns: state.columns,
            tableScroll: refs.tableScroll,
            theadEl: refs.theadEl,
        });
        syncLookupCellTitles(refs.tbodyEl);
    };

    listen(refs.okBtn, 'click', () => {
        if (refs.okBtn.getAttribute('aria-disabled') !== 'true') commitSelection();
    });
    listen(refs.cancelBtn, 'click', () => {
        teardown(true);
        hideZoomDialog(resolvedDialog, win, 'cancel');
    });
    listen(refs.closeBtn, 'click', () => {
        teardown(true);
        hideZoomDialog(resolvedDialog, win, 'cancel');
    });
    listen(refs.refreshBtn, 'click', () => {
        closeOpenMenus();
        void runFetch({ showLoading: true });
    });
    listen(refs.helpBtn, 'click', () => {
        closeOpenMenus();
        const text = t.help_text || 'Use the pick arrow or OK to select a value.';
        if (typeof win?.AdasiAlert?.info === 'function') {
            void win.AdasiAlert.info({ title: refs.titleEl?.textContent || 'Zoom', text });
        } else {
            announce(text);
        }
    });
    listen(refs.toggleFilterBtn, 'click', () => {
        state.qbeVisible = !state.qbeVisible;
        closeOpenMenus();
        renderHeader();
        syncToolbarAndStatus();
    });
    listen(refs.cornerFilterBtn, 'click', () => {
        state.qbeVisible = !state.qbeVisible;
        renderHeader();
        syncToolbarAndStatus();
    });
    listen(refs.clearFiltersBtn, 'click', () => {
        if (refs.clearFiltersBtn.getAttribute('aria-disabled') !== 'true') clearFilters();
    });
    listen(refs.resetSortBtn, 'click', () => {
        state.sortCol = '';
        state.sortDir = 'asc';
        state.offset = 0;
        closeOpenMenus();
        renderSortMenu();
        applyRowsAndRender();
        void runFetch({ showLoading: false });
    });
    listen(resolvedDialog, 'close', () => teardown(true));
    listen(resolvedDialog, 'cancel', (event) => {
        if (event.target !== resolvedDialog) return;
        if (resolvedDialog.querySelector?.('[data-ui-status-filter-open="true"], [data-calendar-open="true"], [data-ui-op-menu-open="true"]')) {
            event.preventDefault?.();
        }
    });

    activeSessionTeardown = teardown;
    replaceChildrenCompat(refs.theadEl, []);
    replaceChildrenCompat(refs.colgroupEl, []);
    if (refs.colgroupEl?.dataset) delete refs.colgroupEl.dataset.lookupLayoutKey;
    if (refs.tableEl?.style) { refs.tableEl.style.width = ''; refs.tableEl.style.minWidth = ''; }
    showZoomDialog(resolvedDialog, triggerEl, doc, win);
    syncToolbarAndStatus();
    void runFetch({ showLoading: true });

    return Object.freeze({
        close: () => {
            teardown(true);
            hideZoomDialog(resolvedDialog, win, 'programmatic');
        },
        refresh: () => void runFetch({ showLoading: true }),
    });
}
