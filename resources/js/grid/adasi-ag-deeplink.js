/**
 * Deep-link column filters for <x-ui.ag-grid :initial-filters> (Grid-First Workspace Contract).
 *
 * A link such as a dashboard tile (`?status=waiting_qc`) arrives as a QBE criterion, so the value shows
 * in the column's filter cell instead of in a separate filter bar. It is applied after the saved view,
 * replaces that view's column filters (the link must show exactly what it promised), and is not marked
 * as a personal layout change.
 */

const OPERATORS = new Set([
    'contains', 'not_contains', 'eq', 'neq', 'starts', 'ends',
    'gt', 'gte', 'lt', 'lte', 'between', 'in', 'empty', 'not_empty',
]);

const scalar = (value) => (value === null || value === undefined ? null : String(value).trim());

/** Keeps criteria on filterable columns with a known operator; returns null when nothing survives. */
export function sanitizeInitialFilters(raw, columnMetaMap = {}) {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
    const filters = {};
    for (const [colKey, criterion] of Object.entries(raw)) {
        const meta = columnMetaMap[colKey];
        if (!meta || meta.filter === false || meta.filter === undefined) continue;
        if (!criterion || typeof criterion !== 'object') continue;
        const op = String(criterion.op || '');
        if (!OPERATORS.has(op)) continue;
        if (op === 'in') {
            const values = (Array.isArray(criterion.values) ? criterion.values : []).map(scalar).filter(Boolean);
            if (values.length > 0) filters[colKey] = { op, values };
            continue;
        }
        if (op === 'empty' || op === 'not_empty') {
            filters[colKey] = { op };
            continue;
        }
        const val = scalar(criterion.val);
        if (!val) continue;
        if (op === 'between') {
            const valTo = scalar(criterion.val_to);
            if (!valTo) continue;
            filters[colKey] = { op, val, val_to: valTo };
            continue;
        }
        filters[colKey] = { op, val };
    }
    return Object.keys(filters).length > 0 ? filters : null;
}

export async function applyInitialGridFilters({
    filters, state, getGridApi, columnMetaMap, setQbeVisible, syncQbeChips, setApplyingView,
    loadConverter = () => import('./adasi-ag-personalize-state.js'),
}) {
    if (!filters || state.destroyed) return;
    const { gridFiltersToAgFilterModel } = await loadConverter();
    if (state.destroyed) return;
    setApplyingView(true);
    try {
        state.filters = { ...filters };
        state.page = 1;
        if (!state.qbeVisible) setQbeVisible(true, { silent: true });
        const model = gridFiltersToAgFilterModel(state.filters, columnMetaMap);
        getGridApi()?.setFilterModel?.(Object.keys(model).length > 0 ? model : null);
        syncQbeChips();
    } finally {
        setApplyingView(false);
    }
}
