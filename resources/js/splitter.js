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

/**
 * Keep the vertical splitter pill centered on the pointer along the separator track.
 */
export const syncSplitterGripY = (splitterEl, clientY) => {
    if (!splitterEl || !Number.isFinite(clientY)) return;
    const rect = splitterEl.getBoundingClientRect?.();
    if (!rect || !rect.height) return;
    const gripHalf = 22;
    const clampedY = rect.height > gripHalf * 2
        ? Math.min(rect.height - gripHalf, Math.max(gripHalf, clientY - rect.top))
        : rect.height / 2;
    splitterEl.style.setProperty('--splitter-grip-y', `${Math.round(clampedY)}px`);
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
export const MMT_MIN_SPLIT_RATIO = 20;
export const MMT_MAX_SPLIT_RATIO = 80;
export const MMT_HORIZONTAL_MIN_VIEWPORT = 1440;
export const MMT_KEYBOARD_STEP = 5;
export const MMT_KEYBOARD_LARGE_STEP = 10;

/**
 * Clamp an MMT master-detail split ratio percentage to [20, 80].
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
            getState: () => ({ ratio: clampMmtSplitRatio(initialRatio), orientation: 'vertical' }),
            setState: () => {},
            toggleOrientation: () => {},
            sync: () => {},
            destroy: () => {},
        };
    }

    let ratio = clampMmtSplitRatio(initialRatio);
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
        if (nextRatio !== undefined && nextRatio !== null) {
            ratio = clampMmtSplitRatio(nextRatio);
        }
        if (nextOrientation === 'vertical' || nextOrientation === 'horizontal') {
            preferredOrientation = nextOrientation;
        }
        syncDom();
        if (notify) {
            onChange({ ratio, orientation: preferredOrientation });
        }
    };

    const toggleOrientation = () => {
        if (!canHorizontal()) return;
        preferredOrientation = effectiveOrientation() === 'horizontal' ? 'vertical' : 'horizontal';
        syncDom();
        const eff = effectiveOrientation();
        announce(eff === 'horizontal' ? orientationAnnouncements.horizontal : orientationAnnouncements.vertical);
        onChange({ ratio, orientation: preferredOrientation });
    };

    const endDrag = (event = null) => {
        if (!dragState) return;
        const activePointerId = dragState.pointerId;
        const finalRatio = dragState.latestRatio;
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

    const onWindowBlur = () => endDrag(null);
    const onPointerUp = (event) => endDrag(event);
    const onPointerCancel = (event) => endDrag(event);
    const onLostPointerCapture = () => endDrag(null);

    const onPointerDown = (event) => {
        if (event.button !== 0) return;
        event.preventDefault();

        const eff = effectiveOrientation();
        const rect = workspaceEl.getBoundingClientRect?.() || { width: 1000, height: 700 };
        const span = eff === 'horizontal'
            ? Math.max(320, rect.width || getViewportWidth())
            : Math.max(320, rect.height || Number(windowRef.innerHeight) || 700);

        dragState = {
            pointerId: event.pointerId,
            orientation: eff,
            startClient: eff === 'horizontal' ? event.clientX : event.clientY,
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

    const onPointerMove = (event) => {
        if (!dragState) return;
        const currentClient = dragState.orientation === 'horizontal' ? event.clientX : event.clientY;
        const deltaPx = currentClient - dragState.startClient;
        const deltaPct = (deltaPx / dragState.span) * 100;
        const next = commitRatio(dragState.startRatio + deltaPct, { notify: false });
        dragState.latestRatio = next;
    };

    const onDblClick = () => {
        commitRatio(MMT_DEFAULT_SPLIT_RATIO, { notify: true });
        announce(resetAnnouncement);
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
            nextRatio = MMT_DEFAULT_SPLIT_RATIO;
            isReset = true;
        }

        if (nextRatio === null) return;

        event.preventDefault();
        const applied = commitRatio(nextRatio, { notify: true });
        announce(isReset ? resetAnnouncement : formatAnnouncement(applied));
    };

    const onResize = () => {
        if (!dragState) {
            syncDom();
        }
    };

    resolvedSplitter.addEventListener('pointerdown', onPointerDown);
    resolvedSplitter.addEventListener('pointermove', onPointerMove);
    resolvedSplitter.addEventListener('pointerup', onPointerUp);
    resolvedSplitter.addEventListener('pointercancel', onPointerCancel);
    resolvedSplitter.addEventListener('lostpointercapture', onLostPointerCapture);
    resolvedSplitter.addEventListener('dblclick', onDblClick);
    resolvedSplitter.addEventListener('keydown', onKeyDown);
    resolvedToggle?.addEventListener?.('click', toggleOrientation);
    windowRef.addEventListener?.('resize', onResize, { passive: true });

    syncDom();

    return {
        getState: () => ({
            ratio,
            orientation: preferredOrientation,
            effectiveOrientation: effectiveOrientation(),
        }),
        setState,
        toggleOrientation,
        sync: syncDom,
        destroy: () => {
            endDrag(null);
            resolvedSplitter.removeEventListener('pointerdown', onPointerDown);
            resolvedSplitter.removeEventListener('pointermove', onPointerMove);
            resolvedSplitter.removeEventListener('pointerup', onPointerUp);
            resolvedSplitter.removeEventListener('pointercancel', onPointerCancel);
            resolvedSplitter.removeEventListener('lostpointercapture', onLostPointerCapture);
            resolvedSplitter.removeEventListener('dblclick', onDblClick);
            resolvedSplitter.removeEventListener('keydown', onKeyDown);
            resolvedToggle?.removeEventListener?.('click', toggleOrientation);
            windowRef.removeEventListener?.('resize', onResize);
        },
    };
};
