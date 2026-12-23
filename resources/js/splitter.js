export const DEFAULT_SIDEBAR_WIDTH = 256;
export const COLLAPSED_SIDEBAR_WIDTH = 64;
export const COLLAPSE_SNAP_THRESHOLD = 80;
export const MIN_EXPANDED_SIDEBAR_WIDTH = 81;
export const MAX_STORED_SIDEBAR_WIDTH = 4096;
export const NARROW_SIDEBAR_THRESHOLD = 180;
export const SIDEBAR_KEYBOARD_STEP = 16;
export const SIDEBAR_KEYBOARD_LARGE_STEP = 32;

/**
 * Resolve effective maximum expanded sidebar width for the given viewport (up to 100% of viewport width).
 */
export const resolveMaxSidebarWidth = (viewportWidth = 1280) => {
    const numeric = Number(viewportWidth);
    const safeViewport = Number.isFinite(numeric) && numeric > 0
        ? Math.floor(numeric)
        : 1280;

    return Math.min(MAX_STORED_SIDEBAR_WIDTH, Math.max(MIN_EXPANDED_SIDEBAR_WIDTH, safeViewport));
};

/**
 * Clamp an expanded sidebar width in pixels to [MIN_EXPANDED_SIDEBAR_WIDTH, viewportWidth].
 */
export const clampSidebarWidth = (
    rawWidth,
    viewportWidth = 1280,
    { minWidth = MIN_EXPANDED_SIDEBAR_WIDTH, maxWidth = null } = {},
) => {
    const numeric = Number(rawWidth);
    const base = Number.isFinite(numeric) ? Math.round(numeric) : DEFAULT_SIDEBAR_WIDTH;
    const viewportMax = resolveMaxSidebarWidth(viewportWidth);
    const effectiveMax = maxWidth === null
        ? viewportMax
        : Math.max(minWidth, Math.min(Number(maxWidth) || viewportMax, viewportMax));

    return Math.min(effectiveMax, Math.max(minWidth, base));
};

/**
 * Resolve a raw drag/keyboard width into either collapsed (64px) or clamped expanded width (81..viewportWidth).
 */
export const resolveSidebarResizeTarget = (rawWidth, viewportWidth = 1280) => {
    const numeric = Number(rawWidth);
    if (!Number.isFinite(numeric)) {
        return { collapsed: false, width: clampSidebarWidth(DEFAULT_SIDEBAR_WIDTH, viewportWidth) };
    }
    const rounded = Math.round(numeric);
    if (rounded <= COLLAPSE_SNAP_THRESHOLD) {
        return { collapsed: true, width: COLLAPSED_SIDEBAR_WIDTH };
    }
    return {
        collapsed: false,
        width: clampSidebarWidth(rounded, viewportWidth),
    };
};

const syncSplitterGripAxis = (splitterEl, clientCoord, axis) => {
    if (!splitterEl || !Number.isFinite(clientCoord)) return;
    const rect = splitterEl.getBoundingClientRect?.();
    const span = axis === 'x' ? rect?.width : rect?.height;
    if (!rect || !span) return;
    const origin = axis === 'x' ? rect.left : rect.top;
    const gripHalf = 22;
    const clamped = span > gripHalf * 2
        ? Math.min(span - gripHalf, Math.max(gripHalf, clientCoord - origin))
        : span / 2;
    splitterEl.style.setProperty(
        axis === 'x' ? '--splitter-grip-x' : '--splitter-grip-y',
        `${Math.round(clamped)}px`,
    );
};

/**
 * Keep the vertical splitter pill centered on the pointer along the separator track.
 */
export const syncSplitterGripY = (splitterEl, clientY) => {
    syncSplitterGripAxis(splitterEl, clientY, 'y');
};

/**
 * Keep the horizontal splitter pill centered on the pointer along the separator track.
 */
export const syncSplitterGripX = (splitterEl, clientX) => {
    syncSplitterGripAxis(splitterEl, clientX, 'x');
};

/**
 * Wire pointer drag, keyboard adjustments, double-click reset, and full-range 64px..100% viewport resizing.
 */
export const bindSidebarSplitter = ({
    splitterEl,
    sidebarEl,
    rootEl,
    windowRef = typeof window !== 'undefined' ? window : null,
    getCollapsed = () => false,
    setCollapsed = () => {},
    getIsDesktop = () => true,
    onDragStart = () => {},
    readStoredWidth = () => null,
    writeStoredWidth = () => {},
    formatValueText = (width) => `${width}px`,
    formatAnnouncement = (width) => `Sidebar width ${width}px`,
    resetAnnouncement = 'Sidebar width reset to default (256px)',
    collapsedAnnouncement = 'Sidebar collapsed (64px)',
    liveRegionEl = null,
} = {}) => {
    if (!splitterEl || !sidebarEl || !rootEl || !windowRef) {
        return { sync: () => {}, destroy: () => {} };
    }

    let dragState = null;
    let currentWidth = null;

    const effectiveBounds = () => ({
        min: COLLAPSED_SIDEBAR_WIDTH,
        max: resolveMaxSidebarWidth(windowRef.innerWidth || 1280),
    });

    const resolveActiveExpandedWidth = () => {
        const stored = readStoredWidth();
        const raw = typeof stored === 'number' && Number.isFinite(stored) ? stored : DEFAULT_SIDEBAR_WIDTH;
        return clampSidebarWidth(raw, windowRef.innerWidth || 1280);
    };

    const syncEdgeAndNarrowFlags = (width, collapsed) => {
        const viewportWidth = windowRef.innerWidth || 1280;
        if (!collapsed && width >= viewportWidth - 8) {
            splitterEl.dataset.sidebarEdge = 'right';
        } else {
            delete splitterEl.dataset.sidebarEdge;
        }

        if (rootEl.dataset.workspaceEmbed !== 'true' && !collapsed && width < NARROW_SIDEBAR_THRESHOLD) {
            rootEl.dataset.sidebarNarrow = 'true';
        } else {
            delete rootEl.dataset.sidebarNarrow;
        }
    };

    const syncAria = (width) => {
        const { min, max } = effectiveBounds();
        splitterEl.setAttribute('aria-valuemin', String(min));
        splitterEl.setAttribute('aria-valuemax', String(max));
        splitterEl.setAttribute('aria-valuenow', String(width));
        splitterEl.setAttribute('aria-valuetext', formatValueText(width));
    };

    const applyResizeState = (rawWidth, { persist = false, isReset = false } = {}) => {
        const viewportWidth = windowRef.innerWidth || 1280;
        const target = isReset
            ? { collapsed: false, width: clampSidebarWidth(DEFAULT_SIDEBAR_WIDTH, viewportWidth) }
            : resolveSidebarResizeTarget(rawWidth, viewportWidth);

        currentWidth = target.width;

        if (target.collapsed) {
            setCollapsed(true, { persist });
            if (rootEl.dataset.workspaceEmbed !== 'true') {
                // Keep previously saved expanded width untouched so toggling open restores it.
                const storedExpanded = resolveActiveExpandedWidth();
                if (storedExpanded === DEFAULT_SIDEBAR_WIDTH) {
                    rootEl.style?.removeProperty?.('--sidebar-width');
                } else {
                    rootEl.style?.setProperty?.('--sidebar-width', `${storedExpanded}px`);
                }
            }
            syncEdgeAndNarrowFlags(COLLAPSED_SIDEBAR_WIDTH, true);
            syncAria(COLLAPSED_SIDEBAR_WIDTH);
            return target;
        }

        setCollapsed(false, { persist });

        if (rootEl.dataset.workspaceEmbed !== 'true') {
            if (target.width === DEFAULT_SIDEBAR_WIDTH) {
                rootEl.style?.removeProperty?.('--sidebar-width');
            } else {
                rootEl.style?.setProperty?.('--sidebar-width', `${target.width}px`);
            }
        }

        syncEdgeAndNarrowFlags(target.width, false);
        syncAria(target.width);

        if (persist) {
            writeStoredWidth(isReset || target.width === DEFAULT_SIDEBAR_WIDTH ? null : target.width);
        }

        return target;
    };

    const announce = (message) => {
        if (!liveRegionEl || !message) return;
        liveRegionEl.textContent = '';
        const commit = () => {
            liveRegionEl.textContent = message;
        };
        if (typeof windowRef.requestAnimationFrame === 'function') {
            windowRef.requestAnimationFrame(commit);
        } else {
            commit();
        }
    };

    const canResize = () => (
        rootEl.dataset.workspaceEmbed !== 'true'
        && getIsDesktop()
        && splitterEl.getAttribute('aria-disabled') !== 'true'
    );

    const endDrag = (event = null) => {
        if (!dragState) return;
        const activePointerId = dragState.pointerId;
        const finalRawWidth = dragState.latestRawWidth;
        dragState = null;
        windowRef.removeEventListener?.('pointerup', onPointerUp);
        windowRef.removeEventListener?.('pointercancel', onPointerCancel);
        windowRef.removeEventListener?.('blur', onWindowBlur);
        splitterEl.classList.remove('is-dragging');
        delete rootEl.dataset.sidebarResizing;

        const releaseId = event?.pointerId ?? activePointerId;
        if (releaseId !== undefined && releaseId !== null) {
            try {
                if (splitterEl.hasPointerCapture?.(releaseId)) {
                    splitterEl.releasePointerCapture?.(releaseId);
                }
            } catch {}
        }

        if (typeof finalRawWidth === 'number') {
            applyResizeState(finalRawWidth, { persist: true });
        }
    };

    const onPointerEnter = (event) => {
        syncSplitterGripY(splitterEl, event.clientY);
    };

    const onWindowBlur = () => {
        endDrag(null);
    };

    const onPointerDown = (event) => {
        if (event.button !== 0 || !canResize()) return;

        event.preventDefault();
        onDragStart();
        syncSplitterGripY(splitterEl, event.clientY);

        const isCurrentlyCollapsed = Boolean(getCollapsed());
        const measuredWidth = sidebarEl.getBoundingClientRect?.().width;
        const startWidth = isCurrentlyCollapsed
            ? COLLAPSED_SIDEBAR_WIDTH
            : (Number.isFinite(measuredWidth) && measuredWidth > 0 ? Math.round(measuredWidth) : resolveActiveExpandedWidth());

        dragState = {
            pointerId: event.pointerId,
            startClientX: event.clientX,
            startWidth,
            latestRawWidth: startWidth,
        };

        splitterEl.classList.add('is-dragging');
        rootEl.dataset.sidebarResizing = 'true';
        windowRef.addEventListener?.('pointerup', onPointerUp);
        windowRef.addEventListener?.('pointercancel', onPointerCancel);
        windowRef.addEventListener?.('blur', onWindowBlur);
        try {
            splitterEl.setPointerCapture?.(event.pointerId);
        } catch {}
    };

    const onPointerMove = (event) => {
        syncSplitterGripY(splitterEl, event.clientY);
        if (!dragState) return;

        const delta = event.clientX - dragState.startClientX;
        const rawTarget = dragState.startWidth + delta;
        const result = applyResizeState(rawTarget, { persist: false });
        dragState.latestRawWidth = result.collapsed ? COLLAPSED_SIDEBAR_WIDTH : result.width;
    };

    const onPointerUp = (event) => {
        endDrag(event);
    };

    const onPointerCancel = (event) => {
        endDrag(event);
    };

    const onLostPointerCapture = () => {
        endDrag(null);
    };

    const onDblClick = () => {
        if (!canResize()) return;
        onDragStart();
        applyResizeState(DEFAULT_SIDEBAR_WIDTH, { persist: true, isReset: true });
        announce(resetAnnouncement);
    };

    const onKeyDown = (event) => {
        if (!canResize()) return;

        const step = event.shiftKey ? SIDEBAR_KEYBOARD_LARGE_STEP : SIDEBAR_KEYBOARD_STEP;
        const { max } = effectiveBounds();
        const isCurrentlyCollapsed = Boolean(getCollapsed());
        const activeWidth = isCurrentlyCollapsed
            ? COLLAPSED_SIDEBAR_WIDTH
            : (currentWidth ?? resolveActiveExpandedWidth());
        let nextWidth = null;
        let isReset = false;

        if (event.key === 'ArrowLeft') {
            if (isCurrentlyCollapsed) return;
            nextWidth = activeWidth - step;
        } else if (event.key === 'ArrowRight') {
            nextWidth = isCurrentlyCollapsed
                ? Math.max(MIN_EXPANDED_SIDEBAR_WIDTH, COLLAPSE_SNAP_THRESHOLD + step)
                : activeWidth + step;
        } else if (event.key === 'Home') {
            if (isCurrentlyCollapsed) return;
            nextWidth = COLLAPSED_SIDEBAR_WIDTH;
        } else if (event.key === 'End') {
            nextWidth = max;
        } else if (event.key === 'Enter') {
            nextWidth = DEFAULT_SIDEBAR_WIDTH;
            isReset = true;
        }

        if (nextWidth === null) return;

        event.preventDefault();
        onDragStart();
        const result = applyResizeState(nextWidth, { persist: true, isReset });
        if (isReset) {
            announce(resetAnnouncement);
        } else if (result.collapsed) {
            announce(collapsedAnnouncement);
        } else {
            announce(formatAnnouncement(result.width));
        }
    };

    const sync = () => {
        if (!canResize()) {
            if (dragState) endDrag(null);
            delete splitterEl.dataset.sidebarEdge;
            delete rootEl.dataset.sidebarNarrow;
            syncAria(getCollapsed() ? COLLAPSED_SIDEBAR_WIDTH : resolveActiveExpandedWidth());
            return;
        }

        if (dragState) return;

        if (getCollapsed()) {
            currentWidth = COLLAPSED_SIDEBAR_WIDTH;
            const storedExpanded = resolveActiveExpandedWidth();
            if (rootEl.dataset.workspaceEmbed !== 'true') {
                if (storedExpanded === DEFAULT_SIDEBAR_WIDTH) {
                    rootEl.style?.removeProperty?.('--sidebar-width');
                } else {
                    rootEl.style?.setProperty?.('--sidebar-width', `${storedExpanded}px`);
                }
            }
            syncEdgeAndNarrowFlags(COLLAPSED_SIDEBAR_WIDTH, true);
            syncAria(COLLAPSED_SIDEBAR_WIDTH);
            return;
        }

        const activeWidth = resolveActiveExpandedWidth();
        currentWidth = activeWidth;
        if (rootEl.dataset.workspaceEmbed !== 'true') {
            if (activeWidth === DEFAULT_SIDEBAR_WIDTH) {
                rootEl.style?.removeProperty?.('--sidebar-width');
            } else {
                rootEl.style?.setProperty?.('--sidebar-width', `${activeWidth}px`);
            }
        }
        syncEdgeAndNarrowFlags(activeWidth, false);
        syncAria(activeWidth);
    };

    const onResize = () => {
        sync();
    };

    splitterEl.addEventListener('pointerenter', onPointerEnter);
    splitterEl.addEventListener('pointerdown', onPointerDown);
    splitterEl.addEventListener('pointermove', onPointerMove);
    splitterEl.addEventListener('pointerup', onPointerUp);
    splitterEl.addEventListener('pointercancel', onPointerCancel);
    splitterEl.addEventListener('lostpointercapture', onLostPointerCapture);
    splitterEl.addEventListener('dblclick', onDblClick);
    splitterEl.addEventListener('keydown', onKeyDown);
    windowRef.addEventListener('resize', onResize, { passive: true });

    sync();

    return {
        sync,
        destroy: () => {
            endDrag(null);
            splitterEl.removeEventListener('pointerenter', onPointerEnter);
            splitterEl.removeEventListener('pointerdown', onPointerDown);
            splitterEl.removeEventListener('pointermove', onPointerMove);
            splitterEl.removeEventListener('pointerup', onPointerUp);
            splitterEl.removeEventListener('pointercancel', onPointerCancel);
            splitterEl.removeEventListener('lostpointercapture', onLostPointerCapture);
            splitterEl.removeEventListener('dblclick', onDblClick);
            splitterEl.removeEventListener('keydown', onKeyDown);
            windowRef.removeEventListener('resize', onResize);
        },
    };
};

export const MMT_DEFAULT_SPLIT_RATIO = 55;
export const MMT_MIN_SPLIT_RATIO = 5;
export const MMT_MAX_SPLIT_RATIO = 95;
/**
 * Vertical stack: master grid height in dvh per ratio point (mirrors `--ui-ag-grid-height` in app.css).
 * Up to the default (55) one point = 0.78dvh, so existing heights are unchanged; above it each point adds
 * a further 0.925dvh, which makes the tallest master pane 50% taller (95 → ~111dvh instead of ~74dvh).
 */
export const MMT_VERTICAL_DVH_PER_RATIO = 0.78;
export const MMT_VERTICAL_BOOST_FROM_RATIO = 55;
export const MMT_VERTICAL_BOOST_DVH_PER_RATIO = 0.925;

/** Master grid height (dvh) for a vertical-stack ratio, before the CSS 8rem floor. */
export const mmtVerticalHeightDvh = (ratio) => {
    const r = Number(ratio) || 0;
    return r * MMT_VERTICAL_DVH_PER_RATIO + Math.max(0, r - MMT_VERTICAL_BOOST_FROM_RATIO) * MMT_VERTICAL_BOOST_DVH_PER_RATIO;
};

/** Inverse of `mmtVerticalHeightDvh()` (unclamped ratio). */
export const mmtRatioForVerticalHeightDvh = (dvh) => {
    const h = Number(dvh) || 0;
    const knee = MMT_VERTICAL_BOOST_FROM_RATIO * MMT_VERTICAL_DVH_PER_RATIO;
    if (h <= knee) return h / MMT_VERTICAL_DVH_PER_RATIO;
    return MMT_VERTICAL_BOOST_FROM_RATIO + (h - knee) / (MMT_VERTICAL_DVH_PER_RATIO + MMT_VERTICAL_BOOST_DVH_PER_RATIO);
};
export const MMT_HORIZONTAL_MIN_VIEWPORT = 1440;
export const MMT_AUTOSCROLL_EDGE_PX = 56;
export const MMT_AUTOSCROLL_MAX_STEP = 24;

/**
 * Pixels to scroll per frame for a pointer at `clientY` against the visible scroll area `{ top, bottom }`:
 * 0 outside the edge zones, rising linearly to MMT_AUTOSCROLL_MAX_STEP at (or beyond) the edge.
 */
export const mmtAutoScrollStep = (clientY, { top, bottom }) => {
    const y = Number(clientY);
    if (!Number.isFinite(y) || !(bottom > top)) return 0;
    const zone = Math.min(MMT_AUTOSCROLL_EDGE_PX, (bottom - top) / 4);
    const speed = (depth) => Math.ceil(Math.min(1, depth / zone) * MMT_AUTOSCROLL_MAX_STEP);
    if (y > bottom - zone) return speed(y - (bottom - zone));
    if (y < top + zone) return -speed(top + zone - y);
    return 0;
};

/** Nearest vertically scrollable ancestor of the MMT workspace, falling back to the document scroller. */
export const findMmtScrollContainer = (el, windowRef) => {
    const doc = windowRef?.document;
    const getStyle = windowRef?.getComputedStyle?.bind(windowRef);
    for (let node = el?.parentElement; node && node !== doc?.body && node !== doc?.documentElement; node = node.parentElement) {
        const overflowY = getStyle?.(node)?.overflowY;
        if ((overflowY === 'auto' || overflowY === 'scroll' || overflowY === 'overlay') && node.scrollHeight > node.clientHeight) {
            return node;
        }
    }
    return doc?.scrollingElement || null;
};

const scrollerViewportBounds = (scroller, windowRef) => {
    if (scroller && scroller === windowRef?.document?.scrollingElement) {
        return { top: 0, bottom: Number(windowRef.innerHeight) || scroller.clientHeight };
    }
    const rect = scroller?.getBoundingClientRect?.();
    return rect ? { top: rect.top, bottom: rect.bottom } : { top: 0, bottom: 0 };
};
export const MMT_FIT_RATIO = 'fit';

/** True when a ratio value asks for the fit-to-page default instead of a fixed percentage. */
export const isMmtFitRatio = (value) => value === null || value === undefined || value === '' || value === MMT_FIT_RATIO;

/**
 * Vertical-stack ratio whose master grid fills the visible page: the grid viewport starts where it is laid
 * out, and the footer under it plus the splitter handle still fit above the bottom of the scroll area.
 * Returns null when the geometry is unavailable (no grid viewport yet, zero-height window).
 */
export const computeMmtFitRatio = ({ workspaceEl, splitterEl = null, windowRef }) => {
    const innerH = Number(windowRef?.innerHeight) || 0;
    const master = workspaceEl?.querySelector?.('[data-mmt-master-pane]');
    const viewport = master?.querySelector?.('.ui-ag-grid__viewport');
    if (innerH <= 0 || !viewport || typeof viewport.getBoundingClientRect !== 'function') return null;
    const scroller = findMmtScrollContainer(workspaceEl, windowRef);
    const bounds = scrollerViewportBounds(scroller, windowRef);
    const vpRect = viewport.getBoundingClientRect();
    const masterRect = master.getBoundingClientRect();
    const topInScroller = vpRect.top - bounds.top + (Number(scroller?.scrollTop) || 0);
    const below = Math.max(0, masterRect.bottom - vpRect.bottom) + (Number(splitterEl?.offsetHeight) || 0);
    const availablePx = (bounds.bottom - bounds.top) - topInScroller - below;
    if (!(availablePx > 0)) return MMT_MIN_SPLIT_RATIO;
    return clampMmtSplitRatio(Math.floor(mmtRatioForVerticalHeightDvh((availablePx / innerH) * 100)));
};
export const MMT_KEYBOARD_STEP = 5;
export const MMT_KEYBOARD_LARGE_STEP = 10;

/**
 * Clamp an MMT master-detail split ratio percentage to [5, 95].
 */
export const clampMmtSplitRatio = (rawRatio, fallback = MMT_DEFAULT_SPLIT_RATIO) => {
    const numeric = Number(rawRatio);
    const base = Number.isFinite(numeric) ? Math.round(numeric) : fallback;
    return Math.min(MMT_MAX_SPLIT_RATIO, Math.max(MMT_MIN_SPLIT_RATIO, base));
};

/**
 * Resolve effective MMT orientation for the active viewport width.
 * Horizontal (side-by-side) split is enabled only at viewports >= 1440px.
 */
export const resolveMmtOrientation = (preferredOrientation = 'vertical', viewportWidth = 1280) => {
    const normalized = String(preferredOrientation || '').toLowerCase() === 'horizontal'
        ? 'horizontal'
        : 'vertical';
    const numericWidth = Number(viewportWidth);
    const safeWidth = Number.isFinite(numericWidth) && numericWidth > 0 ? numericWidth : 1280;
    if (normalized === 'horizontal' && safeWidth >= MMT_HORIZONTAL_MIN_VIEWPORT) {
        return 'horizontal';
    }
    return 'vertical';
};

/**
 * Wire pointer drag, keyboard resizing, double-click reset, and >=1440px orientation
 * toggle for a resizable `<x-ui.mmt-workspace>` split-pane.
 *
 * Separator ARIA orientation follows WAI-ARIA separator semantics:
 * - Vertical stack (master top / satellite bottom) => `aria-orientation="horizontal"` (ArrowUp/ArrowDown)
 * - Horizontal stack (master left / satellite right) => `aria-orientation="vertical"` (ArrowLeft/ArrowRight)
 */
export const bindMmtSplitter = ({
    workspaceEl,
    splitterEl = null,
    toggleBtnEl = null,
    liveRegionEl = null,
    windowRef = typeof window !== 'undefined' ? window : null,
    initialRatio = MMT_DEFAULT_SPLIT_RATIO,
    initialOrientation = 'vertical',
    onChange = () => {},
    formatValueText = (ratio) => `${ratio}% master pane`,
    formatAnnouncement = (ratio) => `Master pane resized to ${ratio}%`,
    resetAnnouncement = `Split pane reset to default (${MMT_DEFAULT_SPLIT_RATIO}%)`,
    orientationAnnouncements = {
        horizontal: 'Switched to side-by-side layout',
        vertical: 'Switched to top-bottom layout',
    },
    toggleLabels = {
        toHorizontal: 'Side-by-side split',
        toVertical: 'Top-bottom split',
    },
} = {}) => {
    const resolvedSplitter = splitterEl || workspaceEl?.querySelector?.('[data-mmt-splitter]');
    const resolvedToggle = toggleBtnEl || workspaceEl?.querySelector?.('[data-mmt-orientation-toggle]');
    const resolvedLive = liveRegionEl || workspaceEl?.querySelector?.('[data-mmt-splitter-live]');

    if (!workspaceEl || !resolvedSplitter || !windowRef) {
        return {
            getState: () => ({ ratio: isMmtFitRatio(initialRatio) ? MMT_DEFAULT_SPLIT_RATIO : clampMmtSplitRatio(initialRatio), orientation: 'vertical' }),
            setState: () => {},
            toggleOrientation: () => {},
            sync: () => {},
            destroy: () => {},
        };
    }

    // Fit mode: the ratio follows the page height (recomputed on resize) until the user picks a size.
    let fitMode = isMmtFitRatio(initialRatio);
    let ratio = fitMode ? MMT_DEFAULT_SPLIT_RATIO : clampMmtSplitRatio(initialRatio);
    let preferredOrientation = String(initialOrientation || '').toLowerCase() === 'horizontal'
        ? 'horizontal'
        : 'vertical';
    let dragState = null;

    const getViewportWidth = () => {
        const w = Number(windowRef.innerWidth);
        return Number.isFinite(w) && w > 0 ? w : 1280;
    };

    const effectiveOrientation = () => resolveMmtOrientation(preferredOrientation, getViewportWidth());
    const canHorizontal = () => getViewportWidth() >= MMT_HORIZONTAL_MIN_VIEWPORT;

    const announce = (message) => {
        if (!resolvedLive || !message) return;
        resolvedLive.textContent = '';
        const commit = () => {
            resolvedLive.textContent = String(message);
        };
        if (typeof windowRef.requestAnimationFrame === 'function') {
            windowRef.requestAnimationFrame(commit);
        } else {
            commit();
        }
    };

    const syncDom = () => {
        const eff = effectiveOrientation();
        const separatorOrientation = eff === 'horizontal' ? 'vertical' : 'horizontal';

        workspaceEl.dataset.mmtOrientation = eff;
        workspaceEl.dataset.mmtPreferredOrientation = preferredOrientation;
        workspaceEl.style?.setProperty?.('--mmt-split-ratio', String(ratio));
        workspaceEl.style?.setProperty?.('--mmt-split-pct', `${ratio}%`);

        resolvedSplitter.setAttribute('aria-orientation', separatorOrientation);
        resolvedSplitter.setAttribute('aria-valuemin', String(MMT_MIN_SPLIT_RATIO));
        resolvedSplitter.setAttribute('aria-valuemax', String(MMT_MAX_SPLIT_RATIO));
        resolvedSplitter.setAttribute('aria-valuenow', String(ratio));
        resolvedSplitter.setAttribute('aria-valuetext', formatValueText(ratio));

        if (resolvedToggle) {
            const allowHorizontal = canHorizontal();
            resolvedToggle.hidden = !allowHorizontal;
            resolvedToggle.classList?.toggle?.('tw:hidden', !allowHorizontal);
            resolvedToggle.setAttribute('aria-pressed', eff === 'horizontal' ? 'true' : 'false');
            const label = eff === 'horizontal' ? toggleLabels.toVertical : toggleLabels.toHorizontal;
            resolvedToggle.setAttribute('aria-label', label);
            resolvedToggle.setAttribute('title', label);
            const textEl = resolvedToggle.querySelector?.('[data-mmt-orientation-label]');
            if (textEl) {
                textEl.textContent = label;
            }
        }
    };

    const applyFitRatio = () => {
        if (!fitMode || effectiveOrientation() !== 'vertical') return ratio;
        const fitted = computeMmtFitRatio({ workspaceEl, splitterEl: resolvedSplitter, windowRef });
        ratio = fitted ?? MMT_DEFAULT_SPLIT_RATIO;
        workspaceEl.dataset.mmtFit = 'true';
        syncDom();
        return ratio;
    };
    const scheduleFit = () => {
        if (!fitMode) return;
        if (typeof windowRef.requestAnimationFrame === 'function') windowRef.requestAnimationFrame(() => applyFitRatio());
        else applyFitRatio();
    };
    const leaveFitMode = () => {
        fitMode = false;
        delete workspaceEl.dataset.mmtFit;
    };

    const commitRatio = (nextRatio, { notify = true } = {}) => {
        const clamped = clampMmtSplitRatio(nextRatio);
        ratio = clamped;
        syncDom();
        if (notify) {
            onChange({ ratio, orientation: preferredOrientation });
        }
        return clamped;
    };

    const setState = ({ ratio: nextRatio, orientation: nextOrientation } = {}, { notify = false } = {}) => {
        if (nextRatio === MMT_FIT_RATIO) {
            fitMode = true;
        } else if (nextRatio !== undefined && nextRatio !== null) {
            leaveFitMode();
            ratio = clampMmtSplitRatio(nextRatio);
        }
        if (nextOrientation === 'vertical' || nextOrientation === 'horizontal') {
            preferredOrientation = nextOrientation;
        }
        syncDom();
        applyFitRatio();
        if (notify) {
            onChange({ ratio, orientation: preferredOrientation });
        }
    };

    const toggleOrientation = () => {
        if (!canHorizontal()) return;
        preferredOrientation = effectiveOrientation() === 'horizontal' ? 'vertical' : 'horizontal';
        syncDom();
        applyFitRatio();
        const eff = effectiveOrientation();
        announce(eff === 'horizontal' ? orientationAnnouncements.horizontal : orientationAnnouncements.vertical);
        onChange({ ratio, orientation: preferredOrientation });
    };

    const endDrag = (event = null) => {
        if (!dragState) return;
        const activePointerId = dragState.pointerId;
        const finalRatio = dragState.latestRatio;
        if (dragState.autoScrollFrame !== null) windowRef.cancelAnimationFrame?.(dragState.autoScrollFrame);
        dragState = null;
        windowRef.removeEventListener?.('pointerup', onPointerUp);
        windowRef.removeEventListener?.('pointercancel', onPointerCancel);
        windowRef.removeEventListener?.('blur', onWindowBlur);
        resolvedSplitter.classList?.remove?.('is-dragging');
        delete workspaceEl.dataset.mmtResizing;

        const releaseId = event?.pointerId ?? activePointerId;
        if (releaseId !== undefined && releaseId !== null) {
            try {
                if (resolvedSplitter.hasPointerCapture?.(releaseId)) {
                    resolvedSplitter.releasePointerCapture?.(releaseId);
                }
            } catch {}
        }

        if (typeof finalRatio === 'number') {
            commitRatio(finalRatio, { notify: true });
        }
    };

    const syncMmtGrip = (event) => {
        if (!event) return;
        if (effectiveOrientation() === 'horizontal') {
            syncSplitterGripY(resolvedSplitter, event.clientY);
        } else {
            syncSplitterGripX(resolvedSplitter, event.clientX);
        }
    };

    const onPointerEnter = (event) => {
        syncMmtGrip(event);
    };

    const onFocus = () => {
        if (resolvedSplitter.matches?.(':focus-visible')) {
            resolvedSplitter.style?.removeProperty?.('--splitter-grip-x');
            resolvedSplitter.style?.removeProperty?.('--splitter-grip-y');
        }
    };

    const onWindowBlur = () => endDrag(null);
    const onPointerUp = (event) => endDrag(event);
    const onPointerCancel = (event) => endDrag(event);
    const onLostPointerCapture = () => endDrag(null);

    const onPointerDown = (event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        leaveFitMode();
        syncMmtGrip(event);

        const eff = effectiveOrientation();
        const rect = workspaceEl.getBoundingClientRect?.() || { width: 1000, height: 700 };
        // Vertical: the ratio drives the master grid height in dvh, so measure the drag against the
        // viewport height (not the whole workspace incl. the detail pane) to keep the line under the cursor.
        const span = eff === 'horizontal'
            ? Math.max(320, rect.width || getViewportWidth())
            : Math.max(200, Number(windowRef.innerHeight) || rect.height || 700);

        const startClient = eff === 'horizontal' ? event.clientX : event.clientY;
        const scroller = eff === 'vertical' ? findMmtScrollContainer(workspaceEl, windowRef) : null;
        dragState = {
            pointerId: event.pointerId,
            orientation: eff,
            startClient,
            lastClient: startClient,
            scroller,
            startScroll: scroller ? scroller.scrollTop : 0,
            autoScrollFrame: null,
            startRatio: ratio,
            span,
            latestRatio: ratio,
        };

        resolvedSplitter.classList?.add?.('is-dragging');
        workspaceEl.dataset.mmtResizing = 'true';
        windowRef.addEventListener?.('pointerup', onPointerUp);
        windowRef.addEventListener?.('pointercancel', onPointerCancel);
        windowRef.addEventListener?.('blur', onWindowBlur);
        try {
            resolvedSplitter.setPointerCapture?.(event.pointerId);
        } catch {}
    };

    // Vertical drags are measured in page coordinates (pointer + scroll offset), so the pane keeps
    // following the cursor while the page auto-scrolls underneath it.
    const applyDrag = () => {
        if (!dragState) return;
        const scrolled = dragState.scroller ? dragState.scroller.scrollTop - dragState.startScroll : 0;
        const deltaPx = dragState.lastClient - dragState.startClient + scrolled;
        const deltaPct = (deltaPx / dragState.span) * 100;
        const target = dragState.orientation === 'horizontal'
            ? dragState.startRatio + deltaPct
            : mmtRatioForVerticalHeightDvh(mmtVerticalHeightDvh(dragState.startRatio) + deltaPct);
        const next = commitRatio(target, { notify: false });
        dragState.latestRatio = next;
    };

    // Edge auto-scroll: while the pointer sits within MMT_AUTOSCROLL_EDGE_PX of the top/bottom of the
    // visible scroll area (or beyond it, under pointer capture), scroll the page and grow/shrink the pane.
    const autoScrollTick = () => {
        if (!dragState) return;
        dragState.autoScrollFrame = null;
        const { scroller } = dragState;
        const step = mmtAutoScrollStep(dragState.lastClient, scrollerViewportBounds(scroller, windowRef));
        const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        const before = scroller.scrollTop;
        if (step === 0) return;
        // Stop once the pane can no longer grow (scrolling down) or shrink (scrolling up).
        if ((step > 0 && dragState.latestRatio >= MMT_MAX_SPLIT_RATIO) || (step < 0 && dragState.latestRatio <= MMT_MIN_SPLIT_RATIO)) return;
        scroller.scrollTop = Math.min(maxScroll, Math.max(0, before + step));
        // Keep going only while the page actually moves; growing the pane re-extends the scroll range,
        // so the loop ends naturally at the 5/95% bound or the document edge (pointermove restarts it).
        if (scroller.scrollTop !== before) {
            applyDrag();
            scheduleAutoScroll();
        }
    };
    const scheduleAutoScroll = () => {
        if (!dragState?.scroller || dragState.autoScrollFrame !== null || typeof windowRef.requestAnimationFrame !== 'function') return;
        dragState.autoScrollFrame = windowRef.requestAnimationFrame(autoScrollTick);
    };

    const onPointerMove = (event) => {
        if (!dragState) {
            syncMmtGrip(event);
            return;
        }
        syncMmtGrip(event);
        dragState.lastClient = dragState.orientation === 'horizontal' ? event.clientX : event.clientY;
        applyDrag();
        scheduleAutoScroll();
    };

    const resetText = () => (typeof resetAnnouncement === 'function' ? resetAnnouncement(ratio) : resetAnnouncement);
    // Reset returns to the fit-to-page default (a fixed 55% when the layout is side by side).
    const resetToFit = () => {
        fitMode = true;
        if (effectiveOrientation() === 'vertical') applyFitRatio();
        else ratio = MMT_DEFAULT_SPLIT_RATIO;
        syncDom();
        onChange({ ratio, orientation: preferredOrientation });
    };

    const onDblClick = () => {
        resetToFit();
        announce(resetText());
    };

    const onKeyDown = (event) => {
        const eff = effectiveOrientation();
        const step = event.shiftKey ? MMT_KEYBOARD_LARGE_STEP : MMT_KEYBOARD_STEP;
        let nextRatio = null;
        let isReset = false;

        if (eff === 'horizontal') {
            if (event.key === 'ArrowLeft') nextRatio = ratio - step;
            else if (event.key === 'ArrowRight') nextRatio = ratio + step;
        } else {
            if (event.key === 'ArrowUp') nextRatio = ratio - step;
            else if (event.key === 'ArrowDown') nextRatio = ratio + step;
        }

        if (event.key === 'Home') {
            nextRatio = MMT_MIN_SPLIT_RATIO;
        } else if (event.key === 'End') {
            nextRatio = MMT_MAX_SPLIT_RATIO;
        } else if (event.key === 'Enter') {
            isReset = true;
        }

        if (isReset) {
            event.preventDefault();
            resetToFit();
            announce(resetText());
            return;
        }
        if (nextRatio === null) return;

        event.preventDefault();
        leaveFitMode();
        const applied = commitRatio(nextRatio, { notify: true });
        announce(formatAnnouncement(applied));
    };

    const onResize = () => {
        if (!dragState) {
            syncDom();
            scheduleFit();
        }
    };

    resolvedSplitter.addEventListener('pointerenter', onPointerEnter);
    resolvedSplitter.addEventListener('pointerdown', onPointerDown);
    resolvedSplitter.addEventListener('pointermove', onPointerMove);
    resolvedSplitter.addEventListener('pointerup', onPointerUp);
    resolvedSplitter.addEventListener('pointercancel', onPointerCancel);
    resolvedSplitter.addEventListener('lostpointercapture', onLostPointerCapture);
    resolvedSplitter.addEventListener('focus', onFocus);
    resolvedSplitter.addEventListener('dblclick', onDblClick);
    resolvedSplitter.addEventListener('keydown', onKeyDown);
    resolvedToggle?.addEventListener?.('click', toggleOrientation);
    windowRef.addEventListener?.('resize', onResize, { passive: true });

    syncDom();
    scheduleFit();

    return {
        getState: () => ({
            ratio,
            orientation: preferredOrientation,
            effectiveOrientation: effectiveOrientation(),
            fit: fitMode,
        }),
        setState,
        toggleOrientation,
        sync: syncDom,
        destroy: () => {
            endDrag(null);
            resolvedSplitter.removeEventListener('pointerenter', onPointerEnter);
            resolvedSplitter.removeEventListener('pointerdown', onPointerDown);
            resolvedSplitter.removeEventListener('pointermove', onPointerMove);
            resolvedSplitter.removeEventListener('pointerup', onPointerUp);
            resolvedSplitter.removeEventListener('pointercancel', onPointerCancel);
            resolvedSplitter.removeEventListener('lostpointercapture', onLostPointerCapture);
            resolvedSplitter.removeEventListener('focus', onFocus);
            resolvedSplitter.removeEventListener('dblclick', onDblClick);
            resolvedSplitter.removeEventListener('keydown', onKeyDown);
            resolvedToggle?.removeEventListener?.('click', toggleOrientation);
            windowRef.removeEventListener?.('resize', onResize);
        },
    };
};

/*
 * Generic top/bottom pane splitter (Infor LN record workspace, workbench, form header).
 * The ratio is the first pane's share (percent) of the space both panes split, so the
 * caller's CSS divides the height with flex-grow: first = ratio, second = 100 - ratio.
 */
export const PANE_KEYBOARD_STEP = 5;
export const PANE_KEYBOARD_LARGE_STEP = 10;
export const PANE_STORAGE_PREFIX = 'adasi.pane.';

export const clampPaneRatio = (raw, min = 0, max = 100, fallback = 40) => {
    const hasValue = raw !== null && raw !== undefined && String(raw).trim() !== '';
    const num = hasValue ? Number(raw) : NaN;
    const base = Number.isFinite(num) ? Math.round(num) : fallback;
    return Math.min(max, Math.max(min, base));
};

/** Mark a pane as collapsed (0px) and inert so hidden controls cannot trap keyboard focus. */
export const setPaneCollapsedState = (el, collapsed) => {
    if (!el) return;
    if (collapsed) {
        if (el.dataset) el.dataset.paneCollapsed = 'true';
        if ('inert' in el) el.inert = true;
        else el.setAttribute?.('inert', '');
    } else {
        if (el.dataset) delete el.dataset.paneCollapsed;
        if ('inert' in el) el.inert = false;
        el.removeAttribute?.('inert');
    }
};

/** Ratio for a pointer at clientY, measured from the first pane's top edge over both panes' heights. */
export const paneRatioFromPointer = ({ clientY, firstTop, span }) => {
    if (!Number.isFinite(clientY) || !Number.isFinite(firstTop) || !(span > 0)) return null;
    return ((clientY - firstTop) / span) * 100;
};

/** Ratio a key press asks for, or null when the key does not resize. */
export const paneRatioForKey = (key, { ratio, min, max, fallback, shiftKey = false }) => {
    const step = shiftKey ? PANE_KEYBOARD_LARGE_STEP : PANE_KEYBOARD_STEP;
    if (key === 'ArrowUp') return ratio - step;
    if (key === 'ArrowDown') return ratio + step;
    if (key === 'Home') return min;
    if (key === 'End') return max;
    if (key === 'Enter') return fallback;
    return null;
};

export const bindPaneSplitter = ({
    rootEl,
    splitterEl,
    firstEl,
    secondEl,
    storageKey = null,
    defaultRatio = 40,
    minRatio = 0,
    maxRatio = 100,
    cssVar = '--ui-pane-ratio',
    isEnabled = () => true,
    onChange = null,
    announce = null,
    windowRef = typeof window !== 'undefined' ? window : null,
} = {}) => {
    const noop = { getRatio: () => defaultRatio, setRatio: () => defaultRatio, reset: () => defaultRatio, sync: () => {}, destroy: () => {} };
    if (!rootEl || !splitterEl || !firstEl || !secondEl || !windowRef) return noop;

    const min = clampPaneRatio(minRatio, 0, 100, 0);
    const max = clampPaneRatio(maxRatio, min, 100, 100);
    const fallback = clampPaneRatio(defaultRatio, min, max, 40);
    const storageId = storageKey ? `${PANE_STORAGE_PREFIX}${storageKey}.ratio` : null;

    const readStored = () => {
        if (!storageId) return fallback;
        try {
            const raw = windowRef.localStorage?.getItem(storageId);
            if (raw === null || raw === undefined || raw === '') return fallback;
            const parsed = clampPaneRatio(raw, min, max, fallback);
            // Collapsed extremes (0% / 100%) are session-only so reloading never leaves a hidden pane.
            return parsed <= 0 || parsed >= 100 ? fallback : parsed;
        } catch {
            return fallback;
        }
    };
    const writeStored = (value) => {
        if (!storageId) return;
        try {
            if (value <= 0 || value >= 100) {
                windowRef.localStorage?.removeItem?.(storageId);
            } else {
                windowRef.localStorage?.setItem(storageId, String(value));
            }
        } catch {
            // Private mode or quota: the ratio still applies for this page view.
        }
    };

    let ratio = readStored();
    let dragState = null;
    let rafId = null;

    const syncDom = () => {
        const active = Boolean(isEnabled());
        rootEl.style.setProperty(cssVar, String(ratio));
        splitterEl.setAttribute('aria-valuemin', String(min));
        splitterEl.setAttribute('aria-valuemax', String(max));
        splitterEl.setAttribute('aria-valuenow', String(ratio));
        splitterEl.setAttribute('aria-valuetext', `${ratio}%`);

        if (active && ratio <= 0) {
            setPaneCollapsedState(firstEl, true);
            setPaneCollapsedState(secondEl, false);
            if (splitterEl.dataset) splitterEl.dataset.paneEdge = 'start';
        } else if (active && ratio >= 100) {
            setPaneCollapsedState(firstEl, false);
            setPaneCollapsedState(secondEl, true);
            if (splitterEl.dataset) splitterEl.dataset.paneEdge = 'end';
        } else {
            setPaneCollapsedState(firstEl, false);
            setPaneCollapsedState(secondEl, false);
            if (splitterEl.dataset) delete splitterEl.dataset.paneEdge;
        }
    };

    const commit = (next, { persist = true, speak = false } = {}) => {
        ratio = clampPaneRatio(next, min, max, fallback);
        syncDom();
        if (persist) writeStored(ratio);
        if (speak && typeof announce === 'function') announce(ratio);
        if (typeof onChange === 'function') onChange(ratio);
        return ratio;
    };

    const measure = () => {
        const firstRect = firstEl.getBoundingClientRect();
        const secondRect = secondEl.getBoundingClientRect();
        return { firstTop: firstRect.top, span: firstRect.height + secondRect.height };
    };

    const endDrag = (event = null) => {
        if (!dragState) return;
        if (rafId !== null) {
            windowRef.cancelAnimationFrame?.(rafId);
            rafId = null;
        }
        const pointerId = event?.pointerId ?? dragState.pointerId;
        const finalRatio = dragState.latest;
        dragState = null;
        splitterEl.classList.remove('is-dragging');
        delete rootEl.dataset.paneResizing;
        try {
            if (pointerId !== null && splitterEl.hasPointerCapture?.(pointerId)) splitterEl.releasePointerCapture(pointerId);
        } catch {}
        commit(finalRatio, { persist: true });
    };

    const onPointerDown = (event) => {
        if (event.button !== 0 || !isEnabled()) return;
        event.preventDefault();
        dragState = { pointerId: event.pointerId, ...measure(), latest: ratio };
        splitterEl.classList.add('is-dragging');
        rootEl.dataset.paneResizing = 'true';
        try {
            splitterEl.setPointerCapture?.(event.pointerId);
        } catch {}
    };

    const onPointerMove = (event) => {
        if (!dragState) return;
        const next = paneRatioFromPointer({ clientY: event.clientY, firstTop: dragState.firstTop, span: dragState.span });
        if (next === null) return;
        dragState.latest = clampPaneRatio(next, min, max, fallback);
        if (rafId !== null) return;
        const apply = () => {
            rafId = null;
            if (dragState) commit(dragState.latest, { persist: false });
        };
        if (typeof windowRef.requestAnimationFrame === 'function') rafId = windowRef.requestAnimationFrame(apply);
        else apply();
    };

    const onKeyDown = (event) => {
        if (!isEnabled()) return;
        const target = paneRatioForKey(event.key, { ratio, min, max, fallback, shiftKey: event.shiftKey });
        if (target === null) return;
        event.preventDefault();
        commit(target, { persist: true, speak: true });
    };

    const onDblClick = () => {
        if (isEnabled()) commit(fallback, { persist: true, speak: true });
    };
    const onPointerUp = (event) => endDrag(event);
    const onLostCapture = () => endDrag(null);

    splitterEl.addEventListener('pointerdown', onPointerDown);
    splitterEl.addEventListener('pointermove', onPointerMove);
    splitterEl.addEventListener('pointerup', onPointerUp);
    splitterEl.addEventListener('pointercancel', onPointerUp);
    splitterEl.addEventListener('lostpointercapture', onLostCapture);
    splitterEl.addEventListener('keydown', onKeyDown);
    splitterEl.addEventListener('dblclick', onDblClick);
    syncDom();

    return {
        getRatio: () => ratio,
        setRatio: (value, options = {}) => commit(value, options),
        reset: () => commit(fallback, { persist: true }),
        sync: syncDom,
        destroy: () => {
            endDrag(null);
            splitterEl.removeEventListener('pointerdown', onPointerDown);
            splitterEl.removeEventListener('pointermove', onPointerMove);
            splitterEl.removeEventListener('pointerup', onPointerUp);
            splitterEl.removeEventListener('pointercancel', onPointerUp);
            splitterEl.removeEventListener('lostpointercapture', onLostCapture);
            splitterEl.removeEventListener('keydown', onKeyDown);
            splitterEl.removeEventListener('dblclick', onDblClick);
        },
    };
};
