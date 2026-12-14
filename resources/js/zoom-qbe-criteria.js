/**
 * Pure QBE criterion normalization, operator resolution, URL serialization, and DOM control
 * helpers shared by `<x-ui.infor-search-zoom-dialog>` and `<x-ui.lookup-modal>`.
 *
 * Leaf helper module (< 300 lines). Zero `innerHTML` / `eval`.
 */

import { QBE_OPERATOR_SYMBOLS, operatorWordLabel, resolveColumnOperators } from './grid/adasi-ag-qbe.js';
import { createListFilterIcon } from './grid/adasi-ag-qbe-indicators.js';
import { formatGridIsoDate } from './grid/adasi-ag-calendar-dom.js';

const VALID_OPS = new Set(Object.keys(QBE_OPERATOR_SYMBOLS));

export function resolveZoomFilterType(col = {}) {
    const filterType = String(col?.filter_type ?? col?.filter ?? '').toLowerCase().trim();
    if (filterType === 'status' || String(col?.type || '').toLowerCase() === 'status') {
        return 'status';
    }
    if (filterType === 'select' || (Array.isArray(col?.filter_options) && col.filter_options.length > 0)) {
        return 'select';
    }
    if (
        filterType === 'date'
        || filterType === 'datetime'
        || col?.type === 'date'
        || col?.type === 'datetime'
    ) {
        return 'date';
    }
    if (filterType === 'number' || col?.type === 'number' || col?.type === 'money') {
        return 'number';
    }
    return 'text';
}

export function resolveZoomDefaultOp(col = {}) {
    const filterType = resolveZoomFilterType(col);
    if (filterType === 'number' || filterType === 'date' || filterType === 'select' || col?.exact) {
        return 'eq';
    }
    return 'contains';
}

export function resolveZoomColumnOperators(col = {}) {
    const filterType = resolveZoomFilterType(col);
    if (filterType === 'select' || filterType === 'status') {
        return [];
    }
    return resolveColumnOperators({
        filter: filterType,
        operators: Array.isArray(col?.operators) ? col.operators : undefined,
    });
}

export function normalizeZoomCriterion(rawValue, col = {}, pendingOp = null) {
    if (rawValue === null || rawValue === undefined) {
        return null;
    }

    const defaultOp = resolveZoomDefaultOp(col);
    const effectiveDefault = pendingOp && VALID_OPS.has(pendingOp) ? pendingOp : defaultOp;

    if (Array.isArray(rawValue)) {
        const values = rawValue.map((v) => String(v ?? '').trim()).filter((v) => v !== '');
        return values.length > 0 ? { op: 'in', values } : null;
    }

    if (typeof rawValue === 'object') {
        const rawOp = String(rawValue.op ?? rawValue.type ?? '').trim();
        const op = VALID_OPS.has(rawOp) ? rawOp : effectiveDefault;

        if (op === 'empty' || op === 'not_empty') {
            return { op };
        }
        if (op === 'in') {
            const values = Array.isArray(rawValue.values)
                ? rawValue.values.map((v) => String(v ?? '').trim()).filter((v) => v !== '')
                : [];
            return values.length > 0 ? { op: 'in', values } : null;
        }
        if (op === 'between') {
            const val = String(rawValue.val ?? rawValue.filter ?? rawValue.dateFrom ?? '').trim();
            const valTo = String(rawValue.val_to ?? rawValue.filterTo ?? rawValue.dateTo ?? '').trim();
            return val !== '' && valTo !== '' ? { op: 'between', val, val_to: valTo } : null;
        }
        const val = String(rawValue.val ?? rawValue.filter ?? rawValue.dateFrom ?? '').trim();
        return val !== '' ? { op, val } : null;
    }

    const scalar = String(rawValue).trim();
    if (scalar === '') {
        return null;
    }
    return { op: effectiveDefault, val: scalar };
}

export function isZoomCriterionActive(rawValue, col = {}) {
    return normalizeZoomCriterion(rawValue, col) !== null;
}

export function resolveZoomEffectiveOp(col = {}, rawValue = null, pendingOps = null) {
    const crit = normalizeZoomCriterion(rawValue, col);
    if (crit && crit.op && VALID_OPS.has(crit.op)) {
        return crit.op;
    }
    const colKey = col?.key || col?.colId || '';
    const pending = colKey && pendingOps
        ? (typeof pendingOps.get === 'function' ? pendingOps.get(colKey) : pendingOps[colKey])
        : null;
    if (pending && VALID_OPS.has(pending)) {
        return pending;
    }
    return resolveZoomDefaultOp(col);
}

export function applyLookupQbeScalar({ col, value, filters, exactCols, pendingOps } = {}) {
    if (!col?.key || !filters) return;
    exactCols?.delete?.(col.key);
    const prevCrit = normalizeZoomCriterion(filters[col.key], col);
    const scalarPrev = prevCrit && prevCrit.op !== 'empty' && prevCrit.op !== 'not_empty' && prevCrit.op !== 'between'
        ? prevCrit
        : null;
    const activeOp = resolveZoomEffectiveOp(col, scalarPrev, pendingOps);
    const nextCrit = normalizeZoomCriterion(value, col, activeOp);
    if (!nextCrit) {
        if (activeOp !== resolveZoomDefaultOp(col)) {
            pendingOps?.set?.(col.key, activeOp);
        }
        delete filters[col.key];
    } else {
        filters[col.key] = nextCrit;
    }
}

export function appendLookupFilterParam(searchParams, col, val) {
    if (val && typeof val === 'object' && !Array.isArray(val)) {
        const op = String(val.op ?? '').trim();
        if (!op) return;
        if (op === 'empty' || op === 'not_empty') {
            searchParams.set(`filters[${col}][op]`, op);
            return;
        }
        if (op === 'in' && Array.isArray(val.values)) {
            const items = val.values.map((v) => String(v ?? '').trim()).filter(Boolean);
            if (!items.length) return;
            searchParams.set(`filters[${col}][op]`, 'in');
            items.forEach((v) => searchParams.append(`filters[${col}][values][]`, v));
            return;
        }
        const cleanVal = String(val.val ?? '').trim();
        if (!cleanVal) return;
        if (op === 'between') {
            const cleanTo = String(val.val_to ?? '').trim();
            if (!cleanTo) return;
            searchParams.set(`filters[${col}][op]`, 'between');
            searchParams.set(`filters[${col}][val]`, cleanVal);
            searchParams.set(`filters[${col}][val_to]`, cleanTo);
            return;
        }
        searchParams.set(`filters[${col}][op]`, op);
        searchParams.set(`filters[${col}][val]`, cleanVal);
        return;
    }
    const clean = String(val ?? '').trim();
    if (clean !== '') searchParams.set(`filters[${col}]`, clean);
}

export function formatZoomRangeDisplay(crit, col = {}, i18n = {}) {
    if (!crit || crit.op !== 'between') return '';
    if (resolveZoomFilterType(col) === 'date') {
        const fromFmt = formatGridIsoDate(crit.val, { calendar: i18n?.calendar || {} }) || crit.val;
        const toFmt = formatGridIsoDate(crit.val_to, { calendar: i18n?.calendar || {} }) || crit.val_to;
        return `${fromFmt} – ${toFmt}`;
    }
    return `${crit.val} – ${crit.val_to}`;
}

export function syncZoomOpButtonState({
    opBtn,
    col = {},
    effectiveOp = 'contains',
    isPending = false,
    i18n = {},
} = {}) {
    if (!opBtn) return;
    const filterType = resolveZoomFilterType(col);
    const colLabel = String(col?.aria_label || col?.label || col?.key || '');
    const opWord = operatorWordLabel(effectiveOp, i18n, { filterType });
    const menuWord = i18n?.qbe?.operator_menu || 'Filter operator';

    opBtn.setAttribute('data-qbe-op-symbol', effectiveOp);
    opBtn.setAttribute('aria-label', `${colLabel}: ${opWord} (${menuWord})`);
    opBtn.title = opWord;
    opBtn.textContent = QBE_OPERATOR_SYMBOLS[effectiveOp] || '=';
    if (opBtn.classList) {
        opBtn.classList.toggle('is-pending', Boolean(isPending));
    }
}

export function buildZoomOpButton({
    col = {},
    effectiveOp = 'contains',
    isPending = false,
    i18n = {},
    doc = globalThis.document,
} = {}) {
    const btn = doc.createElement('button');
    btn.type = 'button';
    btn.className = 'ui-lookup-modal__qbe-op ui-search-zoom__op-pill ui-focus-ring';
    btn.setAttribute('data-zoom-op-btn', String(col?.key || ''));
    btn.setAttribute('aria-haspopup', 'listbox');
    btn.setAttribute('aria-expanded', 'false');
    syncZoomOpButtonState({ opBtn: btn, col, effectiveOp, isPending, i18n });
    return btn;
}

export function buildZoomActiveIcon(hostDialogEl, isActive = false, doc = globalThis.document) {
    const icon = doc.createElement('span');
    icon.className = 'ui-ag-qbe-active-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.hidden = !isActive;
    const svg = createListFilterIcon(hostDialogEl, doc);
    if (svg) icon.appendChild(svg);
    return icon;
}
