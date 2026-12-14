/**
 * Bridge between an <x-ui.ag-grid command-bar> and <x-export.advanced-modal triggers="external">.
 *
 * The grid owns the filters on screen, so Quick and Advanced export start from the grid's query state
 * (`AdasiAgGrid.get(source).getQueryState()`). Column filters reach the export only through an explicit
 * map declared by the page; anything the export cannot apply is reported, never dropped silently.
 *
 * Map format (`data-export-grid-map`, JSON):
 *   { "status": "status",                                  // eq / single-value in
 *     "po_number": { "name": "po_number", "ops": ["contains", "eq"] },
 *     "supplier": { "name": "supplier_id", "multiple": true },  // multi-value in
 *     "created_at": { "from": "start_date", "to": "end_date" }, // gte / lte / between / eq on dates
 *     "@search": "search",                                  // Find value; false = not supported
 *     "@param:tab": false }                                 // scope input: rename, or false = irrelevant
 */

const DEFAULT_SCALAR_OPS = ['eq', 'in'];

export function cssEscape(value) {
    const text = String(value ?? '');
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(text);
    return text.replace(/["\\]/g, '\\$&');
}

const isBlank = (value) => value === null || value === undefined || (Array.isArray(value) ? value.length === 0 : String(value).trim() === '');

const parseJson = (raw, fallback) => {
    if (typeof raw !== 'string' || raw.trim() === '') return fallback;
    try {
        const parsed = JSON.parse(raw);
        return parsed && typeof parsed === 'object' ? parsed : fallback;
    } catch {
        return fallback;
    }
};

/** Trigger inside the export root, or (external mode) the grid command bar item tagged with the export key. */
export function resolveExportTrigger(root, doc, attribute) {
    const inside = root?.querySelector?.(`[${attribute}]`) || null;
    if (inside || root?.dataset?.exportTriggers !== 'external') return inside;
    const key = cssEscape(root.dataset.exportKey || '');
    return doc?.querySelector?.(`[${attribute}][data-export-for="${key}"]`) || null;
}

/** A menu item inside a closed popover cannot take focus; return its invoker instead (WCAG 2.4.3). */
export function visibleFocusTarget(element, doc) {
    const popover = element?.closest?.('[popover]');
    if (!popover?.id) return element || null;
    let open = false;
    try { open = Boolean(popover.matches?.(':popover-open')); } catch { open = false; }
    if (open) return element;
    return doc?.querySelector?.(`[popovertarget="${cssEscape(popover.id)}"]`) || element;
}

function applyCriterion(values, target, criterion) {
    if (!target || !criterion || typeof criterion !== 'object') return false;
    const op = String(criterion.op || '');
    const val = isBlank(criterion.val) ? null : String(criterion.val).trim();

    if (typeof target === 'string' || (typeof target === 'object' && typeof target.name === 'string')) {
        const name = typeof target === 'string' ? target : target.name;
        const ops = Array.isArray(target.ops) ? target.ops : DEFAULT_SCALAR_OPS;
        if (!ops.includes(op)) return false;
        if (op === 'in') {
            const list = (Array.isArray(criterion.values) ? criterion.values : []).map((v) => String(v)).filter((v) => v !== '');
            if (list.length === 0) return false;
            if (list.length === 1) { values[name] = list[0]; return true; }
            if (target.multiple !== true) return false;
            values[name] = list;
            return true;
        }
        if (val === null) return false;
        values[name] = val;
        return true;
    }

    if (typeof target === 'object' && (target.from || target.to)) {
        const valTo = isBlank(criterion.val_to) ? null : String(criterion.val_to).trim();
        if (op === 'between' && val && valTo && target.from && target.to) {
            values[target.from] = val;
            values[target.to] = valTo;
            return true;
        }
        if (op === 'eq' && val && target.from && target.to) {
            values[target.from] = val;
            values[target.to] = val;
            return true;
        }
        // Export date filters are inclusive; strict gt/lt would widen the result, so they stay unmapped.
        if (op === 'gte' && val && target.from) { values[target.from] = val; return true; }
        if (op === 'lte' && val && target.to) { values[target.to] = val; return true; }
    }
    return false;
}

/**
 * Pure mapping: grid query state → export filter values plus the criteria the export cannot apply.
 * `unmapped` entries are `{ kind: 'filter' | 'search' | 'param', key }`.
 */
export function mapGridStateToExportFilters(queryState, gridMap = {}, knownFilters = null) {
    const values = {};
    const unmapped = [];
    if (!queryState || typeof queryState !== 'object') return { values, unmapped };
    const map = gridMap && typeof gridMap === 'object' ? gridMap : {};
    const known = knownFilters instanceof Set && knownFilters.size > 0 ? knownFilters : null;
    const accepts = (name) => !known || known.has(name);

    const search = String(queryState.search ?? '').trim();
    if (search !== '') {
        const searchKey = map['@search'] === false ? null : (typeof map['@search'] === 'string' ? map['@search'] : 'search');
        if (searchKey && accepts(searchKey)) values[searchKey] = search;
        else unmapped.push({ kind: 'search', key: '@search' });
    }

    Object.entries(queryState.extraParams || {}).forEach(([key, value]) => {
        if (isBlank(value)) return;
        const alias = map[`@param:${key}`];
        if (alias === false) return;
        const name = typeof alias === 'string' ? alias : key;
        if (accepts(name)) values[name] = value;
        else unmapped.push({ kind: 'param', key });
    });

    Object.entries(queryState.filters || {}).forEach(([colKey, criterion]) => {
        const staged = {};
        const applied = applyCriterion(staged, map[colKey], criterion) && Object.keys(staged).every(accepts);
        if (applied) Object.assign(values, staged);
        else unmapped.push({ kind: 'filter', key: colKey });
    });

    return { values, unmapped };
}

function gridLabels(container) {
    const labels = {};
    const raw = container?.querySelector?.('[data-adasi-grid-config]')?.textContent;
    const config = parseJson(raw, {});
    (Array.isArray(config.columns) ? config.columns : []).forEach((column) => {
        const key = String(column?.colId || column?.field || '');
        if (key) labels[key] = String(column.headerName || key);
    });
    return labels;
}

function labelFor(entry, container, columnLabels) {
    if (entry.kind === 'filter') return columnLabels[entry.key] || entry.key;
    if (entry.kind === 'search') {
        const dialog = container?.querySelector?.('[data-adasi-search-dialog]');
        const dialogLabel = dialog?.getAttribute?.('data-search-global-label');
        if (dialogLabel && dialogLabel.trim() !== '') return dialogLabel.trim();
        const input = container?.querySelector?.('[data-adasi-grid-find-input]');
        const label = input?.id ? container.querySelector?.(`label[for="${cssEscape(input.id)}"]`) : null;
        return String(label?.textContent || input?.getAttribute?.('aria-label') || 'search').trim();
    }
    const chipKey = container?.querySelector?.(`[data-adasi-grid-scope-chip="${cssEscape(entry.key)}"] .ui-filter-chip__key`);
    return String(chipKey?.textContent || entry.key).replace(/:\s*$/, '').trim();
}

/** Reads the grid named by `data-export-grid-source`; returns null when the export is not grid-bound. */
export function readGridExportState({ root, doc, win, knownFilters = null }) {
    const source = String(root?.dataset?.exportGridSource || '').trim();
    if (!source) return null;
    const controller = win?.AdasiAgGrid?.get?.(source);
    let queryState = null;
    try { queryState = controller?.getQueryState?.() || null; } catch { queryState = null; }
    if (!queryState) return null;

    const known = Array.isArray(knownFilters) ? new Set(knownFilters.map((field) => field?.name).filter(Boolean)) : null;
    const { values, unmapped } = mapGridStateToExportFilters(queryState, parseJson(root.dataset.exportGridMap, {}), known);
    const container = controller?.element || doc?.getElementById?.(source.replace(/^#/, '')) || null;
    const columnLabels = gridLabels(container);
    const unmappedLabels = [...new Set(unmapped.map((entry) => labelFor(entry, container, columnLabels)))];
    return { values, unmapped, unmappedLabels };
}
