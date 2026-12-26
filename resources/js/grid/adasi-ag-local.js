/**
 * In-memory local transport for `<x-ui.ag-grid mode="local">` (detail sub-tables without endpoints).
 *
 * Implements the exact 8-method transport contract of `adasi-ag-transport.js` so QBE, sorting,
 * renderers, drill arrows, and command-bar controls work unchanged while filtering and sorting
 * happen synchronously over SSR `config.initialRows`.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { formatTemplate, isSafeGridUrl, setElHidden } from './adasi-ag-dom.js';
import { buildPinnedTotalsRow } from './adasi-ag-columns.js';
import { filterAndSortLocalRows } from './adasi-ag-local-match.js';

const LOCAL_QBE_DEBOUNCE_MS = 120;

function rowsContainStackedSubtitle(rows) {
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

function clearNode(node) {
    if (!node) return;
    if (typeof node.replaceChildren === 'function') {
        node.replaceChildren();
        return;
    }
    while (node.firstChild) {
        node.removeChild(node.firstChild);
    }
}

export function createLocalGridTransport({
    container,
    gridId,
    columns = [],
    columnMetaMap = {},
    config = {},
    state,
    i18n = {},
    footerEl = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    getGridApi,
    showErrorState,
    clearErrorState,
    syncEmptyState,
    syncBulkBar,
    announce,
    onDataLoaded = null,
    onDataReset = null,
    onStackedDetected = null,
    onRowsDrawn = null,
}) {
    const validSource = Array.isArray(config.initialRows);
    let sourceRows = validSource ? config.initialRows.slice() : null;
    const isTruncated = Boolean(config.localTruncated);
    const fullListUrl = typeof config.localFullListUrl === 'string' && isSafeGridUrl(config.localFullListUrl)
        ? config.localFullListUrl.trim()
        : null;
    const fullListLabel = (typeof config.localFullListLabel === 'string' && config.localFullListLabel.trim())
        || i18n?.local?.view_all
        || 'Open full list';
    const businessTimezone = typeof config.businessTimezone === 'string' && config.businessTimezone.trim()
        ? config.businessTimezone.trim()
        : 'Asia/Jakarta';

    let hasRenderedOnce = false;

    const clearQbeTimer = () => {
        if (state.qbeTimer) {
            clearTimeout(state.qbeTimer);
            state.qbeTimer = null;
        }
    };

    const hasActiveFilters = () => Boolean(
        (typeof state.search === 'string' && state.search.trim() !== '')
        || Object.keys(state.filters || {}).length > 0
    );

    const buildSummaryText = (shown, sourceTotal, filtered) => {
        if (filtered) {
            return formatTemplate(i18n?.local?.filtered || 'Showing :shown of :total records', {
                shown,
                total: sourceTotal,
            });
        }
        return formatTemplate(i18n?.local?.summary || ':total records', {
            total: sourceTotal,
        });
    };

    const renderLocalStatusBar = ({ shown, sourceTotal, filtered }) => {
        if (!footerEl || !doc) return;
        const footerContentHost = footerEl.querySelector?.('[data-adasi-grid-footer-content]') || footerEl;
        const shouldShow = sourceTotal > 0 || isTruncated;
        setElHidden(footerEl, !shouldShow);
        if (!shouldShow) {
            clearNode(footerContentHost);
            return;
        }

        const wrap = doc.createElement('div');
        wrap.className = 'ui-pagination ui-ag-pager ui-ag-local-status';
        wrap.setAttribute('data-adasi-grid-local-status', '');

        const summary = doc.createElement('p');
        summary.className = 'ui-pagination__summary';
        summary.setAttribute('data-adasi-grid-local-summary', '');
        summary.textContent = buildSummaryText(shown, sourceTotal, filtered);
        wrap.appendChild(summary);

        if (isTruncated) {
            const meta = doc.createElement('div');
            meta.className = 'ui-ag-local-status__meta';

            const note = doc.createElement('span');
            note.className = 'ui-ag-local-status__note';
            note.setAttribute('data-adasi-grid-local-truncated', '');
            note.textContent = formatTemplate(i18n?.local?.truncated || 'Showing first :count records', {
                count: sourceTotal,
            });
            meta.appendChild(note);

            if (fullListUrl) {
                const link = doc.createElement('a');
                link.className = 'ui-ag-local-status__link ui-focus-ring';
                link.href = fullListUrl;
                link.textContent = fullListLabel;
                if (typeof win?.AdasiNavigateUrl === 'function' && fullListUrl.startsWith('/')) {
                    link.addEventListener('click', (event) => {
                        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                            return;
                        }
                        event.preventDefault();
                        win.AdasiNavigateUrl(fullListUrl);
                    });
                }
                meta.appendChild(link);
            }

            wrap.appendChild(meta);
        }

        clearNode(footerContentHost);
        footerContentHost.appendChild(wrap);
    };

    const dispatchLoadedEvent = (rows, sourceTotal) => {
        const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
        if (!CustomEvt || typeof container?.dispatchEvent !== 'function') return;
        container.dispatchEvent(new CustomEvt('adasi:ag-grid:loaded', {
            bubbles: true,
            detail: {
                gridId,
                mode: 'local',
                payload: {
                    data: rows,
                    pagination: {
                        page: 1,
                        per_page: rows.length,
                        total: rows.length,
                        last_page: 1,
                        from: rows.length > 0 ? 1 : 0,
                        to: rows.length,
                    },
                    totals: config.initialTotals || {},
                    meta: {
                        mode: 'local',
                        source_total: sourceTotal,
                        truncated: isTruncated,
                    },
                },
                rows,
                meta: { mode: 'local', source_total: sourceTotal, truncated: isTruncated },
                totals: config.initialTotals || {},
                pagination: {
                    page: 1,
                    per_page: rows.length,
                    total: rows.length,
                    last_page: 1,
                    from: rows.length > 0 ? 1 : 0,
                    to: rows.length,
                },
                startRow: 0,
            },
        }));
    };

    const applyLocalQuery = ({ announceChange = false } = {}) => {
        if (state.destroyed) return;
        clearQbeTimer();

        if (!Array.isArray(sourceRows)) {
            showErrorState(i18n?.states?.error_message || 'Unable to load table data.');
            setElHidden(footerEl, true);
            return;
        }

        const locale = doc?.documentElement?.lang || 'en';
        const filtered = hasActiveFilters();
        const rows = filterAndSortLocalRows(sourceRows, {
            search: state.search,
            filters: state.filters,
            sort: state.sort,
            columns,
            columnMetaMap,
            locale,
            businessTimezone,
        });

        const sourceTotal = sourceRows.length;
        state.page = 1;
        state.lastPage = 1;
        state.total = rows.length;
        state.from = rows.length > 0 ? 1 : 0;
        state.to = rows.length;

        clearErrorState();
        syncEmptyState(rows.length === 0);

        if (rowsContainStackedSubtitle(rows)) {
            onStackedDetected?.();
        }

        const gridApi = getGridApi?.();
        if (gridApi) {
            gridApi.setGridOption('rowData', rows);
            gridApi.setGridOption('pinnedBottomRowData', buildPinnedTotalsRow(config.initialTotals));
            onRowsDrawn?.();
        }

        if (typeof onDataReset === 'function') {
            onDataReset();
        } else {
            syncBulkBar?.();
        }

        renderLocalStatusBar({ shown: rows.length, sourceTotal, filtered });
        win?.AdasiTooltip?.refresh?.(container);
        onDataLoaded?.(rows);
        dispatchLoadedEvent(rows, sourceTotal);

        if (announceChange && hasRenderedOnce) {
            announce?.(buildSummaryText(rows.length, sourceTotal, filtered));
        }
        hasRenderedOnce = true;
    };

    const reload = async ({ resetPage = false } = {}) => {
        if (resetPage) {
            state.page = 1;
        }
        applyLocalQuery({ announceChange: true });
    };

    const scheduleDebouncedReload = () => {
        clearQbeTimer();
        state.qbeTimer = setTimeout(() => {
            state.qbeTimer = null;
            applyLocalQuery({ announceChange: true });
        }, LOCAL_QBE_DEBOUNCE_MS);
    };

    const applyPaginatedPayload = (payload) => {
        if (Array.isArray(payload?.data)) {
            sourceRows = payload.data.slice();
        }
        applyLocalQuery({ announceChange: false });
    };

    const fetchPaginatedPage = async () => {
        applyLocalQuery({ announceChange: false });
    };

    return {
        buildRequestUrl: () => '',
        applyPaginatedPayload,
        fetchRecordWindow: async () => ({ ok: true }),
        fetchPaginatedPage,
        createInfiniteDatasource: () => ({ rowCount: 0, getRows: (params) => params?.successCallback?.([], 0) }),
        abortInfiniteGeneration: () => { clearQbeTimer(); },
        reload,
        scheduleDebouncedReload,
    };
}

/**
 * Replaces the rows of a live `mode="local"` grid with a zero-HTML payload the page already holds
 * (for example rows fetched with `include_grid=1`). Accepts a row list or `{ rows }`.
 */
export function replaceLocalRows({ mode, destroyed, transport }, payload = {}) {
    const rows = Array.isArray(payload) ? payload : payload?.rows;
    if (mode !== 'local' || destroyed || !Array.isArray(rows)) return false;
    transport.applyPaginatedPayload({ data: rows });
    return true;
}

/** Shows or hides columns by field; AG Grid ignores fields it does not know. */
export function setGridColumnsVisible(gridApi, fields = [], visible = true) {
    const keys = [fields].flat().filter((field) => typeof field === 'string' && field !== '');
    if (keys.length === 0 || typeof gridApi?.setColumnsVisible !== 'function') return false;
    gridApi.setColumnsVisible(keys, Boolean(visible));
    return true;
}
