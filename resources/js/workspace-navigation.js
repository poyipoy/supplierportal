import { isTrustedSameOrigin } from './origin-validator.js';
import { TYPE_RESOURCE } from './portal-context-url.js';
import { resolvePortalLinkTarget } from './portal-link-resolver.js';
import {
    appendEmbedParam,
    isDownloadOrBinaryUrl,
    isPortalPagePath,
    isTopLevelOnlyUrl,
    stripEmbedParam,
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

    const { internalUrl, kind } = resolvePortalLinkTarget(href, win);
    const effectiveUrl = stripEmbedParam(internalUrl, origin);

    if (isDownloadOrBinaryUrl(effectiveUrl, origin)) {
        return { mode: 'assign', url: effectiveUrl, binary: true };
    }

    if (
        kind === TYPE_RESOURCE
        || isPortalPagePath(effectiveUrl, origin, prefix)
        || isTopLevelOnlyUrl(effectiveUrl, origin, prefix)
    ) {
        return { mode: 'breakout', url: effectiveUrl, binary: false };
    }

    return { mode: 'assign', url: appendEmbedParam(effectiveUrl, origin), binary: false };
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
    const embedPlan = (isSameOrigin && inEmbed) ? resolveEmbedSafeNavigation(target.href, win) : null;

    if (embedPlan?.mode === 'breakout') {
        if (typeof parentShell?.breakoutToTop === 'function') {
            parentShell.breakoutToTop(embedPlan.url);
            return { navigated: true, inShell: true, url: embedPlan.url };
        }
        try {
            if (typeof win.top?.location?.assign === 'function') {
                win.top.location.assign(embedPlan.url);
                return { navigated: true, inShell: false, url: embedPlan.url };
            }
        } catch {
            // Fall through to current window assign.
        }
        if (typeof win.location.assign === 'function') {
            win.location.assign(embedPlan.url);
        } else {
            win.location.href = embedPlan.url;
        }
        return { navigated: true, inShell: false, url: embedPlan.url };
    }

    if (embedPlan?.binary === true) {
        if (typeof win.location.assign === 'function') {
            win.location.assign(embedPlan.url);
        } else {
            win.location.href = embedPlan.url;
        }
        return { navigated: true, inShell: false, url: embedPlan.url };
    }

    const cleanTargetUrl = embedPlan ? stripEmbedParam(embedPlan.url, win.location.origin) : target.href;

    if (!newWorkspace && parentShell && typeof parentShell.handleEmbedLinkClick === 'function') {
        const outcome = parentShell.handleEmbedLinkClick(win, cleanTargetUrl, label);
        if (outcome === 'handled') {
            return { navigated: true, inShell: true, url: cleanTargetUrl };
        }
        if (outcome === 'in-place') {
            const inPlaceUrl = embedPlan ? embedPlan.url : cleanTargetUrl;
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
        shell.openUrl(cleanTargetUrl);
        return { navigated: true, inShell: true, url: cleanTargetUrl };
    }

    const nextUrl = embedPlan ? embedPlan.url : cleanTargetUrl;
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
            if (plan?.binary === true) {
                if (typeof win.location.assign === 'function') {
                    win.location.assign(plan.url);
                } else {
                    win.location.href = plan.url;
                }
                return { navigated: true, inShell: false, url: plan.url };
            }
            const cleanTargetUrl = plan ? stripEmbedParam(plan.url, win.location.origin) : target.href;
            if (typeof parentShell.openChildFrame === 'function') {
                const opened = parentShell.openChildFrame(win, cleanTargetUrl, label, {
                    replaceAtChildDepth: Boolean(replaceAtChildDepth),
                });
                if (opened) {
                    return { navigated: true, inShell: true, url: cleanTargetUrl };
                }
            }
        }
    }

    return navigateInWorkspaceOrTop(target.href, { win, label, ensureShell });
}

