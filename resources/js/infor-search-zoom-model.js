/**
 * Pure normalization, filtering, sorting, and column-deduplication helpers for the shared
 * Infor LN Search Zoom modal (`<x-ui.infor-search-zoom-dialog>`).
 *
 * Extracted from `infor-search-zoom.js` so both modules stay concise (<800 lines) and easily testable.
 */

import { formatGridIsoDate } from './grid/adasi-ag-calendar-dom.js';
import { matchesCriterion } from './grid/adasi-ag-local-match.js';
import { normalizeZoomCriterion, resolveZoomFilterType } from './zoom-operator-menu.js';

const DEFAULT_MAX_ITEMS = 200;

export function normalizeZoomCellText(raw) {
    if (raw === null || raw === undefined) return '';
    if (Array.isArray(raw)) {
        return raw.map((entry) => normalizeZoomCellText(entry)).filter(Boolean).join(', ');
    }
    if (typeof raw === 'object') {
        const inner = raw.label ?? raw.formatted ?? raw.raw ?? raw.value ?? '';
        if (inner && typeof inner !== 'object') return normalizeZoomCellText(inner);
        return '';
    }
    const clean = String(raw).replace(/\s+/g, ' ').trim();
    if (!clean || clean === '—') return '';
    return clean;
}

export function formatZoomTitle(rawField, tpl = ':field - Zoom', fallback = 'Zoom') {
    const clean = normalizeZoomCellText(rawField);
    if (!clean) return fallback || 'Zoom';
    return String(tpl || ':field - Zoom').replace(':field', clean);
}

/**
 * Legacy-compatible helper normalizing arbitrary items into distinct `{ value, context, searchText }`
 * entries deduplicated case-insensitively on `value`.
 */
export function extractDistinctZoomItems(rows = [], {
    fieldKey = '__all__',
    resolveFieldValue = null,
    resolveContext = null,
    maxItems = DEFAULT_MAX_ITEMS,
} = {}) {
    if (!Array.isArray(rows) || rows.length === 0) return [];
    const itemsByKey = new Map();

    for (const row of rows) {
        if (row === null || row === undefined) continue;
        let rawValue = '';
        if (typeof resolveFieldValue === 'function') {
            rawValue = resolveFieldValue(row, fieldKey);
        } else if (typeof row === 'string' || typeof row === 'number') {
            rawValue = String(row);
        } else if (typeof row === 'object') {
            if (Object.prototype.hasOwnProperty.call(row, 'value')) {
                rawValue = row.value;
            } else if (fieldKey && fieldKey !== '__all__') {
                rawValue = row[fieldKey];
            }
        }

        const value = normalizeZoomCellText(rawValue);
        if (!value) continue;

        let rawContext = '';
        if (typeof resolveContext === 'function') {
            rawContext = resolveContext(row, fieldKey, value);
        } else if (row && typeof row === 'object' && Object.prototype.hasOwnProperty.call(row, 'context')) {
            rawContext = row.context;
        }
        let context = normalizeZoomCellText(rawContext);
        if (context.toLowerCase() === value.toLowerCase()) context = '';

        const dedupeKey = value.toLowerCase();
        const existing = itemsByKey.get(dedupeKey);
        if (existing) {
            if (!existing.context && context) {
                existing.context = context;
                existing.searchText = `${existing.value} ${context}`.toLowerCase();
            }
            continue;
        }

        itemsByKey.set(dedupeKey, {
            value,
            context,
            searchText: context ? `${value} ${context}`.toLowerCase() : value.toLowerCase(),
        });
        if (itemsByKey.size >= maxItems) break;
    }

    return [...itemsByKey.values()];
}

export function filterZoomItems(items = [], query = '') {
    const clean = normalizeZoomCellText(query).toLowerCase();
    if (!clean) return Array.isArray(items) ? [...items] : [];
    return (Array.isArray(items) ? items : []).filter((item) => {
        const hay = item?.searchText || `${item?.value || ''} ${item?.context || ''}`.toLowerCase();
        return hay.includes(clean);
    });
}

export function normalizeColumnDescriptors(columns = [], fallbackLabel = 'Value') {
    const valid = (Array.isArray(columns) ? columns : []).filter((col) => col && col.key);
    if (valid.length > 0) {
        return valid.map((col, idx) => ({
            key: String(col.key),
            label: String(col.label || col.key),
            type: String(col.type || 'text').toLowerCase(),
            filterable: col.filterable !== false,
            sortable: col.sortable !== false,
            filter_type: col.filter_type || 'text',
            filter_options: Array.isArray(col.filter_options) ? col.filter_options : [],
            align: col.align === 'right' ? 'right' : 'left',
            width: col.width || (idx === valid.length - 1 ? 220 : 150),
            grow: col.grow !== undefined ? Boolean(col.grow) : true,
        }));
    }
    return [
        { key: 'value', label: fallbackLabel || 'Value', type: 'text', filterable: true, sortable: true, filter_type: 'text', filter_options: [], align: 'left', width: 200, grow: true },
        { key: 'context', label: 'Context', type: 'text', filterable: true, sortable: true, filter_type: 'text', filter_options: [], align: 'left', width: 260, grow: true },
    ];
}

export function normalizeZoomPayload(rawPayload, { fieldKey = '__all__', fallbackValueLabel = 'Value' } = {}) {
    if (rawPayload && typeof rawPayload === 'object' && !Array.isArray(rawPayload) && Array.isArray(rawPayload.rows)) {
        const columns = normalizeColumnDescriptors(rawPayload.columns, fallbackValueLabel);
        const rows = rawPayload.rows
            .filter((row) => row && typeof row === 'object')
            .map((row) => {
                const cells = row.cells && typeof row.cells === 'object' ? { ...row.cells } : {};
                const rawCells = row.rawCells && typeof row.rawCells === 'object' ? { ...row.rawCells } : {};
                const cellMeta = row.cellMeta && typeof row.cellMeta === 'object' ? { ...row.cellMeta } : {};
                const fallbackCol = fieldKey && fieldKey !== '__all__' ? fieldKey : (columns[0]?.key || 'value');
                const val = normalizeZoomCellText(row.value !== undefined ? row.value : cells[fallbackCol]);
                return {
                    value: val,
                    label: String(row.label || val || ''),
                    cells,
                    rawCells,
                    cellMeta,
                };
            });
        return { columns, rows };
    }

    const list = Array.isArray(rawPayload) ? rawPayload : [];
    const columns = normalizeColumnDescriptors([], fallbackValueLabel);
    const rows = list
        .map((entry) => {
            if (typeof entry === 'string' || typeof entry === 'number') {
                const val = normalizeZoomCellText(entry);
                return val ? { value: val, label: val, cells: { value: val, context: '' }, rawCells: {}, cellMeta: {} } : null;
            }
            if (!entry || typeof entry !== 'object') return null;
            const val = normalizeZoomCellText(entry.value ?? entry[fieldKey] ?? '');
            const ctx = normalizeZoomCellText(entry.context ?? '');
            if (!val) return null;
            return { value: val, label: val, cells: { value: val, context: ctx }, rawCells: {}, cellMeta: {} };
        })
        .filter(Boolean);
    return { columns, rows };
}

function resolveBusinessTimeZone({ doc = null, win = null } = {}) {
    const raw = doc?.documentElement?.dataset?.businessTimezone
        || doc?.documentElement?.getAttribute?.('data-business-timezone')
        || win?.AdasiPreferences?.regional?.timezone
        || 'Asia/Jakarta';
    return String(raw).trim() || 'Asia/Jakarta';
}

function extractIsoCalendarDate(rawVal, { doc = null, win = null } = {}) {
    const text = String(rawVal ?? '').trim();
    if (!text) return '';
    const dateOnly = text.match(/^(\d{4}-\d{2}-\d{2})(?:$|\s)/);
    if (dateOnly && !/[Tt]|Z|[+-]\d{2}:?\d{2}$/.test(text)) {
        return dateOnly[1];
    }
    if (/^\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}/.test(text) && /(?:Z|[+-]\d{2}:?\d{2})$/i.test(text)) {
        const parsed = new Date(text);
        if (!Number.isNaN(parsed.getTime())) {
            const tz = resolveBusinessTimeZone({ doc, win });
            try {
                return new Intl.DateTimeFormat('en-CA', {
                    timeZone: tz,
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                }).format(parsed);
            } catch {
                // Fall back to ISO prefix if timezone is unrecognized in runtime Intl.
            }
        }
    }
    const isoPrefix = text.match(/^(\d{4}-\d{2}-\d{2})/);
    return isoPrefix ? isoPrefix[1] : '';
}

function buildDateNeedleVariants(needle, { doc = null, win = null } = {}) {
    const clean = String(needle ?? '').trim().toLowerCase();
    if (!clean) return [];
    const variants = new Set([clean]);
    const m = clean.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return [...variants];

    const humanPref = String(formatGridIsoDate(clean, { doc, win }) || '').trim().toLowerCase();
    if (humanPref) variants.add(humanPref);

    const [, yyyy, mm, dd] = m;
    variants.add(`${dd}/${mm}/${yyyy}`);
    const utcMidday = new Date(Date.UTC(Number(yyyy), Number(mm) - 1, Number(dd), 12, 0, 0));
    for (const locale of ['en-GB', 'id-ID']) {
        try {
            const txt = new Intl.DateTimeFormat(locale, {
                timeZone: 'UTC',
                day: '2-digit',
                month: 'short',
                year: 'numeric',
            }).format(utcMidday).trim().toLowerCase();
            if (txt) variants.add(txt);
        } catch {
            // Ignore unsupported locale in minimal environments.
        }
    }
    return [...variants];
}

function buildOptionAliasSet(values, filterOptions = []) {
    const out = new Set();
    const optMap = new Map();
    for (const opt of Array.isArray(filterOptions) ? filterOptions : []) {
        if (!opt || typeof opt !== 'object') continue;
        const val = String(opt.value ?? '').trim().toLowerCase();
        const label = String(opt.label ?? '').trim().toLowerCase();
        if (val) {
            if (!optMap.has(val)) optMap.set(val, new Set());
            optMap.get(val).add(val);
            if (label) optMap.get(val).add(label);
        }
        if (label) {
            if (!optMap.has(label)) optMap.set(label, new Set());
            optMap.get(label).add(label);
            if (val) optMap.get(label).add(val);
        }
    }
    for (const v of values) {
        out.add(v);
        const mapped = optMap.get(v);
        if (mapped) mapped.forEach((alias) => out.add(alias));
    }
    return out;
}

/**
 * Filter rows across QBE column inputs + optional All Fields search, sort, and deduplicate by
 * target field value when zooming a specific column (all rows kept when `__all__`).
 */
export function filterAndSortZoomRows(rows = [], {
    columns = [],
    fieldKey = '__all__',
    search = '',
    filters = {},
    sortCol = '',
    sortDir = 'asc',
    maxItems = DEFAULT_MAX_ITEMS,
    doc = null,
    win = null,
} = {}) {
    const colKeys = columns.map((c) => c.key);
    const colByKey = Object.fromEntries(columns.map((c) => [c.key, c]));
    const businessTimezone = resolveBusinessTimeZone({ doc, win });
    const activeFilters = Object.entries(filters || {})
        .map(([colKey, rawVal]) => {
            const colMeta = colByKey[colKey];
            const crit = normalizeZoomCriterion(rawVal, colMeta);
            if (!crit) return null;
            const fType = resolveZoomFilterType(colMeta);
            const aliasSource = crit.op === 'in'
                ? (crit.values || []).map((v) => String(v ?? '').trim().toLowerCase()).filter(Boolean)
                : (crit.val ? [String(crit.val).trim().toLowerCase()] : []);
            const aliases = (fType === 'select' || fType === 'status' || crit.op === 'in' || Array.isArray(rawVal))
                ? buildOptionAliasSet(aliasSource, colMeta?.filter_options)
                : null;
            return { colKey, crit, fType, isArray: Array.isArray(rawVal), aliases };
        })
        .filter(Boolean);
    const cleanSearch = String(search || '').trim().toLowerCase();
    const dedupeByTarget = Boolean(fieldKey && fieldKey !== '__all__');

    let matched = (Array.isArray(rows) ? rows : []).filter((row) => {
        if (!row || typeof row !== 'object') return false;
        const cells = row.cells || {};
        if (dedupeByTarget && !normalizeZoomCellText(row.value)) return false;

        for (const { colKey, crit, fType, isArray, aliases } of activeFilters) {
            const cellDisplay = normalizeZoomCellText(cells[colKey]);
            const rawCellText = normalizeZoomCellText(row.rawCells?.[colKey]);
            const cellRaw = cellDisplay.toLowerCase();
            const unformattedRaw = rawCellText.toLowerCase();
            const metaLabel = normalizeZoomCellText(row.cellMeta?.[colKey]?.label).toLowerCase();

            if (crit.op === 'empty') {
                if (cellDisplay !== '' || rawCellText !== '') return false;
                continue;
            }
            if (crit.op === 'not_empty') {
                if (cellDisplay === '' && rawCellText === '') return false;
                continue;
            }

            if (isArray || fType === 'status' || fType === 'select' || crit.op === 'in') {
                const hit = aliases.has(cellRaw) || aliases.has(unformattedRaw) || (metaLabel !== '' && aliases.has(metaLabel));
                if (crit.op === 'neq' ? hit : !hit) return false;
                continue;
            }

            if (fType === 'date') {
                const rawCalendarIso = extractIsoCalendarDate(row.rawCells?.[colKey], { doc, win })
                    || extractIsoCalendarDate(cells[colKey], { doc, win });
                if (rawCalendarIso !== '') {
                    if (!matchesCriterion(rawCalendarIso, crit, { type: 'date' }, { businessTimezone })) {
                        return false;
                    }
                    continue;
                }
                const needle = String(crit.val || '').trim().toLowerCase();
                const needleVariants = buildDateNeedleVariants(needle, { doc, win });
                const variantHit = needleVariants.some((variant) => cellRaw.includes(variant));
                if (crit.op === 'eq' ? !variantHit : (crit.op === 'neq' ? variantHit : true)) {
                    if (crit.op === 'eq' || crit.op === 'neq') return false;
                }
                if (crit.op !== 'eq' && crit.op !== 'neq') return false;
                continue;
            }

            if (fType === 'number') {
                const numericSource = rawCellText !== '' ? (row.rawCells?.[colKey] ?? rawCellText) : (cellDisplay !== '' ? cellDisplay : null);
                if (!matchesCriterion(numericSource, crit, { type: 'number' }, { businessTimezone })) {
                    return false;
                }
                continue;
            }

            const isNeg = crit.op === 'not_contains' || crit.op === 'neq';
            if (rawCellText !== '' && rawCellText !== cellDisplay) {
                const matchDisplay = matchesCriterion(cellDisplay, crit, { type: 'text' }, { businessTimezone });
                const matchRaw = matchesCriterion(rawCellText, crit, { type: 'text' }, { businessTimezone });
                if (isNeg ? !(matchDisplay && matchRaw) : !(matchDisplay || matchRaw)) {
                    return false;
                }
            } else {
                const target = cellDisplay !== '' ? cellDisplay : rawCellText;
                if (!matchesCriterion(target, crit, { type: 'text' }, { businessTimezone })) {
                    return false;
                }
            }
        }

        if (cleanSearch) {
            const hit = normalizeZoomCellText(row.value).toLowerCase().includes(cleanSearch)
                || colKeys.some((k) => normalizeZoomCellText(cells[k]).toLowerCase().includes(cleanSearch));
            if (!hit) return false;
        }
        return true;
    });

    if (sortCol && colKeys.includes(sortCol)) {
        const dirFactor = sortDir === 'desc' ? -1 : 1;
        matched = [...matched].sort((a, b) => {
            const va = String(a?.cells?.[sortCol] ?? '').trim();
            const vb = String(b?.cells?.[sortCol] ?? '').trim();
            const na = Number(va);
            const nb = Number(vb);
            if (va !== '' && vb !== '' && Number.isFinite(na) && Number.isFinite(nb)) {
                return (na - nb) * dirFactor;
            }
            return va.localeCompare(vb, undefined, { numeric: true, sensitivity: 'base' }) * dirFactor;
        });
    }

    if (dedupeByTarget) {
        const seen = new Set();
        const unique = [];
        for (const row of matched) {
            const key = normalizeZoomCellText(row.value).toLowerCase();
            if (!key || seen.has(key)) continue;
            seen.add(key);
            unique.push(row);
            if (unique.length >= maxItems) break;
        }
        return unique;
    }

    return matched.slice(0, maxItems);
}

export function buildZoomRowSignature(row, columns = []) {
    if (!row || typeof row !== 'object') return '';
    const parts = [normalizeZoomCellText(row.value).toLowerCase()];
    const cols = Array.isArray(columns) && columns.length > 0
        ? columns.map((c) => c.key)
        : Object.keys(row.cells || {}).sort();
    for (const key of cols) {
        const displayVal = normalizeZoomCellText(row.cells?.[key]).toLowerCase();
        const rawVal = normalizeZoomCellText(row.rawCells?.[key]).toLowerCase();
        parts.push(`${key}=${displayVal}|${rawVal}`);
    }
    return parts.join('\u001f');
}

export function rehydrateZoomSelectedRow(prevRow, nextRows = [], {
    rowsReplaced = false,
    columns = [],
    fieldKey = '__all__',
    hadDuplicateValue = false,
} = {}) {
    if (!prevRow || !Array.isArray(nextRows) || nextRows.length === 0) return null;
    if (!rowsReplaced) {
        return nextRows.includes(prevRow) ? prevRow : null;
    }
    const prevSig = buildZoomRowSignature(prevRow, columns);
    if (prevSig) {
        const sigMatches = nextRows.filter((r) => buildZoomRowSignature(r, columns) === prevSig);
        if (sigMatches.length === 1) return sigMatches[0];
        if (sigMatches.length > 1) return null;
    }
    const key = normalizeZoomCellText(prevRow.value).toLowerCase();
    if (!key) return null;
    if (fieldKey && fieldKey !== '__all__') {
        return nextRows.find((r) => normalizeZoomCellText(r.value).toLowerCase() === key) || null;
    }
    if (hadDuplicateValue) return null;
    const valueMatches = nextRows.filter((r) => normalizeZoomCellText(r.value).toLowerCase() === key);
    return valueMatches.length === 1 ? valueMatches[0] : null;
}

export function hasDuplicateZoomValue(rows = [], selectedRow = null) {
    const key = selectedRow ? normalizeZoomCellText(selectedRow.value).toLowerCase() : '';
    if (!key || !Array.isArray(rows) || rows.length < 2) return false;
    let count = 0;
    for (const row of rows) {
        if (normalizeZoomCellText(row?.value).toLowerCase() === key) {
            count += 1;
            if (count > 1) return true;
        }
    }
    return false;
}

export function syncZoomActiveRowDom(tbodyEl, activeIndex) {
    const rows = tbodyEl?.children;
    if (!rows || !rows.length) return;
    for (let i = 0; i < rows.length; i += 1) {
        const tr = rows[i];
        if (!tr?.classList?.contains?.('ui-lookup-modal__row')) continue;
        const isAct = i === activeIndex;
        tr.classList?.toggle?.('is-active', isAct);
        tr.tabIndex = isAct || (activeIndex < 0 && i === 0) ? 0 : -1;
    }
}

export function buildZoomStateRowEl({ doc, colSpan, message, actionLabel = '', onAction = null, isError = false }) {
    const tr = doc.createElement('tr');
    const td = doc.createElement('td');
    td.colSpan = colSpan;
    td.className = `ui-lookup-modal__state${isError ? ' tw:text-error' : ''}`;
    td.textContent = message;
    if (actionLabel && typeof onAction === 'function') {
        const wrap = doc.createElement('span');
        wrap.className = 'ui-search-zoom__state-actions';
        const btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'ui-button ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:whitespace-nowrap tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:active:bg-surface-high tw:min-h-[var(--ui-control-height-sm)] tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold';
        btn.textContent = actionLabel;
        btn.setAttribute('data-zoom-state-action', isError ? 'retry' : 'clear');
        btn.addEventListener('click', onAction);
        wrap.appendChild(btn);
        td.appendChild(wrap);
    }
    tr.appendChild(td);
    return tr;
}

export function syncZoomHeaderMetrics(refs) {
    if (!refs?.gridWrap || !refs?.theadEl) return;
    const headRowH = refs.theadEl.querySelector?.('.ui-lookup-modal__head-row')?.offsetHeight || 30;
    const totalHeadH = refs.theadEl.offsetHeight || headRowH;
    const hScrollH = refs.tableScroll ? Math.max(0, refs.tableScroll.offsetHeight - refs.tableScroll.clientHeight) : 0;
    refs.gridWrap.style?.setProperty?.('--ui-lookup-head-row-h', `${headRowH}px`);
    refs.gridWrap.style?.setProperty?.('--ui-ag-records-top', `${totalHeadH}px`);
    refs.gridWrap.style?.setProperty?.('--ui-lookup-hscroll-h', `${hScrollH}px`);
}

export function parseZoomI18n(dialogEl) {
    try {
        const raw = dialogEl?.querySelector?.('script[data-search-zoom-i18n]')?.textContent;
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

export function safeFocus(el) {
    if (!el || el.isConnected === false || typeof el.focus !== 'function') return;
    try { el.focus({ preventScroll: true }); } catch { el.focus(); }
}

export function closePopoverSafely(el) {
    try { el?.hidePopover?.(); } catch { /* ignore non-popover shim */ }
}

export function replaceChildrenCompat(el, nodes = []) {
    if (!el) return;
    if (typeof el.replaceChildren === 'function') {
        el.replaceChildren(...nodes);
        return;
    }
    el.children = [];
    nodes.forEach((n) => el.appendChild(n));
}

export function showZoomDialog(dialogEl, triggerEl, doc, win) {
    if (!dialogEl.open && doc?.body && dialogEl.parentElement && doc.body.lastElementChild !== dialogEl) {
        doc.body.appendChild(dialogEl);
    }
    const AdasiModal = win?.AdasiModal;
    if (AdasiModal?.getOrCreateInstance) {
        AdasiModal.getOrCreateInstance(dialogEl)?.show?.(triggerEl);
        return;
    }
    try { dialogEl.returnValue = ''; } catch { /* ignore read-only shim */ }
    if (typeof dialogEl.showModal === 'function' && !dialogEl.open) {
        dialogEl.showModal();
    } else {
        dialogEl.setAttribute?.('open', '');
        try { dialogEl.open = true; } catch { /* ignore */ }
    }
}

export function hideZoomDialog(dialogEl, win, reason = 'dismiss') {
    const AdasiModal = win?.AdasiModal;
    if (AdasiModal?.getOrCreateInstance) {
        AdasiModal.getOrCreateInstance(dialogEl)?.hide?.(reason);
        return;
    }
    if (typeof dialogEl.close === 'function' && dialogEl.open) {
        dialogEl.close(reason);
    } else {
        dialogEl.removeAttribute?.('open');
        try { dialogEl.open = false; } catch { /* ignore */ }
    }
    try { dialogEl.returnValue = ''; } catch { /* ignore */ }
}

export function queryZoomRefs(dialogEl) {
    const q = (sel) => dialogEl.querySelector?.(sel) || null;
    return {
        titleEl: q('[data-zoom-title]'),
        okBtn: q('[data-zoom-ok]'),
        cancelBtn: q('[data-zoom-cancel]'),
        closeBtn: q('[data-zoom-close]'),
        sortTrigger: q('[data-zoom-sort-trigger]'),
        sortMenu: q('[data-zoom-sort-menu]'),
        refreshBtn: q('[data-zoom-refresh]'),
        helpBtn: q('[data-zoom-help]'),
        toggleFilterBtn: q('[data-zoom-toggle-filter]'),
        clearFiltersBtn: q('[data-zoom-clear-filters]'),
        resetSortBtn: q('[data-zoom-reset-sort]'),
        chipsEl: q('[data-zoom-search-chips]'),
        gridWrap: q('[data-zoom-grid-wrap]'),
        cornerFilterBtn: q('[data-zoom-corner-filter]'),
        cornerDot: q('[data-zoom-corner-dot]'),
        tableScroll: q('[data-zoom-scroll]'),
        tableEl: q('[data-zoom-table]'),
        colgroupEl: q('[data-zoom-colgroup]'),
        theadEl: q('[data-zoom-thead]'),
        tbodyEl: q('[data-zoom-tbody]'),
        railEl: q('[data-zoom-rail]'),
        railButtons: [...(dialogEl.querySelectorAll?.('[data-zoom-rail] [data-lookup-rail-nav]') || [])],
        railTrack: q('[data-zoom-rail-track]'),
        railThumb: q('[data-zoom-rail-thumb]'),
        filterStatusEl: q('[data-zoom-filter-status]'),
        summaryEl: q('[data-zoom-summary]'),
        fieldTagEl: q('[data-zoom-field-tag]'),
        liveEl: q('[data-zoom-live]'),
        pickTemplate: q('template[data-search-zoom-pick-icon]'),
        checkTemplate: q('template[data-search-zoom-check-icon]'),
    };
}
