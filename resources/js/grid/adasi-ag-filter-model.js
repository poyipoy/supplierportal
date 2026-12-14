/**
 * Pure conversion between PR-03 GridFilterCriterion objects and AG Grid filter models.
 *
 * Leaf module shared by `adasi-ag-qbe.js`, `adasi-ag-personalize-state.js`, and
 * `adasi-ag-search-dialog.js` without circular dependencies.
 */

/** Exact `GridFilterCriterion` -> AG Grid SimpleFilter operator mapping. */
export const GRID_TO_AG_OP = Object.freeze({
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
    in: 'in',
    empty: 'blank',
    not_empty: 'notBlank',
});

/**
 * Convert a single PR-03 criterion (`{ op, val, val_to, values }`) into an AG Grid filter model entry.
 */
export function gridCriterionToAgModel(criterion, meta = {}) {
    if (!criterion || typeof criterion !== 'object') return null;
    const op = String(criterion.op || '').trim();
    const isNumber = meta.filter === 'number' || meta.type === 'number' || meta.type === 'money';
    const isDate = meta.filter === 'date' || meta.type === 'date' || meta.type === 'datetime';

    if (op === 'in') {
        const vals = Array.isArray(criterion.values)
            ? criterion.values.filter((v) => v !== null && v !== undefined && String(v).trim() !== '')
            : [];
        if (vals.length === 1) {
            const single = vals[0];
            if (isDate) return { filterType: 'date', type: 'equals', dateFrom: `${single} 00:00:00` };
            if (isNumber && Number.isFinite(Number(single))) return { filterType: 'number', type: 'equals', filter: Number(single) };
            return { filterType: 'text', type: 'equals', filter: String(single) };
        }
        if (vals.length > 1) return { filterType: 'text', type: 'in', values: vals.map((v) => String(v)) };
        return null;
    }

    const agType = GRID_TO_AG_OP[op];
    if (!agType) return null;

    if (isDate) {
        const entry = { filterType: 'date', type: agType };
        if (op === 'between') {
            if (criterion.val) entry.dateFrom = `${criterion.val} 00:00:00`;
            if (criterion.val_to) entry.dateTo = `${criterion.val_to} 00:00:00`;
        } else if (op !== 'empty' && op !== 'not_empty' && criterion.val) {
            entry.dateFrom = `${criterion.val} 00:00:00`;
        }
        return entry;
    }

    if (isNumber) {
        const entry = { filterType: 'number', type: agType };
        if (op === 'between') {
            if (criterion.val !== null && criterion.val !== undefined) entry.filter = Number(criterion.val);
            if (criterion.val_to !== null && criterion.val_to !== undefined) entry.filterTo = Number(criterion.val_to);
        } else if (op !== 'empty' && op !== 'not_empty' && criterion.val !== null && criterion.val !== undefined && criterion.val !== '') {
            const num = Number(criterion.val);
            if (!Number.isFinite(num)) return null;
            entry.filter = num;
        }
        return entry;
    }

    const entry = { filterType: 'text', type: agType };
    if (op !== 'empty' && op !== 'not_empty' && criterion.val !== null && criterion.val !== undefined) {
        entry.filter = String(criterion.val);
    }
    return entry;
}

/**
 * Convert a PR-03 `filters` map into AG Grid `api.setFilterModel()` format.
 */
export function gridFiltersToAgFilterModel(qbeFilters = {}, columnMetaMap = {}) {
    if (!qbeFilters || typeof qbeFilters !== 'object' || Array.isArray(qbeFilters)) return {};
    const model = {};
    for (const [colKey, criterion] of Object.entries(qbeFilters)) {
        const entry = gridCriterionToAgModel(criterion, columnMetaMap[colKey] || {});
        if (entry) model[colKey] = entry;
    }
    return model;
}
