import { isTrustedSameOrigin } from './origin-validator.js';
import { projectPortalLink, TYPE_RESOURCE } from './portal-context-url.js';
import { resolvePortalLinkTarget } from './portal-link-resolver.js';
import {
    appendEmbedParam,
    isDownloadOrBinaryUrl,
    isNonMutatingPostUrl,
    isPortalPagePath,
    isSameOriginUrl,
    isTopLevelOnlyUrl,
    safeWebUrl,
    stripEmbedParam,
} from './workspace-shell-core.js';

function getParentShell() {
    if (typeof window === 'undefined' || window.parent === window) return null;
    try {
        if (!isTrustedSameOrigin(window.parent.location.origin, window.location.origin)) return null;
        return window.parent.AdasiWorkspaceShell || null;
    } catch {
        return null;
    }
}

const bootedBridgeWindows = new WeakMap();
const waitingBridgeWindows = new WeakSet();

export function bootWorkspaceEmbedBridge() {
    if (typeof window === 'undefined') return null;
    if (bootedBridgeWindows.has(window)) {
        return bootedBridgeWindows.get(window);
    }

    const shell = getParentShell();
    if (!shell) {
        if (!waitingBridgeWindows.has(window) && window.parent && window.parent !== window) {
            try {
                if (isTrustedSameOrigin(window.parent.location.origin, window.location.origin)) {
                    waitingBridgeWindows.add(window);
                    window.parent.addEventListener('adasi:workspace-shell-ready', () => {
                        waitingBridgeWindows.delete(window);
                        bootWorkspaceEmbedBridge();
                    }, { once: true });
                }
            } catch {
                // Cross-origin parent cannot attach ready listener.
            }
        }
        return null;
    }

    waitingBridgeWindows.delete(window);
    bootedBridgeWindows.set(window, shell);

    const origin = window.location.origin;
    const rawPortalPrefix = String(window.AdasiPortal?.pathPrefix || '').replace(/^\/+|\/+$/g, '');
    const prefix = window.AdasiPortal?.httpPrefix || (rawPortalPrefix !== '' ? `/${rawPortalPrefix}` : '');

    const toAbsoluteUrl = (raw) => {
        try {
            return new URL(raw, window.location.href).toString();
        } catch {
            return raw;
        }
    };

    const getParentContextLinks = () => {
        try {
            return window.parent?.AdasiWorkspaceShellConfig?.contextLinks || null;
        } catch {
            return null;
        }
    };

    const anchorOriginalUrls = new WeakMap();

    const projectAnchorElement = (anchor) => {
        if (!anchor || anchor.tagName !== 'A' || anchor.hasAttribute('data-no-link-projection')) return;
        const contextLinks = getParentContextLinks();
        if (!contextLinks?.enabled || !contextLinks?.linkProjection) return;

        const rawHref = anchor.getAttribute('href');
        if (!rawHref || rawHref.startsWith('#') || rawHref.includes('favoriteContext=')) return;

        const projected = projectPortalLink(rawHref, origin, contextLinks);
        if (!projected || projected === rawHref) return;

        anchorOriginalUrls.set(anchor, toAbsoluteUrl(rawHref));
        anchor.setAttribute('href', projected);
    };

    const projectAnchorLinks = (root = document) => {
        const contextLinks = getParentContextLinks();
        if (!contextLinks?.enabled || !contextLinks?.linkProjection || !root) return;

        if (root.nodeType === 1 && root.tagName === 'A' && root.hasAttribute('href')) {
            projectAnchorElement(root);
        }
        root.querySelectorAll?.('a[href]').forEach(projectAnchorElement);
    };

    const resolveAnchorUrl = (anchor, rawHref) => {
        const absUrl = toAbsoluteUrl(rawHref);
        const resolved = resolvePortalLinkTarget(absUrl, window);
        if (resolved.resolved && resolved.internalUrl) {
            return {
                absUrl,
                internalUrl: resolved.internalUrl,
                kind: resolved.kind,
                wasProjected: absUrl.includes('favoriteContext=') || isPortalPagePath(absUrl, origin, prefix),
            };
        }
        const remembered = anchor ? anchorOriginalUrls.get(anchor) : null;
        if (remembered) {
            return { absUrl, internalUrl: remembered, kind: null, wasProjected: absUrl.includes('favoriteContext=') };
        }
        return { absUrl, internalUrl: absUrl, kind: null, wasProjected: false };
    };

    let latestGridContext = null;

    const collectFrameContext = () => {
        const readMeta = (name) => document.querySelector(`meta[name="${name}"]`)?.getAttribute('content')?.trim() || '';
        const sessionCode = readMeta('adasi-session-code');
        const sessionRoute = readMeta('adasi-session-route');
        const sessionLabel = readMeta('adasi-session-label') || document.title || '';
        const moduleKey = readMeta('adasi-session-module');

        let smartPanelUrl = null;
        let smartPanelLabel = '';
        let source = 'none';

        if (latestGridContext?.smartPanelUrl) {
            const absGridUrl = toAbsoluteUrl(latestGridContext.smartPanelUrl);
            if (isSameOriginUrl(absGridUrl, origin)) {
                smartPanelUrl = absGridUrl;
                smartPanelLabel = String(latestGridContext.label || '').trim();
                source = 'grid';
            }
        }

        if (!smartPanelUrl) {
            const trigger = document.querySelector('[data-smart-panel-trigger][data-smart-panel-url]');
            const rawTriggerUrl = trigger?.dataset?.smartPanelUrl?.trim() || '';
            if (rawTriggerUrl) {
                const absTriggerUrl = toAbsoluteUrl(rawTriggerUrl);
                if (isSameOriginUrl(absTriggerUrl, origin)) {
                    smartPanelUrl = absTriggerUrl;
                    smartPanelLabel = (
                        trigger.getAttribute('aria-label')
                        || trigger.getAttribute('title')
                        || trigger.textContent
                        || ''
                    ).trim();
                    source = 'page';
                }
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
            dirty: Boolean(window.AdasiUnsaved?.isDirty?.()),
        };
    };

    const publishFrameContext = () => {
        shell.reportFrameContext?.(window, collectFrameContext());
    };

    projectAnchorLinks(document);
    document.addEventListener('adasi:server-tabs:updated', (event) => {
        projectAnchorLinks(event?.target instanceof Element ? event.target : document);
        publishFrameContext();
    });
    const handleGridContextUpdate = (event) => {
        const detail = event?.detail;
        if (detail && typeof detail.smartPanelUrl === 'string' && detail.smartPanelUrl.trim() !== '') {
            latestGridContext = {
                smartPanelUrl: detail.smartPanelUrl.trim(),
                label: String(detail.label || '').trim(),
            };
        } else {
            latestGridContext = null;
        }
        publishFrameContext();
    };
    window.addEventListener('adasi:active-document-context', handleGridContextUpdate);
    document.addEventListener('adasi:active-document-context', handleGridContextUpdate);
    if (typeof MutationObserver === 'function' && document.body) {
        const linkProjectionObserver = new MutationObserver((mutations) => {
            const contextLinks = getParentContextLinks();
            if (!contextLinks?.enabled || !contextLinks?.linkProjection) return;
            for (const mutation of mutations) {
                for (const node of mutation.addedNodes) {
                    if (node && node.nodeType === 1) {
                        projectAnchorLinks(node);
                    }
                }
            }
        });
        linkProjectionObserver.observe(document.body, { childList: true, subtree: true });
    }

    const normalizeToastOptions = (options = {}) => {
        if (!options || typeof options !== 'object') return options;
        const cloned = { ...options };
        if (Array.isArray(options.actions)) {
            cloned.actions = options.actions.map((action) => {
                if (!action || typeof action !== 'object') return action;
                const nextAction = { ...action };
                if (typeof nextAction.url === 'string' && nextAction.url) {
                    const safeHref = safeWebUrl(toAbsoluteUrl(nextAction.url), window.location.href);
                    nextAction.url = null;
                    if (safeHref && isSameOriginUrl(safeHref, origin)) {
                        nextAction.onClick = () => {
                            if (isTopLevelOnlyUrl(safeHref, origin, prefix)) {
                                shell.breakoutToTop(safeHref);
                            } else {
                                shell.openUrl(safeHref);
                            }
                        };
                    }
                }
                return nextAction;
            });
        }
        return cloned;
    };

    // Delegate App Toasts to top Workspace Shell so they never clip inside iframe stage.
    if (typeof shell.showToast === 'function') {
        const parentToast = window.parent.AdasiToast;
        window.AdasiToast = Object.freeze({
            show: (options) => shell.showToast(normalizeToastOptions(options)),
            success: (message, options = {}) => shell.showToast(normalizeToastOptions({ ...options, type: 'success', message })),
            error: (message, options = {}) => shell.showToast(normalizeToastOptions({ ...options, type: 'error', message })),
            warning: (message, options = {}) => shell.showToast(normalizeToastOptions({ ...options, type: 'warning', message })),
            info: (message, options = {}) => shell.showToast(normalizeToastOptions({ ...options, type: 'info', message })),
            progress: (options = {}) => shell.showToast(normalizeToastOptions({ ...options, type: 'progress', autoClose: 0 })),
            update: (id, changes) => parentToast?.update?.(id, changes),
            dismiss: (id, reason) => parentToast?.dismiss?.(id, reason),
            clear: () => parentToast?.clear?.(),
        });
    }

    // Delegate Chat Drawer & Lightbox to top window overlays.
    window.openChatDrawer = () => shell.openChatDrawer();
    window.openChatConversation = (id) => shell.openChatConversation(id);
    if (window.parent.AdasiLightbox) {
        window.AdasiLightbox = Object.freeze({
            open: (src, title, downloadUrl, gallery = null, startIndex = 0) => {
                const absGallery = Array.isArray(gallery)
                    ? gallery.map((item) => ({
                        ...item,
                        src: toAbsoluteUrl(item.src),
                        downloadUrl: item.downloadUrl ? toAbsoluteUrl(item.downloadUrl) : null,
                    }))
                    : null;
                shell.openLightbox(toAbsoluteUrl(src), title, downloadUrl ? toAbsoluteUrl(downloadUrl) : null, absGallery, startIndex);
            },
            close: () => window.parent.AdasiLightbox?.close?.(),
            zoomIn: () => window.parent.AdasiLightbox?.zoomIn?.(),
            zoomOut: () => window.parent.AdasiLightbox?.zoomOut?.(),
            resetZoom: () => window.parent.AdasiLightbox?.resetZoom?.(),
            next: () => window.parent.AdasiLightbox?.next?.(),
            prev: () => window.parent.AdasiLightbox?.prev?.(),
        });
    }

    // Delegate Smart Panel triggers in capture phase before local handler runs.
    document.addEventListener('click', (event) => {
        const trigger = event.target?.closest?.('[data-smart-panel-trigger]');
        if (!trigger) return;
        const url = trigger.dataset.smartPanelUrl;
        if (!url) return;
        const absUrl = toAbsoluteUrl(url);
        if (!isSameOriginUrl(absUrl, origin)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        shell.openSmartPanel(absUrl);
    }, true);

    // Delegate Image Lightbox triggers in capture phase to parent fullscreen lightbox.
    const isAttachmentImageAnchor = (el) => {
        if (!el || el.tagName !== 'A' || !el.hasAttribute('href') || !el.querySelector('img')) return false;
        const resolved = resolveAnchorUrl(el, el.getAttribute('href') || '');
        return resolved.internalUrl.includes('/attachments/');
    };

    const resolveLightboxTrigger = (target) => {
        const explicit = target?.closest?.('[data-lightbox-image], a.image-preview-trigger, a[data-lightbox-preview], a[href*="/attachments/"]:has(img), a.qc-evidence-preview');
        if (explicit) return explicit;
        const imgAnchor = target?.closest?.('a[href]');
        return isAttachmentImageAnchor(imgAnchor) ? imgAnchor : null;
    };

    document.addEventListener('click', (event) => {
        const trigger = resolveLightboxTrigger(event.target);
        if (!trigger) return;
        const rawHref = trigger.getAttribute('href') || trigger.dataset.lightboxImage || trigger.dataset.src;
        const img = trigger.querySelector('img');
        if (!rawHref) return;
        const resolvedTrigger = trigger.tagName === 'A' ? resolveAnchorUrl(trigger, rawHref) : { internalUrl: toAbsoluteUrl(rawHref) };
        const href = resolvedTrigger.internalUrl;
        if (!(img || /\.(jpe?g|png|webp|gif|bmp|svg)(\?.*)?$/i.test(href) || trigger.hasAttribute('data-lightbox-image') || trigger.classList.contains('image-preview-trigger'))) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();

        const container = trigger.closest('.row, [class~="tw:grid"], .card, [data-lightbox-group]') || document;
        const candidates = Array.from(container.querySelectorAll('[data-lightbox-image], a.image-preview-trigger, a[data-lightbox-preview], a[href*="/attachments/"]:has(img), a.qc-evidence-preview, a[href]:has(img)'));
        const triggers = candidates.filter((item) => item.matches('[data-lightbox-image], a.image-preview-trigger, a[data-lightbox-preview], a[href*="/attachments/"]:has(img), a.qc-evidence-preview') || isAttachmentImageAnchor(item));
        const gallery = triggers.map((item) => {
            const itemRawHref = item.getAttribute('href') || item.dataset.lightboxImage || item.dataset.src;
            const itemResolved = item.tagName === 'A' && itemRawHref
                ? resolveAnchorUrl(item, itemRawHref).internalUrl
                : toAbsoluteUrl(itemRawHref);
            const itemImg = item.querySelector('img');
            return {
                src: itemResolved,
                title: item.getAttribute('title') || item.dataset.title || itemImg?.getAttribute('alt') || '',
                downloadUrl: itemResolved,
            };
        }).filter((item) => item.src);
        const idx = triggers.indexOf(trigger);
        window.AdasiLightbox?.open?.(href, trigger.getAttribute('title') || trigger.dataset.title || img?.getAttribute('alt') || '', href, gallery, idx >= 0 ? idx : 0);
    }, true);

    // Classify internal navigation clicks (bubble phase so AJAX/ServerTabs/AG Grid handlers run first).
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const anchor = event.target?.closest?.('a[href]');
        if (!anchor) return;
        if (
            anchor.hasAttribute('download')
            || anchor.getAttribute('target') === '_blank'
            || anchor.hasAttribute('data-ui-dropdown-trigger')
            || anchor.hasAttribute('data-ui-tab')
            || anchor.hasAttribute('popovertarget')
            || anchor.hasAttribute('data-ui-modal-open')
        ) {
            return;
        }

        const rawHref = anchor.getAttribute('href');
        if (!rawHref || rawHref.startsWith('#') || /^(javascript|blob):/i.test(rawHref)) return;
        if (/^(mailto|tel):/i.test(rawHref)) {
            if (!anchor.getAttribute('target')) {
                anchor.setAttribute('target', '_blank');
                anchor.setAttribute('rel', 'noopener noreferrer');
            }
            return;
        }

        const { absUrl, internalUrl, kind, wasProjected } = resolveAnchorUrl(anchor, rawHref);
        if (!isSameOriginUrl(absUrl, origin)) {
            const safeExternal = safeWebUrl(absUrl, origin);
            event.preventDefault();
            if (safeExternal) {
                window.open(safeExternal, '_blank', 'noopener,noreferrer');
            }
            return;
        }

        if (isDownloadOrBinaryUrl(internalUrl, origin)) {
            if (wasProjected && kind === TYPE_RESOURCE) {
                // Navigating an iframe directly to portal.page sends Sec-Fetch-Dest: iframe (403);
                // use the resolved internal download/binary URL instead.
                event.preventDefault();
                window.location.assign(internalUrl);
            }
            return;
        }

        if (
            kind === TYPE_RESOURCE
            || isPortalPagePath(internalUrl, origin, prefix)
            || isTopLevelOnlyUrl(internalUrl, origin, prefix)
        ) {
            event.preventDefault();
            shell.breakoutToTop(stripEmbedParam(internalUrl, origin));
            return;
        }

        // Fallback protection when an in-page server tab link reaches native navigation without preventDefault().
        if (
            anchor.hasAttribute('data-server-tab')
            || anchor.hasAttribute('data-tabs-link')
            || anchor.closest?.('[data-server-tabs-nav]')
        ) {
            if (isPortalPagePath(internalUrl, origin, prefix)) {
                event.preventDefault();
                shell.breakoutToTop(stripEmbedParam(internalUrl, origin));
                return;
            }
            if (wasProjected) {
                event.preventDefault();
                window.location.assign(appendEmbedParam(internalUrl, origin));
                return;
            }
            if (!rawHref.includes('_embed=') && !String(anchor.href || '').includes('_embed=')) {
                const embeddedHref = appendEmbedParam(internalUrl, origin);
                anchor.href = embeddedHref;
                if (typeof anchor.setAttribute === 'function') {
                    anchor.setAttribute('href', embeddedHref);
                }
            }
            return;
        }

        const linkLabel = anchor.dataset.workspaceTitle
            || anchor.getAttribute('aria-label')
            || anchor.getAttribute('title')
            || anchor.textContent?.trim()
            || '';

        const closeEnclosingOverlay = (element) => {
            const dialogEl = element?.closest?.('[data-ui-dialog]');
            const dialogName = dialogEl?.dataset?.uiDialog;
            if (dialogName) {
                window.dispatchEvent(new CustomEvent('close-ui-dialog', {
                    detail: { name: dialogName, restoreFocus: false },
                }));
            }

            const drawerEl = element?.closest?.('[data-ui-drawer]');
            const drawerName = drawerEl?.dataset?.uiDrawer;
            if (drawerName) {
                window.dispatchEvent(new CustomEvent('close-ui-drawer', {
                    detail: { name: drawerName, restoreFocus: false },
                }));
            }

            const openDialog = element?.closest?.('dialog.ui-native-dialog[open]');
            if (openDialog) {
                try {
                    window.AdasiModal?.getInstance?.(openDialog)?.hide?.() ?? openDialog.close?.();
                } catch {
                    // Best-effort cleanup when handing off to another WorkspaceShell tab.
                }
            }
        };

        if (typeof shell.handleEmbedLinkClick === 'function') {
            const clickOptions = anchor.dataset.workspaceDetailSwitch === 'true' ? { detailSwitch: true } : {};
            const outcome = shell.handleEmbedLinkClick(window, internalUrl, linkLabel, clickOptions);
            if (outcome === 'handled') {
                closeEnclosingOverlay(anchor);
                event.preventDefault();
                return;
            }
        }

        if (isPortalPagePath(internalUrl, origin, prefix)) {
            event.preventDefault();
            shell.breakoutToTop(stripEmbedParam(internalUrl, origin));
            return;
        }

        if (wasProjected) {
            // Never append _embed=1 to portal.page (SEC-07 rejects it with 403); navigate iframe to internalUrl.
            event.preventDefault();
            window.location.assign(appendEmbedParam(internalUrl, origin));
            return;
        }

        if (!anchor.href.includes('_embed=')) {
            anchor.href = appendEmbedParam(internalUrl, origin);
        }
    });

    // Keep GET filter forms embedded without losing _embed=1.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
        if (form.hasAttribute('data-managed-submit')) return;

        const method = (form.getAttribute('method') || 'get').toLowerCase();
        const actionUrl = toAbsoluteUrl(form.getAttribute('action') || window.location.href);

        if (isTopLevelOnlyUrl(actionUrl, origin, prefix) || isPortalPagePath(actionUrl, origin, prefix)) {
            form.target = '_top';
            return;
        }

        if (method === 'get' && !form.querySelector('input[name="_embed"]')) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = '_embed';
            hidden.value = '1';
            form.appendChild(hidden);
        } else if (method !== 'get') {
            shell.notifyMutation(window);
        }
    });

    // Keep async-form-submit JSON redirects embedded (or break out for top-level-only targets).
    document.addEventListener('adasi:form-success', (event) => {
        const rawTarget = event?.detail?.redirect;
        if (typeof rawTarget !== 'string' || !rawTarget) return;

        const absUrl = toAbsoluteUrl(rawTarget);
        if (!isSameOriginUrl(absUrl, origin)) return;

        const resolvedTarget = resolvePortalLinkTarget(absUrl, window);
        const cleanUrl = stripEmbedParam(resolvedTarget.internalUrl || absUrl, origin);

        if (isDownloadOrBinaryUrl(cleanUrl, origin)) {
            if (cleanUrl !== absUrl) {
                event.preventDefault();
                window.location.assign(cleanUrl);
            }
            return;
        }

        if (
            resolvedTarget.kind === TYPE_RESOURCE
            || isPortalPagePath(cleanUrl, origin, prefix)
            || isTopLevelOnlyUrl(cleanUrl, origin, prefix)
        ) {
            event.preventDefault();
            shell.breakoutToTop(cleanUrl);
            return;
        }

        const embeddedUrl = appendEmbedParam(cleanUrl, origin);
        if (embeddedUrl !== rawTarget || embeddedUrl !== absUrl) {
            event.preventDefault();
            window.location.assign(embeddedUrl);
        }
    });

    // Propagate dirty form transitions cleanly to parent tab pill.
    window.addEventListener('adasi:dirty-change', (event) => {
        shell.notifyDirty(window, Boolean(event?.detail?.dirty));
        publishFrameContext();
    });

    // Propagate AJAX mutations (`fetch`) to sibling tabs for freshness,
    // excluding read-only live calculators and preview endpoints.
    if (window.fetch) {
        const prevFetch = window.fetch.bind(window);
        window.fetch = async (input, init = {}) => {
            const method = String(init?.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
            const rawUrl = typeof input === 'string' ? input : (input instanceof Request ? input.url : '');
            const absUrl = rawUrl ? toAbsoluteUrl(rawUrl) : window.location.href;
            const response = await prevFetch(input, init);
            if (!['GET', 'HEAD', 'OPTIONS'].includes(method) && response.ok && !isNonMutatingPostUrl(absUrl, origin)) {
                shell.notifyMutation(window);
            }
            return response;
        };
    }

    // Mirror theme/density/accent changes to parent & sibling iframes cleanly.
    window.addEventListener('adasi:theme-change', (event) => {
        shell.syncPreferencesFromEmbed(window, { type: 'theme', ...(event?.detail || {}) });
    });
    ['adasi:accent-change', 'adasi:shell-change', 'adasi:density-change'].forEach((evtName) => {
        window.addEventListener(evtName, () => shell.syncPreferencesFromEmbed(window, { type: 'appearance' }));
    });
    shell.syncPreferencesFromEmbed(window, { type: 'boot' });

    // Sync ServerTabs or in-frame history updates to top shell URL cleanly.
    const rawPushState = window.history.pushState.bind(window.history);
    const rawReplaceState = window.history.replaceState.bind(window.history);

    window.history.pushState = (state, unused, url) => {
        if (!url) {
            rawPushState(state, unused, url);
            return;
        }
        const resolved = resolvePortalLinkTarget(toAbsoluteUrl(String(url)), window).internalUrl;
        if (isPortalPagePath(resolved, origin, prefix) || isTopLevelOnlyUrl(resolved, origin, prefix)) {
            rawPushState(state, unused, url);
            return;
        }
        const cleanUrl = stripEmbedParam(resolved, origin);
        rawPushState(state, unused, appendEmbedParam(cleanUrl, origin));
        if (!state?.adasiUnsaved) {
            shell.notifyEmbedNavigated(window, cleanUrl, document.title, 'replace');
        }
    };

    window.history.replaceState = (state, unused, url) => {
        if (!url) {
            rawReplaceState(state, unused, url);
            return;
        }
        const resolved = resolvePortalLinkTarget(toAbsoluteUrl(String(url)), window).internalUrl;
        if (isPortalPagePath(resolved, origin, prefix) || isTopLevelOnlyUrl(resolved, origin, prefix)) {
            rawReplaceState(state, unused, url);
            return;
        }
        const cleanUrl = stripEmbedParam(resolved, origin);
        rawReplaceState(state, unused, appendEmbedParam(cleanUrl, origin));
        if (!state?.adasiUnsaved) {
            shell.notifyEmbedNavigated(window, cleanUrl, document.title, 'replace');
        }
    };

    window.addEventListener('popstate', (event) => {
        if (!event.state?.adasiUnsaved) {
            shell.notifyEmbedNavigated(window, stripEmbedParam(window.location.href, origin), document.title, 'replace');
        }
    });

    // Dismiss floating overlays in the parent shell (and sibling embeds) without
    // interfering with clicks inside an open dropdown/select inside this frame.
    document.addEventListener('pointerdown', () => {
        shell.dismissFloatingOverlays?.({ restoreFocus: false, excludeEmbedWindow: window });
    }, true);

    // A record opens in its own tab, so the shell can load it while the pointer still rests on the link.
    const recordLink = (node) => node?.closest?.('a[data-ag-drill="true"][href], a[data-drill-link][href]') || null;
    document.addEventListener('pointerover', (event) => {
        const link = event.pointerType === 'touch' ? null : recordLink(event.target);
        if (link && !link.contains(event.relatedTarget)) shell.pointAtRecordLink?.(link);
    }, { passive: true });
    document.addEventListener('pointerout', (event) => {
        const link = recordLink(event.target);
        if (link && !link.contains(event.relatedTarget)) shell.leaveRecordLink?.();
    }, { passive: true });
    document.addEventListener('pointerdown', (event) => {
        const link = event.button === 0 ? recordLink(event.target) : null;
        if (link) shell.pointAtRecordLink?.(link, { pressed: true });
    }, { passive: true, capture: true });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            shell.dismissFloatingOverlays?.({ restoreFocus: false, excludeEmbedWindow: window });
        }
    });

    window.addEventListener('adasi:dismiss-overlays', () => {
        window.AdasiDismissDropdowns?.();
        window.AdasiCalendar?.closeActive?.();
    });

    // Disarm the parent's destructive load timeout as soon as the embed bridge initializes.
    shell.notifyEmbedBooted?.(window);
    publishFrameContext();

    // Inform outer shell only once DOM, AG Grid module loads, and boot fetches have settled.
    if (window.AdasiEmbedReadiness?.whenReady) {
        window.AdasiEmbedReadiness.whenReady().then(() => {
            publishFrameContext();
            shell.notifyEmbedReady(window);
        });
    } else {
        shell.notifyEmbedReady(window);
    }
    return shell;
}
