import { resolveAnyPortalUrl } from './portal-context-url.js';

/**
 * Context-link config of the active workspace shell: this window (top shell) or its same-origin parent (embed).
 */
export function activePortalContextLinks(win = typeof window === 'undefined' ? null : window) {
    if (!win) return null;
    if (win.AdasiWorkspaceShellConfig?.contextLinks) {
        return win.AdasiWorkspaceShellConfig.contextLinks;
    }
    try {
        if (win.parent && win.parent !== win && win.parent.location?.origin === win.location?.origin) {
            return win.parent.AdasiWorkspaceShellConfig?.contextLinks || null;
        }
    } catch {
        // Cross-origin parent cannot be inspected.
    }
    return null;
}

/**
 * Turn a projected portal link (`…?favoriteContext=…`, session or resource) back into its internal URL.
 *
 * Projection keeps the whole query inside favoriteContext and portal.page is GET-only and top-level only,
 * so script that reads an anchor href to fetch it, POST to it, or edit its query must use the internal URL.
 * Anything that is not a resolvable projected link is returned unchanged.
 */
export function toInternalPortalUrl(rawUrl, win = typeof window === 'undefined' ? null : window) {
    if (typeof rawUrl !== 'string' || !rawUrl.includes('favoriteContext=')) {
        return rawUrl;
    }
    const contextLinks = activePortalContextLinks(win);
    if (!contextLinks?.enabled) {
        return rawUrl;
    }
    const origin = win?.location?.origin || 'http://localhost';
    return resolveAnyPortalUrl(rawUrl, origin, contextLinks)?.internalUrl || rawUrl;
}
