/**
 * ADASI Portal Supplier — Shared Overlay Modality Manager
 *
 * Provides ref-counted, multi-level ancestor-walk background `inert` management
 * (supporting both body-mounted overlays like lightbox/smart-panel AND content-mounted
 * `<x-ui.dialog>` / `<x-ui.drawer>` inside `#mainWrapper > #main-content`), preserves
 * preexisting `inert` flags (e.g. collapsed mobile sidebar), tracks Bootstrap `.modal`
 * lifecycle events without conflicting with Bootstrap focus traps, and restores focus safely.
 */

const stateByDoc = new WeakMap();
const returnFocusMap = new WeakMap();
const boundBootstrapDocs = new WeakSet();

function getDocState(doc) {
    let state = stateByDoc.get(doc);
    if (!state) {
        state = {
            activeStack: [],
            ownedNodes: new Set(),
            ownedBaseline: new WeakMap(),
            nativeDialogs: new Set(),
            observer: null,
        };
        stateByDoc.set(doc, state);
    }
    return state;
}

function isExemptNode(node) {
    if (!node) return true;
    if (
        node.id === 'adasi-form-announcer'
        || node.id === 'adasi-toast-announcer'
        || node.id === 'adasi-toast-announcer-assertive'
        || node.id === 'adasiLoader'
        || node.classList?.contains?.('adasi-toast-region')
        || node.classList?.contains?.('adasi-loader-overlay')
    ) {
        return true;
    }
    const tag = node.tagName;
    return tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEMPLATE';
}

function getAncestorChain(overlayEl, doc) {
    const ancestors = new Set();
    let cursor = overlayEl;
    while (cursor && cursor !== doc.body) {
        ancestors.add(cursor);
        cursor = cursor.parentElement;
    }
    return ancestors;
}

function collectBackgroundSiblings(overlayEl, doc) {
    if (!overlayEl || !doc?.body) return [];

    const targets = [];
    let cursor = overlayEl;
    while (cursor && cursor !== doc.body && cursor.parentElement) {
        const parent = cursor.parentElement;
        const children = Array.from(parent.children || []);
        for (const sibling of children) {
            if (sibling === cursor || sibling === overlayEl) continue;
            if (overlayEl.id === 'sidebar' && sibling.id === 'sidebarOverlay') continue;
            if (overlayEl.id === 'chatDrawer' && sibling.id === 'chatDrawerScrim') continue;
            if (overlayEl.id === 'shellUtilityDrawer' && sibling.id === 'shellUtilityDrawerScrim') continue;
            if (isExemptNode(sibling)) continue;
            targets.push(sibling);
        }
        if (parent === doc.body) break;
        cursor = parent;
    }

    return targets;
}

function emitModalityChange(doc, state) {
    const activeCount = state.activeStack.length + state.nativeDialogs.size;
    doc.defaultView?.dispatchEvent?.(new CustomEvent('adasi:overlay-modality-change', {
        detail: {
            activeCount,
            overlayCount: state.activeStack.length,
            nativeDialogCount: state.nativeDialogs.size,
        },
    }));
}

function syncOverlayInertState(doc, state) {
    if (state.activeStack.length === 0) {
        for (const node of state.ownedNodes) {
            node.inert = Boolean(state.ownedBaseline.get(node));
            state.ownedBaseline.delete(node);
        }
        state.ownedNodes.clear();
        doc.body.classList?.remove('ui-dialog-open');
        return;
    }

    const activeTop = state.activeStack[state.activeStack.length - 1];
    const topTargets = new Set(collectBackgroundSiblings(activeTop, doc));
    const topAncestors = getAncestorChain(activeTop, doc);

    for (const node of [...topTargets, ...topAncestors]) {
        if (!state.ownedNodes.has(node)) {
            state.ownedBaseline.set(node, Boolean(node.inert));
            state.ownedNodes.add(node);
        }
    }

    for (const node of state.ownedNodes) {
        if (topAncestors.has(node)) {
            node.inert = false;
        } else if (topTargets.has(node)) {
            node.inert = true;
        } else {
            node.inert = Boolean(state.ownedBaseline.get(node));
        }
    }

    doc.body.classList?.add('ui-dialog-open');
}

function syncObserver(doc, state) {
    if (typeof MutationObserver !== 'function' || !doc?.body || typeof doc.body.nodeType !== 'number') {
        return;
    }

    const shouldObserve = state.activeStack.length > 0 || state.nativeDialogs.size > 0;
    if (shouldObserve && !state.observer) {
        state.observer = new MutationObserver(() => {
            pruneDisconnected(doc, state);
        });
        state.observer.observe(doc.body, { childList: true, subtree: true });
    } else if (!shouldObserve && state.observer) {
        state.observer.disconnect();
        state.observer = null;
    }
}

function pruneDisconnected(doc, state) {
    let changed = false;

    for (let i = state.activeStack.length - 1; i >= 0; i -= 1) {
        const el = state.activeStack[i];
        if (!el || el.isConnected === false) {
            state.activeStack.splice(i, 1);
            if (el) returnFocusMap.delete(el);
            changed = true;
        }
    }

    for (const modal of Array.from(state.nativeDialogs)) {
        if (!modal || modal.isConnected === false) {
            state.nativeDialogs.delete(modal);
            changed = true;
        }
    }

    if (changed) {
        syncOverlayInertState(doc, state);
        syncObserver(doc, state);
        emitModalityChange(doc, state);
    }

    return changed;
}

export function bindNativeDialogModality(doc = globalThis.document) {
    if (!doc || typeof doc.addEventListener !== 'function' || boundBootstrapDocs.has(doc)) return;
    boundBootstrapDocs.add(doc);

    doc.addEventListener('adasi:modal-show', (event) => {
        const modal = event.target;
        if (!modal) return;
        const state = getDocState(doc);
        if (!state.nativeDialogs.has(modal)) {
            state.nativeDialogs.add(modal);
            syncObserver(doc, state);
            emitModalityChange(doc, state);
        }
    });

    doc.addEventListener('adasi:modal-hidden', (event) => {
        const modal = event.target;
        if (!modal) return;
        const state = getDocState(doc);
        if (state.nativeDialogs.delete(modal)) {
            syncObserver(doc, state);
            emitModalityChange(doc, state);
        }
    });

    doc.defaultView?.addEventListener?.('pageshow', (event) => {
        if (!event?.persisted) return;
        const state = stateByDoc.get(doc);
        if (state) {
            pruneDisconnected(doc, state);
        }
    });
}

function isSessionExpiredOverlay(node) {
    return Boolean(
        node && (
            node.hasAttribute?.('data-session-expired-modal')
            || node.dataset?.sessionExpiredModal !== undefined
        ),
    );
}

function isDistinctOverlayRoot(node) {
    return Boolean(
        node && (
            node.matches?.('[data-ui-dialog], [data-ui-drawer], [data-session-expired-modal], #adasi-smart-panel, #adasiImageLightbox, #sidebar, #chatDrawer, #shellUtilityDrawer')
            || node.dataset?.uiDialog !== undefined
            || node.dataset?.uiDrawer !== undefined
            || node.hasAttribute?.('data-session-expired-modal')
            || node.id === 'adasi-smart-panel'
            || node.id === 'adasiImageLightbox'
            || node.id === 'sidebar'
            || node.id === 'chatDrawer'
            || node.id === 'shellUtilityDrawer'
        ),
    );
}

export function syncMobileSidebarDrawerModality({
    sidebarEl,
    isOpen,
    isDesktop,
    triggerEl = null,
    restoreFocus = true,
    doc = globalThis.document,
    modality = null,
} = {}) {
    if (!sidebarEl) return;

    const resolvedModality = modality || {
        acquire: acquireOverlayModality,
        release: releaseOverlayModality,
    };

    if (!isDesktop && isOpen) {
        sidebarEl.inert = false;
        sidebarEl.removeAttribute?.('inert');
        sidebarEl.setAttribute?.('aria-hidden', 'false');
        sidebarEl.setAttribute?.('role', 'dialog');
        sidebarEl.setAttribute?.('aria-modal', 'true');
        resolvedModality.acquire(sidebarEl, { triggerEl, doc });
        return;
    }

    sidebarEl.removeAttribute?.('role');
    sidebarEl.removeAttribute?.('aria-modal');
    resolvedModality.release(sidebarEl, {
        restoreFocus: Boolean(restoreFocus) && !isDesktop,
        doc,
    });

    if (isDesktop) {
        sidebarEl.inert = false;
        sidebarEl.removeAttribute?.('inert');
        sidebarEl.setAttribute?.('aria-hidden', 'false');
    } else {
        sidebarEl.inert = true;
        sidebarEl.setAttribute?.('aria-hidden', 'true');
    }
}

export function acquireOverlayModality(overlayEl, { triggerEl = null, doc = globalThis.document } = {}) {
    if (!overlayEl || !doc?.body || overlayEl.isConnected === false) return;
    const state = getDocState(doc);
    pruneDisconnected(doc, state);

    const existingIndex = state.activeStack.indexOf(overlayEl);
    if (existingIndex === -1) {
        const invoker = triggerEl ?? doc.activeElement ?? null;
        if (invoker) {
            returnFocusMap.set(overlayEl, invoker);
        }
        state.activeStack.push(overlayEl);
    } else if (existingIndex !== state.activeStack.length - 1) {
        state.activeStack.splice(existingIndex, 1);
        state.activeStack.push(overlayEl);
    }

    // Keep blocking session-expired modals above lower-layer dialogs/drawers so
    // async background overlays can never inert an active session-expired prompt.
    if (!isSessionExpiredOverlay(overlayEl)) {
        const sessionOverlays = state.activeStack.filter(isSessionExpiredOverlay);
        if (sessionOverlays.length > 0) {
            state.activeStack = [
                ...state.activeStack.filter((el) => !isSessionExpiredOverlay(el)),
                ...sessionOverlays,
            ];
        }
    }

    syncOverlayInertState(doc, state);
    syncObserver(doc, state);
    emitModalityChange(doc, state);
}

export function releaseOverlayModality(overlayEl, { restoreFocus = true, doc = globalThis.document } = {}) {
    if (!overlayEl || !doc?.body) return;
    const state = getDocState(doc);
    pruneDisconnected(doc, state);

    let index = state.activeStack.lastIndexOf(overlayEl);
    let targetOverlay = overlayEl;
    if (index === -1 && !isDistinctOverlayRoot(overlayEl)) {
        for (let i = state.activeStack.length - 1; i >= 0; i -= 1) {
            const candidate = state.activeStack[i];
            if (typeof candidate?.contains === 'function' && candidate.contains(overlayEl)) {
                index = i;
                targetOverlay = candidate;
                break;
            }
        }
    }

    if (index !== -1) {
        state.activeStack.splice(index, 1);
    }

    syncOverlayInertState(doc, state);
    syncObserver(doc, state);

    const invoker = returnFocusMap.get(targetOverlay) ?? returnFocusMap.get(overlayEl);
    returnFocusMap.delete(targetOverlay);
    if (targetOverlay !== overlayEl) {
        returnFocusMap.delete(overlayEl);
    }
    if (restoreFocus && invoker && invoker.isConnected !== false && typeof invoker.focus === 'function') {
        invoker.focus({ preventScroll: true });
    }

    emitModalityChange(doc, state);
}

export function releaseOverlaysWithin(container, { doc = globalThis.document } = {}) {
    if (!container || !doc?.body) return;
    const state = getDocState(doc);
    pruneDisconnected(doc, state);

    const isInside = (node) => Boolean(
        node && (node === container || (typeof container.contains === 'function' && container.contains(node))),
    );

    const matchingOverlays = state.activeStack.filter(isInside);
    for (let i = matchingOverlays.length - 1; i >= 0; i -= 1) {
        releaseOverlayModality(matchingOverlays[i], { restoreFocus: false, doc });
    }

    const nativeDialogs = new Set(Array.from(container.querySelectorAll?.('dialog.ui-native-dialog[open], dialog[open]') || []));
    for (const modal of Array.from(state.nativeDialogs)) {
        if (isInside(modal)) {
            nativeDialogs.add(modal);
        }
    }

    let touchedDialogs = false;
    for (const modal of nativeDialogs) {
        touchedDialogs = true;
        try {
            const inst = doc.defaultView?.AdasiModal?.getInstance?.(modal);
            if (inst?.hide) {
                inst.hide('container-swap');
            } else if (typeof modal.close === 'function' && modal.open) {
                modal.close();
            } else {
                modal.removeAttribute?.('open');
                try { modal.open = false; } catch {}
            }
        } catch {
            // Best-effort hide before DOM swap removes the dialog subtree.
        }
        state.nativeDialogs.delete(modal);
    }

    for (const popover of Array.from(container.querySelectorAll?.('[popover]') || [])) {
        if (typeof popover.hidePopover === 'function' && popover.matches?.(':popover-open')) {
            try {
                popover.hidePopover();
            } catch {
                // Best-effort hide before DOM swap removes the popover subtree.
            }
        }
    }

    if (touchedDialogs) {
        syncObserver(doc, state);
        emitModalityChange(doc, state);
    }
}

export function getActiveOverlayCount(doc = globalThis.document) {
    if (!doc) return 0;
    const state = stateByDoc.get(doc);
    if (!state) return 0;
    pruneDisconnected(doc, state);
    return state.activeStack.length + state.nativeDialogs.size;
}

export function resetOverlayModality(doc = globalThis.document) {
    if (!doc) return;
    const state = stateByDoc.get(doc);
    if (!state) return;
    state.nativeDialogs.clear();
    while (state.activeStack.length > 0) {
        const top = state.activeStack[state.activeStack.length - 1];
        releaseOverlayModality(top, { restoreFocus: false, doc });
    }
    syncOverlayInertState(doc, state);
    syncObserver(doc, state);
}

if (typeof document !== 'undefined') {
    bindNativeDialogModality(document);
}

if (typeof window !== 'undefined') {
    window.AdasiOverlayModality = Object.freeze({
        acquire: acquireOverlayModality,
        release: releaseOverlayModality,
        releaseWithin: releaseOverlaysWithin,
        activeCount: getActiveOverlayCount,
        reset: resetOverlayModality,
        syncSidebarDrawer: syncMobileSidebarDrawerModality,
    });
}
