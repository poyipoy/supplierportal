import { resolveAnyPortalUrl } from './portal-context-url.js';

/**
 * Context-link config of the active workspace shell: this window (top shell) or its same-origin parent (embed).
 */
function activeWorkspaceShellConfig(win = typeof window === 'undefined' ? null : window) {
    if (!win) return null;
    if (win.AdasiWorkspaceShellConfig) {
        return win.AdasiWorkspaceShellConfig;
    }
    try {
        if (win.parent && win.parent !== win && win.parent.location?.origin === win.location?.origin) {
            return win.parent.AdasiWorkspaceShellConfig || null;
        }
    } catch {
        // Cross-origin parent cannot be inspected.
    }
    return null;
}

export function activePortalContextLinks(win = typeof window === 'undefined' ? null : window) {
    return activeWorkspaceShellConfig(win)?.contextLinks || null;
}

export function activePortalUuidMap(win = typeof window === 'undefined' ? null : window) {
    return activeWorkspaceShellConfig(win)?.uuidMap || null;
}

/**
 * Resolve a projected portal link (`favoriteContext=` session/resource or `page_registry` UUID URL)
 * back to its internal URL with kind metadata. Anything unresolvable is returned unchanged with `resolved: false`.
 */
export function resolvePortalLinkTarget(rawUrl, win = typeof window === 'undefined' ? null : window) {
    if (typeof rawUrl !== 'string' || !rawUrl) {
        return { internalUrl: rawUrl, kind: null, resolved: false };
    }

    const origin = win?.location?.origin || 'http://localhost';
    const contextLinks = activePortalContextLinks(win);
    if (rawUrl.includes('favoriteContext=') && contextLinks?.enabled) {
        const resolved = resolveAnyPortalUrl(rawUrl, origin, contextLinks);
        if (resolved?.internalUrl) {
            return {
                internalUrl: resolved.internalUrl,
                kind: resolved.kind || null,
                resolved: true,
            };
        }
    }

    const uuidMap = activePortalUuidMap(win);
    if (uuidMap && typeof uuidMap === 'object') {
        try {
            const parsed = new URL(rawUrl, origin);
            if (parsed.origin === origin) {
                const path = parsed.pathname.replace(/\/+$/, '') || '/';
                const mapped = uuidMap[path];
                if (mapped?.url) {
                    const target = new URL(mapped.url, origin);
                    parsed.searchParams.forEach((value, name) => {
                        if (name !== '_embed' && !target.searchParams.has(name)) {
                            target.searchParams.set(name, value);
                        }
                    });
                    if (parsed.hash && !target.hash) {
                        target.hash = parsed.hash;
                    }
                    return {
                        internalUrl: target.toString(),
                        kind: 'session',
                        resolved: true,
                    };
                }
            }
        } catch {
            // Fall through to unchanged URL.
        }
    }

    return { internalUrl: rawUrl, kind: null, resolved: false };
}

/**
 * Turn a projected portal link (`…?favoriteContext=…` or `page_registry` UUID) back into its internal URL.
 *
 * Projection keeps the whole query inside favoriteContext and portal.page is GET-only and top-level only,
 * so script that reads an anchor href to fetch it, POST to it, or edit its query must use the internal URL.
 * Anything that is not a resolvable projected link is returned unchanged.
 */
export function toInternalPortalUrl(rawUrl, win = typeof window === 'undefined' ? null : window) {
    return resolvePortalLinkTarget(rawUrl, win).internalUrl;
}
