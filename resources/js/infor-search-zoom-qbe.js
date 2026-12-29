/**
 * QBE column controls and cell badge renderers for `<x-ui.infor-search-zoom-dialog>`.
 *
 * Mirrors `<x-ui.ag-grid>` QBE controls:
 * - `status` columns -> `AdasiStatusMultiFilter` (`[ All ^ ]` popover with Clear Filter, Select All,
 *   and `.ui-status-chip` pill options; no `=` operator badge beside it).
 * - `date` / `datetime` columns -> `[ = ]` operator badge + `AdasiAgDateInput` calendar picker.
 * - `select` columns -> `[ = ]` operator badge + `<select>` dropdown.
 * - `text` / `number` columns -> `[A]` or `[ = ]` operator badge + text input.
 * - `status` cells in `tbody` -> `.ui-status-chip` pill badges via `buildStatusChipElement`.
 *
 * Strictly pure DOM (`createElement`, `textContent`, template cloning); zero `innerHTML`/`eval`.
 */

import { formatGridIsoDate } from './grid/adasi-ag-calendar-dom.js';
import { createAdasiAgDateInputClass } from './grid/adasi-ag-date-input.js';
import { operatorWordLabel } from './grid/adasi-ag-qbe.js';
import { buildStatusChipElement, normalizeStatusTone } from './grid/adasi-ag-renderers.js';
import { createAdasiStatusMultiFilterClass } from './grid/adasi-ag-status-filter.js';
import { normalizeZoomCellText } from './infor-search-zoom-model.js';
import {
    buildZoomActiveIcon,
    buildZoomOpButton,
    formatZoomRangeDisplay,
    normalizeZoomCriterion,
    resolveZoomDefaultOp,
    resolveZoomEffectiveOp,
    resolveZoomFilterType,
    syncZoomOpButtonState,
} from './zoom-operator-menu.js';

const ZOOM_STATUS_TONE_FALLBACKS = Object.freeze({
    active: 'success',
    inactive: 'neutral',
    completed: 'success',
    approved: 'success',
    verified: 'success',
    finalized: 'success',
    available: 'success',
    arrived: 'success',
    done: 'success',
    paid: 'success',
    ready_to_pay: 'success',
    result_published: 'success',
    waiting_qc: 'warning',
    pending: 'warning',
    pending_approval: 'warning',
    pending_ga: 'warning',
    processing: 'warning',
    reserved: 'warning',
    bidding: 'warning',
    revision: 'warning',
    revision_requested: 'warning',
    need_revision: 'warning',
    correction_required: 'warning',
    submitted: 'info',
    issued: 'info',
    in_process: 'info',
    invoiced: 'info',
    processed: 'info',
    under_verification: 'info',
    awaiting_payment: 'info',
    draft: 'neutral',
    cancelled: 'neutral',
    canceled: 'neutral',
    deleted: 'neutral',
    unselected: 'neutral',
    claim_needed: 'error',
    overdue: 'error',
    rejected: 'error',
    unverified: 'error',
    failed: 'error',
    steel: 'neutral',
    aluminium: 'info',
    daido: 'info',
    non_daido: 'neutral',
    barang: 'info',
    goods: 'info',
    jasa: 'info',
    services: 'info',
    pkp: 'success',
    non_pkp: 'neutral',
    1: 'success',
    0: 'neutral',
});

const STATUS_OPTION_LABELS = Object.freeze({
    draft: 'Draft',
    submitted: 'Submitted',
    rejected: 'Rejected',
    bidding: 'Bidding',
    completed: 'Completed',
    cancelled: 'Cancelled',
    canceled: 'Cancelled',
});

function slugifyStatus(text) {
    return String(text ?? '').trim().toLowerCase().replace(/[\s-]+/g, '_');
}

export function resolveFallbackStatusTone(rawValue, label = '') {
    const keyRaw = slugifyStatus(rawValue);
    const keyLabel = slugifyStatus(label);
    return ZOOM_STATUS_TONE_FALLBACKS[keyRaw]
        || ZOOM_STATUS_TONE_FALLBACKS[keyLabel]
        || null;
}

export function isZoomStatusColumn(col = {}) {
    if (!col || typeof col !== 'object') return false;
    const fType = String(col.filter_type || '').toLowerCase();
    const cType = String(col.type || '').toLowerCase();
    return fType === 'status' || cType === 'status';
}

export function isZoomDateColumn(col = {}) {
    if (!col || typeof col !== 'object') return false;
    const fType = String(col.filter_type || '').toLowerCase();
    const cType = String(col.type || '').toLowerCase();
    return fType === 'date' || cType === 'date' || cType === 'datetime';
}

function buildStatusOptionsForColumn(col, rows = []) {
    const baseOptions = Array.isArray(col?.filter_options) && col.filter_options.length > 0
        ? col.filter_options
        : [];

    if (baseOptions.length > 0) {
        return baseOptions.map((opt) => {
            if (typeof opt !== 'object' || opt === null) {
                const v = String(opt ?? '');
                return { value: v, label: v, tone: resolveFallbackStatusTone(v), icon: null };
            }
            const value = String(opt.value ?? '');
            const label = String(opt.label ?? value);
            return {
                value,
                label,
                tone: opt.tone ? normalizeStatusTone(opt.tone) : resolveFallbackStatusTone(value, label),
                icon: opt.icon || null,
            };
        }).filter((opt) => opt.value !== '');
    }

    const seen = new Set();
    const derived = [];
    for (const row of Array.isArray(rows) ? rows : []) {
        const key = col.key;
        const meta = row?.cellMeta?.[key] || null;
        const label = String(meta?.label ?? row?.cells?.[key] ?? '').trim();
        const raw = String(row?.rawCells?.[key] ?? label).trim();
        const val = raw || label;
        if (!val || val === '—' || seen.has(val.toLowerCase())) continue;
        seen.add(val.toLowerCase());
        derived.push({
            value: val,
            label: label || STATUS_OPTION_LABELS[slugifyStatus(val)] || val,
            tone: meta?.tone || resolveFallbackStatusTone(val, label),
            icon: meta?.icon || null,
        });
    }
    return derived;
}

function normalizeInitialStatusModel(value, options) {
    const rawList = Array.isArray(value)
        ? value
        : (String(value ?? '').trim() !== '' ? [String(value).trim()] : []);
    if (rawList.length === 0) return null;

    const matched = [];
    const seen = new Set();
    for (const entry of rawList) {
        const needle = String(entry ?? '').trim().toLowerCase();
        if (!needle) continue;
        const found = options.find((opt) => (
            opt.value.toLowerCase() === needle || opt.label.toLowerCase() === needle
        ));
        const val = found ? found.value : String(entry).trim();
        if (val && !seen.has(val)) {
            seen.add(val);
            matched.push(val);
        }
    }

    if (matched.length === 1) return { filterType: 'text', type: 'equals', filter: matched[0] };
    if (matched.length > 1) return { filterType: 'text', type: 'in', values: matched };
    return null;
}

function buildZoomGridApiShim(rows = [], colKey = '') {
    return {
        forEachNode: (cb) => {
            if (typeof cb !== 'function') return;
            for (const row of Array.isArray(rows) ? rows : []) {
                if (!row || typeof row !== 'object') continue;
                const meta = row.cellMeta?.[colKey];
                const label = normalizeZoomCellText(meta?.label ?? row.cells?.[colKey] ?? '');
                const raw = normalizeZoomCellText(row.rawCells?.[colKey] ?? label);
                const tone = meta?.tone || resolveFallbackStatusTone(raw, label);
                const icon = meta?.icon || null;
                cb({
                    data: {
                        cells: {
                            [colKey]: { raw, label, tone, icon },
                        },
                    },
                });
            }
        },
    };
}

function buildOpPill(symbol, doc) {
    const op = doc.createElement('span');
    op.className = 'ui-lookup-modal__qbe-op ui-search-zoom__op-pill';
    op.setAttribute('aria-hidden', 'true');
    op.textContent = symbol;
    return op;
}

/**
 * Build a Zoom QBE filter control matching `<x-ui.ag-grid>` (`status`, `date`, `select`, `text`/`number`).
 *
 * @returns {{ el: HTMLElement, cleanup: () => void }}
 */
export function buildZoomQbeControl({
    col,
    value = '',
    pendingOp = null,
    rows = [],
    hostDialogEl = null,
    i18n = {},
    onInput = () => {},
    onEnter = () => {},
    onKeyDown = null,
    doc = globalThis.document,
    win = globalThis.window,
} = {}) {
    const colLabel = String(col?.aria_label || col?.label || col?.key || '');
    const qbeI18n = {
        qbe: {
            all_option: i18n?.all_option || 'All',
            clear_filter_menu: i18n?.qbe?.clear_filter_menu || 'Clear Filter',
            select_all: i18n?.qbe?.select_all || 'Select All',
            filter_column: i18n?.qbe?.filter_column || 'Filter :column',
            date_placeholder: i18n?.qbe?.date_placeholder || 'Select date',
            clear_date: i18n?.qbe?.clear_date || 'Clear date',
            text_placeholder: i18n?.qbe?.text_placeholder || 'Filter...',
            ...(i18n?.qbe || {}),
        },
        locale: i18n?.locale || {},
        calendar: i18n?.calendar || {},
        select: i18n?.select || {},
    };

    if (isZoomStatusColumn(col)) {
        const options = buildStatusOptionsForColumn(col, rows);
        if (options.length > 0) {
            const StatusMultiFilter = createAdasiStatusMultiFilterClass({
                hostEl: hostDialogEl,
                i18n: qbeI18n,
                doc,
                win,
            });
            const instance = new StatusMultiFilter();
            const initialModel = normalizeInitialStatusModel(value, options);
            instance.init({
                column: {
                    getColId: () => col.key,
                    getColDef: () => ({ field: col.key, headerName: colLabel }),
                },
                eGridDiv: hostDialogEl,
                filterParams: { options },
                api: buildZoomGridApiShim(rows, col.key),
                model: initialModel,
                onModelChange: (nextModel) => {
                    if (!nextModel) {
                        onEnter([]);
                        return;
                    }
                    if (nextModel.type === 'in' && Array.isArray(nextModel.values)) {
                        onEnter([...nextModel.values]);
                        return;
                    }
                    const single = String(nextModel.filter ?? '').trim();
                    onEnter(single ? [single] : []);
                },
            });
            const gui = instance.getGui();
            gui.classList.add('ui-search-zoom__status-qbe');
            if (instance.trigger) {
                instance.trigger.setAttribute('data-zoom-qbe-col', col.key);
            }
            return {
                el: gui,
                cleanup: () => instance.destroy?.(),
            };
        }
    }

    const wrap = doc.createElement('div');
    wrap.className = 'ui-lookup-modal__qbe-cell ui-search-zoom__qbe-cell';

    const pendingMap = pendingOp ? { [col.key]: pendingOp } : null;
    const crit = normalizeZoomCriterion(value, col, pendingOp);
    const effectiveOp = resolveZoomEffectiveOp(col, value, pendingMap);
    const isPending = !crit && Boolean(pendingOp);
    const isActive = Boolean(crit);

    if (isZoomDateColumn(col)) {
        const op = buildZoomOpButton({ col, effectiveOp, isPending, i18n: qbeI18n, doc });
        const DateInput = createAdasiAgDateInputClass({
            hostEl: hostDialogEl,
            i18n: qbeI18n,
            doc,
            win,
        });
        const instance = new DateInput();
        instance.init({
            location: 'floatingFilter',
            eGridDiv: hostDialogEl,
            onDateChanged: () => {
                const activeOp = op.getAttribute('data-qbe-op-symbol') || effectiveOp;
                const iso = String(instance.selectedIso || '').trim();
                onEnter(iso ? { op: activeOp, val: iso } : null);
            },
            onDateCleared: () => {
                onEnter(null);
            },
        });
        if (crit?.op === 'empty' || crit?.op === 'not_empty') {
            instance.setInputPlaceholder?.(operatorWordLabel(crit.op, qbeI18n, { filterType: 'date' }));
            instance.setDisabled?.(true);
        } else if (crit?.op === 'between') {
            instance.setInputPlaceholder?.(formatZoomRangeDisplay(crit, col, qbeI18n));
            instance.setDisabled?.(true);
        } else if (crit?.val) {
            instance.setDate(crit.val);
        }
        instance.setInputAriaLabel?.(`${colLabel} filter`);
        const dateGui = instance.getGui();
        dateGui.classList.add('ui-search-zoom__date-qbe');
        if (instance.triggerBtn) {
            instance.triggerBtn.setAttribute('data-zoom-qbe-col', col.key);
        }
        const activeIcon = buildZoomActiveIcon(hostDialogEl, isActive, doc);
        wrap.dataset.qbeActive = isActive ? 'true' : 'false';
        wrap.append(op, dateGui, activeIcon);
        return {
            el: wrap,
            cleanup: () => instance.destroy?.(),
        };
    }

    const filterAriaTpl = String(i18n?.filter_column_aria || ':column filter');
    if (col?.filter_type === 'select' && Array.isArray(col.filter_options)) {
        const op = buildOpPill('=', doc);
        const select = doc.createElement('select');
        select.className = 'ui-lookup-modal__qbe-input ui-lookup-modal__qbe-select ui-focus-ring';
        select.setAttribute('aria-label', filterAriaTpl.replace(':column', colLabel));
        select.setAttribute('data-zoom-qbe-col', col.key);

        const blankOpt = doc.createElement('option');
        blankOpt.value = '';
        blankOpt.textContent = String(i18n?.all_option || 'All');
        select.appendChild(blankOpt);

        col.filter_options.forEach((optMeta) => {
            const optVal = typeof optMeta === 'object' ? String(optMeta.value ?? '') : String(optMeta);
            const optText = typeof optMeta === 'object' ? String(optMeta.label ?? optVal) : optVal;
            const opt = doc.createElement('option');
            opt.value = optVal;
            opt.textContent = optText;
            select.appendChild(opt);
        });
        select.value = crit?.val || '';
        const onChange = () => onEnter(select.value ? { op: 'eq', val: select.value } : null);
        select.addEventListener('change', onChange);
        const selectActive = Boolean(select.value);
        const activeIcon = buildZoomActiveIcon(hostDialogEl, selectActive, doc);
        wrap.dataset.qbeActive = selectActive ? 'true' : 'false';
        wrap.append(op, select, activeIcon);
        return {
            el: wrap,
            cleanup: () => select.removeEventListener('change', onChange),
        };
    }

    const filterType = resolveZoomFilterType(col);
    const op = buildZoomOpButton({ col, effectiveOp, isPending, i18n: qbeI18n, doc });
    const input = doc.createElement('input');
    input.type = 'text';
    input.className = 'ui-lookup-modal__qbe-input ui-focus-ring';
    input.setAttribute('aria-label', filterAriaTpl.replace(':column', colLabel));
    input.setAttribute('data-zoom-qbe-col', col.key);
    input.maxLength = 120;
    input.autocomplete = 'off';

    if (crit?.op === 'empty' || crit?.op === 'not_empty') {
        input.disabled = true;
        input.value = '';
        input.placeholder = operatorWordLabel(crit.op, qbeI18n, { filterType });
    } else if (crit?.op === 'between') {
        input.readOnly = true;
        input.value = formatZoomRangeDisplay(crit, col, qbeI18n);
    } else {
        input.value = crit?.val || '';
    }

    const activeIcon = buildZoomActiveIcon(hostDialogEl, isActive, doc);
    wrap.dataset.qbeActive = isActive ? 'true' : 'false';

    const buildScalarCriterion = () => {
        const currentOp = op.getAttribute('data-qbe-op-symbol') || effectiveOp;
        const cleanVal = String(input.value ?? '');
        const hasVal = cleanVal.trim() !== '';
        wrap.dataset.qbeActive = hasVal ? 'true' : 'false';
        activeIcon.hidden = !hasVal;
        syncZoomOpButtonState({
            opBtn: op,
            col,
            effectiveOp: currentOp,
            isPending: !hasVal && Boolean(pendingOp || currentOp !== resolveZoomDefaultOp(col)),
            i18n: qbeI18n,
        });
        return hasVal ? { op: currentOp, val: cleanVal } : null;
    };

    const handleInput = () => {
        onInput(buildScalarCriterion());
    };
    const handleKeyDown = (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            onEnter(buildScalarCriterion());
            return;
        }
        if (typeof onKeyDown === 'function') {
            onKeyDown(event);
        }
    };
    input.addEventListener('input', handleInput);
    input.addEventListener('keydown', handleKeyDown);
    wrap.append(op, input, activeIcon);

    return {
        el: wrap,
        cleanup: () => {
            input.removeEventListener('input', handleInput);
            input.removeEventListener('keydown', handleKeyDown);
        },
    };
}

/**
 * Render a Zoom table `<td>` matching AG Grid's status badge pill and tabular numeric alignment.
 */
export function renderZoomCellContent({ td, col, row, hostDialogEl = null, doc = globalThis.document }) {
    if (!td || !col || !row || !doc) return;
    const colKey = col.key;
    const colType = String(col.type || '').toLowerCase();
    const meta = row.cellMeta?.[colKey] || null;
    const rawText = normalizeZoomCellText(row.cells?.[colKey] ?? '');

    if (col.align === 'right' || colType === 'number' || colType === 'money' || colType === 'date' || colType === 'datetime') {
        td.classList.add('ui-tabular-nums');
    }
    if (col.align === 'right') {
        td.classList.add('tw:text-end');
    }

    if (isZoomStatusColumn(col) || meta?.type === 'status' || Boolean(meta?.tone)) {
        const label = normalizeZoomCellText(meta?.label ?? rawText);
        if (!label) {
            td.textContent = '—';
            return;
        }
        const tone = meta?.tone || resolveFallbackStatusTone(row.rawCells?.[colKey], label) || 'neutral';
        const icon = meta?.icon || null;
        const chip = buildStatusChipElement(
            { label, tone, icon, tooltip: meta?.tooltip || null },
            hostDialogEl,
            doc,
        );
        td.classList.add('ui-search-zoom__td--status');
        td.appendChild(chip);
        return;
    }

    td.textContent = rawText;
    if (rawText.length > 28) td.title = rawText;
}

/**
 * Format an ISO `YYYY-MM-DD` string into the localized short-human date for fallback substring match.
 */
export function resolveHumanDateForZoomFilter(iso, { doc = null, win = null } = {}) {
    return formatGridIsoDate(iso, { doc, win });
}

/**
 * Build the sticky `<thead>` column header and QBE filter rows for `<x-ui.infor-search-zoom-dialog>`.
 *
 * @returns {{ headerNodes: HTMLElement[], cleanups: Array<() => void> }}
 */
export function buildZoomTheadRows({
    columns = [],
    qbeVisible = true,
    filters = {},
    pendingOps = null,
    rows = [],
    hostDialogEl = null,
    i18n = {},
    doc = globalThis.document,
    win = globalThis.window,
    onFilterChange = () => {},
    onKeyDown = null,
} = {}) {
    const cleanups = [];
    const headerNodes = [];

    const headerTr = doc.createElement('tr');
    headerTr.className = 'ui-lookup-modal__head-row';
    const pickTh = doc.createElement('th');
    pickTh.scope = 'col';
    pickTh.className = 'ui-lookup-modal__col-pick';
    const sr = doc.createElement('span');
    sr.className = 'tw:sr-only';
    sr.textContent = i18n?.pick_column || 'Quick Pick';
    pickTh.appendChild(sr);
    headerTr.appendChild(pickTh);

    const checkTh = doc.createElement('th');
    checkTh.scope = 'col';
    checkTh.className = 'ui-lookup-modal__col-check';
    headerTr.appendChild(checkTh);

    columns.forEach((col) => {
        const th = doc.createElement('th');
        th.scope = 'col';
        th.className = 'ui-search-zoom__th';
        if (col.label) th.title = col.label;
        if (col.align === 'right') th.classList.add('tw:text-end');
        const labelSpan = doc.createElement('span');
        labelSpan.className = 'ui-search-zoom__th-label';
        labelSpan.textContent = col.label;
        th.appendChild(labelSpan);
        headerTr.appendChild(th);
    });
    headerNodes.push(headerTr);

    if (qbeVisible && columns.some((c) => c.filterable)) {
        const filterTr = doc.createElement('tr');
        filterTr.className = 'ui-lookup-modal__filter-row';
        const fPick = doc.createElement('th');
        fPick.className = 'ui-lookup-modal__col-pick';
        fPick.setAttribute('aria-hidden', 'true');
        filterTr.appendChild(fPick);
        const fCheck = doc.createElement('th');
        fCheck.className = 'ui-lookup-modal__col-check';
        fCheck.setAttribute('aria-hidden', 'true');
        filterTr.appendChild(fCheck);

        columns.forEach((col) => {
            const th = doc.createElement('th');
            th.className = 'ui-search-zoom__filter-th';
            if (col.filterable) {
                const pendingOp = pendingOps
                    ? (typeof pendingOps.get === 'function' ? pendingOps.get(col.key) : pendingOps[col.key]) || null
                    : null;
                const { el: cell, cleanup } = buildZoomQbeControl({
                    col,
                    value: filters[col.key] ?? '',
                    pendingOp,
                    rows,
                    hostDialogEl,
                    i18n,
                    doc,
                    win,
                    onInput: (val) => onFilterChange(col.key, val, false),
                    onEnter: (val) => onFilterChange(col.key, val, true),
                    onKeyDown,
                });
                if (typeof cleanup === 'function') cleanups.push(cleanup);
                th.appendChild(cell);
            }
            filterTr.appendChild(th);
        });
        headerNodes.push(filterTr);
    }

    return { headerNodes, cleanups };
}
