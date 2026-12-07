const SCROLL_SELECTOR = '.ui-data-table__scroll:not([data-dt-scroll-host="true"]), .ui-table-sticky:not([data-dt-scroll-host="true"])';
const EDGE_TOLERANCE_PX = 1;
const FOCUS_CLEARANCE_PX = 4;

const observedElements = new WeakSet();
const scheduledFrames = new WeakMap();
const observerByWindow = new WeakMap();
const scrollPortByTable = new WeakMap();
const bootedDocuments = new WeakSet();

function getWindow(node) {
    return node?.ownerDocument?.defaultView || node?.defaultView || (typeof window !== 'undefined' ? window : null);
}

function getDirectChildren(el) {
    if (!el) return [];
    if (el.children) return Array.from(el.children);
    return [];
}

function isOuterDataTableHost(el) {
    if (!el || el.dataset?.dtScrollHost === 'true') {
        return true;
    }
    return getDirectChildren(el).some((child) => child.classList?.contains?.('dt-container'));
}

function resolveScrollFrame(el) {
    const parent = el?.parentElement;
    if (!parent?.classList) {
        return null;
    }
    if (parent.classList.contains('ui-data-table__scroll-frame') || parent.classList.contains('dt-layout-table')) {
        return parent;
    }
    return null;
}

function setPresenceAttr(node, name, active) {
    if (!node) return;
    const current = node.getAttribute?.(name) === 'true';
    if (active && !current) {
        node.setAttribute?.(name, 'true');
    } else if (!active && current) {
        node.removeAttribute?.(name);
    }
}

function setStyleVar(node, prop, value) {
    if (!node?.style) return;
    if (value === null || value === '') {
        if (node.style.getPropertyValue?.(prop)) {
            node.style.removeProperty?.(prop);
        }
        return;
    }
    if (node.style.getPropertyValue?.(prop) !== value) {
        node.style.setProperty?.(prop, value);
    }
}

function measureWidth(el) {
    if (!el) return 0;
    const rectWidth = typeof el.getBoundingClientRect === 'function' ? Number(el.getBoundingClientRect().width) : 0;
    if (Number.isFinite(rectWidth) && rectWidth > 0) {
        return rectWidth;
    }
    const offsetWidth = Number(el.offsetWidth);
    return Number.isFinite(offsetWidth) && offsetWidth > 0 ? offsetWidth : 0;
}

function measureHeight(el) {
    if (!el) return 0;
    const rectHeight = typeof el.getBoundingClientRect === 'function' ? Number(el.getBoundingClientRect().height) : 0;
    if (Number.isFinite(rectHeight) && rectHeight > 0) {
        return rectHeight;
    }
    const offsetHeight = Number(el.offsetHeight);
    return Number.isFinite(offsetHeight) && offsetHeight > 0 ? offsetHeight : 0;
}

export function syncTableScrollState(scrollEl) {
    if (!scrollEl || isOuterDataTableHost(scrollEl)) {
        return { canScrollLeft: false, canScrollRight: false };
    }

    const scrollWidth = Number(scrollEl.scrollWidth) || 0;
    const clientWidth = Number(scrollEl.clientWidth) || 0;
    const maxScroll = Math.max(0, scrollWidth - clientWidth);
    const scrollLeft = Number(scrollEl.scrollLeft) || 0;

    const canScrollLeft = maxScroll > EDGE_TOLERANCE_PX && scrollLeft > EDGE_TOLERANCE_PX;
    const canScrollRight = maxScroll > EDGE_TOLERANCE_PX && (scrollLeft + clientWidth) < (scrollWidth - EDGE_TOLERANCE_PX);

    setPresenceAttr(scrollEl, 'data-scroll-left', canScrollLeft);
    setPresenceAttr(scrollEl, 'data-scroll-right', canScrollRight);

    const frame = resolveScrollFrame(scrollEl);
    if (frame) {
        setPresenceAttr(frame, 'data-scroll-left', canScrollLeft);
        setPresenceAttr(frame, 'data-scroll-right', canScrollRight);
    }

    return { canScrollLeft, canScrollRight };
}

export function syncStickyColumnOffsets(scrollEl) {
    const empty = { leftWidth: 0, rightWidth: 0, offsets: [] };
    if (!scrollEl || isOuterDataTableHost(scrollEl)) {
        return empty;
    }

    const table = getDirectChildren(scrollEl).find((child) => child.tagName === 'TABLE')
        || scrollEl.querySelector?.('table')
        || null;
    if (!table) {
        return empty;
    }

    const firstHeaderRow = table.querySelector?.('thead tr') || table.querySelector?.('tbody tr') || null;
    const headerCells = getDirectChildren(firstHeaderRow);
    const stickyLeftHeaders = headerCells.filter((cell) => cell.classList?.contains?.('ui-sticky-col'));

    const offsets = [];
    let runningLeft = 0;
    let hasMeasuredMultiOffsets = stickyLeftHeaders.length > 1;
    for (let i = 0; i < stickyLeftHeaders.length; i += 1) {
        const cell = stickyLeftHeaders[i];
        const cellWidth = measureWidth(cell);
        if (i < stickyLeftHeaders.length - 1 && cellWidth <= 0) {
            hasMeasuredMultiOffsets = false;
        }
        offsets.push(Math.round(runningLeft * 100) / 100);
        runningLeft += cellWidth;
    }

    let leftWidth = runningLeft;
    if (leftWidth <= 0) {
        // Legacy sticky columns and AdasiMatrixGrid headers (offsets owned by the grid module).
        const legacyStickyLeft = headerCells.filter((cell) => cell.classList?.contains?.('ui-table-sticky-col')
            || cell.getAttribute?.('data-matrix-sticky') === 'start');
        for (const cell of legacyStickyLeft) {
            leftWidth += measureWidth(cell);
        }
    }

    const stickyRightHeader = headerCells.find((cell) => cell.classList?.contains?.('ui-sticky-col-right')
        || cell.getAttribute?.('data-matrix-sticky') === 'end')
        || table.querySelector?.('tbody tr .ui-sticky-col-right')
        || null;
    const rightWidth = measureWidth(stickyRightHeader);

    const rows = table.querySelectorAll?.('thead tr, tbody tr, tfoot tr') || [];
    rows.forEach((row) => {
        const stickyCells = getDirectChildren(row).filter((cell) => cell.classList?.contains?.('ui-sticky-col'));
        if (!stickyCells.length) {
            return;
        }

        const lastIndex = stickyCells.length - 1;
        stickyCells.forEach((cell, index) => {
            const colSpan = Number(cell.colSpan || cell.getAttribute?.('colspan') || 1);
            if (stickyCells.length > 1 && colSpan <= 1 && hasMeasuredMultiOffsets) {
                const offset = offsets[index] ?? 0;
                setStyleVar(cell, '--ui-sticky-col-left', `${offset}px`);
            } else if (colSpan > 1 && index === 0) {
                setStyleVar(cell, '--ui-sticky-col-left', '0px');
            }

            if (index === lastIndex) {
                cell.setAttribute?.('data-sticky-edge', 'left');
            } else {
                cell.removeAttribute?.('data-sticky-edge');
            }
        });
    });

    return { leftWidth, rightWidth, offsets };
}

export function syncStickyScrollPadding(scrollEl, geometry = null) {
    if (!scrollEl || isOuterDataTableHost(scrollEl)) {
        return;
    }

    const isVerticalSticky = Boolean(scrollEl.classList?.contains?.('ui-table-sticky'));
    const table = getDirectChildren(scrollEl).find((child) => child.tagName === 'TABLE')
        || scrollEl.querySelector?.('table')
        || null;
    if (!table) {
        return;
    }

    const { leftWidth = 0, rightWidth = 0 } = geometry || syncStickyColumnOffsets(scrollEl);
    if (isVerticalSticky) {
        const thead = getDirectChildren(table).find((child) => child.tagName === 'THEAD') || table.querySelector?.('thead');
        const tfoot = getDirectChildren(table).find((child) => child.tagName === 'TFOOT') || table.querySelector?.('tfoot');

        const headHeight = measureHeight(thead);
        const footHeight = measureHeight(tfoot);

        if (headHeight > 0) {
            setStyleVar(scrollEl, '--ui-table-sticky-scroll-pad-top', `${Math.ceil(headHeight) + FOCUS_CLEARANCE_PX}px`);
        }
        setStyleVar(scrollEl, '--ui-table-sticky-scroll-pad-bottom', footHeight > 0 ? `${Math.ceil(footHeight) + FOCUS_CLEARANCE_PX}px` : null);
    }
    setStyleVar(scrollEl, '--ui-table-sticky-scroll-pad-start', leftWidth > 0 ? `${Math.ceil(leftWidth) + FOCUS_CLEARANCE_PX}px` : null);
    setStyleVar(scrollEl, '--ui-table-sticky-scroll-pad-end', rightWidth > 0 ? `${Math.ceil(rightWidth) + FOCUS_CLEARANCE_PX}px` : null);
}

export function syncTableScrollElement(scrollEl) {
    if (!scrollEl || isOuterDataTableHost(scrollEl)) {
        return null;
    }

    const scrollState = syncTableScrollState(scrollEl);
    const stickyGeometry = syncStickyColumnOffsets(scrollEl);
    syncStickyScrollPadding(scrollEl, stickyGeometry);

    return { ...scrollState, ...stickyGeometry };
}

function scheduleScrollSync(scrollEl) {
    const win = getWindow(scrollEl);
    if (typeof win?.requestAnimationFrame !== 'function') {
        syncTableScrollState(scrollEl);
        return;
    }
    if (scheduledFrames.has(scrollEl)) {
        return;
    }
    const frameId = win.requestAnimationFrame(() => {
        scheduledFrames.delete(scrollEl);
        syncTableScrollState(scrollEl);
    });
    scheduledFrames.set(scrollEl, frameId);
}

function getSharedResizeObserver(win) {
    if (!win || typeof win.ResizeObserver !== 'function') {
        return null;
    }
    let observer = observerByWindow.get(win);
    if (!observer) {
        observer = new win.ResizeObserver((entries) => {
            const touched = new Set();
            for (const entry of entries) {
                const target = entry.target;
                const scrollEl = scrollPortByTable.get(target) || target;
                if (scrollEl && !touched.has(scrollEl)) {
                    touched.add(scrollEl);
                    syncTableScrollElement(scrollEl);
                }
            }
        });
        observerByWindow.set(win, observer);
    }
    return observer;
}

export function observeTableScrollRegion(scrollEl) {
    if (!scrollEl || isOuterDataTableHost(scrollEl)) {
        return false;
    }

    const table = getDirectChildren(scrollEl).find((child) => child.tagName === 'TABLE')
        || scrollEl.querySelector?.('table')
        || null;
    const win = getWindow(scrollEl);
    const resizeObserver = getSharedResizeObserver(win);

    if (!observedElements.has(scrollEl)) {
        observedElements.add(scrollEl);
        scrollEl.addEventListener?.('scroll', () => scheduleScrollSync(scrollEl), { passive: true });
        resizeObserver?.observe?.(scrollEl);
    }

    if (table && scrollPortByTable.get(table) !== scrollEl) {
        scrollPortByTable.set(table, scrollEl);
        resizeObserver?.observe?.(table);
    }

    syncTableScrollElement(scrollEl);
    return true;
}

export function refreshTableScrollHints(root = typeof document !== 'undefined' ? document : null) {
    if (!root) return 0;

    const candidates = new Set();
    if (root.matches?.(SCROLL_SELECTOR)) {
        candidates.add(root);
    }
    root.querySelectorAll?.(SCROLL_SELECTOR)?.forEach((el) => candidates.add(el));

    let count = 0;
    candidates.forEach((el) => {
        if (observeTableScrollRegion(el)) {
            count += 1;
        }
    });

    return count;
}

export function bootTableScrollHints(root = typeof document !== 'undefined' ? document : null) {
    if (!root) return 0;
    const doc = root.nodeType === 9 ? root : root.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const initialCount = refreshTableScrollHints(root);

    if (!doc || bootedDocuments.has(doc)) {
        return initialCount;
    }
    bootedDocuments.add(doc);

    const win = getWindow(doc);
    const refreshFromEvent = (event) => {
        const target = event?.target?.nodeType === 1 ? event.target : doc;
        refreshTableScrollHints(target);
    };

    doc.addEventListener?.('adasi:server-tabs:updated', refreshFromEvent);
    doc.addEventListener?.('adasi:tab-shown', () => refreshTableScrollHints(doc));
    doc.addEventListener?.('adasi:modal-shown', refreshFromEvent);
    win?.addEventListener?.('adasi:density-change', () => refreshTableScrollHints(doc));

    return initialCount;
}
