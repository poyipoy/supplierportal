import { isTrustedSameOrigin } from './origin-validator.js';
import {
    appendEmbedParam,
    isDownloadOrBinaryUrl,
    isTopLevelOnlyUrl,
} from './workspace-shell-core.js';

export function isWorkspaceEmbedContext(win = (typeof window !== 'undefined' ? window : null)) {
    if (!win) return false;
    try {
        if (win.self === win.top) return false;
    } catch {
        // Cross-origin frame access throws; treat as embedded.
    }

    if (win.document?.documentElement?.dataset?.workspaceEmbed === 'true') {
        return true;
    }

    try {
        const href = win.location?.href;
        if (!href) return false;
        const params = new URL(href, win.location?.origin || 'http://localhost').searchParams;
        const embedValue = params.get('_embed');
        return embedValue === '1' || embedValue === 'true';
    } catch {
        return false;
    }
}

export function getSameOriginParentShell(win = (typeof window !== 'undefined' ? window : null)) {
    if (!win || !win.parent || win.parent === win) return null;
    try {
        if (!isTrustedSameOrigin(win.parent.location?.origin, win.location?.origin)) return null;
        return win.parent.AdasiWorkspaceShell || null;
    } catch {
        return null;
    }
}

export function resolveEmbedSafeNavigation(rawUrl, win = (typeof window !== 'undefined' ? window : null)) {
    if (!rawUrl || typeof rawUrl !== 'string') return null;
    const baseHref = win?.location?.href || win?.location?.origin || 'http://localhost';
    let parsed;
    let origin;
    try {
        parsed = new URL(rawUrl, baseHref);
        origin = win?.location?.origin || new URL(baseHref).origin;
    } catch {
        return null;
    }

    if (!['http:', 'https:'].includes(parsed.protocol)) {
        return null;
    }

    const href = parsed.href;
    if (parsed.origin !== origin) {
        return { mode: 'external', url: href, binary: false };
    }

    if (!isWorkspaceEmbedContext(win)) {
        return { mode: 'assign', url: href, binary: false };
    }

    const rawPortalPrefix = String(win?.AdasiPortal?.pathPrefix || '').replace(/^\/+|\/+$/g, '');
    const prefix = win?.AdasiPortal?.httpPrefix || (rawPortalPrefix !== '' ? `/${rawPortalPrefix}` : '');

    if (isDownloadOrBinaryUrl(href, origin)) {
        return { mode: 'assign', url: href, binary: true };
    }

    if (isTopLevelOnlyUrl(href, origin, prefix)) {
        return { mode: 'breakout', url: href, binary: false };
    }

    return { mode: 'assign', url: appendEmbedParam(href, origin), binary: false };
}

/**
 * Navigate to an application URL inside the active Workspace Shell when available,
 * preserving all open workspaces instead of refreshing the top-level browser window.
 * Falls back to standard top-level navigation for cross-origin URLs or when the
 * Workspace Shell is disabled/unavailable, while preserving `_embed=1` inside iframes.
 */
export async function navigateInWorkspaceOrTop(
    rawUrl,
    {
        win = (typeof window !== 'undefined' ? window : null),
        label = '',
        ensureShell = null,
        newWorkspace = false,
    } = {},
) {
    if (!rawUrl || typeof rawUrl !== 'string' || !win?.location?.href) {
        return { navigated: false, inShell: false, url: null };
    }

    let target;
    try {
        target = new URL(rawUrl, win.location.href);
    } catch {
        return { navigated: false, inShell: false, url: null };
    }

    if (!['http:', 'https:'].includes(target.protocol)) {
        return { navigated: false, inShell: false, url: null };
    }

    const isSameOrigin = target.origin === win.location.origin;
    const inEmbed = isWorkspaceEmbedContext(win);
    const parentShell = (isSameOrigin && inEmbed) ? getSameOriginParentShell(win) : null;

    if (!newWorkspace && parentShell && typeof parentShell.handleEmbedLinkClick === 'function') {
        const plan = resolveEmbedSafeNavigation(target.href, win);
        if (plan?.mode === 'breakout' && typeof parentShell.breakoutToTop === 'function') {
            parentShell.breakoutToTop(plan.url);
            return { navigated: true, inShell: true, url: plan.url };
        }
        const outcome = parentShell.handleEmbedLinkClick(win, target.href, label);
        if (outcome === 'handled') {
            return { navigated: true, inShell: true, url: target.href };
        }
        if (outcome === 'in-place') {
            const inPlaceUrl = plan ? plan.url : target.href;
            if (typeof win.location.assign === 'function') {
                win.location.assign(inPlaceUrl);
            } else {
                win.location.href = inPlaceUrl;
            }
            return { navigated: true, inShell: false, url: inPlaceUrl };
        }
    }

    let shell = win.AdasiWorkspaceShell || parentShell;

    if (!shell && isSameOrigin && !inEmbed && typeof ensureShell === 'function') {
        try {
            shell = await ensureShell();
        } catch {
            shell = null;
        }
    }

    if (isSameOrigin && shell && typeof shell.openUrl === 'function') {
        if (inEmbed) {
            const plan = resolveEmbedSafeNavigation(target.href, win);
            if (plan?.mode === 'breakout' && typeof shell.breakoutToTop === 'function') {
                shell.breakoutToTop(plan.url);
                return { navigated: true, inShell: true, url: plan.url };
            }
        }
        shell.openUrl(target.href);
        return { navigated: true, inShell: true, url: target.href };
    }

    const fallbackPlan = inEmbed ? resolveEmbedSafeNavigation(target.href, win) : null;
    if (fallbackPlan?.mode === 'breakout') {
        try {
            if (typeof win.top?.location?.assign === 'function') {
                win.top.location.assign(fallbackPlan.url);
                return { navigated: true, inShell: false, url: fallbackPlan.url };
            }
        } catch {
            // Fall through to current window assign.
        }
    }

    const nextUrl = fallbackPlan ? fallbackPlan.url : target.href;
    if (typeof win.location.assign === 'function') {
        win.location.assign(nextUrl);
    } else {
        win.location.href = nextUrl;
    }

    return { navigated: true, inShell: false, url: nextUrl };
}

/**
 * Drill-down navigation inside the current workspace group (`openChildFrame`), keeping one child
 * tab per depth level when `replaceAtChildDepth` is true. Falls back to `navigateInWorkspaceOrTop`.
 */
export async function navigateDrillInWorkspaceOrTop(
    rawUrl,
    {
        win = (typeof window !== 'undefined' ? window : null),
        label = '',
        ensureShell = null,
        replaceAtChildDepth = true,
    } = {},
) {
    if (!rawUrl || typeof rawUrl !== 'string' || !win?.location?.href) {
        return { navigated: false, inShell: false, url: null };
    }

    let target;
    try {
        target = new URL(rawUrl, win.location.href);
    } catch {
        return { navigated: false, inShell: false, url: null };
    }

    if (!['http:', 'https:'].includes(target.protocol)) {
        return { navigated: false, inShell: false, url: null };
    }

    const isSameOrigin = target.origin === win.location.origin;
    const inEmbed = isWorkspaceEmbedContext(win);
    if (isSameOrigin && inEmbed) {
        const parentShell = getSameOriginParentShell(win);
        if (parentShell) {
            const plan = resolveEmbedSafeNavigation(target.href, win);
            if (plan?.mode === 'breakout' && typeof parentShell.breakoutToTop === 'function') {
                parentShell.breakoutToTop(plan.url);
                return { navigated: true, inShell: true, url: plan.url };
            }
            if (typeof parentShell.openChildFrame === 'function') {
                const opened = parentShell.openChildFrame(win, target.href, label, {
                    replaceAtChildDepth: Boolean(replaceAtChildDepth),
                });
                if (opened) {
                    return { navigated: true, inShell: true, url: target.href };
                }
            }
        }
    }

    return navigateInWorkspaceOrTop(target.href, { win, label, ensureShell });
}

