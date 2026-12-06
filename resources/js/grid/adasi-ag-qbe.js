/**
 * Query-By-Example (QBE) filter translation, URL query serialization,
 * accessible floating-filter labeling, and `<x-ui.filter-chips>` synchronization
 * for ADASI AG Grid Community.
 *
 * Strictly aligned with PR-03 `App\Support\Grid\GridRequest` & `GridFilterCriterion`.
 */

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
export function ensureFloatingFilterLabels(gridRootEl, columnLabels = {}, template = 'Filter :column') {
    if (!gridRootEl || typeof gridRootEl.querySelectorAll !== 'function') return;

    const floatingCells = gridRootEl.querySelectorAll('.ag-header-row-filter .ag-header-cell, .ag-header-row-column-filter .ag-header-cell');
    floatingCells.forEach((cell) => {
        const colId = cell.getAttribute('col-id') || '';
        const colName = columnLabels[colId] || colId;
        if (!colName) return;

        const label = formatTemplate(template, { column: colName });
        const inputs = cell.querySelectorAll('input:not([type="hidden"]), select');
        inputs.forEach((input) => {
            input.setAttribute('aria-label', label);
        });
    });
}

function formatCriterionSummary(criterion, i18n, valueLabelMap = {}) {
    const ops = i18n?.qbe?.operators || {};
    const opLabel = ops[criterion.op] || criterion.op;

    if (criterion.op === 'empty' || criterion.op === 'not_empty') {
        return opLabel;
    }
    if (criterion.op === 'between') {
        const from = criterion.val ?? '…';
        const to = criterion.val_to ?? '…';
        return `${from} – ${to}`;
    }
    if (criterion.op === 'in' && Array.isArray(criterion.values)) {
        const mapped = criterion.values.map((v) => valueLabelMap[v] || v);
        return mapped.join(', ');
    }
    const displayVal = valueLabelMap[criterion.val] || criterion.val || '';
    if (criterion.op === 'contains' || criterion.op === 'eq') {
        return String(displayVal);
    }
    return `${opLabel} ${displayVal}`.trim();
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
        removeBtn.setAttribute('aria-label', formatTemplate(removeTemplate, { label: `${colLabel}: ${summaryText}` }));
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

/**
 * Pure DOM custom select floating filter for fixed-option columns (e.g., status).
 * Compatible with AG Grid v36 `enableFilterHandlers: true` (`FilterDisplay` + `IFloatingFilterComp`).
 */
export function createAdasiSelectFloatingFilterClass({ i18n = {}, doc = typeof document !== 'undefined' ? document : null } = {}) {
    return class AdasiSelectFloatingFilter {
        init(params) {
            const ownerDoc = doc || params.eGridDiv?.ownerDocument || document;
            const colName = params.column?.getColDef?.()?.headerName || params.column?.getColId?.() || '';
            const filterLabel = formatTemplate(i18n?.qbe?.filter_column || 'Filter :column', { column: colName });
            const allOptionLabel = i18n?.qbe?.all_option || 'All';
            const options = Array.isArray(params.filterParams?.options) ? params.filterParams.options : [];

            const wrap = ownerDoc.createElement('div');
            wrap.className = 'ui-ag-select-filter';

            const select = ownerDoc.createElement('select');
            select.className = 'ui-ag-select-filter__input ui-focus-ring';
            select.setAttribute('aria-label', filterLabel);
            select.setAttribute('data-native-select', 'true');

            const blankOpt = ownerDoc.createElement('option');
            blankOpt.value = '';
            blankOpt.textContent = allOptionLabel;
            select.appendChild(blankOpt);

            for (const opt of options) {
                const value = typeof opt === 'string' ? opt : String(opt?.value ?? '');
                const label = typeof opt === 'string' ? opt : String(opt?.label ?? value);
                if (!value) continue;
                const el = ownerDoc.createElement('option');
                el.value = value;
                el.textContent = label;
                select.appendChild(el);
            }

            this.params = params;
            this.select = select;
            this.gui = wrap;
            wrap.appendChild(select);

            this.onChange = () => {
                const nextVal = select.value;
                const nextModel = nextVal ? { filterType: 'text', type: 'equals', filter: nextVal } : null;
                if (typeof params.onModelChange === 'function') {
                    params.onModelChange(nextModel);
                } else if (typeof params.parentFilterInstance === 'function') {
                    params.parentFilterInstance((instance) => {
                        instance?.setModel?.(nextModel);
                        params.api?.onFilterChanged?.();
                    });
                }
            };
            select.addEventListener('change', this.onChange);

            this.syncFromModel(params.model);
        }

        syncFromModel(model) {
            if (!this.select) return;
            const nextVal = model && typeof model === 'object' ? String(model.filter ?? model.val ?? '') : '';
            if (this.select.value !== nextVal) {
                this.select.value = nextVal;
            }
        }

        onParentModelChanged(parentModel) {
            this.syncFromModel(parentModel);
        }

        refresh(newParams) {
            this.params = newParams;
            this.syncFromModel(newParams.model);
        }

        getGui() {
            return this.gui;
        }

        destroy() {
            if (this.select && this.onChange) {
                this.select.removeEventListener('change', this.onChange);
            }
        }
    };
}
