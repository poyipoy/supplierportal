import {
    computeFlyoutPanelPosition,
    isPointInAimTriangle,
} from './sidebar-tree-core.js';

const RAIL_TRIGGER_SELECTOR = '[data-sidebar-rail-trigger], [data-sidebar-group-trigger][data-sidebar-group-level="1"], .sidebar-tree__trigger--l1';
const TOOLTIP_SELECTOR = '#adasiTooltipPopover';
const HOVER_INTENT_DELAY_MS = 150;
const AIM_GRACE_DELAY_MS = 300;
const LEAVE_COLLAPSE_DELAY_MS = 300;
const DEFAULT_PANEL_WIDTH = 240;
const DEFAULT_PANEL_HEIGHT = 240;

const getDirectChildren = (el, selector) => (
    Array.from(el?.children || []).filter((child) => child.matches?.(selector))
);

const readGroupLabel = (groupEl) => {
    if (!groupEl) return '';
    const triggerEl = getDirectChildren(groupEl, '[data-sidebar-group-trigger]')[0]
        || groupEl.querySelector?.('[data-sidebar-group-trigger]');
    const labelText = triggerEl?.querySelector?.('.sidebar-tree__label')?.textContent?.trim();
    if (labelText) return labelText;
    return groupEl.getAttribute?.('data-sidebar-group-label')
        || triggerEl?.textContent?.trim()
        || '';
};

/**
 * Extract recursive branch & leaf items from a rendered <li data-sidebar-group> node.
 */
const readGroupItems = (groupEl) => {
    const panelEl = getDirectChildren(groupEl, '[data-sidebar-group-panel]')[0]
        || groupEl?.querySelector?.('[data-sidebar-group-panel]');
    const listEl = panelEl?.querySelector?.('ul.sidebar-tree__children') || panelEl;
    if (!listEl) return [];

    const items = [];
    for (const li of getDirectChildren(listEl, 'li.sidebar-tree__item')) {
        if (li.hidden) continue;

        if (li.hasAttribute?.('data-sidebar-group')) {
            const id = li.getAttribute('data-sidebar-group');
            const label = readGroupLabel(li);
            const children = readGroupItems(li);
            if (children.length > 0) {
                items.push({
                    kind: 'branch',
                    id,
                    label,
                    sourceEl: li,
                    hasActive: Boolean(li.querySelector?.('a.sidebar-link.active')),
                    children,
                });
            }
            continue;
        }

        const linkEl = li.querySelector?.('a.sidebar-link[href], span.sidebar-link--disabled');
        if (!linkEl || linkEl.hidden) continue;

        const isDisabled = linkEl.hasAttribute?.('data-sidebar-disabled')
            || linkEl.getAttribute?.('aria-disabled') === 'true';
        const label = linkEl.querySelector?.('.sidebar-link-label')?.textContent?.trim()
            || linkEl.getAttribute?.('aria-label')
            || linkEl.textContent?.trim()
            || '';
        const iconSvg = linkEl.querySelector?.('.sidebar-link-icon svg');
        const badgeEl = linkEl.querySelector?.('.sidebar-link-trailing .chat-badge:not(.tw\\:hidden)');

        items.push({
            kind: 'leaf',
            label,
            href: isDisabled ? null : linkEl.getAttribute('href'),
            active: linkEl.classList?.contains?.('active') || linkEl.getAttribute?.('aria-current') === 'page',
            disabled: isDisabled,
            disabledHint: linkEl.getAttribute?.('title') || '',
            ariaLabel: linkEl.getAttribute?.('aria-label') || label,
            iconSvg: iconSvg ? iconSvg.cloneNode(true) : null,
            badgeText: badgeEl ? badgeEl.textContent?.trim() : '',
            badgeClass: badgeEl ? badgeEl.className : '',
            sourceEl: linkEl,
        });
    }

    return items;
};

/**
 * Bind Infor LN-style Cascading Horizontal Multi-Panel Flyout for the collapsed 64px Icon Rail.
 *
 * Panel 1 opens only on a click or keyboard activation of a rail icon. Inside the flyout, resting
 * on a branch row previews its child panel (transient); clicking the branch pins it. Transient
 * panels fold back when the pointer settles on another row or leaves the rail and flyout. Pinned
 * panels stay open, ignore hover on sibling branches, and close only on a click outside the rail
 * and flyout, a leaf navigation, Escape, Tab, a modal, an iframe focus, or a viewport resize.
 */
export const bindSidebarRailFlyout = ({
    sidebarEl,
    hostEl,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    isRailActive = () => false,
    onLeafNavigate = null,
} = {}) => {
    if (!sidebarEl || !hostEl || !doc || !win) {
        return {
            isOpen: () => false,
            isOpenForTrigger: () => false,
            close: () => {},
            openForTrigger: () => false,
            destroy: () => {},
        };
    }

    let stack = []; // [{ depth, groupId, label, panelEl, triggerEl, direction, items }]
    let activeRailTrigger = null;
    let openMode = null; // 'click' | 'keyboard'
    let intentTimer = null;
    let intentDepth = null;
    let leaveTimer = null;
    let lastPointer = null;
    const hoveredRowByDepth = new Map();

    const clearHoverIntent = () => {
        if (intentTimer !== null) win.clearTimeout?.(intentTimer);
        intentTimer = null;
        intentDepth = null;
    };

    const clearLeaveTimer = () => {
        if (leaveTimer !== null) win.clearTimeout?.(leaveTimer);
        leaveTimer = null;
    };

    const emitWindowEvent = (name, detail = undefined) => {
        if (typeof win.dispatchEvent !== 'function' || typeof CustomEvent !== 'function') return;
        try {
            win.dispatchEvent(new CustomEvent(name, detail === undefined ? undefined : { detail }));
        } catch {}
    };

    const isContextMenuOpen = () => {
        const menu = doc.querySelector?.('[data-workspace-session-menu]');
        return Boolean(menu && !menu.hidden);
    };

    const isOpen = () => stack.length > 0 && !hostEl.hidden;

    const createArrowNode = () => {
        const tpl = sidebarEl.querySelector?.('template[data-sidebar-flyout-arrow]');
        const svg = tpl?.content?.firstElementChild;
        if (svg && typeof svg.cloneNode === 'function') {
            return svg.cloneNode(true);
        }
        const fallback = doc.createElement('span');
        fallback.setAttribute('aria-hidden', 'true');
        fallback.textContent = '▸';
        return fallback;
    };

    const hideHostPopover = () => {
        if (typeof hostEl.hidePopover === 'function' && hostEl.matches?.(':popover-open')) {
            try {
                hostEl.hidePopover();
            } catch {}
        }
        hostEl.hidden = true;
    };

    const showHostPopover = () => {
        win.AdasiTooltip?.hide?.(doc);
        hostEl.hidden = false;
        if (typeof hostEl.showPopover === 'function') {
            try {
                if (!hostEl.hasAttribute?.('popover')) {
                    hostEl.setAttribute?.('popover', 'manual');
                }
                if (!hostEl.matches?.(':popover-open')) {
                    hostEl.showPopover();
                }
            } catch {
                hostEl.removeAttribute?.('popover');
            }
        }
    };

    const syncRailTriggerState = (triggerEl, expanded) => {
        if (!triggerEl) return;
        triggerEl.classList?.toggle?.('is-flyout-open', Boolean(expanded));
        if (isRailActive()) {
            triggerEl.setAttribute?.('aria-expanded', expanded ? 'true' : 'false');
        }
    };

    const truncateToDepth = (keepDepth) => {
        let removedContextSelection = false;
        while (stack.length > keepDepth) {
            const removed = stack.pop();
            hoveredRowByDepth.delete(removed.depth);
            if (removed.panelEl?.querySelector?.('.is-context-selected')) {
                removedContextSelection = true;
            }
            if (removed.triggerEl && removed.depth > 1) {
                removed.triggerEl.classList?.remove?.('is-branch-open');
                removed.triggerEl.setAttribute?.('aria-expanded', 'false');
            }
            removed.panelEl?.remove?.();
        }
        if (removedContextSelection) {
            emitWindowEvent('ui-sidebar-flyout-closed');
        }
    };

    const close = ({ restoreFocus = false } = {}) => {
        const wasOpen = isOpen();
        const focusTarget = restoreFocus ? activeRailTrigger : null;
        clearHoverIntent();
        clearLeaveTimer();
        hoveredRowByDepth.clear();
        lastPointer = null;
        truncateToDepth(0);
        if (activeRailTrigger) {
            syncRailTriggerState(activeRailTrigger, false);
            activeRailTrigger = null;
        }
        openMode = null;
        hideHostPopover();
        if (wasOpen) {
            emitWindowEvent('ui-sidebar-flyout-closed');
        }
        if (focusTarget && typeof focusTarget.focus === 'function') {
            focusTarget.focus();
        }
    };

    const positionPanel = (panelEl, anchorEl, depth, preferredDirection = 'right') => {
        const rawAnchorRect = anchorEl?.getBoundingClientRect?.() || { left: 0, right: 64, top: 80, bottom: 118 };
        const containerEl = depth === 1
            ? sidebarEl
            : anchorEl?.closest?.('.sidebar-flyout-panel');
        const containerRect = containerEl?.getBoundingClientRect?.();
        const hasContainerBounds = Boolean(containerRect && (containerRect.width > 0 || containerRect.right > containerRect.left));
        const anchorRect = {
            left: hasContainerBounds ? containerRect.left : rawAnchorRect.left,
            right: hasContainerBounds ? containerRect.right : rawAnchorRect.right,
            top: rawAnchorRect.top,
            bottom: rawAnchorRect.bottom,
        };
        const measured = panelEl.getBoundingClientRect?.();
        const panelWidth = measured?.width > 0 ? measured.width : DEFAULT_PANEL_WIDTH;
        const panelHeight = measured?.height > 0 ? measured.height : DEFAULT_PANEL_HEIGHT;
        const pos = computeFlyoutPanelPosition({
            anchorRect,
            panelWidth,
            panelHeight,
            viewportWidth: win.innerWidth || 1280,
            viewportHeight: win.innerHeight || 800,
            depth,
            preferredDirection,
        });
        panelEl.style.left = `${pos.left}px`;
        panelEl.style.top = `${pos.top}px`;
        panelEl.style.maxHeight = `${pos.maxHeight}px`;
        panelEl.dataset.flyoutDirection = pos.direction;
        return pos.direction;
    };

    const getPanelFocusableItems = (panelEl) => (
        Array.from(panelEl?.querySelectorAll?.('[role="menuitem"]') || [])
            .filter((node) => !node.hidden)
    );

    // Flyout rows already show their name, so the custom tooltip only appears when the label is
    // cut off with an ellipsis. It sits above the row so it never covers the child panel.
    const attachOverflowTooltip = (rowEl, labelSpan, text) => {
        rowEl.setAttribute('data-ui-tooltip', text);
        rowEl.setAttribute('data-ui-tooltip-when', 'overflow');
        rowEl.setAttribute('data-ui-tooltip-placement', 'top');
        labelSpan.setAttribute('data-ui-tooltip-measure', '');
    };

    const openPanelAtDepth = ({ depth, groupId, label, items, anchorEl, preferredDirection = 'right', focusFirst = false, pinned = true }) => {
        truncateToDepth(depth - 1);

        const panelEl = doc.createElement('div');
        panelEl.className = 'sidebar-flyout-panel';
        panelEl.setAttribute('role', 'menu');
        panelEl.setAttribute('aria-label', label || hostEl.dataset?.submenuLabel || 'Module submenu');
        panelEl.dataset.flyoutDepth = String(depth);
        panelEl.dataset.flyoutGroup = groupId;

        if (depth === 1) {
            const headerEl = doc.createElement('div');
            headerEl.className = 'sidebar-flyout__header';
            headerEl.textContent = label;
            panelEl.appendChild(headerEl);
        }

        const listEl = doc.createElement('ul');
        listEl.className = 'sidebar-flyout__list';
        listEl.setAttribute('role', 'none');

        for (const item of items) {
            const li = doc.createElement('li');
            li.className = 'sidebar-flyout__item';
            li.setAttribute('role', 'none');

            if (item.kind === 'branch') {
                const btn = doc.createElement('button');
                btn.type = 'button';
                btn.className = `sidebar-flyout__branch ui-motion ui-focus-ring${item.hasActive ? ' has-active-child' : ''}`;
                btn.setAttribute('role', 'menuitem');
                btn.setAttribute('aria-haspopup', 'menu');
                btn.setAttribute('aria-expanded', 'false');
                btn.dataset.flyoutBranch = item.id;
                btn.dataset.flyoutDepth = String(depth);

                const labelSpan = doc.createElement('span');
                labelSpan.className = 'sidebar-flyout__label';
                labelSpan.textContent = item.label;

                const arrowSpan = doc.createElement('span');
                arrowSpan.className = 'sidebar-flyout__arrow';
                arrowSpan.setAttribute('aria-hidden', 'true');
                arrowSpan.appendChild(createArrowNode());

                attachOverflowTooltip(btn, labelSpan, item.label);
                btn.appendChild(labelSpan);
                btn.appendChild(arrowSpan);
                btn._flyoutBranchItem = item;
                li.appendChild(btn);
            } else if (item.disabled) {
                const span = doc.createElement('span');
                span.className = 'sidebar-flyout__leaf sidebar-flyout__leaf--disabled';
                span.setAttribute('role', 'menuitem');
                span.setAttribute('aria-disabled', 'true');
                span.setAttribute('tabindex', '-1');
                // The disabled reason is not visible in the row, so its tooltip always shows.
                span.setAttribute('data-ui-tooltip', item.disabledHint ? `${item.label}: ${item.disabledHint}` : item.label);
                span.setAttribute('data-ui-tooltip-placement', 'top');

                if (item.iconSvg) {
                    const iconWrap = doc.createElement('span');
                    iconWrap.className = 'sidebar-flyout__icon';
                    iconWrap.setAttribute('aria-hidden', 'true');
                    iconWrap.appendChild(item.iconSvg.cloneNode(true));
                    span.appendChild(iconWrap);
                }

                const labelSpan = doc.createElement('span');
                labelSpan.className = 'sidebar-flyout__label';
                labelSpan.textContent = item.label;
                span.appendChild(labelSpan);
                li.appendChild(span);
            } else {
                const a = doc.createElement('a');
                a.href = item.href;
                a.setAttribute('href', item.href);
                a.className = `sidebar-flyout__leaf ui-motion ui-focus-ring${item.active ? ' active' : ''}`;
                a.setAttribute('role', 'menuitem');
                a.setAttribute('aria-label', item.ariaLabel || item.label);
                a.dataset.sidebarLeaf = 'true';
                if (item.active) a.setAttribute('aria-current', 'page');

                if (item.iconSvg) {
                    const iconWrap = doc.createElement('span');
                    iconWrap.className = 'sidebar-flyout__icon';
                    iconWrap.setAttribute('aria-hidden', 'true');
                    iconWrap.appendChild(item.iconSvg.cloneNode(true));
                    a.appendChild(iconWrap);
                }

                const labelSpan = doc.createElement('span');
                labelSpan.className = 'sidebar-flyout__label';
                labelSpan.textContent = item.label;
                attachOverflowTooltip(a, labelSpan, item.label);
                a.appendChild(labelSpan);

                if (item.badgeText) {
                    const badge = doc.createElement('span');
                    badge.className = item.badgeClass || 'chat-badge';
                    badge.setAttribute('aria-hidden', 'true');
                    badge.textContent = item.badgeText;
                    a.appendChild(badge);
                }

                li.appendChild(a);
            }

            listEl.appendChild(li);
        }

        panelEl.appendChild(listEl);
        hostEl.appendChild(panelEl);

        if (depth === 1) {
            showHostPopover();
        }

        const direction = positionPanel(panelEl, anchorEl, depth, preferredDirection);
        if (depth > 1 && anchorEl) {
            anchorEl.classList?.add?.('is-branch-open');
            anchorEl.setAttribute?.('aria-expanded', 'true');
        }

        // Panel 1 is always opened by an explicit rail action, so it is pinned by definition.
        stack.push({ depth, groupId, label, panelEl, triggerEl: anchorEl, direction, items, pinned: depth === 1 || pinned });

        if (focusFirst) {
            const firstItem = getPanelFocusableItems(panelEl)[0];
            firstItem?.focus?.();
        }

        return panelEl;
    };

    const openForTrigger = (triggerEl, { mode = 'click', focusFirst = false } = {}) => {
        if (!isRailActive() || !triggerEl) return false;
        const groupEl = triggerEl.closest?.('[data-sidebar-group][data-sidebar-level="1"]');
        if (!groupEl) return false;

        const groupId = groupEl.getAttribute('data-sidebar-group');
        const label = readGroupLabel(groupEl);
        const items = readGroupItems(groupEl);
        if (!items.length) return false;

        win.AdasiDismissDropdowns?.(null, { keepSidebarFlyout: true });
        emitWindowEvent('ui-sidebar-flyout-opened');

        if (activeRailTrigger && activeRailTrigger !== triggerEl) {
            syncRailTriggerState(activeRailTrigger, false);
        }

        activeRailTrigger = triggerEl;
        openMode = mode;
        syncRailTriggerState(triggerEl, true);
        clearHoverIntent();
        clearLeaveTimer();

        openPanelAtDepth({
            depth: 1,
            groupId,
            label,
            items,
            anchorEl: triggerEl,
            preferredDirection: 'right',
            focusFirst,
        });

        return true;
    };

    // Pinning a panel also pins every panel above it: clicking deep inside a hover preview commits
    // the whole visible path.
    const pinThroughDepth = (depth) => {
        for (const entry of stack) {
            if (entry.depth <= depth) entry.pinned = true;
        }
    };

    // Collapse hover previews, keeping everything up to the deepest pinned panel.
    const collapseTransientPanels = () => {
        const firstTransient = stack.findIndex((entry) => !entry.pinned);
        if (firstTransient !== -1) {
            truncateToDepth(firstTransient);
        }
    };

    /**
     * Open (or toggle) the child panel of a branch row.
     * pin=false: hover preview. pin=true: click/keyboard; a click on a previewed branch pins it,
     * a click on an already pinned branch (toggle) folds it.
     */
    const handlePanelRowActivation = (rowEl, depth, { focusFirst = false, toggle = false, pin = true } = {}) => {
        const currentEntry = stack[depth - 1];
        if (!currentEntry || !rowEl.hasAttribute?.('data-flyout-branch')) return;

        const branchItem = rowEl._flyoutBranchItem;
        if (!branchItem) return;
        const existingChild = stack[depth];
        if (existingChild && existingChild.groupId === branchItem.id) {
            if (pin && !existingChild.pinned) {
                pinThroughDepth(depth + 1);
            } else if (toggle) {
                truncateToDepth(depth);
                return;
            }
            if (focusFirst) {
                getPanelFocusableItems(existingChild.panelEl)[0]?.focus?.();
            }
            return;
        }
        openPanelAtDepth({
            depth: depth + 1,
            groupId: branchItem.id,
            label: branchItem.label,
            items: branchItem.children,
            anchorEl: rowEl,
            preferredDirection: currentEntry.direction || 'right',
            focusFirst,
            pinned: pin,
        });
        if (pin) {
            pinThroughDepth(depth + 1);
        }
    };

    const readPointer = (event) => (
        typeof event?.clientX === 'number' && typeof event?.clientY === 'number'
            ? { x: event.clientX, y: event.clientY }
            : null
    );

    const isInsideSurface = (node) => Boolean(
        node && (
            hostEl.contains?.(node)
            || sidebarEl.contains?.(node)
            || node.closest?.(TOOLTIP_SELECTOR)
        )
    );

    const onHostPointerOver = (event) => {
        if (event.pointerType === 'touch' || !isOpen()) return;
        clearLeaveTimer();

        const panelEl = event.target?.closest?.('.sidebar-flyout-panel');
        if (!panelEl) return;
        const depth = Number(panelEl.dataset?.flyoutDepth || 1);

        // Reaching a deeper panel cancels a pending switch/collapse scheduled by its parent rows.
        if (intentDepth !== null && depth > intentDepth) {
            clearHoverIntent();
        }

        const rowEl = event.target?.closest?.('[role="menuitem"]');
        if (!rowEl || !panelEl.contains?.(rowEl)) return;
        if (hoveredRowByDepth.get(depth) === rowEl) return;
        hoveredRowByDepth.set(depth, rowEl);

        const cursor = readPointer(event);
        const previousPointer = lastPointer;
        if (cursor) lastPointer = cursor;

        const child = stack[depth];
        // A clicked (pinned) branch keeps its panel; hovering sibling rows at this level is ignored.
        if (child?.pinned) {
            clearHoverIntent();
            return;
        }

        const isBranch = rowEl.hasAttribute?.('data-flyout-branch');
        const isOpenBranch = Boolean(isBranch && child && child.groupId === rowEl._flyoutBranchItem?.id);
        if (isOpenBranch || (!isBranch && !child)) {
            clearHoverIntent();
            return;
        }

        const aimingAtChild = Boolean(
            child && cursor && previousPointer
            && isPointInAimTriangle(cursor, previousPointer, child.panelEl?.getBoundingClientRect?.(), child.direction),
        );

        clearHoverIntent();
        intentDepth = depth;
        intentTimer = win.setTimeout(() => {
            intentTimer = null;
            intentDepth = null;
            if (isContextMenuOpen()) return;
            if (hoveredRowByDepth.get(depth) !== rowEl) return;
            if (!stack[depth - 1]?.panelEl?.contains?.(rowEl)) return;
            if (stack[depth]?.pinned) return;
            if (isBranch) {
                handlePanelRowActivation(rowEl, depth, { pin: false });
            } else {
                truncateToDepth(depth);
            }
        }, aimingAtChild ? AIM_GRACE_DELAY_MS : HOVER_INTENT_DELAY_MS);
    };

    const onHostPointerMove = (event) => {
        const cursor = readPointer(event);
        if (cursor) lastPointer = cursor;
    };

    const onSurfacePointerLeave = (event) => {
        if (event.pointerType === 'touch' || !isOpen()) return;
        if (isInsideSurface(event.relatedTarget)) return;
        clearHoverIntent();
        hoveredRowByDepth.clear();
        clearLeaveTimer();
        leaveTimer = win.setTimeout(() => {
            leaveTimer = null;
            if (!isContextMenuOpen()) {
                collapseTransientPanels();
            }
        }, LEAVE_COLLAPSE_DELAY_MS);
    };

    const onSidebarPointerOver = () => {
        clearLeaveTimer();
    };

    const onSidebarClick = (event) => {
        if (!isRailActive()) return;
        const railTrigger = event.target?.closest?.(RAIL_TRIGGER_SELECTOR);
        if (!railTrigger) return;

        event.preventDefault();
        event.stopPropagation();

        if (isOpen() && activeRailTrigger === railTrigger) {
            close({ restoreFocus: true });
            return;
        }

        openForTrigger(railTrigger, { mode: 'click', focusFirst: false });
    };

    const onSidebarKeyDown = (event) => {
        if (!isRailActive()) return;
        const railTrigger = event.target?.closest?.(RAIL_TRIGGER_SELECTOR);
        if (!railTrigger) return;

        if (event.key === 'ArrowRight' || event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            event.stopPropagation();
            openForTrigger(railTrigger, { mode: 'keyboard', focusFirst: true });
        }
    };

    const onHostClick = (event) => {
        const branchEl = event.target?.closest?.('[data-flyout-branch]');
        if (branchEl) {
            event.preventDefault();
            const panelEl = branchEl.closest?.('.sidebar-flyout-panel');
            const depth = Number(panelEl?.dataset?.flyoutDepth || 1);
            handlePanelRowActivation(branchEl, depth, { focusFirst: false, toggle: true });
            return;
        }

        const leafEl = event.target?.closest?.('a.sidebar-flyout__leaf[href]');
        if (leafEl) {
            onLeafNavigate?.(leafEl);
            close({ restoreFocus: false });
        }
    };

    const onHostKeyDown = (event) => {
        if (!isOpen()) return;
        const currentItem = event.target?.closest?.('[role="menuitem"]');
        const panelEl = currentItem?.closest?.('.sidebar-flyout-panel');
        if (!currentItem || !panelEl) return;

        const depth = Number(panelEl.dataset?.flyoutDepth || 1);
        const items = getPanelFocusableItems(panelEl);
        const index = items.indexOf(currentItem);

        if (event.key === 'ArrowDown' && items.length > 0) {
            event.preventDefault();
            items[(index + 1) % items.length]?.focus?.();
            return;
        }
        if (event.key === 'ArrowUp' && items.length > 0) {
            event.preventDefault();
            items[(index - 1 + items.length) % items.length]?.focus?.();
            return;
        }
        if (event.key === 'Home' && items.length > 0) {
            event.preventDefault();
            items[0]?.focus?.();
            return;
        }
        if (event.key === 'End' && items.length > 0) {
            event.preventDefault();
            items[items.length - 1]?.focus?.();
            return;
        }
        if (event.key === 'ArrowRight' || ((event.key === 'Enter' || event.key === ' ') && currentItem.hasAttribute?.('data-flyout-branch'))) {
            if (currentItem.hasAttribute?.('data-flyout-branch')) {
                event.preventDefault();
                handlePanelRowActivation(currentItem, depth, { focusFirst: true });
            }
            return;
        }
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            if (depth > 1) {
                const closingEntry = stack[depth - 1];
                truncateToDepth(depth - 1);
                closingEntry?.triggerEl?.focus?.();
            } else {
                close({ restoreFocus: true });
            }
            return;
        }
        if (event.key === 'Tab') {
            close({ restoreFocus: false });
        }
    };

    const onHostFocusOut = (event) => {
        if (!isOpen() || openMode !== 'keyboard') return;
        const related = event.relatedTarget;
        if (related && (hostEl.contains?.(related) || sidebarEl.contains?.(related))) {
            return;
        }
        const ctxMenu = doc.querySelector?.('[data-workspace-session-menu]');
        if (related && ctxMenu?.contains?.(related)) {
            return;
        }
        if (!related && isContextMenuOpen()) {
            return;
        }
        close({ restoreFocus: false });
    };

    const onDocumentKeyDown = (event) => {
        if (event.defaultPrevented) return;
        if (event.key === 'Escape' && isOpen()) {
            if (isContextMenuOpen()) return;
            event.preventDefault();
            close({ restoreFocus: true });
        }
    };

    const onModalShow = () => {
        if (isOpen()) {
            close({ restoreFocus: false });
        }
    };

    const onExternalDismiss = (event) => {
        if (event?.detail?.keepSidebarFlyout === true) return;
        if (isOpen()) {
            close({ restoreFocus: false });
        }
    };

    // "Click anywhere else" is the only pointer path that closes the flyout. The rail trigger
    // toggles through onSidebarClick; a primary press on any other part of the rail closes it,
    // while a secondary press there is left for the rail context menu.
    const onDocumentPointerDown = (event) => {
        if (!isOpen()) return;
        const target = event.target;
        if (hostEl.contains?.(target)) return;
        const ctxMenu = doc.querySelector?.('[data-workspace-session-menu]');
        if (ctxMenu && ctxMenu.contains?.(target)) return;
        if (sidebarEl.contains?.(target)) {
            if (target?.closest?.(RAIL_TRIGGER_SELECTOR)) return;
            if (typeof event.button === 'number' && event.button !== 0) return;
        }
        close({ restoreFocus: false });
    };

    const onWindowBlur = () => {
        if (!isOpen()) return;
        if (doc.activeElement?.tagName === 'IFRAME') {
            close({ restoreFocus: false });
        }
    };

    const onWindowResize = () => {
        if (isOpen()) {
            close({ restoreFocus: false });
        }
    };

    sidebarEl.addEventListener('click', onSidebarClick, true);
    sidebarEl.addEventListener('keydown', onSidebarKeyDown, true);
    sidebarEl.addEventListener('pointerover', onSidebarPointerOver);
    sidebarEl.addEventListener('pointerleave', onSurfacePointerLeave);

    hostEl.addEventListener('pointerover', onHostPointerOver);
    hostEl.addEventListener('pointermove', onHostPointerMove);
    hostEl.addEventListener('pointerleave', onSurfacePointerLeave);
    hostEl.addEventListener('click', onHostClick);
    hostEl.addEventListener('keydown', onHostKeyDown);
    hostEl.addEventListener('focusout', onHostFocusOut);

    doc.addEventListener('keydown', onDocumentKeyDown);
    doc.addEventListener('pointerdown', onDocumentPointerDown, true);
    doc.addEventListener('adasi:modal-show', onModalShow);
    win.addEventListener('blur', onWindowBlur);
    win.addEventListener('resize', onWindowResize, { passive: true });
    win.addEventListener('ui-sidebar-flyout-dismiss', onExternalDismiss);
    win.addEventListener('adasi:dismiss-overlays', onExternalDismiss);

    return {
        isOpen,
        isOpenForTrigger: (triggerEl) => isOpen() && activeRailTrigger === triggerEl,
        openForTrigger,
        close,
        destroy() {
            close({ restoreFocus: false });
            sidebarEl.removeEventListener('click', onSidebarClick, true);
            sidebarEl.removeEventListener('keydown', onSidebarKeyDown, true);
            sidebarEl.removeEventListener('pointerover', onSidebarPointerOver);
            sidebarEl.removeEventListener('pointerleave', onSurfacePointerLeave);

            hostEl.removeEventListener('pointerover', onHostPointerOver);
            hostEl.removeEventListener('pointermove', onHostPointerMove);
            hostEl.removeEventListener('pointerleave', onSurfacePointerLeave);
            hostEl.removeEventListener('click', onHostClick);
            hostEl.removeEventListener('keydown', onHostKeyDown);
            hostEl.removeEventListener('focusout', onHostFocusOut);

            doc.removeEventListener('keydown', onDocumentKeyDown);
            doc.removeEventListener('pointerdown', onDocumentPointerDown, true);
            doc.removeEventListener('adasi:modal-show', onModalShow);
            win.removeEventListener('blur', onWindowBlur);
            win.removeEventListener('resize', onWindowResize);
            win.removeEventListener('ui-sidebar-flyout-dismiss', onExternalDismiss);
            win.removeEventListener('adasi:dismiss-overlays', onExternalDismiss);
        },
    };
};
