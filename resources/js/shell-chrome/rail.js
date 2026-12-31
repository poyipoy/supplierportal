/**
 * Right Side Utility Rail (#shellRightRail) and Mobile Tools trigger controller.
 * - Native `focusgroup="toolbar wrap block"` with roving-tabindex fallback when unsupported
 * - Account-scoped collapse persistence (`localStorage['adasi.right_rail.' + accountId]`)
 * - Reactive Context Inspector state synced from Workspace Shell frames & non-shell pages
 * - Strict mutual exclusion across #shellUtilityDrawer, #adasi-smart-panel, and #chatDrawer
 */
import { isSameOriginHttpUrl } from '../origin-validator.js';

export function rightRailStorageKey(accountId) {
    const clean = String(accountId ?? '').trim();
    return clean ? `adasi.right_rail.${clean}` : 'adasi.right_rail';
}

export function readRightRailCollapsed(accountId, storage = globalThis.window?.localStorage) {
    try {
        return storage?.getItem(rightRailStorageKey(accountId)) === 'collapsed';
    } catch {
        return false;
    }
}

export function writeRightRailCollapsed(accountId, collapsed, storage = globalThis.window?.localStorage) {
    try {
        storage?.setItem(rightRailStorageKey(accountId), collapsed ? 'collapsed' : 'expanded');
    } catch {
        // Ignore storage errors in private / restricted contexts.
    }
}

/**
 * Progressive enhancement: install roving tabindex for vertical toolbar keyboard
 * navigation only when the browser does not natively implement HTML `focusgroup`.
 */
export function bindVerticalToolbarFallback(toolbarEl, { supportsFocusgroup } = {}) {
    if (!toolbarEl) return () => {};

    const hasNativeFocusgroup = typeof supportsFocusgroup === 'boolean'
        ? supportsFocusgroup
        : (typeof globalThis.HTMLElement === 'function' && 'focusGroup' in globalThis.HTMLElement.prototype);

    if (hasNativeFocusgroup) {
        return () => {};
    }

    const getButtons = () => Array.from(toolbarEl.querySelectorAll('button[data-shell-tool]'))
        .filter((btn) => !btn.disabled && !btn.hidden);

    const syncTabStops = (focusedBtn = null) => {
        const buttons = getButtons();
        if (!buttons.length) return;
        const active = focusedBtn && buttons.includes(focusedBtn) ? focusedBtn : buttons[0];
        buttons.forEach((btn) => {
            btn.setAttribute('tabindex', btn === active ? '0' : '-1');
        });
    };

    syncTabStops();

    const onKeyDown = (event) => {
        const buttons = getButtons();
        if (!buttons.length) return;
        const current = event.target?.closest?.('button[data-shell-tool]');
        const idx = buttons.indexOf(current);
        if (idx === -1) return;

        let nextIdx = null;
        if (event.key === 'ArrowDown') nextIdx = (idx + 1) % buttons.length;
        else if (event.key === 'ArrowUp') nextIdx = (idx - 1 + buttons.length) % buttons.length;
        else if (event.key === 'Home') nextIdx = 0;
        else if (event.key === 'End') nextIdx = buttons.length - 1;

        if (nextIdx === null) return;
        event.preventDefault();
        const target = buttons[nextIdx];
        syncTabStops(target);
        target.focus();
    };

    const onFocusIn = (event) => {
        const btn = event.target?.closest?.('button[data-shell-tool]');
        if (btn) syncTabStops(btn);
    };

    toolbarEl.addEventListener('keydown', onKeyDown);
    toolbarEl.addEventListener('focusin', onFocusIn);

    return () => {
        toolbarEl.removeEventListener('keydown', onKeyDown);
        toolbarEl.removeEventListener('focusin', onFocusIn);
    };
}

export function resolveActiveContextFromDocument(documentRef = globalThis.document, origin = globalThis.window?.location?.origin || 'http://localhost', gridOverride = null) {
    const readMeta = (name) => documentRef.querySelector?.(`meta[name="${name}"]`)?.getAttribute('content')?.trim() || '';
    const sessionCode = readMeta('adasi-session-code');
    const sessionRoute = readMeta('adasi-session-route');
    const sessionLabel = readMeta('adasi-session-label') || documentRef.title || '';
    const moduleKey = readMeta('adasi-session-module');

    let smartPanelUrl = null;
    let smartPanelLabel = '';
    let source = 'none';

    if (gridOverride?.smartPanelUrl && isSameOriginHttpUrl(gridOverride.smartPanelUrl, origin)) {
        smartPanelUrl = new URL(gridOverride.smartPanelUrl, origin).toString();
        smartPanelLabel = String(gridOverride.label || '').trim();
        source = 'grid';
    }

    if (!smartPanelUrl) {
        const trigger = documentRef.querySelector?.('[data-smart-panel-trigger][data-smart-panel-url]');
        const rawUrl = trigger?.dataset?.smartPanelUrl?.trim() || '';
        if (rawUrl && isSameOriginHttpUrl(rawUrl, origin)) {
            smartPanelUrl = new URL(rawUrl, origin).toString();
            smartPanelLabel = (
                trigger.getAttribute('aria-label')
                || trigger.getAttribute('title')
                || trigger.textContent
                || ''
            ).trim();
            source = 'page';
        }
    }

    return {
        sessionCode,
        sessionRoute,
        sessionLabel,
        moduleKey,
        smartPanelUrl,
        smartPanelLabel,
        source,
        dirty: Boolean(documentRef.defaultView?.AdasiUnsaved?.isDirty?.()),
    };
}

export function createRightRail({
    railEl,
    toggleBtnEl = null,
    mobileTriggerEl = null,
    drawer,
    config,
    copy,
    onOpenTool,
    onContextChange,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    const toolbarEl = railEl?.querySelector('[data-shell-rail-toolbar]') || null;
    const collapseBtn = toggleBtnEl
        || mobileTriggerEl
        || documentRef.querySelector?.('[data-shell-rail-collapse]')
        || railEl?.querySelector('[data-shell-rail-collapse]')
        || null;
    const contextBtn = railEl?.querySelector('[data-shell-tool="context"]') || null;
    const contextDotEl = railEl?.querySelector('[data-shell-context-dot]') || null;
    const jobsBadgeEl = railEl?.querySelector('[data-shell-jobs-badge]') || null;
    const topbarBadgeEl = collapseBtn?.querySelector?.('[data-shell-mobile-badge]') || null;

    const accountId = config?.accountId ?? '';
    const isWorkspaceShell = documentRef.documentElement?.dataset?.workspaceShell === 'true';
    const desktopQuery = typeof windowRef.matchMedia === 'function'
        ? windowRef.matchMedia('(min-width: 992px)')
        : null;
    const isDesktopViewport = () => (desktopQuery ? Boolean(desktopQuery.matches) : true);

    let collapsed = readRightRailCollapsed(accountId, windowRef.localStorage);
    let activeTool = null;
    let activeJobsCount = 0;
    let gridOverride = null;
    let currentContext = {
        sessionCode: config?.session?.code || '',
        sessionRoute: config?.session?.route || '',
        sessionLabel: config?.session?.label || '',
        moduleKey: config?.session?.moduleKey || '',
        smartPanelUrl: null,
        smartPanelLabel: '',
        source: 'none',
        dirty: false,
    };

    const cleanupToolbar = bindVerticalToolbarFallback(toolbarEl);

    function syncTopbarToggleA11y() {
        if (!collapseBtn) return;
        const desktop = isDesktopViewport();
        if (desktop) {
            const label = collapsed
                ? (copy?.rail?.expand || 'Expand right toolbar')
                : (copy?.rail?.collapse || 'Collapse right toolbar');
            collapseBtn.setAttribute('aria-controls', 'shellRightRail');
            collapseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            collapseBtn.setAttribute('aria-label', label);
            collapseBtn.setAttribute('data-ui-tooltip', label);
            collapseBtn.removeAttribute?.('aria-haspopup');
        } else {
            const label = copy?.rail?.mobile_trigger || 'Workspace tools';
            collapseBtn.setAttribute('aria-controls', 'shellUtilityDrawer');
            collapseBtn.setAttribute('aria-haspopup', 'dialog');
            collapseBtn.setAttribute('aria-expanded', activeTool === 'mobile-tools' ? 'true' : 'false');
            collapseBtn.setAttribute('aria-label', label);
            collapseBtn.setAttribute('data-ui-tooltip', label);
        }
    }

    function applyCollapsed(nextCollapsed, { persist = false } = {}) {
        collapsed = Boolean(nextCollapsed);
        documentRef.documentElement.dataset.rightRailCollapsed = collapsed ? 'true' : 'false';
        if (railEl) {
            railEl.setAttribute('aria-hidden', collapsed ? 'true' : 'false');
        }
        if (persist) {
            writeRightRailCollapsed(accountId, collapsed, windowRef.localStorage);
        }
        if (collapsed && isDesktopViewport()) {
            drawer.close({ restoreFocus: false });
            windowRef.AdasiSmartPanel?.close?.({ restoreFocus: false });
            windowRef.closeChatDrawer?.();
        }
        syncTopbarToggleA11y();
        syncBadges();
    }

    function syncPressedStates(toolName = null) {
        activeTool = toolName;
        railEl?.querySelectorAll('button[data-shell-tool]').forEach((btn) => {
            const pressed = Boolean(toolName && btn.dataset.shellTool === toolName);
            btn.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        });
        syncTopbarToggleA11y();
    }

    function updateContextIndicator() {
        const hasContext = Boolean(currentContext?.smartPanelUrl);
        if (contextBtn) {
            contextBtn.dataset.shellContextState = hasContext ? 'ready' : 'none';
            const label = hasContext
                ? (copy?.rail?.tools?.context_ready || 'Context Inspector (document ready)')
                : (copy?.rail?.tools?.context_none || 'Context Inspector (no document selected)');
            contextBtn.setAttribute('aria-label', label);
            contextBtn.setAttribute('data-ui-tooltip', label);
        }
        if (contextDotEl) {
            contextDotEl.hidden = !hasContext;
        }
    }

    function updateContext(nextCtx) {
        if (!nextCtx || typeof nextCtx !== 'object') return;
        const origin = windowRef.location?.origin || 'http://localhost';
        const safeUrl = nextCtx.smartPanelUrl && isSameOriginHttpUrl(nextCtx.smartPanelUrl, origin)
            ? new URL(nextCtx.smartPanelUrl, origin).toString()
            : null;

        currentContext = {
            sessionCode: nextCtx.sessionCode || config?.session?.code || '',
            sessionRoute: nextCtx.sessionRoute ?? currentContext.sessionRoute,
            sessionLabel: nextCtx.sessionLabel || config?.session?.label || '',
            moduleKey: nextCtx.moduleKey || config?.session?.moduleKey || '',
            smartPanelUrl: safeUrl,
            smartPanelLabel: String(nextCtx.smartPanelLabel || '').trim(),
            source: safeUrl ? (nextCtx.source || 'page') : 'none',
            dirty: Boolean(nextCtx.dirty),
        };
        updateContextIndicator();
        onContextChange?.(currentContext);
    }

    function readChatUnreadCount() {
        const badge = railEl?.querySelector('[data-shell-tool="chat"] .chat-badge')
            || documentRef.querySelector('#chatDrawer .chat-badge');
        const raw = Number.parseInt(badge?.textContent?.trim() || '0', 10);
        return Number.isFinite(raw) && raw > 0 && !badge?.classList?.contains('tw:hidden') ? raw : 0;
    }

    function syncBadges() {
        if (jobsBadgeEl) {
            jobsBadgeEl.textContent = String(activeJobsCount);
            jobsBadgeEl.classList.toggle('tw:hidden', activeJobsCount <= 0);
        }
        if (topbarBadgeEl) {
            const combined = activeJobsCount + readChatUnreadCount();
            const showOnTopbar = (!isDesktopViewport() || collapsed) && combined > 0;
            topbarBadgeEl.textContent = combined > 99 ? '99+' : String(combined);
            topbarBadgeEl.classList.toggle('tw:hidden', !showOnTopbar);
        }
    }

    function setActiveJobsCount(count) {
        activeJobsCount = Math.max(0, Number(count) || 0);
        syncBadges();
    }

    function openContextInspector(triggerEl = null) {
        if (currentContext?.smartPanelUrl && typeof windowRef.AdasiSmartPanel?.open === 'function') {
            drawer.close({ restoreFocus: false });
            windowRef.closeChatDrawer?.();
            windowRef.AdasiSmartPanel.open(currentContext.smartPanelUrl, triggerEl || contextBtn);
            return;
        }
        const emptyCopy = copy?.drawer?.context_empty || {};
        drawer.open({
            tool: 'context',
            title: emptyCopy.title || 'Context Inspector',
            subtitle: emptyCopy.subtitle || '',
            triggerEl: triggerEl || contextBtn,
        });
        drawer.setBody(drawer.buildEmpty({
            icon: 'network',
            title: emptyCopy.heading || 'No active document selected',
            body: emptyCopy.body || '',
        }));
    }

    function openMobileToolsSheet(triggerEl = null) {
        const railCopy = copy?.rail || {};
        const caps = config?.capabilities || {};
        const chatUnread = readChatUnreadCount();

        drawer.open({
            tool: 'mobile-tools',
            title: railCopy.mobile_title || 'Workspace Tools',
            subtitle: railCopy.mobile_subtitle || '',
            triggerEl: triggerEl || collapseBtn,
        });

        const list = documentRef.createElement('ul');
        list.className = 'shell-mobile-tools-list';

        const entries = [
            {
                id: 'context',
                icon: 'network',
                label: currentContext?.smartPanelUrl
                    ? (railCopy.tools?.context_ready || 'Context Inspector')
                    : (railCopy.tools?.context || 'Context Inspector'),
                badge: 0,
                show: true,
            },
            {
                id: 'chat',
                icon: 'message-circle-more',
                label: railCopy.tools?.chat || 'Negotiation Chat',
                badge: chatUnread,
                show: Boolean(caps.chat),
            },
            {
                id: 'shortcuts',
                icon: 'bookmark',
                label: railCopy.tools?.shortcuts || 'Quick Shortcuts',
                badge: 0,
                show: true,
            },
            {
                id: 'jobs',
                icon: 'download',
                label: railCopy.tools?.jobs || 'Background Jobs & Downloads',
                badge: activeJobsCount,
                show: Boolean(caps.jobs),
            },
            {
                id: 'announcements',
                icon: 'megaphone',
                label: railCopy.tools?.announcements || 'ADASI Announcements',
                badge: 0,
                show: Boolean(caps.announcements),
            },
            {
                id: 'help',
                icon: 'circle-help',
                label: railCopy.tools?.help || 'Session Help & Keyboard Shortcuts',
                badge: 0,
                show: true,
            },
        ];

        entries.filter((entry) => entry.show).forEach((entry) => {
            const li = documentRef.createElement('li');
            const btn = documentRef.createElement('button');
            btn.type = 'button';
            btn.className = 'shell-mobile-tool-btn ui-focus-ring';
            btn.dataset.shellMobileTool = entry.id;

            const icon = drawer.cloneIcon(entry.icon);
            if (icon) btn.appendChild(icon);

            const text = documentRef.createElement('span');
            text.textContent = entry.label;
            btn.appendChild(text);

            if (entry.badge > 0) {
                const badge = documentRef.createElement('span');
                badge.className = 'shell-mobile-tool-btn__badge ui-tabular-nums';
                badge.textContent = entry.badge > 99 ? '99+' : String(entry.badge);
                btn.appendChild(badge);
            }

            btn.addEventListener('click', () => {
                if (entry.id === 'context') {
                    openContextInspector(collapseBtn);
                } else if (entry.id === 'chat') {
                    drawer.close({ restoreFocus: false });
                    windowRef.openChatDrawer?.();
                } else {
                    onOpenTool?.(entry.id, collapseBtn);
                }
            });

            li.appendChild(btn);
            list.appendChild(li);
        });

        drawer.setBody(list);
    }

    function activateTool(tool, triggerEl = null) {
        if (!tool) return;
        if (tool === 'chat') {
            if (activeTool === 'chat') {
                windowRef.closeChatDrawer?.();
            } else {
                drawer.close({ restoreFocus: false });
                windowRef.AdasiSmartPanel?.close?.({ restoreFocus: false });
                // data-chat-drawer click delegator opens chat automatically unless invoked programmatically.
                if (!triggerEl?.hasAttribute?.('data-chat-drawer')) {
                    windowRef.openChatDrawer?.();
                }
            }
            return;
        }

        if (tool === 'context') {
            if (activeTool === 'context') {
                windowRef.AdasiSmartPanel?.close?.({ restoreFocus: true });
                drawer.close({ restoreFocus: true });
            } else {
                openContextInspector(triggerEl);
            }
            return;
        }

        if (drawer.isOpen() && drawer.activeTool() === tool) {
            drawer.close({ restoreFocus: true });
            return;
        }

        onOpenTool?.(tool, triggerEl);
    }

    // Click bindings: Right Rail tools + Unified Topbar toggle
    railEl?.addEventListener('click', (event) => {
        const toolBtn = event.target?.closest?.('button[data-shell-tool]');
        if (!toolBtn) return;
        const tool = toolBtn.dataset.shellTool;

        if (tool === 'chat') {
            // If chat is already open, intercept and close it instead of re-opening.
            if (activeTool === 'chat') {
                event.preventDefault();
                event.stopImmediatePropagation();
                windowRef.closeChatDrawer?.();
                return;
            }
            drawer.close({ restoreFocus: false });
            windowRef.AdasiSmartPanel?.close?.({ restoreFocus: false });
            return;
        }

        activateTool(tool, toolBtn);
    }, true);

    const onTopbarToggleClick = () => {
        if (isDesktopViewport()) {
            applyCollapsed(!collapsed, { persist: true });
            if (collapseBtn) windowRef.AdasiTooltip?.refresh?.(collapseBtn.parentElement || documentRef);
            return;
        }
        if (drawer.isOpen() && drawer.activeTool() === 'mobile-tools') {
            drawer.close({ restoreFocus: true });
        } else {
            openMobileToolsSheet(collapseBtn);
        }
    };
    collapseBtn?.addEventListener('click', onTopbarToggleClick);

    const onViewportChange = () => {
        if (isDesktopViewport() && drawer.isOpen() && drawer.activeTool() === 'mobile-tools') {
            drawer.close({ restoreFocus: false });
        }
        syncTopbarToggleA11y();
        syncBadges();
    };
    desktopQuery?.addEventListener?.('change', onViewportChange);

    // Mutual exclusion event sync across all 3 right-side overlays
    const onShellDrawerShown = (event) => syncPressedStates(event?.detail?.tool || null);
    const onShellDrawerHidden = () => {
        if (activeTool && activeTool !== 'chat') {
            const smartPanel = documentRef.getElementById('adasi-smart-panel');
            const smartOpen = smartPanel && !smartPanel.classList.contains('tw:hidden');
            if (!smartOpen) syncPressedStates(null);
        }
    };
    const onSmartPanelShown = () => {
        drawer.close({ restoreFocus: false });
        windowRef.closeChatDrawer?.();
        syncPressedStates('context');
    };
    const onSmartPanelHidden = () => {
        if (activeTool === 'context' && !drawer.isOpen()) {
            syncPressedStates(null);
        }
    };
    const onChatShown = (event) => {
        if (event?.target?.id && event.target.id !== 'chatDrawer') return;
        drawer.close({ restoreFocus: false });
        windowRef.AdasiSmartPanel?.close?.({ restoreFocus: false });
        syncPressedStates('chat');
    };
    const onChatHidden = (event) => {
        if (event?.target?.id && event.target.id !== 'chatDrawer') return;
        if (activeTool === 'chat') syncPressedStates(null);
        syncBadges();
    };

    windowRef.addEventListener?.('adasi:shell-drawer-shown', onShellDrawerShown);
    windowRef.addEventListener?.('adasi:shell-drawer-hidden', onShellDrawerHidden);
    windowRef.addEventListener?.('adasi:smart-panel-shown', onSmartPanelShown);
    windowRef.addEventListener?.('adasi:smart-panel-hidden', onSmartPanelHidden);
    documentRef.addEventListener?.('adasi:drawer-shown', onChatShown);
    documentRef.addEventListener?.('adasi:drawer-hidden', onChatHidden);

    // Context sync: Workspace Shell vs top-level non-shell pages
    const onShellContextChange = (event) => {
        if (event?.detail) updateContext(event.detail);
    };
    const syncNonShellContext = () => {
        if (isWorkspaceShell) return;
        updateContext(resolveActiveContextFromDocument(documentRef, windowRef.location?.origin || 'http://localhost', gridOverride));
    };
    const onGridContext = (event) => {
        if (isWorkspaceShell) return;
        const detail = event?.detail;
        gridOverride = detail?.smartPanelUrl
            ? { smartPanelUrl: String(detail.smartPanelUrl), label: String(detail.label || '') }
            : null;
        syncNonShellContext();
    };
    const onDirtyChange = () => syncNonShellContext();

    if (isWorkspaceShell) {
        windowRef.addEventListener?.('adasi:shell-context-change', onShellContextChange);
        const initialShellCtx = windowRef.AdasiWorkspaceShell?.getActiveShellContext?.();
        if (initialShellCtx) {
            updateContext(initialShellCtx);
        } else {
            windowRef.addEventListener?.('adasi:workspace-shell-ready', () => {
                const readyCtx = windowRef.AdasiWorkspaceShell?.getActiveShellContext?.();
                if (readyCtx) updateContext(readyCtx);
            }, { once: true });
        }
    } else {
        windowRef.addEventListener?.('adasi:active-document-context', onGridContext);
        documentRef.addEventListener?.('adasi:active-document-context', onGridContext);
        windowRef.addEventListener?.('adasi:dirty-change', onDirtyChange);
        documentRef.addEventListener?.('adasi:server-tabs:updated', syncNonShellContext);
        syncNonShellContext();
    }

    // Observe chat badge mutations so mobile tools badge stays synchronized
    let chatBadgeObserver = null;
    const chatBadgeNode = railEl?.querySelector('[data-shell-tool="chat"] .chat-badge');
    if (chatBadgeNode && typeof MutationObserver === 'function') {
        chatBadgeObserver = new MutationObserver(() => syncBadges());
        chatBadgeObserver.observe(chatBadgeNode, { childList: true, characterData: true, attributes: true, subtree: true });
    }

    applyCollapsed(collapsed, { persist: false });
    updateContextIndicator();
    syncBadges();

    return {
        getContext: () => currentContext,
        activateTool,
        openMobileToolsSheet,
        setActiveJobsCount,
        refreshLocale() {
            applyCollapsed(collapsed, { persist: false });
            updateContextIndicator();
            if (railEl) windowRef.AdasiTooltip?.refresh?.(railEl);
            if (collapseBtn) windowRef.AdasiTooltip?.refresh?.(collapseBtn.parentElement || documentRef);
        },
        destroy() {
            cleanupToolbar();
            chatBadgeObserver?.disconnect();
            collapseBtn?.removeEventListener('click', onTopbarToggleClick);
            desktopQuery?.removeEventListener?.('change', onViewportChange);
            windowRef.removeEventListener?.('adasi:shell-drawer-shown', onShellDrawerShown);
            windowRef.removeEventListener?.('adasi:shell-drawer-hidden', onShellDrawerHidden);
            windowRef.removeEventListener?.('adasi:smart-panel-shown', onSmartPanelShown);
            windowRef.removeEventListener?.('adasi:smart-panel-hidden', onSmartPanelHidden);
            documentRef.removeEventListener?.('adasi:drawer-shown', onChatShown);
            documentRef.removeEventListener?.('adasi:drawer-hidden', onChatHidden);
            windowRef.removeEventListener?.('adasi:shell-context-change', onShellContextChange);
            windowRef.removeEventListener?.('adasi:active-document-context', onGridContext);
            documentRef.removeEventListener?.('adasi:active-document-context', onGridContext);
            windowRef.removeEventListener?.('adasi:dirty-change', onDirtyChange);
            documentRef.removeEventListener?.('adasi:server-tabs:updated', syncNonShellContext);
        },
    };
}
