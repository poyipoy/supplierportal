/**
 * Direct QBE floating-filter operator symbol menu for ADASI AG Grid.
 *
 * Replaces AG Grid's heavy `.ag-filter-menu` popup (redundant inner operator <select>,
 * filter value field, Reset/Apply buttons) when clicking `.ag-floating-filter-button-button`.
 * - 0-input operators (`empty`/`not_empty`): apply immediately.
 * - 1-input scalar operators: apply immediately when column has a value, or record pending operator
 *   and focus the column's QBE input without lighting up `.ag-filter-active` or injecting literal text.
 * - `[…] Between` (`number`/`date`): transitions the compact popover to a `From`–`To` range subview.
 *
 * Strictly pure DOM (zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `eval`, native date inputs).
 */

import {
    AG_TO_GRID_OP,
    GRID_TO_AG_OP,
    QBE_OPERATOR_SYMBOLS,
    operatorWordLabel,
    resolveColumnFilterType,
    resolveColumnOperators,
    resolvePendingOperator,
} from './adasi-ag-qbe.js';
import { createAdasiAgDateInputClass } from './adasi-ag-date-input.js';
import { parseGridDateInput } from './adasi-ag-calendar-dom.js';
import { resolveGridHorizontalBounds } from '../adasi-select.js';

const MENU_ID_PREFIX = 'adasi-ag-op-menu-';
const VIEWPORT_MARGIN = 8;
const POPOVER_GAP = 4;

let nextMenuId = 1;

function focusWithoutScroll(el) {
    if (typeof el?.focus !== 'function') return;
    try {
        el.focus({ preventScroll: true });
    } catch {
        el.focus();
    }
}

function findColumnQbeControl(triggerBtn) {
    const cell = triggerBtn?.closest?.('.ag-header-cell');
    if (!cell) return null;
    const ffWrap = cell.querySelector?.('.ag-floating-filter-input');
    if (ffWrap) {
        for (const el of ffWrap.querySelectorAll?.('input') || []) {
            if (el.getAttribute?.('type') !== 'hidden') return el;
        }
    }
    return cell.querySelector?.('.ui-ag-date-input__trigger') || null;
}

function readUncommittedDomScalar(triggerBtn, filterType) {
    const control = findColumnQbeControl(triggerBtn);
    if (!control || String(control.tagName || '').toUpperCase() !== 'INPUT' || control.disabled) {
        return null;
    }
    const raw = String(control.value ?? '').trim();
    if (!raw) return null;
    if (filterType === 'number') {
        const parsed = Number(raw);
        return Number.isFinite(parsed) ? parsed : null;
    }
    return raw;
}

function readCurrentColumnFilter(gridApi, colId) {
    const model = gridApi?.getFilterModel?.()?.[colId];
    if (!model || typeof model !== 'object') return null;
    const primary = Array.isArray(model.conditions) && model.conditions.length > 0
        ? model.conditions[0]
        : (model.condition1 || model);
    return primary && typeof primary === 'object' ? primary : null;
}

function readExistingScalarValue(model, triggerBtn, filterType) {
    if (model) {
        const gridOp = AG_TO_GRID_OP[String(model.type || model.op || '').trim()] || null;
        if (gridOp !== 'empty' && gridOp !== 'not_empty') {
            if (filterType === 'date') {
                const parsed = parseGridDateInput(model.dateFrom ?? model.filter);
                if (parsed) return parsed.iso;
            } else if (filterType === 'number') {
                const rawNum = model.filter;
                if (rawNum !== null && rawNum !== undefined && rawNum !== '' && Number.isFinite(Number(rawNum))) {
                    return Number(rawNum);
                }
            } else if (model.filter !== null && model.filter !== undefined && String(model.filter).trim() !== '') {
                return String(model.filter).trim();
            }
        }
    }
    return readUncommittedDomScalar(triggerBtn, filterType);
}

function buildAgFilterModel(filterType, agOp, scalarValue = null, rangeToValue = null) {
    if (agOp === 'blank' || agOp === 'notBlank') return { filterType, type: agOp };
    if (agOp === 'inRange') {
        return filterType === 'date'
            ? { filterType: 'date', type: 'inRange', dateFrom: `${scalarValue} 00:00:00`, dateTo: `${rangeToValue} 00:00:00` }
            : { filterType: 'number', type: 'inRange', filter: Number(scalarValue), filterTo: Number(rangeToValue) };
    }
    if (filterType === 'date') return { filterType: 'date', type: agOp, dateFrom: `${scalarValue} 00:00:00` };
    if (filterType === 'number') return { filterType: 'number', type: agOp, filter: Number(scalarValue) };
    return { filterType: 'text', type: agOp, filter: String(scalarValue) };
}

function haltEvent(event, prevent = false) {
    if (prevent) event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation?.();
}

function extractColumnContext(target, columnMetaMap) {
    const btn = target?.closest?.('.ag-floating-filter-button-button');
    if (!btn) return null;
    const cell = btn.closest?.('[col-id]');
    const colId = cell?.getAttribute?.('col-id') || '';
    const colMeta = colId ? columnMetaMap?.[colId] : null;
    const ops = colMeta ? resolveColumnOperators(colMeta) : [];
    if (!colId || !colMeta || ops.length === 0) return null;
    return { btn, colId, colMeta, ops };
}

/**
 * Resolve effective active or pending operator for `colId` (active filter wins over pending).
 */
export function resolveEffectiveColumnOp(gridApi, colId, colMeta, pendingOperators) {
    const model = readCurrentColumnFilter(gridApi, colId);
    const activeOp = model ? (AG_TO_GRID_OP[String(model.type || model.op || '').trim()] || null) : null;
    if (activeOp && QBE_OPERATOR_SYMBOLS[activeOp]) return activeOp;
    const pendingOp = resolvePendingOperator(pendingOperators, colId);
    if (pendingOp) return pendingOp;
    const ops = resolveColumnOperators(colMeta);
    return ops[0] || null;
}

/**
 * Rewrite any pending 1-input operator into AG Grid's committed column filter model before
 * mapping to PR-03 query params. Returns `{ rawModel, rewroteCols }` so callers can sync AG Grid cleanly.
 */
export function rewritePendingOperatorsInModel(rawModel, { columnMetaMap, pendingOperators } = {}) {
    if (!rawModel || typeof rawModel !== 'object' || !pendingOperators || pendingOperators.size === 0) {
        return { rawModel, rewroteEntries: [] };
    }

    const nextModel = { ...rawModel };
    const rewroteEntries = [];

    for (const [colId, colModel] of Object.entries(rawModel)) {
        const pendingOp = resolvePendingOperator(pendingOperators, colId);
        if (!pendingOp || !colModel || typeof colModel !== 'object') continue;

        const targetAgType = GRID_TO_AG_OP[pendingOp];
        if (!targetAgType) continue;

        const filterType = resolveColumnFilterType(columnMetaMap?.[colId]);
        const primary = Array.isArray(colModel.conditions) && colModel.conditions.length > 0
            ? colModel.conditions[0]
            : (colModel.condition1 || colModel);
        const currentOp = AG_TO_GRID_OP[String(primary?.type || '').trim()] || null;
        if (currentOp === 'empty' || currentOp === 'not_empty' || currentOp === 'between') {
            pendingOperators.delete(colId);
            continue;
        }

        const hasScalar = filterType === 'date'
            ? Boolean(parseGridDateInput(primary?.dateFrom ?? primary?.filter))
            : (primary?.filter !== null && primary?.filter !== undefined && String(primary.filter).trim() !== '');
        if (!hasScalar) continue;

        const updatedColModel = { ...primary, type: targetAgType };
        if (filterType && !updatedColModel.filterType) {
            updatedColModel.filterType = filterType;
        }
        nextModel[colId] = updatedColModel;
        pendingOperators.delete(colId);
        rewroteEntries.push([colId, updatedColModel]);
    }

    return { rawModel: nextModel, rewroteEntries };
}

/**
 * Intercept pending-operator commits inside AG Grid's `onFilterChanged` before mapping to query state.
 */
export function applyPendingOperatorsOnFilterChange({
    api,
    rawModel,
    columnMetaMap,
    pendingOperators,
    withSuppressedFilterChanged,
} = {}) {
    const { rawModel: nextModel, rewroteEntries } = rewritePendingOperatorsInModel(rawModel, {
        columnMetaMap,
        pendingOperators,
    });
    if (rewroteEntries.length > 0 && typeof api?.setColumnFilterModel === 'function') {
        withSuppressedFilterChanged?.(() => {
            for (const [colId, updatedColModel] of rewroteEntries) {
                void api.setColumnFilterModel(colId, updatedColModel);
            }
        });
    }
    return nextModel;
}

export function createOperatorMenuController({
    container,
    viewportEl,
    doc = container?.ownerDocument || (typeof document !== 'undefined' ? document : null),
    win = doc?.defaultView || (typeof window !== 'undefined' ? window : null),
    i18n = {},
    columnMetaMap = {},
    pendingOperators = new Map(),
    getGridApi,
    listen,
    onPendingChange = () => {},
} = {}) {
    if (!viewportEl || !doc || typeof listen !== 'function') {
        return { isOpen: () => false, close: () => {}, destroy: () => {} };
    }

    const menuId = `${MENU_ID_PREFIX}${nextMenuId++}`;
    let menuEl = null;
    let activeCtx = null;
    let isOpenState = false;
    let lockedCoords = null;
    let activeView = 'list';
    let optionButtons = [];
    let datePickers = [];
    let openCleanups = [];
    let destroyed = false;

    const getLayerHost = () => container?.closest?.('dialog[open]') || doc.body || null;

    const onMenuWheel = (event) => {
        // Isolate wheel gestures from ancestor sticky header / horizontal viewport scroll handlers.
        event.stopPropagation();
        const canScrollVertically = Boolean(menuEl && (menuEl.scrollHeight > menuEl.clientHeight + 1));
        const isHorizontalGesture = Math.abs(Number(event.deltaX) || 0) > Math.abs(Number(event.deltaY) || 0);
        if ((!canScrollVertically || isHorizontalGesture) && event.cancelable) {
            event.preventDefault();
        }
    };

    const ensureMenuElement = () => {
        if (menuEl) return menuEl;
        menuEl = doc.createElement('div');
        menuEl.id = menuId;
        menuEl.className = 'ui-ag-operator-menu';
        menuEl.hidden = true;
        menuEl.tabIndex = -1;
        menuEl.setAttribute('data-ui-op-menu-open', 'false');
        menuEl.setAttribute('data-ui-op-view', 'list');
        if (typeof menuEl.showPopover === 'function') {
            menuEl.setAttribute('popover', 'manual');
        }
        menuEl.addEventListener?.('wheel', onMenuWheel, { passive: false });
        return menuEl;
    };

    const destroyDatePickers = () => {
        for (const picker of datePickers) {
            try { picker.destroy?.(); } catch { /* noop */ }
        }
        datePickers = [];
    };

    const detachOpenListeners = () => {
        for (const fn of openCleanups) {
            try { fn(); } catch { /* noop */ }
        }
        openCleanups = [];
    };

    const reposition = () => {
        if (!isOpenState || !menuEl || !activeCtx?.btn) return;
        menuEl.style.position = 'fixed';
        menuEl.style.margin = '0';
        menuEl.style.inset = 'auto';

        const vw = Number(win?.innerWidth) || 1280;
        const vh = Number(win?.innerHeight) || 800;
        const menuRect = menuEl.getBoundingClientRect?.() || {};
        const menuW = menuRect.width || (activeView === 'between' ? 248 : 210);
        const menuH = menuRect.height || (activeView === 'between' ? 196 : 260);

        if (lockedCoords) {
            const maxAllowedLeft = Math.max(lockedCoords.minLeft, lockedCoords.maxRight - menuW);
            const clampedLeft = Math.max(VIEWPORT_MARGIN, Math.min(lockedCoords.left, Math.max(VIEWPORT_MARGIN, maxAllowedLeft)));
            const nextTop = lockedCoords.openUp
                ? Math.max(VIEWPORT_MARGIN, Math.round(lockedCoords.triggerTop - menuH - POPOVER_GAP))
                : Math.max(VIEWPORT_MARGIN, Math.min(lockedCoords.top, Math.max(VIEWPORT_MARGIN, vh - menuH - VIEWPORT_MARGIN)));
            menuEl.style.left = `${clampedLeft}px`;
            menuEl.style.top = `${nextTop}px`;
            return;
        }

        const btnRect = activeCtx.btn.getBoundingClientRect?.();
        if (!btnRect || (btnRect.width === 0 && btnRect.height === 0)) {
            close({ restoreFocus: false });
            return;
        }
        const { minLeft, maxRight } = resolveGridHorizontalBounds(activeCtx.btn, vw);
        let left = Math.max(btnRect.left, minLeft);
        if (left + menuW > maxRight) {
            const rightAligned = Math.min(btnRect.right, maxRight) - menuW;
            left = rightAligned >= minLeft ? rightAligned : Math.max(minLeft, maxRight - menuW);
        }
        left = Math.round(Math.max(VIEWPORT_MARGIN, Math.min(left, Math.max(VIEWPORT_MARGIN, vw - menuW - VIEWPORT_MARGIN))));

        const spaceBelow = vh - btnRect.bottom - POPOVER_GAP - VIEWPORT_MARGIN;
        const spaceAbove = btnRect.top - POPOVER_GAP - VIEWPORT_MARGIN;
        const openUp = spaceBelow < menuH && spaceAbove > spaceBelow;
        const top = openUp
            ? Math.max(VIEWPORT_MARGIN, Math.round(btnRect.top - menuH - POPOVER_GAP))
            : Math.max(VIEWPORT_MARGIN, Math.min(Math.round(btnRect.bottom + POPOVER_GAP), Math.max(VIEWPORT_MARGIN, vh - menuH - VIEWPORT_MARGIN)));

        lockedCoords = { left, top, openUp, triggerTop: btnRect.top, minLeft, maxRight };
        menuEl.style.left = `${left}px`;
        menuEl.style.top = `${top}px`;
    };

    const close = ({ restoreFocus = true } = {}) => {
        if (!isOpenState) return;
        const prevBtn = activeCtx?.btn || null;
        isOpenState = false;
        lockedCoords = null;
        activeView = 'list';
        activeCtx = null;
        optionButtons = [];
        detachOpenListeners();
        destroyDatePickers();

        if (menuEl) {
            menuEl.setAttribute('data-ui-op-menu-open', 'false');
            menuEl.setAttribute('data-ui-op-view', 'list');
            menuEl.replaceChildren?.();
            if (typeof menuEl.hidePopover === 'function' && menuEl.matches?.(':popover-open')) {
                try { menuEl.hidePopover(); } catch { /* noop */ }
            }
            menuEl.hidden = true;
        }
        if (prevBtn) {
            prevBtn.setAttribute('aria-expanded', 'false');
            if (restoreFocus) focusWithoutScroll(prevBtn);
        }
    };

    const applyColumnAndClose = async (colId, model, focusTarget, { clearPending = true } = {}) => {
        if (clearPending) pendingOperators.delete(colId);
        close({ restoreFocus: false });
        const api = getGridApi?.();
        if (api && (model !== undefined)) {
            if (typeof api.setColumnFilterModel === 'function') {
                await Promise.resolve(api.setColumnFilterModel(colId, model));
            }
            api.onFilterChanged?.();
        }
        onPendingChange();
        focusWithoutScroll(focusTarget);
    };

    const selectOperator = async (op) => {
        if (!activeCtx) return;
        const { colId, colMeta, btn } = activeCtx;
        const filterType = resolveColumnFilterType(colMeta) || 'text';
        const agOp = GRID_TO_AG_OP[op];
        if (!agOp) return;

        if (op === 'between' && (filterType === 'number' || filterType === 'date')) {
            renderBetweenSubview(filterType);
            return;
        }
        if (op === 'empty' || op === 'not_empty') {
            await applyColumnAndClose(colId, buildAgFilterModel(filterType, agOp), btn);
            return;
        }

        const currentModel = readCurrentColumnFilter(getGridApi?.(), colId);
        const currentGridOp = currentModel ? (AG_TO_GRID_OP[String(currentModel.type || currentModel.op || '').trim()] || null) : null;
        const scalar = readExistingScalarValue(currentModel, btn, filterType);
        if (scalar !== null) {
            await applyColumnAndClose(colId, buildAgFilterModel(filterType, agOp, scalar), btn);
            return;
        }

        pendingOperators.set(colId, op);
        await applyColumnAndClose(
            colId,
            currentGridOp === 'empty' || currentGridOp === 'not_empty' ? null : undefined,
            findColumnQbeControl(btn),
            { clearPending: false },
        );
    };

    const focusOptionAt = (index) => {
        if (optionButtons.length === 0) return;
        const clamped = ((index % optionButtons.length) + optionButtons.length) % optionButtons.length;
        focusWithoutScroll(optionButtons[clamped]);
    };

    const renderOperatorList = (focusMode = 'selected') => {
        if (!activeCtx || !menuEl) return;
        destroyDatePickers();
        activeView = 'list';
        menuEl.setAttribute('data-ui-op-view', 'list');
        optionButtons = [];

        const { colId, colMeta, ops } = activeCtx;
        const filterType = resolveColumnFilterType(colMeta) || 'text';
        const api = getGridApi?.();
        const currentOp = resolveEffectiveColumnOp(api, colId, colMeta, pendingOperators);

        const listEl = doc.createElement('div');
        listEl.className = 'ui-ag-operator-menu__list';
        listEl.setAttribute('role', 'listbox');
        listEl.setAttribute('aria-label', i18n?.qbe?.operator_menu || 'Filter operator');

        let selectedIndex = 0;
        ops.forEach((op, idx) => {
            const isSelected = op === currentOp;
            if (isSelected) selectedIndex = idx;

            const optBtn = doc.createElement('button');
            optBtn.type = 'button';
            optBtn.className = 'ui-ag-operator-menu__option ui-focus-ring';
            optBtn.setAttribute('role', 'option');
            optBtn.setAttribute('data-op', op);
            optBtn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            if (isSelected) optBtn.classList.add('is-selected');

            const glyph = doc.createElement('span');
            glyph.className = 'ui-ag-operator-menu__glyph';
            glyph.setAttribute('aria-hidden', 'true');
            glyph.textContent = QBE_OPERATOR_SYMBOLS[op] || '';

            const labelSpan = doc.createElement('span');
            labelSpan.className = 'ui-ag-operator-menu__label';
            labelSpan.textContent = operatorWordLabel(op, i18n, { filterType });

            optBtn.append(glyph, labelSpan);
            optBtn.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                void selectOperator(op);
            });
            optBtn.addEventListener('keydown', (event) => {
                const key = event.key;
                if (key === 'Tab') { close({ restoreFocus: false }); return; }
                const jumpMap = { ArrowDown: idx + 1, ArrowUp: idx - 1, Home: 0, End: optionButtons.length - 1 };
                if (Object.prototype.hasOwnProperty.call(jumpMap, key)) {
                    event.preventDefault(); event.stopPropagation();
                    focusOptionAt(jumpMap[key]);
                } else if (key === 'Enter' || key === ' ') {
                    event.preventDefault(); event.stopPropagation();
                    void selectOperator(op);
                }
            });

            optionButtons.push(optBtn);
            listEl.appendChild(optBtn);
        });

        menuEl.replaceChildren(listEl);
        reposition();

        if (focusMode === 'last') focusOptionAt(optionButtons.length - 1);
        else if (focusMode === 'first') focusOptionAt(0);
        else focusOptionAt(selectedIndex);
    };

    const renderBetweenSubview = (filterType) => {
        if (!activeCtx || !menuEl) return;
        destroyDatePickers();
        activeView = 'between';
        menuEl.setAttribute('data-ui-op-view', 'between');

        const { colId, colMeta, btn } = activeCtx;
        const api = getGridApi?.();
        const currentModel = readCurrentColumnFilter(api, colId);
        const colLabel = colMeta?.headerName || colMeta?.title || colId;

        const wrap = doc.createElement('div');
        wrap.className = 'ui-ag-operator-menu__between';

        const header = doc.createElement('div');
        header.className = 'ui-ag-operator-menu__between-head';

        const backBtn = doc.createElement('button');
        backBtn.type = 'button';
        backBtn.className = 'ui-ag-operator-menu__back ui-focus-ring';
        backBtn.setAttribute('aria-label', i18n?.qbe?.operator_menu || 'Filter operator');
        backBtn.textContent = '←';
        backBtn.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            renderOperatorList('selected');
        });

        const heading = doc.createElement('span');
        heading.className = 'ui-ag-operator-menu__between-title';
        heading.textContent = `${QBE_OPERATOR_SYMBOLS.between} ${operatorWordLabel('between', i18n, { filterType })}`;
        header.append(backBtn, heading);

        const fields = doc.createElement('div');
        fields.className = 'ui-ag-operator-menu__between-fields';

        const errorEl = doc.createElement('p');
        errorEl.className = 'ui-ag-operator-menu__error';
        errorEl.hidden = true;
        errorEl.setAttribute('role', 'alert');

        const fromLabel = i18n?.locale?.inRangeStart || 'From';
        const toLabel = i18n?.locale?.inRangeEnd || 'To';
        const applyLabel = i18n?.locale?.applyFilter || 'Apply';
        const resetLabel = i18n?.locale?.resetFilter || 'Reset';

        let readRange;
        let focusStart;

        if (filterType === 'date') {
            const initialFrom = parseGridDateInput(currentModel?.dateFrom ?? currentModel?.filter)?.iso || '';
            const initialTo = parseGridDateInput(currentModel?.dateTo)?.iso || '';
            const DateInputClass = createAdasiAgDateInputClass({ doc, win, i18n });

            const makeDateRow = (labelText, ariaPrefix, initialIso) => {
                const row = doc.createElement('div');
                row.className = 'ui-ag-operator-menu__field';
                const lbl = doc.createElement('span');
                lbl.className = 'ui-ag-operator-menu__field-label';
                lbl.textContent = labelText;

                const picker = new DateInputClass();
                picker.init({
                    column: { getColId: () => colId, getColDef: () => ({ headerName: `${colLabel} ${labelText}` }) },
                    filterParams: {},
                    onDateChanged: () => { errorEl.hidden = true; },
                });
                picker.setInputAriaLabel(`${ariaPrefix} (${colLabel})`);
                if (initialIso) picker.setDate(initialIso);
                datePickers.push(picker);

                row.append(lbl, picker.getGui());
                fields.appendChild(row);
                return picker;
            };

            const fromPicker = makeDateRow(fromLabel, i18n?.locale?.ariaFilterFromValue || fromLabel, initialFrom);
            const toPicker = makeDateRow(toLabel, i18n?.locale?.ariaFilterToValue || toLabel, initialTo);
            readRange = () => ({
                from: fromPicker.selectedIso || '',
                to: toPicker.selectedIso || '',
                focusFirstEmpty: () => focusWithoutScroll(fromPicker.selectedIso ? toPicker.triggerBtn : fromPicker.triggerBtn),
            });
            focusStart = () => focusWithoutScroll(fromPicker.triggerBtn);
        } else {
            const existingScalar = readExistingScalarValue(currentModel, btn, 'number');
            const initialFrom = currentModel?.type === 'inRange' ? currentModel.filter : existingScalar;
            const initialTo = currentModel?.type === 'inRange' ? currentModel.filterTo : null;

            const makeNumberRow = (labelText, ariaText, initialVal) => {
                const row = doc.createElement('label');
                row.className = 'ui-ag-operator-menu__field';
                const lbl = doc.createElement('span');
                lbl.className = 'ui-ag-operator-menu__field-label';
                lbl.textContent = labelText;
                const input = doc.createElement('input');
                input.type = 'number';
                input.step = 'any';
                input.className = 'ui-input ui-input--sm ui-ag-operator-menu__number';
                input.setAttribute('aria-label', `${ariaText} (${colLabel})`);
                input.placeholder = labelText;
                if (initialVal !== null && initialVal !== undefined && Number.isFinite(Number(initialVal))) {
                    input.value = String(initialVal);
                }
                input.addEventListener('input', () => { errorEl.hidden = true; });
                row.append(lbl, input);
                fields.appendChild(row);
                return input;
            };

            const fromInput = makeNumberRow(fromLabel, i18n?.locale?.ariaFilterFromValue || fromLabel, initialFrom);
            const toInput = makeNumberRow(toLabel, i18n?.locale?.ariaFilterToValue || toLabel, initialTo);
            readRange = () => ({
                from: fromInput.value.trim(),
                to: toInput.value.trim(),
                focusFirstEmpty: () => focusWithoutScroll(fromInput.value.trim() ? toInput : fromInput),
            });
            focusStart = () => focusWithoutScroll(fromInput);
        }

        const submitRange = async () => {
            const { from, to, focusFirstEmpty } = readRange();
            if (!from && !to) {
                await applyColumnAndClose(colId, null, btn);
                return;
            }
            if (!from || !to) {
                errorEl.textContent = `${fromLabel} & ${toLabel}`;
                errorEl.hidden = false;
                reposition();
                focusFirstEmpty();
                return;
            }
            if (filterType === 'number' && (!Number.isFinite(Number(from)) || !Number.isFinite(Number(to)))) {
                errorEl.textContent = `${fromLabel} & ${toLabel}`;
                errorEl.hidden = false;
                reposition();
                focusStart();
                return;
            }
            const [normFrom, normTo] = filterType === 'date'
                ? (from <= to ? [from, to] : [to, from])
                : (Number(from) <= Number(to) ? [Number(from), Number(to)] : [Number(to), Number(from)]);
            await applyColumnAndClose(colId, buildAgFilterModel(filterType, 'inRange', normFrom, normTo), btn);
        };

        wrap.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && String(event.target?.tagName || '').toUpperCase() === 'INPUT') {
                event.preventDefault();
                event.stopPropagation();
                void submitRange();
            }
        });

        const footer = doc.createElement('div');
        footer.className = 'ui-ag-operator-menu__between-actions';

        const resetBtn = doc.createElement('button');
        resetBtn.type = 'button';
        resetBtn.className = 'ui-ag-operator-menu__btn ui-focus-ring';
        resetBtn.setAttribute('data-op-range-reset', 'true');
        resetBtn.textContent = resetLabel;
        resetBtn.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            void applyColumnAndClose(colId, null, btn);
        });

        const applyBtn = doc.createElement('button');
        applyBtn.type = 'button';
        applyBtn.className = 'ui-ag-operator-menu__btn ui-ag-operator-menu__btn--primary ui-focus-ring';
        applyBtn.setAttribute('data-op-range-apply', 'true');
        applyBtn.textContent = applyLabel;
        applyBtn.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            void submitRange();
        });

        footer.append(resetBtn, applyBtn);
        wrap.append(header, fields, errorEl, footer);
        menuEl.replaceChildren(wrap);
        reposition();
        focusStart();
    };

    const attachOpenGlobalListeners = () => {
        const bind = (target, type, fn, opts) => {
            if (!target || typeof target.addEventListener !== 'function') return;
            target.addEventListener(type, fn, opts);
            openCleanups.push(() => target.removeEventListener(type, fn, opts));
        };

        bind(doc, 'pointerdown', (event) => {
            if (!isOpenState) return;
            if (menuEl?.contains?.(event.target) || activeCtx?.btn?.contains?.(event.target)) return;
            close({ restoreFocus: false });
        }, true);

        bind(doc, 'keydown', (event) => {
            if (!isOpenState || event.key !== 'Escape' || event.defaultPrevented) return;
            for (const cal of doc.querySelectorAll?.('.ui-calendar-panel') || []) {
                if (!cal.hidden) return;
            }
            haltEvent(event, true);
            close({ restoreFocus: true });
        });

        bind(win, 'resize', () => {
            lockedCoords = null;
            reposition();
        });
    };

    const openForColumn = (ctx, { focusMode = 'selected' } = {}) => {
        if (destroyed) return;
        if (isOpenState && activeCtx?.colId !== ctx.colId) close({ restoreFocus: false });
        const menu = ensureMenuElement();
        const host = getLayerHost();
        if (host && menu.parentNode !== host) host.appendChild(menu);

        activeCtx = ctx;
        isOpenState = true;
        menu.hidden = false;
        menu.setAttribute('data-ui-op-menu-open', 'true');
        ctx.btn.setAttribute('aria-haspopup', 'listbox');
        ctx.btn.setAttribute('aria-controls', menuId);
        ctx.btn.setAttribute('aria-expanded', 'true');
        if (typeof menu.showPopover === 'function' && !menu.matches?.(':popover-open')) {
            try { menu.showPopover(); } catch { /* noop */ }
        }
        detachOpenListeners();
        renderOperatorList(focusMode);
        attachOpenGlobalListeners();
    };

    const handleTriggerMousedown = (event) => {
        if (event.button === 0 && extractColumnContext(event.target, columnMetaMap)) haltEvent(event, true);
    };

    const handleTriggerTouch = (event) => {
        if (extractColumnContext(event.target, columnMetaMap)) haltEvent(event, false);
    };

    const handleTriggerClick = (event) => {
        const ctx = extractColumnContext(event.target, columnMetaMap);
        if (!ctx) return;
        haltEvent(event, true);
        if (isOpenState && activeCtx?.colId === ctx.colId) {
            close({ restoreFocus: true });
            return;
        }
        openForColumn(ctx, { focusMode: 'selected' });
    };

    const handleTriggerKeydown = (event) => {
        if (!['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(event.key)) return;
        const ctx = extractColumnContext(event.target, columnMetaMap);
        if (!ctx) return;
        haltEvent(event, true);
        openForColumn(ctx, { focusMode: event.key === 'ArrowUp' ? 'last' : 'selected' });
    };

    listen(viewportEl, 'mousedown', handleTriggerMousedown, true);
    listen(viewportEl, 'touchstart', handleTriggerTouch, true);
    listen(viewportEl, 'touchend', handleTriggerTouch, true);
    listen(viewportEl, 'click', handleTriggerClick, true);
    listen(viewportEl, 'keydown', handleTriggerKeydown, true);

    return {
        isOpen: () => isOpenState,
        close,
        destroy() {
            if (destroyed) return;
            destroyed = true;
            close({ restoreFocus: false });
            menuEl?.removeEventListener?.('wheel', onMenuWheel);
            menuEl?.remove?.();
            menuEl = null;
        },
    };
}
