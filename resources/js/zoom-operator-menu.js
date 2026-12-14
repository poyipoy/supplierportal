/**
 * Shared Infor-style QBE operator symbol button, 3-bar active indicator, and floating operator
 * popover menu (`[A] Contains`, `[×] Does not contain`, `=`, `≠`, `>`, `≥`, `<`, `≤`,
 * `[…] Between`, `⊘ Empty`, `◎ Not empty`) for `<x-ui.infor-search-zoom-dialog>` and
 * `<x-ui.lookup-modal>`.
 *
 * Strictly pure DOM (`createElement`, `textContent`, template cloning). Zero `innerHTML` / `eval`.
 */

import { QBE_OPERATOR_SYMBOLS, operatorWordLabel } from './grid/adasi-ag-qbe.js';
import { createAdasiAgDateInputClass } from './grid/adasi-ag-date-input.js';
import { parseGridDateInput } from './grid/adasi-ag-calendar-dom.js';
import { resolveGridHorizontalBounds } from './adasi-select.js';
import {
    appendLookupFilterParam,
    applyLookupQbeScalar,
    buildZoomActiveIcon,
    buildZoomOpButton,
    formatZoomRangeDisplay,
    isZoomCriterionActive,
    normalizeZoomCriterion,
    resolveZoomColumnOperators,
    resolveZoomDefaultOp,
    resolveZoomEffectiveOp,
    resolveZoomFilterType,
    syncZoomOpButtonState,
} from './zoom-qbe-criteria.js';

export {
    appendLookupFilterParam,
    applyLookupQbeScalar,
    buildZoomActiveIcon,
    buildZoomOpButton,
    formatZoomRangeDisplay,
    isZoomCriterionActive,
    normalizeZoomCriterion,
    resolveZoomColumnOperators,
    resolveZoomDefaultOp,
    resolveZoomEffectiveOp,
    resolveZoomFilterType,
    syncZoomOpButtonState,
};

const MENU_ID_PREFIX = 'adasi-zoom-op-menu-';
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

function haltEvent(event, prevent = false) {
    if (prevent) event.preventDefault?.();
    event.stopPropagation?.();
    event.stopImmediatePropagation?.();
}

export function createZoomOperatorMenuController({
    hostDialogEl,
    doc = hostDialogEl?.ownerDocument || (typeof document !== 'undefined' ? document : null),
    win = doc?.defaultView || (typeof window !== 'undefined' ? window : null),
    i18n = {},
    getColumns = () => [],
    getFilters = () => ({}),
    getPendingOps = () => new Map(),
    onApplyCriterion = () => {},
    onPendingOpChange = () => {},
    onOpenStateChange = () => {},
} = {}) {
    if (!hostDialogEl || !doc) {
        return {
            isOpen: () => false,
            openForColumnKey: () => false,
            close: () => {},
            destroy: () => {},
        };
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

    const findColumnQbeControl = (colKey) => {
        const escaped = String(colKey || '').replace(/"/g, '\\"');
        return hostDialogEl.querySelector?.(`[data-zoom-qbe-col="${escaped}"]`) || null;
    };

    const readUncommittedScalar = (colKey, filterType) => {
        const ctrl = findColumnQbeControl(colKey);
        if (!ctrl || String(ctrl.tagName || '').toUpperCase() !== 'INPUT' || ctrl.disabled || ctrl.readOnly) {
            return null;
        }
        const raw = String(ctrl.value ?? '').trim();
        if (!raw) return null;
        if (filterType === 'number') {
            return Number.isFinite(Number(raw)) ? raw : null;
        }
        return raw;
    };

    const readExistingScalar = (colKey, colMeta, filterType) => {
        const filters = getFilters() || {};
        const crit = normalizeZoomCriterion(filters[colKey], colMeta);
        if (crit && crit.op !== 'empty' && crit.op !== 'not_empty' && crit.op !== 'between' && crit.val) {
            if (filterType === 'date') {
                const parsed = parseGridDateInput(crit.val);
                return parsed ? parsed.iso : null;
            }
            return crit.val;
        }
        return readUncommittedScalar(colKey, filterType);
    };

    const onMenuWheel = (event) => {
        event.stopPropagation?.();
        const canScroll = Boolean(menuEl && (menuEl.scrollHeight > menuEl.clientHeight + 1));
        const isHorizontal = Math.abs(Number(event.deltaX) || 0) > Math.abs(Number(event.deltaY) || 0);
        if ((!canScroll || isHorizontal) && event.cancelable) {
            event.preventDefault?.();
        }
    };

    const ensureMenuElement = () => {
        if (menuEl) return menuEl;
        menuEl = doc.createElement('div');
        menuEl.id = menuId;
        menuEl.className = 'ui-ag-operator-menu ui-zoom-operator-menu';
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
            menuEl.style.left = `${VIEWPORT_MARGIN}px`;
            menuEl.style.top = `${VIEWPORT_MARGIN}px`;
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

    const close = ({ restoreFocus = false } = {}) => {
        if (!isOpenState) return;
        const triggerBtn = activeCtx?.btn || null;
        isOpenState = false;
        activeCtx = null;
        lockedCoords = null;
        activeView = 'list';
        optionButtons = [];
        destroyDatePickers();
        detachOpenListeners();
        if (menuEl) {
            if (typeof menuEl.hidePopover === 'function' && menuEl.matches?.(':popover-open')) {
                try { menuEl.hidePopover(); } catch { /* noop */ }
            }
            menuEl.hidden = true;
            menuEl.setAttribute('data-ui-op-menu-open', 'false');
            menuEl.setAttribute('data-ui-op-view', 'list');
        }
        if (triggerBtn) {
            triggerBtn.setAttribute('aria-expanded', 'false');
        }
        onOpenStateChange(false);
        if (restoreFocus && triggerBtn) {
            focusWithoutScroll(triggerBtn);
        }
    };

    const applyCriterionAndClose = async (colKey, criterionOrNull, focusTarget, { clearPending = true } = {}) => {
        const pendingOps = getPendingOps();
        if (clearPending) pendingOps?.delete?.(colKey);
        close({ restoreFocus: false });
        if (criterionOrNull !== undefined) {
            await Promise.resolve(onApplyCriterion(colKey, criterionOrNull));
        }
        focusWithoutScroll(focusTarget || findColumnQbeControl(colKey));
    };

    const selectOperator = async (op) => {
        if (!activeCtx) return;
        const { colKey, colMeta, btn } = activeCtx;
        const filterType = resolveZoomFilterType(colMeta);

        if (op === 'between' && (filterType === 'number' || filterType === 'date')) {
            renderBetweenSubview(filterType);
            return;
        }
        if (op === 'empty' || op === 'not_empty') {
            await applyCriterionAndClose(colKey, { op }, findColumnQbeControl(colKey) || btn);
            return;
        }

        const filters = getFilters() || {};
        const currentCrit = normalizeZoomCriterion(filters[colKey], colMeta);
        const scalar = readExistingScalar(colKey, colMeta, filterType);
        if (scalar !== null) {
            await applyCriterionAndClose(colKey, { op, val: scalar }, findColumnQbeControl(colKey) || btn);
            return;
        }

        const pendingOps = getPendingOps();
        pendingOps?.set?.(colKey, op);
        onPendingOpChange(colKey, op);
        await applyCriterionAndClose(
            colKey,
            currentCrit && (currentCrit.op === 'empty' || currentCrit.op === 'not_empty' || currentCrit.op === 'between')
                ? null
                : undefined,
            findColumnQbeControl(colKey),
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

        const { colKey, colMeta, ops } = activeCtx;
        const filterType = resolveZoomFilterType(colMeta);
        const currentOp = resolveZoomEffectiveOp(colMeta, getFilters()?.[colKey], getPendingOps());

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
            if (isSelected) optBtn.classList?.add?.('is-selected');

            const glyph = doc.createElement('span');
            glyph.className = 'ui-ag-operator-menu__glyph';
            glyph.setAttribute('aria-hidden', 'true');
            glyph.textContent = QBE_OPERATOR_SYMBOLS[op] || '';

            const labelSpan = doc.createElement('span');
            labelSpan.className = 'ui-ag-operator-menu__label';
            labelSpan.textContent = operatorWordLabel(op, i18n, { filterType });

            optBtn.append(glyph, labelSpan);
            optBtn.addEventListener('click', (event) => {
                haltEvent(event, true);
                void selectOperator(op);
            });
            optBtn.addEventListener('keydown', (event) => {
                const key = event.key;
                if (key === 'Tab') {
                    close({ restoreFocus: false });
                    return;
                }
                const jumpMap = {
                    ArrowDown: idx + 1,
                    ArrowUp: idx - 1,
                    Home: 0,
                    End: optionButtons.length - 1,
                };
                if (Object.prototype.hasOwnProperty.call(jumpMap, key)) {
                    haltEvent(event, true);
                    focusOptionAt(jumpMap[key]);
                } else if (key === 'Enter' || key === ' ') {
                    haltEvent(event, true);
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

        const { colKey, colMeta, btn } = activeCtx;
        const currentCrit = normalizeZoomCriterion(getFilters()?.[colKey], colMeta);
        const colLabel = String(colMeta?.aria_label || colMeta?.label || colKey);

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
            haltEvent(event, true);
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
            const initialFrom = currentCrit?.op === 'between'
                ? (parseGridDateInput(currentCrit.val)?.iso || '')
                : (parseGridDateInput(currentCrit?.val)?.iso || '');
            const initialTo = currentCrit?.op === 'between'
                ? (parseGridDateInput(currentCrit.val_to)?.iso || '')
                : '';
            const DateInputClass = createAdasiAgDateInputClass({
                hostEl: hostDialogEl,
                i18n,
                doc,
                win,
            });

            const makeDateRow = (labelText, ariaPrefix, initialIso) => {
                const row = doc.createElement('div');
                row.className = 'ui-ag-operator-menu__field';
                const lbl = doc.createElement('span');
                lbl.className = 'ui-ag-operator-menu__field-label';
                lbl.textContent = labelText;

                const picker = new DateInputClass();
                picker.init({
                    location: 'filter',
                    eGridDiv: hostDialogEl,
                    onDateChanged: () => { errorEl.hidden = true; },
                });
                picker.setInputAriaLabel?.(`${ariaPrefix} (${colLabel})`);
                if (initialIso) picker.setDate?.(initialIso);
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
            const existingScalar = readExistingScalar(colKey, colMeta, 'number');
            const initialFrom = currentCrit?.op === 'between' ? currentCrit.val : existingScalar;
            const initialTo = currentCrit?.op === 'between' ? currentCrit.val_to : '';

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
                if (initialVal !== null && initialVal !== undefined && String(initialVal).trim() !== '' && Number.isFinite(Number(initialVal))) {
                    input.value = String(initialVal).trim();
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
                await applyCriterionAndClose(colKey, null, btn);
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
                : (Number(from) <= Number(to) ? [from, to] : [to, from]);
            await applyCriterionAndClose(colKey, { op: 'between', val: normFrom, val_to: normTo }, btn);
        };

        wrap.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && String(event.target?.tagName || '').toUpperCase() === 'INPUT') {
                haltEvent(event, true);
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
            haltEvent(event, true);
            void applyCriterionAndClose(colKey, null, btn);
        });

        const applyBtn = doc.createElement('button');
        applyBtn.type = 'button';
        applyBtn.className = 'ui-ag-operator-menu__btn ui-ag-operator-menu__btn--primary ui-focus-ring';
        applyBtn.setAttribute('data-op-range-apply', 'true');
        applyBtn.textContent = applyLabel;
        applyBtn.addEventListener('click', (event) => {
            haltEvent(event, true);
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
            openCleanups.push(() => target.removeEventListener?.(type, fn, opts));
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

    const resolveColumnContext = (btn) => {
        if (!btn) return null;
        const colKey = btn.getAttribute?.('data-zoom-op-btn') || '';
        const colMeta = (getColumns() || []).find((c) => c?.key === colKey) || null;
        const ops = colMeta ? resolveZoomColumnOperators(colMeta) : [];
        if (!colKey || !colMeta || ops.length === 0) return null;
        return { btn, colKey, colMeta, ops };
    };

    const openForColumn = (ctx, { focusMode = 'selected' } = {}) => {
        if (destroyed || !ctx) return false;
        if (isOpenState && activeCtx?.colKey !== ctx.colKey) {
            close({ restoreFocus: false });
        }
        const menu = ensureMenuElement();
        if (menu.parentNode !== hostDialogEl) {
            hostDialogEl.appendChild(menu);
        }
        activeCtx = ctx;
        isOpenState = true;
        lockedCoords = null;
        menu.hidden = false;
        menu.setAttribute('data-ui-op-menu-open', 'true');
        ctx.btn.setAttribute('aria-haspopup', 'listbox');
        ctx.btn.setAttribute('aria-controls', menuId);
        ctx.btn.setAttribute('aria-expanded', 'true');
        if (typeof menu.showPopover === 'function' && !menu.matches?.(':popover-open')) {
            try { menu.showPopover(); } catch { /* noop */ }
        }
        detachOpenListeners();
        onOpenStateChange(true);
        renderOperatorList(focusMode);
        attachOpenGlobalListeners();
        return true;
    };

    const handleTriggerClick = (event) => {
        const btn = event.target?.closest?.('[data-zoom-op-btn]');
        const ctx = resolveColumnContext(btn);
        if (!ctx) return;
        haltEvent(event, true);
        if (isOpenState && activeCtx?.colKey === ctx.colKey) {
            close({ restoreFocus: true });
            return;
        }
        openForColumn(ctx, { focusMode: 'selected' });
    };

    const handleTriggerKeydown = (event) => {
        if (!['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(event.key)) return;
        const btn = event.target?.closest?.('[data-zoom-op-btn]');
        const ctx = resolveColumnContext(btn);
        if (!ctx) return;
        haltEvent(event, true);
        openForColumn(ctx, { focusMode: event.key === 'ArrowUp' ? 'last' : 'selected' });
    };

    hostDialogEl.addEventListener?.('click', handleTriggerClick, true);
    hostDialogEl.addEventListener?.('keydown', handleTriggerKeydown, true);

    return {
        isOpen: () => isOpenState,
        openForColumnKey(colKey, focusMode = 'selected') {
            const escaped = String(colKey || '').replace(/"/g, '\\"');
            const btn = hostDialogEl.querySelector?.(`[data-zoom-op-btn="${escaped}"]`) || null;
            const ctx = resolveColumnContext(btn);
            return openForColumn(ctx, { focusMode });
        },
        close,
        destroy() {
            if (destroyed) return;
            destroyed = true;
            close({ restoreFocus: false });
            hostDialogEl.removeEventListener?.('click', handleTriggerClick, true);
            hostDialogEl.removeEventListener?.('keydown', handleTriggerKeydown, true);
            menuEl?.removeEventListener?.('wheel', onMenuWheel);
            menuEl?.remove?.();
            menuEl = null;
        },
    };
}
