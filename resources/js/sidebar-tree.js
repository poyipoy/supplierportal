import {
    createSidebarTreeState,
    parsePersistedState,
    splitHighlightSegments,
} from './sidebar-tree-core.js';
import { bindSidebarRailFlyout } from './sidebar-flyout.js';

const REDUCED_MOTION_QUERY = '(prefers-reduced-motion: reduce)';
// Covers --ui-sidebar-motion-unfold-delay (140ms) + --ui-sidebar-motion-unfold-duration (220ms) with slack.
const RAIL_UNFOLD_SETTLE_MS = 450;

const getAncestorGroupIds = (el, navEl) => {
    const chain = [];
    let cur = el?.parentElement;
    while (cur && cur !== navEl) {
        if (cur.hasAttribute?.('data-sidebar-group')) {
            chain.unshift(cur.getAttribute('data-sidebar-group'));
        }
        cur = cur.parentElement;
    }
    return chain;
};

const getDirectChild = (parent, selector) => (
    Array.from(parent?.children || []).find((child) => child.matches?.(selector)) || null
);

/**
 * Bind hierarchical tree behavior, scoped persistence, search highlight/restore,
 * live collapsed badge rollup, keyboard navigation, and collapsed 64px rail flyout.
 */
export const bindSidebarTree = ({
    sidebarEl,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    isRailActive = () => false,
    onSearchStateChange = null,
} = {}) => {
    const navEl = sidebarEl?.querySelector?.('.sidebar-menu');
    if (!sidebarEl || !navEl || !doc || !win) {
        return {
            filter: () => ({ matchCount: null, statusText: '' }),
            clearSearch: () => ({ matchCount: null, statusText: '' }),
            revealTarget: () => {},
            syncActiveState: () => {},
            syncBadgeRollups: () => {},
            syncRailPresentation: () => {},
            closeFlyout: () => {},
            isFlyoutOpen: () => false,
            destroy: () => {},
        };
    }

    const accountId = sidebarEl.dataset?.sidebarAccount || 'guest';
    const role = sidebarEl.dataset?.sidebarRole || 'guest';
    const scope = sidebarEl.dataset?.sidebarScope || 'default';
    const storageKey = `adasi.sidebar.tree.${accountId}:${role}:${scope}`;
    const readPendingTemplate = () => sidebarEl.dataset?.sidebarPendingTemplate || ':label (:count pending)';

    const groupEls = Array.from(navEl.querySelectorAll('[data-sidebar-group]'));
    const groupElById = new Map();
    const groupsMeta = [];
    const initialExpandedIds = [];

    for (const groupEl of groupEls) {
        const id = groupEl.getAttribute('data-sidebar-group');
        const level = Number(groupEl.getAttribute('data-sidebar-level') || 1);
        const parentGroupEl = groupEl.parentElement?.closest?.('[data-sidebar-group]');
        const parentId = parentGroupEl ? parentGroupEl.getAttribute('data-sidebar-group') : null;
        const triggerEl = getDirectChild(groupEl, '[data-sidebar-group-trigger]');

        groupElById.set(id, groupEl);
        groupsMeta.push({ id, level, parentId });

        if (triggerEl?.getAttribute('aria-expanded') === 'true') {
            initialExpandedIds.push(id);
        }
    }

    const validGroupIds = new Set(groupsMeta.map((g) => g.id));
    let persisted = null;
    try {
        persisted = parsePersistedState(win.localStorage?.getItem(storageKey), validGroupIds);
    } catch {
        persisted = null;
    }

    const state = createSidebarTreeState({
        groups: groupsMeta,
        initialExpandedIds,
        persistedState: persisted,
    });

    const persistState = () => {
        try {
            win.localStorage?.setItem(storageKey, state.serializeState());
        } catch {
            // Restricted browser storage falls back to in-memory tree state.
        }
    };

    const panelTimers = new Map();
    const prefersReducedMotion = () => Boolean(win.matchMedia?.(REDUCED_MOTION_QUERY)?.matches);
    let flyoutController = null;
    let badgeObserver = null;
    let syncingBadges = false;
    // Preserve clean original text for every searchable label so <mark> highlights never corrupt text.
    let labelOriginals = new WeakMap();

    const readGroupLabel = (groupEl) => {
        if (!groupEl) return '';
        const triggerEl = getDirectChild(groupEl, '[data-sidebar-group-trigger]');
        const labelEl = triggerEl?.querySelector?.('.sidebar-tree__label');
        if (labelEl) {
            if (labelOriginals.has(labelEl)) {
                return labelOriginals.get(labelEl);
            }
            const liveText = (labelEl.textContent || '').trim();
            if (liveText) return liveText;
        }
        return (triggerEl?.dataset?.sidebarBaseLabel || groupEl.getAttribute('data-sidebar-group-label') || '').trim();
    };

    const observeBadges = () => {
        if (!badgeObserver) return;
        badgeObserver.observe(navEl, {
            subtree: true,
            childList: true,
            characterData: true,
            attributes: true,
            attributeFilter: ['class', 'hidden'],
        });
    };

    const applyGroupDomState = (groupId, { animate = false } = {}) => {
        const groupEl = groupElById.get(groupId);
        if (!groupEl) return;

        const triggerEl = getDirectChild(groupEl, '[data-sidebar-group-trigger]');
        const panelEl = getDirectChild(groupEl, '[data-sidebar-group-panel]');
        const expanded = state.isExpanded(groupId);
        const isL1RailTrigger = isRailActive() && groupEl.getAttribute('data-sidebar-level') === '1';

        if (triggerEl) {
            const ariaExpanded = isL1RailTrigger
                ? Boolean(flyoutController?.isOpenForTrigger?.(triggerEl))
                : expanded;
            triggerEl.setAttribute('aria-expanded', ariaExpanded ? 'true' : 'false');
            // Rail trigger opens a role="menu" flyout; the expanded tree is plain disclosure navigation.
            if (isL1RailTrigger) {
                triggerEl.setAttribute('aria-haspopup', 'menu');
            } else {
                triggerEl.removeAttribute('aria-haspopup');
            }
        }

        if (!panelEl) return;

        if (panelTimers.has(groupId)) {
            win.clearTimeout(panelTimers.get(groupId));
            panelTimers.delete(groupId);
        }

        if (expanded) {
            panelEl.hidden = false;
            panelEl.removeAttribute('inert');
            if (animate && !prefersReducedMotion() && typeof win.requestAnimationFrame === 'function') {
                panelEl.dataset.expanded = 'false';
                win.requestAnimationFrame(() => {
                    if (state.isExpanded(groupId)) {
                        panelEl.dataset.expanded = 'true';
                    }
                });
            } else {
                panelEl.dataset.expanded = 'true';
            }
        } else {
            panelEl.dataset.expanded = 'false';
            panelEl.setAttribute('inert', '');
            if (animate && !prefersReducedMotion()) {
                const timer = win.setTimeout(() => {
                    panelTimers.delete(groupId);
                    if (!state.isExpanded(groupId)) {
                        panelEl.hidden = true;
                    }
                }, 170);
                panelTimers.set(groupId, timer);
            } else {
                panelEl.hidden = true;
            }
        }
    };

    const syncAllGroupsDom = ({ animate = false } = {}) => {
        for (const meta of groupsMeta) {
            applyGroupDomState(meta.id, { animate });
        }
        syncBadgeRollups();
    };

    // Leaving the rail delays the unfold of open branches until the width has grown (CSS reads this marker).
    // It is dropped afterwards so ordinary branch toggles keep their immediate 160ms transition.
    let lastRailActive = Boolean(isRailActive());
    let railTransitionTimer = null;
    const markRailTransition = () => {
        const railActive = Boolean(isRailActive());
        if (railActive === lastRailActive) return;
        lastRailActive = railActive;

        if (railTransitionTimer !== null) {
            win.clearTimeout(railTransitionTimer);
            railTransitionTimer = null;
        }
        if (railActive || prefersReducedMotion() || !navEl.dataset) {
            if (navEl.dataset) delete navEl.dataset.sidebarRailTransition;
            return;
        }

        navEl.dataset.sidebarRailTransition = 'expanding';
        railTransitionTimer = win.setTimeout(() => {
            railTransitionTimer = null;
            if (navEl.dataset) delete navEl.dataset.sidebarRailTransition;
        }, RAIL_UNFOLD_SETTLE_MS);
    };

    const syncRailPresentation = () => {
        markRailTransition();
        syncAllGroupsDom({ animate: false });
    };

    const syncActiveState = (activeEl = null) => {
        const domActiveLinks = Array.from(navEl.querySelectorAll('a.sidebar-link.active, a.sidebar-link[aria-current="page"]'));
        const activeLinks = activeEl instanceof HTMLElement
            ? [activeEl, ...domActiveLinks.filter((el) => el !== activeEl)]
            : domActiveLinks;

        const allActiveAncestors = new Set();
        for (const link of activeLinks) {
            for (const id of getAncestorGroupIds(link, navEl)) {
                allActiveAncestors.add(id);
            }
        }

        for (const [id, groupEl] of groupElById.entries()) {
            const triggerEl = getDirectChild(groupEl, '[data-sidebar-group-trigger]');
            triggerEl?.classList.toggle('has-active-child', allActiveAncestors.has(id));
        }

        if (activeLinks.length > 0 && !state.isSearching()) {
            const primaryActive = activeLinks.find((link) => !link.hasAttribute('data-quick-access')) || activeLinks[0];
            const primaryAncestors = getAncestorGroupIds(primaryActive, navEl);
            if (primaryAncestors.length > 0) {
                const changed = primaryAncestors.some((id) => !state.isExpanded(id));
                if (changed) {
                    state.revealGroupChain(primaryAncestors);
                    syncAllGroupsDom({ animate: false });
                    persistState();
                }
            }
        }
    };

    const syncBadgeRollups = () => {
        if (syncingBadges) return;
        syncingBadges = true;
        const pendingTemplate = readPendingTemplate();
        let observerPaused = false;
        const pauseObserver = () => {
            if (!observerPaused && badgeObserver) {
                badgeObserver.disconnect();
                observerPaused = true;
            }
        };

        try {
            for (const meta of groupsMeta) {
                if (meta.level !== 1) continue;
                const groupEl = groupElById.get(meta.id);
                const triggerEl = getDirectChild(groupEl, '[data-sidebar-group-trigger]');
                const parentBadge = triggerEl?.querySelector?.('[data-sidebar-group-badge]');
                if (!groupEl || !triggerEl || !parentBadge) continue;

                const panelEl = getDirectChild(groupEl, '[data-sidebar-group-panel]');
                const childBadges = Array.from(
                    panelEl?.querySelectorAll?.('.sidebar-link-trailing .chat-badge, [data-supplier-audit-badge]') || [],
                );

                let total = 0;
                let hasErrorTone = false;
                for (const badge of childBadges) {
                    if (badge.classList.contains('tw:hidden') || badge.hidden) continue;
                    const val = Number.parseInt(String(badge.textContent || '0').trim(), 10);
                    if (Number.isFinite(val) && val > 0) {
                        total += val;
                        if (badge.classList.contains('tw:bg-error')) {
                            hasErrorTone = true;
                        }
                    }
                }

                const showOnParent = total > 0 && (!state.isExpanded(meta.id) || isRailActive());
                const nextText = String(total);
                const nextHidden = !showOnParent;
                const nextPrimary = !hasErrorTone && total > 0;
                const baseLabel = readGroupLabel(groupEl);
                const nextAriaLabel = baseLabel
                    ? (total > 0
                        ? pendingTemplate.replace(':label', baseLabel).replace(':count', nextText)
                        : baseLabel)
                    : null;

                const badgeDirty = parentBadge.textContent !== nextText
                    || parentBadge.classList.contains('tw:hidden') !== nextHidden
                    || parentBadge.classList.contains('tw:bg-error') !== hasErrorTone
                    || parentBadge.classList.contains('tw:text-error-foreground') !== hasErrorTone
                    || parentBadge.classList.contains('tw:bg-primary') !== nextPrimary
                    || parentBadge.classList.contains('tw:text-primary-foreground') !== nextPrimary;
                const ariaDirty = Boolean(nextAriaLabel && triggerEl.getAttribute('aria-label') !== nextAriaLabel);

                if (badgeDirty || ariaDirty) {
                    pauseObserver();
                    if (badgeDirty) {
                        parentBadge.textContent = nextText;
                        parentBadge.classList.toggle('tw:hidden', nextHidden);
                        parentBadge.classList.toggle('tw:bg-error', hasErrorTone);
                        parentBadge.classList.toggle('tw:text-error-foreground', hasErrorTone);
                        parentBadge.classList.toggle('tw:bg-primary', nextPrimary);
                        parentBadge.classList.toggle('tw:text-primary-foreground', nextPrimary);
                    }
                    if (ariaDirty) {
                        triggerEl.setAttribute('aria-label', nextAriaLabel);
                    }
                }
            }
        } finally {
            if (observerPaused && badgeObserver) {
                badgeObserver.takeRecords?.();
                observeBadges();
            }
            syncingBadges = false;
        }
    };

    const renderLabelWithHighlight = (labelEl, query) => {
        if (!labelEl) return;
        if (!labelOriginals.has(labelEl)) {
            labelOriginals.set(labelEl, (labelEl.textContent || '').trim());
        }
        const originalText = labelOriginals.get(labelEl);
        const segments = splitHighlightSegments(originalText, query);

        if (segments.length === 1 && !segments[0].match) {
            if (labelEl.querySelector?.('mark.sidebar-search-mark')) {
                labelEl.textContent = originalText;
            }
            return;
        }

        const fragment = doc.createDocumentFragment();
        for (const segment of segments) {
            if (segment.match) {
                const mark = doc.createElement('mark');
                mark.className = 'sidebar-search-mark';
                mark.textContent = segment.text;
                fragment.appendChild(mark);
            } else if (segment.text) {
                fragment.appendChild(doc.createTextNode(segment.text));
            }
        }
        labelEl.replaceChildren(fragment);
    };

    const filter = (rawQuery) => {
        const q = String(rawQuery || '').trim();
        const lowerQ = q.toLowerCase();
        const allLeafItems = Array.from(navEl.querySelectorAll('a.sidebar-link, span.sidebar-link--disabled'));
        const flatHeadings = Array.from(navEl.querySelectorAll('[data-sidebar-flat-heading]'));

        if (!lowerQ) {
            state.clearSearch();
            for (const item of allLeafItems) {
                const li = item.closest('li.sidebar-tree__item');
                if (li) li.hidden = false;
                item.hidden = false;
                renderLabelWithHighlight(item.querySelector('.sidebar-link-label'), '');
            }
            for (const groupEl of groupEls) {
                groupEl.hidden = false;
                const triggerLabel = getDirectChild(groupEl, '[data-sidebar-group-trigger]')?.querySelector('.sidebar-tree__label');
                renderLabelWithHighlight(triggerLabel, '');
            }
            for (const heading of flatHeadings) {
                heading.hidden = false;
            }
            syncAllGroupsDom({ animate: false });
            const result = { matchCount: null, statusText: '' };
            onSearchStateChange?.(result);
            return result;
        }

        const matchingGroupIds = new Set();
        let matchCount = 0;

        for (const item of allLeafItems) {
            const labelEl = item.querySelector('.sidebar-link-label');
            if (labelEl && !labelOriginals.has(labelEl)) {
                labelOriginals.set(labelEl, (labelEl.textContent || '').trim());
            }
            const leafText = (labelOriginals.get(labelEl) || item.getAttribute('aria-label') || item.textContent || '').trim();
            const ancestors = getAncestorGroupIds(item, navEl);
            const ancestorLabels = ancestors.map((id) => (
                readGroupLabel(groupElById.get(id)).toLowerCase()
            ));

            const matchesLeaf = leafText.toLowerCase().includes(lowerQ);
            const matchesAncestor = ancestorLabels.some((lbl) => lbl.includes(lowerQ));
            const matches = matchesLeaf || matchesAncestor;

            const li = item.closest('li.sidebar-tree__item');
            if (li) li.hidden = !matches;
            item.hidden = !matches;
            renderLabelWithHighlight(labelEl, matchesLeaf ? q : '');

            if (matches) {
                matchCount += 1;
                for (const id of ancestors) {
                    matchingGroupIds.add(id);
                }
            }
        }

        for (const [id, groupEl] of groupElById.entries()) {
            const hasMatch = matchingGroupIds.has(id);
            groupEl.hidden = !hasMatch;
            const triggerLabel = getDirectChild(groupEl, '[data-sidebar-group-trigger]')?.querySelector('.sidebar-tree__label');
            renderLabelWithHighlight(triggerLabel, hasMatch ? q : '');
        }

        for (const heading of flatHeadings) {
            heading.hidden = matchCount === 0;
        }

        state.beginSearch(q, [...matchingGroupIds]);
        syncAllGroupsDom({ animate: false });

        const liveEl = navEl.querySelector('[data-sidebar-search-live]');
        const statusText = matchCount === 0
            ? (liveEl?.dataset.emptyText || '')
            : (liveEl?.dataset.resultsTemplate || ':count').replace(':count', String(matchCount));
        const result = { matchCount, statusText };
        onSearchStateChange?.(result);
        return result;
    };

    const clearSearch = () => filter('');

    const revealTarget = (targetEl) => {
        if (!(targetEl instanceof Element)) return;
        const ancestors = getAncestorGroupIds(targetEl, navEl);
        if (ancestors.length > 0) {
            state.revealGroupChain(ancestors);
            syncAllGroupsDom({ animate: false });
            persistState();
        }
    };

    const getVisibleInteractiveNodes = () => (
        Array.from(navEl.querySelectorAll('button.sidebar-tree__trigger, a.sidebar-link[href], span.sidebar-link--disabled'))
            .filter((node) => {
                if (node.hidden) return false;
                if (node.closest('[hidden], [inert]')) return false;
                return true;
            })
    );

    const onNavClick = (event) => {
        if (isRailActive()) return;
        const triggerEl = event.target?.closest?.('[data-sidebar-group-trigger]');
        if (!triggerEl || !navEl.contains(triggerEl)) return;

        const groupId = triggerEl.getAttribute('data-sidebar-group-trigger');
        if (!groupId) return;

        event.preventDefault();
        state.toggleGroup(groupId);
        syncAllGroupsDom({ animate: true });
        if (!state.isSearching()) {
            persistState();
        }
    };

    const onNavKeyDown = (event) => {
        if (isRailActive()) return;
        const active = event.target?.closest?.('button.sidebar-tree__trigger, a.sidebar-link[href], span.sidebar-link--disabled');
        if (!active || !navEl.contains(active)) return;

        const visible = getVisibleInteractiveNodes();
        const index = visible.indexOf(active);
        if (index === -1) return;

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            visible[Math.min(visible.length - 1, index + 1)]?.focus?.();
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            visible[Math.max(0, index - 1)]?.focus?.();
            return;
        }
        if (event.key === 'Home') {
            event.preventDefault();
            visible[0]?.focus?.();
            return;
        }
        if (event.key === 'End') {
            event.preventDefault();
            visible[visible.length - 1]?.focus?.();
            return;
        }

        if (event.key === 'ArrowRight' && active.hasAttribute('data-sidebar-group-trigger')) {
            event.preventDefault();
            const groupId = active.getAttribute('data-sidebar-group-trigger');
            if (!state.isExpanded(groupId)) {
                state.setGroupExpanded(groupId, true);
                syncAllGroupsDom({ animate: true });
                if (!state.isSearching()) persistState();
            } else {
                const panel = getDirectChild(groupElById.get(groupId), '[data-sidebar-group-panel]');
                const firstChild = panel?.querySelector?.('button.sidebar-tree__trigger, a.sidebar-link[href], span.sidebar-link--disabled');
                firstChild?.focus?.();
            }
            return;
        }

        if (event.key === 'ArrowLeft') {
            if (active.hasAttribute('data-sidebar-group-trigger')) {
                const groupId = active.getAttribute('data-sidebar-group-trigger');
                if (state.isExpanded(groupId)) {
                    event.preventDefault();
                    state.setGroupExpanded(groupId, false);
                    syncAllGroupsDom({ animate: true });
                    if (!state.isSearching()) persistState();
                    return;
                }
            }
            const parentGroup = active.closest('[data-sidebar-group]')?.parentElement?.closest?.('[data-sidebar-group]');
            const parentTrigger = parentGroup ? getDirectChild(parentGroup, '[data-sidebar-group-trigger]') : null;
            if (parentTrigger) {
                event.preventDefault();
                parentTrigger.focus();
            }
        }
    };

    const searchInput = sidebarEl.querySelector('#sidebarMenuSearch');
    const onSearchKeyDown = (event) => {
        if (event.key === 'ArrowDown') {
            const firstVisible = Array.from(navEl.querySelectorAll('a.sidebar-link[href]'))
                .find((link) => !link.hidden && !link.closest('[hidden], [inert]'))
                || getVisibleInteractiveNodes()[0];
            if (firstVisible) {
                event.preventDefault();
                firstVisible.focus();
            }
        }
    };

    const onSyncActiveEvent = (event) => {
        syncActiveState(event?.detail?.activeEl || null);
    };

    const onLocaleChanged = () => {
        flyoutController?.close?.({ restoreFocus: false });
        labelOriginals = new WeakMap();
        if (state.isSearching()) {
            filter(searchInput?.value || '');
        } else {
            syncBadgeRollups();
        }
    };

    const flyoutHostEl = sidebarEl.querySelector('[data-sidebar-flyout-host]');
    flyoutController = bindSidebarRailFlyout({
        sidebarEl,
        hostEl: flyoutHostEl,
        doc,
        win,
        isRailActive,
    });

    if (typeof MutationObserver !== 'undefined') {
        badgeObserver = new MutationObserver(() => syncBadgeRollups());
        observeBadges();
    }

    navEl.addEventListener('click', onNavClick);
    navEl.addEventListener('keydown', onNavKeyDown);
    searchInput?.addEventListener('keydown', onSearchKeyDown);
    win.addEventListener('ui-sidebar-sync-active', onSyncActiveEvent);
    win.addEventListener('adasi:locale-changed', onLocaleChanged);

    // Initial DOM hydration without flash.
    syncAllGroupsDom({ animate: false });
    syncActiveState();

    return {
        filter,
        clearSearch,
        revealTarget,
        syncActiveState,
        syncBadgeRollups,
        syncRailPresentation,
        closeFlyout: (opts) => flyoutController.close(opts),
        isFlyoutOpen: () => flyoutController.isOpen(),
        destroy() {
            for (const timer of panelTimers.values()) {
                win.clearTimeout(timer);
            }
            panelTimers.clear();
            if (railTransitionTimer !== null) {
                win.clearTimeout(railTransitionTimer);
                railTransitionTimer = null;
            }
            if (navEl.dataset) delete navEl.dataset.sidebarRailTransition;
            badgeObserver?.disconnect?.();
            flyoutController.destroy();
            navEl.removeEventListener('click', onNavClick);
            navEl.removeEventListener('keydown', onNavKeyDown);
            searchInput?.removeEventListener('keydown', onSearchKeyDown);
            win.removeEventListener('ui-sidebar-sync-active', onSyncActiveEvent);
            win.removeEventListener('adasi:locale-changed', onLocaleChanged);
        },
    };
};
