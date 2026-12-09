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

export const LONG_TEXT_AUTO_SIZE_MAX_WIDTH = 350;
export const MAX_NON_VIRTUAL_COLUMNS = 24;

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
export function buildAutoSizeStrategy({ mode = 'paginated', columns = [] } = {}) {
    const columnLimits = buildAutoSizeColumnLimits(columns);
    return {
        type: 'fitCellContents',
        skipHeader: false,
        scaleUpToFitGridWidth: true,
        applyToUiActions: true,
        ...(columnLimits.length > 0 ? { columnLimits } : {}),
        ...(mode !== 'infinite' ? { continuous: true } : {}),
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
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    let rafId = null;

    const cancel = () => {
        if (rafId !== null && typeof win?.cancelAnimationFrame === 'function') {
            win.cancelAnimationFrame(rafId);
        }
        rafId = null;
    };

    const schedule = () => {
        if (state?.destroyed) return;
        const api = typeof getGridApi === 'function' ? getGridApi() : null;
        if (!api) return;

        const run = () => {
            rafId = null;
            if (state?.destroyed) return;
            const liveApi = typeof getGridApi === 'function' ? getGridApi() : null;
            if (!liveApi) return;
            const cols = typeof getColumns === 'function' ? getColumns() : [];
            runManualAutoSize({ api: liveApi, columns: cols, userResizedCols });
        };

        if (typeof win?.requestAnimationFrame === 'function') {
            cancel();
            rafId = win.requestAnimationFrame(run);
        } else {
            run();
        }
    };

    return { schedule, cancel };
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
    const preserved = Array.isArray(prevState)
        ? prevState.map((entry) => {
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
        }).filter(Boolean)
        : [];

    if (autoSizeStrategy) {
        api.setGridOption('autoSizeStrategy', autoSizeStrategy);
    }
    api.setGridOption('columnDefs', columnDefs);

    if (preserved.length > 0 && typeof api.applyColumnState === 'function') {
        api.applyColumnState({ state: preserved, applyOrder: true });
    }
}
