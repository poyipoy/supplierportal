/**
 * Slide-over Utility Drawer controller (#shellUtilityDrawer).
 * Shares AdasiOverlayModality with #adasi-smart-panel and #chatDrawer so only
 * one right-side overlay can be active at a time, with full keyboard focus
 * trapping and safe DOM rendering (zero innerHTML).
 */

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(', ');

export function createUtilityDrawer({
    drawerEl,
    scrimEl,
    copy,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    if (!drawerEl) {
        return {
            isOpen: () => false,
            activeTool: () => null,
            open: () => {},
            close: () => {},
            setHeader: () => {},
            setBody: () => {},
            setFooter: () => {},
            setRefreshHandler: () => {},
            cloneIcon: () => null,
            buildSkeleton: () => documentRef.createElement('div'),
            buildEmpty: () => documentRef.createElement('div'),
            buildError: () => documentRef.createElement('div'),
        };
    }

    const titleEl = drawerEl.querySelector('[data-shell-drawer-title]');
    const subtitleEl = drawerEl.querySelector('[data-shell-drawer-subtitle]');
    const bodyEl = drawerEl.querySelector('[data-shell-drawer-body]');
    const footerEl = drawerEl.querySelector('[data-shell-drawer-footer]');
    const refreshBtn = drawerEl.querySelector('[data-shell-drawer-refresh]');

    let currentTool = null;
    let lastTrigger = null;
    let refreshCallback = null;
    let closeCallback = null;

    const isOpen = () => !drawerEl.hidden;
    const activeTool = () => (isOpen() ? currentTool : null);

    function cloneIcon(name) {
        if (!name) return null;
        const tpl = drawerEl.querySelector(`template[data-shell-icon="${name}"]`);
        const node = tpl?.content?.firstElementChild;
        return node ? node.cloneNode(true) : null;
    }

    function setHeader(title, subtitle = '') {
        if (titleEl) titleEl.textContent = String(title || '');
        if (subtitleEl) {
            subtitleEl.textContent = String(subtitle || '');
            subtitleEl.hidden = !subtitle;
        }
    }

    function setBody(content) {
        if (!bodyEl) return;
        bodyEl.replaceChildren();
        if (!content) return;
        if (Array.isArray(content)) {
            content.filter(Boolean).forEach((node) => bodyEl.appendChild(node));
        } else {
            bodyEl.appendChild(content);
        }
    }

    function setFooter(content) {
        if (!footerEl) return;
        footerEl.replaceChildren();
        const nodes = Array.isArray(content) ? content.filter(Boolean) : (content ? [content] : []);
        if (nodes.length === 0) {
            footerEl.hidden = true;
            return;
        }
        nodes.forEach((node) => footerEl.appendChild(node));
        footerEl.hidden = false;
    }

    function setRefreshHandler(handler) {
        refreshCallback = typeof handler === 'function' ? handler : null;
        if (refreshBtn) {
            refreshBtn.hidden = !refreshCallback;
        }
    }

    function buildSkeleton(rows = 4) {
        const wrap = documentRef.createElement('div');
        wrap.className = 'shell-drawer-skeleton';
        wrap.setAttribute('aria-busy', 'true');
        wrap.setAttribute('aria-label', copy?.drawer?.loading || 'Loading data...');
        for (let i = 0; i < rows; i += 1) {
            const bar = documentRef.createElement('div');
            bar.className = 'ui-skeleton shell-drawer-skeleton__row';
            wrap.appendChild(bar);
        }
        return wrap;
    }

    function buildEmpty({ icon = 'inbox', title = '', body = '' } = {}) {
        const box = documentRef.createElement('div');
        box.className = 'shell-drawer-empty';
        const iconNode = cloneIcon(icon);
        if (iconNode) box.appendChild(iconNode);
        if (title) {
            const h = documentRef.createElement('p');
            h.className = 'shell-drawer-empty__title';
            h.textContent = title;
            box.appendChild(h);
        }
        if (body) {
            const p = documentRef.createElement('p');
            p.className = 'shell-drawer-empty__body';
            p.textContent = body;
            box.appendChild(p);
        }
        return box;
    }

    function buildError({ message = '', onRetry = null } = {}) {
        const box = documentRef.createElement('div');
        box.className = 'shell-drawer-error';
        box.setAttribute('role', 'alert');

        const iconNode = cloneIcon('circle-alert');
        if (iconNode) {
            iconNode.classList?.add('tw:shrink-0');
            box.appendChild(iconNode);
        }

        const content = documentRef.createElement('div');
        content.className = 'tw:flex tw:flex-1 tw:flex-col tw:gap-2 tw:min-w-0';

        const text = documentRef.createElement('p');
        text.className = 'tw:m-0';
        text.textContent = message || copy?.drawer?.error_generic || 'Unable to load panel data right now.';
        content.appendChild(text);

        if (typeof onRetry === 'function') {
            const retryBtn = documentRef.createElement('button');
            retryBtn.type = 'button';
            retryBtn.className = 'shell-drawer-footer-link ui-focus-ring tw:self-start';
            const retryIcon = cloneIcon('refresh-cw');
            if (retryIcon) retryBtn.appendChild(retryIcon);
            const retryLabel = documentRef.createElement('span');
            retryLabel.textContent = copy?.drawer?.retry || 'Try again';
            retryBtn.appendChild(retryLabel);
            retryBtn.addEventListener('click', () => onRetry());
            content.appendChild(retryBtn);
        }

        box.appendChild(content);
        return box;
    }

    function focusables() {
        return Array.from(drawerEl.querySelectorAll(FOCUSABLE_SELECTOR))
            .filter((el) => !el.hidden && !el.closest('[hidden], .tw\\:hidden'));
    }

    function open({
        tool,
        title = '',
        subtitle = '',
        onRefresh = null,
        onClose = null,
        triggerEl = null,
    } = {}) {
        const prevTool = currentTool;
        if (isOpen() && typeof closeCallback === 'function' && prevTool !== tool) {
            try { closeCallback(); } catch {}
        }

        windowRef.AdasiDismissDropdowns?.();
        windowRef.AdasiCalendar?.closeActive?.();
        windowRef.AdasiSmartPanel?.close?.({ restoreFocus: false });
        windowRef.closeChatDrawer?.();

        currentTool = tool || null;
        closeCallback = typeof onClose === 'function' ? onClose : null;
        if (!isOpen()) {
            const active = documentRef.activeElement;
            lastTrigger = triggerEl || ((typeof Element === 'function' ? active instanceof Element : Boolean(active)) ? active : null);
        } else if (triggerEl) {
            lastTrigger = triggerEl;
        }

        setHeader(title, subtitle);
        setRefreshHandler(onRefresh);
        setFooter(null);

        if (scrimEl) scrimEl.hidden = false;
        drawerEl.hidden = false;

        if (windowRef.AdasiOverlayModality) {
            windowRef.AdasiOverlayModality.acquire(drawerEl, { triggerEl: lastTrigger });
        } else {
            documentRef.body?.classList?.add('ui-dialog-open');
        }

        windowRef.dispatchEvent?.(new CustomEvent('adasi:shell-drawer-shown', {
            detail: { tool: currentTool },
        }));

        windowRef.requestAnimationFrame?.(() => {
            const firstTarget = drawerEl.querySelector('input:not([disabled]):not([type="hidden"])')
                || drawerEl.querySelector('[data-shell-drawer-close]')
                || drawerEl;
            firstTarget?.focus?.({ preventScroll: true });
        });
    }

    function close({ restoreFocus = true } = {}) {
        if (!isOpen()) return;
        const closedTool = currentTool;
        const cleanup = closeCallback;
        currentTool = null;
        refreshCallback = null;
        closeCallback = null;

        if (typeof cleanup === 'function') {
            try { cleanup(); } catch {}
        }

        drawerEl.hidden = true;
        if (scrimEl) scrimEl.hidden = true;

        if (windowRef.AdasiOverlayModality) {
            windowRef.AdasiOverlayModality.release(drawerEl, { restoreFocus: false });
        } else {
            documentRef.body?.classList?.remove('ui-dialog-open');
        }

        const returnTo = lastTrigger;
        lastTrigger = null;
        if (
            restoreFocus
            && returnTo
            && !returnTo.hidden
            && returnTo.isConnected !== false
            && typeof returnTo.focus === 'function'
        ) {
            returnTo.focus({ preventScroll: true });
        }

        windowRef.dispatchEvent?.(new CustomEvent('adasi:shell-drawer-hidden', {
            detail: { tool: closedTool },
        }));
    }

    drawerEl.addEventListener('click', (event) => {
        if (event.target?.closest?.('[data-shell-drawer-close]')) {
            close({ restoreFocus: true });
            return;
        }
        if (event.target?.closest?.('[data-shell-drawer-refresh]')) {
            refreshCallback?.();
        }
    });

    scrimEl?.addEventListener('click', () => close({ restoreFocus: true }));

    drawerEl.addEventListener('keydown', (event) => {
        if (!isOpen()) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close({ restoreFocus: true });
            return;
        }
        if (event.key !== 'Tab') return;
        const list = focusables();
        if (!list.length) return;
        const first = list[0];
        const last = list[list.length - 1];
        const active = documentRef.activeElement;
        if (event.shiftKey && (active === first || active === drawerEl)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    });

    windowRef.addEventListener?.('pageshow', (event) => {
        if (event?.persisted) close({ restoreFocus: false });
    });

    return {
        isOpen,
        activeTool,
        open,
        close,
        setHeader,
        setBody,
        setFooter,
        setRefreshHandler,
        cloneIcon,
        buildSkeleton,
        buildEmpty,
        buildError,
    };
}

