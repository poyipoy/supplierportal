/**
 * Infor LN Browse / Zoom Lookup Field & Modal (`tccom4512m000` parity).
 *
 * Loaded lazily via dynamic `import('./lookup-modal')` ONLY when
 * `[data-ui-browse-field]` or `[data-ui-lookup-modal]` exists.
 * Pure DOM rendering (zero `innerHTML`, zero raw hex colors, < 800 lines).
 */

import {
    applyFieldSelection,
    applyRangeSelection,
    buildLookupQbeCell,
    buildLookupQueryUrl,
    cloneTemplateEl,
    downloadVisibleCsv,
    fmt,
    isSafeLookupUrl,
    parseI18n,
    queryModalRefs,
    renderLookupContextBar,
    renderLookupSortMenu,
    seedSelectionFromField,
    syncLookupCellTitles,
    syncLookupColumnGroup,
    syncSelectAllCheckbox,
} from './lookup-modal-helpers.js';
import { createLookupOperatorMenu, createLookupSearchController, syncLookupSearchUi } from './lookup-modal-search.js';
import { applyLookupQbeScalar, isZoomCriterionActive } from './zoom-operator-menu.js';
import {
    LOOKUP_BLOCK_SIZE,
    LOOKUP_DEFAULT_WINDOW,
    bindLookupRecordInput,
    clampLookupOffset,
    computeLookupWindowSize,
    createLookupRateLimitRetry,
    createLookupRecordWindow,
    fetchLookupBlock,
    openLookupUrl,
    lookupOpensWorkspaceTab,
    syncLookupWindowRail,
} from './lookup-modal-window.js';
import { syncFilterToggleIcons } from './grid/adasi-ag-dom.js';
import { resolveLookupUrl } from './lookup-proxy.js';

export { applyFieldSelection, applyRangeSelection, buildLookupQueryUrl, isSafeLookupUrl };

const DEBOUNCE_MS = 240;
const ROW_HEIGHT_PX = 28;
const MIN_THUMB_PX = 22;

function createLookupModalController(modalEl) {
    if (modalEl.parentElement && modalEl.parentElement !== document.body) {
        document.body.appendChild(modalEl);
    }
    const i18n = parseI18n(modalEl);
    const {
        titleEl, okBtn, cancelBtn, clearSelBtn, closeBtn, openBtn, newBtn, dupBtn, printBtn,
        sortTrigger, sortMenu, searchToggle, searchDialogEl, searchChipsEl, refreshBtn,
        helpBtn, toggleFilterBtn, clearFiltersBtn, resetSortBtn, exportCsvBtn,
        cornerFilterBtn, cornerDot, contextBarEl, gridWrap, tableScroll, tableEl, colgroupEl, theadEl, tbodyEl,
        filterStatusEl, summaryEl, entityTagEl, scopeTagEl, liveEl, railEl,
        railTrack, railThumb, railButtons, pickTemplate, checkTemplate,
    } = queryModalRefs(modalEl);

    const state = {
        activeField: null, returnFocusEl: null, entity: '', url: '', mode: 'select',
        fieldMode: 'select', multiPick: false, context: 'all', valueKey: 'hash', exclude: '',
        customTitle: '', columns: [], rows: [], actions: { create_url: null },
        filters: {}, exactCols: new Set(), pendingOps: new Map(), lastSearchField: '__all__', search: '',
        sortCol: '', sortDir: 'asc', offset: 0, windowSize: 0,
        total: 0, from: 0, to: 0, qbeVisible: true, selectedMap: new Map(),
        activeIndex: -1, anchorIndex: -1, pendingShiftClick: false,
        abortController: null, filterTimer: null, loading: false,
    };

    const announce = (msg) => {
        if (liveEl) liveEl.textContent = String(msg || '');
    };

    const closeOpenMenus = () => {
        operatorMenu?.close?.({ restoreFocus: false });
        modalEl.querySelectorAll('[data-ui-dropdown-menu]')?.forEach((menu) => {
            try { if (menu.matches?.(':popover-open')) menu.hidePopover?.(); } catch { /* noop */ }
        });
    };

    const getPrimarySelectedRow = () => {
        if (state.activeIndex >= 0 && state.rows[state.activeIndex]) {
            return state.rows[state.activeIndex];
        }
        for (const r of state.rows) {
            if (state.selectedMap.has(String(r.value))) return r;
        }
        return null;
    };

    const hasActiveFilterCriteria = () => (
        state.search.trim() !== ''
        || Object.entries(state.filters).some(([k, v]) => isZoomCriterionActive(v, state.columns.find((c) => c.key === k)))
    );

    const syncToolbarAndStatus = () => {
        const count = state.selectedMap.size;
        const canConfirm = state.mode === 'multi' ? true : count > 0;
        okBtn?.setAttribute('aria-disabled', canConfirm ? 'false' : 'true');
        if (okBtn) {
            okBtn.textContent = state.mode === 'multi' && count > 0
                ? fmt(i18n.ok_count || 'OK (:count)', { count })
                : (i18n.ok || 'OK');
        }
        if (clearSelBtn) {
            clearSelBtn.hidden = state.mode !== 'multi';
            clearSelBtn.setAttribute('aria-disabled', count > 0 ? 'false' : 'true');
        }
        syncSelectAllCheckbox(theadEl, state.rows, state.selectedMap);

        const primaryRow = getPrimarySelectedRow();
        openBtn?.setAttribute('aria-disabled', isSafeLookupUrl(primaryRow?.meta?.url) ? 'false' : 'true');
        newBtn?.setAttribute('aria-disabled', isSafeLookupUrl(state.actions?.create_url) ? 'false' : 'true');
        dupBtn?.setAttribute('aria-disabled', isSafeLookupUrl(primaryRow?.meta?.duplicate_url) ? 'false' : 'true');
        printBtn?.setAttribute('aria-disabled', state.rows.length > 0 ? 'false' : 'true');

        const filtered = hasActiveFilterCriteria();
        if (filterStatusEl) filterStatusEl.hidden = !filtered;
        if (cornerDot) cornerDot.hidden = !filtered;
        clearFiltersBtn?.setAttribute('aria-disabled', filtered ? 'false' : 'true');

        syncLookupSearchUi({ searchToggle, searchChipsEl, state, i18n, reload, syncToolbarAndStatus });

        if (summaryEl) {
            const baseSummary = fmt(i18n.records_summary || 'Records :from-:to of :total', {
                from: state.from, to: state.to, total: state.total,
            });
            summaryEl.textContent = state.mode === 'multi' && count > 0
                ? `${baseSummary} (${fmt(i18n.selected_count || ':count selected', { count })})`
                : baseSummary;
        }
        if (scopeTagEl) {
            scopeTagEl.textContent = i18n.scopes?.[state.context] || i18n.scopes?.all || state.context;
        }
        if (entityTagEl) {
            entityTagEl.textContent = state.entity || '';
        }
    };

    const syncHeaderMetrics = () => {
        if (!gridWrap || !theadEl) return;
        const headRowH = theadEl.querySelector('.ui-lookup-modal__head-row')?.offsetHeight || 30;
        const totalHeadH = theadEl.offsetHeight || headRowH;
        const hScrollH = tableScroll ? Math.max(0, tableScroll.offsetHeight - tableScroll.clientHeight) : 0;
        gridWrap.style.setProperty('--ui-lookup-head-row-h', `${headRowH}px`);
        gridWrap.style.setProperty('--ui-ag-records-top', `${totalHeadH}px`);
        gridWrap.style.setProperty('--ui-lookup-hscroll-h', `${hScrollH}px`);
    };

    /** Record-window rail: thumb = window share of the full result, position = offset. */
    const windowSize = () => state.windowSize || LOOKUP_DEFAULT_WINDOW;
    const maxOffset = () => Math.max(0, state.total - windowSize());
    const syncRail = () => syncLookupWindowRail({
        railEl, railButtons, railTrack, railThumb, offset: state.offset, maxOffset: maxOffset(),
        windowSize: windowSize(), total: state.total, minThumbPx: MIN_THUMB_PX,
    });

    const renderSortMenu = () => renderLookupSortMenu({
        sortMenu,
        sortTrigger,
        columns: state.columns,
        sortCol: state.sortCol,
        sortDir: state.sortDir,
        checkTemplate,
        i18n,
        onPick: (colKey, dir) => {
            state.sortCol = colKey;
            state.sortDir = dir;
            closeOpenMenus();
            renderHeader();
            void reload();
        },
    });

    const renderHeader = () => {
        if (!theadEl) return;
        theadEl.replaceChildren();

        const headerTr = document.createElement('tr');
        headerTr.className = 'ui-lookup-modal__head-row';

        const pickTh = document.createElement('th');
        pickTh.scope = 'col';
        pickTh.className = 'ui-lookup-modal__col-pick';
        const sr = document.createElement('span');
        sr.className = 'tw:sr-only';
        sr.textContent = i18n.pick_column || 'Quick Pick';
        pickTh.appendChild(sr);
        headerTr.appendChild(pickTh);

        const checkTh = document.createElement('th');
        checkTh.scope = 'col';
        checkTh.className = 'ui-lookup-modal__col-check';
        if (state.mode === 'multi') {
            const allBox = document.createElement('input');
            allBox.type = 'checkbox';
            allBox.className = 'ui-check';
            allBox.setAttribute('data-lookup-select-all', '');
            allBox.setAttribute('aria-label', i18n.select_all || 'Select all visible');
            allBox.addEventListener('change', () => {
                state.rows.forEach((r) => {
                    const key = String(r.value);
                    if (allBox.checked) state.selectedMap.set(key, r);
                    else state.selectedMap.delete(key);
                });
                state.anchorIndex = -1;
                renderBody();
                syncToolbarAndStatus();
                announce(fmt(i18n.range_selected || ':count selected', { count: state.selectedMap.size }));
            });
            checkTh.appendChild(allBox);
            syncSelectAllCheckbox(theadEl, state.rows, state.selectedMap);
        }
        headerTr.appendChild(checkTh);

        state.columns.forEach((col) => {
            const th = document.createElement('th');
            th.scope = 'col';
            if (col.label) th.title = col.label;
            if (col.align === 'right') th.classList.add('tw:text-end');
            // Infor LN zoom: an underlined header opens the column's source session; it never
            // sorts (sorting is the "Sort by" menu). Only server-authorized URLs are linked.
            if (isSafeLookupUrl(col.source_url)) {
                const link = document.createElement('a');
                link.href = col.source_url;
                link.className = 'ui-lookup-modal__source-link ui-focus-ring';
                // A workspace tab never leaves this page, so the unsaved-changes guard must not ask.
                if (lookupOpensWorkspaceTab()) link.dataset.allowDirty = 'true';
                link.textContent = col.label;
                if (!col.label && col.aria_label) link.setAttribute('aria-label', col.aria_label);
                link.addEventListener('click', (event) => {
                    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                    event.preventDefault();
                    openLookupUrl(col.source_url, { label: col.label });
                });
                th.appendChild(link);
            } else {
                th.textContent = col.label;
                if (!col.label && col.aria_label) th.setAttribute('aria-label', col.aria_label);
            }
            headerTr.appendChild(th);
        });
        theadEl.appendChild(headerTr);

        if (state.qbeVisible && state.columns.some((c) => c.filterable)) {
            const filterTr = document.createElement('tr');
            filterTr.className = 'ui-lookup-modal__filter-row';

            const fPick = document.createElement('th');
            fPick.className = 'ui-lookup-modal__col-pick';
            fPick.setAttribute('aria-hidden', 'true');
            filterTr.appendChild(fPick);
            const fCheck = document.createElement('th');
            fCheck.className = 'ui-lookup-modal__col-check';
            fCheck.setAttribute('aria-hidden', 'true');
            filterTr.appendChild(fCheck);

            const handleQbeChange = (col, val, immediate) => {
                applyLookupQbeScalar({ col, value: val, filters: state.filters, exactCols: state.exactCols, pendingOps: state.pendingOps });
                syncToolbarAndStatus();
                clearTimeout(state.filterTimer);
                if (immediate) { void reload(); return; }
                state.filterTimer = setTimeout(() => void reload(), DEBOUNCE_MS);
            };
            state.columns.forEach((col) => {
                const th = document.createElement('th');
                if (col.filterable) {
                    const colDescriptor = { ...col, exact: state.exactCols.has(col.key) };
                    th.appendChild(buildLookupQbeCell(colDescriptor, state.filters[col.key] || '', i18n, {
                        pendingOp: state.pendingOps.get(col.key) || null,
                        hostDialogEl: modalEl,
                        onInput: (val) => handleQbeChange(col, val, false),
                        onEnter: (val) => handleQbeChange(col, val, true),
                    }));
                }
                filterTr.appendChild(th);
            });
            theadEl.appendChild(filterTr);
        }

        syncLookupColumnGroup({ tableEl, colgroupEl, columns: state.columns, tableScroll, theadEl });
        requestAnimationFrame(() => {
            syncHeaderMetrics();
            syncRail();
        });
    };

    const selectRow = (row, index, { toggle = false, checked = null, shiftKey = false } = {}) => {
        const key = String(row.value);
        state.activeIndex = index;
        if (state.mode === 'multi') {
            const targetChecked = checked !== null ? Boolean(checked) : (toggle ? !state.selectedMap.has(key) : true);
            if (shiftKey && state.anchorIndex >= 0 && state.anchorIndex !== index) {
                applyRangeSelection(state.rows, state.selectedMap, state.anchorIndex, index, targetChecked);
            } else if (targetChecked) {
                state.selectedMap.set(key, row);
            } else {
                state.selectedMap.delete(key);
            }
            state.anchorIndex = index;
        } else {
            state.selectedMap.clear();
            state.selectedMap.set(key, row);
        }
        renderBody();
        syncToolbarAndStatus();
        if (state.mode === 'multi') {
            announce(fmt(i18n.range_selected || ':count selected', { count: state.selectedMap.size }));
        }
    };

    /** Move the record window; false at the first/last window. */
    const goTo = (offset, focusEdge = null) => {
        const next = clampLookupOffset(offset, state.total, windowSize());
        if (next === state.offset) return false;
        void loadWindow(next, focusEdge);
        return true;
    };
    const step = (delta, focusEdge = null) => goTo(state.offset + delta, focusEdge);

    const renderBody = () => {
        if (!tbodyEl) return;
        const activeEl = typeof document !== 'undefined' ? document.activeElement : null;
        const restoreFocus = tbodyEl.contains(activeEl);
        const restoreCheckboxFocus = restoreFocus && activeEl?.type === 'checkbox';
        tbodyEl.replaceChildren();
        const colSpan = Math.max(state.columns.length + 2, colgroupEl?.children.length || 0, theadEl?.querySelector('tr')?.children.length || 0, 1);

        const renderStateRow = (msg) => {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = colSpan;
            td.className = 'ui-lookup-modal__state';
            td.textContent = msg;
            tr.appendChild(td);
            tbodyEl.appendChild(tr);
            requestAnimationFrame(() => { syncHeaderMetrics(); syncRail(); });
        };

        if (state.loading) { renderStateRow(i18n.loading || 'Loading records...'); return; }
        if (state.rows.length === 0) { renderStateRow(i18n.empty || 'No matching records found.'); return; }

        state.rows.forEach((row, index) => {
            const key = String(row.value);
            const isSelected = state.selectedMap.has(key);
            const isActive = index === state.activeIndex;

            const tr = document.createElement('tr');
            tr.className = 'ui-lookup-modal__row'
                + (isSelected ? ' is-selected' : '')
                + (isActive ? ' is-active' : '');
            tr.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tr.tabIndex = isActive || (state.activeIndex < 0 && index === 0) ? 0 : -1;

            const pickTd = document.createElement('td');
            pickTd.className = 'ui-lookup-modal__col-pick';
            const pickBtn = document.createElement('button');
            pickBtn.type = 'button';
            pickBtn.className = 'ui-lookup-modal__pick-btn ui-focus-ring';
            pickBtn.setAttribute('aria-label', fmt(i18n.pick_record || 'Select :label', { label: row.label || row.value }));
            const iconEl = cloneTemplateEl(pickTemplate);
            if (iconEl) pickBtn.appendChild(iconEl);
            else pickBtn.textContent = '<';
            pickBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                selectRow(row, index);
                confirmSelection();
            });
            pickTd.appendChild(pickBtn);
            tr.appendChild(pickTd);

            const checkTd = document.createElement('td');
            checkTd.className = 'ui-lookup-modal__col-check';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'ui-check';
            cb.checked = isSelected;
            cb.setAttribute('aria-label', `${i18n.select_row || 'Select'} ${row.label || row.value}`);
            cb.addEventListener('click', (e) => {
                e.stopPropagation();
                if (state.mode === 'multi') state.pendingShiftClick = Boolean(e.shiftKey);
            });
            cb.addEventListener('change', () => {
                const useShift = Boolean(state.pendingShiftClick);
                state.pendingShiftClick = false;
                if (state.mode === 'multi') {
                    selectRow(row, index, { toggle: true, checked: cb.checked, shiftKey: useShift });
                } else if (cb.checked) {
                    selectRow(row, index);
                } else {
                    state.selectedMap.delete(key);
                    renderBody();
                    syncToolbarAndStatus();
                }
            });
            checkTd.appendChild(cb);
            tr.appendChild(checkTd);

            state.columns.forEach((col) => {
                const td = document.createElement('td');
                if (col.align === 'right') td.classList.add('tw:text-end', 'ui-tabular-nums');
                const text = String(row.cells?.[col.key] ?? '');
                td.textContent = text;
                if (text.length > 28) td.title = text;
                tr.appendChild(td);
            });

            tr.addEventListener('click', (e) => selectRow(row, index, { toggle: state.mode === 'multi', shiftKey: Boolean(e.shiftKey) }));
            tr.addEventListener('dblclick', () => {
                if (state.mode !== 'multi') {
                    selectRow(row, index);
                    confirmSelection();
                }
            });
            tr.addEventListener('keydown', (e) => {
                if (e.target !== tr && e.key === ' ') return;
                const rowKeyMap = {
                    Enter: () => {
                        if (state.mode === 'multi') {
                            if (state.selectedMap.size === 0) selectRow(row, index, { toggle: true });
                            confirmSelection();
                        } else {
                            selectRow(row, index);
                            confirmSelection();
                        }
                    },
                    ' ': () => selectRow(row, index, { toggle: true, shiftKey: Boolean(e.shiftKey) }),
                    ArrowDown: () => (tr.nextElementSibling ? tr.nextElementSibling.focus() : step(1, 'last')),
                    ArrowUp: () => (tr.previousElementSibling ? tr.previousElementSibling.focus() : step(-1, 'first')),
                    PageDown: () => step(windowSize(), 'last') || tbodyEl.lastElementChild?.focus(),
                    PageUp: () => step(-windowSize(), 'first') || tbodyEl.firstElementChild?.focus(),
                    Home: () => goTo(0, 'first') || tbodyEl.firstElementChild?.focus(),
                    End: () => goTo(maxOffset(), 'last') || tbodyEl.lastElementChild?.focus(),
                };
                const fn = rowKeyMap[e.key];
                if (!fn) return;
                e.preventDefault();
                fn();
            });

            tbodyEl.appendChild(tr);
            if (restoreFocus && index === state.activeIndex) {
                (restoreCheckboxFocus ? cb : tr).focus?.();
            }
        });

        requestAnimationFrame(() => {
            syncHeaderMetrics();
            syncLookupCellTitles(tbodyEl);
            syncRail();
        });
    };

    // Page-based endpoint, offset-based window: fixed blocks are fetched once per query.
    const fetchBlock = (page) => (isSafeLookupUrl(state.url) ? fetchLookupBlock(buildLookupQueryUrl(state.url, {
        search: state.search, filters: state.filters, exactCols: state.exactCols, sortCol: state.sortCol,
        sortDir: state.sortDir, page, perPage: LOOKUP_BLOCK_SIZE,
        context: state.context, valueKey: state.valueKey, exclude: state.exclude,
    }), state.abortController?.signal) : Promise.reject(new Error('Invalid lookup URL')));
    const recordWindow = createLookupRecordWindow({ fetchBlock, blockSize: LOOKUP_BLOCK_SIZE });
    // A 429 waits out Retry-After and re-runs the query (bounded) instead of failing the dialog.
    const rateRetry = createLookupRateLimitRetry({ retry: () => { if (modalEl.open) void reload(); } });
    let loadSeq = 0;

    /** Whole rows that fit the body below the header (no partial row, no vertical scroll). */
    const measureWindowSize = () => {
        if (!tableScroll) return 0;
        const bodyH = tableScroll.clientHeight - (theadEl?.offsetHeight || 0);
        const rowH = tbodyEl?.querySelector('.ui-lookup-modal__row')?.offsetHeight || ROW_HEIGHT_PX;
        return computeLookupWindowSize(bodyH, rowH);
    };

    const focusEdgeRow = (edge) => {
        const rowEl = edge === 'last' ? tbodyEl?.lastElementChild : tbodyEl?.firstElementChild;
        if (rowEl?.classList?.contains('ui-lookup-modal__row')) rowEl.focus?.();
    };

    const loadWindow = async (offset = state.offset, focusEdge = null) => {
        if (!state.url) return;
        const seq = ++loadSeq;
        if (!state.rows.length) { state.loading = true; renderBody(); }

        try {
            const res = await recordWindow.load(offset, windowSize());
            if (!res || seq !== loadSeq) return;
            rateRetry.reset();
            const payload = res.payload || {};
            const colsChanged = JSON.stringify(state.columns.map((c) => c.key)) !== JSON.stringify((payload.columns || []).map((c) => c.key));
            state.columns = Array.isArray(payload.columns) ? payload.columns : [];
            state.rows = res.rows;
            state.actions = payload.actions && typeof payload.actions === 'object' ? payload.actions : { create_url: null };
            state.total = res.total;
            state.offset = res.offset;
            state.from = res.total > 0 && res.rows.length ? res.offset + 1 : 0;
            state.to = res.total > 0 ? res.offset + res.rows.length : 0;
            if (!state.sortCol && payload.sort?.col) {
                state.sortCol = payload.sort.col;
                state.sortDir = payload.sort.dir || 'asc';
            }
            if (titleEl) titleEl.textContent = state.customTitle || payload.title || i18n.default_title || 'Browse';
            renderLookupContextBar(contextBarEl, payload.context_bar || null);

            state.loading = false;
            if (colsChanged || !theadEl?.childElementCount) renderHeader();
            renderSortMenu();

            state.rows.forEach((r) => {
                const k = String(r.value);
                if (state.selectedMap.has(k)) state.selectedMap.set(k, r);
            });
            state.anchorIndex = -1;
            state.activeIndex = focusEdge === 'last' ? state.rows.length - 1
                : (focusEdge === 'first' ? 0 : state.rows.findIndex((r) => state.selectedMap.has(String(r.value))));
            renderBody();
            if (tableScroll) tableScroll.scrollTop = 0;
            syncToolbarAndStatus();
            if (focusEdge) focusEdgeRow(focusEdge);
            announce(summaryEl?.textContent || '');
            // The first window is a block guess; size it to the rows that actually fit.
            const fit = measureWindowSize();
            if (fit > 0 && fit !== state.windowSize) {
                state.windowSize = fit;
                void loadWindow(state.offset, focusEdge);
            }
        } catch (err) {
            if (err?.name === 'AbortError' || seq !== loadSeq) return;
            state.loading = false;
            state.rows = [];
            state.total = 0; state.from = 0; state.to = 0; state.offset = 0; state.activeIndex = -1;
            renderBody();
            syncToolbarAndStatus();
            const wait = rateRetry.schedule(err);
            const message = wait ? fmt(i18n.rate_limited || 'Too many requests. Retrying in :seconds s.', { seconds: wait }) : (i18n.error || 'Failed to load lookup records.');
            if (tbodyEl?.firstElementChild?.firstElementChild) tbodyEl.firstElementChild.firstElementChild.textContent = message;
            announce(message);
        }
    };

    /** Query changed (search, filter, sort, refresh): drop cached blocks and show the first window. */
    const reload = () => {
        rateRetry.cancel();
        state.abortController?.abort?.();
        state.abortController = new AbortController();
        recordWindow.reset();
        state.offset = 0;
        state.rows = [];
        return loadWindow(0);
    };

    const closeModal = () => {
        closeOpenMenus();
        loadSeq += 1; recordWindow.reset(); rateRetry.cancel();
        state.abortController?.abort?.();
        if (modalEl.open) modalEl.close();
        const focusBack = state.returnFocusEl;
        state.activeField = null;
        state.returnFocusEl = null;
        focusBack?.focus?.();
    };

    const confirmSelection = () => {
        const field = state.activeField;
        if (!field) { closeModal(); return; }
        const items = [...state.selectedMap.values()];
        if (state.mode !== 'multi' && items.length === 0) return;
        applyFieldSelection(field, items, state.fieldMode, i18n);
        closeModal();
    };

    const openForField = (fieldEl, triggerEl = null) => {
        const fieldMode = fieldEl.dataset.lookupMode || 'select';
        const multiPick = fieldEl.dataset.lookupMultiPick === 'true';
        const modalMode = fieldMode === 'multi' || multiPick ? 'multi' : fieldMode;
        Object.assign(state, {
            activeField: fieldEl,
            returnFocusEl: triggerEl || fieldEl.querySelector('[data-ui-browse-display], [data-ui-browse-trigger]'),
            entity: fieldEl.dataset.lookupEntity || '',
            url: resolveLookupUrl(fieldEl),
            mode: modalMode,
            fieldMode,
            multiPick,
            context: fieldEl.dataset.lookupContext || 'all',
            valueKey: fieldEl.dataset.lookupValueKey || 'hash',
            exclude: fieldEl.dataset.lookupExclude || '',
            customTitle: fieldEl.dataset.lookupTitle || '',
            columns: [], rows: [], actions: { create_url: null }, filters: {},
            search: '', sortCol: '', sortDir: 'asc', offset: 0, total: 0, from: 0, to: 0, qbeVisible: true,
            activeIndex: -1, anchorIndex: -1, pendingShiftClick: false,
            lastSearchField: '__all__',
        });
        state.exactCols.clear();
        state.pendingOps.clear();
        seedSelectionFromField(fieldEl, fieldMode, multiPick, state.selectedMap);

        theadEl?.replaceChildren(); colgroupEl?.replaceChildren(); tbodyEl?.replaceChildren();
        if (titleEl) titleEl.textContent = state.customTitle || i18n.default_title || 'Browse';
        renderSortMenu();
        if (colgroupEl?.dataset) delete colgroupEl.dataset.lookupLayoutKey;
        if (tableEl) { tableEl.style.width = ''; tableEl.style.minWidth = ''; }
        renderLookupContextBar(contextBarEl, null);
        searchToggle?.setAttribute('aria-pressed', 'false');
        cornerFilterBtn?.setAttribute('aria-pressed', 'true');
        syncFilterToggleIcons(cornerFilterBtn, true);
        syncToolbarAndStatus();

        if (typeof modalEl.showModal === 'function') {
            if (!modalEl.open) modalEl.showModal();
        } else {
            modalEl.setAttribute('open', '');
        }
        void reload();
    };

    const runClearFilters = () => {
        if (!hasActiveFilterCriteria() && state.pendingOps.size === 0) return;
        state.filters = {};
        state.exactCols.clear();
        state.pendingOps.clear();
        state.lastSearchField = '__all__';
        state.search = '';
        closeOpenMenus();
        renderHeader();
        syncToolbarAndStatus();
        void reload();
    };

    const runToggleFilterRow = () => {
        state.qbeVisible = !state.qbeVisible;
        cornerFilterBtn?.setAttribute('aria-pressed', state.qbeVisible ? 'true' : 'false');
        syncFilterToggleIcons(cornerFilterBtn, state.qbeVisible);
        closeOpenMenus();
        renderHeader();
    };

    okBtn?.addEventListener('click', () => {
        if (okBtn.getAttribute('aria-disabled') !== 'true') confirmSelection();
    });
    clearSelBtn?.addEventListener('click', () => {
        if (clearSelBtn.getAttribute('aria-disabled') === 'true') return;
        state.selectedMap.clear();
        state.anchorIndex = -1;
        renderBody();
        syncToolbarAndStatus();
        announce(i18n.selection_cleared || 'Selection cleared');
    });
    cancelBtn?.addEventListener('click', closeModal);
    closeBtn?.addEventListener('click', closeModal);
    modalEl.addEventListener('cancel', (e) => {
        if (e.target !== modalEl) return;
        e.preventDefault();
        if (modalEl.querySelector?.('[data-ui-op-menu-open="true"], [data-calendar-open="true"]')) return;
        closeModal();
    });

    // Open / New / Duplicate stay in the portal: a workspace tab inside the shell,
    // otherwise this window (unsaved-changes guard applies). Never a new browser tab.
    openBtn?.addEventListener('click', () => {
        if (openBtn.getAttribute('aria-disabled') === 'true') return;
        const row = getPrimarySelectedRow();
        openLookupUrl(row?.meta?.url, { label: row?.label || '' });
    });
    newBtn?.addEventListener('click', () => {
        if (newBtn.getAttribute('aria-disabled') === 'true') return;
        openLookupUrl(state.actions?.create_url, { label: newBtn.textContent.trim() });
    });
    dupBtn?.addEventListener('click', () => {
        if (dupBtn.getAttribute('aria-disabled') === 'true') return;
        openLookupUrl(getPrimarySelectedRow()?.meta?.duplicate_url, { label: dupBtn.textContent.trim() });
    });
    printBtn?.addEventListener('click', () => {
        if (printBtn.getAttribute('aria-disabled') === 'true') return;
        downloadVisibleCsv(state.entity, state.columns, state.rows);
    });

    const operatorMenu = createLookupOperatorMenu({ modalEl, state, i18n, renderHeader, syncToolbarAndStatus, reload });
    const lookupSearchDialog = createLookupSearchController({ modalEl, searchDialogEl, titleEl, state, i18n, renderHeader, syncToolbarAndStatus, reload });

    searchToggle?.addEventListener('click', () => {
        closeOpenMenus();
        lookupSearchDialog?.open(searchToggle);
    });

    refreshBtn?.addEventListener('click', () => { closeOpenMenus(); void reload(); });
    clearFiltersBtn?.addEventListener('click', runClearFilters);
    toggleFilterBtn?.addEventListener('click', runToggleFilterRow);
    cornerFilterBtn?.addEventListener('click', runToggleFilterRow);
    resetSortBtn?.addEventListener('click', () => {
        state.sortCol = '';
        state.sortDir = 'asc';
        closeOpenMenus();
        renderHeader();
        void reload();
    });
    exportCsvBtn?.addEventListener('click', () => {
        closeOpenMenus();
        downloadVisibleCsv(state.entity, state.columns, state.rows);
    });
    helpBtn?.addEventListener('click', () => {
        closeOpenMenus();
        const text = i18n.help_text || 'Select a row or choose OK to confirm.';
        if (typeof window.AdasiAlert?.info === 'function') {
            void window.AdasiAlert.info({ title: titleEl?.textContent || 'Browse', text });
        } else {
            announce(text);
        }
    });

    bindLookupRecordInput({
        railButtons, railTrack, gridWrap, tableScroll,
        nav: { offset: () => state.offset, maxOffset, windowSize, goTo, step },
    });

    tableScroll?.addEventListener('scroll', syncRail, { passive: true });
    if (typeof ResizeObserver === 'function' && tableScroll) {
        new ResizeObserver(() => {
            if (modalEl.open && state.columns.length) {
                syncLookupColumnGroup({ tableEl, colgroupEl, columns: state.columns, tableScroll, theadEl });
                syncLookupCellTitles(tbodyEl);
            }
            syncHeaderMetrics();
            const fit = measureWindowSize();
            if (fit > 0 && fit !== state.windowSize && state.rows.length && modalEl.open) {
                state.windowSize = fit;
                void loadWindow(state.offset);
            }
            syncRail();
        }).observe(tableScroll);
    }

    return Object.freeze({ openForField, close: closeModal });
}

let sharedController = null;
let delegatedBound = false;

function getSharedController() {
    if (!sharedController && typeof document !== 'undefined') {
        const modalEl = document.querySelector('[data-ui-lookup-modal]');
        if (modalEl) sharedController = createLookupModalController(modalEl);
    }
    return sharedController;
}

export function bootLookupFields() {
    getSharedController();
    if (delegatedBound || typeof document === 'undefined') return sharedController;
    delegatedBound = true;
    document.addEventListener('click', (event) => {
        const trigger = event.target?.closest?.('[data-ui-browse-trigger]');
        const display = !trigger ? event.target?.closest?.('[data-ui-browse-display][readonly]') : null;
        if (trigger || display) {
            const fieldEl = (trigger || display).closest('[data-ui-browse-field]');
            if (fieldEl && !fieldEl.classList.contains('is-disabled')) {
                if (trigger) event.preventDefault();
                getSharedController()?.openForField(fieldEl, trigger || display);
            }
            return;
        }
        const clearBtn = event.target?.closest?.('[data-ui-browse-clear]');
        const clearField = clearBtn?.closest('[data-ui-browse-field]');
        if (clearField) {
            event.preventDefault();
            applyFieldSelection(clearField, [], clearField.dataset.lookupMode || 'select', parseI18n(document.querySelector('[data-ui-lookup-modal]')));
        }
    });
    document.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || String(event.key).toLowerCase() !== 'b') return;
        const fieldEl = event.target?.closest?.('[data-ui-browse-field]');
        if (!fieldEl || fieldEl.classList.contains('is-disabled')) return;
        event.preventDefault();
        getSharedController()?.openForField(fieldEl, event.target);
    });
    document.addEventListener('input', (event) => {
        const input = event.target?.closest?.('[data-ui-browse-field][data-lookup-mode="text"] [data-ui-browse-value]');
        const clearBtn = input?.closest('[data-ui-browse-field]')?.querySelector('[data-ui-browse-clear]');
        if (clearBtn) clearBtn.hidden = String(input.value || '').trim() === '';
    });
    return sharedController;
}

if (typeof window !== 'undefined') {
    window.AdasiLookupModal = Object.freeze({
        boot: bootLookupFields,
        openForField: (fieldEl, triggerEl) => bootLookupFields()?.openForField(fieldEl, triggerEl),
    });
}
