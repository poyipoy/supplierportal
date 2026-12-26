/**
 * Server transport controller for ADASI AG Grid Community.
 *
 * Handles paginated (`ClientSideRowModel` per page + `pinnedBottomRowData`), records
 * (Infor LN record window: `ClientSideRowModel` holding exactly the rows that fit, replaced only
 * after the server answers a `start_row`/`end_row` request) and infinite (`InfiniteRowModel`)
 * server fetches, `AbortController` cancellation of stale requests, 300ms QBE/search debounce,
 * and 401/419 handoff to `session-sync.js`.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { formatTemplate, isSafeGridUrl } from './adasi-ag-dom.js';
import { serializeGridQueryParams } from './adasi-ag-qbe.js';
import { buildPinnedTotalsRow } from './adasi-ag-columns.js';

const QBE_DEBOUNCE_MS = 300;
const DEFAULT_FETCH_TIMEOUT_MS = 25_000;

export function rowsContainStackedSubtitle(rows) {
    if (!Array.isArray(rows) || rows.length === 0) return false;
    for (const row of rows) {
        const cells = row?.cells;
        if (!cells || typeof cells !== 'object') continue;
        for (const cell of Object.values(cells)) {
            if (cell && typeof cell === 'object' && typeof cell.subtitle === 'string' && cell.subtitle.trim() !== '') {
                return true;
            }
        }
    }
    return false;
}

/** Address of one list request. The early first request and every later one are built here, so they can be compared. */
export function gridRequestUrl({ dataUrl, mode, state, startRow = 0, endRow = state.perPage, query = state }) {
    const params = serializeGridQueryParams({
        // Records windows ride on the server's offset contract (`mode=infinite&start_row&end_row`).
        mode: mode === 'records' ? 'infinite' : mode,
        page: state.page,
        perPage: query.perPage,
        startRow,
        endRow,
        sort: query.sort,
        filters: query.filters,
        search: state.search,
        extraParams: state.extraParams,
    });
    const sep = dataUrl.includes('?') ? '&' : '?';
    return `${dataUrl}${sep}${params.toString()}`;
}

export async function fetchGridJson(url, { dataUrl, fetchFn, signal, fetchTimeoutMs = DEFAULT_FETCH_TIMEOUT_MS, onSessionExpired = null }) {
    if (!dataUrl || !isSafeGridUrl(dataUrl) || typeof fetchFn !== 'function') {
        return { aborted: false, timedOut: false, sessionExpired: false, ok: false, error: 'Invalid data URL' };
    }

    const timeoutMs = Number.isFinite(Number(fetchTimeoutMs)) && Number(fetchTimeoutMs) > 0
        ? Number(fetchTimeoutMs)
        : DEFAULT_FETCH_TIMEOUT_MS;
    const internalController = typeof AbortController !== 'undefined' ? new AbortController() : null;
    let timedOut = false;
    let callerAborted = Boolean(signal?.aborted);
    const onCallerAbort = () => {
        callerAborted = true;
        internalController?.abort();
    };

    if (signal && internalController) {
        if (signal.aborted) {
            internalController.abort();
        } else if (typeof signal.addEventListener === 'function') {
            signal.addEventListener('abort', onCallerAbort, { once: true });
        }
    }

    const timerId = internalController
        ? setTimeout(() => {
            timedOut = true;
            internalController.abort();
        }, timeoutMs)
        : null;

    try {
        const response = await fetchFn(url, {
            method: 'GET',
            credentials: 'same-origin',
            signal: internalController ? internalController.signal : signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (response.status === 401 || response.status === 419) {
            onSessionExpired?.(response);
            return { aborted: false, timedOut: false, sessionExpired: true, ok: false, status: response.status };
        }

        if (!response.ok) {
            return { aborted: false, timedOut: false, sessionExpired: false, ok: false, status: response.status };
        }

        const payload = await response.json();
        return { aborted: false, timedOut: false, sessionExpired: false, ok: true, payload };
    } catch (err) {
        if (timedOut) {
            return { aborted: false, timedOut: true, sessionExpired: false, ok: false, error: 'Request timed out' };
        }
        if (callerAborted || err?.name === 'AbortError' || signal?.aborted) {
            return { aborted: true, timedOut: false, sessionExpired: false, ok: false };
        }
        throw err;
    } finally {
        if (timerId !== null) {
            clearTimeout(timerId);
        }
        if (signal && typeof signal.removeEventListener === 'function') {
            signal.removeEventListener('abort', onCallerAbort);
        }
    }
}

export function createGridTransport({
    container,
    gridId,
    dataUrl,
    mode,
    state,
    i18n,
    pager,
    win,
    fetchFn,
    getGridApi,
    setLoadingState,
    showErrorState,
    clearErrorState,
    syncEmptyState,
    syncBulkBar,
    announce,
    onDataLoaded = null,
    onBeforeRowsApplied = null,
    onDataReset = null,
    onWindowRowsApplied = null,
    onStackedDetected = null,
    onRowSpaceChanged = null,
    onRowsDrawn = null,
    takeFirstWindow = () => null,
    fetchTimeoutMs = DEFAULT_FETCH_TIMEOUT_MS,
}) {
    const dispatchLoadedEvent = ({ payload, rows, startRow = 0 }) => {
        const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
        if (!CustomEvt || typeof container?.dispatchEvent !== 'function') return;
        container.dispatchEvent(new CustomEvt('adasi:ag-grid:loaded', {
            bubbles: true,
            detail: {
                gridId,
                mode,
                payload,
                rows,
                meta: payload?.meta || {},
                totals: payload?.totals || {},
                pagination: payload?.pagination || null,
                startRow,
            },
        }));
    };
    const isRecords = mode === 'records';
    const buildRequestUrl = (range = {}) => gridRequestUrl({ dataUrl, mode, state, ...range });

    const setStaleState = (stale) => {
        if (!container?.dataset) return;
        if (stale) {
            container.dataset.gridStale = 'true';
        } else {
            delete container.dataset.gridStale;
        }
    };

    const fetchJson = (url, signal) => fetchGridJson(url, {
        dataUrl, fetchFn, signal, fetchTimeoutMs,
        onSessionExpired: (response) => win?.AdasiSessionSync?.handleActionResponse?.(response),
    });

    const applyPaginatedPayload = (payload, { announcePage = false } = {}) => {
        if (isRecords) {
            applyRecordsSsrPayload(payload);
            return;
        }
        const rows = Array.isArray(payload?.data) ? payload.data : [];
        const p = payload?.pagination || {};
        state.page = Math.max(1, Number(p.page) || state.page);
        state.perPage = Math.min(100, Math.max(10, Number(p.per_page) || state.perPage));
        state.total = Math.max(0, Number(p.total) ?? rows.length);
        state.lastPage = Math.max(1, Number(p.last_page) || 1);
        state.from = Math.max(0, Number(p.from) || (rows.length > 0 ? ((state.page - 1) * state.perPage) + 1 : 0));
        state.to = Math.max(0, Number(p.to) || (rows.length > 0 ? state.from + rows.length - 1 : 0));

        clearErrorState();
        setStaleState(false);
        syncEmptyState(state.total === 0 && rows.length === 0);

        if (rowsContainStackedSubtitle(rows)) {
            onStackedDetected?.();
        }

        onBeforeRowsApplied?.(rows);
        const gridApi = getGridApi();
        if (gridApi) {
            gridApi.setGridOption('rowData', rows);
            gridApi.setGridOption('pinnedBottomRowData', buildPinnedTotalsRow(payload?.totals));
            onRowsDrawn?.();
        }

        if (typeof onDataReset === 'function') {
            onDataReset();
        } else {
            syncBulkBar();
        }

        pager.render({
            mode: 'paginated',
            page: state.page,
            perPage: state.perPage,
            total: state.total,
            lastPage: state.lastPage,
            from: state.from,
            to: state.to,
            loading: false,
        });

        win?.AdasiTooltip?.refresh?.(container);
        onDataLoaded?.(rows);
        dispatchLoadedEvent({ payload, rows, startRow: state.from > 0 ? state.from - 1 : 0 });

        if (announcePage && state.total > 0) {
            announce(formatTemplate(i18n?.a11y?.page_loaded || 'Showing :first to :last of :total results', {
                first: state.from,
                last: state.to,
                total: state.total,
            }));
        }
    };

    const clearQbeTimer = () => {
        if (state.qbeTimer) {
            clearTimeout(state.qbeTimer);
            state.qbeTimer = null;
        }
    };

    const fetchPaginatedPage = async ({ announcePage = false, resetSelection = false } = {}) => {
        if (state.destroyed || !dataUrl) return;
        clearQbeTimer();
        if (isRecords) {
            await fetchRecordWindow({ offset: state.offset || 0, announceWindow: announcePage, resetSelection });
            return;
        }

        if (state.activeAbortController) {
            state.activeAbortController.abort();
        }
        const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        state.activeAbortController = controller;

        clearErrorState();
        setLoadingState(true);

        try {
            const url = buildRequestUrl();
            const result = await fetchJson(url, controller?.signal);

            if (state.destroyed || result.aborted || (controller && controller.signal.aborted)) {
                return;
            }

            if (result.sessionExpired) {
                return;
            }

            if (!result.ok) {
                setStaleState(true);
                showErrorState(i18n?.states?.error_message);
                return;
            }

            applyPaginatedPayload(result.payload, { announcePage });
        } catch (err) {
            if (err?.name === 'AbortError' || state.destroyed) {
                return;
            }
            setStaleState(true);
            showErrorState(i18n?.states?.error_message);
        } finally {
            if (state.activeAbortController === controller) {
                state.activeAbortController = null;
                setLoadingState(false);
            }
        }
    };

    const abortInfiniteGeneration = () => {
        clearQbeTimer();
        state.infiniteGeneration = (state.infiniteGeneration || 0) + 1;
        if (state.infiniteAbortControllers) {
            for (const ctrl of state.infiniteAbortControllers) {
                ctrl.abort();
            }
            state.infiniteAbortControllers.clear();
        }
        state.infinitePendingCount = 0;
        state.infiniteLoadedCount = 0;
        setLoadingState(false);
    };

    const createInfiniteDatasource = () => ({
        rowCount: undefined,
        getRows: async (params) => {
            state.infinitePurgeConsumed = true;
            if (state.destroyed || !dataUrl) {
                params.failCallback();
                return;
            }

            if (!state.infiniteAbortControllers) {
                state.infiniteAbortControllers = new Set();
            }
            const generation = state.infiniteGeneration || 0;
            const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            if (controller) {
                state.infiniteAbortControllers.add(controller);
            }

            state.infinitePendingCount = (state.infinitePendingCount || 0) + 1;
            clearErrorState();
            setLoadingState(true);

            try {
                const startRow = Math.max(0, Number(params.startRow) || 0);
                const endRow = Math.min(startRow + 100, Math.max(startRow + 1, Number(params.endRow) || (startRow + state.perPage)));
                const url = buildRequestUrl({ startRow, endRow });
                const result = await fetchJson(url, controller?.signal);

                if (state.destroyed || result.aborted || generation !== (state.infiniteGeneration || 0) || (controller && controller.signal.aborted)) {
                    params.failCallback();
                    return;
                }

                if (result.sessionExpired) {
                    params.failCallback();
                    return;
                }

                if (!result.ok) {
                    setStaleState(true);
                    showErrorState(i18n?.states?.error_message);
                    params.failCallback();
                    return;
                }

                const payload = result.payload || {};
                const rows = Array.isArray(payload.data) ? payload.data : [];
                const inf = payload.infinite || {};
                const lastRow = typeof inf.last_row === 'number'
                    ? inf.last_row
                    : (rows.length < (endRow - startRow) ? startRow + rows.length : -1);

                state.total = Number(payload.pagination?.total) || (lastRow >= 0 ? lastRow : 0);
                state.infiniteLoadedCount = Math.max(state.infiniteLoadedCount, startRow + rows.length);

                setStaleState(false);
                if (rowsContainStackedSubtitle(rows)) {
                    onStackedDetected?.();
                }

                syncEmptyState(startRow === 0 && rows.length === 0);
                onBeforeRowsApplied?.(rows);
                params.successCallback(rows, lastRow);

                if (startRow === 0) {
                    getGridApi()?.setGridOption?.('pinnedBottomRowData', buildPinnedTotalsRow(payload.totals));
                }

                pager.render({
                    mode: 'infinite',
                    total: state.total,
                    loadedCount: state.infiniteLoadedCount,
                });
                win?.AdasiTooltip?.refresh?.(container);
                dispatchLoadedEvent({ payload, rows, startRow });
            } catch (err) {
                if (err?.name === 'AbortError' || state.destroyed || generation !== (state.infiniteGeneration || 0)) {
                    params.failCallback();
                    return;
                }
                setStaleState(true);
                showErrorState(i18n?.states?.error_message);
                params.failCallback();
            } finally {
                if (controller && state.infiniteAbortControllers) {
                    state.infiniteAbortControllers.delete(controller);
                }
                if (generation === (state.infiniteGeneration || 0)) {
                    state.infinitePendingCount = Math.max(0, (state.infinitePendingCount || 1) - 1);
                    if (state.infinitePendingCount === 0) {
                        setLoadingState(false);
                    }
                }
            }
        },
    });

    const reload = async ({ resetPage = false } = {}) => {
        if (state.destroyed) return;
        clearQbeTimer();
        takeFirstWindow()?.controller?.abort(); // an explicit refresh always asks again
        state.lastMmtUrl = null;
        if (resetPage) {
            state.page = 1;
            state.offset = 0;
            state.infiniteLoadedCount = 0;
        }
        if (mode === 'infinite') {
            abortInfiniteGeneration();
            syncEmptyState(false);
            const targetGen = state.infiniteGeneration;
            state.infinitePurgeTargetGen = targetGen;
            if (!state.infinitePurgeTickActive) {
                // Invoke purgeInfiniteCache() synchronously on the first reload in a tick so
                // single-action callers settle immediately, while coalescing any additional
                // synchronous reloads in the same burst before AG Grid's async block loader runs.
                state.infinitePurgeTickActive = true;
                state.infinitePurgeConsumed = false;
                getGridApi()?.purgeInfiniteCache?.();
                state.infinitePurgePromise = Promise.resolve().then(() => {
                    const needsTrailingPurge = state.infinitePurgeNeedsTrailing === true;
                    state.infinitePurgeTickActive = false;
                    state.infinitePurgeNeedsTrailing = false;
                    state.infinitePurgePromise = null;
                    if (needsTrailingPurge && !state.destroyed && state.infiniteGeneration === state.infinitePurgeTargetGen) {
                        getGridApi()?.purgeInfiniteCache?.();
                    }
                });
                return;
            }
            if (state.infinitePurgeConsumed) {
                state.infinitePurgeNeedsTrailing = true;
            }
            return;
        }
        await fetchPaginatedPage({ announcePage: false, resetSelection: Boolean(resetPage) });
    };

    const scheduleDebouncedReload = () => {
        if (state.qbeTimer) {
            clearTimeout(state.qbeTimer);
        }
        state.qbeTimer = setTimeout(() => {
            state.qbeTimer = null;
            void reload({ resetPage: true });
        }, QBE_DEBOUNCE_MS);
    };

    const recordWindowSize = () => Math.min(100, Math.max(1, Math.floor(Number(state.windowSize) || state.perPage || 25)));

    const renderRecordsFooter = () => {
        pager.render({ mode: 'records', total: state.total, from: state.from, to: state.to });
    };

    // Apply one server window. The grid keeps showing the previous rows until this runs, so a
    // wheel tick or arrow click never moves rows the server has not confirmed (Infor LN behaviour).
    const applyRecordWindow = (payload, offset, { announceWindow = false, resetSelection = false } = {}) => {
        const rows = Array.isArray(payload?.data) ? payload.data : [];
        const gridApi = getGridApi();
        // Two-line rows are taller and a totals row takes a line of its own, so fewer rows fit. Settle both
        // first: the window is then drawn once, at its final size.
        if (rowsContainStackedSubtitle(rows)) {
            onStackedDetected?.();
        }
        gridApi?.setGridOption('pinnedBottomRowData', buildPinnedTotalsRow(payload?.totals));
        onRowSpaceChanged?.();
        const shownRows = rows.slice(0, recordWindowSize());
        const p = payload?.pagination || {};
        const inf = payload?.infinite || {};
        const lastRow = Number.isFinite(Number(inf.last_row)) && Number(inf.last_row) >= 0 ? Number(inf.last_row) : null;
        state.total = Math.max(0, Number(p.total) || lastRow || (offset + rows.length));
        state.offset = offset;
        state.from = shownRows.length > 0 ? offset + 1 : 0;
        state.to = shownRows.length > 0 ? offset + shownRows.length : 0;

        clearErrorState();
        setStaleState(false);
        syncEmptyState(state.total === 0 && rows.length === 0);

        onBeforeRowsApplied?.(rows);
        gridApi?.setGridOption('rowData', shownRows);
        onRowsDrawn?.();
        if (resetSelection) {
            if (typeof onDataReset === 'function') onDataReset(); else syncBulkBar();
        } else if (typeof onWindowRowsApplied === 'function') {
            onWindowRowsApplied();
        } else {
            syncBulkBar();
        }

        renderRecordsFooter();
        win?.AdasiTooltip?.refresh?.(container);
        onDataLoaded?.(rows);
        dispatchLoadedEvent({ payload, rows, startRow: offset });

        if (announceWindow && state.total > 0) {
            announce(formatTemplate(i18n?.a11y?.records_loaded || 'Records :first to :last of :total', {
                first: state.from,
                last: state.to,
                total: state.total,
            }));
        }
    };

    /** The rows asked for while the page was loading, if they are the ones the grid is about to ask for. */
    const takeSameFirstWindow = (start, size) => {
        const early = takeFirstWindow();
        if (!early) return null;
        if (start === 0 && size <= early.rows && early.url === buildRequestUrl({ endRow: early.rows })) return early;
        early.controller?.abort();
        return null;
    };

    const fetchRecordWindow = async ({ offset = 0, announceWindow = false, resetSelection = false } = {}) => {
        if (state.destroyed || !dataUrl) return { ok: false };
        clearQbeTimer();
        const size = recordWindowSize();
        const start = Math.max(0, Math.floor(Number(offset) || 0));
        const early = takeSameFirstWindow(start, size);
        state.activeAbortController?.abort?.();
        const controller = early ? early.controller : (typeof AbortController !== 'undefined' ? new AbortController() : null);
        state.activeAbortController = controller;

        clearErrorState();
        setLoadingState(true);
        try {
            const ask = () => fetchJson(buildRequestUrl({ startRow: start, endRow: start + size }), controller?.signal);
            let result = await (early ? early.answer : ask());
            // A head start that failed is as good as none. Asking again reports errors and an expired session once, here.
            if (early && !result.ok && !controller?.signal.aborted && !state.destroyed) result = await ask();
            if (state.destroyed || result.aborted || (controller && controller.signal.aborted) || result.sessionExpired) {
                return { ok: false };
            }
            if (!result.ok) {
                setStaleState(true);
                showErrorState(i18n?.states?.error_message);
                return { ok: false };
            }
            const payload = result.payload || {};
            const total = Math.max(0, Number(payload?.pagination?.total) || 0);
            const rowCount = Array.isArray(payload.data) ? payload.data.length : 0;
            if (start > 0 && rowCount === 0 && total > 0) {
                // The data shrank under the current window (rows deleted, filter applied elsewhere):
                // land on the last full window instead of showing an empty grid.
                if (state.activeAbortController === controller) state.activeAbortController = null;
                return fetchRecordWindow({ offset: Math.max(0, total - size), announceWindow, resetSelection });
            }
            applyRecordWindow(payload, start, { announceWindow, resetSelection });
            return { ok: true };
        } catch (err) {
            if (err?.name !== 'AbortError' && !state.destroyed) {
                setStaleState(true);
                showErrorState(i18n?.states?.error_message);
            }
            return { ok: false };
        } finally {
            if (state.activeAbortController === controller) {
                state.activeAbortController = null;
                setLoadingState(false);
            }
        }
    };

    // SSR rows always start at row 0; show the slice that fits, or ask the server for a fuller window.
    function applyRecordsSsrPayload(payload) {
        const rows = Array.isArray(payload?.data) ? payload.data : [];
        const total = Math.max(0, Number(payload?.pagination?.total) || rows.length);
        if (rows.length < recordWindowSize() && rows.length < total && dataUrl) {
            void fetchRecordWindow({ offset: 0 });
            return;
        }
        applyRecordWindow({ ...payload, pagination: { ...(payload?.pagination || {}), total } }, 0);
    }

    return {
        buildRequestUrl,
        applyPaginatedPayload,
        fetchRecordWindow,
        fetchPaginatedPage,
        createInfiniteDatasource,
        abortInfiniteGeneration,
        reload,
        scheduleDebouncedReload,
    };
}
