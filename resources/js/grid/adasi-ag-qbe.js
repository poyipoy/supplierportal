/**
 * Query-By-Example (QBE) filter translation, URL query serialization,
 * accessible floating-filter labeling, and `<x-ui.filter-chips>` synchronization
 * for ADASI AG Grid Community.
 *
 * Strictly aligned with PR-03 `App\Support\Grid\GridRequest` & `GridFilterCriterion`.
 */

import { formatGridIsoDate, formatTriggerAriaLabel } from './adasi-ag-calendar-dom.js';
import {
    placeOperatorButtonBeforeInput,
    syncFloatingFilterActiveIndicator,
    syncHeaderFilterIndicators,
} from './adasi-ag-qbe-indicators.js';
export { createAdasiSelectFloatingFilterClass } from './adasi-ag-select-filter.js';
export { createAdasiStatusMultiFilterClass } from './adasi-ag-status-filter.js';

export const MAX_SORT_COLUMNS = 3;
export const MAX_FILTERS = 25;
export const MAX_SEARCH_LENGTH = 200;
export const MAX_FILTER_VALUE_LENGTH = 200;

export const AG_TO_GRID_OP = Object.freeze({
    contains: 'contains',
    notContains: 'not_contains',
    equals: 'eq',
    notEqual: 'neq',
    startsWith: 'starts',
    endsWith: 'ends',
    greaterThan: 'gt',
    greaterThanOrEqual: 'gte',
    lessThan: 'lt',
    lessThanOrEqual: 'lte',
    inRange: 'between',
    blank: 'empty',
    notBlank: 'not_empty',
    // Direct GridFilterCriterion operator pass-throughs (e.g., custom select filter)
    not_contains: 'not_contains',
    eq: 'eq',
    neq: 'neq',
    starts: 'starts',
    ends: 'ends',
    gt: 'gt',
    gte: 'gte',
    lt: 'lt',
    lte: 'lte',
    between: 'between',
    in: 'in',
    empty: 'empty',
    not_empty: 'not_empty',
});

/**
 * Operator glyph per `GridFilterCriterion` operator, modelled on the Infor LN QBE operator menu
 * (`[A]` contains, `[A` starts with, `A]` ends with, `⊘` is empty, ...). The single source for the
 * AG Grid operator menu, the floating-filter operator button, and the QBE chips.
 */
export const QBE_OPERATOR_SYMBOLS = Object.freeze({
    contains: '[A]',
    not_contains: '[×]',
    eq: '=',
    neq: '≠',
    starts: '[A',
    ends: 'A]',
    gt: '>',
    gte: '≥',
    lt: '<',
    lte: '≤',
    between: '[…]',
    in: '{ı}',
    empty: '⊘',
    not_empty: '◎',
});

/** Chip notation for the text operators: ERP wildcard syntax around the value (`*S45C*`, `PT*`). */
const QBE_WILDCARD_PATTERNS = Object.freeze({
    contains: '*:v*',
    not_contains: '!*:v*',
    starts: ':v*',
    ends: '*:v',
});

/** AG Grid localeText keys that name a filter operator (`before`/`after` are the date variants of lt/gt). */
const AG_OPERATOR_LOCALE_KEYS = Object.freeze({
    contains: 'contains',
    notContains: 'not_contains',
    equals: 'eq',
    notEqual: 'neq',
    startsWith: 'starts',
    endsWith: 'ends',
    greaterThan: 'gt',
    greaterThanOrEqual: 'gte',
    lessThan: 'lt',
    lessThanOrEqual: 'lte',
    inRange: 'between',
    blank: 'empty',
    notBlank: 'not_empty',
    before: 'lt',
    after: 'gt',
});

const GRID_OP_TO_LOCALE_KEY = Object.freeze({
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

/** First entry of each filter type's `filterOptions` in `adasi-ag-columns.js` (AG Grid's default operator). */
const DEFAULT_OP_BY_FILTER_TYPE = Object.freeze({
    text: 'contains',
    number: 'eq',
    date: 'eq',
    select: 'eq',
});

export { GRID_TO_AG_OP, gridCriterionToAgModel, gridFiltersToAgFilterModel } from './adasi-ag-filter-model.js';

const COLUMN_OPERATORS_BY_TYPE = Object.freeze({
    text: Object.freeze(['contains', 'not_contains', 'eq', 'neq', 'starts', 'ends', 'empty', 'not_empty']),
    number: Object.freeze(['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'not_empty']),
    date: Object.freeze(['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'empty', 'not_empty']),
});

export function resolveColumnOperators(colMeta = {}) {
    const filterType = resolveColumnFilterType(colMeta);
    const defaults = filterType && COLUMN_OPERATORS_BY_TYPE[filterType] ? COLUMN_OPERATORS_BY_TYPE[filterType] : [];
    if (!Array.isArray(colMeta?.operators) || colMeta.operators.length === 0 || defaults.length === 0) {
        return defaults;
    }
    const allowed = new Set(defaults);
    const restricted = colMeta.operators.filter((op) => allowed.has(op));
    return restricted.length > 0 ? restricted : defaults;
}

export function resolvePendingOperator(pendingOperators, colId) {
    if (!pendingOperators || !colId) return null;
    const raw = typeof pendingOperators.get === 'function' ? pendingOperators.get(colId) : pendingOperators[colId];
    return raw && QBE_OPERATOR_SYMBOLS[raw] ? raw : null;
}

/**
 * Resolve the QBE filter type of a declarative column (`text|number|date|select`), or null when not filterable.
 */
export function resolveColumnFilterType(col = {}) {
    if (!col || !col.filter) return null;
    if (col.filter === true) {
        if (col.type === 'number' || col.type === 'money') return 'number';
        if (col.type === 'date' || col.type === 'datetime') return 'date';
        return 'text';
    }
    return String(col.filter).toLowerCase();
}

/**
 * Return a copy of AG Grid `localeText` whose operator labels carry their symbol (`≥ Greater than or equal to`).
 */
export function withOperatorSymbols(localeText) {
    if (!localeText || typeof localeText !== 'object' || Array.isArray(localeText)) return localeText;
    const output = { ...localeText };
    for (const [agKey, gridOp] of Object.entries(AG_OPERATOR_LOCALE_KEYS)) {
        const label = output[agKey];
        const symbol = QBE_OPERATOR_SYMBOLS[gridOp];
        if (typeof label !== 'string' || !label || !symbol || label.startsWith(`${symbol} `)) continue;
        output[agKey] = `${symbol}  ${label}`;
    }
    return output;
}

export function operatorWordLabel(op, i18n = {}, { filterType = null } = {}) {
    const isDate = filterType === 'date' || filterType === 'datetime';
    let localeKey = GRID_OP_TO_LOCALE_KEY[op];
    if (isDate && op === 'lt') localeKey = 'before';
    else if (isDate && op === 'gt') localeKey = 'after';
    const fromLocale = localeKey ? i18n?.locale?.[localeKey] : null;
    const word = String(fromLocale || i18n?.qbe?.operators?.[op] || op);
    // Accept an already symbol-prefixed localeText (withOperatorSymbols) without repeating the symbol.
    const symbol = QBE_OPERATOR_SYMBOLS[op];
    return symbol && word.startsWith(`${symbol} `) ? word.slice(symbol.length).trim() : word;
}

const COL_KEY_RE = /^[A-Za-z0-9_]{1,64}$/;

function formatTemplate(template, replacements = {}) {
    let output = String(template || '');
    for (const [key, value] of Object.entries(replacements)) {
        output = output.replace(new RegExp(`:${key}\\b`, 'g'), String(value ?? ''));
    }
    return output;
}

function normalizeScalar(value) {
    if (value === null || value === undefined) return null;
    if (typeof value === 'boolean') return value ? 'true' : 'false';
    if (typeof value === 'number' && !Number.isFinite(value)) return null;
    const cleaned = String(value).replace(/\0/g, '').trim();
    if (!cleaned) return null;
    return cleaned.slice(0, MAX_FILTER_VALUE_LENGTH);
}

/**
 * Normalize AG Grid date filter strings (`YYYY-MM-DD HH:mm:ss` or ISO) to pure calendar `YYYY-MM-DD`
 * for date columns, preventing client/server timezone drift.
 */
function normalizeDateFilterValue(raw, keepTime = false) {
    const cleaned = normalizeScalar(raw);
    if (!cleaned) return null;
    if (!keepTime) {
        const match = cleaned.match(/^(\d{4}-\d{2}-\d{2})/);
        if (match) return match[1];
    } else {
        const midnightMatch = cleaned.match(/^(\d{4}-\d{2}-\d{2})(?:[ T]00:00:00(?:\.0+)?)?$/);
        if (midnightMatch) return midnightMatch[1];
    }
    return cleaned;
}

function mapSingleCondition(condition, colMeta = {}) {
    if (!condition || typeof condition !== 'object') return null;

    const rawType = String(condition.type || condition.op || '').trim();
    const op = AG_TO_GRID_OP[rawType] || null;
    if (!op) return null;

    if (op === 'empty' || op === 'not_empty') {
        return { op };
    }

    if (op === 'in') {
        const rawList = Array.isArray(condition.values)
            ? condition.values
            : (Array.isArray(condition.val) ? condition.val : [condition.val ?? condition.filter]);
        const values = [];
        const seen = new Set();
        for (const entry of rawList) {
            const norm = normalizeScalar(entry);
            if (!norm || seen.has(norm)) continue;
            seen.add(norm);
            values.push(norm);
            if (values.length >= 50) break;
        }
        return values.length > 0 ? { op: 'in', values } : null;
    }

    const isDate = condition.filterType === 'date' || colMeta.filter === 'date' || colMeta.type === 'date';
    const keepTime = colMeta.type === 'datetime';

    if (op === 'between') {
        const rawFrom = isDate ? (condition.dateFrom ?? condition.val ?? condition.filter) : (condition.filter ?? condition.val);
        const rawTo = isDate ? (condition.dateTo ?? condition.val_to ?? condition.filterTo) : (condition.filterTo ?? condition.val_to);
        const val = isDate ? normalizeDateFilterValue(rawFrom, keepTime) : normalizeScalar(rawFrom);
        const valTo = isDate ? normalizeDateFilterValue(rawTo, keepTime) : normalizeScalar(rawTo);
        if (val === null && valTo === null) return null;
        return { op: 'between', val, val_to: valTo };
    }

    const rawVal = isDate
        ? (condition.dateFrom ?? condition.val ?? condition.filter)
        : (condition.filter ?? condition.val);
    const val = isDate ? normalizeDateFilterValue(rawVal, keepTime) : normalizeScalar(rawVal);
    if (val === null) return null;

    return { op, val };
}

/**
 * Translate AG Grid `api.getFilterModel()` into PR-03 `GridRequest` `filters` map.
 */
export function mapAgFilterModelToGridFilters(agFilterModel, columnMetaMap = {}) {
    if (!agFilterModel || typeof agFilterModel !== 'object') {
        return {};
    }

    const result = {};
    let count = 0;

    for (const [colKey, rawModel] of Object.entries(agFilterModel)) {
        if (count >= MAX_FILTERS) break;
        if (!COL_KEY_RE.test(colKey) || !rawModel || typeof rawModel !== 'object') {
            continue;
        }

        const primary = Array.isArray(rawModel.conditions) && rawModel.conditions.length > 0
            ? rawModel.conditions[0]
            : (rawModel.condition1 || rawModel);

        const mapped = mapSingleCondition(primary, columnMetaMap[colKey] || {});
        if (!mapped) continue;

        result[colKey] = mapped;
        count += 1;
    }

    return result;
}

/**
 * Extract active multi-column sort entries from AG Grid column state (max 3).
 */
export function mapColumnStateToGridSort(columnState) {
    if (!Array.isArray(columnState)) return [];

    return columnState
        .filter((col) => col && COL_KEY_RE.test(String(col.colId || '')) && (col.sort === 'asc' || col.sort === 'desc'))
        .sort((a, b) => (a.sortIndex ?? 99) - (b.sortIndex ?? 99))
        .slice(0, MAX_SORT_COLUMNS)
        .map((col) => ({
            col: String(col.colId),
            dir: col.sort,
        }));
}

/**
 * Serialize complete ADASI Grid query parameters into URLSearchParams compatible with
 * `App\Support\Grid\GridRequest::fromHttpRequest()`.
 */
export function serializeGridQueryParams({
    mode = 'paginated',
    page = 1,
    perPage = 25,
    startRow = 0,
    endRow = 25,
    sort = [],
    filters = {},
    search = '',
    extraParams = {},
} = {}) {
    const params = new URLSearchParams();

    // Extra domain filters from linked <x-ui.filter-bar> (never override reserved grid params)
    const reserved = new Set(['mode', 'page', 'per_page', 'start_row', 'end_row', 'search', 'sort', 'filters']);
    if (extraParams && typeof extraParams === 'object') {
        for (const [key, value] of Object.entries(extraParams)) {
            if (!key || reserved.has(key) || key.startsWith('sort[') || key.startsWith('filters[')) {
                continue;
            }
            if (Array.isArray(value)) {
                for (const item of value) {
                    const norm = normalizeScalar(item);
                    if (norm !== null) params.append(`${key}[]`, norm);
                }
            } else {
                const norm = normalizeScalar(value);
                if (norm !== null) params.set(key, norm);
            }
        }
    }

    const normalizedMode = mode === 'infinite' ? 'infinite' : 'paginated';
    params.set('mode', normalizedMode);
    params.set('per_page', String(Math.min(100, Math.max(10, Number(perPage) || 25))));

    if (normalizedMode === 'infinite') {
        const start = Math.max(0, Math.floor(Number(startRow) || 0));
        const end = Math.max(start + 1, Math.min(start + 100, Math.floor(Number(endRow) || (start + 25))));
        params.set('start_row', String(start));
        params.set('end_row', String(end));
    } else {
        params.set('page', String(Math.max(1, Math.floor(Number(page) || 1))));
    }

    const cleanSearch = String(search || '').replace(/\0/g, '').trim().slice(0, MAX_SEARCH_LENGTH);
    if (cleanSearch) {
        params.set('search', cleanSearch);
    }

    if (Array.isArray(sort)) {
        sort.slice(0, MAX_SORT_COLUMNS).forEach((entry, index) => {
            if (!entry || !COL_KEY_RE.test(String(entry.col || ''))) return;
            const dir = entry.dir === 'desc' ? 'desc' : (entry.dir === 'asc' ? 'asc' : null);
            if (!dir) return;
            params.set(`sort[${index}][col]`, entry.col);
            params.set(`sort[${index}][dir]`, dir);
        });
    }

    if (filters && typeof filters === 'object') {
        let count = 0;
        for (const [col, criterion] of Object.entries(filters)) {
            if (count >= MAX_FILTERS) break;
            if (!COL_KEY_RE.test(col) || !criterion || typeof criterion !== 'object') continue;
            const op = AG_TO_GRID_OP[criterion.op];
            if (!op) continue;

            params.set(`filters[${col}][op]`, op);
            if (op === 'in' && Array.isArray(criterion.values)) {
                criterion.values.forEach((v) => {
                    const norm = normalizeScalar(v);
                    if (norm !== null) params.append(`filters[${col}][values][]`, norm);
                });
            } else if (op === 'between') {
                if (criterion.val !== null && criterion.val !== undefined) {
                    params.set(`filters[${col}][val]`, String(criterion.val));
                }
                if (criterion.val_to !== null && criterion.val_to !== undefined) {
                    params.set(`filters[${col}][val_to]`, String(criterion.val_to));
                }
            } else if (op !== 'empty' && op !== 'not_empty') {
                if (criterion.val !== null && criterion.val !== undefined) {
                    params.set(`filters[${col}][val]`, String(criterion.val));
                }
            }
            count += 1;
        }
    }

    return params;
}

/**
 * Ensure every AG Grid floating filter input carries a descriptive `aria-label` tied to its column
 * header name (never placeholder-only — WCAG 1.3.1 / 3.3.2 / 4.1.2).
 */
export function ensureFloatingFilterLabels(gridRootEl, columnLabels = {}, template = 'Filter :column', {
    activeFilters = {},
    pendingOperators = null,
    columnMetaMap = null,
    i18n = {},
    hostEl = null,
    qbeVisible = true,
} = {}) {
    if (!gridRootEl || typeof gridRootEl.querySelectorAll !== 'function') return;

    const floatingCells = gridRootEl.querySelectorAll('.ag-header-row-filter .ag-header-cell, .ag-header-row-column-filter .ag-header-cell');
    floatingCells.forEach((cell) => {
        const colId = cell.getAttribute('col-id') || '';
        const colName = columnLabels[colId] || colId;
        if (!colName) return;

        // Operator symbol on the floating-filter (operator menu) button: applied operator, pending
        // operator selected before typing, or the column's default operator.
        let op = null;
        let isColActive = Boolean(colId && Object.prototype.hasOwnProperty.call(activeFilters || {}, colId));
        const colFilterType = columnMetaMap ? resolveColumnFilterType(columnMetaMap[colId]) : null;
        if (columnMetaMap) {
            placeOperatorButtonBeforeInput(cell, cell.ownerDocument || null);
            const colOps = columnMetaMap[colId] ? resolveColumnOperators(columnMetaMap[colId]) : [];
            const activeOp = activeFilters?.[colId]?.op;
            const pendingOp = resolvePendingOperator(pendingOperators, colId);
            const fallbackOp = colOps[0] || (colFilterType ? DEFAULT_OP_BY_FILTER_TYPE[colFilterType] || null : null);
            op = QBE_OPERATOR_SYMBOLS[activeOp] ? activeOp : (pendingOp || fallbackOp);
            const button = cell.querySelector('.ag-floating-filter-button-button');
            if (button) {
                if (button.classList?.contains?.('ag-filter-active')) isColActive = true;
                if (!button.hasAttribute('data-qbe-base-label')) {
                    button.setAttribute('data-qbe-base-label', button.getAttribute('aria-label') || '');
                }
                const baseButtonLabel = button.getAttribute('data-qbe-base-label')
                    || i18n?.locale?.ariaFilterMenuOpen
                    || 'Open Filter Menu';
                if (op) {
                    const opWord = operatorWordLabel(op, i18n, { filterType: colFilterType });
                    button.setAttribute('data-qbe-op', op);
                    button.setAttribute('data-qbe-op-symbol', QBE_OPERATOR_SYMBOLS[op]);
                    button.setAttribute('aria-label', `${opWord}. ${baseButtonLabel}`);
                    button.setAttribute('title', opWord);
                } else {
                    button.removeAttribute('data-qbe-op');
                    button.removeAttribute('data-qbe-op-symbol');
                    button.removeAttribute('title');
                    button.setAttribute('aria-label', baseButtonLabel);
                }
            }
            syncFloatingFilterActiveIndicator(cell, {
                isActive: isColActive,
                hostEl,
                doc: cell.ownerDocument || null,
            });
        }

        const activeCriterion = activeFilters?.[colId] || null;
        const baseLabel = formatTemplate(template, { column: colName });
        const label = op ? `${baseLabel}, ${operatorWordLabel(op, i18n, { filterType: colFilterType })}` : baseLabel;
        const controls = cell.querySelectorAll('input:not([type="hidden"]):not(.ui-custom-select__search-input), select, .ui-ag-date-input__trigger, .ui-custom-select__trigger, .ui-ag-status-filter__trigger');
        controls.forEach((control) => {
            if (control.classList?.contains?.('ui-ag-date-input__trigger')) {
                const valueEl = control.querySelector?.('.ui-ag-date-input__value');
                const valText = valueEl?.textContent?.trim() || '';
                control.setAttribute('data-adasi-base-label', label);
                control.setAttribute('aria-label', formatTriggerAriaLabel(label, valText));
                return;
            }
            if (control.classList?.contains?.('ui-custom-select__trigger')) {
                const valueEl = control.querySelector?.('.ui-custom-select__value:not(.ui-custom-select__value--placeholder)');
                const valText = valueEl?.textContent?.trim() || '';
                control.setAttribute('aria-label', valText ? `${label}: ${valText}` : label);
                return;
            }
            if (control.classList?.contains?.('ui-ag-status-filter__trigger')) {
                const summary = control.getAttribute('data-adasi-summary') || '';
                control.setAttribute('data-adasi-base-label', label);
                control.setAttribute('aria-label', summary ? `${label}: ${summary}` : label);
                return;
            }
            if (
                control.disabled
                && activeCriterion?.op === 'between'
                && (colFilterType === 'date' || colFilterType === 'datetime')
            ) {
                const ownerDoc = control.ownerDocument || null;
                const ownerWin = ownerDoc?.defaultView || null;
                const fromFmt = formatGridIsoDate(activeCriterion.val, { doc: ownerDoc, win: ownerWin });
                const toFmt = formatGridIsoDate(activeCriterion.val_to, { doc: ownerDoc, win: ownerWin });
                if (fromFmt && toFmt) {
                    const rangeText = `${fromFmt} – ${toFmt}`;
                    if (control.value !== rangeText) control.value = rangeText;
                    control.setAttribute('title', rangeText);
                }
            }
            if (control.getAttribute?.('aria-label') !== label) {
                control.setAttribute('aria-label', label);
            }
        });
    });

    if (!qbeVisible) {
        syncHeaderFilterIndicators(gridRootEl, { qbeVisible, activeFilters, hostEl, i18n });
    }
}

function formatCriterionSummary(criterion, i18n, valueLabelMap = {}) {
    const ops = i18n?.qbe?.operators || {};
    const opLabel = ops[criterion.op] || criterion.op;
    const symbol = QBE_OPERATOR_SYMBOLS[criterion.op] || '';

    if (criterion.op === 'empty' || criterion.op === 'not_empty') {
        return `${symbol} ${opLabel}`.trim();
    }
    if (criterion.op === 'between') {
        const from = criterion.val ?? '…';
        const to = criterion.val_to ?? '…';
        return `${symbol} ${from} – ${to}`.trim();
    }
    if (criterion.op === 'in' && Array.isArray(criterion.values)) {
        const mapped = criterion.values.map((v) => valueLabelMap[v] || v);
        return `${symbol} ${mapped.join(', ')}`.trim();
    }
    const displayVal = valueLabelMap[criterion.val] || criterion.val || '';
    // Wildcard operators wrap the value itself: contains "abc" → *abc*, starts → abc*, ends → *abc.
    const wildcard = QBE_WILDCARD_PATTERNS[criterion.op];
    if (wildcard) {
        return wildcard.replace(':v', String(displayVal));
    }
    return `${symbol || opLabel} ${displayVal}`.trim();
}

/**
 * Synchronize active QBE column filters as removable chips inside `<x-ui.filter-chips>`
 * (or the grid's built-in QBE chip strip), preserving any non-QBE domain filter chips.
 */
export function syncQbeFilterChips({
    chipsHostEl,
    activeFilters = {},
    columnLabels = {},
    columnValueLabels = {},
    i18n = {},
    onRemoveFilter = () => {},
    onClearAllQbe = () => {},
    doc = typeof document !== 'undefined' ? document : null,
} = {}) {
    if (!chipsHostEl || !doc) return;

    // Remove only previously rendered QBE nodes so external filter-bar chips stay untouched.
    chipsHostEl.querySelectorAll?.('[data-ag-qbe-chip], [data-ag-qbe-clear], [data-ag-qbe-label]')?.forEach((node) => {
        node.remove();
    });

    const entries = Object.entries(activeFilters || {});
    const isDedicatedStrip = chipsHostEl.hasAttribute?.('data-adasi-grid-qbe-chips');
    const hasExternalChips = !isDedicatedStrip && Boolean(chipsHostEl.querySelector?.('.ui-filter-chip:not([data-ag-qbe-chip])'));

    if (entries.length === 0) {
        if (isDedicatedStrip || !hasExternalChips) {
            chipsHostEl.hidden = true;
            chipsHostEl.classList?.add?.('tw:hidden');
        }
        return;
    }

    chipsHostEl.hidden = false;
    chipsHostEl.classList?.remove?.('tw:hidden');

    const activeLabel = i18n?.qbe?.active_filters || chipsHostEl.dataset?.activeLabel || 'Column filters:';
    const clearLabel = i18n?.qbe?.clear_all || chipsHostEl.dataset?.clearLabel || 'Clear column filters';
    const removeTemplate = i18n?.qbe?.clear_filter || chipsHostEl.dataset?.removeTemplate || 'Remove filter :label';

    const existingClearAll = !isDedicatedStrip ? chipsHostEl.querySelector?.('.ui-filter-chips__clear:not([data-ag-qbe-clear])') : null;
    const insertNode = (node) => {
        if (existingClearAll && existingClearAll.parentNode === chipsHostEl) {
            chipsHostEl.insertBefore(node, existingClearAll);
        } else {
            chipsHostEl.appendChild(node);
        }
    };

    if (isDedicatedStrip || !chipsHostEl.querySelector?.('.ui-filter-chips__label')) {
        const labelSpan = doc.createElement('span');
        labelSpan.className = 'ui-filter-chips__label';
        labelSpan.setAttribute('data-ag-qbe-label', 'true');
        labelSpan.textContent = activeLabel;
        insertNode(labelSpan);
    }

    for (const [colKey, criterion] of entries) {
        const colLabel = columnLabels[colKey] || colKey;
        const summaryText = formatCriterionSummary(criterion, i18n, columnValueLabels[colKey] || {});

        const chip = doc.createElement('span');
        chip.className = 'ui-filter-chip';
        chip.setAttribute('data-ag-qbe-chip', colKey);
        chip.setAttribute('data-filter-chip-key', `qbe:${colKey}`);

        const keySpan = doc.createElement('span');
        keySpan.className = 'ui-filter-chip__key';
        keySpan.textContent = `${colLabel}:`;

        const valSpan = doc.createElement('span');
        valSpan.className = 'ui-filter-chip__value';
        valSpan.textContent = summaryText;

        const removeBtn = doc.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'ui-filter-chip__remove ui-focus-ring';
        // Spell the operator out for assistive tech; the symbol alone ("≥", "*a*") is not reliably voiced.
        removeBtn.setAttribute('aria-label', formatTemplate(removeTemplate, {
            label: `${colLabel}: ${operatorWordLabel(criterion.op, i18n)} (${summaryText})`,
        }));
        removeBtn.textContent = '×';
        removeBtn.addEventListener('click', () => onRemoveFilter(colKey));

        chip.appendChild(keySpan);
        chip.appendChild(valSpan);
        chip.appendChild(removeBtn);
        insertNode(chip);
    }

    if (isDedicatedStrip || !existingClearAll) {
        const clearBtn = doc.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'ui-filter-chips__clear ui-focus-ring';
        clearBtn.setAttribute('data-ag-qbe-clear', 'true');
        clearBtn.textContent = clearLabel;
        clearBtn.addEventListener('click', () => onClearAllQbe());
        chipsHostEl.appendChild(clearBtn);
    }
}

const QBE_COMMIT_INPUT_SELECTOR = '.ag-floating-filter-input input:not([type="hidden"])';

function isQbeCommitInput(target) {
    if (!target || String(target.tagName || '').toUpperCase() !== 'INPUT') return false;
    if (typeof target.closest !== 'function' || !target.closest('.ag-floating-filter-input')) return false;
    // Date pickers and the select filter commit on pick; only typed text/number filters are deferred.
    return !target.closest('.ui-ag-date-input, .ag-date-floating-filter, .ui-ag-select-filter');
}

/**
 * Commit typed text/number QBE values on blur, complementing AG Grid's Enter-to-apply (parent filter
 * `buttons: ['apply', …]`). A synthetic Enter, contained to the floating-filter input, reuses AG Grid's
 * own commit path (model type, trimming, reactive handlers). The input's
 * clear button is also committed, because AG Grid's apply mode would otherwise only clear the text.
 */
export function bindQbeCommitOnBlur({ viewportEl, listen, win = typeof window !== 'undefined' ? window : null } = {}) {
    if (!viewportEl || typeof listen !== 'function') return;
    const pending = new WeakSet();
    const KeyboardEventCtor = win?.KeyboardEvent || (typeof KeyboardEvent !== 'undefined' ? KeyboardEvent : null);

    const commit = (input) => {
        pending.delete(input);
        if (!KeyboardEventCtor || typeof input?.dispatchEvent !== 'function') return;
        // AG Grid's listener sits on the input-field wrapper, so the Enter must bubble; stop it at the
        // floating-filter boundary so header navigation and global grid shortcuts never see it.
        const enter = new KeyboardEventCtor('keydown', { key: 'Enter', code: 'Enter', bubbles: true, cancelable: true });
        const boundary = input.closest?.('.ag-floating-filter-input');
        const stopAtBoundary = (event) => {
            if (event === enter) event.stopPropagation();
        };
        boundary?.addEventListener?.('keydown', stopAtBoundary);
        try {
            input.dispatchEvent(enter);
        } finally {
            boundary?.removeEventListener?.('keydown', stopAtBoundary);
        }
    };

    listen(viewportEl, 'input', (event) => {
        if (isQbeCommitInput(event.target)) pending.add(event.target);
    });
    listen(viewportEl, 'keydown', (event) => {
        if (event.key === 'Enter' && isQbeCommitInput(event.target)) pending.delete(event.target);
    }, true);
    listen(viewportEl, 'focusout', (event) => {
        if (!pending.has(event.target)) return;
        if (event.relatedTarget?.closest?.('.ui-ag-operator-menu, .ag-floating-filter-button-button')) {
            pending.delete(event.target);
            return;
        }
        commit(event.target);
    });
    listen(viewportEl, 'click', (event) => {
        const clearBtn = event.target?.closest?.('.ag-input-field-clear-button');
        const input = clearBtn?.closest?.('.ag-floating-filter-input')?.querySelector?.(QBE_COMMIT_INPUT_SELECTOR);
        if (input && isQbeCommitInput(input)) commit(input);
    });
}

const OPERATOR_LABEL_SEPARATOR = '  ';
const OPERATOR_TEXT_SELECTOR = '.ag-list-item-text, .ag-picker-field-display';
const KNOWN_OPERATOR_SYMBOLS = new Set(Object.values(QBE_OPERATOR_SYMBOLS));

/**
 * Split a symbol-prefixed operator label (`withOperatorSymbols`) into an aria-hidden icon column
 * plus the plain word, like the Infor operator menu. Idempotent; other selects are left untouched.
 */
export function decorateOperatorLabel(el) {
    const doc = el?.ownerDocument;
    if (!doc || el.querySelector?.('.ui-ag-op-icon')) return false;
    const text = String(el.textContent || '');
    const cut = text.indexOf(OPERATOR_LABEL_SEPARATOR);
    if (cut <= 0) return false;
    const symbol = text.slice(0, cut);
    if (!KNOWN_OPERATOR_SYMBOLS.has(symbol)) return false;
    const icon = doc.createElement('span');
    icon.className = 'ui-ag-op-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = symbol;
    const label = doc.createElement('span');
    label.className = 'ui-ag-op-label';
    label.textContent = text.slice(cut + OPERATOR_LABEL_SEPARATOR.length).trim();
    el.replaceChildren(icon, label);
    return true;
}

function decorateOperatorLabelsIn(root) {
    if (!root || typeof root.querySelectorAll !== 'function') return;
    if (root.matches?.(OPERATOR_TEXT_SELECTOR)) decorateOperatorLabel(root);
    root.querySelectorAll(OPERATOR_TEXT_SELECTOR).forEach((el) => decorateOperatorLabel(el));
}

/**
 * Watch AG popups (filter menu, operator list) appended to `popupParent` and decorate their operator labels.
 * Only direct children of the popup parent are observed; each open popup gets a short-lived subtree observer
 * because AG rewrites `.ag-picker-field-display` text whenever the operator changes. Returns a cleanup function.
 */
export function bindOperatorIconDecorator({ popupParent, win } = {}) {
    const Observer = win?.MutationObserver;
    if (!popupParent || typeof Observer !== 'function') return () => {};
    const popupObservers = new Map();
    const watchPopup = (popup) => {
        if (popupObservers.has(popup)) return;
        decorateOperatorLabelsIn(popup);
        const observer = new Observer(() => decorateOperatorLabelsIn(popup));
        observer.observe(popup, { childList: true, subtree: true });
        popupObservers.set(popup, observer);
    };
    const rootObserver = new Observer((records) => {
        for (const record of records) {
            record.addedNodes?.forEach?.((node) => { if (node.classList?.contains('ag-popup')) watchPopup(node); });
            record.removedNodes?.forEach?.((node) => {
                popupObservers.get(node)?.disconnect();
                popupObservers.delete(node);
            });
        }
    });
    rootObserver.observe(popupParent, { childList: true });
    popupParent.querySelectorAll?.(':scope > .ag-popup').forEach((popup) => watchPopup(popup));
    return () => {
        rootObserver.disconnect();
        popupObservers.forEach((observer) => observer.disconnect());
        popupObservers.clear();
    };
}
