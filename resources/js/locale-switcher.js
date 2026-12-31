import { t } from './i18n.js';
import { isSameOriginUrl } from './async-form-submit.js';

/**
 * ADASI Portal Supplier — Server-Side No-Reload Locale Switcher
 *
 * Processes language switching ('id' | 'en') via server-side endpoints without
 * triggering a full browser reload:
 * 1. Prepares a request-scoped alternate-language render when the page permits it.
 * 2. Applies prepared text or a reversible previous translation immediately on selection.
 * 3. Serializes CSRF-protected preference writes, then commits runtime dictionaries and
 *    workspace metadata. A failed write reverses the optimistic visual changes.
 * 4. Falls back to a fresh localized HTML response while preserving form values and files.
 */

const ACTIVE_PILL_CLASSES = [
    'is-active',
    'tw:bg-surface',
    'tw:text-primary',
    'tw:font-bold',
    'tw:border',
    'tw:border-outline-strong',
];

const INACTIVE_PILL_CLASSES = [
    'tw:border-transparent',
    'tw:text-on-surface-variant',
    'tw:font-semibold',
    'tw:hover:text-on-surface',
];

const PREVIEW_TTL_MS = 15000;

const TRANSLATED_ATTRIBUTES = [
    'aria-label',
    'title',
    'placeholder',
    'data-ui-tooltip',
    'data-sidebar-tooltip',
    'data-loading-text',
    'alt',
    'data-results-template',
    'data-empty-text',
    'data-value-template',
    'data-announcement-template',
    'data-reset-text',
    'data-collapsed-text',
    'data-default-title',
    'data-default-subtitle',
    'data-label-current',
    'data-label-read-only',
    'data-label-open-detail',
    'data-label-empty-chain',
    'data-label-empty-sla',
    'data-expand-label',
    'data-collapse-label',
    'data-sidebar-group-label',
    'data-sidebar-base-label',
    'data-sidebar-pending-template',
    'data-sidebar-actions-label',
    'data-submenu-label',
    'data-chat-copy',
    'data-chat-composer-labels',
    'data-notification-copy',
    'data-shell-chrome-copy',
];

export function normalizeTargetLocale(value) {
    return String(value || '').trim().toLowerCase() === 'id' ? 'id' : 'en';
}

function setDocumentPaginationLabel(documentRef, label) {
    const docEl = documentRef?.documentElement;
    if (!docEl || !label) return;

    if (typeof docEl.setAttribute === 'function') {
        docEl.setAttribute('data-pagination-label', label);
        if (docEl.dataset && typeof docEl.dataset === 'object' && docEl.dataset.paginationLabel !== label) {
            docEl.dataset.paginationLabel = label;
        }
        return;
    }

    if (docEl.dataset && typeof docEl.dataset === 'object') {
        docEl.dataset.paginationLabel = label;
    }
}

export function applySegmentedButtonState(root, activeLocale, busy = false) {
    if (!root) return;
    const target = normalizeTargetLocale(activeLocale);

    const tracks = [
        ...(root.matches?.('.lang-toggle-track') ? [root] : []),
        ...(root.querySelectorAll?.('.lang-toggle-track') || []),
    ];

    tracks.forEach((track) => {
        if (busy) {
            track.setAttribute('aria-busy', 'true');
        } else {
            track.removeAttribute('aria-busy');
        }
    });

    const buttons = [
        ...(root.matches?.('.lang-pill-btn') ? [root] : []),
        ...(root.querySelectorAll?.('.lang-pill-btn') || []),
    ];

    buttons.forEach((btn) => {
        const rawLocale = btn.dataset?.localeOption || btn.getAttribute?.('value');
        if (!rawLocale) return;
        const btnLocale = normalizeTargetLocale(rawLocale);
        const isActive = btnLocale === target;

        if (isActive) {
            btn.classList.add(...ACTIVE_PILL_CLASSES);
            btn.classList.remove(...INACTIVE_PILL_CLASSES);
            btn.setAttribute('aria-pressed', 'true');
            btn.setAttribute('aria-disabled', 'true');
        } else {
            btn.classList.remove(...ACTIVE_PILL_CLASSES);
            btn.classList.add(...INACTIVE_PILL_CLASSES);
            btn.setAttribute('aria-pressed', 'false');
            btn.setAttribute('aria-disabled', 'false');
        }

        // Keep controls focusable (WCAG 2.2 AA) and allow rapid toggle cancellation
        if (btn.hasAttribute?.('disabled') || btn.disabled) {
            btn.removeAttribute?.('disabled');
            btn.disabled = false;
        }
    });
}

/**
 * Non-destructively morphs translated text nodes and safe accessibility/UI attributes
 * from `serverRoot` into `liveRoot` while preserving user-typed form values,
 * `<input type="file">` FileList objects, Alpine state, and event listeners.
 */
function reversibleChange(read, write, from, to) {
    return () => {
        if (read() !== from) return null;
        write(to);
        return reversibleChange(read, write, to, from);
    };
}

function reversiblePatch(operations, refresh) {
    return () => {
        const inverse = [];
        for (const operation of [...operations].reverse()) {
            const changed = operation();
            if (changed) inverse.push(changed);
        }
        refresh();
        return reversiblePatch(inverse, refresh);
    };
}

function replaceProperty(node, property, value, undo) {
    const previous = node[property];
    if (previous === value) return;
    node[property] = value;
    undo?.push(reversibleChange(() => node[property], (next) => { node[property] = next; }, value, previous));
}

function replaceAttribute(node, name, value, undo) {
    const previous = node.getAttribute?.(name);
    if (previous === value) return;
    node.setAttribute?.(name, value);
    undo?.push(reversibleChange(() => node.getAttribute?.(name), (next) => {
        if (next == null) node.removeAttribute?.(name);
        else node.setAttribute?.(name, next);
    }, value, previous));
}

function morphChildNodes(liveParent, serverParent, undo) {
    const liveChildren = Array.from(liveParent.childNodes || []);
    const serverChildren = Array.from(serverParent.childNodes || []);

    let li = 0;
    let si = 0;
    while (li < liveChildren.length && si < serverChildren.length) {
        const liveChild = liveChildren[li];
        const serverChild = serverChildren[si];

        // AdasiSelect wraps the live SELECT; the server still returns a native SELECT.
        if (liveChild.hasAttribute?.('data-adasi-select') && serverChild.tagName === 'SELECT') {
            morphDomTree(liveChild.querySelector?.('select'), serverChild, undo);
            li++;
            si++;
            continue;
        }

        if (
            liveChild.nodeType === serverChild.nodeType
            && (liveChild.nodeType !== 1 || liveChild.tagName === serverChild.tagName)
        ) {
            morphDomTree(liveChild, serverChild, undo);
            li++;
            si++;
            continue;
        }

        // Skip unmatched comment or whitespace text nodes on either side
        if (liveChild.nodeType !== 1 && serverChild.nodeType === 1) {
            li++;
            continue;
        }
        if (serverChild.nodeType !== 1 && liveChild.nodeType === 1) {
            si++;
            continue;
        }

        li++;
        si++;
    }
}

export function morphDomTree(liveRoot, serverRoot, undo = null) {
    if (!liveRoot || !serverRoot) return;

    if (liveRoot.nodeType === 3 && serverRoot.nodeType === 3) {
        replaceProperty(liveRoot, 'nodeValue', serverRoot.nodeValue, undo);
        return;
    }

    if (liveRoot.nodeType !== 1 || serverRoot.nodeType !== 1) return;
    if (liveRoot.tagName !== serverRoot.tagName) return;
    if (liveRoot.matches?.('[data-locale-ignore], [data-adasi-ag-grid-viewport], script, style, svg, canvas, iframe')) return;
    const liveId = liveRoot.getAttribute?.('id');
    const serverId = serverRoot.getAttribute?.('id');
    if (liveId && serverId && liveId !== serverId) return;

    // 1. Sync translated attributes from allowlist
    const attributes = serverRoot.getAttributeNames?.()?.filter((name) => TRANSLATED_ATTRIBUTES.includes(name)) || TRANSLATED_ATTRIBUTES;
    for (const attr of attributes) {
        const serverVal = serverRoot.getAttribute?.(attr);
        if (serverVal !== null && serverVal !== undefined) {
            if (liveRoot.getAttribute?.(attr) !== serverVal) {
                replaceAttribute(liveRoot, attr, serverVal, undo);
            }
        }
    }

    if (liveRoot.hasAttribute?.('data-ui-stashed-title') || liveRoot.hasAttribute?.('data-ui-tooltip-stashed')) {
        const nextTooltip = serverRoot.getAttribute?.('data-ui-tooltip') ?? serverRoot.getAttribute?.('title');
        if (nextTooltip) {
            if (liveRoot.hasAttribute?.('data-ui-tooltip')) replaceAttribute(liveRoot, 'data-ui-tooltip', nextTooltip, undo);
            if (liveRoot.hasAttribute?.('data-ui-stashed-title')) {
                replaceAttribute(liveRoot, 'data-ui-stashed-title', nextTooltip, undo);
            }
        }
    }

    // 2. Preserve live form control states
    const tag = liveRoot.tagName.toUpperCase();
    if (tag === 'INPUT') {
        const type = String(liveRoot.getAttribute?.('type') || liveRoot.type || 'text').toLowerCase();
        if (['submit', 'button', 'reset'].includes(type)) {
            const serverVal = serverRoot.getAttribute?.('value') ?? serverRoot.value;
            if (serverVal !== null && serverVal !== undefined) {
                replaceProperty(liveRoot, 'value', serverVal, undo);
                replaceAttribute(liveRoot, 'value', serverVal, undo);
            }
        }
        return;
    }

    if (tag === 'TEXTAREA') {
        return;
    }

    if (tag === 'SELECT') {
        const serverOptions = serverRoot.querySelectorAll?.('option') || [];
        const optionTextByValue = new Map();
        serverOptions.forEach((opt) => {
            const val = opt.getAttribute?.('value') ?? opt.value ?? '';
            optionTextByValue.set(String(val), opt.textContent);
        });

        const liveOptions = liveRoot.querySelectorAll?.('option') || [];
        liveOptions.forEach((opt) => {
            const val = String(opt.getAttribute?.('value') ?? opt.value ?? '');
            if (optionTextByValue.has(val)) {
                const nextText = optionTextByValue.get(val);
                if (opt.textContent !== nextText) {
                    replaceProperty(opt, 'textContent', nextText, undo);
                }
            }
        });
        return;
    }

    // 3. Walk child nodes with resilient alignment
    morphChildNodes(liveRoot, serverRoot, undo);
}

export function bootLocaleSwitcher(windowRef = globalThis.window, documentRef = globalThis.document) {
    if (!windowRef || !documentRef) return null;

    let activeController = null;
    let activeTargetLocale = null;
    let requestSequence = 0;
    let announceTimer = null;
    let preview = null;
    let previewGeneration = 0;
    let persistence = Promise.resolve();
    let optimisticUndo = null;
    let pendingVisual = null;
    let reverseVisual = null;

    function morphRegions(parsedDoc, undo = null) {
        const regions = [
            '.ui-skip-link', 'nav.top-navbar', '#sidebar', '#chatDrawer', '.workspace-sessionbar',
            '#main-content', '.auth-shell', '#adasi-smart-panel', '#adasiImageLightbox',
            '#shellRightRail', '#shellStatusBar', '#shellUtilityDrawer',
        ];
        for (const selector of regions) {
            morphDomTree(documentRef.querySelector?.(selector), parsedDoc.querySelector?.(selector), undo);
        }
        if (undo) {
            for (const grid of windowRef.AdasiAgGrid?.getAll?.() || []) {
                const revert = grid.previewLocale?.(parsedDoc);
                if (revert) undo.push(revert);
            }
        }
    }

    function previewVisualLocale(locale, prepared = null) {
        if (!prepared && preview?.locale === locale && preview.url === windowRef.location?.href
            && Date.now() - preview.started < PREVIEW_TTL_MS) prepared = preview.value;
        const url = windowRef.location?.href;
        const oldLocale = normalizeTargetLocale(documentRef.documentElement?.lang);
        let rollback;
        if (prepared?.parsedDoc) {
            const changes = [];
            morphRegions(prepared.parsedDoc, changes);
            rollback = reversiblePatch(changes, () => windowRef.AdasiTooltip?.refresh?.(documentRef));
        } else if (reverseVisual?.locale === locale && reverseVisual.url === url && Date.now() - reverseVisual.created < PREVIEW_TTL_MS) {
            rollback = reverseVisual.patch();
        } else {
            return null;
        }
        const attempt = { locale, oldLocale, url, rollback };
        pendingVisual = attempt;
        return () => {
            if (pendingVisual !== attempt) return;
            attempt.rollback();
            pendingVisual = null;
        };
    }

    function commitVisualLocale(locale) {
        if (pendingVisual?.locale !== locale) return;
        reverseVisual = { locale: pendingVisual.oldLocale, url: pendingVisual.url, created: Date.now(), patch: pendingVisual.rollback };
        pendingVisual = null;
    }

    const isShell = () => documentRef.documentElement?.dataset?.workspaceShell === 'true';
    const endpointFor = () => documentRef.querySelector?.('form[data-locale-switcher]')?.getAttribute?.('action')
        || `${windowRef.location?.origin || ''}${windowRef.AdasiPortal?.basePath || ''}/locale`;

    function clearPreview() {
        preview?.controller.abort();
        preview = null;
        previewGeneration++;
    }

    function prepareLocale(targetLocale, { actionUrl = null } = {}) {
        const locale = normalizeTargetLocale(targetLocale);
        const url = windowRef.location?.href;
        if (activeController || documentRef.documentElement?.dataset?.localePreview !== 'true'
            || !url || !windowRef.DOMParser || !isSameOriginUrl(url, windowRef.location?.origin)) return null;
        if (locale === normalizeTargetLocale(documentRef.documentElement?.lang)) return null;
        if (preview?.locale === locale && preview.url === url && Date.now() - preview.started < PREVIEW_TTL_MS) return preview.promise;
        clearPreview();

        const controller = new AbortController();
        const entry = { locale, url, controller, started: Date.now(), value: null };
        const shell = isShell();
        const requestUrl = shell ? new URL(actionUrl || endpointFor(), url) : new URL(url);
        if (!isSameOriginUrl(requestUrl.href, windowRef.location?.origin)) return null;
        if (shell) {
            requestUrl.searchParams.set('include_shell', '1');
        }
        entry.promise = (async () => {
            try {
                const response = await windowRef.fetch(requestUrl.href, {
                    credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: {
                        Accept: shell ? 'application/json' : 'text/html, application/xhtml+xml',
                        'X-Adasi-Locale-Refresh': '1',
                        'X-Adasi-Locale-Preview': locale,
                    },
                });
                if (!response.ok || response.redirected || response.headers?.get('X-Adasi-Locale-Preview') !== locale) return null;
                const payload = shell ? await response.json() : {};
                const html = shell ? payload.shell_html : await response.text();
                if (typeof html !== 'string' || !html || controller.signal.aborted) return null;
                const parsedDoc = new windowRef.DOMParser().parseFromString(html, 'text/html');
                if (parsedDoc.documentElement?.lang !== locale || (shell && payload.locale !== locale)) return null;
                entry.value = { ...payload, parsedDoc };
                return entry.value;
            } catch {
                return null;
            }
        })();
        preview = entry;
        const generation = previewGeneration;
        return entry.promise.then((prepared) => generation === previewGeneration && entry.url === windowRef.location?.href ? prepared : null);
    }

    function takePreview(locale) {
        const entry = preview;
        if (!entry || entry.locale !== locale || entry.url !== windowRef.location?.href || Date.now() - entry.started >= PREVIEW_TTL_MS) {
            clearPreview();
            return null;
        }
        preview = null;
        // Never overlap an unfinished speculative page GET with a session mutation.
        const generation = previewGeneration;
        return entry.promise.then((prepared) => generation === previewGeneration && entry.url === windowRef.location?.href ? prepared : null);
    }

    function scheduleWarm() {
        if (documentRef.documentElement?.dataset?.workspaceEmbed === 'true') return;
        const warm = () => {
            if (documentRef.visibilityState === 'hidden' || !documentRef.querySelector?.('form[data-locale-switcher], [data-locale-option]')) return;
            const locale = normalizeTargetLocale(documentRef.documentElement?.lang) === 'en' ? 'id' : 'en';
            prepareLocale(locale);
        };
        if (windowRef.requestIdleCallback) windowRef.requestIdleCallback(warm, { timeout: 1500 });
        else windowRef.setTimeout?.(warm, 1000);
    }

    function announceLocaleSwitch(resolvedLocale) {
        const languageName = resolvedLocale === 'id' ? 'Bahasa Indonesia' : 'English';
        const translatedMsg = t('js.locale.switched', { language: languageName });
        const message = translatedMsg && translatedMsg !== 'js.locale.switched'
            ? translatedMsg
            : `Language switched to ${languageName}.`;

        if (typeof documentRef.ariaNotify === 'function') {
            try {
                documentRef.ariaNotify(message, { priority: 'normal' });
                return;
            } catch {
                // Fall back to polite live region below.
            }
        }

        if (typeof documentRef.createElement !== 'function' || !documentRef.body?.appendChild) {
            return;
        }

        let announcer = documentRef.getElementById?.('adasi-locale-announcer');
        if (!announcer) {
            announcer = documentRef.createElement('div');
            announcer.id = 'adasi-locale-announcer';
            announcer.className = 'tw:sr-only';
            announcer.setAttribute('role', 'status');
            announcer.setAttribute('aria-live', 'polite');
            announcer.setAttribute('aria-atomic', 'true');
            documentRef.body.appendChild(announcer);
        }

        if (announceTimer) {
            clearTimeout(announceTimer);
            announceTimer = null;
        }
        announcer.textContent = '';
        announceTimer = setTimeout(() => {
            announceTimer = null;
            announcer.textContent = message;
        }, 40);
    }

    function syncLocaleDictionaries({
        i18n = null,
        datatables = null,
        session_copy = null,
        pagination_label = null,
    } = {}) {
        if (i18n) {
            windowRef.AdasiI18n?.setPayload?.(i18n);
        }
        if (session_copy && windowRef.AdasiSession?.copy) {
            Object.assign(windowRef.AdasiSession.copy, session_copy);
        }
        if (pagination_label) {
            setDocumentPaginationLabel(documentRef, pagination_label);
        }
        windowRef.AdasiServerTabs?.invalidateCache?.();
    }

    async function performLocaleSync({
        locale,
        i18n = null,
        datatables = null,
        session_copy = null,
        pagination_label = null,
        shell_html = null,
        parsedDoc = null,
        workspace_config = null,
        signal = null,
        seq = requestSequence,
        restoreFocusTrigger = null,
        wasDirtyBeforeSwitch = Boolean(windowRef.AdasiUnsaved?.isDirty?.()),
        announce = false,
    }) {
        const resolvedLocale = normalizeTargetLocale(locale);

        // Resolve server-rendered HTML: use inline shell_html (single-RTT) when present, otherwise fetch current page
        const currentUrl = windowRef.location?.href;

        if (!parsedDoc && shell_html && typeof windowRef.DOMParser === 'function') {
            parsedDoc = new windowRef.DOMParser().parseFromString(shell_html, 'text/html');
        } else if (!parsedDoc &&
            currentUrl
            && isSameOriginUrl(currentUrl, windowRef.location?.origin)
            && typeof windowRef.DOMParser === 'function'
        ) {
            const pageResponse = await windowRef.fetch(currentUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                signal,
                headers: {
                    Accept: 'text/html, application/xhtml+xml',
                    'X-Adasi-Locale-Refresh': '1',
                },
            });

            if (
                pageResponse?.ok
                && !pageResponse.redirected
                && (!pageResponse.url || isSameOriginUrl(pageResponse.url, windowRef.location?.origin))
            ) {
                const htmlText = await pageResponse.text();
                if (seq !== requestSequence) {
                    return { ok: false, locale: resolvedLocale, title: documentRef.title || '', document: null };
                }
                parsedDoc = new windowRef.DOMParser().parseFromString(htmlText, 'text/html');
            } else {
                throw new Error('Localized page could not be rendered');
            }
        }

        if (seq !== requestSequence || signal?.aborted) return { ok: false, locale: resolvedLocale };
        if (parsedDoc?.documentElement?.lang && normalizeTargetLocale(parsedDoc.documentElement.lang) !== resolvedLocale) {
            throw new Error('Localized page language does not match');
        }
        // Publish the dictionary and DOM together only after the correct render is available.
        const previousLocale = normalizeTargetLocale(documentRef.documentElement?.lang);
        syncLocaleDictionaries({ i18n, datatables, session_copy, pagination_label });
        if (documentRef.documentElement) documentRef.documentElement.lang = resolvedLocale;

        if (parsedDoc) {
            if (parsedDoc.title) {
                documentRef.title = parsedDoc.title;
            }
            const nextPaginationLabel = pagination_label
                || parsedDoc.documentElement?.dataset?.paginationLabel
                || parsedDoc.documentElement?.getAttribute?.('data-pagination-label');
            if (nextPaginationLabel) {
                setDocumentPaginationLabel(documentRef, nextPaginationLabel);
            }

            if (!pendingVisual && previousLocale !== resolvedLocale) {
                const changes = [];
                morphRegions(parsedDoc, changes);
                pendingVisual = { locale: resolvedLocale, oldLocale: previousLocale, url: currentUrl, rollback: reversiblePatch(changes, () => windowRef.AdasiTooltip?.refresh?.(documentRef)) };
            } else {
                morphRegions(parsedDoc);
            }

            windowRef?.AdasiTooltip?.refresh?.(documentRef);

            // Reset notification dropdown summary container if idle/loaded so next open fetches in new locale
            const notifContainer = documentRef.querySelector?.('[data-notification-summary-container]');
            const serverNotifContainer = parsedDoc.querySelector?.('[data-notification-summary-container]');
            if (notifContainer && notifContainer.dataset?.notificationSummaryState === 'loaded') {
                notifContainer.dataset.notificationSummaryState = 'idle';
                if (serverNotifContainer) {
                    notifContainer.textContent = serverNotifContainer.textContent.trim();
                }
            }
        }

        // Keep clean forms clean after <option> label text morphing
        if (!wasDirtyBeforeSwitch) {
            windowRef.AdasiUnsaved?.resetSnapshot?.();
        }

        // Settle segmented button state & optionally restore focus to active language option in same track
        applySegmentedButtonState(documentRef, resolvedLocale, false);

        if (restoreFocusTrigger) {
            const track = restoreFocusTrigger.closest?.('.lang-toggle-track');
            const selector = `.lang-pill-btn[data-locale-option="${resolvedLocale}"], .lang-pill-btn[value="${resolvedLocale}"]`;
            const activeBtn = track?.querySelector?.(selector) || documentRef.querySelector?.(selector);
            activeBtn?.focus?.({ preventScroll: true });
        }

        if (announce) {
            announceLocaleSwitch(resolvedLocale);
        }
        commitVisualLocale(resolvedLocale);

        // Notify Alpine & shell components (workspace shell, embeds, wizards, forms)
        const EventCtor = windowRef.CustomEvent || globalThis.CustomEvent;
        if (typeof EventCtor === 'function') {
            windowRef.dispatchEvent?.(
                new EventCtor('adasi:locale-changed', {
                    detail: {
                        locale: resolvedLocale,
                        i18n: i18n || null,
                        datatables: datatables || null,
                        session_copy: session_copy || null,
                        pagination_label: pagination_label || null,
                        workspace_config: workspace_config || null,
                        document: parsedDoc,
                    },
                }),
            );
        }

        return {
            ok: true,
            locale: resolvedLocale,
            title: parsedDoc?.title || documentRef.title || '',
            document: parsedDoc,
        };
    }

    async function syncLocaleInPlace({
        locale,
        i18n = null,
        datatables = null,
        session_copy = null,
        pagination_label = null,
    } = {}) {
        const resolvedLocale = normalizeTargetLocale(
            locale || documentRef.documentElement?.lang || windowRef.AdasiI18n?.locale || 'en',
        );

        if (activeController) {
            activeController.abort();
        }
        optimisticUndo?.();
        optimisticUndo = null;
        const controller = new AbortController();
        activeController = controller;
        activeTargetLocale = resolvedLocale;
        const seq = ++requestSequence;

        try {
            const prepared = await takePreview(resolvedLocale);
            if (seq !== requestSequence) return { ok: false, aborted: true, locale: resolvedLocale };
            return await performLocaleSync({
                locale: resolvedLocale,
                i18n,
                datatables,
                session_copy,
                pagination_label,
                parsedDoc: prepared?.parsedDoc || null,
                signal: controller.signal,
                seq,
            });
        } catch (error) {
            if (seq === requestSequence && pendingVisual?.locale === resolvedLocale) {
                pendingVisual.rollback();
                pendingVisual = null;
            }
            if (error?.name === 'AbortError') {
                return { ok: false, aborted: true, locale: resolvedLocale, title: documentRef.title || '', document: null };
            }
            return { ok: false, error, locale: resolvedLocale, title: documentRef.title || '', document: null };
        } finally {
            if (activeController === controller) {
                activeController = null;
                activeTargetLocale = null;
            }
        }
    }

    async function switchLocale(targetLocale, { actionUrl = null, triggerElement = null } = {}) {
        const nextLocale = normalizeTargetLocale(targetLocale);
        const currentLocale = normalizeTargetLocale(
            documentRef.documentElement?.lang || windowRef.AdasiI18n?.locale || 'en',
        );

        if (activeController && activeTargetLocale === nextLocale) {
            return true;
        }

        if (nextLocale === currentLocale && !activeController) {
            applySegmentedButtonState(documentRef, nextLocale, false);
            return true;
        }

        if (activeController) {
            activeController.abort();
        }
        optimisticUndo?.();
        optimisticUndo = null;
        const controller = new AbortController();
        activeController = controller;
        activeTargetLocale = nextLocale;
        const seq = ++requestSequence;

        // 1. Optimistic UI state
        applySegmentedButtonState(documentRef, nextLocale, true);

        const form = documentRef.querySelector?.('form[data-locale-switcher]');
        const endpoint = actionUrl
            || form?.getAttribute?.('action')
            || `${windowRef.location?.origin || ''}${windowRef.AdasiPortal?.basePath || ''}/locale`;
        const csrfToken = form?.querySelector?.('input[name="_token"]')?.value
            || documentRef.querySelector?.('meta[name="csrf-token"]')?.content
            || '';

        const isWorkspaceShell = documentRef.documentElement?.dataset?.workspaceShell === 'true'
            || documentRef.documentElement?.getAttribute?.('data-workspace-shell') === 'true';

        const wasDirtyBeforeSwitch = Boolean(windowRef.AdasiUnsaved?.isDirty?.());

        try {
            let undoPage = previewVisualLocale(nextLocale);
            const undoFrame = windowRef.AdasiWorkspaceShell?.previewActiveLocale?.(nextLocale);
            optimisticUndo = () => { undoPage?.(); undoFrame?.(); };
            const prepared = await takePreview(nextLocale);
            if (seq !== requestSequence) return false;
            if (!undoPage) undoPage = previewVisualLocale(nextLocale, prepared);
            // Serialize writes: aborting fetch cannot undo a preference already committed on the server.
            const save = persistence.then(async () => {
                if (seq !== requestSequence) return null;
                const postResponse = await windowRef.fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                    body: JSON.stringify({
                        locale: nextLocale,
                        return_to: `${windowRef.location?.pathname || '/'}${windowRef.location?.search || ''}`,
                        ...(isWorkspaceShell && prepared ? { persist_only: true } : isWorkspaceShell ? { include_shell: true } : {}),
                    }),
                });

                if (!postResponse || !postResponse.ok) {
                    const err = new Error(`Locale switch failed with HTTP ${postResponse?.status || 'unknown'}`);
                    err.status = postResponse?.status || 0;
                    throw err;
                }

                return postResponse.json();
            });
            persistence = save.catch(() => {});
            const saved = await save;
            if (seq !== requestSequence) return false;
            const payload = { ...prepared, ...saved };

            const result = await performLocaleSync({
                locale: payload?.locale || nextLocale,
                i18n: payload?.i18n || null,
                datatables: payload?.datatables || null,
                session_copy: payload?.session_copy || null,
                pagination_label: payload?.pagination_label || null,
                shell_html: payload?.shell_html || null,
                parsedDoc: payload?.parsedDoc || null,
                workspace_config: payload?.workspace_config || null,
                signal: controller.signal,
                seq,
                restoreFocusTrigger: triggerElement,
                wasDirtyBeforeSwitch,
                announce: true,
            });

            if (result?.ok) {
                optimisticUndo = null;
                scheduleWarm();
            }
            return Boolean(result?.ok);
        } catch (error) {
            if (error?.name === 'AbortError') {
                return false;
            }
            if (seq === requestSequence) {
                optimisticUndo?.();
                optimisticUndo = null;
                applySegmentedButtonState(documentRef, currentLocale, false);
                const isAuthFailure = error?.status === 401 || error?.status === 419;
                if (!isAuthFailure || !windowRef.AdasiSessionSync) {
                    const dedicatedMsg = t('js.locale.switch_failed');
                    const toastMsg = dedicatedMsg && dedicatedMsg !== 'js.locale.switch_failed'
                        ? dedicatedMsg
                        : t('js.async_form.failed');
                    windowRef.AdasiToast?.error?.(toastMsg);
                }
            }
            return false;
        } finally {
            if (activeController === controller) {
                activeController = null;
                activeTargetLocale = null;
            }
        }
    }

    documentRef.addEventListener?.('submit', (event) => {
        const form = event.target;
        if (!form || typeof form.matches !== 'function' || !form.matches('form[data-locale-switcher]')) {
            return;
        }
        if (typeof windowRef.fetch !== 'function') return;

        event.preventDefault();
        const submitter = event.submitter
            || form.querySelector?.('button[name="locale"][aria-pressed="false"], button[name="locale"]:not([aria-disabled="true"]):not([disabled])');
        const targetLocale = submitter?.value || submitter?.dataset?.localeOption;
        if (!targetLocale) return;

        switchLocale(targetLocale, {
            actionUrl: form.getAttribute('action'),
            triggerElement: submitter,
        });
    });

    const warm = (event) => {
        const option = event.target?.closest?.('[data-locale-option], .lang-pill-btn');
        if (!option) return;
        prepareLocale(option.dataset?.localeOption || option.value);
    };
    documentRef.addEventListener?.('pointerover', warm);
    documentRef.addEventListener?.('focusin', warm);
    const invalidatePreview = () => { clearPreview(); reverseVisual = null; };
    documentRef.addEventListener?.('adasi:server-tabs:updated', invalidatePreview);
    documentRef.addEventListener?.('adasi:server-tabs:before-swap', invalidatePreview);
    windowRef.addEventListener?.('pagehide', invalidatePreview);
    if (documentRef.readyState === 'complete') scheduleWarm();
    else windowRef.addEventListener?.('load', scheduleWarm, { once: true });

    const api = Object.freeze({
        switchLocale,
        prepareLocale,
        previewVisualLocale,
        syncLocaleInPlace,
        syncLocaleDictionaries,
        applySegmentedButtonState,
        morphDomTree,
    });

    windowRef.AdasiLocaleSwitcher = api;
    return api;
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    bootLocaleSwitcher(window, document);
}

