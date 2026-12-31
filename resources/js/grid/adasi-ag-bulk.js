/**
 * Shared Bulk Selection, Shift+Click / Shift+Space Range Selection, Sticky Bulk Bar,
 * Exact BigInt Nominal Summary, Idempotent Busy Lock, and Pure-DOM `order_qty` Cell Renderer.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * Zero raw hex colors.
 */

import { formatTemplate, setElHidden, syncGridFooterVisibility } from './adasi-ag-dom.js';

const DECIMAL_RE = /^([+-]?)(\d+)(?:\.(\d+))?$/;

function parseScaledBigInt(raw, scale = 2) {
    if (raw === null || raw === undefined) return null;
    const match = DECIMAL_RE.exec(String(raw).trim());
    if (!match) return null;
    const sign = match[1] === '-' ? -1n : 1n;
    const fracRaw = match[3] || '';
    const factor = 10n ** BigInt(scale);
    let fracScaled = 0n;
    if (scale > 0) {
        if (fracRaw.length <= scale) {
            fracScaled = BigInt(fracRaw.padEnd(scale, '0'));
        } else {
            fracScaled = BigInt(fracRaw.slice(0, scale)) + (Number(fracRaw[scale] || '0') >= 5 ? 1n : 0n);
        }
    } else if (fracRaw.length > 0 && Number(fracRaw[0] || '0') >= 5) {
        fracScaled = 1n;
    }
    return sign * (BigInt(match[2]) * factor + fracScaled);
}

function formatScaledBigInt(total, scale = 2) {
    const neg = total < 0n ? '-' : '';
    const abs = total < 0n ? -total : total;
    if (scale <= 0) return `${neg}${abs.toString()}`;
    const factor = 10n ** BigInt(scale);
    return `${neg}${(abs / factor).toString()}.${(abs % factor).toString().padStart(scale, '0')}`;
}

export function sumExactDecimalStrings(values = [], scale = 2) {
    let total = 0n;
    let count = 0;
    for (const raw of values) {
        const parsed = parseScaledBigInt(raw, scale);
        if (parsed === null) continue;
        total += parsed;
        count += 1;
    }
    return count > 0 ? formatScaledBigInt(total, scale) : null;
}

function formatGroupedDecimal(canonical, currency, win) {
    const neg = canonical.startsWith('-') ? '-' : '';
    const [intRaw, fracRaw = ''] = (neg ? canonical.slice(1) : canonical).split('.');
    const isIdr = currency === 'IDR';
    const showDecimals = isIdr ? (fracRaw !== '' && !/^0+$/.test(fracRaw)) : fracRaw !== '';
    if (typeof win?.AdasiPreferences?.displayNumber === 'function') {
        const formatted = win.AdasiPreferences.displayNumber(canonical, { decimals: showDecimals ? fracRaw.length : 0 });
        if (formatted) return isIdr ? `Rp ${formatted}` : (currency ? `${currency} ${formatted}` : formatted);
    }
    const groupedInt = intRaw.replace(/\B(?=(\d{3})+(?!\d))/g, isIdr ? '.' : ',');
    const numberStr = `${neg}${groupedInt}${showDecimals ? `${isIdr ? ',' : '.'}${fracRaw}` : ''}`;
    return isIdr ? `Rp ${numberStr}` : (currency ? `${currency} ${numberStr}` : numberStr);
}

export function computeSelectionSummary(selectedRows = []) {
    const rows = Array.isArray(selectedRows) ? selectedRows.filter((row) => row && row.id !== '__adasi_totals__') : [];
    const selectedIds = rows.map((row) => String(row.id ?? '').trim()).filter(Boolean);
    const amountStrings = [];
    const currencies = new Set();
    const weightStrings = [];

    for (const row of rows) {
        const meta = row.meta && typeof row.meta === 'object' ? row.meta : {};
        if (meta.amount_raw !== null && meta.amount_raw !== undefined && String(meta.amount_raw).trim() !== '') {
            amountStrings.push(String(meta.amount_raw).trim());
            const curr = typeof meta.currency === 'string' ? meta.currency.trim().toUpperCase() : '';
            if (curr) currencies.add(curr);
        }
        if (meta.weight_raw !== null && meta.weight_raw !== undefined && String(meta.weight_raw).trim() !== '') {
            weightStrings.push(String(meta.weight_raw).trim());
        }
    }

    const mixedCurrencies = currencies.size > 1;
    const selectedCurrency = currencies.size === 1 ? [...currencies][0] : null;
    return {
        selectedRows: rows,
        selectedIds,
        count: rows.length,
        selectedTotalRaw: !mixedCurrencies && amountStrings.length > 0 ? sumExactDecimalStrings(amountStrings, 2) : null,
        selectedCurrency,
        mixedCurrencies,
        selectedWeightRaw: weightStrings.length > 0 ? sumExactDecimalStrings(weightStrings, 4) : null,
    };
}

export function formatBulkTotalText(summary, i18n = {}, win = null) {
    if (!summary || summary.count === 0) return '';
    if (summary.mixedCurrencies) return i18n?.selection?.mixed_currencies || 'Mixed currencies';
    if (summary.selectedTotalRaw === null || !summary.selectedCurrency) return '';
    return formatTemplate(i18n?.selection?.selected_total || 'Total: :amount', {
        amount: formatGroupedDecimal(summary.selectedTotalRaw, summary.selectedCurrency, win),
    });
}

export const SELECTION_COL_ID = 'ag-Grid-SelectionColumn';

export function buildSelectionColumnDef(overrides = {}) {
    return {
        pinned: 'left',
        lockPosition: 'left',
        lockPinned: true,
        width: 38,
        minWidth: 38,
        maxWidth: 42,
        resizable: false,
        suppressMovable: true,
        suppressHeaderMenuButton: true,
        ...overrides,
    };
}

export function isRowNodeSelectable(node, { enforceRowSelectable = true } = {}) {
    if (!node || !node.data || node.rowPinned || node.data.id === '__adasi_totals__') return false;
    if (node.selectable === false) return false;
    return enforceRowSelectable ? node.data?.meta?.selectable !== false : true;
}

export function buildBulkRowSelectionConfig({ enforceRowSelectable = true } = {}) {
    return {
        mode: 'multiRow',
        checkboxes: true,
        headerCheckbox: true,
        selectAll: 'currentPage',
        enableClickSelection: false,
        hideDisabledCheckboxes: false,
        isRowSelectable: (node) => {
            if (!node?.data || node.rowPinned || node.data.id === '__adasi_totals__') return false;
            return enforceRowSelectable ? node.data?.meta?.selectable !== false : true;
        },
    };
}

export function applyRangeSelection(gridApi, fromIndex, toIndex, targetSelected, { enforceRowSelectable = true } = {}) {
    if (!gridApi || typeof gridApi.getDisplayedRowAtIndex !== 'function') return 0;
    if (!Number.isInteger(fromIndex) || !Number.isInteger(toIndex)) return 0;
    const start = Math.min(fromIndex, toIndex);
    const end = Math.max(fromIndex, toIndex);
    let changed = 0;
    for (let idx = start; idx <= end; idx += 1) {
        const node = gridApi.getDisplayedRowAtIndex(idx);
        if (!isRowNodeSelectable(node, { enforceRowSelectable })) continue;
        if (Boolean(node.isSelected?.()) !== Boolean(targetSelected)) {
            node.setSelected?.(Boolean(targetSelected));
            changed += 1;
        }
    }
    return changed;
}

/**
 * Create the per-grid bulk selection, Shift+Click/Shift+Space range, sticky bulk bar,
 * live selection event, and idempotent busy-lock controller.
 */
export function createGridBulkController({
    container,
    viewportEl,
    gridId,
    bulkBarEl,
    bulkCountEl,
    bulkTotalEl,
    statusSelectionEl = null,
    persistAcrossWindows = false,
    enforceRowSelectable = true,
    getGridApi,
    i18n = {},
    win = typeof window !== 'undefined' ? window : null,
}) {
    let anchorIndex = null;
    let lastShiftModifier = false;
    let applyingRange = false;
    let busy = false;
    const selectedMap = new Map();
    const savedDisabled = new WeakMap();
    const externalControls = new Set();
    const cleanups = [];

    const listen = (el, type, fn, opts) => {
        if (!el || typeof el.addEventListener !== 'function') return;
        el.addEventListener(type, fn, opts);
        cleanups.push(() => el.removeEventListener(type, fn, opts));
    };

    const readRowIndex = (target) => {
        const rowEl = target?.closest?.('.ag-row[row-index]');
        const parsed = rowEl ? Number(rowEl.getAttribute?.('row-index')) : NaN;
        return Number.isInteger(parsed) && parsed >= 0 ? parsed : null;
    };

    const onPointerDown = (event) => {
        const isBox = Boolean(
            event.target?.closest?.('.ag-selection-checkbox, .ag-checkbox-input-wrapper, input.ag-checkbox-input')
            && !event.target?.closest?.('.ag-header')
        );
        if (isBox) lastShiftModifier = Boolean(event.shiftKey);
    };

    const onKeyDown = (event) => {
        if (event.key !== ' ' && event.key !== 'Spacebar') return;
        const tag = String(event.target?.tagName || '').toUpperCase();
        const type = String(event.target?.getAttribute?.('type') || '').toLowerCase();
        if (tag === 'TEXTAREA' || tag === 'SELECT' || (tag === 'INPUT' && type !== 'checkbox')) return;
        if (event.target?.closest?.('[data-order-qty-control]')) return;

        const rowIndex = readRowIndex(event.target);
        if (rowIndex === null) return;
        lastShiftModifier = Boolean(event.shiftKey);

        if (event.shiftKey && anchorIndex !== null && anchorIndex !== rowIndex) {
            const api = getGridApi?.();
            const node = api?.getDisplayedRowAtIndex?.(rowIndex);
            if (!isRowNodeSelectable(node, { enforceRowSelectable })) return;
            event.preventDefault();
            const nextState = !Boolean(node.isSelected?.());
            applyingRange = true;
            try {
                applyRangeSelection(api, anchorIndex, rowIndex, nextState, { enforceRowSelectable });
            } finally {
                applyingRange = false;
                lastShiftModifier = false;
            }
            anchorIndex = rowIndex;
        }
    };

    if (viewportEl) {
        listen(viewportEl, 'pointerdown', onPointerDown, true);
        listen(viewportEl, 'mousedown', onPointerDown, true);
        listen(viewportEl, 'keydown', onKeyDown, true);
    }

    const handleRowSelected = (event) => {
        if (applyingRange || !event || event.node?.rowPinned) return;
        const source = String(event.source || '');
        if (source !== 'checkboxSelected' && source !== 'spaceKey') {
            if (source === 'uiSelectAll' || source === 'apiSelectAll' || source === 'api') anchorIndex = null;
            return;
        }

        const rowIndex = Number.isInteger(event.rowIndex) ? event.rowIndex : event.node?.rowIndex;
        if (!Number.isInteger(rowIndex) || rowIndex < 0) return;

        const shiftActive = Boolean(event.event?.shiftKey || lastShiftModifier);
        lastShiftModifier = false;

        if (shiftActive && anchorIndex !== null && anchorIndex !== rowIndex) {
            applyingRange = true;
            try {
                applyRangeSelection(event.api || getGridApi?.(), anchorIndex, rowIndex, Boolean(event.node?.isSelected?.()), { enforceRowSelectable });
            } finally {
                applyingRange = false;
            }
        }
        anchorIndex = rowIndex;
    };

    const syncSelectedMapFromVisible = () => {
        if (!persistAcrossWindows) return;
        const api = getGridApi?.();
        if (typeof api?.forEachNode !== 'function') return;
        api.forEachNode((node) => {
            if (!node?.data || node.rowPinned || node.data.id === '__adasi_totals__') return;
            const id = String(node.data.id ?? '').trim();
            if (!id) return;
            if (node.isSelected?.()) {
                selectedMap.set(id, node.data);
            } else {
                selectedMap.delete(id);
            }
        });
    };

    const rehydrateSelection = () => {
        if (!persistAcrossWindows) {
            return sync({ emitEvent: false });
        }
        const api = getGridApi?.();
        if (typeof api?.forEachNode === 'function' && selectedMap.size > 0) {
            applyingRange = true;
            try {
                api.forEachNode((node) => {
                    if (!node?.data || node.rowPinned || node.data.id === '__adasi_totals__') return;
                    const id = String(node.data.id ?? '').trim();
                    if (!id || !selectedMap.has(id)) return;
                    selectedMap.set(id, node.data);
                    if (isRowNodeSelectable(node, { enforceRowSelectable }) && !node.isSelected?.()) {
                        node.setSelected?.(true);
                    }
                });
            } finally {
                applyingRange = false;
            }
        }
        return sync({ emitEvent: false });
    };

    const getSelectionSummary = () => {
        if (persistAcrossWindows) {
            syncSelectedMapFromVisible();
            return computeSelectionSummary([...selectedMap.values()]);
        }
        const api = getGridApi?.();
        return computeSelectionSummary(typeof api?.getSelectedRows === 'function' ? api.getSelectedRows() : []);
    };

    const sync = ({ emitEvent = true } = {}) => {
        const summary = getSelectionSummary();
        const isEmpty = summary.count === 0;
        const countText = isEmpty ? '' : formatTemplate(i18n?.selection?.selected_count || ':count selected', { count: summary.count });
        const totalText = isEmpty ? '' : formatBulkTotalText(summary, i18n, win);

        if (bulkCountEl) {
            bulkCountEl.textContent = countText;
        }
        if (bulkTotalEl) {
            bulkTotalEl.textContent = totalText;
            setElHidden(bulkTotalEl, !totalText);
        }
        if (bulkBarEl) {
            setElHidden(bulkBarEl, isEmpty);
        }
        if (statusSelectionEl) {
            setElHidden(statusSelectionEl, isEmpty);
            const footerEl = statusSelectionEl.closest?.('[data-adasi-grid-footer]')
                || container?.querySelector?.('[data-adasi-grid-footer]');
            syncGridFooterVisibility(footerEl);
        }
        if (emitEvent) {
            const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (CustomEvt && typeof container?.dispatchEvent === 'function') {
                container.dispatchEvent(new CustomEvt('adasi:ag-grid:selection-change', {
                    bubbles: true,
                    detail: {
                        gridId,
                        selectedRows: summary.selectedRows,
                        selectedIds: summary.selectedIds,
                        count: summary.count,
                        selectedTotalRaw: summary.selectedTotalRaw,
                        selectedCurrency: summary.selectedCurrency,
                        mixedCurrencies: summary.mixedCurrencies,
                        selectedWeightRaw: summary.selectedWeightRaw,
                    },
                }));
            }
        }
        return summary;
    };

    const resetOnDataReload = () => {
        anchorIndex = null;
        lastShiftModifier = false;
        selectedMap.clear();
        const api = getGridApi?.();
        if (typeof api?.deselectAll === 'function') {
            applyingRange = true;
            try { api.deselectAll(); } finally { applyingRange = false; }
        }
        return sync({ emitEvent: true });
    };

    const registerBusyControl = (el) => {
        if (!el) return () => {};
        externalControls.add(el);
        return () => externalControls.delete(el);
    };

    const setBulkBusy = (nextBusy, extraControls = []) => {
        const flag = Boolean(nextBusy);
        if (flag && busy) return false;
        busy = flag;

        const controls = new Set([...externalControls, ...extraControls].filter(Boolean));
        if (bulkBarEl && typeof bulkBarEl.querySelectorAll === 'function') {
            bulkBarEl.querySelectorAll('button, input:not([type="hidden"]), select, textarea').forEach((el) => controls.add(el));
        }

        if (bulkBarEl) {
            if (busy) {
                bulkBarEl.setAttribute('aria-busy', 'true');
                bulkBarEl.classList?.add?.('is-busy');
            } else {
                bulkBarEl.removeAttribute('aria-busy');
                bulkBarEl.classList?.remove?.('is-busy');
            }
        }

        if (busy) {
            for (const el of controls) {
                savedDisabled.set(el, Boolean(el.disabled));
                el.disabled = true;
                el.setAttribute?.('aria-disabled', 'true');
            }
            return true;
        }

        for (const el of controls) {
            const prev = savedDisabled.has(el) ? savedDisabled.get(el) : false;
            savedDisabled.delete(el);
            el.disabled = Boolean(prev);
            if (!el.disabled) el.removeAttribute?.('aria-disabled');
        }
        sync({ emitEvent: false });
        return true;
    };

    return {
        handleRowSelected,
        sync,
        rehydrateSelection,
        resetOnDataReload,
        getSelectionSummary,
        registerBusyControl,
        setBulkBusy,
        isBulkBusy: () => busy,
        resetAnchor: () => { anchorIndex = null; lastShiftModifier = false; },
        destroy() {
            for (const fn of cleanups) {
                try { fn(); } catch { /* ignore */ }
            }
            selectedMap.clear();
            externalControls.clear();
        },
    };
}

/**
 * Pure-DOM cell renderer for interactive `order_qty` + optional `accept_spec` controls
 * (matching `resources/views/procurement/_order_qty_control.blade.php` with zero `innerHTML`).
 */
export function createOrderQtyCellElement({
    cell = null,
    rowData = null,
    hostEl = null,
    gridId = 'adasi-grid',
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    if (!doc) return { el: null, cleanup: () => {} };

    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-order-qty';
    wrap.setAttribute('data-order-qty-control', 'true');
    wrap.setAttribute('data-mmt-ignore', 'true');

    if (!cell || typeof cell !== 'object' || cell.pr_item_id === undefined || cell.pr_item_id === null) {
        const dash = doc.createElement('span');
        dash.className = 'ui-ag-cell--unavailable';
        dash.textContent = String(cell?.formatted ?? '—');
        wrap.appendChild(dash);
        return { el: wrap, cleanup: () => {} };
    }

    const prItemId = String(cell.pr_item_id);
    const requested = Number.isFinite(Number(cell.requested)) ? Number(cell.requested) : 0;
    const offered = Math.max(1, Number.isFinite(Number(cell.offered)) ? Number(cell.offered) : 1);
    const specDifferent = cell.spec_different === true;

    if (hostEl && !(hostEl.__adasiOrderQtyState instanceof Map)) {
        hostEl.__adasiOrderQtyState = new Map();
    }
    // Keyed per row: the inter-supplier offer grid shows several offers of one PR item, each with its own qty.
    const stateKey = rowData?.id !== undefined && rowData?.id !== null ? String(rowData.id) : prItemId;
    const persisted = hostEl?.__adasiOrderQtyState?.get?.(stateKey) || null;
    const initialQty = persisted?.orderQty !== undefined
        ? persisted.orderQty
        : (cell.value !== undefined && cell.value !== null ? String(cell.value) : String(Math.min(requested || offered, offered)));
    const initialSpecAccepted = persisted?.acceptSpec !== undefined ? Boolean(persisted.acceptSpec) : Boolean(cell.spec_accepted);

    wrap.setAttribute('data-pr-item-id', prItemId);
    wrap.setAttribute('data-requested', String(requested));

    const safeSuffix = String(rowData?.id || prItemId).replace(/[^A-Za-z0-9_-]/g, '');
    const inputId = `${gridId}-order-qty-${safeSuffix}`;
    const hintId = `${gridId}-order-qty-hint-${safeSuffix}`;

    const input = doc.createElement('input');
    input.type = 'number';
    input.id = inputId;
    input.className = 'ui-input ui-input--sm ui-ag-order-qty__input tw:text-end ui-tabular-nums';
    input.setAttribute('min', '1');
    input.setAttribute('max', String(offered));
    input.setAttribute('step', '1');
    input.value = String(initialQty);
    input.setAttribute('value', String(initialQty));
    input.setAttribute('aria-label', String(cell.aria_label || `Order quantity for ${cell.material || prItemId}`));
    input.setAttribute('aria-describedby', hintId);
    input.setAttribute('data-order-qty-input', 'true');

    const hintEl = doc.createElement('div');
    hintEl.id = hintId;
    hintEl.className = 'ui-ag-order-qty__hint tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums';
    hintEl.setAttribute('data-order-qty-hint', 'true');

    const hintTemplate = String(cell.hint_template || `Req ${requested} / Off ${offered} (Δ __DELTA__)`);
    const renderHint = (rawVal) => {
        const trimmed = String(rawVal ?? '').trim();
        const parsed = /^-?\d+$/.test(trimmed) ? Number(trimmed) : null;
        const deltaText = parsed === null ? '—' : ((parsed - requested) > 0 ? `+${parsed - requested}` : String(parsed - requested));
        hintEl.textContent = hintTemplate.replace('__DELTA__', deltaText);
    };
    renderHint(initialQty);

    let specCheckbox = null;
    const emitChange = () => {
        const nextOrderQty = String(input.value ?? '').trim();
        const nextAcceptSpec = specDifferent ? Boolean(specCheckbox?.checked) : false;
        renderHint(nextOrderQty);
        hostEl?.__adasiOrderQtyState?.set?.(stateKey, { orderQty: nextOrderQty, acceptSpec: nextAcceptSpec, specDifferent });
        const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
        if (hostEl && typeof hostEl.dispatchEvent === 'function' && CustomEvt) {
            hostEl.dispatchEvent(new CustomEvt('adasi:ag-grid:order-qty-change', {
                bubbles: true,
                detail: { gridId, rowId: rowData?.id || null, prItemId, orderQty: nextOrderQty, acceptSpec: nextAcceptSpec, specDifferent },
            }));
        }
    };

    const stopBubble = (event) => { event.stopPropagation?.(); };
    input.addEventListener('click', stopBubble);
    input.addEventListener('input', emitChange);
    input.addEventListener('change', emitChange);
    wrap.appendChild(input);
    wrap.appendChild(hintEl);

    if (specDifferent) {
        const specId = `${gridId}-accept-spec-${safeSuffix}`;
        const label = doc.createElement('label');
        label.className = 'ui-ag-order-qty__spec';
        label.setAttribute('for', specId);
        label.addEventListener('click', stopBubble);

        specCheckbox = doc.createElement('input');
        specCheckbox.type = 'checkbox';
        specCheckbox.id = specId;
        specCheckbox.className = 'ui-check';
        specCheckbox.checked = initialSpecAccepted;
        specCheckbox.setAttribute('data-accept-spec-input', 'true');
        specCheckbox.addEventListener('click', stopBubble);
        specCheckbox.addEventListener('change', emitChange);

        const textSpan = doc.createElement('span');
        textSpan.textContent = String(cell.accept_spec_label || 'Accept offered spec');
        if (cell.accept_spec_detail) label.setAttribute('data-ui-tooltip', String(cell.accept_spec_detail));

        label.appendChild(specCheckbox);
        label.appendChild(textSpan);
        wrap.appendChild(label);
    }

    return { el: wrap, cleanup: () => {} };
}
