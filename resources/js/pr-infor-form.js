/**
 * Infor LN tdpur2600m000 Purchase Requisition Create/Edit Form controller.
 *
 * Responsibilities:
 * - Top Form Command Bar (Save & Exit, Save, Revert, Refresh, Delete, Text, Submit, Help)
 * - 3 horizontal underline tabs (Requisition, Requisition Details, Remarks & Summary)
 *   with WAI-ARIA arrow-key navigation and automatic invalid-field tab reveal
 * - Horizontal splitter resizing header pane vs Requisition Lines pane (localStorage persisted)
 * - Requisition Lines satellite mini-toolbar: checkbox selection + Shift-range,
 *   Duplicate Line(s), Delete Line(s), Remark popover trigger, row nav, client-side Filter Row
 *   (uses row.hidden, never detaches DOM inputs so every items[i][*] submits intact)
 *
 * Strictly zero innerHTML, outerHTML, insertAdjacentHTML, eval, or raw hex colors.
 */

import { syncFilterToggleIcons } from './grid/adasi-ag-dom.js';
import { measureFillHeight } from './grid/adasi-ag-records.js';
import { createInforSearchDialog } from './infor-search-dialog.js';
import { setPaneCollapsedState } from './splitter.js';

const SPLIT_STORAGE_KEY = 'adasi.pr.form.split';
const LINES_FILL_MIN_PX = 288;
// Below this rail height the page-jump buttons hide so the track keeps room for the thumb.
const LINES_RAIL_COMPACT_PX = 216;
const LINES_MIN_STEP_PX = 24;
const DESKTOP_BREAKPOINT = 768;

function matchesLineValue(actual, expected, colKey, exactCols, forceExact = false) {
    if (!expected) return true;
    const hasExact = forceExact || Boolean(exactCols?.has?.(colKey));
    return hasExact ? actual === expected : actual.includes(expected);
}

export function matchPrLineFilter(rowValues, filters, { exactCols = null } = {}) {
    const query = String(filters?.global || '').trim().toLowerCase();
    const lineQ = String(filters?.line || '').trim().toLowerCase();
    const materialQ = String(filters?.material || '').trim().toLowerCase();
    const hsQ = String(filters?.hs_code || '').trim().toLowerCase();
    const gradeQ = String(filters?.grade || '').trim().toLowerCase();
    const shapeQ = String(filters?.shape || '').trim().toLowerCase();
    const qtyQ = String(filters?.quantity || '').trim().toLowerCase();
    const unitQ = String(filters?.unit || '').trim().toLowerCase();
    const remarkQ = String(filters?.remark || '').trim().toLowerCase();

    const line = String(rowValues?.line || '').trim().toLowerCase();
    const material = String(rowValues?.material || '').trim().toLowerCase();
    const hs = String(rowValues?.hs_code || '').trim().toLowerCase();
    const grade = String(rowValues?.grade || '').trim().toLowerCase();
    const shape = String(rowValues?.shape || '').trim().toLowerCase();
    const qty = String(rowValues?.quantity || '').trim().toLowerCase();
    const unit = String(rowValues?.unit || '').trim().toLowerCase();
    const remark = String(rowValues?.remark || '').trim().toLowerCase();

    if (query) {
        const haystack = `${line} ${material} ${hs} ${grade} ${shape} ${qty} ${unit} ${remark}`;
        if (!haystack.includes(query)) return false;
    }
    if (!matchesLineValue(line, lineQ, 'line', exactCols, false)) return false;
    if (!matchesLineValue(material, materialQ, 'material', exactCols)) return false;
    if (!matchesLineValue(hs, hsQ, 'hs_code', exactCols)) return false;
    if (!matchesLineValue(grade, gradeQ, 'grade', exactCols)) return false;
    if (!matchesLineValue(shape, shapeQ, 'shape', exactCols, true)) return false;
    if (!matchesLineValue(qty, qtyQ, 'quantity', exactCols, false)) return false;
    if (!matchesLineValue(unit, unitQ, 'unit', exactCols)) return false;
    if (!matchesLineValue(remark, remarkQ, 'remark', exactCols)) return false;

    return true;
}

export function resolvePrDetailColumnMap(heads) {
    const cols = [];
    Array.from(heads || []).forEach((head) => {
        const span = Math.max(1, Number(head?.colSpan) || 1);
        const tab = head?.dataset?.prDetailTab || '';
        const label = String(head?.textContent || '').replace(/\s+/g, ' ').trim();
        for (let s = 0; s < span; s += 1) {
            cols.push({ tab, label });
        }
    });
    return cols;
}

function clampRatio(raw, min = 0, max = 100, fallback = 36) {
    const hasValue = raw !== null && raw !== undefined && String(raw).trim() !== '';
    const n = hasValue ? Number(raw) : NaN;
    const v = Number.isFinite(n) ? Math.round(n) : fallback;
    return Math.min(max, Math.max(min, v));
}

function isEditableElement(target) {
    if (!(target instanceof Element)) return false;
    if (target.isContentEditable) return true;
    const tag = target.tagName.toUpperCase();
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
}

/** Thumb size/offset (px) for a native scroller shown on a rail track of `trackHeight` px. */
export function computeLinesThumb({ scrollTop = 0, scrollHeight = 0, clientHeight = 0, trackHeight = 0 } = {}) {
    const max = Math.max(0, scrollHeight - clientHeight);
    const track = Math.max(0, trackHeight);
    const size = Math.min(track, Math.max(20, Math.round(track * (scrollHeight > 0 ? Math.min(1, clientHeight / scrollHeight) : 1))));
    const offset = max > 0 ? Math.round((track - size) * Math.min(1, Math.max(0, scrollTop / max))) : 0;
    return { max, size, offset, atStart: scrollTop <= 0, atEnd: scrollTop >= max - 1 };
}

/**
 * Requisition Lines scrolling: the table fills the pane down to its status bar, and an Infor LN
 * 6-button rail (`_infor_lines_scroll.blade.php`) drives the native scroller. The scroller keeps
 * native keyboard/wheel/touch scrolling; only its vertical bar is clipped out (see workbench.css).
 */
function bindPrLinesScroll(shellEl) {
    const wrapEl = shellEl.querySelector('[data-pr-lines-wrap]');
    const scrollEl = wrapEl?.querySelector('#prTableContainer');
    const railEl = wrapEl?.querySelector('[data-pr-lines-scroll]');
    const paneEl = wrapEl?.closest('.ui-infor-form__lines-pane');
    const trackEl = railEl?.querySelector('[data-pr-scroll-track]');
    const thumbEl = railEl?.querySelector('[data-pr-scroll-thumb]');
    if (!wrapEl || !scrollEl || !railEl || !trackEl || !thumbEl) return { refresh: () => {} };

    const win = wrapEl.ownerDocument?.defaultView || window;
    const theadEl = scrollEl.querySelector('thead');
    const firstHeadRow = theadEl?.querySelector('tr');
    const tfootEl = scrollEl.querySelector('tfoot');
    const buttons = Array.from(railEl.querySelectorAll('[data-pr-scroll]'));
    wrapEl.dataset.prLinesRail = 'true';
    railEl.hidden = false;

    const visible = () => scrollEl.getClientRects().length > 0;
    const rowStep = () => {
        const row = Array.from(scrollEl.querySelectorAll('tbody > tr')).find((r) => !r.hidden && r.offsetHeight > 0);
        return Math.max(LINES_MIN_STEP_PX, row?.offsetHeight || 40);
    };
    const pageStep = () => {
        const body = scrollEl.clientHeight - (theadEl?.offsetHeight || 0) - (tfootEl?.offsetHeight || 0);
        return Math.max(rowStep(), body - rowStep());
    };
    const maxScroll = () => Math.max(0, scrollEl.scrollHeight - scrollEl.clientHeight);
    const scrollToTop = (top) => {
        scrollEl.scrollTop = Math.min(maxScroll(), Math.max(0, Math.round(top)));
    };

    const syncThumb = () => {
        const geo = computeLinesThumb({
            scrollTop: scrollEl.scrollTop,
            scrollHeight: scrollEl.scrollHeight,
            clientHeight: scrollEl.clientHeight,
            trackHeight: trackEl.clientHeight,
        });
        thumbEl.hidden = geo.max <= 0;
        thumbEl.style.setProperty('--ui-ag-records-thumb-size', `${geo.size}px`);
        thumbEl.style.setProperty('--ui-ag-records-thumb-offset', `${geo.offset}px`);
        buttons.forEach((btn) => {
            const backward = ['first', 'prev-page', 'up'].includes(btn.dataset.prScroll);
            btn.setAttribute('aria-disabled', String(backward ? geo.atStart : geo.atEnd));
        });
        const pct = geo.max > 0 ? Math.round((scrollEl.scrollTop / geo.max) * 100) : 0;
        trackEl.setAttribute('aria-valuenow', String(pct));
        trackEl.setAttribute('aria-valuetext', `${pct}%`);
    };

    // The rail runs from below the header rows to the bottom of the scroll area (above the horizontal bar).
    const placeRail = () => {
        if (!visible()) return;
        const sbw = Math.max(0, scrollEl.offsetWidth - scrollEl.clientWidth);
        wrapEl.style.setProperty('--pr-lines-native-sbw', `${sbw}px`);
        const headH = Math.round(theadEl?.offsetHeight || 0);
        if (firstHeadRow) scrollEl.style.setProperty('--ui-table-sticky-head-row', `${Math.round(firstHeadRow.getBoundingClientRect().height)}px`);
        railEl.style.setProperty('--ui-ag-records-top', `${headH}px`);
        wrapEl.style.setProperty('--ui-ag-corner-header-height', `${headH}px`);
        const railH = Math.max(0, scrollEl.clientHeight - headH);
        railEl.style.setProperty('--ui-ag-records-height', `${railH}px`);
        railEl.classList.toggle('is-compact', railH < LINES_RAIL_COMPACT_PX);
        syncThumb();
    };

    const fill = () => {
        if (!visible() || !paneEl) return;
        const height = measureFillHeight({ container: paneEl, viewportEl: scrollEl });
        if (height === null) {
            delete wrapEl.dataset.prLinesFill;
            wrapEl.style.removeProperty('--pr-lines-fill-height');
        } else {
            wrapEl.dataset.prLinesFill = 'true';
            wrapEl.style.setProperty('--pr-lines-fill-height', `${Math.max(LINES_FILL_MIN_PX, height)}px`);
        }
    };

    let frame = 0;
    const schedule = (withFill) => {
        if (frame) return;
        frame = (win.requestAnimationFrame || ((cb) => win.setTimeout(cb, 16)))(() => {
            frame = 0;
            if (withFill) fill();
            placeRail();
        });
    };

    scrollEl.addEventListener('scroll', syncThumb, { passive: true });

    railEl.addEventListener('click', (event) => {
        const btn = event.target?.closest?.('[data-pr-scroll]');
        if (!btn || btn.getAttribute('aria-disabled') === 'true') return;
        const top = scrollEl.scrollTop;
        const targets = {
            first: 0,
            'prev-page': top - pageStep(),
            up: top - rowStep(),
            down: top + rowStep(),
            'next-page': top + pageStep(),
            last: maxScroll(),
        };
        scrollToTop(targets[btn.dataset.prScroll] ?? top);
    });

    // Track click pages toward the pointer; dragging the thumb maps pixels to scroll position.
    let drag = null;
    trackEl.addEventListener('pointerdown', (event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        if (event.target === thumbEl) {
            const geo = computeLinesThumb({
                scrollTop: scrollEl.scrollTop,
                scrollHeight: scrollEl.scrollHeight,
                clientHeight: scrollEl.clientHeight,
                trackHeight: trackEl.clientHeight,
            });
            drag = { y: event.clientY, top: scrollEl.scrollTop, perPx: geo.max / Math.max(1, trackEl.clientHeight - geo.size) };
            thumbEl.classList.add('is-dragging');
            trackEl.setPointerCapture?.(event.pointerId);
            return;
        }
        const thumbTop = thumbEl.getBoundingClientRect().top;
        scrollToTop(scrollEl.scrollTop + (event.clientY < thumbTop ? -pageStep() : pageStep()));
    });
    trackEl.addEventListener('pointermove', (event) => {
        if (drag) scrollToTop(drag.top + (event.clientY - drag.y) * drag.perPx);
    });
    const endDrag = () => {
        drag = null;
        thumbEl.classList.remove('is-dragging');
    };
    trackEl.addEventListener('pointerup', endDrag);
    trackEl.addEventListener('lostpointercapture', endDrag);

    win.addEventListener('resize', () => schedule(true));
    if (typeof win.ResizeObserver === 'function') {
        const fillObserver = new win.ResizeObserver(() => schedule(true));
        [shellEl.querySelector('[data-pr-header-pane]'), paneEl].forEach((el) => el && fillObserver.observe(el));
        const layoutObserver = new win.ResizeObserver(() => schedule(false));
        [scrollEl, theadEl, scrollEl.querySelector('table')].forEach((el) => el && layoutObserver.observe(el));
    }

    fill();
    placeRail();
    return { refresh: () => schedule(true) };
}

const LINE_DETAIL_TABS = ['item', 'quantity', 'remark'];
// Keys the line matrix uses to move between cells; inside the detail form they stay with the field.
const LINE_DETAIL_FIELD_KEYS = new Set(['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'PageUp', 'PageDown', 'Enter']);

/** Next line for a toolbar nav command (`first|prev|next|last`) relative to `current`, or null. */
export function lineDetailTarget(rows, current, dir) {
    if (!rows.length) return null;
    const at = Math.max(0, rows.indexOf(current));
    const index = { first: 0, prev: Math.max(0, at - 1), next: Math.min(rows.length - 1, at + 1), last: rows.length - 1 }[dir];
    return index === undefined ? null : rows[index];
}

/**
 * Infor LN line detail (tdpur2502m000 pattern): the arrow on a line swaps the Requisition Lines grid
 * for that line laid out as a tabbed form. It is the same <tr> restyled (workbench.css), so every edit
 * goes through the row's real inputs, lookups, and calculations, and submits with the form as before.
 */
function bindPrLineDetail(shellEl, { onChange } = {}) {
    const barEl = shellEl.querySelector('[data-pr-line-detail-bar]');
    const wrapEl = shellEl.querySelector('[data-pr-lines-wrap]');
    const tableEl = wrapEl?.querySelector('#itemsTable');
    const bodyEl = tableEl?.querySelector('#itemsBody');
    if (!barEl || !wrapEl || !tableEl || !bodyEl) return { isOpen: () => false, close: () => {}, openRemark: () => false };

    const tabs = Array.from(barEl.querySelectorAll('[data-pr-line-detail-tab]'));
    const positionEl = barEl.querySelector('[data-pr-line-detail-position]');
    let row = null;
    let tab = LINE_DETAIL_TABS[0];

    const lineRows = () => Array.from(bodyEl.querySelectorAll(':scope > tr.item-row')).filter((r) => !r.hidden);

    // Each cell takes its label and tab from the header cell at its expanded column slot (honoring colspan).
    const labelCells = (target) => {
        const cols = resolvePrDetailColumnMap(tableEl.querySelectorAll('thead > tr.pr-group-header > th'));
        Array.from(target.children).forEach((cell, i) => {
            const col = cols[i];
            cell.dataset.prDetailTab = col?.tab || '';
            cell.dataset.prDetailLabel = cell.dataset.prDetailFixedLabel || col?.label || '';
        });
    };

    const selectTab = (key, { focusTab = false } = {}) => {
        tab = LINE_DETAIL_TABS.includes(key) ? key : LINE_DETAIL_TABS[0];
        if (row) wrapEl.dataset.prLineDetail = tab;
        tabs.forEach((btn) => {
            const on = btn.dataset.prLineDetailTab === tab;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-selected', String(on));
            btn.tabIndex = on ? 0 : -1;
            if (on && focusTab) btn.focus();
        });
        onChange?.();
    };

    // Focus lands on the active tab, not a field: focusing Material would open its suggestion list.
    const focusActiveTab = () => tabs.find((btn) => btn.dataset.prLineDetailTab === tab)?.focus();

    const open = (target, { focus = true } = {}) => {
        if (!target) return;
        row?.classList.remove('is-detail-row');
        row = target;
        labelCells(row);
        row.classList.add('is-detail-row');
        barEl.hidden = false;
        wrapEl.dataset.prLineDetail = tab;
        if (positionEl) positionEl.textContent = (row.querySelector('[data-pr-row-number]')?.textContent || '').trim();
        selectTab(tab);
        wrapEl.querySelector('#prTableContainer')?.scrollTo?.({ top: 0, left: 0 });
        if (focus) focusActiveTab();
    };

    const close = ({ restoreFocus = true } = {}) => {
        if (!row) return;
        const last = row;
        row.classList.remove('is-detail-row');
        row = null;
        delete wrapEl.dataset.prLineDetail;
        barEl.hidden = true;
        onChange?.();
        if (restoreFocus) {
            const opener = last.isConnected ? last.querySelector('[data-pr-line-detail-open]') : null;
            (opener || wrapEl.querySelector('#prTableContainer'))?.focus?.();
            if (opener) last.scrollIntoView?.({ block: 'nearest' });
        }
    };

    bodyEl.addEventListener('click', (event) => {
        const opener = event.target instanceof Element ? event.target.closest('[data-pr-line-detail-open]') : null;
        if (!opener) return;
        event.preventDefault();
        open(opener.closest('tr'));
    });

    barEl.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest('[data-pr-line-detail-close]')) { close(); return; }
        const tabBtn = target?.closest('[data-pr-line-detail-tab]');
        if (tabBtn) selectTab(tabBtn.dataset.prLineDetailTab, { focusTab: true });
    });

    barEl.addEventListener('keydown', (event) => {
        const tabBtn = event.target instanceof Element ? event.target.closest('[data-pr-line-detail-tab]') : null;
        if (!tabBtn) return;
        const at = LINE_DETAIL_TABS.indexOf(tabBtn.dataset.prLineDetailTab);
        const next = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: LINE_DETAIL_TABS.length - 1 }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        selectTab(LINE_DETAIL_TABS[(next + LINE_DETAIL_TABS.length) % LINE_DETAIL_TABS.length], { focusTab: true });
    });

    // Matrix cell navigation would jump to lines hidden behind the detail form.
    bodyEl.addEventListener('keydown', (event) => {
        if (!row || !LINE_DETAIL_FIELD_KEYS.has(event.key)) return;
        event.stopPropagation();
        if (event.key === 'Enter' && event.target instanceof Element && event.target.matches('input, select')) event.preventDefault();
    });

    // Escape returns to the lines, unless it is closing the material suggestions first.
    wrapEl.addEventListener('keydown', (event) => {
        if (!row || event.key !== 'Escape' || event.defaultPrevented) return;
        const search = event.target instanceof Element ? event.target.closest('.material-master-search') : null;
        const results = search?.closest('tr')?.querySelector('.material-search-results');
        if (results && !results.classList.contains('tw:hidden')) return;
        if (event.target instanceof Element && event.target.closest('[data-remark-popover]:not([hidden])')) return;
        event.preventDefault();
        close();
    });

    // Toolbar First/Previous/Next/Last move the detail form between lines while it is open.
    shellEl.addEventListener('click', (event) => {
        const nav = row && event.target instanceof Element ? event.target.closest('[data-pr-line-nav]') : null;
        if (!nav || nav.getAttribute('aria-disabled') === 'true') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const target = lineDetailTarget(lineRows(), row, nav.dataset.prLineNav);
        if (target && target !== row) open(target);
    }, true);

    if (typeof MutationObserver === 'function') {
        new MutationObserver(() => {
            if (row && !row.isConnected) close();
        }).observe(bodyEl, { childList: true });
    }

    // The Remark line command opens the line on its Remark tab, where the remark is a full text box.
    const openRemark = (target) => {
        if (!target) return false;
        open(target, { focus: false });
        selectTab('remark');
        target.querySelector('.pr-remark-field')?.focus();
        return true;
    };

    return { isOpen: () => row !== null, close, openRemark };
}

export function bindPrSplitter(shellEl) {
    const splitterEl = shellEl.querySelector('[data-pr-splitter]');
    const headerPane = shellEl.querySelector('[data-pr-header-pane]');
    const liveEl = shellEl.querySelector('[data-pr-splitter-live]');
    if (!splitterEl) {
        return {
            reset: () => {},
            isCollapsed: () => false,
            restoreIfCollapsed: () => {},
            destroy: () => {},
        };
    }

    const defaultRatio = 36;
    const minRatio = 0;
    const maxRatio = 100;
    let ratio = defaultRatio;
    try {
        const stored = window.localStorage?.getItem(SPLIT_STORAGE_KEY);
        if (stored !== null && stored.trim() !== '') {
            const parsed = clampRatio(stored, minRatio, maxRatio, defaultRatio);
            if (parsed > 0 && parsed < 100) ratio = parsed;
        }
    } catch {}

    let dragState = null;

    const announce = (text) => {
        if (!liveEl) return;
        liveEl.textContent = '';
        window.requestAnimationFrame?.(() => {
            liveEl.textContent = text;
        });
    };

    const ratioFromPx = (px, span) => {
        if (px <= 0) return 0;
        return Math.max(1, Math.round((px / span) * 100));
    };

    const resolveDragBounds = (span) => {
        const minPx = Math.round((span * minRatio) / 100);
        const maxPxLimit = Math.round((span * maxRatio) / 100);
        if (!headerPane) {
            return {
                minPx,
                maxPx: maxPxLimit,
                currentHeight: Math.round((span * ratio) / 100),
            };
        }
        const currentHeight = Math.round(headerPane.getBoundingClientRect().height || 0);
        const naturalMax = Math.max(currentHeight, Math.round(headerPane.scrollHeight || currentHeight));
        return {
            minPx,
            maxPx: Math.max(minPx, Math.min(naturalMax, maxPxLimit)),
            currentHeight,
        };
    };

    const syncDom = ({ maxPx = null } = {}) => {
        const isDesktop = (window.innerWidth || 1280) >= DESKTOP_BREAKPOINT;
        const isCollapsed = isDesktop && ratio <= 0;
        if (isDesktop) {
            shellEl.style.setProperty('--ui-pr-header-ratio', `${ratio}vh`);
            if (maxPx !== null && Number.isFinite(maxPx) && maxPx >= 0) {
                shellEl.style.setProperty('--ui-pr-header-max', `${Math.round(maxPx)}px`);
            } else {
                shellEl.style.removeProperty('--ui-pr-header-max');
            }
            if (splitterEl.dataset) {
                if (isCollapsed) {
                    splitterEl.dataset.paneEdge = 'start';
                } else {
                    delete splitterEl.dataset.paneEdge;
                }
            }
        } else {
            shellEl.style.removeProperty('--ui-pr-header-ratio');
            shellEl.style.removeProperty('--ui-pr-header-max');
            if (splitterEl.dataset) {
                delete splitterEl.dataset.paneEdge;
            }
        }
        if (headerPane) {
            setPaneCollapsedState(headerPane, isCollapsed);
        }
        splitterEl.setAttribute('aria-valuemin', String(minRatio));
        splitterEl.setAttribute('aria-valuemax', String(maxRatio));
        splitterEl.setAttribute('aria-valuenow', String(ratio));
        splitterEl.setAttribute('aria-valuetext', `${ratio}%`);
    };

    const clearStorage = () => {
        try {
            window.localStorage?.removeItem(SPLIT_STORAGE_KEY);
        } catch {}
    };

    const commit = (next, { persist = true, clear = false, maxPx = null } = {}) => {
        ratio = clampRatio(next, minRatio, maxRatio, defaultRatio);
        syncDom({ maxPx });
        if (clear) {
            clearStorage();
        } else if (persist) {
            if (ratio <= 0 || ratio >= 100) {
                clearStorage();
            } else {
                try {
                    window.localStorage?.setItem(SPLIT_STORAGE_KEY, String(ratio));
                } catch {}
            }
        }
        return ratio;
    };

    const endDrag = (event = null) => {
        if (!dragState) return;
        const latestPx = dragState.latestPx;
        const span = dragState.span;
        const pointerId = dragState.pointerId;
        dragState = null;
        splitterEl.classList.remove('is-dragging');
        delete shellEl.dataset.prResizing;
        window.removeEventListener('pointerup', endDrag);
        window.removeEventListener('pointercancel', endDrag);
        try {
            const id = event?.pointerId ?? pointerId;
            if (id !== null && splitterEl.hasPointerCapture?.(id)) splitterEl.releasePointerCapture(id);
        } catch {}
        commit(ratioFromPx(latestPx, span), { persist: true, maxPx: latestPx });
    };

    splitterEl.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || (window.innerWidth || 1280) < DESKTOP_BREAKPOINT) return;
        event.preventDefault();
        const span = Math.max(420, window.innerHeight || 760);
        const { minPx, maxPx, currentHeight } = resolveDragBounds(span);
        const startPx = Math.min(maxPx, Math.max(minPx, currentHeight));
        dragState = {
            pointerId: event.pointerId,
            startY: event.clientY,
            startPx,
            latestPx: startPx,
            minPx,
            span,
        };
        splitterEl.classList.add('is-dragging');
        shellEl.dataset.prResizing = 'true';
        window.addEventListener('pointerup', endDrag);
        window.addEventListener('pointercancel', endDrag);
        try {
            splitterEl.setPointerCapture?.(event.pointerId);
        } catch {}
    });

    splitterEl.addEventListener('pointermove', (event) => {
        if (!dragState) return;
        const candidatePx = dragState.startPx + (event.clientY - dragState.startY);
        if (candidatePx > 0 && headerPane?.dataset?.paneCollapsed === 'true') {
            setPaneCollapsedState(headerPane, false);
        }
        const { maxPx } = resolveDragBounds(dragState.span);
        const nextPx = Math.min(maxPx, Math.max(dragState.minPx, candidatePx));
        dragState.latestPx = nextPx;
        commit(ratioFromPx(nextPx, dragState.span), { persist: false, maxPx: nextPx });
    });

    splitterEl.addEventListener('lostpointercapture', () => endDrag(null));
    splitterEl.addEventListener('dblclick', () => {
        const applied = commit(defaultRatio, { persist: false, clear: true, maxPx: null });
        announce(`${applied}%`);
    });

    splitterEl.addEventListener('keydown', (event) => {
        const step = event.shiftKey ? 10 : 5;
        let target = null;
        if (event.key === 'ArrowUp') target = ratio - step;
        else if (event.key === 'ArrowDown') target = ratio + step;
        else if (event.key === 'Home') target = minRatio;
        else if (event.key === 'End') target = maxRatio;
        else if (event.key === 'Enter') target = defaultRatio;
        if (target === null) return;
        event.preventDefault();
        const isReset = event.key === 'Enter';
        const applied = commit(target, { persist: !isReset, clear: isReset, maxPx: null });
        announce(`${applied}%`);
    });

    const onWindowResize = () => syncDom();
    window.addEventListener('resize', onWindowResize, { passive: true });
    syncDom();

    return {
        reset: () => commit(defaultRatio, { persist: false, clear: true, maxPx: null }),
        isCollapsed: () => (window.innerWidth || 1280) >= DESKTOP_BREAKPOINT && ratio <= 0,
        restoreIfCollapsed: () => {
            if (ratio <= 0) {
                commit(defaultRatio, { persist: false, clear: true, maxPx: null });
            }
        },
        destroy: () => {
            endDrag(null);
            window.removeEventListener('resize', onWindowResize);
        },
    };
}

function initPrInforForm(shellEl) {
    if (!shellEl || shellEl.dataset.prInforBooted === 'true') return;
    shellEl.dataset.prInforBooted = 'true';

    const formEl = document.getElementById('prForm');
    const itemsBody = document.getElementById('itemsBody');
    const saveModeInput = document.getElementById('saveMode');
    const notesInput = document.getElementById('notes');
    const splitter = bindPrSplitter(shellEl);
    const linesScroll = bindPrLinesScroll(shellEl);
    const lineDetail = bindPrLineDetail(shellEl, { onChange: () => linesScroll.refresh() });

    let i18n = {};
    const i18nEl = shellEl.querySelector('script[data-pr-infor-i18n]');
    if (i18nEl) {
        try {
            i18n = JSON.parse(i18nEl.textContent || '{}') || {};
        } catch {
            i18n = {};
        }
    }

    // ---- 1. Header 3-tab controller ----
    const tabs = Array.from(shellEl.querySelectorAll('[data-pr-tab]'));
    const panels = Array.from(shellEl.querySelectorAll('[data-pr-tab-panel]'));

    const activateTab = (tabKey, { focusTab = false } = {}) => {
        tabs.forEach((tab) => {
            const active = tab.dataset.prTab === tabKey;
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.setAttribute('tabindex', active ? '0' : '-1');
            tab.classList.toggle('is-active', active);
            if (active && focusTab) tab.focus();
        });
        panels.forEach((panel) => {
            panel.hidden = panel.dataset.prTabPanel !== tabKey;
        });
    };

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activateTab(tab.dataset.prTab));
        tab.addEventListener('keydown', (event) => {
            let next = null;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') next = (index - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            if (next === null) return;
            event.preventDefault();
            activateTab(tabs[next].dataset.prTab, { focusTab: true });
        });
    });

    // Reveal the tab or filtered row owning an invalid control before native reportValidity().
    formEl?.addEventListener('invalid', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const panel = target.closest('[data-pr-tab-panel]');
        if (panel && panel.hidden) {
            activateTab(panel.dataset.prTabPanel);
        }
        const hiddenRow = target.closest('#itemsBody tr.item-row[hidden]');
        if (hiddenRow) {
            clearLineFilters();
        }
    }, true);

    // ---- 2. Dirty tracking + Text indicator dot ----
    let isDirty = false;
    const revertBtn = shellEl.querySelector('[data-pr-cmd="revert"]');
    const textDot = shellEl.querySelector('[data-pr-text-dot]');

    const syncDirtyUi = () => {
        if (!revertBtn) return;
        revertBtn.setAttribute('aria-disabled', isDirty ? 'false' : 'true');
    };

    const syncTextDot = () => {
        if (!textDot || !notesInput) return;
        const hasText = String(notesInput.value || '').trim().length > 0;
        textDot.classList.toggle('is-filled', hasText);
    };

    const markFormDirty = () => {
        if (isDirty) return;
        isDirty = true;
        syncDirtyUi();
    };

    formEl?.addEventListener('input', (event) => {
        if (event.target?.closest?.('[data-pr-line-filter-row], [data-adasi-search-dialog]')) return;
        markFormDirty();
        if (event.target === notesInput) syncTextDot();
    });
    formEl?.addEventListener('change', (event) => {
        if (event.target?.classList?.contains?.('pr-line-check') || event.target?.hasAttribute?.('data-pr-select-all')) return;
        if (event.target?.closest?.('[data-pr-line-filter-row], [data-adasi-search-dialog]')) return;
        markFormDirty();
    });

    // ---- 3. Requisition Lines selection, commands, and client-side Filter Row ----
    const selectAllCb = shellEl.querySelector('[data-pr-select-all]');
    const dupLineBtn = shellEl.querySelector('[data-pr-line-cmd="duplicate"]');
    const delLineBtn = shellEl.querySelector('[data-pr-line-cmd="delete"]');
    const remarkLineBtn = shellEl.querySelector('[data-pr-line-cmd="remark"]');
    const filterRowEl = shellEl.querySelector('[data-pr-line-filter-row]');
    const cornerFilterBtn = shellEl.querySelector('[data-pr-line-filter-toggle]');
    const findToggleBtn = shellEl.querySelector('[data-pr-line-cmd="toggle-find"]');
    const lineChipsEl = shellEl.querySelector('[data-pr-line-chips]');
    const linesSearchDialogEl = shellEl.querySelector('#prLinesSearchDialog') || document.getElementById('prLinesSearchDialog');

    let prLineGlobalQuery = '';
    const lineExactCols = new Set();
    let lastLineSearchField = '__all__';
    let activeLineModalCol = null;

    let lastCheckedIndex = -1;
    let activeNavIndex = 0;

    const getAllRows = () => Array.from(itemsBody?.querySelectorAll('tr.item-row') || []);
    const getVisibleRows = () => getAllRows().filter((r) => !r.hidden);
    const getCheckedRows = () => getAllRows().filter((r) => r.querySelector('.pr-line-check')?.checked);

    const syncSelectionUi = () => {
        const allRows = getAllRows();
        const visibleRows = getVisibleRows();
        const checkedRows = getCheckedRows();
        const checkedCount = checkedRows.length;

        if (selectAllCb) {
            const visibleChecked = visibleRows.filter((r) => r.querySelector('.pr-line-check')?.checked).length;
            selectAllCb.checked = visibleRows.length > 0 && visibleChecked === visibleRows.length;
            selectAllCb.indeterminate = visibleChecked > 0 && visibleChecked < visibleRows.length;
        }

        if (dupLineBtn) dupLineBtn.setAttribute('aria-disabled', checkedCount > 0 ? 'false' : 'true');
        if (delLineBtn) delLineBtn.setAttribute('aria-disabled', checkedCount > 0 ? 'false' : 'true');
        if (remarkLineBtn) remarkLineBtn.setAttribute('aria-disabled', allRows.length > 0 ? 'false' : 'true');

        shellEl.querySelectorAll('[data-pr-line-count]').forEach((el) => {
            el.textContent = String(allRows.length);
        });
        const checkedBadge = shellEl.querySelector('[data-pr-checked-count]');
        if (checkedBadge) {
            checkedBadge.textContent = checkedCount > 0
                ? String(i18n.selected_lines || ':count selected').replace(':count', String(checkedCount))
                : '';
        }
    };

    const syncTotalsMirror = () => {
        const qtyText = document.getElementById('prFormTotalQty')?.textContent?.trim() || '0';
        const kgText = document.getElementById('prFormTotalKg')?.textContent?.trim() || '0';
        shellEl.querySelectorAll('[data-pr-summary-qty]').forEach((el) => { el.textContent = qtyText; });
        shellEl.querySelectorAll('[data-pr-summary-kg]').forEach((el) => { el.textContent = `${kgText} kg`; });
    };

    const readLineFilters = () => {
        const filters = { global: prLineGlobalQuery };
        filterRowEl?.querySelectorAll('[data-pr-col-filter]').forEach((el) => {
            filters[el.dataset.prColFilter] = el.value || '';
        });
        return filters;
    };

    const syncLineFilterOperatorsUi = () => {
        filterRowEl?.querySelectorAll('[data-pr-col-filter]').forEach((el) => {
            const key = el.dataset.prColFilter;
            const opEl = el.closest('.ui-infor-form__lines-filter-cell')?.querySelector('.ui-infor-form__lines-filter-op');
            if (!opEl || !key) return;
            if (key === 'line' || key === 'quantity') {
                opEl.textContent = '=';
            } else {
                opEl.textContent = lineExactCols.has(key) ? '=' : '[A]';
            }
        });
    };

    const syncLineSearchChipsAndToggle = (filters) => {
        const hasKeyword = prLineGlobalQuery.trim() !== '';
        const hasModalCol = Boolean(activeLineModalCol && String(filters?.[activeLineModalCol] || '').trim() !== '');
        if (!hasModalCol) activeLineModalCol = null;
        findToggleBtn?.setAttribute('aria-pressed', (hasKeyword || hasModalCol) ? 'true' : 'false');

        if (!lineChipsEl) return;
        const term = prLineGlobalQuery.trim();
        if (!term) {
            lineChipsEl.replaceChildren();
            lineChipsEl.hidden = true;
            return;
        }
        const chip = document.createElement('span');
        chip.className = 'ui-filter-chip';
        const keySpan = document.createElement('span');
        keySpan.className = 'ui-filter-chip__key';
        keySpan.textContent = `${i18n.search_chip_key || 'Search'}:`;
        const valSpan = document.createElement('span');
        valSpan.className = 'ui-filter-chip__value';
        valSpan.textContent = term;
        const rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.className = 'ui-filter-chip__remove ui-focus-ring';
        rmBtn.setAttribute('aria-label', String(i18n.clear_active_search || 'Clear active search: :value').replace(':value', term));
        rmBtn.textContent = '×';
        rmBtn.addEventListener('click', () => {
            prLineGlobalQuery = '';
            applyLineFilters();
            findToggleBtn?.focus?.();
        });
        chip.append(keySpan, valSpan, rmBtn);
        lineChipsEl.replaceChildren(chip);
        lineChipsEl.hidden = false;
    };

    const readPrRowValues = (row) => ({
        line: row.querySelector('[data-pr-row-number]')?.textContent?.trim() || '',
        material: row.querySelector('.material-master-search')?.value?.trim() || '',
        hs_code: row.querySelector('.hs-code-display')?.value?.trim() || '',
        grade: row.querySelector('.material-grade-display')?.value?.trim() || '',
        shape: row.querySelector('.material-shape-select')?.value?.trim() || '',
        quantity: row.querySelector('.material-quantity')?.value?.trim() || '',
        unit: row.querySelector('.material-unit-input')?.value?.trim() || '',
        remark: row.querySelector('.pr-item-remark')?.value?.trim() || '',
    });

    const applyLineFilters = () => {
        const filters = readLineFilters();
        const hasActive = Object.values(filters).some((v) => String(v || '').trim() !== '');
        if (cornerFilterBtn) {
            cornerFilterBtn.dataset.hasActiveFilters = hasActive ? 'true' : 'false';
        }
        syncLineFilterOperatorsUi();
        syncLineSearchChipsAndToggle(filters);
        getAllRows().forEach((row) => {
            const values = readPrRowValues(row);
            row.hidden = !matchPrLineFilter(values, filters, { exactCols: lineExactCols });
        });
        syncSelectionUi();
    };

    function clearLineFilters() {
        prLineGlobalQuery = '';
        lineExactCols.clear();
        lastLineSearchField = '__all__';
        activeLineModalCol = null;
        filterRowEl?.querySelectorAll('[data-pr-col-filter]').forEach((el) => {
            el.value = '';
        });
        applyLineFilters();
    }

    const toggleFilterRow = (force = null) => {
        if (!filterRowEl) return;
        const show = force === null ? filterRowEl.hidden : Boolean(force);
        filterRowEl.hidden = !show;
        cornerFilterBtn?.setAttribute('aria-pressed', show ? 'true' : 'false');
        syncFilterToggleIcons(cornerFilterBtn, show);
        shellEl.querySelectorAll('[data-pr-line-cmd="toggle-filter-row"]').forEach((btn) => {
            syncFilterToggleIcons(btn, !show);
        });
        shellEl.querySelectorAll('[data-pr-filter-row-label]').forEach((label) => {
            label.textContent = show ? label.dataset.hideLabel || '' : label.dataset.showLabel || '';
        });
        if (show) {
            filterRowEl.querySelector('input, select')?.focus?.();
        }
    };

    const handleInlineLineFilterEdit = (event) => {
        const key = event.target?.dataset?.prColFilter;
        if (key) lineExactCols.delete(key);
        applyLineFilters();
    };

    cornerFilterBtn?.addEventListener('click', () => toggleFilterRow());
    filterRowEl?.addEventListener('input', handleInlineLineFilterEdit);
    filterRowEl?.addEventListener('change', handleInlineLineFilterEdit);

    itemsBody?.addEventListener('click', (event) => {
        const cb = event.target instanceof Element ? event.target.closest('.pr-line-check') : null;
        if (!cb) return;
        const rows = getVisibleRows();
        const row = cb.closest('tr.item-row');
        const idx = rows.indexOf(row);
        if (event.shiftKey && lastCheckedIndex >= 0 && idx >= 0) {
            const start = Math.min(lastCheckedIndex, idx);
            const end = Math.max(lastCheckedIndex, idx);
            for (let i = start; i <= end; i++) {
                const targetCb = rows[i]?.querySelector('.pr-line-check');
                if (targetCb) targetCb.checked = cb.checked;
            }
        }
        lastCheckedIndex = idx;
        syncSelectionUi();
    });

    const setRowSelection = (rows, checked) => {
        rows.forEach((row) => {
            const cb = row.querySelector('.pr-line-check');
            if (cb) cb.checked = checked;
        });
        syncSelectionUi();
    };

    selectAllCb?.addEventListener('change', () => setRowSelection(getVisibleRows(), selectAllCb.checked));

    // ---- 4. Command Dispatchers (Header Form Toolbar + Satellite Lines Toolbar) ----
    const triggerSave = (mode) => {
        clearLineFilters();
        if (saveModeInput) saveModeInput.value = mode;
        if (typeof window.submitForm === 'function') {
            window.submitForm('draft');
        }
    };

    const triggerRevert = () => {
        if (!isDirty) return;
        const runReload = () => {
            window.AdasiUnsaved?.markClean?.();
            window.location.reload();
        };
        if (window.AdasiAlert?.confirm) {
            window.AdasiAlert.confirm({
                title: i18n.revert_title || 'Revert unsaved changes?',
                text: i18n.revert_text || 'All unsaved edits on this requisition will be discarded.',
                confirmText: i18n.revert_confirm || 'Revert',
                cancelText: i18n.cancel || 'Cancel',
            }).then((res) => { if (res?.isConfirmed) runReload(); });
        } else {
            runReload();
        }
    };

    const triggerRefreshTotals = () => {
        const firstInput = itemsBody?.querySelector('.material-quantity, .weight-unit-display');
        firstInput?.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const headerCmdHandlers = {
        'save-exit': () => triggerSave('exit'),
        'save': () => triggerSave('stay'),
        'revert': triggerRevert,
        'refresh': triggerRefreshTotals,
        'delete-pr': () => {
            const delForm = document.getElementById('prDeleteForm');
            if (!delForm) return;
            if (!window.AdasiAlert?.confirmDanger) { delForm.submit(); return; }
            window.AdasiAlert.confirmDanger({
                title: i18n.delete_pr_title || 'Delete this requisition?',
                text: i18n.delete_pr_text || 'This requisition will be permanently deleted.',
                confirmText: i18n.confirm_delete || 'Delete',
                cancelText: i18n.cancel || 'Cancel',
            }).then((res) => {
                if (res?.isConfirmed) {
                    window.AdasiUnsaved?.markClean?.();
                    delForm.submit();
                }
            });
        },
        'text': () => { activateTab('remarks'); notesInput?.focus?.(); },
        'submit-pr': () => { clearLineFilters(); if (typeof window.confirmSubmit === 'function') window.confirmSubmit(); },
        'reset-splitter': () => splitter.reset(),
        'toggle-header': () => {
            const pane = shellEl.querySelector('[data-pr-header-pane]');
            if (!pane) return;
            if (pane.hidden) {
                pane.hidden = false;
                splitter.restoreIfCollapsed?.();
                return;
            }
            if (splitter.isCollapsed?.()) {
                splitter.restoreIfCollapsed?.();
                return;
            }
            pane.hidden = true;
        },
        'help': () => {
            const dialog = document.getElementById('prFormShortcutsDialog');
            if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
        },
    };

    const buildLineSearchFields = () => {
        const colLabels = i18n.line_columns || {};
        const defs = [
            { key: 'line', type: 'number', supportsExact: true },
            { key: 'material', type: 'text', supportsExact: true },
            { key: 'hs_code', type: 'text', supportsExact: true },
            { key: 'grade', type: 'text', supportsExact: true },
            { key: 'shape', type: 'select', supportsExact: true },
            { key: 'quantity', type: 'number', supportsExact: true },
            { key: 'unit', type: 'text', supportsExact: true },
            { key: 'remark', type: 'text', supportsExact: true },
        ];
        return defs.map((def) => {
            const control = filterRowEl?.querySelector?.(`[data-pr-col-filter="${def.key}"]`);
            const options = control?.tagName?.toUpperCase() === 'SELECT'
                ? [...control.querySelectorAll('option')].filter((o) => o.value !== '').map((o) => ({ value: o.value, label: o.textContent.trim() }))
                : [];
            return {
                key: def.key,
                label: colLabels[def.key] || def.key,
                type: options.length > 0 ? 'select' : def.type,
                options,
                supportsExact: def.supportsExact,
            };
        });
    };

    const linesSearchDialog = linesSearchDialogEl
        ? createInforSearchDialog({
            dialogEl: linesSearchDialogEl,
            getTitle: () => linesSearchDialogEl.dataset?.searchTitleBase || 'Requisition Lines',
            getFields: buildLineSearchFields,
            getInitialState: () => {
                const filters = readLineFilters();
                if (lastLineSearchField !== '__all__') {
                    const colVal = String(filters[lastLineSearchField] || '').trim();
                    if (colVal !== '') {
                        return { field: lastLineSearchField, value: colVal, exact: lineExactCols.has(lastLineSearchField) };
                    }
                }
                if (prLineGlobalQuery.trim() !== '') {
                    return { field: '__all__', value: prLineGlobalQuery.trim(), exact: false };
                }
                for (const def of buildLineSearchFields()) {
                    const colVal = String(filters[def.key] || '').trim();
                    if (colVal !== '') {
                        return { field: def.key, value: colVal, exact: lineExactCols.has(def.key) };
                    }
                }
                return { field: '__all__', value: '', exact: false };
            },
            onApply: ({ field, value, exact }) => {
                lastLineSearchField = field;
                if (field === '__all__') {
                    prLineGlobalQuery = value;
                } else {
                    const control = filterRowEl?.querySelector?.(`[data-pr-col-filter="${field}"]`);
                    if (control) control.value = value;
                    if (value !== '' && exact) lineExactCols.add(field);
                    else lineExactCols.delete(field);
                    activeLineModalCol = value !== '' ? field : null;
                }
                applyLineFilters();
            },
            getZoomItems: ({ field }) => {
                const cols = buildLineSearchFields().map((f) => ({
                    key: f.key,
                    label: f.label,
                    type: f.type,
                    filterable: true,
                    sortable: true,
                    filter_type: f.type === 'select' ? 'select' : 'text',
                    filter_options: f.options || [],
                    align: f.type === 'number' ? 'right' : 'left',
                    width: f.key === 'line' || f.key === 'unit' ? 90 : (f.key === 'material' ? 220 : 140),
                    grow: f.key === 'material' || f.key === 'remark',
                }));
                const rows = getAllRows().map((tr) => {
                    const vals = readPrRowValues(tr);
                    const val = (!field || field === '__all__')
                        ? (vals.material || vals.hs_code || vals.grade || vals.line || vals.remark)
                        : (vals[field] || '');
                    return {
                        value: val,
                        label: vals.material || val,
                        cells: vals,
                    };
                });
                return { columns: cols, rows };
            },
            doc: shellEl.ownerDocument,
            win: typeof window !== 'undefined' ? window : null,
        })
        : null;

    const lineCmdHandlers = {
        'duplicate': () => {
            const checked = getCheckedRows();
            if (!checked.length || typeof window.duplicateRow !== 'function') return;
            checked.forEach((row) => window.duplicateRow(row));
            markFormDirty();
            syncSelectionUi();
        },
        'delete': () => {
            const checked = getCheckedRows();
            if (!checked.length) return;
            const doDelete = () => {
                checked.forEach((row) => row.remove());
                if (typeof window.renumberPrRows === 'function') window.renumberPrRows();
                if (typeof window.checkRowCount === 'function') window.checkRowCount();
                if (typeof window.renderMobileMaterialCards === 'function') window.renderMobileMaterialCards();
                markFormDirty();
                syncSelectionUi();
            };
            if (!window.AdasiAlert?.confirmDanger) { doDelete(); return; }
            const defaultDeleteTitle = checked.length === 1
                ? 'Delete 1 selected line?'
                : 'Delete :count selected lines?';
            window.AdasiAlert.confirmDanger({
                title: String(i18n.delete_lines_title || defaultDeleteTitle).replace(':count', String(checked.length)),
                confirmText: i18n.confirm_delete || 'Delete',
                cancelText: i18n.cancel || 'Cancel',
            }).then((res) => { if (res?.isConfirmed) doDelete(); });
        },
        'refresh-totals': triggerRefreshTotals,
        'toggle-find': () => {
            if (!linesSearchDialog) return;
            linesSearchDialog.open(findToggleBtn);
        },
        'toggle-filter-row': toggleFilterRow,
        'clear-filters': clearLineFilters,
        'select-all': () => setRowSelection(getVisibleRows(), true),
        'clear-selection': () => setRowSelection(getAllRows(), false),
        'remark': () => {
            const row = getCheckedRows()[0] || getVisibleRows()[activeNavIndex] || getVisibleRows()[0];
            const trigger = row?.querySelector?.('[data-remark-trigger]');
            if (trigger) trigger.click();
            else lineDetail.openRemark(row);
        },
    };

    const lineNavOffsets = {
        first: () => 0,
        last: (len) => len - 1,
        prev: (_len, cur) => Math.max(0, cur - 1),
        next: (len, cur) => Math.min(len - 1, cur + 1),
    };

    shellEl.addEventListener('click', (event) => {
        const btn = event.target instanceof Element ? event.target.closest('[data-pr-cmd], [data-pr-line-cmd], [data-pr-line-nav]') : null;
        if (!btn) return;
        if (btn.getAttribute('aria-disabled') === 'true') { event.preventDefault(); return; }

        const handler = headerCmdHandlers[btn.dataset.prCmd] || lineCmdHandlers[btn.dataset.prLineCmd];
        if (handler) {
            event.preventDefault();
            handler();
            return;
        }

        const lineNav = btn.dataset.prLineNav;
        const navCompute = lineNav ? lineNavOffsets[lineNav] : null;
        if (!navCompute) return;
        event.preventDefault();
        const rows = getVisibleRows();
        if (!rows.length) return;
        activeNavIndex = navCompute(rows.length, activeNavIndex);
        rows[activeNavIndex]?.querySelector('.material-master-search, input:not([type="hidden"])')?.focus?.();
        rows[activeNavIndex]?.scrollIntoView?.({ block: 'nearest' });
    });

    // ---- 5. Guarded Infor LN single-key shortcuts ----
    const shortcutHandlers = {
        e: () => triggerSave('exit'),
        s: () => triggerSave('stay'),
        z: () => { if (isDirty) triggerRevert(); },
        u: triggerRefreshTotals,
        c: () => { const l = shellEl.querySelector('[data-pr-cmd="new"]'); if (l?.href) window.location.assign(l.href); },
        '?': headerCmdHandlers.help,
    };

    document.addEventListener('keydown', (event) => {
        if (event.ctrlKey || event.metaKey || event.altKey || isEditableElement(event.target) || document.querySelector('dialog[open]')) return;
        const fn = shortcutHandlers[String(event.key || '').toLowerCase()];
        if (!fn) return;
        event.preventDefault();
        fn();
    });

    // Observe line table changes & server total outputs to keep badges synced.
    if (itemsBody && typeof MutationObserver === 'function') {
        new MutationObserver(() => syncSelectionUi()).observe(itemsBody, { childList: true });
    }
    const qtyOut = document.getElementById('prFormTotalQty');
    const kgOut = document.getElementById('prFormTotalKg');
    if (typeof MutationObserver === 'function') {
        const totalsObserver = new MutationObserver(() => syncTotalsMirror());
        if (qtyOut) totalsObserver.observe(qtyOut, { childList: true, characterData: true, subtree: true });
        if (kgOut) totalsObserver.observe(kgOut, { childList: true, characterData: true, subtree: true });
    }

    syncDirtyUi();
    syncTextDot();
    syncSelectionUi();
    syncTotalsMirror();
}

export function bootPrInforForm(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    scope.querySelectorAll('[data-pr-infor-form]').forEach((el) => {
        initPrInforForm(el);
    });
}
