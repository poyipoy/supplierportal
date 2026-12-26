/**
 * Ctrl+K / Cmd+K and the navbar button for document search.
 *
 * Only this file is in the entry bundle. The dialog lives in the top window;
 * a workspace frame asks its parent to open it.
 */
import { isTrustedSameOrigin } from './origin-validator.js';

const HOST = '[data-global-search]';
const BUTTON = '[data-global-search-open]';
const SURFACES = 'dialog[open], [aria-modal="true"], .swal2-container';

export function isSearchShortcut(event, isMac) {
    if (event.repeat || event.isComposing || event.altKey || event.shiftKey || String(event.key).toLowerCase() !== 'k') {
        return false;
    }

    return isMac ? event.metaKey && !event.ctrlKey : event.ctrlKey && !event.metaKey;
}

export function hasBlockingSurface(doc) {
    return [...doc.querySelectorAll(SURFACES)].some((element) => {
        if (element.closest(HOST)) return false;
        if (element.tagName === 'DIALOG' && !element.matches(':modal')) return false;

        return element.checkVisibility
            ? element.checkVisibility({ visibilityProperty: true })
            : element.getClientRects().length > 0;
    });
}

export function bootGlobalSearchTrigger(win, { load = () => import('./global-search.js') } = {}) {
    const doc = win.document;
    const isMac = /mac|iphone|ipad/i.test(win.navigator?.platform ?? '');
    let pending = null;
    let pendingHost = null;

    const controller = (host) => {
        // A locale switch can replace the navbar, and the dialog with it.
        if (pendingHost !== host) {
            pendingHost = host;
            pending = load().then((module) => module.createGlobalSearch(win, host));
            pending.catch(() => { pendingHost = null; });
        }

        return pending;
    };

    const open = (options = {}) => {
        const host = doc.querySelector(HOST);
        if (!host) return false;

        if (!host.open && hasBlockingSurface(doc)) return false;

        const returnFocus = options.returnFocus ?? doc.activeElement;
        controller(host).then((search) => (host.open
            ? search.focusInput()
            : search.open({ ...options, returnFocus }))).catch(() => {});

        return true;
    };

    const parentSearch = () => {
        try {
            if (win.parent === win || !isTrustedSameOrigin(win.parent.location.origin, win.location.origin)) return null;

            return win.parent.AdasiGlobalSearch ?? null;
        } catch {
            return null;
        }
    };

    const request = (returnFocus) => {
        if (doc.querySelector(HOST)) return open({ returnFocus });

        const parent = parentSearch();

        return parent && !hasBlockingSurface(doc)
            ? parent.open({ returnFocus: returnFocus ?? doc.activeElement, frameWindow: win })
            : false;
    };

    doc.addEventListener('keydown', (event) => {
        if (event.defaultPrevented || !isSearchShortcut(event, isMac)) return;
        if (request()) event.preventDefault();
    }, true);

    doc.addEventListener('click', (event) => {
        // Safari does not focus a clicked button, so name it as the place to come back to.
        const button = event.target.closest?.(BUTTON);
        if (button) request(button);
    });

    if (isMac) {
        doc.querySelectorAll(BUTTON).forEach((button) => {
            for (const name of ['aria-label', 'data-ui-tooltip']) {
                const value = button.getAttribute(name);
                if (value) button.setAttribute(name, value.replace('Ctrl+K', '⌘K'));
            }
        });
    }

    win.AdasiGlobalSearch = { open };
}
