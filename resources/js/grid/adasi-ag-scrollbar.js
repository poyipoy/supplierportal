/**
 * Universal Infor LN 6-button vertical scrollbar for non-records Flush AG Grids
 * (`paginated`, `local`) and scrollable modal/detail table viewports.
 *
 * Renders the same `.ui-ag-records-scroll` DOM & ARIA contract as `adasi-ag-records.js`:
 * Top trio: First Record, Previous Record(s), Previous Record
 * Middle: proportional draggable track/thumb (`role="scrollbar"`)
 * Bottom trio: Next Record, Next Record(s), Last Record
 *
 * Uses `aria-disabled` (never native `disabled`) with `data-ui-tooltip-placement="left"`
 * so boundary tooltips stay readable on hover and keyboard focus.
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 *
 * Record-stepped like `records` mode: buttons, track, thumb drag and the mouse wheel
 * land on whole-row boundaries (3 rows per wheel notch), never on a pixel offset that
 * leaves a half row at the top. Only the final position may show a partial first row,
 * because the last row is aligned to the bottom edge.
 */

import { cloneGridIcon } from './adasi-ag-dom.js';
import { WHEEL_ROWS_PER_TICK, wheelTicks } from './adasi-ag-records.js';

const DEFAULT_ROW_HEIGHT = 34;
const MIN_THUMB_PX = 20;

/**
 * Resolve the scrollTop of a whole-row position.
 * `steps` moves N rows from the current top row; `steps = null` snaps `top` to the nearest row.
 * `rowTopAt(i)` returns a row's top offset (variable heights); otherwise `i * rowHeight`.
 */
export function resolveRecordTop({ top = 0, maxTop = 0, steps = null, count = 0, rowTopAt = null, rowHeight = DEFAULT_ROW_HEIGHT } = {}) {
    const rowH = Math.max(1, Number(rowHeight) || DEFAULT_ROW_HEIGHT);
    const limit = Math.max(0, Number(maxTop) || 0);
    const current = Math.min(limit, Math.max(0, Number(top) || 0));
    const total = Number(count) > 0 ? Math.floor(Number(count)) : Math.ceil(limit / rowH) + 1;
    const rowTop = (i) => {
        const value = typeof rowTopAt === 'function' ? Number(rowTopAt(i)) : NaN;
        return Number.isFinite(value) ? value : i * rowH;
    };
    // Largest row index whose top is at or above the current scrollTop.
    let lo = 0;
    let hi = total - 1;
    while (lo < hi) {
        const mid = Math.ceil((lo + hi) / 2);
        if (rowTop(mid) <= current + 1) lo = mid;
        else hi = mid - 1;
    }
    const anchor = lo;
    const aligned = Math.abs(rowTop(anchor) - current) <= 1;
    let target;
    if (steps === null) {
        target = anchor + 1 < total && rowTop(anchor + 1) - current < current - rowTop(anchor) ? anchor + 1 : anchor;
    } else {
        const k = Math.trunc(Number(steps) || 0);
        target = k < 0 && !aligned ? anchor + k + 1 : anchor + k;
    }
    target = Math.min(total - 1, Math.max(0, target));
    return Math.min(limit, Math.max(0, rowTop(target)));
}

export function createViewportScrollbar({
    container,
    viewportEl,
    iconHostEl = container,
    mode = 'paginated',
    state = {},
    navigator = null,
    getGridApi = () => null,
    getScrollerEl = null,
    getRowHeight = () => DEFAULT_ROW_HEIGHT,
    i18n = {},
    doc = container?.ownerDocument || (typeof document !== 'undefined' ? document : null),
    win = doc?.defaultView || (typeof window !== 'undefined' ? window : null),
    listen,
} = {}) {
    if (!container || !viewportEl || !doc) {
        return Object.freeze({ sync() {}, destroy() {} });
    }

    const t = i18n?.records || {};
    const bind = typeof listen === 'function'
        ? listen
        : (el, type, fn, opts) => el?.addEventListener?.(type, fn, opts);

    viewportEl.classList?.add?.('ui-ag-grid__viewport--custom-scroll');
    if (!viewportEl.id) viewportEl.id = `${container.id || 'adasi-grid'}-viewport`;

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
        const icon = cloneGridIcon(iconHostEl, iconName, doc);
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
    track.setAttribute('aria-controls', viewportEl.id);
    track.setAttribute('aria-label', t.position_label || 'Record position');
    track.setAttribute('aria-valuemin', '0');

    const thumb = doc.createElement('div');
    thumb.className = 'ui-ag-records-scroll__thumb';
    track.appendChild(thumb);

    bar.append(firstBtn, prevPageBtn, upBtn, track, downBtn, nextPageBtn, lastBtn);
    viewportEl.appendChild(bar);

    let destroyed = false;
    let scroller = null;
    let dragging = false;
    let dragStartY = 0;
    let dragStartTop = 0;
    let resizeObs = null;

    const findScroller = () => {
        if (typeof getScrollerEl === 'function') return getScrollerEl();
        return viewportEl.querySelector?.('.ag-body-viewport')
            || viewportEl.querySelector?.('.ag-grid-viewport')
            || null;
    };

    const measureArea = (el) => {
        if (!el || typeof viewportEl.getBoundingClientRect !== 'function' || typeof el.getBoundingClientRect !== 'function') {
            return null;
        }
        const vr = viewportEl.getBoundingClientRect();
        const sr = el.getBoundingClientRect();
        let top = sr.top - vr.top;
        let height = Number(el.clientHeight) || 0;
        if (!el.classList?.contains?.('ag-body-viewport') && el.classList?.contains?.('ag-grid-viewport')) {
            const h = (sel) => Number(el.querySelector?.(sel)?.offsetHeight) || 0;
            const above = h('.ag-header') + h('.ag-grid-pinned-top-rows-container');
            top += above;
            height -= above + h('.ag-grid-pinned-bottom-rows-container');
        }
        return { top: Math.max(0, Math.round(top)), height: Math.max(0, Math.round(height)) };
    };

    const getScrollBounds = (el) => {
        const scrollH = Number(el?.scrollHeight) || 0;
        const clientH = Number(el?.clientHeight) || 0;
        const maxTop = Math.max(0, scrollH - clientH);
        const top = Math.min(maxTop, Math.max(0, Number(el?.scrollTop) || 0));
        return { scrollH, clientH, maxTop, top };
    };

    const hasServerPages = () => mode === 'paginated' && Number(state?.lastPage || 1) > 1;

    const sync = () => {
        if (destroyed) return;
        const nextScroller = findScroller();
        if (nextScroller && nextScroller !== scroller) {
            scroller = nextScroller;
            bind(scroller, 'scroll', sync, { passive: true });
            if (typeof win?.ResizeObserver === 'function') {
                resizeObs?.disconnect?.();
                resizeObs = new win.ResizeObserver(sync);
                resizeObs.observe(scroller);
            }
        }
        const { scrollH, clientH, maxTop, top } = getScrollBounds(scroller);
        const hasNativeOverflow = maxTop > 2;
        const scrollable = !state?.isEmpty && (hasNativeOverflow || hasServerPages());
        bar.hidden = !scrollable;
        container.toggleAttribute?.('data-records-scrollable', scrollable);
        if (!scrollable) return;

        const area = measureArea(scroller);
        if (area && area.height > 0) {
            bar.style.setProperty('--ui-ag-records-top', `${area.top}px`);
            bar.style.setProperty('--ui-ag-records-height', `${area.height}px`);
        }

        const canPrevPage = hasServerPages() && Number(state?.page || 1) > 1;
        const canNextPage = hasServerPages() && Number(state?.page || 1) < Number(state?.lastPage || 1);
        const atStart = top <= 1 && !canPrevPage;
        const atEnd = top >= maxTop - 1 && !canNextPage;

        firstBtn.setAttribute('aria-disabled', atStart ? 'true' : 'false');
        prevPageBtn.setAttribute('aria-disabled', atStart ? 'true' : 'false');
        upBtn.setAttribute('aria-disabled', atStart ? 'true' : 'false');
        downBtn.setAttribute('aria-disabled', atEnd ? 'true' : 'false');
        nextPageBtn.setAttribute('aria-disabled', atEnd ? 'true' : 'false');
        lastBtn.setAttribute('aria-disabled', atEnd ? 'true' : 'false');

        const trackH = Number(track.clientHeight) || 0;
        if (trackH > 0) {
            let ratio = 0;
            let thumbSize = MIN_THUMB_PX;
            if (hasNativeOverflow) {
                thumbSize = Math.max(MIN_THUMB_PX, Math.round(trackH * Math.min(1, clientH / Math.max(1, scrollH))));
                ratio = maxTop > 0 ? top / maxTop : 0;
                track.setAttribute('aria-valuemax', String(Math.round(maxTop)));
                track.setAttribute('aria-valuenow', String(Math.round(top)));
            } else {
                const pages = Math.max(1, Number(state?.lastPage || 1));
                const page = Math.min(pages, Math.max(1, Number(state?.page || 1)));
                thumbSize = Math.max(MIN_THUMB_PX, Math.round(trackH / pages));
                ratio = pages > 1 ? (page - 1) / (pages - 1) : 0;
                track.setAttribute('aria-valuemax', String(pages));
                track.setAttribute('aria-valuenow', String(page));
            }
            const span = Math.max(0, trackH - thumbSize);
            thumb.style.setProperty('--ui-ag-records-thumb-size', `${thumbSize}px`);
            thumb.style.setProperty('--ui-ag-records-thumb-offset', `${Math.round(span * ratio)}px`);
        }
    };

    const rowHeightNow = () => Math.max(20, Number(getRowHeight?.()) || DEFAULT_ROW_HEIGHT);

    /** Whole-row geometry from the grid API (handles autoHeight rows); falls back to fixed rows. */
    const recordTop = (el, steps, rawTop = null) => {
        const { maxTop, top } = getScrollBounds(el);
        const gridApi = getGridApi?.();
        const count = Number(gridApi?.getDisplayedRowCount?.()) || 0;
        return resolveRecordTop({
            top: rawTop === null ? top : rawTop,
            maxTop,
            steps,
            count,
            rowTopAt: count > 0 ? (i) => gridApi.getDisplayedRowAtIndex?.(i)?.rowTop : null,
            rowHeight: rowHeightNow(),
        });
    };

    const scrollToTop = (el, target) => {
        if (!el) return false;
        const { top } = getScrollBounds(el);
        if (Math.abs(target - top) <= 1) return false;
        el.scrollTop = target;
        sync();
        return true;
    };

    const scrollByRows = (rows) => {
        const el = findScroller();
        const { maxTop } = getScrollBounds(el);
        if (!el || maxTop <= 2) return false;
        return scrollToTop(el, recordTop(el, rows));
    };

    const handleNav = (kind) => {
        const el = findScroller();
        const { clientH, maxTop, top } = getScrollBounds(el);
        const rowH = rowHeightNow();
        const pageRows = Math.max(1, Math.floor(clientH / rowH));

        if (kind === 'first') {
            if (hasServerPages() && Number(state?.page || 1) > 1) { navigator?.go?.('first'); return; }
            if (el) el.scrollTop = 0;
            getGridApi?.()?.ensureIndexVisible?.(0, 'top');
            sync();
            return;
        }
        if (kind === 'last') {
            if (hasServerPages() && Number(state?.page || 1) < Number(state?.lastPage || 1)) { navigator?.go?.('last'); return; }
            if (el) el.scrollTop = maxTop;
            const count = Number(getGridApi?.()?.getDisplayedRowCount?.()) || 0;
            if (count > 0) getGridApi?.()?.ensureIndexVisible?.(count - 1, 'bottom');
            sync();
            return;
        }
        if (kind === 'up') {
            if (!scrollByRows(-1) && hasServerPages() && Number(state?.page || 1) > 1) {
                navigator?.go?.('previous');
            }
            return;
        }
        if (kind === 'down') {
            if (!scrollByRows(1) && hasServerPages() && Number(state?.page || 1) < Number(state?.lastPage || 1)) {
                navigator?.go?.('next');
            }
            return;
        }
        if (kind === 'prev-page') {
            if (top > 1 && scrollByRows(-pageRows)) return;
            if (hasServerPages() && Number(state?.page || 1) > 1) navigator?.go?.('previous');
            return;
        }
        if (kind === 'next-page') {
            if (top < maxTop - 1 && scrollByRows(pageRows)) return;
            if (hasServerPages() && Number(state?.page || 1) < Number(state?.lastPage || 1)) navigator?.go?.('next');
        }
    };

    for (const btn of [firstBtn, prevPageBtn, upBtn, downBtn, nextPageBtn, lastBtn]) {
        bind(btn, 'click', (event) => {
            event.preventDefault();
            if (btn.getAttribute('aria-disabled') === 'true') return;
            handleNav(btn.getAttribute('data-records-nav'));
        });
    }

    bind(track, 'pointerdown', (event) => {
        if (event.button !== 0) return;
        const el = findScroller();
        const { maxTop } = getScrollBounds(el);
        const rect = track.getBoundingClientRect?.();
        if (!rect || rect.height <= 0) return;
        event.preventDefault();
        if (event.target === thumb) {
            dragging = true;
            dragStartY = event.clientY;
            dragStartTop = Number(el?.scrollTop) || 0;
            thumb.classList.add('is-dragging');
            track.setPointerCapture?.(event.pointerId);
            return;
        }
        const ratio = Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height));
        if (el && maxTop > 2) {
            scrollToTop(el, recordTop(el, null, maxTop * ratio));
        } else if (hasServerPages()) {
            const pages = Math.max(1, Number(state?.lastPage || 1));
            const targetPage = Math.min(pages, Math.max(1, Math.round(1 + ratio * (pages - 1))));
            if (targetPage === 1) navigator?.go?.('first');
            else if (targetPage === pages) navigator?.go?.('last');
            else if (targetPage > Number(state?.page || 1)) navigator?.go?.('next');
            else if (targetPage < Number(state?.page || 1)) navigator?.go?.('previous');
        }
    });

    bind(track, 'pointermove', (event) => {
        if (!dragging) return;
        const el = findScroller();
        const { maxTop } = getScrollBounds(el);
        const trackH = Number(track.clientHeight) || 0;
        const thumbH = Number(thumb.offsetHeight) || MIN_THUMB_PX;
        const span = Math.max(1, trackH - thumbH);
        if (el && maxTop > 2) {
            const deltaY = event.clientY - dragStartY;
            const raw = Math.min(maxTop, Math.max(0, dragStartTop + (deltaY / span) * maxTop));
            scrollToTop(el, recordTop(el, null, raw));
        }
    });

    // Wheel moves whole records (3 per notch), like `records` mode. At the first/last
    // position the event is left alone so the page itself scrolls. Capture phase so the
    // pinned-column wheel handler of AG Grid does not scroll the body a second time.
    let wheelCarry = 0;
    bind(viewportEl, 'wheel', (event) => {
        if (event.ctrlKey || event.shiftKey || Math.abs(Number(event.deltaX) || 0) > Math.abs(Number(event.deltaY) || 0)) return;
        if (!event.target?.closest?.('.ag-body, .ag-body-viewport, .ag-grid-viewport, .ui-ag-records-scroll')) return;
        const el = findScroller();
        const { maxTop, top } = getScrollBounds(el);
        if (!el || maxTop <= 2) return;
        const dir = Math.sign(Number(event.deltaY) || 0);
        if (dir === 0 || (dir < 0 && top <= 1) || (dir > 0 && top >= maxTop - 1)) return;
        event.preventDefault();
        event.stopPropagation();
        const res = wheelTicks(event, wheelCarry, Number(el.clientHeight) || 600);
        wheelCarry = res.carry;
        if (res.ticks !== 0) scrollByRows(res.ticks * WHEEL_ROWS_PER_TICK);
    }, { passive: false, capture: true });

    const stopDrag = () => {
        if (!dragging) return;
        dragging = false;
        thumb.classList.remove('is-dragging');
    };
    bind(track, 'pointerup', stopDrag);
    bind(track, 'pointercancel', stopDrag);

    bind(container, 'adasi:ag-grid:loaded', () => {
        if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(sync);
        else sync();
    });
    bind(win, 'resize', sync);

    if (typeof win?.requestAnimationFrame === 'function') win.requestAnimationFrame(sync);
    else sync();

    return Object.freeze({
        railEl: bar,
        sync,
        destroy() {
            destroyed = true;
            resizeObs?.disconnect?.();
            bar.remove?.();
            viewportEl.classList?.remove?.('ui-ag-grid__viewport--custom-scroll');
            container.removeAttribute?.('data-records-scrollable');
        },
    });
}
