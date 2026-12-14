/**
 * Infor LN zoom dialog support for `lookup-modal.js`.
 *
 * 1. `openLookupUrl()`: Open / New / Duplicate and source-header links stay inside the
 *    portal. Inside the Workspace Shell they open a workspace tab through the parent
 *    `AdasiWorkspaceShell.openUrl()`; without the shell the same window navigates, so
 *    the unsaved-changes guard still applies. Never a new browser tab.
 * 2. Record-window scrolling: the dialog shows exactly the rows that fit; the wheel,
 *    rail and keys move whole records over the full result set. The endpoint is
 *    page-based, so the window is composed from cached fixed-size blocks.
 */

import { isSafeLookupUrl } from './lookup-modal-helpers.js';

export const LOOKUP_BLOCK_SIZE = 20;
export const LOOKUP_WHEEL_ROWS = 3;
const WHEEL_TICK_PX = 100;
const MIN_WINDOW = 3;
const MAX_WINDOW = 50;

function parentWorkspaceShell(win) {
    try {
        if (!win || win.parent === win) return null;
        if (win.parent.location.origin !== win.location.origin) return null;
        const shell = win.parent.AdasiWorkspaceShell;
        return shell && typeof shell.openUrl === 'function' ? shell : null;
    } catch {
        return null;
    }
}

/** True when lookup URLs open as a workspace tab, so the current page (and its unsaved form) stays put. */
export function lookupOpensWorkspaceTab(win = typeof window !== 'undefined' ? window : null) {
    return parentWorkspaceShell(win) !== null;
}

/** Open a same-origin portal URL in the workspace (tab) or this window; returns false when refused. */
export function openLookupUrl(rawUrl, { label = '', win = typeof window !== 'undefined' ? window : null } = {}) {
    if (!win || !isSafeLookupUrl(rawUrl)) return false;
    const absUrl = new URL(String(rawUrl).trim(), win.location.origin).href;
    const shell = parentWorkspaceShell(win);
    if (shell) {
        shell.openUrl(absUrl, label ? { label } : {});
        return true;
    }
    win.location.assign(absUrl);
    return true;
}

/** Rows that fit `bodyHeight` px at `rowHeight` px. */
export function computeLookupWindowSize(bodyHeight, rowHeight) {
    const h = Number(bodyHeight);
    const r = Number(rowHeight);
    if (!Number.isFinite(h) || h <= 0 || !Number.isFinite(r) || r <= 0) return 0;
    return Math.min(MAX_WINDOW, Math.max(MIN_WINDOW, Math.floor(h / r)));
}

export function clampLookupOffset(offset, total, size) {
    const max = Math.max(0, Math.floor(Number(total) || 0) - Math.max(1, Math.floor(Number(size) || 1)));
    return Math.min(max, Math.max(0, Math.floor(Number(offset) || 0)));
}

/** One wheel event to whole ticks, carrying the remainder for smooth trackpads. */
export function lookupWheelTicks(event, carry = 0, pageHeight = 600) {
    const dy = Number(event?.deltaY) || 0;
    const px = event?.deltaMode === 1 ? dy * 40 : (event?.deltaMode === 2 ? dy * pageHeight : dy);
    let next = carry + px;
    let ticks = Math.trunc(next / WHEEL_TICK_PX);
    if (ticks === 0 && Math.abs(px) >= 40) {
        ticks = Math.sign(px);
        next = 0;
    } else {
        next -= ticks * WHEEL_TICK_PX;
    }
    return { ticks, carry: next };
}

/**
 * Block cache that composes an offset window from page-based responses.
 * `fetchBlock(page)` resolves `{ rows, total, payload }` for one page of `blockSize` rows.
 */
export function createLookupRecordWindow({ fetchBlock, blockSize = LOOKUP_BLOCK_SIZE } = {}) {
    let blocks = new Map();
    let total = null;
    let generation = 0;

    return Object.freeze({
        reset() {
            blocks = new Map();
            total = null;
            generation += 1;
        },
        get total() { return total; },
        /** Resolve the rows for [offset, offset + size); null when superseded by a reset. */
        async load(offset, size) {
            const gen = generation;
            const want = Math.max(1, Math.floor(Number(size) || 1));
            const fetchPage = async (page) => {
                if (!blocks.has(page)) {
                    const res = await fetchBlock(page);
                    if (gen !== generation) return false;
                    total = Number(res?.total) || 0;
                    blocks.set(page, { rows: Array.isArray(res?.rows) ? res.rows : [], payload: res?.payload ?? null });
                }
                return true;
            };
            let start = Math.max(0, Math.floor(Number(offset) || 0));
            if (total === null) {
                if (!(await fetchPage(Math.floor(start / blockSize) + 1))) return null;
            }
            start = clampLookupOffset(start, total, want);
            const end = Math.min(total, start + want);
            const firstPage = Math.floor(start / blockSize) + 1;
            const lastPage = Math.max(firstPage, Math.floor(Math.max(start, end - 1) / blockSize) + 1);
            for (let page = firstPage; page <= lastPage; page += 1) {
                if (!(await fetchPage(page))) return null;
            }
            const rows = [];
            let payload = null;
            for (let page = firstPage; page <= lastPage; page += 1) {
                const block = blocks.get(page);
                payload = payload || block?.payload || null;
                const base = (page - 1) * blockSize;
                for (const [i, row] of (block?.rows || []).entries()) {
                    const index = base + i;
                    if (index >= start && index < end) rows.push(row);
                }
            }
            return { rows, offset: start, total, payload };
        },
    });
}

/** Paint the 6-button rail for a record window: thumb = window share, position = offset. */
export function syncLookupWindowRail({ railEl, railButtons = [], railTrack, railThumb, offset = 0, maxOffset = 0, windowSize = 1, total = 0, minThumbPx = 22 }) {
    if (!railEl) return;
    railButtons.forEach((btn) => {
        const nav = btn.getAttribute('data-lookup-rail-nav');
        const isStartNav = nav === 'first' || nav === 'prev-page' || nav === 'up';
        btn.setAttribute('aria-disabled', (isStartNav ? offset <= 0 : offset >= maxOffset) ? 'true' : 'false');
    });
    railTrack?.setAttribute('aria-valuemax', String(maxOffset));
    railTrack?.setAttribute('aria-valuenow', String(offset));
    const trackH = railTrack?.clientHeight || 0;
    if (trackH > 0 && railThumb) {
        const share = total > 0 ? Math.min(1, windowSize / total) : 1;
        const thumbH = Math.max(minThumbPx, Math.round(trackH * share));
        const ratio = maxOffset > 0 ? offset / maxOffset : 0;
        railThumb.style.setProperty('--ui-ag-records-thumb-size', `${thumbH}px`);
        railThumb.style.setProperty('--ui-ag-records-thumb-offset', `${Math.round(Math.max(0, trackH - thumbH) * ratio)}px`);
    }
}

/**
 * Rail buttons, track click / thumb drag and the wheel all move whole records.
 * `nav` = { offset(), maxOffset(), windowSize(), goTo(offset), step(delta) }.
 */
export function bindLookupRecordInput({ railButtons = [], railTrack, gridWrap, tableScroll, nav }) {
    railButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            if (btn.getAttribute('aria-disabled') === 'true') return;
            const targets = {
                first: () => nav.goTo(0),
                last: () => nav.goTo(nav.maxOffset()),
                up: () => nav.step(-1),
                down: () => nav.step(1),
                'prev-page': () => nav.step(-nav.windowSize()),
                'next-page': () => nav.step(nav.windowSize()),
            };
            targets[btn.getAttribute('data-lookup-rail-nav')]?.();
        });
    });

    let dragging = false;
    const offsetAtPointer = (event) => {
        const rect = railTrack?.getBoundingClientRect?.();
        if (!rect || rect.height <= 0) return nav.offset();
        const ratio = Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height));
        return Math.round(ratio * nav.maxOffset());
    };
    railTrack?.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || nav.maxOffset() <= 0) return;
        event.preventDefault();
        dragging = true;
        railTrack.setPointerCapture?.(event.pointerId);
        nav.goTo(offsetAtPointer(event));
    });
    railTrack?.addEventListener('pointermove', (event) => { if (dragging) nav.goTo(offsetAtPointer(event)); });
    const stopDrag = () => { dragging = false; };
    railTrack?.addEventListener('pointerup', stopDrag);
    railTrack?.addEventListener('pointercancel', stopDrag);

    // Wheel: 3 records per notch; at the first/last window the event is left alone.
    let carry = 0;
    gridWrap?.addEventListener('wheel', (event) => {
        if (event.ctrlKey || event.shiftKey || Math.abs(event.deltaX) > Math.abs(event.deltaY)) return;
        const dir = Math.sign(event.deltaY);
        if (dir === 0 || (dir < 0 ? nav.offset() <= 0 : nav.offset() >= nav.maxOffset())) return;
        event.preventDefault();
        const res = lookupWheelTicks(event, carry, tableScroll?.clientHeight || 600);
        carry = res.carry;
        if (res.ticks !== 0) nav.step(res.ticks * LOOKUP_WHEEL_ROWS);
    }, { passive: false });
}
