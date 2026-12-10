const bootedDocuments = new WeakSet();
const stateByDoc = new WeakMap();

const TOOLTIP_ID = 'adasiTooltipPopover';
const HIDE_DELAY_MS = 120;
const SHOW_DELAY_MS = 350;
const SIDEBAR_SHOW_DELAY_MS = 350;
const WARM_HANDOFF_MS = 400;
const VIEWPORT_PADDING = 8;

function getDoc(target) {
    if (target?.nodeType === 9) return target;
    if (target?.ownerDocument) return target.ownerDocument;
    return typeof document !== 'undefined' ? document : null;
}

function getWindow(doc) {
    return doc?.defaultView || (typeof window !== 'undefined' ? window : null);
}

function getState(doc) {
    let state = stateByDoc.get(doc);
    if (!state) {
        state = {
            tooltipEl: null,
            activeTrigger: null,
            showTimer: null,
            hideTimer: null,
            lastHiddenAt: 0,
            pointerOverTrigger: false,
            pointerOverTooltip: false,
            suppressFocusUntil: 0,
            overflowObserver: null,
            overflowObservedNodes: new WeakSet(),
            overflowMutationObserver: null,
            overflowPendingRoots: new Set(),
            overflowRafId: null,
        };
        stateByDoc.set(doc, state);
    }
    return state;
}

function clearTimers(state) {
    if (state.showTimer !== null) {
        clearTimeout(state.showTimer);
        state.showTimer = null;
    }
    if (state.hideTimer !== null) {
        clearTimeout(state.hideTimer);
        state.hideTimer = null;
    }
}

function ensureTooltipElement(doc) {
    const state = getState(doc);
    if (state.tooltipEl && state.tooltipEl.isConnected !== false) {
        return state.tooltipEl;
    }

    const existing = doc.getElementById?.(TOOLTIP_ID);
    if (existing) {
        state.tooltipEl = existing;
        return existing;
    }

    if (!doc.body || typeof doc.createElement !== 'function') return null;
    const tip = doc.createElement('div');
    tip.id = TOOLTIP_ID;
    tip.className = 'ui-tooltip';
    tip.setAttribute('role', 'tooltip');
    tip.setAttribute('popover', 'manual');
    tip.hidden = true;
    doc.body.appendChild(tip);
    state.tooltipEl = tip;
    return tip;
}

function isDuplicateAccessibleName(trigger, text) {
    if (!trigger || !text) return false;
    const normalized = text.trim().toLowerCase();
    const ariaLabel = (trigger.getAttribute?.('aria-label') || '').trim().toLowerCase();
    if (ariaLabel && ariaLabel === normalized) return true;
    const visibleText = (trigger.textContent || '').trim().toLowerCase();
    return Boolean(visibleText && visibleText === normalized);
}

function addDescribedByToken(trigger, token = TOOLTIP_ID) {
    const current = (trigger?.getAttribute?.('aria-describedby') || '').trim();
    const tokens = new Set(current ? current.split(/\s+/) : []);
    tokens.add(token);
    trigger?.setAttribute?.('aria-describedby', [...tokens].join(' '));
}

function removeDescribedByToken(trigger, token = TOOLTIP_ID) {
    const current = (trigger?.getAttribute?.('aria-describedby') || '').trim();
    if (!current) return;
    const tokens = current.split(/\s+/).filter((item) => item && item !== token);
    if (tokens.length) {
        trigger.setAttribute('aria-describedby', tokens.join(' '));
    } else {
        trigger.removeAttribute('aria-describedby');
    }
}

function stashTitleAttribute(trigger) {
    const nativeTitle = trigger?.getAttribute?.('title');
    if (nativeTitle) {
        trigger.setAttribute('data-ui-stashed-title', nativeTitle);
        trigger.removeAttribute('title');
    }
}

function restoreTitleAttribute(trigger) {
    const stashed = trigger?.getAttribute?.('data-ui-stashed-title');
    if (stashed !== null && stashed !== undefined) {
        if (!trigger.hasAttribute('title')) {
            trigger.setAttribute('title', stashed);
        }
        trigger.removeAttribute('data-ui-stashed-title');
    }
}

/**
 * `data-ui-tooltip-when="overflow"` limits a tooltip to labels cut off by an ellipsis, so it never
 * repeats text the user can already read. The measured node is `[data-ui-tooltip-measure]` inside
 * the trigger, or the trigger itself.
 */
function isTextTruncated(trigger) {
    const measureEl = trigger.querySelector?.('[data-ui-tooltip-measure]') || trigger;
    const scrollWidth = Number(measureEl?.scrollWidth);
    const clientWidth = Number(measureEl?.clientWidth);
    if (!Number.isFinite(scrollWidth) || !Number.isFinite(clientWidth)) return false;
    return scrollWidth > clientWidth + 1;
}

function isInteractiveOrNested(el) {
    const tag = el?.tagName?.toUpperCase?.();
    if (tag === 'A' && el.hasAttribute?.('href')) return true;
    if (tag === 'BUTTON' || tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA' || tag === 'SUMMARY') {
        return true;
    }
    if (el?.isContentEditable || el?.hasAttribute?.('contenteditable')) return true;
    return Boolean(el?.parentElement?.closest?.('a[href], button, summary, [role="button"], [role="link"]'));
}

const AG_GRID_VIRTUAL_BODY_SELECTOR = '.ui-ag-grid .ag-cell, .ui-ag-grid .ag-header, .ui-ag-grid .ag-floating-filter, .ui-ag-grid .ag-body-viewport, .ui-ag-grid .ag-center-cols-container, .ui-ag-grid .ag-pinned-left-cols-container, .ui-ag-grid .ag-pinned-right-cols-container';

function isInsideAgGridCell(el) {
    if (!el || typeof el.closest !== 'function') return false;
    return Boolean(el.closest('.ui-ag-grid .ag-cell'));
}

function isAgGridVirtualBodyNode(el) {
    if (!el || typeof el.closest !== 'function') return false;
    return Boolean(el.closest(AG_GRID_VIRTUAL_BODY_SELECTOR));
}

function readOverflowDecision(el) {
    if (!el || el.isConnected === false || isInsideAgGridCell(el)) return null;
    if (el.getAttribute?.('data-ui-tooltip-when') !== 'overflow') {
        return el.hasAttribute?.('data-ui-overflow-tabindex')
            ? { el, action: 'clear', shouldObserve: false }
            : null;
    }
    if (isInteractiveOrNested(el)) {
        return el.hasAttribute?.('data-ui-overflow-tabindex')
            ? { el, action: 'clear', shouldObserve: false }
            : null;
    }
    if (el.hasAttribute?.('tabindex') && !el.hasAttribute?.('data-ui-overflow-tabindex')) {
        return { el, action: 'noop', shouldObserve: true };
    }
    const hasTooltipText = Boolean((el.getAttribute?.('data-ui-tooltip') || '').trim());
    if (hasTooltipText && isTextTruncated(el)) {
        return { el, action: 'set', shouldObserve: true };
    }
    return {
        el,
        action: el.hasAttribute?.('data-ui-overflow-tabindex') ? 'clear' : 'noop',
        shouldObserve: true,
    };
}

function applyOverflowDecisions(decisions, observer, state) {
    for (const decision of decisions) {
        if (!decision) continue;
        const { el, action, shouldObserve } = decision;
        if (action === 'set') {
            el.setAttribute?.('data-ui-overflow-tabindex', 'true');
            el.setAttribute?.('tabindex', '0');
        } else if (action === 'clear') {
            el.removeAttribute?.('tabindex');
            el.removeAttribute?.('data-ui-overflow-tabindex');
        }
        if (shouldObserve && observer && !state.overflowObservedNodes.has(el)) {
            state.overflowObservedNodes.add(el);
            observer.observe(el);
        }
    }
}

function syncOverflowElementsBatch(elements, doc) {
    if (!elements || elements.length === 0 || !doc) return;
    const observer = ensureOverflowObserver(doc);
    const state = getState(doc);
    const decisions = [];
    for (const el of elements) {
        const decision = readOverflowDecision(el);
        if (decision) decisions.push(decision);
    }
    if (decisions.length > 0) {
        applyOverflowDecisions(decisions, observer, state);
    }
}

function scheduleOverflowSync(doc, nodes) {
    const state = getState(doc);
    for (const node of nodes) {
        if (node && node.isConnected !== false && !isAgGridVirtualBodyNode(node)) {
            state.overflowPendingRoots.add(node);
        }
    }
    if (state.overflowPendingRoots.size === 0) return;

    const flush = () => {
        state.overflowRafId = null;
        const roots = [...state.overflowPendingRoots];
        state.overflowPendingRoots.clear();
        const uniqueElements = new Set();
        for (const root of roots) {
            if (!root || root.isConnected === false || isAgGridVirtualBodyNode(root)) continue;
            if (root.matches?.('[data-ui-tooltip-when="overflow"]') || root.hasAttribute?.('data-ui-overflow-tabindex')) {
                uniqueElements.add(root);
            }
            if (typeof root.querySelectorAll === 'function') {
                for (const el of root.querySelectorAll('[data-ui-tooltip-when="overflow"], [data-ui-overflow-tabindex]')) {
                    if (!isInsideAgGridCell(el)) uniqueElements.add(el);
                }
            }
        }
        if (uniqueElements.size > 0) {
            syncOverflowElementsBatch([...uniqueElements], doc);
        }
    };

    const win = getWindow(doc);
    if (typeof win?.requestAnimationFrame === 'function') {
        if (state.overflowRafId === null) {
            state.overflowRafId = win.requestAnimationFrame(flush);
        }
    } else {
        flush();
    }
}

function ensureOverflowObserver(doc) {
    const state = getState(doc);
    if (state.overflowObserver) return state.overflowObserver;
    const win = getWindow(doc);
    if (typeof win?.ResizeObserver !== 'function') return null;
    state.overflowObserver = new win.ResizeObserver((entries) => {
        const targets = [];
        for (const entry of entries) {
            if (entry?.target && !isInsideAgGridCell(entry.target)) {
                targets.push(entry.target);
            }
        }
        if (targets.length > 0) {
            scheduleOverflowSync(doc, targets);
        }
    });
    return state.overflowObserver;
}

function syncOverflowFocusability(root, doc) {
    if (!root || !doc || isAgGridVirtualBodyNode(root)) return;
    const uniqueElements = new Set();
    if (root.matches?.('[data-ui-tooltip-when="overflow"]') || root.hasAttribute?.('data-ui-overflow-tabindex')) {
        if (!isInsideAgGridCell(root)) uniqueElements.add(root);
    }
    if (typeof root.querySelectorAll === 'function') {
        for (const el of root.querySelectorAll('[data-ui-tooltip-when="overflow"], [data-ui-overflow-tabindex]')) {
            if (!isInsideAgGridCell(el)) uniqueElements.add(el);
        }
    }
    if (uniqueElements.size > 0) {
        syncOverflowElementsBatch([...uniqueElements], doc);
    }
}

function isEligibleTrigger(trigger, doc) {
    if (!trigger || trigger.isConnected === false) return false;
    const text = (trigger.getAttribute?.('data-ui-tooltip') || '').trim();
    if (!text) return false;
    if (trigger.getAttribute?.('data-ui-dropdown-open') === 'true') return false;
    if (trigger.getAttribute?.('data-ui-tooltip-when') === 'overflow' && !isTextTruncated(trigger)) return false;
    if (trigger.hasAttribute?.('data-sidebar-tooltip')) {
        if (doc?.documentElement?.dataset?.sidebarCollapsed !== 'true') {
            return false;
        }
        const flyoutHost = doc?.getElementById?.('sidebarRailFlyoutHost');
        if (flyoutHost && (!flyoutHost.hidden || flyoutHost.matches?.(':popover-open'))) {
            return false;
        }
        return true;
    }
    return true;
}

function positionTooltipFallback(trigger, tip, placement, win) {
    if (!trigger || !tip || !win || typeof trigger.getBoundingClientRect !== 'function' || typeof tip.getBoundingClientRect !== 'function') {
        return;
    }

    tip.style.position = 'fixed';
    tip.style.margin = '0';
    tip.style.inset = 'auto';

    const tRect = trigger.getBoundingClientRect();
    const tipRect = tip.getBoundingClientRect();
    const vw = win.innerWidth || 1024;
    const vh = win.innerHeight || 768;
    const tipW = tipRect.width || tip.offsetWidth || 120;
    const tipH = tipRect.height || tip.offsetHeight || 28;

    let left;
    let top;

    if (placement === 'right') {
        left = Math.min(vw - tipW - VIEWPORT_PADDING, tRect.right + 6);
        top = Math.max(VIEWPORT_PADDING, Math.min(vh - tipH - VIEWPORT_PADDING, tRect.top + (tRect.height - tipH) / 2));
    } else if (placement === 'left') {
        left = Math.max(VIEWPORT_PADDING, tRect.left - tipW - 6);
        top = Math.max(VIEWPORT_PADDING, Math.min(vh - tipH - VIEWPORT_PADDING, tRect.top + (tRect.height - tipH) / 2));
    } else if (placement === 'bottom') {
        left = tRect.left + (tRect.width - tipW) / 2;
        left = Math.max(VIEWPORT_PADDING, Math.min(vw - tipW - VIEWPORT_PADDING, left));
        top = tRect.bottom + 6;
        if (top + tipH > vh - VIEWPORT_PADDING && tRect.top - 6 - tipH >= VIEWPORT_PADDING) {
            top = tRect.top - tipH - 6;
        }
    } else {
        left = tRect.left + (tRect.width - tipW) / 2;
        left = Math.max(VIEWPORT_PADDING, Math.min(vw - tipW - VIEWPORT_PADDING, left));
        top = tRect.top - tipH - 6;
        if (top < VIEWPORT_PADDING && tRect.bottom + 6 + tipH <= vh - VIEWPORT_PADDING) {
            top = tRect.bottom + 6;
        }
    }

    tip.style.left = `${Math.round(left)}px`;
    tip.style.top = `${Math.round(top)}px`;
}

function hideTooltipNow(doc) {
    const state = stateByDoc.get(doc);
    if (!state) return;
    clearTimers(state);

    const prevTrigger = state.activeTrigger;
    state.activeTrigger = null;
    state.pointerOverTrigger = false;
    state.pointerOverTooltip = false;
    state.lastHiddenAt = Date.now();

    if (prevTrigger) {
        prevTrigger.removeAttribute?.('data-ui-tooltip-open');
        removeDescribedByToken(prevTrigger, TOOLTIP_ID);
        restoreTitleAttribute(prevTrigger);
    }

    const tip = state.tooltipEl;
    if (!tip) return;

    tip.classList?.remove?.('sidebar-nav-tooltip');
    if (tip.style) {
        tip.style.position = '';
        tip.style.margin = '';
        tip.style.inset = '';
        tip.style.left = '';
        tip.style.top = '';
    }
    if (typeof tip.hidePopover === 'function' && tip.matches?.(':popover-open')) {
        try {
            tip.hidePopover();
        } catch {}
    }
    tip.hidden = true;
}

function showTooltipNow(trigger, doc) {
    if (!isEligibleTrigger(trigger, doc)) {
        hideTooltipNow(doc);
        return;
    }

    const state = getState(doc);
    const tip = ensureTooltipElement(doc);
    if (!tip) return;

    if (state.activeTrigger && state.activeTrigger !== trigger) {
        state.activeTrigger.removeAttribute?.('data-ui-tooltip-open');
        removeDescribedByToken(state.activeTrigger, TOOLTIP_ID);
        restoreTitleAttribute(state.activeTrigger);
    }

    const isSidebar = Boolean(trigger.hasAttribute?.('data-sidebar-tooltip'));
    const placement = isSidebar ? 'right' : (trigger.getAttribute?.('data-ui-tooltip-placement') || 'top');
    const text = (trigger.getAttribute?.('data-ui-tooltip') || '').trim();

    state.activeTrigger = trigger;
    trigger.setAttribute('data-ui-tooltip-open', 'true');
    stashTitleAttribute(trigger);
    if (!isDuplicateAccessibleName(trigger, text)) {
        addDescribedByToken(trigger, TOOLTIP_ID);
    }

    tip.textContent = text;
    tip.setAttribute('data-ui-placement', placement);
    tip.classList?.toggle?.('sidebar-nav-tooltip', isSidebar);
    tip.hidden = false;

    if (typeof tip.showPopover === 'function') {
        try {
            if (tip.matches?.(':popover-open')) {
                tip.hidePopover();
            }
            tip.showPopover();
        } catch {
            hideTooltipNow(doc);
            return;
        }
    }

    const win = getWindow(doc);
    if (!win?.CSS?.supports?.('position-area', 'block-start')) {
        positionTooltipFallback(trigger, tip, placement, win);
    }
}

function scheduleHide(doc) {
    const state = getState(doc);
    if (state.showTimer !== null) {
        clearTimeout(state.showTimer);
        state.showTimer = null;
    }
    if (state.hideTimer !== null) {
        clearTimeout(state.hideTimer);
    }
    state.hideTimer = setTimeout(() => {
        state.hideTimer = null;
        if (state.pointerOverTrigger || state.pointerOverTooltip) return;
        const active = doc?.activeElement;
        if (state.activeTrigger && active && (active === state.activeTrigger || state.activeTrigger.contains?.(active))) {
            return;
        }
        hideTooltipNow(doc);
    }, HIDE_DELAY_MS);
}

export const AdasiTooltip = Object.freeze({
    refresh(root = typeof document !== 'undefined' ? document : null) {
        const doc = getDoc(root);
        if (!doc) return;
        syncOverflowFocusability(root || doc, doc);
        const state = stateByDoc.get(doc);
        if (!state?.activeTrigger) return;
        if (!isEligibleTrigger(state.activeTrigger, doc)) {
            hideTooltipNow(doc);
            return;
        }
        if (root && root !== doc && typeof root.contains === 'function' && !root.contains(state.activeTrigger)) {
            return;
        }
        if (state.tooltipEl && !state.tooltipEl.hidden) {
            state.tooltipEl.textContent = (state.activeTrigger.getAttribute('data-ui-tooltip') || '').trim();
        }
    },
    hide(doc = typeof document !== 'undefined' ? document : null) {
        if (doc) hideTooltipNow(getDoc(doc));
    },
    syncSidebarState(collapsed, doc = typeof document !== 'undefined' ? document : null) {
        const isDocLike = collapsed && (collapsed.nodeType === 9 || collapsed.ownerDocument);
        const resolvedDoc = getDoc(isDocLike ? collapsed : doc);
        const isCollapsed = isDocLike
            ? resolvedDoc?.documentElement?.dataset?.sidebarCollapsed === 'true'
            : Boolean(collapsed);
        const state = resolvedDoc ? stateByDoc.get(resolvedDoc) : null;
        if (!isCollapsed && state?.activeTrigger?.hasAttribute?.('data-sidebar-tooltip')) {
            hideTooltipNow(resolvedDoc);
        }
    },
    getElement(doc = typeof document !== 'undefined' ? document : null) {
        const resolvedDoc = getDoc(doc);
        return resolvedDoc ? stateByDoc.get(resolvedDoc)?.tooltipEl || null : null;
    },
});

/**
 * WCAG 1.4.13 compliant delegated tooltip controller (dismissible via Esc, hoverable, persistent).
 */
export function bootAdasiTooltips(root = typeof document !== 'undefined' ? document : null) {
    const doc = getDoc(root);
    if (!doc || typeof doc.addEventListener !== 'function') return;
    if (bootedDocuments.has(doc)) return;
    bootedDocuments.add(doc);

    syncOverflowFocusability(doc, doc);
    const win = getWindow(doc);
    const state = getState(doc);
    if (typeof win?.MutationObserver === 'function' && doc.body && typeof doc.body.nodeType === 'number') {
        state.overflowMutationObserver = new win.MutationObserver((mutations) => {
            const dirtyNodes = [];
            for (const mutation of mutations) {
                if (mutation.type === 'attributes') {
                    if (mutation.target && !isAgGridVirtualBodyNode(mutation.target)) {
                        dirtyNodes.push(mutation.target);
                    }
                    continue;
                }
                if (mutation.target && isAgGridVirtualBodyNode(mutation.target)) {
                    continue;
                }
                for (const added of mutation.addedNodes || []) {
                    if (added?.nodeType === 1 && !isAgGridVirtualBodyNode(added)) {
                        dirtyNodes.push(added);
                    }
                }
            }
            if (dirtyNodes.length > 0) {
                scheduleOverflowSync(doc, dirtyNodes);
            }
        });
        state.overflowMutationObserver.observe(doc.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['data-ui-tooltip', 'data-ui-tooltip-when'],
        });
    }

    doc.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') return;
        const target = event.target;
        if (!target?.closest) return;
        const state = getState(doc);

        if (target.closest(`#${TOOLTIP_ID}`)) {
            state.pointerOverTooltip = true;
            if (state.hideTimer !== null) {
                clearTimeout(state.hideTimer);
                state.hideTimer = null;
            }
            return;
        }

        const trigger = target.closest('[data-ui-tooltip]');
        if (!trigger || !isEligibleTrigger(trigger, doc)) return;
        if (trigger === state.activeTrigger && !state.tooltipEl?.hidden) {
            state.pointerOverTrigger = true;
            if (state.hideTimer !== null) {
                clearTimeout(state.hideTimer);
                state.hideTimer = null;
            }
            return;
        }

        const warmPeerSwitch = Boolean(
            (state.activeTrigger && !state.tooltipEl?.hidden)
            || (state.lastHiddenAt && Date.now() - state.lastHiddenAt <= WARM_HANDOFF_MS)
        );
        clearTimers(state);
        state.pointerOverTrigger = true;
        if (warmPeerSwitch) {
            showTooltipNow(trigger, doc);
            return;
        }
        const delay = trigger.hasAttribute('data-sidebar-tooltip') ? SIDEBAR_SHOW_DELAY_MS : SHOW_DELAY_MS;
        state.showTimer = setTimeout(() => {
            state.showTimer = null;
            if (state.pointerOverTrigger) {
                showTooltipNow(trigger, doc);
            }
        }, delay);
    });

    doc.addEventListener('pointerout', (event) => {
        if (event.pointerType === 'touch') return;
        const target = event.target;
        if (!target?.closest) return;
        const state = getState(doc);
        const related = event.relatedTarget;

        if (target.closest(`#${TOOLTIP_ID}`)) {
            if (!related?.closest?.(`#${TOOLTIP_ID}`)) {
                state.pointerOverTooltip = false;
                scheduleHide(doc);
            }
            return;
        }

        const trigger = target.closest('[data-ui-tooltip]');
        if (!trigger) return;
        if (related && trigger.contains?.(related)) return;
        if (trigger === state.activeTrigger || state.showTimer !== null) {
            state.pointerOverTrigger = false;
            scheduleHide(doc);
        }
    });

    doc.addEventListener('pointerdown', (event) => {
        const target = event.target;
        if (target?.closest?.(`#${TOOLTIP_ID}`)) return;
        const state = getState(doc);
        state.suppressFocusUntil = Date.now() + 600;
        clearTimers(state);
        if (state.activeTrigger || (state.tooltipEl && !state.tooltipEl.hidden)) {
            hideTooltipNow(doc);
        }
    });

    doc.addEventListener('adasi:dropdown-show', () => {
        hideTooltipNow(doc);
    });

    doc.addEventListener('focusin', (event) => {
        const trigger = event.target?.closest?.('[data-ui-tooltip]');
        if (!trigger || !isEligibleTrigger(trigger, doc)) return;
        const state = getState(doc);
        if (Date.now() < state.suppressFocusUntil) return;
        clearTimers(state);
        showTooltipNow(trigger, doc);
    });

    doc.addEventListener('focusout', (event) => {
        const trigger = event.target?.closest?.('[data-ui-tooltip]');
        if (!trigger) return;
        const related = event.relatedTarget;
        if (related && trigger.contains?.(related)) return;
        if (trigger === getState(doc).activeTrigger) {
            scheduleHide(doc);
        }
    });

    doc.addEventListener('keydown', (event) => {
        const state = stateByDoc.get(doc);
        if (state) {
            state.suppressFocusUntil = 0;
        }
        if (event.key !== 'Escape') return;
        if (!state?.tooltipEl || state.tooltipEl.hidden) return;
        event.stopPropagation?.();
        hideTooltipNow(doc);
    }, true);
}
