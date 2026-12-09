/**
 * Pure immutable state helpers, per-user localStorage cache, and column-state
 * adapters for ADASI AG Grid Personalization & Saved Views.
 *
 * Reuses the proven immutable column state machine from `../export-column-designer.js`
 * (`createColumnState`, `transitionColumns`, `serializeColumns`).
 *
 * Strictly zero DOM mutations, zero `innerHTML`, zero raw hex colors.
 */

import {
    createColumnState,
    serializeColumns,
    transitionColumns,
} from '../export-column-designer.js';
import {
    MMT_DEFAULT_SPLIT_RATIO,
    clampMmtSplitRatio,
} from '../splitter.js';
import { MAX_SORT_COLUMNS } from './adasi-ag-qbe.js';

export const GRID_VIEW_CACHE_PREFIX = 'adasi:grid-view:';
export const MAX_PINNED_LEFT = 2;
export const MIN_COLUMN_WIDTH = 48;
export const MAX_COLUMN_WIDTH = 1200;
export const ALLOWED_PAGE_LENGTHS = Object.freeze([10, 25, 50, 100]);

const VALID_COL_KEY_RE = /^[a-z][a-z0-9_]{0,63}$/;
const VALID_TABLE_KEY_RE = /^[a-z0-9._-]{1,80}$/i;

export function resolveGridUserContext(
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
) {
    const metaUserId = doc?.querySelector?.('meta[name="user-id"]')?.getAttribute?.('content') || '';
    const sessionUserId = win?.AdasiSession?.userId ?? '';
    const rawUserId = String(metaUserId || sessionUserId || '').trim();
    const userId = /^\d+$/.test(rawUserId) ? rawUserId : '';

    const metaScope = doc?.querySelector?.('meta[name="portal-scope"]')?.getAttribute?.('content') || '';
    const rawScope = String(metaScope || 'import').trim().toLowerCase();
    const portalScope = /^[a-z0-9_-]{1,24}$/.test(rawScope) ? rawScope : 'import';

    return { userId, portalScope };
}

export function buildGridViewCacheKey({ userId, portalScope = 'import', tableKey } = {}) {
    const cleanUser = String(userId ?? '').trim();
    const cleanTable = String(tableKey ?? '').trim();
    const cleanScope = String(portalScope || 'import').trim().toLowerCase();

    if (!/^\d+$/.test(cleanUser) || !VALID_TABLE_KEY_RE.test(cleanTable)) {
        return null;
    }

    const safeScope = /^[a-z0-9_-]{1,24}$/.test(cleanScope) ? cleanScope : 'import';
    return `${GRID_VIEW_CACHE_PREFIX}${cleanUser}:${safeScope}:${cleanTable}`;
}

export function readCachedGridView(cacheKey, storage = typeof localStorage !== 'undefined' ? localStorage : null) {
    if (!cacheKey || !storage) return null;
    try {
        const raw = storage.getItem(cacheKey);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return null;
        if (parsed.state !== null && parsed.state !== undefined && (typeof parsed.state !== 'object' || Array.isArray(parsed.state))) {
            return null;
        }
        return {
            activeViewId: typeof parsed.activeViewId === 'string' && parsed.activeViewId.trim() !== '' ? parsed.activeViewId : null,
            dirty: Boolean(parsed.dirty),
            updatedAt: typeof parsed.updatedAt === 'string' ? parsed.updatedAt : null,
            state: parsed.state && typeof parsed.state === 'object' ? parsed.state : null,
        };
    } catch {
        return null;
    }
}

export function writeCachedGridView(cacheKey, payload, storage = typeof localStorage !== 'undefined' ? localStorage : null) {
    if (!cacheKey || !storage || !payload || typeof payload !== 'object') return false;
    try {
        const record = {
            activeViewId: typeof payload.activeViewId === 'string' && payload.activeViewId.trim() !== '' ? payload.activeViewId : null,
            dirty: Boolean(payload.dirty),
            updatedAt: typeof payload.updatedAt === 'string' ? payload.updatedAt : new Date().toISOString(),
            state: payload.state && typeof payload.state === 'object' ? payload.state : {},
        };
        storage.setItem(cacheKey, JSON.stringify(record));
        return true;
    } catch {
        return false;
    }
}

export function clearCachedGridView(cacheKey, storage = typeof localStorage !== 'undefined' ? localStorage : null) {
    if (!cacheKey || !storage) return;
    try {
        storage.removeItem(cacheKey);
    } catch {
        // Ignore restricted storage contexts.
    }
}

/**
 * Adapt declarative `<x-ui.ag-grid :columns="...">` into the catalog structure
 * accepted by `createColumnState` from `export-column-designer.js` plus pinning metadata.
 */
export function buildPersonalizeCatalog(columns = []) {
    const catalog = [];
    const metaMap = new Map();
    const seen = new Set();

    for (const col of columns) {
        if (!col || typeof col !== 'object') continue;
        const key = String(col.colId || col.field || '').trim();
        if (!key || !VALID_COL_KEY_RE.test(key) || seen.has(key)) continue;
        seen.add(key);

        const isActions = col.type === 'actions' || key === 'actions';
        const lockedLeft = col.lockPinned === true && col.pinned === 'left';
        const lockedRight = (col.lockPinned === true && col.pinned === 'right') || isActions;
        const required = Boolean(col.required || col.lockVisible || lockedLeft || lockedRight);
        const initialVisible = required ? true : col.hide !== true;
        const label = String(col.headerName || key).trim() || key;

        catalog.push({
            key,
            label,
            default: initialVisible,
            required,
        });

        metaMap.set(key, Object.freeze({
            key,
            label,
            required,
            defaultVisible: initialVisible,
            lockedLeft,
            lockedRight,
            defaultPinned: col.pinned === 'left' ? 'left' : (col.pinned === 'right' || isActions ? 'right' : null),
            defaultWidth: Number.isFinite(Number(col.width)) ? Math.round(Number(col.width)) : null,
        }));
    }

    return { catalog, metaMap };
}

function normalizePinnedLeft(rawPinned, visibleKeys, metaMap) {
    const visibleSet = new Set(visibleKeys);
    const result = [];

    for (const [key, meta] of metaMap.entries()) {
        if (meta.lockedLeft && visibleSet.has(key) && !result.includes(key)) {
            result.push(key);
        }
    }

    for (const key of Array.isArray(rawPinned) ? rawPinned : []) {
        const meta = metaMap.get(key);
        if (!meta || meta.lockedRight || !visibleSet.has(key) || result.includes(key)) continue;
        if (result.length >= MAX_PINNED_LEFT) break;
        result.push(key);
    }

    return Object.freeze(result.slice(0, MAX_PINNED_LEFT));
}

function enforceEdgeOrder(order, metaMap) {
    const leftLocked = [];
    const middle = [];
    const rightLocked = [];

    for (const key of order) {
        const meta = metaMap.get(key);
        if (!meta) continue;
        if (meta.lockedLeft) leftLocked.push(key);
        else if (meta.lockedRight) rightLocked.push(key);
        else middle.push(key);
    }

    return [...leftLocked, ...middle, ...rightLocked];
}

export function createPersonalizeDraft(columns = [], currentColumnState = []) {
    const { catalog, metaMap } = buildPersonalizeCatalog(columns);
    if (catalog.length === 0) {
        return null;
    }

    const catalogKeySet = new Set(catalog.map((c) => c.key));
    const orderedFromGrid = [];
    const visibleFromGrid = [];
    const pinnedLeftFromGrid = [];
    const stateByKey = new Map();

    if (Array.isArray(currentColumnState)) {
        for (const item of currentColumnState) {
            const key = String(item?.colId || '').trim();
            if (!key || !catalogKeySet.has(key)) continue;
            stateByKey.set(key, item);
            if (!orderedFromGrid.includes(key)) orderedFromGrid.push(key);
            if (item.hide !== true) visibleFromGrid.push(key);
            if (item.pinned === 'left' && item.hide !== true) pinnedLeftFromGrid.push(key);
        }
    }

    let selectedVisible;
    if (stateByKey.size > 0) {
        const requiredKeys = catalog.filter((c) => c.required).map((c) => c.key);
        selectedVisible = [...new Set([...visibleFromGrid, ...requiredKeys])];
    } else {
        selectedVisible = catalog.filter((c) => c.default).map((c) => c.key);
    }

    let columnState = createColumnState(catalog, selectedVisible);

    // Preserve complete current column order (including hidden columns' positions)
    const mergedOrder = enforceEdgeOrder(
        [...orderedFromGrid, ...catalog.map((c) => c.key).filter((k) => !orderedFromGrid.includes(k))],
        metaMap,
    );

    if (mergedOrder.length === columnState.order.length) {
        columnState = Object.freeze({
            ...columnState,
            order: Object.freeze(mergedOrder),
        });
    }

    const initialPinned = stateByKey.size > 0
        ? pinnedLeftFromGrid
        : catalog.filter((c) => metaMap.get(c.key)?.defaultPinned === 'left').map((c) => c.key);

    const pinnedLeft = normalizePinnedLeft(initialPinned, columnState.visible, metaMap);

    return Object.freeze({
        columnState,
        pinnedLeft,
        metaMap,
    });
}

export function resetPersonalizeDraft(columns = []) {
    return createPersonalizeDraft(columns, []);
}

export function togglePersonalizeVisibility(draft, colKey) {
    if (!draft || !draft.metaMap.has(colKey)) return draft;
    const meta = draft.metaMap.get(colKey);
    if (meta.required) return draft;

    const isVisible = draft.columnState.visible.includes(colKey);
    const nextColState = transitionColumns(draft.columnState, {
        type: isVisible ? 'hide' : 'unhide',
        key: colKey,
    });

    if (nextColState === draft.columnState) return draft;

    const nextPinned = normalizePinnedLeft(
        isVisible ? draft.pinnedLeft.filter((k) => k !== colKey) : draft.pinnedLeft,
        nextColState.visible,
        draft.metaMap,
    );

    return Object.freeze({
        ...draft,
        columnState: nextColState,
        pinnedLeft: nextPinned,
    });
}

export function movePersonalizeColumn(draft, colKey, direction) {
    if (!draft || !draft.metaMap.has(colKey)) return draft;
    const meta = draft.metaMap.get(colKey);
    if (meta.lockedLeft || meta.lockedRight) return draft;

    const currentOrder = [...draft.columnState.order];
    const index = currentOrder.indexOf(colKey);
    if (index === -1) return draft;

    const targetIndex = direction === 'up' ? index - 1 : index + 1;
    if (targetIndex < 0 || targetIndex >= currentOrder.length) return draft;

    const targetKey = currentOrder[targetIndex];
    const targetMeta = draft.metaMap.get(targetKey);
    if (!targetMeta || targetMeta.lockedLeft || targetMeta.lockedRight) return draft;

    let nextColState = draft.columnState;
    const bothVisible = nextColState.visible.includes(colKey) && nextColState.visible.includes(targetKey);
    if (bothVisible) {
        nextColState = transitionColumns(nextColState, {
            type: 'drop',
            key: colKey,
            target: targetKey,
            side: direction === 'up' ? 'before' : 'after',
        });
    } else {
        const reordered = currentOrder.filter((k) => k !== colKey);
        reordered.splice(targetIndex, 0, colKey);
        nextColState = Object.freeze({
            ...nextColState,
            order: Object.freeze(enforceEdgeOrder(reordered, draft.metaMap)),
            revision: nextColState.revision + 1,
        });
    }

    return Object.freeze({
        ...draft,
        columnState: nextColState,
    });
}

export function reorderPersonalizeColumn(draft, sourceKey, targetKey, side = 'before') {
    if (!draft || sourceKey === targetKey) return draft;
    const sourceMeta = draft.metaMap.get(sourceKey);
    const targetMeta = draft.metaMap.get(targetKey);
    if (!sourceMeta || !targetMeta || sourceMeta.lockedLeft || sourceMeta.lockedRight || targetMeta.lockedLeft || targetMeta.lockedRight) {
        return draft;
    }

    let nextColState = draft.columnState;
    if (nextColState.visible.includes(sourceKey) && nextColState.visible.includes(targetKey)) {
        nextColState = transitionColumns(nextColState, {
            type: 'drop',
            key: sourceKey,
            target: targetKey,
            side: side === 'after' ? 'after' : 'before',
        });
    } else {
        const reordered = draft.columnState.order.filter((k) => k !== sourceKey);
        const targetIdx = reordered.indexOf(targetKey);
        if (targetIdx === -1) return draft;
        reordered.splice(targetIdx + Number(side === 'after'), 0, sourceKey);
        nextColState = Object.freeze({
            ...nextColState,
            order: Object.freeze(enforceEdgeOrder(reordered, draft.metaMap)),
            revision: nextColState.revision + 1,
        });
    }

    return Object.freeze({
        ...draft,
        columnState: nextColState,
    });
}

export function togglePersonalizePinLeft(draft, colKey) {
    if (!draft || !draft.metaMap.has(colKey)) {
        return { draft, limitReached: false };
    }
    const meta = draft.metaMap.get(colKey);
    if (meta.lockedLeft || meta.lockedRight) {
        return { draft, limitReached: false };
    }

    const isPinned = draft.pinnedLeft.includes(colKey);
    if (isPinned) {
        return {
            draft: Object.freeze({
                ...draft,
                pinnedLeft: Object.freeze(draft.pinnedLeft.filter((k) => k !== colKey)),
            }),
            limitReached: false,
        };
    }

    if (draft.pinnedLeft.length >= MAX_PINNED_LEFT) {
        return { draft, limitReached: true };
    }

    // Pinning a hidden column also unhides it so the user sees it pinned left immediately.
    let nextColState = draft.columnState;
    if (!nextColState.visible.includes(colKey)) {
        nextColState = transitionColumns(nextColState, { type: 'unhide', key: colKey });
    }

    return {
        draft: Object.freeze({
            ...draft,
            columnState: nextColState,
            pinnedLeft: normalizePinnedLeft([...draft.pinnedLeft, colKey], nextColState.visible, draft.metaMap),
        }),
        limitReached: false,
    };
}

export function draftToAgColumnState(draft, currentColumnState = []) {
    if (!draft) return [];
    const currentById = new Map();
    if (Array.isArray(currentColumnState)) {
        for (const item of currentColumnState) {
            if (item?.colId) currentById.set(item.colId, item);
        }
    }

    const visibleSet = new Set(serializeColumns(draft.columnState));
    const pinnedLeftSet = new Set(draft.pinnedLeft);
    const orderedKeys = enforceEdgeOrder(draft.columnState.order, draft.metaMap);

    const agState = [];
    // Preserve AG Grid internal selection column at the front if present
    for (const item of Array.isArray(currentColumnState) ? currentColumnState : []) {
        if (item?.colId && String(item.colId).startsWith('ag-Grid-')) {
            agState.push({ colId: item.colId, pinned: item.pinned ?? 'left', hide: Boolean(item.hide) });
        }
    }

    for (const key of orderedKeys) {
        const meta = draft.metaMap.get(key);
        const existing = currentById.get(key) || {};
        const entry = {
            colId: key,
            hide: !visibleSet.has(key),
            pinned: meta.lockedRight
                ? 'right'
                : (meta.lockedLeft || pinnedLeftSet.has(key) ? 'left' : null),
        };
        if (Number.isFinite(Number(existing.flex)) && Number(existing.flex) > 0) {
            entry.flex = Number(existing.flex);
        } else if (Number.isFinite(Number(existing.width))) {
            entry.width = Math.round(Number(existing.width));
        }
        if (existing.sort === 'asc' || existing.sort === 'desc') {
            entry.sort = existing.sort;
            entry.sortIndex = existing.sortIndex ?? null;
        }
        agState.push(entry);
    }

    return agState;
}

/**
 * Capture the live grid + MMT layout into the exact allowlisted schema accepted by
 * `App\Support\Grid\TableViewStateValidator`.
 */
export function captureGridViewState({
    columnState = [],
    columns = [],
    queryState = {},
    mmtState = null,
    userResizedCols = null,
} = {}) {
    const { catalog, metaMap } = buildPersonalizeCatalog(columns);
    const allowedSet = new Set(catalog.map((c) => c.key));
    const resizedSet = userResizedCols instanceof Set
        ? userResizedCols
        : (Array.isArray(userResizedCols) ? new Set(userResizedCols) : null);

    const columnsOrder = [];
    const columnsVisible = [];
    const columnsWidths = {};
    const pinnedLeft = [];

    if (Array.isArray(columnState) && columnState.length > 0) {
        for (const col of columnState) {
            const key = String(col?.colId || '').trim();
            if (!key || !allowedSet.has(key)) continue;
            if (!columnsOrder.includes(key)) columnsOrder.push(key);
            if (col.hide !== true && !columnsVisible.includes(key)) {
                columnsVisible.push(key);
            }
            if ((!resizedSet || resizedSet.has(key)) && Number.isFinite(Number(col.width))) {
                const rounded = Math.round(Number(col.width));
                if (rounded >= MIN_COLUMN_WIDTH && rounded <= MAX_COLUMN_WIDTH) {
                    columnsWidths[key] = rounded;
                }
            }
            const meta = metaMap.get(key);
            if (col.pinned === 'left' && col.hide !== true && !meta?.lockedRight && !pinnedLeft.includes(key)) {
                pinnedLeft.push(key);
            }
        }
    }

    for (const col of catalog) {
        if (!columnsOrder.includes(col.key)) columnsOrder.push(col.key);
        if (col.required && !columnsVisible.includes(col.key)) columnsVisible.push(col.key);
    }

    const rawPerPage = Number(queryState?.perPage);
    const pageLength = ALLOWED_PAGE_LENGTHS.includes(rawPerPage) ? rawPerPage : 25;

    const sort = Array.isArray(queryState?.sort)
        ? queryState.sort
            .filter((s) => s && typeof s.col === 'string' && (s.dir === 'asc' || s.dir === 'desc'))
            .slice(0, MAX_SORT_COLUMNS)
            .map((s) => ({ col: s.col, dir: s.dir }))
        : [];

    const qbeFilters = queryState?.filters && typeof queryState.filters === 'object' && !Array.isArray(queryState.filters)
        ? { ...queryState.filters }
        : {};

    const snapshot = {
        columns_order: columnsOrder,
        columns_visible: columnsVisible.length > 0 ? columnsVisible : catalog.filter((c) => c.default).map((c) => c.key),
        columns_widths: columnsWidths,
        pinned_left: pinnedLeft.slice(0, MAX_PINNED_LEFT),
        page_length: pageLength,
        sort,
        qbe_filters: qbeFilters,
    };

    if (mmtState && typeof mmtState === 'object') {
        snapshot.mmt_split_ratio = clampMmtSplitRatio(mmtState.ratio, MMT_DEFAULT_SPLIT_RATIO);
        snapshot.mmt_orientation = mmtState.orientation === 'horizontal' ? 'horizontal' : 'vertical';
    }

    return snapshot;
}

/**
 * Convert a saved `state` payload back into AG Grid `applyColumnState({ state, applyOrder: true })`.
 */
export function buildAgColumnStateFromViewState(viewState = {}, columns = []) {
    const { catalog, metaMap } = buildPersonalizeCatalog(columns);
    if (catalog.length === 0) return [];

    const allowedKeys = catalog.map((c) => c.key);
    const allowedSet = new Set(allowedKeys);
    const requiredKeys = catalog.filter((c) => c.required).map((c) => c.key);

    const rawOrder = Array.isArray(viewState.columns_order)
        ? viewState.columns_order.filter((k) => typeof k === 'string' && allowedSet.has(k))
        : [];
    const orderedKeys = enforceEdgeOrder(
        [...new Set([...rawOrder, ...allowedKeys])],
        metaMap,
    );

    const hasExplicitVisible = Array.isArray(viewState.columns_visible) && viewState.columns_visible.length > 0;
    const visibleSet = new Set(
        hasExplicitVisible
            ? [...viewState.columns_visible.filter((k) => allowedSet.has(k)), ...requiredKeys]
            : catalog.filter((c) => c.default).map((c) => c.key),
    );

    const rawPinnedLeft = Array.isArray(viewState.pinned_left)
        ? viewState.pinned_left
        : catalog.filter((c) => metaMap.get(c.key)?.defaultPinned === 'left').map((c) => c.key);
    const pinnedLeftSet = new Set(normalizePinnedLeft(rawPinnedLeft, [...visibleSet], metaMap));

    const widths = viewState.columns_widths && typeof viewState.columns_widths === 'object'
        ? viewState.columns_widths
        : {};

    const sortIndexMap = new Map();
    if (Array.isArray(viewState.sort)) {
        viewState.sort.slice(0, MAX_SORT_COLUMNS).forEach((entry, idx) => {
            if (entry && typeof entry.col === 'string' && (entry.dir === 'asc' || entry.dir === 'desc')) {
                sortIndexMap.set(entry.col, { sort: entry.dir, sortIndex: idx });
            }
        });
    }

    return orderedKeys.map((key) => {
        const meta = metaMap.get(key);
        const sortSpec = sortIndexMap.get(key);
        const entry = {
            colId: key,
            hide: !visibleSet.has(key),
            pinned: meta.lockedRight
                ? 'right'
                : (meta.lockedLeft || pinnedLeftSet.has(key) ? 'left' : null),
            sort: sortSpec ? sortSpec.sort : null,
            sortIndex: sortSpec ? sortSpec.sortIndex : null,
        };
        const width = Number(widths[key]);
        if (Number.isFinite(width) && width >= MIN_COLUMN_WIDTH && width <= MAX_COLUMN_WIDTH) {
            entry.width = Math.round(width);
            entry.flex = null;
        }
        return entry;
    });
}

const GRID_TO_AG_OP = Object.freeze({
    contains: 'contains',
    not_contains: 'notContains',
    eq: 'equals',
    neq: 'notEqual',
    starts: 'startsWith',
    ends: 'endsWith',
    gt: 'greaterThan',
    gte: 'greaterThanOrEqual',
    lt: 'lessThan',
    lte: 'lessThanOrEqual',
    between: 'inRange',
    empty: 'blank',
    not_empty: 'notBlank',
});

/**
 * Convert persisted `qbe_filters` (PR-03 protocol) into AG Grid `api.setFilterModel()` format.
 */
export function gridFiltersToAgFilterModel(qbeFilters = {}, columnMetaMap = {}) {
    if (!qbeFilters || typeof qbeFilters !== 'object' || Array.isArray(qbeFilters)) return {};

    const model = {};
    for (const [colKey, criterion] of Object.entries(qbeFilters)) {
        if (!criterion || typeof criterion !== 'object') continue;
        const meta = columnMetaMap[colKey] || {};
        const op = String(criterion.op || '').trim();
        const isNumber = meta.filter === 'number' || meta.type === 'number' || meta.type === 'money';
        const isDate = meta.filter === 'date' || meta.type === 'date' || meta.type === 'datetime';

        if (op === 'in') {
            const vals = Array.isArray(criterion.values) ? criterion.values.filter((v) => v !== null && v !== undefined && String(v).trim() !== '') : [];
            if (vals.length === 1) {
                const single = vals[0];
                if (isDate) {
                    model[colKey] = { filterType: 'date', type: 'equals', dateFrom: `${single} 00:00:00` };
                } else if (isNumber && Number.isFinite(Number(single))) {
                    model[colKey] = { filterType: 'number', type: 'equals', filter: Number(single) };
                } else {
                    model[colKey] = { filterType: 'text', type: 'equals', filter: String(single) };
                }
            } else if (vals.length > 1) {
                model[colKey] = { filterType: 'text', type: 'in', values: vals.map((v) => String(v)) };
            }
            continue;
        }

        const agType = GRID_TO_AG_OP[op];
        if (!agType) continue;

        if (isDate) {
            const entry = { filterType: 'date', type: agType };
            if (op === 'between') {
                if (criterion.val) entry.dateFrom = `${criterion.val} 00:00:00`;
                if (criterion.val_to) entry.dateTo = `${criterion.val_to} 00:00:00`;
            } else if (op !== 'empty' && op !== 'not_empty' && criterion.val) {
                entry.dateFrom = `${criterion.val} 00:00:00`;
            }
            model[colKey] = entry;
            continue;
        }

        if (isNumber) {
            const entry = { filterType: 'number', type: agType };
            if (op === 'between') {
                if (criterion.val !== null && criterion.val !== undefined) entry.filter = Number(criterion.val);
                if (criterion.val_to !== null && criterion.val_to !== undefined) entry.filterTo = Number(criterion.val_to);
            } else if (op !== 'empty' && op !== 'not_empty' && criterion.val !== null && criterion.val !== undefined) {
                entry.filter = Number(criterion.val);
            }
            model[colKey] = entry;
            continue;
        }

        const entry = { filterType: 'text', type: agType };
        if (op !== 'empty' && op !== 'not_empty' && criterion.val !== null && criterion.val !== undefined) {
            entry.filter = String(criterion.val);
        }
        model[colKey] = entry;
    }

    return model;
}

/**
 * Resolve which view state should be applied on initial boot (SSR default view vs per-user local cache).
 */
export function resolveInitialViewResolution({ initialView = null, savedViews = [], cached = null } = {}) {
    const viewById = new Map();
    if (Array.isArray(savedViews)) {
        for (const v of savedViews) {
            if (v && typeof v.id === 'string') viewById.set(v.id, v);
        }
    }

    const ssrUpdated = initialView?.updated_at ? Date.parse(initialView.updated_at) : 0;
    const cacheUpdated = cached?.updatedAt ? Date.parse(cached.updatedAt) : 0;

    if (cached && cached.state && Object.keys(cached.state).length > 0) {
        if (cached.activeViewId && viewById.has(cached.activeViewId)) {
            const matched = viewById.get(cached.activeViewId);
            const matchedUpdated = matched?.updated_at ? Date.parse(matched.updated_at) : 0;
            if (!cached.dirty && matchedUpdated >= cacheUpdated) {
                return { activeViewId: matched.id, state: matched.state || {}, source: 'server' };
            }
            return { activeViewId: matched.id, state: cached.state, source: 'cache' };
        }
        if (!initialView || cacheUpdated >= ssrUpdated) {
            return { activeViewId: null, state: cached.state, source: 'cache' };
        }
    }

    if (initialView && typeof initialView === 'object' && initialView.state) {
        return {
            activeViewId: typeof initialView.id === 'string' ? initialView.id : null,
            state: initialView.state,
            source: 'ssr-default',
        };
    }

    return { activeViewId: null, state: null, source: 'none' };
}
