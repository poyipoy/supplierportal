/**
 * Infor LN record-window scrolling for ADASI AG Grid ("records" mode).
 *
 * The grid holds exactly the rows that fit its viewport. A wheel tick, scrollbar arrow, track click,
 * thumb drag, PageUp/PageDown, Ctrl+Home/End, or an arrow key at the window edge asks the server for
 * the next window (`mode=infinite&start_row&end_row`); the visible rows change only after the server
 * answers (`transport.fetchRecordWindow`). Bursts of input coalesce into one request for the final
 * target, and a newer target aborts the older request.
 *
 * `auto` (the component default) resolves to `records` for the sole index grid in its section (the
 * nearest tab panel, else the page). Bulk-selectable grids, auto-height grids, and grids without a
 * data endpoint stay `paginated`, because a selection must survive paging and a window needs a height.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, formatTemplate } from './adasi-ag-dom.js';

export const WHEEL_ROWS_PER_TICK = 3;
const WHEEL_TICK_PX = 100;
const STEP_COALESCE_MS = 60;
const RESIZE_DEBOUNCE_MS = 150;
const HOLD_DELAY_MS = 400;
const HOLD_REPEAT_MS = 110;
const MIN_WINDOW = 3;
const MAX_WINDOW = 100;
const DEFAULT_WINDOW = 15;
const SECTION_SELECTOR = '[role="tabpanel"], .tab-pane';
const GRID_SELECTOR = '[data-adasi-ag-grid]';
const EXPLICIT_MODES = new Set(['paginated', 'infinite', 'records', 'local']);

function canUseRecords(config, container) {
    const dataUrl = String(config?.dataUrl || container?.dataset?.gridUrl || '').trim();
    return dataUrl !== '' && config?.height !== 'auto' && !container?.closest?.('dialog');
}

function canUseLocal(config, container) {
    const dataUrl = String(config?.dataUrl || container?.dataset?.gridUrl || '').trim();
    return dataUrl === '' && Array.isArray(config?.initialRows);
}

/** True when `container` is the only grid in its section (nearest tab panel, else the document). */
export function isSoleGridInSection(container, doc = container?.ownerDocument) {
    if (!container) return false;
    const scope = container.closest?.(SECTION_SELECTOR) || doc;
    const grids = Array.from(scope?.querySelectorAll?.(GRID_SELECTOR) || [])
        .filter((el) => !el.closest?.('dialog'))
        .filter((el) => (el.closest?.(SECTION_SELECTOR) || doc) === scope);
    return grids.length === 1 && grids[0] === container;
}

/**
 * Resolve `auto|paginated|infinite|records` and mirror the result on `data-grid-mode`. `auto` comes
 * from the Blade component default; a direct JS caller that names no mode keeps `paginated`.
 */
export function resolveGridMode({ container, config = {}, doc = container?.ownerDocument } = {}) {
    const requested = String(config.mode || container?.dataset?.gridMode || 'paginated').toLowerCase();
    let mode = EXPLICIT_MODES.has(requested) || requested === 'auto' ? requested : 'paginated';
    if (mode === 'auto') {
        const isIndex = String(config.variant || container?.dataset?.gridVariant || 'index') !== 'detail';
        mode = isIndex && canUseRecords(config, container) && isSoleGridInSection(container, doc) ? 'records' : 'paginated';
    } else if (mode === 'local' && !canUseLocal(config, container)) {
        mode = 'paginated';
    } else if (mode === 'records' && !canUseRecords(config, container)) {
        mode = 'paginated';
    }
    if (container?.dataset) container.dataset.gridMode = mode;
    return mode;
}

/** Rows that fit a body of `bodyHeight` px at `rowHeight` px, bounded to the server block size. */
export function computeRecordWindowSize(bodyHeight, rowHeight) {
    const h = Number(bodyHeight);
    const r = Number(rowHeight);
    if (!Number.isFinite(h) || h <= 0 || !Number.isFinite(r) || r <= 0) return 0;
    return Math.min(MAX_WINDOW, Math.max(MIN_WINDOW, Math.floor(h / r)));
}

export function clampRecordOffset(offset, total, size) {
    const max = Math.max(0, Math.floor(Number(total) || 0) - Math.max(1, Math.floor(Number(size) || 1)));
    return Math.min(max, Math.max(0, Math.floor(Number(offset) || 0)));
}

/** Convert one wheel event into whole ticks, carrying the remainder for smooth trackpads. */
export function wheelTicks(event, carry = 0, pageHeight = 600) {
    const dy = Number(event?.deltaY) || 0;
    const px = event?.deltaMode === 1 ? dy * 40 : (event?.deltaMode === 2 ? dy * pageHeight : dy);
    let next = carry + px;
    let ticks = Math.trunc(next / WHEEL_TICK_PX);
    if (ticks === 0 && Math.abs(px) >= 40) {
        // Discrete mouse notches below 100px (e.g. 53px) still move one tick each.
        ticks = Math.sign(px);
        next = 0;
    } else {
        next -= ticks * WHEEL_TICK_PX;
    }
    return { ticks, carry: next };
}

const FILL_MIN_PX = 288;
const FILL_SKIP_TAGS = new Set(['SCRIPT', 'STYLE', 'TEMPLATE', 'DIALOG', 'LINK', 'META']);
const px = (value) => Number.parseFloat(value) || 0;

/** True when `el` takes no space in the flow below the grid (hidden, out of flow, or non-visual). */
function isOutOfFlow(el, win) {
    if (FILL_SKIP_TAGS.has(el.tagName) || el.hidden || !el.getClientRects?.().length) return true;
    const position = win?.getComputedStyle?.(el)?.position;
    return position === 'absolute' || position === 'fixed';
}

/**
 * Height (px) the grid viewport can take so the page ends exactly at the bottom of its scroller, or
 * `null` when anything visible follows the grid (another section keeps its place) or the grid is hidden.
 * Bottom chrome = the grid's own footer + every ancestor's bottom margin, padding, and border.
 */
export function measureFillHeight({ container, viewportEl, doc = container?.ownerDocument, win = doc?.defaultView } = {}) {
    if (!container || !viewportEl?.getBoundingClientRect || !viewportEl.getClientRects?.().length || !win?.getComputedStyle) return null;
    const vr = viewportEl.getBoundingClientRect();
    let chrome = container.getBoundingClientRect().bottom - vr.bottom;
    let scroller = null;
    for (let el = container; el && el !== doc.documentElement; el = el.parentElement) {
        const elBottom = el.getBoundingClientRect().bottom;
        // Where this level's flow ends: an empty in-flow sibling still costs its gap/margins.
        let flowBottom = elBottom + px(win.getComputedStyle(el).marginBottom);
        for (let sib = el.nextElementSibling; sib; sib = sib.nextElementSibling) {
            if (isOutOfFlow(sib, win)) continue;
            const sr = sib.getBoundingClientRect();
            if (sr.height > 1) return null;
            flowBottom = Math.max(flowBottom, sr.bottom + px(win.getComputedStyle(sib).marginBottom));
        }
        const parent = el.parentElement;
        if (!parent) break;
        const pcs = win.getComputedStyle(parent);
        chrome += (flowBottom - elBottom) + px(pcs.paddingBottom) + px(pcs.borderBottomWidth);
        if (parent !== doc.body && /(auto|scroll)/.test(pcs.overflowY)) {
            scroller = parent;
            break;
        }
    }
    const height = scroller ? scroller.clientHeight : (doc.documentElement?.clientHeight || win.innerHeight || 0);
    const top = scroller
        ? vr.top - scroller.getBoundingClientRect().top - px(win.getComputedStyle(scroller).borderTopWidth) + scroller.scrollTop
        : vr.top + (win.scrollY || 0);
    return Math.floor(height - top - chrome);
}

/** A caller-set height, a dialog, or an MMT pane keeps its own size. */
export function canFillPage(container, viewportEl) {
    return !viewportEl?.style?.getPropertyValue?.('--ui-ag-grid-height')
        && !container.closest?.('dialog, [data-mmt-master-pane], [data-mmt-resizable]');
}

/** Height that fills the page, or 0: another section below the grid (or too little room) keeps the default height. */
export function pageFillHeight(refs) {
    const height = measureFillHeight(refs);
    return height !== null && height >= FILL_MIN_PX ? height : 0;
}

export function createRecordsController({
    container, viewportEl, config = {}, state, i18n = {}, doc, win, getGridApi, transport, listen,
    onWindowRowsApplied = null, inlineController = null,
}) {
    const t = i18n?.records || {};
    let pendingTarget = null;
    let pendingFocus = null;
    let dragPreviewOffset = null;
    let stepTimer = null;
    let resizeTimer = null;
    let holdTimer = null;
    let wheelCarry = 0;
    let dragging = false;
    let destroyed = false;

    state.offset = 0;
    state.windowSize = DEFAULT_WINDOW;
    viewportEl?.classList?.add?.('ui-ag-grid__viewport--records');
    if (viewportEl && !viewportEl.id) viewportEl.id = `${container.id || 'adasi-grid'}-viewport`;

    // ---- Scrollbar (pure DOM): Infor LN 6-button navigation + proportional track/thumb -----
    // Top trio: First Record, Previous Record(s), Previous Record
    // Bottom trio: Next Record, Next Record(s), Last Record
    // Every button uses `aria-disabled` (not native `disabled`) so hover/focus tooltips work at boundaries.
    const bar = doc.createElement('div');
    bar.className = 'ui-ag-records-scroll';
    bar.setAttribute('data-adasi-grid-records-scroll', '');
    bar.hidden = true;
    const makeNavButton = (kind, iconName, label) => {
        const btn = doc.createElement('button');
        btn.type = 'button';
        btn.tabIndex = -1;
        btn.className = `ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--${kind}`;
        btn.setAttribute('data-records-nav', kind);
        btn.setAttribute('aria-label', label);
        btn.setAttribute('aria-disabled', 'true');
        btn.setAttribute('data-ui-tooltip', label);
        btn.setAttribute('data-ui-tooltip-placement', 'left');
        const icon = cloneGridIcon(container, iconName, doc);
        if (icon) btn.appendChild(icon);
        return btn;
    };
    const firstBtn = makeNavButton('first', 'arrow-up-to-line', t.first_record || 'First Record');
    const prevPageBtn = makeNavButton('prev-page', 'chevrons-up', t.previous_records || 'Previous Record(s)');
    const upBtn = makeNavButton('up', 'chevron-up', t.previous_record || 'Previous Record');
    const downBtn = makeNavButton('down', 'chevron-down', t.next_record || 'Next Record');
    const nextPageBtn = makeNavButton('next-page', 'chevrons-down', t.next_records || 'Next Record(s)');
    const lastBtn = makeNavButton('last', 'arrow-down-to-line', t.last_record || 'Last Record');
    const track = doc.createElement('div');
    track.className = 'ui-ag-records-scroll__track';
    track.setAttribute('role', 'scrollbar');
    track.setAttribute('aria-orientation', 'vertical');
    track.setAttribute('aria-controls', viewportEl?.id || '');
    track.setAttribute('aria-label', t.position_label || 'Record position');
    track.setAttribute('aria-valuemin', '0');
    const thumb = doc.createElement('div');
    thumb.className = 'ui-ag-records-scroll__thumb';
    track.appendChild(thumb);
    bar.append(firstBtn, prevPageBtn, upBtn, track, downBtn, nextPageBtn, lastBtn);
    viewportEl?.appendChild?.(bar);

    const api = () => getGridApi?.();
    const maxOffset = () => Math.max(0, (Number(state.total) || 0) - state.windowSize);
    const baseOffset = () => (pendingTarget ?? state.offset ?? 0);
    // Rows area between the header and pinned rows, relative to the grid viewport. AG Grid 36 scrolls a
    // single `.ag-grid-viewport` with the header positioned inside it; older builds had `.ag-body-viewport`.
    const rowsArea = () => {
        const legacy = viewportEl?.querySelector?.('.ag-body-viewport') || null;
        const scroller = legacy || viewportEl?.querySelector?.('.ag-grid-viewport') || null;
        if (!scroller || typeof viewportEl?.getBoundingClientRect !== 'function') return null;
        const vr = viewportEl.getBoundingClientRect();
        const sr = scroller.getBoundingClientRect();
        let top = sr.top - vr.top;
        let height = Number(scroller.clientHeight) || 0;
        if (!legacy) {
            const h = (sel) => Number(scroller.querySelector?.(sel)?.offsetHeight) || 0;
            const above = h('.ag-header') + h('.ag-grid-pinned-top-rows-container');
            top += above;
            height -= above + h('.ag-grid-pinned-bottom-rows-container');
        }
        return { scroller, top: Math.max(0, Math.round(top)), height: Math.max(0, Math.round(height)) };
    };
    // The rail itself spans the grid's full right edge (below the corner filter button, down to the
    // horizontal scrollbar), so its length follows the grid height instead of only the row band.
    const railArea = () => {
        if (!viewportEl) return null;
        const corner = viewportEl.querySelector?.(':scope > .ui-ag-corner-filter');
        const top = corner && !corner.hidden ? Math.round(Number(corner.offsetHeight) || 0) : 0;
        const height = Math.max(0, Math.round((Number(viewportEl.clientHeight) || 0) - top));
        return height > 0 ? { top, height } : rowsArea();
    };
    const summaryEl = () => container.querySelector?.('[data-adasi-grid-footer] .ui-pagination__summary') || null;

    const windowText = (offset) => formatTemplate(i18n?.pagination?.summary_records || 'Records :first–:last of :total', {
        first: Math.min(state.total, offset + 1),
        last: Math.min(state.total, offset + state.windowSize),
        total: state.total,
    });

    const placeThumb = (offset) => {
        const trackH = Number(track.clientHeight) || 0;
        if (trackH <= 0 || state.total <= 0) return;
        const size = Math.max(20, Math.round(trackH * Math.min(1, state.windowSize / state.total)));
        const span = Math.max(0, trackH - size);
        const top = maxOffset() > 0 ? Math.round(span * (offset / maxOffset())) : 0;
        thumb.style.setProperty('--ui-ag-records-thumb-size', `${size}px`);
        thumb.style.setProperty('--ui-ag-records-thumb-offset', `${top}px`);
    };

    const sync = () => {
        if (destroyed) return;
        const isFlush = doc?.documentElement?.dataset?.surface === 'flush'
            || container?.classList?.contains?.('ui-ag-grid--flush');
        const scrollable = !state.isEmpty && Number(state.total) > state.windowSize;
        const showRail = scrollable || (!state.isEmpty && isFlush);
        bar.hidden = !showRail;
        container.toggleAttribute?.('data-records-scrollable', showRail);
        const area = showRail ? railArea() : null;
        if (area) {
            bar.style.setProperty('--ui-ag-records-top', `${area.top}px`);
            bar.style.setProperty('--ui-ag-records-height', `${area.height}px`);
        }
        const renderedOffset = clampRecordOffset(state.offset ?? 0, state.total, state.windowSize);
        const shown = dragPreviewOffset !== null ? dragPreviewOffset : renderedOffset;
        track.setAttribute('aria-valuemax', String(maxOffset()));
        track.setAttribute('aria-valuenow', String(shown));
        track.setAttribute('aria-valuetext', windowText(shown));
        thumb.classList.toggle('is-pending', pendingTarget !== null && pendingTarget !== state.offset);
        placeThumb(shown);
        const atStart = renderedOffset <= 0 ? 'true' : 'false';
        const atEnd = renderedOffset >= maxOffset() ? 'true' : 'false';
        firstBtn.setAttribute('aria-disabled', atStart);
        prevPageBtn.setAttribute('aria-disabled', atStart);
        upBtn.setAttribute('aria-disabled', atStart);
        downBtn.setAttribute('aria-disabled', atEnd);
        nextPageBtn.setAttribute('aria-disabled', atEnd);
        lastBtn.setAttribute('aria-disabled', atEnd);
        const CustomEvt = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
        if (CustomEvt) container.dispatchEvent?.(new CustomEvt('adasi:ag-grid:records-sync', { detail: { offset: shown, pending: pendingTarget !== null } }));
    };

    // Screen readers hear the real position: the grid only renders a window of the full result.
    const patchAriaRows = () => {
        if (destroyed) return;
        const gridRoleEl = viewportEl?.querySelector?.('[role="treegrid"], [role="grid"]');
        if (!gridRoleEl) return;
        const headerRows = viewportEl.querySelectorAll?.('.ag-header .ag-header-row')?.length || 1;
        gridRoleEl.setAttribute('aria-rowcount', String((Number(state.total) || 0) + headerRows));
        viewportEl.querySelectorAll?.('.ag-row[aria-rowindex]:not(.ag-row-pinned)').forEach((rowEl) => {
            const idx = Number(rowEl.getAttribute('row-index'));
            if (Number.isInteger(idx) && idx >= 0) rowEl.setAttribute('aria-rowindex', String(idx + state.offset + headerRows + 1));
        });
    };
    const schedulePatch = () => {
        if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(patchAriaRows);
        else patchAriaRows();
    };

    const focusRow = (rowIndex, column) => {
        const gridApi = api();
        const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
        if (!gridApi || count === 0) return;
        const idx = Math.min(count - 1, Math.max(0, rowIndex));
        const col = column || gridApi.getAllDisplayedColumns?.()?.[0];
        if (!col) return;
        gridApi.ensureIndexVisible?.(idx);
        gridApi.setFocusedCell?.(idx, col);
    };

    const run = async () => {
        stepTimer = null;
        if (destroyed || pendingTarget === null) return;
        const target = pendingTarget;
        const focus = pendingFocus;
        const result = await transport.fetchRecordWindow({ offset: target, announceWindow: Boolean(focus?.announce) });
        if (destroyed || pendingTarget !== target) return;
        pendingTarget = null;
        pendingFocus = null;
        dragPreviewOffset = null;
        sync();
        if (result?.ok && focus?.restore) focusRow(focus.rowIndex, focus.column);
    };

    /** Request window `offset`; rows and non-drag thumb position stay put until the server confirms it. */
    const goTo = (offset, { focusEdge = null, announceWindow = false, force = false, keepDragPreview = false, bypassGuard = false } = {}) => {
        const target = clampRecordOffset(offset, state.total, state.windowSize);
        if (!force && target === baseOffset()) return false;
        if (!bypassGuard && inlineController?.isDirty?.()) {
            void inlineController.guardTransition(
                () => goTo(target, { focusEdge, announceWindow, force: true, keepDragPreview, bypassGuard: true }),
                { onCancel: () => { dragPreviewOffset = null; sync(); } },
            );
            return false;
        }
        const gridApi = api();
        const focused = gridApi?.getFocusedCell?.();
        const hadFocus = Boolean(focused && viewportEl?.contains?.(doc?.activeElement));
        dragPreviewOffset = keepDragPreview ? target : null;
        pendingTarget = target;
        pendingFocus = {
            announce: announceWindow,
            restore: hadFocus || focusEdge !== null,
            column: focused?.column,
            rowIndex: focusEdge === 'last' ? state.windowSize - 1 : (focusEdge === 'first' ? 0 : (focused?.rowIndex ?? 0)),
        };
        sync();
        if (stepTimer) clearTimeout(stepTimer);
        stepTimer = setTimeout(() => void run(), STEP_COALESCE_MS);
        return true;
    };

    const step = (delta, opts) => goTo(baseOffset() + delta, opts);
    const page = (dir, opts) => step(dir * state.windowSize, opts);
    const first = (opts) => goTo(0, opts);
    const last = (opts) => goTo(maxOffset(), opts);
    const canGo = (dir) => (dir < 0 ? baseOffset() > 0 : baseOffset() < maxOffset());

    /** j/k (Infor next/previous record): move the cell cursor; at the window edge, fetch one more row. */
    const moveRecord = (delta) => {
        const gridApi = api();
        if (!gridApi) return;
        const focused = gridApi.getFocusedCell?.();
        const count = Number(gridApi.getDisplayedRowCount?.()) || 0;
        if (!focused || focused.rowPinned) {
            focusRow(0);
            return;
        }
        const next = focused.rowIndex + delta;
        if (next >= 0 && next < count) {
            focusRow(next, focused.column);
            return;
        }
        if (!step(delta, { focusEdge: delta > 0 ? 'last' : 'first', announceWindow: true })) focusRow(focused.rowIndex, focused.column);
    };

    const measure = () => {
        const rowHeight = Number(api()?.getGridOption?.('rowHeight')) || 36;
        return computeRecordWindowSize(rowsArea()?.height, rowHeight);
    };

    // Rows of the current window that do not fit, so growing back (filter row closed again) restores
    // them locally instead of a server round trip. Any server answer replaces them.
    let reserve = null;
    const displayedRows = () => {
        const rows = [];
        api()?.forEachNode?.((node) => { if (node?.data) rows.push(node.data); });
        return rows;
    };
    const showRows = (rows) => {
        api()?.setGridOption?.('rowData', rows);
        state.from = rows.length ? state.offset + 1 : 0;
        state.to = state.offset + rows.length;
        summaryEl()?.replaceChildren?.(doc.createTextNode(windowText(state.offset)));
        onWindowRowsApplied?.();
        sync();
        schedulePatch();
    };

    /** The row height changed: recompute how many rows fit. The caller applies the rows. */
    const remeasure = () => {
        state.windowSize = measure() || state.windowSize;
    };

    const applyMeasuredSize = () => {
        if (destroyed || state.isEmpty) return;
        const size = measure();
        if (size <= 0 || size === state.windowSize) {
            sync();
            return;
        }
        state.windowSize = size;
        const visible = Number(api()?.getDisplayedRowCount?.()) || 0;
        const wanted = Math.min(size, Math.max(0, (Number(state.total) || 0) - state.offset));
        if (pendingTarget !== null) {
            goTo(pendingTarget, { force: true });
        } else if (visible > size) {
            const rows = displayedRows();
            if (!reserve || reserve.offset !== state.offset || reserve.rows.length < rows.length) reserve = { offset: state.offset, rows };
            showRows(rows.slice(0, size));
        } else if (visible < wanted && reserve?.offset === state.offset && reserve.rows.length >= wanted) {
            showRows(reserve.rows.slice(0, size));
        } else if (visible < wanted) {
            goTo(state.offset, { force: true });
        } else {
            sync();
        }
    };

    // Grow the viewport to the bottom of the page when nothing follows the grid.
    const fillEligible = canFillPage(container, viewportEl);
    let filledPx = 0;
    const fitToPage = () => {
        if (destroyed || !fillEligible || !viewportEl.getClientRects?.().length) return; // hidden tab: wait
        const next = pageFillHeight({ container, viewportEl, doc, win });
        if (Math.abs(next - filledPx) <= 1) return;
        filledPx = next;
        // Flush surface pins the status bar to the panel bottom while the grid fills the page.
        if (container.dataset) container.dataset.gridFill = next ? 'true' : 'false';
        if (next) viewportEl.style.setProperty('--ui-ag-grid-height', `${next}px`);
        else viewportEl.style.removeProperty('--ui-ag-grid-height');
    };

    // ---- Input bindings ---------------------------------------------------------------------
    listen(viewportEl, 'wheel', (event) => {
        if (event.ctrlKey || event.shiftKey || Math.abs(event.deltaX) > Math.abs(event.deltaY)) return;
        if (!event.target?.closest?.('.ag-grid-viewport, .ag-body, .ag-body-viewport, .ag-floating-bottom, .ui-ag-records-scroll')) return;
        if (Number(state.total) <= state.windowSize) return;
        const dir = Math.sign(event.deltaY);
        if (dir === 0 || !canGo(dir)) return; // at the first/last window the page scrolls instead
        event.preventDefault();
        const res = wheelTicks(event, wheelCarry, Number(rowsArea()?.height) || 600);
        wheelCarry = res.carry;
        if (res.ticks !== 0) step(res.ticks * WHEEL_ROWS_PER_TICK);
    }, { passive: false });

    listen(viewportEl, 'keydown', (event) => {
        if (event.altKey || event.isComposing) return;
        const target = event.target;
        if (!target?.closest?.('.ag-row') || target.closest?.('input, select, textarea, [role="combobox"]')) return;
        const gridApi = api();
        const focused = gridApi?.getFocusedCell?.();
        const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
        const ctrl = event.ctrlKey || event.metaKey;
        const atBody = Boolean(focused && !focused.rowPinned);
        let handled = false;
        if (event.key === 'PageDown' && !ctrl) handled = page(1, { announceWindow: true });
        else if (event.key === 'PageUp' && !ctrl) handled = page(-1, { announceWindow: true });
        else if (event.key === 'Home' && ctrl) handled = first({ focusEdge: 'first', announceWindow: true });
        else if (event.key === 'End' && ctrl) handled = last({ focusEdge: 'last', announceWindow: true });
        else if (event.key === 'ArrowDown' && !ctrl && atBody && focused.rowIndex >= count - 1) handled = step(1, { focusEdge: 'last', announceWindow: true });
        else if (event.key === 'ArrowUp' && !ctrl && atBody && focused.rowIndex <= 0) handled = step(-1, { focusEdge: 'first', announceWindow: true });
        if (handled) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, { capture: true });

    const stopHold = () => {
        if (holdTimer) clearTimeout(holdTimer);
        holdTimer = null;
    };
    const bindRepeatButton = (btn, dir, runStep) => {
        listen(btn, 'pointerdown', (event) => {
            if (event.button !== 0 || btn.getAttribute?.('aria-disabled') === 'true') return;
            event.preventDefault(); // keep keyboard focus in the grid
            runStep();
            const repeat = () => {
                if (!canGo(dir)) {
                    stopHold();
                    return;
                }
                runStep();
                holdTimer = setTimeout(repeat, HOLD_REPEAT_MS);
            };
            stopHold();
            holdTimer = setTimeout(repeat, HOLD_DELAY_MS);
        });
        ['pointerup', 'pointerleave', 'pointercancel'].forEach((type) => listen(btn, type, stopHold));
    };
    const bindEdgeButton = (btn, runJump) => {
        listen(btn, 'pointerdown', (event) => {
            if (event.button !== 0 || btn.getAttribute?.('aria-disabled') === 'true') return;
            event.preventDefault();
            stopHold();
            runJump();
        });
    };
    bindEdgeButton(firstBtn, () => first({ focusEdge: 'first', announceWindow: true }));
    bindRepeatButton(prevPageBtn, -1, () => page(-1, { announceWindow: true }));
    bindRepeatButton(upBtn, -1, () => step(-1));
    bindRepeatButton(downBtn, 1, () => step(1));
    bindRepeatButton(nextPageBtn, 1, () => page(1, { announceWindow: true }));
    bindEdgeButton(lastBtn, () => last({ focusEdge: 'last', announceWindow: true }));

    const offsetFromPointer = (clientY) => {
        const rect = track.getBoundingClientRect();
        const thumbSize = Number(thumb.getBoundingClientRect?.().height) || 20;
        const span = Math.max(1, rect.height - thumbSize);
        const ratio = Math.min(1, Math.max(0, (clientY - rect.top - (thumbSize / 2)) / span));
        return Math.round(ratio * maxOffset());
    };
    const showSummary = (offset) => summaryEl()?.replaceChildren?.(doc.createTextNode(windowText(offset)));
    listen(track, 'pointerdown', (event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        if (event.target === thumb) {
            dragging = true;
            track.setPointerCapture?.(event.pointerId);
            thumb.classList.add('is-dragging');
            return;
        }
        const thumbRect = thumb.getBoundingClientRect();
        page(event.clientY < thumbRect.top ? -1 : 1);
    });
    listen(track, 'pointermove', (event) => {
        if (!dragging) return;
        // While dragging only the thumb and the footer preview move; rows wait for the release.
        const preview = offsetFromPointer(event.clientY);
        dragPreviewOffset = preview;
        placeThumb(preview);
        track.setAttribute('aria-valuetext', windowText(preview));
        showSummary(preview);
    });
    const endDrag = (event, { cancelled = false } = {}) => {
        if (!dragging) return;
        dragging = false;
        thumb.classList.remove('is-dragging');
        track.releasePointerCapture?.(event.pointerId);
        if (cancelled || !goTo(offsetFromPointer(event.clientY), { keepDragPreview: true })) {
            dragPreviewOffset = null;
            sync();
            showSummary(state.offset);
        }
    };
    listen(track, 'pointerup', (event) => endDrag(event));
    listen(track, 'pointercancel', (event) => endDrag(event, { cancelled: true }));

    listen(container, 'adasi:ag-grid:loaded', (event) => {
        const rows = event?.detail?.rows || [];
        reserve = rows.length > state.windowSize ? { offset: state.offset, rows } : null;
        dragPreviewOffset = null;
        sync();
        schedulePatch();
    });
    const refit = () => {
        fitToPage();
        applyMeasuredSize();
    };
    const scheduleRefit = () => {
        if (resizeTimer) clearTimeout(resizeTimer);
        resizeTimer = setTimeout(refit, RESIZE_DEBOUNCE_MS);
    };
    listen(doc, 'adasi:tab-shown', refit);
    listen(doc, 'adasi:workbench:resize', refit);
    if (win) listen(win, 'resize', scheduleRefit);

    const Observer = win?.ResizeObserver || (typeof ResizeObserver === 'function' ? ResizeObserver : null);
    const resizeObserver = Observer ? new Observer(scheduleRefit) : null;
    resizeObserver?.observe?.(viewportEl);
    // Content above or beside the grid (alerts, chips, a section added below) changes the room left.
    if (container.parentElement) resizeObserver?.observe?.(container.parentElement);
    // The header grows when the filter row opens. Resize the window in the same frame (observers run
    // before paint), so the toggle is one step: no clipped row, no later refetch.
    const headerEl = viewportEl?.querySelector?.('.ag-header');
    const headerObserver = Observer && headerEl ? new Observer(() => applyMeasuredSize()) : null;
    headerObserver?.observe?.(headerEl);

    // First window: fit the page, measure (falls back to the default while hidden), and show the SSR slice that fits.
    fitToPage();
    state.windowSize = measure() || DEFAULT_WINDOW;
    if (Array.isArray(config.initialRows) && config.initialRows.length > state.windowSize) {
        reserve = { offset: 0, rows: config.initialRows.slice() };
        api()?.setGridOption?.('rowData', config.initialRows.slice(0, state.windowSize));
    }
    api()?.addEventListener?.('modelUpdated', schedulePatch);

    return Object.freeze({
        goTo,
        step,
        page,
        first,
        last,
        canGo,
        moveRecord,
        sync,
        remeasure,
        getWindow: () => ({ offset: baseOffset(), size: state.windowSize, total: Number(state.total) || 0, pending: pendingTarget !== null }),
        destroy() {
            destroyed = true;
            dragPreviewOffset = null;
            if (stepTimer) clearTimeout(stepTimer);
            if (resizeTimer) clearTimeout(resizeTimer);
            stopHold();
            resizeObserver?.disconnect?.();
            headerObserver?.disconnect?.();
            api()?.removeEventListener?.('modelUpdated', schedulePatch);
            bar.remove?.();
        },
    });
}
