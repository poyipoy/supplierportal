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

/**
 * One block = one request. 50 is the server page ceiling (`LookupController::queryRules` / `LookupRegistry::MAX_PER_PAGE`)
 * and equals MAX_WINDOW, so a window of up to 50 rows is a single request per query. Smaller blocks multiplied the
 * requests of every filter change (up to 3) and exhausted the per-minute throttle of the lookup endpoints.
 */
export const LOOKUP_BLOCK_SIZE = 50;
/** Rows shown before the dialog has measured how many fit. */
export const LOOKUP_DEFAULT_WINDOW = 20;
export const LOOKUP_WHEEL_ROWS = 3;
const WHEEL_TICK_PX = 100;
const MIN_WINDOW = 3;
const MAX_WINDOW = 50;
const RATE_LIMIT_DEFAULT_WAIT_S = 5;
const RATE_LIMIT_MAX_WAIT_S = 60;
const RATE_LIMIT_MAX_RETRIES = 3;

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
    if (!win || !isSafeLookupUrl(rawUrl, win)) return false;
    const absUrl = new URL(String(rawUrl).trim(), win.location.origin).href;
    const shell = parentWorkspaceShell(win);
    if (shell) {
        shell.openUrl(absUrl, label ? { label } : {});
        return true;
    }
    if (typeof win.AdasiNavigateUrl === 'function') {
        win.AdasiNavigateUrl(absUrl, label ? { label } : {});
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

/** Seconds to wait after a 429: the server's `Retry-After`, bounded to the throttle window, with a safe default. */
export function lookupRetryAfterSeconds(raw) {
    const seconds = Math.ceil(Number(raw));
    if (!Number.isFinite(seconds) || seconds <= 0) return RATE_LIMIT_DEFAULT_WAIT_S;
    return Math.min(RATE_LIMIT_MAX_WAIT_S, seconds);
}

/**
 * Fetch one lookup block. A 401/419 hands over to the session sync and aborts quietly; a 429 throws an error carrying
 * `status` and `retryAfter` (seconds) so the dialog can wait instead of reporting a generic failure.
 */
export async function fetchLookupBlock(url, signal, { fetchImpl = (...args) => globalThis.fetch(...args), win = globalThis.window } = {}) {
    if (!isSafeLookupUrl(url, win)) {
        throw new Error('Invalid lookup URL');
    }
    const res = await fetchImpl(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });
    if (res.status === 401 || res.status === 419) {
        win?.AdasiSessionSync?.handleActionResponse?.(res);
        throw Object.assign(new Error('session'), { name: 'AbortError' });
    }
    if (res.status === 429) {
        throw Object.assign(new Error('HTTP 429'), { status: 429, retryAfter: lookupRetryAfterSeconds(res.headers?.get?.('Retry-After')) });
    }
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const payload = await res.json();
    if (
        !payload
        || typeof payload !== 'object'
        || Array.isArray(payload)
        || !Array.isArray(payload.rows)
        || !payload.rows.every((item) => item !== null && typeof item === 'object' && !Array.isArray(item))
    ) {
        throw new Error('Invalid lookup response');
    }
    const rawTotal = payload.pagination?.total;
    const parsedTotal = rawTotal === undefined || rawTotal === null ? payload.rows.length : Number(rawTotal);
    const total = Number.isFinite(parsedTotal) && parsedTotal >= 0 ? Math.floor(parsedTotal) : payload.rows.length;
    return { rows: payload.rows, total, payload };
}

/**
 * Re-runs the query once the server's Retry-After has elapsed, at most `maxRetries` times in a row, so a throttled
 * dialog recovers by itself without ever looping against the limiter. `schedule(error)` returns the seconds to wait,
 * or null when the error is not a retryable 429 (the caller then shows its generic error).
 */
export function createLookupRateLimitRetry({ retry, setTimer = setTimeout, clearTimer = clearTimeout, maxRetries = RATE_LIMIT_MAX_RETRIES } = {}) {
    let timer = null;
    let attempts = 0;
    const cancel = () => {
        if (timer !== null) clearTimer(timer);
        timer = null;
    };
    return Object.freeze({
        cancel,
        reset() {
            cancel();
            attempts = 0;
        },
        schedule(error) {
            if (error?.status !== 429 || attempts >= maxRetries) return null;
            attempts += 1;
            const seconds = lookupRetryAfterSeconds(error.retryAfter);
            cancel();
            timer = setTimer(() => {
                timer = null;
                retry();
            }, seconds * 1000);
            return seconds;
        },
    });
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
