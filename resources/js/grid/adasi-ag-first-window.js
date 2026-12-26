/**
 * Head start for a "records" grid whose first rows did not come with the page.
 *
 * The rows used to be requested only after Alpine had started, the grid was built, and the saved view was
 * applied, which takes about as long as the server needs to answer. This works out the query the grid is
 * going to send and sends it as soon as the page is there (`first-rows.js`), or when the grid is mounted.
 *
 * The transport uses the answer only when its own first request turns out to be the same one, so a view
 * this module reads differently costs one extra request and can never show the wrong rows.
 */

import {
    ALLOWED_PAGE_LENGTHS, buildGridViewCacheKey, readCachedGridView,
    resolveGridUserContext, resolveInitialViewResolution,
} from './adasi-ag-personalize-state.js';
import { readExternalFilterBarState, readGridConfig } from './adasi-ag-columns.js';
import { applyViewportHeight, queryGridContainerRefs } from './adasi-ag-dom.js';
import { isContainerInHiddenTabPanel } from './adasi-ag-interactions.js';
import { MAX_SORT_COLUMNS } from './adasi-ag-qbe.js';
import { canFillPage, computeRecordWindowSize, pageFillHeight, resolveGridMode } from './adasi-ag-records.js';
import { isCoarsePointer, resolveDensityKey, resolveDensityMetrics } from './adasi-ag-theme.js';
import { fetchGridJson, gridRequestUrl } from './adasi-ag-transport.js';

const MAX_ROWS = 100;
const FALLBACK_HEIGHT_PX = 800;
const HEADER_BORDER_PX = 1;
/** Older answers are not shown: a grid in a closed tab may ask for its rows minutes after the page loaded. */
const MAX_AGE_MS = 10_000;

const answers = new WeakMap();

/** What a list asks for before any saved view: its own defaults plus the filled-in filter bar. */
export function initialListQuery({ config = {}, filterBarEl = null, win }) {
    const filterBar = readExternalFilterBarState(filterBarEl);
    return {
        page: Math.max(1, Number(config.initialPagination?.page) || 1),
        perPage: Math.min(100, Math.max(10, Number(config.pageSize || config.initialPagination?.per_page || win?.AdasiPreferences?.pageSize) || 25)),
        sort: Array.isArray(config.initialSort) ? config.initialSort.slice(0, MAX_SORT_COLUMNS) : [],
        filters: {},
        search: filterBar.search || (typeof config.initialSearch === 'string' ? config.initialSearch.trim() : ''),
        extraParams: { ...(config.initialExtraParams && typeof config.initialExtraParams === 'object' ? config.initialExtraParams : {}), ...filterBar.extraParams },
    };
}

/** Page length, sort, and column filters after `bootGridPersonalization` has applied the saved view. */
export function resolveFirstWindowQuery({ config = {}, state, doc, win }) {
    const unchanged = { perPage: state.perPage, sort: state.sort, filters: state.filters };
    if (!config.tableKey) return unchanged;
    const { userId, portalScope } = resolveGridUserContext(doc, win);
    const view = resolveInitialViewResolution({
        initialView: config.initialView || null,
        savedViews: config.savedViews || [],
        cached: readCachedGridView(buildGridViewCacheKey({ userId, portalScope, tableKey: config.tableKey }), win?.localStorage),
    }).state;
    if (!view || Object.keys(view).length === 0) return unchanged;
    const filters = view.qbe_filters;
    return {
        perPage: ALLOWED_PAGE_LENGTHS.includes(view.page_length)
            ? view.page_length
            : Number(config.pageSize || win?.AdasiPreferences?.pageSize) || 25,
        sort: Array.isArray(view.sort) ? view.sort.slice(0, 3) : state.sort,
        filters: filters && typeof filters === 'object' && !Array.isArray(filters) ? filters : {},
    };
}

/**
 * Rows the grid will have room for: the sum it makes itself once it fills the page and has its header.
 * The counter on a record page ("1 / 19") counts the rows asked for last, so another number would show there.
 */
function rowsThatFit({ container, viewportEl, config, doc, win }) {
    const { rowHeight, headerHeight, floatingFiltersHeight } = resolveDensityMetrics(resolveDensityKey(doc?.documentElement), {
        stacked: (config.columns || []).some((col) => col?.stacked === true),
        coarsePointer: isCoarsePointer(win),
    });
    applyViewportHeight(viewportEl, config.height); // the grid sets the same height again when it starts
    const height = (canFillPage(container, viewportEl) && pageFillHeight({ container, viewportEl, doc, win })) || Number(viewportEl?.clientHeight);
    const filterRow = config.qbe !== false && (config.qbeOpen ?? true) ? floatingFiltersHeight : 0;
    return computeRecordWindowSize(height - headerHeight - filterRow - HEADER_BORDER_PX, rowHeight)
        // Not laid out yet: no list is taller than the browser window.
        || Math.min(MAX_ROWS, Math.ceil((Number(win?.innerHeight) || FALLBACK_HEIGHT_PX) / rowHeight));
}

/** Ask for the first rows of one list, once. */
export function askForFirstWindow(container, {
    config = readGridConfig(container),
    doc = container?.ownerDocument,
    win = doc?.defaultView,
    fetchFn = win?.fetch?.bind(win),
} = {}) {
    if (answers.has(container)) return;
    const dataUrl = String(config.dataUrl || container.dataset?.gridUrl || '').trim();
    const mode = resolveGridMode({ container, config, doc });
    const rowsCameWithPage = Array.isArray(config.initialRows) && Boolean(config.initialPagination);
    const hasDeepLink = Object.keys(config.initialFilters || {}).length > 0;
    if (mode !== 'records' || rowsCameWithPage || hasDeepLink || config.autoLoad === false || isContainerInHiddenTabPanel(container)) return;

    const { filterBarEl, viewportEl } = queryGridContainerRefs(container, config, doc);
    const list = initialListQuery({ config, filterBarEl, win });
    const rows = rowsThatFit({ container, viewportEl, config, doc, win });
    const url = gridRequestUrl({ dataUrl, mode, state: list, endRow: rows, query: resolveFirstWindowQuery({ config, state: list, doc, win }) });
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const answer = fetchGridJson(url, { dataUrl, fetchFn, signal: controller?.signal }).catch(() => ({ ok: false }));
    answers.set(container, { url, rows, controller, answer, askedAt: Date.now() });
}

export function askForFirstWindows(root = document) {
    root.querySelectorAll('[data-adasi-ag-grid]').forEach((container) => askForFirstWindow(container));
}

/** Hand over the early answer; it is good for one use. */
export function takeFirstWindow(container) {
    const early = answers.get(container);
    answers.delete(container);
    if (early && Date.now() - early.askedAt > MAX_AGE_MS) {
        early.controller?.abort();
        return null;
    }
    return early ?? null;
}
