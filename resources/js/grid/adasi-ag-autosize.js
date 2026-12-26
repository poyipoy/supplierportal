/**
 * Content-driven column auto-sizing strategy and manual re-fit scheduler for ADASI AG Grid Community.
 *
 * - Default mode fits both headers and cell contents (`fitCellContents`, `skipHeader: false`).
 * - Tables narrower than the viewport distribute spare width across center unpinned columns only
 *   (`scaleUpToFitGridWidth: true`) while keeping pinned ID and `ACTION` columns compact.
 * - Long free-text / log columns are capped at 350px via `autoSizeStrategy.columnLimits`
 *   (so manual user column dragging above 350px remains unrestricted).
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { withLeadColumnsFirst } from './adasi-ag-drill.js';

export const LONG_TEXT_AUTO_SIZE_MAX_WIDTH = 350;
export const MAX_NON_VIRTUAL_COLUMNS = 24;
/** AG Grid's own start-up passes all come within a few frames of the first rows. */
const START_SETTLE_MS = 500;

const UNCONSTRAINED_CELL_TYPES = new Set([
    'actions',
    'order_qty',
    'status',
    'badge_list',
    'boolean',
    'date',
    'datetime',
    'money',
    'number',
    'link',
]);

const LONG_TEXT_FIELD_NAMES = new Set([
    'remark',
    'remarks',
    'note',
    'notes',
    'description',
    'conditions',
    'condition',
    'user_agent',
    'metadata',
    'reason',
    'reasons',
    'comment',
    'comments',
    'message',
    'messages',
    'context',
    'error_message',
]);

const LONG_TEXT_SUFFIX_RE = /(?:^|_)(?:note|notes|remark|remarks|description|conditions|metadata|user_agent|reason|comment|comments|message|context)$/;

const SPECIAL_AG_COL_IDS = new Set([
    'ag-Grid-SelectionColumn',
    'ag-Grid-AutoColumn',
]);

/**
 * Identify narrative/free-text/log columns that should clamp at `350px` during automatic fitting.
 */
export function isLongTextColumn(col) {
    if (!col || typeof col !== 'object') return false;
    if (col.maxWidth === false || col.maxWidth === 0) return false;
    if (col.longText === true) return true;

    const field = String(col.field || col.colId || '').trim().toLowerCase();
    const type = String(col.type || 'text').trim().toLowerCase();
    if (!field || UNCONSTRAINED_CELL_TYPES.has(type)) {
        return false;
    }

    return LONG_TEXT_FIELD_NAMES.has(field) || LONG_TEXT_SUFFIX_RE.test(field);
}

/**
 * Build AG Grid `SizeColumnsToContentColumnLimits` entries without locking `colDef.maxWidth`.
 */
export function buildAutoSizeColumnLimits(columns = []) {
    if (!Array.isArray(columns)) return [];

    const limits = [];
    for (const col of columns) {
        if (!col || typeof col !== 'object') continue;
        const colId = String(col.colId || col.field || '').trim();
        if (!colId) continue;

        const explicitMax = Number(col.maxWidth);
        if (Number.isFinite(explicitMax) && explicitMax > 0) {
            limits.push({ colId, maxWidth: explicitMax });
            continue;
        }

        if (isLongTextColumn(col)) {
            limits.push({ colId, maxWidth: LONG_TEXT_AUTO_SIZE_MAX_WIDTH });
        }
    }

    return limits;
}

/**
 * Build AG Grid v36 `autoSizeStrategy` config (`continuous` only on ClientSide paginated grids to avoid #328 on InfiniteRowModel).
 */
export function buildAutoSizeStrategy({ mode = 'paginated', columns = [], shouldAutoSizeColumns = null } = {}) {
    const columnLimits = buildAutoSizeColumnLimits(columns);
    return {
        type: 'fitCellContents',
        skipHeader: false,
        scaleUpToFitGridWidth: true,
        applyToUiActions: true,
        ...(columnLimits.length > 0 ? { columnLimits } : {}),
        ...(mode !== 'infinite' ? { continuous: true, ...(shouldAutoSizeColumns ? { shouldAutoSizeColumns } : {}) } : {}),
    };
}

function collectEligibleColIds(api, columns = [], userResizedCols = null) {
    const displayed = typeof api?.getAllDisplayedColumns === 'function' ? api.getAllDisplayedColumns() : null;
    if (Array.isArray(displayed) && displayed.length > 0) {
        const colIds = [];
        for (const col of displayed) {
            const colId = String(col?.getColId?.() || col?.colId || col?.field || '').trim();
            if (!colId || SPECIAL_AG_COL_IDS.has(colId)) continue;
            const kind = col?.colKind;
            if (kind === 'selection' || kind === 'row-number') continue;
            if (userResizedCols?.has?.(colId) || col?.isUserSized?.()) continue;
            colIds.push(colId);
        }
        return colIds;
    }

    const colState = typeof api?.getColumnState === 'function' ? api.getColumnState() : null;
    if (Array.isArray(colState) && colState.length > 0) {
        return colState
            .filter((entry) => entry && !entry.hide && entry.colId && !SPECIAL_AG_COL_IDS.has(entry.colId) && !userResizedCols?.has?.(entry.colId))
            .map((entry) => String(entry.colId));
    }

    return (Array.isArray(columns) ? columns : [])
        .filter((col) => col && !col.hide)
        .map((col) => String(col.colId || col.field || '').trim())
        .filter((colId) => colId && !SPECIAL_AG_COL_IDS.has(colId) && !userResizedCols?.has?.(colId));
}

/**
 * Re-size displayed non-user-resized columns immediately against current cell and header DOM contents.
 */
export function runManualAutoSize({
    api,
    columns = [],
    userResizedCols = null,
    columnLimits = null,
    scaleUpToFitGridWidth = true,
} = {}) {
    if (!api || typeof api.autoSizeColumns !== 'function') return false;

    const colIds = collectEligibleColIds(api, columns, userResizedCols);
    if (colIds.length === 0) return false;

    const resolvedLimits = Array.isArray(columnLimits) ? columnLimits : buildAutoSizeColumnLimits(columns);
    api.autoSizeColumns({
        colIds,
        skipHeader: false,
        scaleUpToFitGridWidth,
        ...(resolvedLimits.length > 0 ? { columnLimits: resolvedLimits } : {}),
    });

    return true;
}

/**
 * Schedule coalesced post-paint auto-sizing via `requestAnimationFrame`.
 */
export function createAutoSizeScheduler({
    getGridApi,
    getColumns,
    userResizedCols = null,
    state = null,
    viewportEl = null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    let rafId = null;
    let measured = [];
    let startEndsAt = Infinity;

    /** Everything a fitted width depends on, as one flat list. */
    const widthInputs = (api, rows) => [
        viewportEl?.clientWidth,
        win?.document?.fonts?.status,
        api.getGridOption('rowHeight'),
        api.getGridOption('pinnedBottomRowData')?.[0]?.cells,
        ...(api.getAllDisplayedColumns?.() || []).map((col) => [col.getColId?.(), col.getPinned?.(), col.getSort?.(), col.isFilterActive?.()].join()),
        ...rows,
    ];

    /**
     * While it starts, AG Grid measures every column again after each step: empty grid, restored columns, first
     * rows, first paint. A pass takes 20 to 40 ms and finds the same widths unless one of these has changed.
     * Later passes always run, because an edit changes a cell without replacing its row.
     */
    const isStartRepeat = (api) => {
        const rows = api?.getGridOption?.('rowData');
        if (!Array.isArray(rows) || Date.now() > startEndsAt) return false;
        const inputs = widthInputs(api, rows);
        const same = inputs.length === measured.length && inputs.every((value, i) => value === measured[i]);
        measured = inputs;
        return same;
    };

    const cancel = () => {
        if (rafId !== null && typeof win?.cancelAnimationFrame === 'function') {
            win.cancelAnimationFrame(rafId);
        }
        rafId = null;
    };

    const run = () => {
        rafId = null;
        if (state?.destroyed) return;
        const liveApi = typeof getGridApi === 'function' ? getGridApi() : null;
        if (!liveApi || isStartRepeat(liveApi)) return;
        const cols = typeof getColumns === 'function' ? getColumns() : [];
        runManualAutoSize({ api: liveApi, columns: cols, userResizedCols });
    };

    /** The first rows are in: fit the columns before the browser paints, so nobody sees them move into place. */
    const fitFirstRows = () => {
        if (startEndsAt !== Infinity) return;
        startEndsAt = Date.now() + START_SETTLE_MS;
        cancel();
        run();
        getGridApi?.()?.setGridOption?.('suppressColumnMoveAnimation', false);
    };

    /** AG Grid asks this before each pass of its own; scrolling was never a reason to fit columns here. */
    const shouldAutoSizeColumns = ({ reason, api }) => reason !== 'viewportChanged' && !isStartRepeat(api);

    const schedule = () => {
        if (state?.destroyed) return;
        const api = typeof getGridApi === 'function' ? getGridApi() : null;
        if (!api) return;

        if (typeof win?.requestAnimationFrame === 'function') {
            cancel();
            rafId = win.requestAnimationFrame(run);
        } else {
            run();
        }
    };

    return { schedule, fitFirstRows, shouldAutoSizeColumns, cancel };
}

/**
 * Strip `width` and `flex` from column-state entries that are NOT explicitly user-resized so
 * `api.applyColumnState()` preserves auto-size eligibility (`isUserSized() === false`).
 */
export function preserveUserResizedWidthsInColumnState(colState = [], userResizedCols = null) {
    if (!Array.isArray(colState)) return [];
    return colState.map((entry) => {
        if (!entry || !entry.colId) return null;
        const keepWidth = Boolean(userResizedCols?.has?.(entry.colId));
        return {
            colId: entry.colId,
            hide: entry.hide,
            pinned: entry.pinned,
            sort: entry.sort ?? null,
            sortIndex: entry.sortIndex ?? null,
            ...(keepWidth && Number.isFinite(Number(entry.width)) ? { width: Number(entry.width) } : {}),
        };
    }).filter(Boolean);
}

/**
 * Clear AG Grid's internal `isUserSized` flag on columns not locked in `userResizedCols`.
 */
export function clearUserSizedFlags(api, userResizedCols = null) {
    const displayed = api?.getAllDisplayedColumns?.();
    if (!Array.isArray(displayed)) return;
    for (const col of displayed) {
        const colId = String(col?.getColId?.() || col?.getColDef?.()?.colId || '');
        if (!colId || !userResizedCols?.has?.(colId)) {
            col?.setUserSized?.(false);
        }
    }
}

/**
 * Re-apply lead-column order/pinning while preserving ONLY `userResizedCols` widths so
 * AG Grid's `autoSizeStrategy` and manual auto-fit continue to fill available viewport width.
 */
export function reapplyLeadOrderPreservingUserWidths(api, userResizedCols = null) {
    if (!api?.getColumnState || !api?.applyColumnState) return false;
    const current = api.getColumnState();
    if (!Array.isArray(current) || current.length === 0) return false;
    api.applyColumnState(withLeadColumnsFirst({
        state: preserveUserResizedWidthsInColumnState(current, userResizedCols),
        applyOrder: true,
    }, api));
    return true;
}

/**
 * Observe `viewportEl` horizontal width changes (sidebar toggle, window resize, custom rail gutter)
 * without firing on vertical-only height changes such as QBE row toggling.
 */
export function createViewportWidthResizeObserver({
    viewportEl,
    win = typeof window !== 'undefined' ? window : null,
    state = null,
    shouldRun = null,
    onWidthChange = null,
} = {}) {
    if (!viewportEl || typeof win?.ResizeObserver !== 'function' || typeof onWidthChange !== 'function') {
        return () => {};
    }
    let lastWidth = Math.round(Number(viewportEl.clientWidth) || 0);
    const observer = new win.ResizeObserver(() => {
        if (state?.destroyed) return;
        const nextWidth = Math.round(Number(viewportEl.clientWidth) || 0);
        if (nextWidth <= 0 || nextWidth === lastWidth) return;
        lastWidth = nextWidth;
        if (typeof shouldRun === 'function' && !shouldRun()) return;
        onWidthChange(nextWidth);
    });
    observer.observe(viewportEl);
    return () => observer.disconnect();
}

/**
 * Replace grid `columnDefs` (e.g., when QBE filter visibility toggles its minWidth floor) while preserving
 * visibility, pinning, order, sort, and manually dragged column widths (`userResizedCols`).
 */
export function refreshColumnDefsPreservingUserWidths({
    api,
    columnDefs = [],
    autoSizeStrategy = null,
    userResizedCols = null,
} = {}) {
    if (!api || typeof api.setGridOption !== 'function') return;

    const prevState = typeof api.getColumnState === 'function' ? api.getColumnState() : [];
    const preserved = preserveUserResizedWidthsInColumnState(prevState, userResizedCols);

    if (autoSizeStrategy) {
        api.setGridOption('autoSizeStrategy', autoSizeStrategy);
    }
    api.setGridOption('columnDefs', columnDefs);

    if (preserved.length > 0 && typeof api.applyColumnState === 'function') {
        api.applyColumnState(withLeadColumnsFirst({ state: preserved, applyOrder: true }, api));
    }
}

const EDGE_SKIP_COL_IDS = new Set(['ag-Grid-SelectionColumn', 'ag-Grid-AutoColumn', '__drill', 'actions']);
export const EDGE_LOCKED_RESIZE_CLASS = 'ui-ag-resize--edge-locked';

function lastDataColumn(columns) {
    const list = Array.isArray(columns) ? columns : [];
    for (let i = list.length - 1; i >= 0; i -= 1) {
        const id = String(list[i]?.getColId?.() || '');
        if (id && !EDGE_SKIP_COL_IDS.has(id)) return list[i];
    }
    return null;
}

/** Width the center columns leave empty at the right edge of the viewport (0 when they overflow). */
export function computeTrailingGap(api) {
    const range = api?.getHorizontalPixelRange?.();
    const viewportWidth = range ? Number(range.right) - Number(range.left) : 0;
    const center = api?.getDisplayedCenterColumns?.() || [];
    if (!(viewportWidth > 0) || center.length === 0) return 0;
    const used = center.reduce((sum, col) => sum + (Number(col?.getActualWidth?.()) || 0), 0);
    return Math.max(0, Math.floor(viewportWidth - used));
}

/**
 * Edge-to-edge columns (Infor LN): the last data column absorbs any empty space left at the right
 * edge after autosize, user resizes, column moves or hides, and its own resize handle is removed,
 * so no column action can open a gap at either edge. The fill uses source `api`, so it is never
 * recorded as a user resize nor saved into a table view.
 */
export function bindEdgeToEdgeColumns({ api, rootEl, win = typeof window !== 'undefined' ? window : null } = {}) {
    if (!api || typeof api.addEventListener !== 'function') return () => {};
    let rafId = null;
    let filling = false;

    const lockLastResizeHandle = () => {
        rootEl?.querySelectorAll?.(`.${EDGE_LOCKED_RESIZE_CLASS}`)?.forEach?.((el) => el.classList.remove(EDGE_LOCKED_RESIZE_CLASS));
        const last = lastDataColumn(api.getAllDisplayedColumns?.());
        const colId = last?.getColId?.();
        if (!colId || !rootEl?.querySelectorAll) return;
        const escaped = typeof win?.CSS?.escape === 'function' ? win.CSS.escape(colId) : colId.replace(/["\\]/g, '\\$&');
        rootEl.querySelectorAll(`.ag-header-cell[col-id="${escaped}"] .ag-header-cell-resize`)
            .forEach((el) => el.classList.add(EDGE_LOCKED_RESIZE_CLASS));
    };

    const fillTrailingGap = () => {
        const gap = computeTrailingGap(api);
        const filler = lastDataColumn(api.getDisplayedCenterColumns?.());
        if (gap < 1 || !filler || typeof api.setColumnWidths !== 'function') return;
        filling = true;
        try {
            api.setColumnWidths([{ key: filler.getColId(), newWidth: (Number(filler.getActualWidth?.()) || 0) + gap }], true);
        } finally {
            filling = false;
        }
    };

    const run = () => {
        rafId = null;
        if (api.isDestroyed?.()) return;
        fillTrailingGap();
        lockLastResizeHandle();
    };
    const schedule = (event) => {
        if (filling || (event?.type === 'columnResized' && event?.finished === false)) return;
        if (rafId !== null) return;
        rafId = typeof win?.requestAnimationFrame === 'function' ? win.requestAnimationFrame(run) : (run(), null);
    };

    const events = ['firstDataRendered', 'displayedColumnsChanged', 'virtualColumnsChanged', 'columnResized', 'gridSizeChanged', 'rowDataUpdated'];
    events.forEach((type) => api.addEventListener(type, schedule));
    schedule();

    return () => {
        if (rafId !== null && typeof win?.cancelAnimationFrame === 'function') win.cancelAnimationFrame(rafId);
        if (!api.isDestroyed?.()) events.forEach((type) => api.removeEventListener?.(type, schedule));
    };
}
