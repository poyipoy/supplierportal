import { t } from './i18n.js';
import { replaceWithSanitizedServerFragment } from './dom-sanitize.js';
import { setTableBusy } from './adasi-loader.js';
import { resolveContextUrl } from './portal-context-url.js';
import { activePortalContextLinks } from './portal-link-resolver.js';

export function resolveInternalServerTabUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || !rawUrl.includes('favoriteContext=')) {
        return rawUrl;
    }
    const contextLinks = activePortalContextLinks();
    if (!contextLinks?.enabled) {
        return rawUrl;
    }
    const origin = typeof window !== 'undefined' && window.location?.origin
        ? window.location.origin
        : 'http://localhost';
    const resolved = resolveContextUrl(rawUrl, origin, contextLinks);
    return resolved?.internalUrl || rawUrl;
}

function applyServerFragment(target, rawHtml) {
    if (!target) return;
    if (typeof DOMParser === 'function' && typeof target.replaceChildren === 'function') {
        replaceWithSanitizedServerFragment(target, rawHtml);
        return;
    }
    target.innerHTML = sanitizeServerFragment(rawHtml);
}

function clearContainer(target) {
    if (!target) return;
    if (typeof target.replaceChildren === 'function') {
        target.replaceChildren();
    } else {
        target.innerHTML = '';
    }
}
/**
 * AdasiServerTabs — Reusable server-side AJAX tab/filter/pagination controller.
 *
 * Intercepts tab link clicks, filter form submissions, and pagination clicks
 * inside a designated container. Fetches rendered HTML fragments from the server,
 * swaps the table container content, updates metric badges and tab active states,
 * and synchronizes the browser URL via the History API.
 *
 * Features:
 * - Optimistic tab active-state (instant visual feedback on click)
 * - In-memory fragment cache (0ms on revisit, 5-minute TTL)
 * - Speculative hover/touch prefetch (60ms debounce)
 * - Cache invalidation on form submit and reset
 *
 * Usage (in Blade @push('scripts')):
 *   AdasiServerTabs.init('#drpPaidContainer', {
 *       onUpdated: () => { /* re-bind checkboxes, etc. *\/ },
 *   });
 */

const instances = new Map();

// ─── In-Memory Fragment Cache ─────────────────────────────────────────────
const CACHE_TTL_MS = 5 * 60 * 1000; // 5 minutes
const fragmentCache = new Map(); // normalized url → { html, tab, metrics, data, timestamp }

function normalizeCacheUrl(rawUrl) {
    if (typeof rawUrl !== 'string' || !rawUrl.includes('_embed=')) {
        return rawUrl;
    }
    const hashIdx = rawUrl.indexOf('#');
    const beforeHash = hashIdx >= 0 ? rawUrl.slice(0, hashIdx) : rawUrl;
    const hashPart = hashIdx >= 0 ? rawUrl.slice(hashIdx) : '';
    const qIdx = beforeHash.indexOf('?');
    if (qIdx === -1) return rawUrl;
    const base = beforeHash.slice(0, qIdx);
    const params = new URLSearchParams(beforeHash.slice(qIdx + 1));
    params.delete('_embed');
    const qs = params.toString();
    const rebuilt = qs ? `${base}?${qs}` : base;
    return `${rebuilt}${hashPart}`;
}

function cacheGet(url, ttlMs = CACHE_TTL_MS) {
    if (ttlMs <= 0) return null;
    const key = normalizeCacheUrl(url);
    const entry = fragmentCache.get(key);
    if (!entry) return null;
    if (Date.now() - entry.timestamp > ttlMs) {
        fragmentCache.delete(key);
        return null;
    }
    return entry;
}

function cacheSet(url, data) {
    fragmentCache.set(normalizeCacheUrl(url), {
        html: data.html,
        tab: data.tab,
        metrics: data.metrics,
        openOverpaymentsCount: data.openOverpaymentsCount,
        url: data.url,
        data,
        timestamp: Date.now(),
    });
}

function cacheInvalidateForTab(tabName) {
    for (const [url, entry] of fragmentCache) {
        if (entry.tab === tabName) {
            fragmentCache.delete(url);
        }
    }
}

function cacheInvalidateAll() {
    fragmentCache.clear();
}

// Work queues (audits, registrations, claims…) change under other users' hands, so a page can ask for a shorter TTL.
function cacheTtlFor(state) {
    return state.options?.cacheTtlMs ?? CACHE_TTL_MS;
}

// ─── Prefetch Tracking ───────────────────────────────────────────────────
const prefetchControllers = new Map(); // normalized URL -> AbortController

function abortAllPrefetches() {
    for (const controller of prefetchControllers.values()) {
        controller?.abort?.();
    }
    prefetchControllers.clear();
}

// X-Adasi-Server-Tabs lets a controller tell a fragment request apart from an AG Grid or other XHR on the same URL.
const FRAGMENT_REQUEST_HEADERS = Object.freeze({
    'X-Requested-With': 'XMLHttpRequest',
    'Accept': 'application/json',
    'X-Adasi-Server-Tabs': '1',
});

/**
 * @param {string} containerSelector — CSS selector for the outermost wrapper.
 * @param {Object} [options]
 * @param {Function} [options.onUpdated] — called after DOM swap completes.
 */
function init(containerSelector, options = {}) {
    const container = document.querySelector(containerSelector);
    if (!container) {
        window.AdasiDebug?.warn(`[AdasiServerTabs] Container not found: ${containerSelector}`);
        return;
    }

    // Prevent double-init on the same container, but merge any new options
    if (instances.has(containerSelector)) {
        const existing = instances.get(containerSelector);
        if (options && Object.keys(options).length > 0) {
            existing.options = Object.assign(existing.options || {}, options);
            configureManagedHistory(existing, containerSelector);
        }
        return existing;
    }

    const state = {
        container,
        abortController: null,
        activeForm: null,
        activeBusyHost: null,
        activeBusyMode: 'region',
        options,
        previousTab: null, // For optimistic rollback
        navigationSequence: 0,
        historyIndex: null,
        viewIndex: null,
        restoringHistory: false,
        pendingHistoryError: null,
        initialContentHtml: container.hasAttribute('data-mmt-satellite')
            ? (container.querySelector('[data-server-tabs-content]')?.innerHTML ?? '')
            : '',
    };

    instances.set(containerSelector, state);

    // --- Tab click delegation ---
    container.addEventListener('click', (e) => {
        const retryBtn = e.target.closest('[data-mmt-retry-url]');
        if (retryBtn) {
            e.preventDefault();
            const rawRetryUrl = retryBtn.getAttribute('data-mmt-retry-url');
            const retryUrl = rawRetryUrl ? resolveInternalServerTabUrl(rawRetryUrl) : '';
            if (retryUrl) {
                fetchAndSwap(state, retryUrl, false);
            }
            return;
        }

        const tabLink = e.target.closest('[data-server-tab]');
        if (tabLink) {
            e.preventDefault();
            const rawUrl = tabLink.getAttribute('href') || tabLink.dataset.serverTab;
            const url = rawUrl ? resolveInternalServerTabUrl(rawUrl) : null;
            if (url) {
                // Optimistic: record previous tab and immediately update visual state
                const currentActive = container.querySelector('[data-server-tab][aria-current="page"]');
                state.previousTab = currentActive?.dataset.tabName || null;
                const targetTab = tabLink.dataset.tabName;
                if (targetTab) {
                    updateTabActiveStates(container, targetTab);
                }
                fetchAndSwap(state, url, true, null, null, { preserveScroll: true });
            }
            return;
        }

        // --- Filter reset & chip removal link delegation (inside swapped content only) ---
        const resetLink = e.target.closest('[data-server-tabs-reset]');
        if (resetLink && resetLink.closest?.('[data-server-tabs-content]')) {
            if (e.defaultPrevented || (e.button !== undefined && e.button !== 0) || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
                return;
            }
            const rawUrl = resetLink.getAttribute('href');
            const url = rawUrl ? resolveInternalServerTabUrl(rawUrl) : null;
            if (url) {
                e.preventDefault();
                const hiddenTab = container.querySelector('[data-server-tabs-form] input[name="tab"]');
                const activeTabName = hiddenTab?.value
                    || container.querySelector('[data-server-tab][aria-current="page"]')?.dataset.tabName;
                if (activeTabName) {
                    cacheInvalidateForTab(activeTabName);
                } else {
                    cacheInvalidateAll();
                }
                fetchAndSwap(state, url, true, null, null, { preserveScroll: true });
            }
            return;
        }

        // --- Pagination link delegation ---
        const pageLink = e.target.closest('.pagination a');
        if (pageLink) {
            e.preventDefault();
            const rawUrl = pageLink.getAttribute('href');
            const url = rawUrl ? resolveInternalServerTabUrl(rawUrl) : null;
            if (url) fetchAndSwap(state, url, true, null, null, { preserveScroll: false });
        }
    });

    // --- Filter form submission interception (delegated) ---
    container.addEventListener('submit', (e) => {
        const form = e.target.closest('[data-server-tabs-form]');
        if (form && !form.hasAttribute('data-managed-submit')) {
            e.preventDefault();
            const formData = new FormData(form);
            const params = new URLSearchParams(formData);
            const rawActionUrl = form.getAttribute('action') || window.location.pathname;
            const actionUrl = resolveInternalServerTabUrl(rawActionUrl);
            const sep = actionUrl.includes('?') ? '&' : '?';
            const queryString = params.toString();
            const url = queryString ? `${actionUrl}${sep}${queryString}` : actionUrl;

            // Invalidate cache for the current tab on filter submission
            const hiddenTab = form.querySelector('input[name="tab"]');
            if (hiddenTab && hiddenTab.value) {
                cacheInvalidateForTab(hiddenTab.value);
            } else {
                // If no tab input, invalidate all cache for safety
                cacheInvalidateAll();
            }

            fetchAndSwap(state, url, true, null, form);
        }
    });

    // --- Invalidate tab cache on date range commit ---
    container.addEventListener('adasi:date-range-commit', () => {
        const activeTab = container.querySelector('[data-server-tab][aria-current="page"]')?.dataset.tabName;
        if (activeTab) {
            cacheInvalidateForTab(activeTab);
        }
    });

    // --- Speculative hover/touch prefetch ---
    let prefetchTimer = null;
    container.addEventListener('pointerenter', (e) => {
        if (state.options.prefetch === false || cacheTtlFor(state) <= 0) return;
        const tabLink = e.target.closest('[data-server-tab]');
        if (!tabLink) return;

        const rawUrl = tabLink.getAttribute('href') || tabLink.dataset.serverTab;
        const url = rawUrl ? resolveInternalServerTabUrl(rawUrl) : null;
        if (!url) return;

        // Don't prefetch if already cached or already fetching
        if (cacheGet(url, cacheTtlFor(state)) || prefetchControllers.has(normalizeCacheUrl(url))) return;

        // 60ms debounce to avoid prefetching on accidental hover-through
        clearTimeout(prefetchTimer);
        prefetchTimer = setTimeout(() => {
            speculativePrefetch(url, cacheTtlFor(state));
        }, 60);
    }, true);

    container.addEventListener('pointerleave', (e) => {
        const tabLink = e.target.closest('[data-server-tab]');
        if (tabLink) {
            clearTimeout(prefetchTimer);
        }
    }, true);

    window.addEventListener('adasi:server-tabs:history-guard', (event) => {
        if (event.detail?.selector === containerSelector && Number.isInteger(event.detail.index)) {
            state.historyIndex = event.detail.index;
        }
    });

    // --- Browser back/forward (popstate) ---
    window.addEventListener('popstate', async (e) => {
        if (e.state && e.state._serverTabs === containerSelector) {
            if (state.restoringHistory) {
                state.restoringHistory = false;
                const error = state.pendingHistoryError;
                state.pendingHistoryError = null;
                if (error) state.options.onError?.(error);
                return;
            }
            const previousIndex = state.historyIndex;
            const targetIndex = e.state._serverTabsIndex;
            const targetView = e.state._serverTabsView ?? targetIndex;
            // The existing unsaved guard adds a same-URL entry. Preserve that exit guard,
            // but skip it after the workspace has asked whether to keep the form.
            if (state.options.managedHistory && Number.isInteger(targetIndex) && targetView === state.viewIndex) {
                const direction = Math.sign(targetIndex - previousIndex) || (e.state.adasiUnsaved ? 1 : -1);
                // Forward can reach a terminal guard with no following entry; it changes no view.
                if (direction > 0) {
                    state.historyIndex = targetIndex;
                    return;
                }
                const allowed = typeof state.options.beforeNavigate === 'function'
                    ? await state.options.beforeNavigate(window.location.href, { pushHistory: false }) : true;
                if (allowed === false) state.restoringHistory = true;
                window.history.go(allowed === false ? -direction : direction);
                return;
            }
            const loaded = await fetchAndSwap(state, resolveInternalServerTabUrl(window.location.href), false, targetIndex);
            if (!loaded && state.options.managedHistory && Number.isInteger(targetIndex) && previousIndex !== targetIndex) {
                state.restoringHistory = true;
                window.history.go(previousIndex - targetIndex);
            }
        }
    });

    // Push initial state so popstate can work for the very first page
    if (!window.history.state || !window.history.state._serverTabs) {
        window.history.replaceState(
            { _serverTabs: containerSelector, url: window.location.href },
            '',
            window.location.href,
        );
    }
    configureManagedHistory(state, containerSelector);
    return state;
}

function configureManagedHistory(state, selector) {
    if (!state.options.managedHistory || state.historyIndex !== null) return;
    state.historyIndex = Number.isInteger(window.history.state?._serverTabsIndex) ? window.history.state._serverTabsIndex : 0;
    state.viewIndex = window.history.state?._serverTabsView ?? state.historyIndex;
    window.history.replaceState({
        ...window.history.state, _serverTabs: selector, _serverTabsIndex: state.historyIndex, _serverTabsView: state.viewIndex, url: window.location.href,
    }, '', window.location.href);
}

function navigate(selector, url, { pushHistory = true } = {}) {
    const state = instances.get(selector) || init(selector);
    // Callers often pass a link href; a projected one would fetch the shell page instead of the fragment.
    return state ? fetchAndSwap(state, resolveInternalServerTabUrl(url), pushHistory) : Promise.resolve(false);
}

/**
 * Sanitize an HTML fragment returned by an internal endpoint before innerHTML injection.
 * Defense-in-depth alongside server-side Blade escaping; safe fallback when DOMParser is absent (Node tests).
 *
 * @param {string} rawHtml
 * @returns {string}
 */
function isSafeFragmentUrl(rawValue) {
    const normalized = String(rawValue ?? '')
        .replace(/[\u0000-\u001f\u007f]+/g, '')
        .trim();
    if (normalized === '' || normalized.startsWith('#')) return true;
    if (normalized.startsWith('//')) return false;
    if (normalized.startsWith('/')) return true;
    if (/^(https?|mailto|tel):/i.test(normalized)) return true;
    const firstDelim = normalized.search(/[/?#]/);
    const colonIdx = normalized.indexOf(':');
    return colonIdx === -1 || (firstDelim !== -1 && colonIdx > firstDelim);
}

function fallbackSanitizeFragment(rawHtml) {
    return rawHtml
        .replace(/<(script|iframe|object|embed|style|base|meta|template|applet|foreignobject|svg|math)\b[^>]*>[\s\S]*?<\/\1>/gi, '')
        .replace(/<(iframe|object|embed|style|base|meta|link|template|applet|foreignobject|svg|math)\b[^>]*\/?>/gi, '')
        .replace(/\s+(?:on[a-z0-9_-]+|srcdoc|formaction)\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '')
        .replace(/\b(?:javascript|vbscript):/gi, '')
        .replace(/\bdata:(?:text\/html|image\/svg\+xml)/gi, '');
}

function sanitizeServerFragment(rawHtml) {
    if (typeof rawHtml !== 'string' || rawHtml === '') {
        return '';
    }

    if (typeof DOMParser === 'undefined') {
        return fallbackSanitizeFragment(rawHtml);
    }

    const isTableChild = /^\s*<(?:thead|tbody|tfoot|tr|caption|colgroup)\b/i.test(rawHtml);
    const wrappedHtml = isTableChild ? `<table>${rawHtml}</table>` : rawHtml;
    const doc = new DOMParser().parseFromString(wrappedHtml, 'text/html');

    doc.querySelectorAll('script, iframe, object, embed, style, base, meta, link, template, applet, foreignobject, animate, animatemotion, animatetransform, set, handler').forEach((node) => {
        if (
            node.tagName.toLowerCase() === 'script'
            && String(node.getAttribute('type') || '').toLowerCase() === 'application/json'
            && (!node.namespaceURI || node.namespaceURI === 'http://www.w3.org/1999/xhtml')
            && !node.closest?.('svg, math')
        ) {
            try {
                const parsed = JSON.parse(node.textContent || '{}');
                node.textContent = JSON.stringify(parsed)
                    .replace(/</g, '\\u003c')
                    .replace(/>/g, '\\u003e')
                    .replace(/&/g, '\\u0026');
                for (const attr of Array.from(node.attributes)) {
                    const attrName = attr.name.toLowerCase();
                    if (attrName !== 'id' && attrName !== 'type' && !/^data-[a-z0-9-]+$/i.test(attrName)) {
                        node.removeAttribute(attr.name);
                    }
                }
                return;
            } catch {
                // Invalid JSON payload in script tag: remove it.
            }
        }
        node.remove();
    });

    const root = isTableChild ? doc.body.querySelector('table') : doc.body;
    if (!root) {
        return '';
    }

    root.querySelectorAll('*').forEach((el) => {
        for (const attr of Array.from(el.attributes)) {
            const name = attr.name.toLowerCase();
            if (name.startsWith('on') || name === 'srcdoc' || name === 'formaction') {
                el.removeAttribute(attr.name);
                continue;
            }

            if (name === 'href' || name === 'src' || name === 'action' || name === 'xlink:href' || name === 'poster') {
                if (!isSafeFragmentUrl(attr.value)) {
                    el.removeAttribute(attr.name);
                }
            }
        }
    });

    return root.innerHTML;
}

/**
 * Speculative prefetch: fetch a tab's content in the background and cache it.
 * Does not touch the DOM. Silent on error.
 *
 * @param {string} url
 * @param {number} [ttlMs] — freshness window of an already cached copy.
 */
async function speculativePrefetch(url, ttlMs = CACHE_TTL_MS) {
    const cacheKey = normalizeCacheUrl(url);
    if (prefetchControllers.has(cacheKey) || cacheGet(url, ttlMs)) return;

    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    prefetchControllers.set(cacheKey, controller);
    try {
        const response = await fetch(url, {
            priority: 'low',
            signal: controller?.signal,
            headers: {
                ...FRAGMENT_REQUEST_HEADERS,
                'X-Adasi-Prefetch': '1',
            },
        });

        if (!response.ok || controller?.signal?.aborted) return;

        const data = await response.json();
        if (!controller?.signal?.aborted) {
            cacheSet(url, data);
        }
    } catch {
        // Silently discard prefetch errors — they don't affect UX
    } finally {
        if (prefetchControllers.get(cacheKey) === controller) {
            prefetchControllers.delete(cacheKey);
        }
    }
}

/**
 * Core: fetch the AJAX JSON response from the server and swap DOM content.
 * If a valid cached fragment exists, uses it instantly (0ms swap).
 *
 * @param {Object} state
 * @param {string} url
 * @param {boolean} pushHistory — true for user-initiated nav, false for popstate
 */
function releaseSubmittedForm(state, explicitForm = null) {
    const forms = new Set([explicitForm, state?.activeForm].filter(Boolean));
    if (state) {
        state.activeForm = null;
    }
    if (forms.size === 0 || typeof window === 'undefined') return;

    const reset = () => {
        for (const form of forms) {
            window.AdasiButton?.resetForm?.(form);
        }
    };
    reset();
    Promise.resolve().then(reset);
}

function isElementVisibleForBusyHost(el) {
    if (!el || el.hidden) return false;
    if (typeof el.getBoundingClientRect === 'function') {
        const rect = el.getBoundingClientRect();
        if (rect && rect.width <= 0 && rect.height <= 0) {
            return false;
        }
    }
    return true;
}

function resolveServerTabsBusyTarget(tableTarget) {
    if (!tableTarget) return { host: null, mode: 'region' };

    const uiTables = tableTarget.querySelectorAll?.('.ui-data-table') ?? [];
    if (uiTables.length === 1) {
        const scrollHost = uiTables[0].querySelector?.('.ui-data-table__scroll');
        if (scrollHost && isElementVisibleForBusyHost(scrollHost)) {
            return { host: scrollHost, mode: 'table' };
        }
        return { host: uiTables[0], mode: 'region' };
    }

    if (tableTarget.classList?.contains?.('ui-data-table')) {
        const scrollHost = tableTarget.querySelector?.('.ui-data-table__scroll');
        if (scrollHost && isElementVisibleForBusyHost(scrollHost)) {
            return { host: scrollHost, mode: 'table' };
        }
        return { host: tableTarget, mode: 'region' };
    }

    const tables = tableTarget.querySelectorAll?.('table') ?? [];
    if (tables.length === 1 && !tableTarget.querySelector?.('[data-adasi-filter-bar]')) {
        return { host: tableTarget, mode: 'table' };
    }

    return { host: tableTarget, mode: 'region' };
}

function startBusyState(state, tableTarget) {
    const resolved = resolveServerTabsBusyTarget(tableTarget);
    const host = resolved.host || tableTarget;
    if (state) {
        state.activeBusyHost = host;
        state.activeBusyMode = resolved.mode;
    }
    setTableBusy(host, true, {
        translate: t,
        ariaTarget: tableTarget,
        mode: resolved.mode,
    });
}

function clearBusyState(target, state = null) {
    const busyHost = state?.activeBusyHost;
    const mode = state?.activeBusyMode || 'region';
    if (busyHost && busyHost !== target) {
        setTableBusy(busyHost, false, {
            translate: t,
            ariaTarget: target,
            mode,
        });
    }
    if (target) {
        setTableBusy(target, false, {
            translate: t,
            ariaTarget: target,
            mode: target.getAttribute?.('data-loading-mode') === 'region' ? 'region' : mode,
        });
        target.removeAttribute?.('aria-busy');
        target.classList?.remove?.('tw:opacity-50');
        if (target.style) {
            target.style.pointerEvents = '';
        }
    }
    if (state) {
        state.activeBusyHost = null;
        state.activeBusyMode = 'region';
    }
}

async function fetchAndSwap(state, url, pushHistory, historyIndex = null, sourceForm = null, navOptions = {}) {
    const { container, options } = state;
    if (sourceForm) {
        if (state.activeForm && state.activeForm !== sourceForm) {
            releaseSubmittedForm(state, state.activeForm);
        }
        state.activeForm = sourceForm;
    }
    const sequence = ++state.navigationSequence;
    if (typeof options.beforeNavigate === 'function') {
        const answer = options.beforeNavigate(url, { pushHistory });
        const allowed = answer && typeof answer.then === 'function' ? await answer : answer;
        if (sequence !== state.navigationSequence) {
            releaseSubmittedForm(state, sourceForm);
            return false;
        }
        if (allowed === false) {
            if (state.previousTab) updateTabActiveStates(container, state.previousTab);
            state.previousTab = null;
            releaseSubmittedForm(state, sourceForm);
            return false;
        }
    }
    const tableTarget = container.querySelector('[data-server-tabs-content]');
    if (!tableTarget) {
        window.AdasiDebug?.warn('[AdasiServerTabs] Missing [data-server-tabs-content] inside container.');
        releaseSubmittedForm(state, sourceForm);
        return false;
    }
    options.onLoading?.();
    container.dispatchEvent?.(new CustomEvent('adasi:server-tabs:loading', {
        bubbles: true,
        detail: { url },
    }));
    abortAllPrefetches();

    // Cancel any in-flight request (handles rapid tab clicking)
    if (state.abortController) {
        state.abortController.abort();
    }
    // Each request owns its controller. A superseded request must never touch the busy state, the watchdog,
    // or state.abortController of the request that replaced it.
    const controller = new AbortController();
    state.abortController = controller;

    // Close any active calendar or select popover before swapping DOM content
    if (window.AdasiCalendar?.closeActive) {
        window.AdasiCalendar.closeActive();
    }
    if (window.AdasiSelect?.closeAll) {
        window.AdasiSelect.closeAll(null, document);
    }

    // ── Cache Hit: instant swap without network ──
    const cached = cacheGet(url, cacheTtlFor(state));
    if (cached) {
        // The request this click replaced no longer cleans up after itself, so clear its busy state here.
        clearBusyState(tableTarget, state);
        applyData(state, container, tableTarget, cached.data, url, pushHistory, options, historyIndex, navOptions);
        releaseSubmittedForm(state, sourceForm);
        state.abortController = null;
        return true;
    }

    // ── Cache Miss: show loading state and fetch ──
    startBusyState(state, tableTarget);

    const resolveTimeoutMs = () => {
        const explicit = Number(options?.timeoutMs);
        if (Number.isFinite(explicit) && explicit >= 1000) return explicit;
        let configured = null;
        try {
            configured = window?.AdasiWorkspaceShellConfig?.serverTabsTimeoutMs
                ?? window?.parent?.AdasiWorkspaceShellConfig?.serverTabsTimeoutMs;
        } catch {}
        const parsed = Number(configured);
        return Number.isFinite(parsed) && parsed >= 1000 ? parsed : 30000;
    };

    let isTimeout = false;
    const timeoutId = setTimeout(() => {
        isTimeout = true;
        controller.abort();
    }, resolveTimeoutMs());

    let fetchedData = null;
    try {
        try {
        const response = await fetch(url, {
            headers: { ...FRAGMENT_REQUEST_HEADERS },
            signal: controller.signal,
        });

        clearTimeout(timeoutId);

        const isSessionExpiredResponse = response.status === 401
            || response.status === 419
            || (Boolean(response.redirected) && /\/login(?:[/?#]|$)/i.test(String(response.url || '')));

        if (isSessionExpiredResponse) {
            if (state.previousTab) {
                updateTabActiveStates(container, state.previousTab);
                state.previousTab = null;
            }
            window.AdasiSessionSync?.handleActionResponse?.(response);
            const expiredError = new Error('Session expired');
            if (options.managedHistory && Number.isInteger(historyIndex)) {
                state.pendingHistoryError = expiredError;
            } else {
                options.onError?.(expiredError);
            }
            return false;
        }

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const data = await response.json();

        // Store in cache for future revisits
        if (cacheTtlFor(state) > 0) cacheSet(url, data);

        // A newer click may have taken over while the body was being read; never paint stale content over it.
        if (state.abortController !== controller) return false;

        clearTimeout(timeoutId);
        fetchedData = data;
    } catch (err) {
        clearTimeout(timeoutId);
        if (err.name === 'AbortError' && !isTimeout) return false; // Intentional cancellation
        window.AdasiDebug?.error('[AdasiServerTabs] Fetch failed:', err);

        // Rollback optimistic tab state on error
        if (state.previousTab) {
            updateTabActiveStates(container, state.previousTab);
            state.previousTab = null;
        }

        if (window.AdasiSessionSync?.isSessionExpired?.()) {
            return false;
        }

        const message = isTimeout
            ? t('js.server_tabs.timeout')
            : t('js.server_tabs.failed');

        if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
            const toastOptions = container.id
                ? {
                    actions: [{
                        label: t('js.server_tabs.retry'),
                        variant: 'primary',
                        onClick: () => navigate(`#${container.id}`, url, { pushHistory }),
                    }],
                }
                : undefined;
            window.AdasiToast.error(message, toastOptions);
        }
        if (container.hasAttribute('data-mmt-satellite') && !options.managedHistory) {
            renderMmtError(tableTarget, message, url);
        }
        if (options.managedHistory && Number.isInteger(historyIndex)) {
            // Resuming dirty tracking can add history entries. Restore the source entry first.
            state.pendingHistoryError = err;
        } else {
            options.onError?.(err);
        }
        return false;
    }

        if (state.abortController !== controller || !fetchedData) return false;

        try {
            applyData(state, container, tableTarget, fetchedData, url, pushHistory, options, historyIndex, navOptions);
        } catch (applyErr) {
            window.AdasiDebug?.error('[AdasiServerTabs] Post-swap hook error:', applyErr);
        }
        return true;
    } finally {
        clearTimeout(timeoutId);
        if (state.abortController === controller) {
            clearBusyState(tableTarget, state);
            releaseSubmittedForm(state, sourceForm);
            state.abortController = null;
        } else if (sourceForm) {
            Promise.resolve().then(() => window.AdasiButton?.resetForm?.(sourceForm));
        }
    }

}

/**
 * Apply fetched or cached data to the DOM.
 * Extracted so both cache-hit and network paths use the same logic.
 */
function applyData(state, container, tableTarget, data, url, pushHistory, options, historyIndex = null, navOptions = {}) {
    const savedScrollY = navOptions?.preserveScroll && typeof window.scrollY === 'number'
        ? window.scrollY
        : null;

    // 0. Dispatch before-swap event for cleanup (Chart.js, AG Grid, etc.)
    container.dispatchEvent(new CustomEvent('adasi:server-tabs:before-swap', {
        bubbles: true,
        detail: {
            currentTab: container.querySelector('[data-server-tab][aria-current="page"]')?.dataset.tabName,
            nextTab: data.tab,
        },
    }));

    // 1. Swap table HTML with subtle 500ms opacity fade-in
    if (data.html) {
        tableTarget.querySelectorAll?.('[data-ui-dialog]')?.forEach?.((dialogEl) => {
            const name = dialogEl?.dataset?.uiDialog;
            if (name) {
                window.dispatchEvent(new CustomEvent('close-ui-dialog', {
                    detail: { name, restoreFocus: false },
                }));
            }
        });
        tableTarget.querySelectorAll?.('[data-ui-drawer]')?.forEach?.((drawerEl) => {
            const name = drawerEl?.dataset?.uiDrawer;
            if (name) {
                window.dispatchEvent(new CustomEvent('close-ui-drawer', {
                    detail: { name, restoreFocus: false },
                }));
            }
        });
        window.AdasiOverlayModality?.releaseWithin?.(tableTarget);
        tableTarget.querySelectorAll?.('[data-adasi-ag-grid]')?.forEach?.((gridEl) => {
            window.AdasiAgGrid?.destroy?.(gridEl);
        });
        tableTarget.classList.remove('ui-page-fade');
        applyServerFragment(tableTarget, data.html);
        void tableTarget.offsetWidth;
        tableTarget.classList.add('ui-page-fade');
    }

    // 1b. Server-rendered tab nav: hrefs (carried filters), counts and tones come from the server.
    if (typeof data.nav === 'string') {
        swapTabNav(container, data.nav);
    }

    // 2. Update tab active states (may already be set optimistically, but ensure consistency)
    if (data.tab) {
        updateTabActiveStates(container, data.tab);
    }

    // 3. Update metric badges
    if (data.metrics) {
        updateMetrics(container, data.metrics);
    }

    // 4. Update overpayment badge
    if (data.openOverpaymentsCount !== undefined) {
        updateOverpaymentBadge(container, data.openOverpaymentsCount);
    }

    // 5. Update hidden tab input in filter form
    if (data.tab) {
        const hiddenTab = container.querySelector('[data-server-tabs-form] input[name="tab"]');
        if (hiddenTab) hiddenTab.value = data.tab;
    }

    // 6. Sync URL
    if (pushHistory) {
        const resolvedUrl = data.url || url;
        if (options.managedHistory) {
            state.historyIndex += 1;
            state.viewIndex = state.historyIndex;
        }
        window.history.pushState(
            { _serverTabs: getContainerSelector(state), url: resolvedUrl, ...(options.managedHistory ? { _serverTabsIndex: state.historyIndex, _serverTabsView: state.viewIndex } : {}) },
            '',
            resolvedUrl,
        );
    } else if (options.managedHistory && Number.isInteger(historyIndex)) {
        state.historyIndex = historyIndex;
        state.viewIndex = window.history.state?._serverTabsView ?? historyIndex;
    }

    // 7. Re-init Bootstrap tooltips inside swapped content
    reinitTooltips(tableTarget);

    // 7b. Re-init Adasi Calendars, Custom Selects & Form A11y baseline inside swapped content
    if (window.AdasiCalendar?.initialize) {
        window.AdasiCalendar.initialize(tableTarget);
    }
    if (window.AdasiSelect?.initialize) {
        window.AdasiSelect.initialize(tableTarget);
    }
    if (window.AdasiFormA11y?.syncContainer) {
        window.AdasiFormA11y.syncContainer(tableTarget);
    }
    if (window.AdasiAdvancedExport?.initialize) {
        window.AdasiAdvancedExport.initialize(tableTarget);
    }
    if (tableTarget.querySelector?.('[data-adasi-ag-grid]') && window.AdasiAgGrid?.boot) {
        window.AdasiAgGrid.boot(tableTarget);
    }

    // 8. Dispatch custom event for page-specific re-binding
    container.dispatchEvent(new CustomEvent('adasi:server-tabs:updated', {
        bubbles: true,
        detail: { tab: data.tab, metrics: data.metrics, data },
    }));

    // 9. Callback
    if (typeof options.onUpdated === 'function') {
        options.onUpdated(data);
    }

    // 10. Restore vertical scroll position on tab switches (avoids jumping to top when content height changes)
    if (savedScrollY !== null && savedScrollY > 0 && typeof window.scrollTo === 'function') {
        try {
            window.scrollTo({ top: savedScrollY, behavior: 'instant' });
        } catch {
            window.scrollTo(0, savedScrollY);
        }
    }

    // Clear optimistic rollback state on success
    state.previousTab = null;
}

// ─── Helpers ──────────────────────────────────────────────────────────────

function getContainerSelector(state) {
    for (const [selector, s] of instances) {
        if (s === state) return selector;
    }
    return '';
}

function updateTabActiveStates(container, activeTab) {
    // 1. Update Segmented Pill Tabs (exclude metric cards and command-bar actions)
    const pillTabs = container.querySelectorAll('[data-server-tab]:not([data-server-tab-card]):not(.ui-ag-command)');
    const pillActiveClasses = ['tw:bg-primary', 'tw:text-primary-foreground', 'tw:shadow-xs'];
    const pillInactiveClasses = ['tw:text-on-surface-variant'];
    const pillHoverClasses = ['tw:hover:bg-surface', 'tw:hover:text-on-surface'];
    const activeBadgeClasses = ['tw:bg-primary-foreground/15', 'tw:text-primary-foreground'];
    const inactiveBadgeClasses = ['tw:bg-surface', 'tw:text-on-surface-variant'];

    pillTabs.forEach((tab) => {
        const tabName = tab.dataset.tabName;
        const badge = tab.querySelector('[class~="tw:rounded-full"]');
        const isActive = tabName === activeTab;

        // Tabs inside a server-rendered nav or a flush underline strip ([data-tab-strip]) are styled through
        // aria-current (aria-[current=page]: variants), so only the attribute moves; no page-specific class
        // list lives in this file.
        if (tab.closest('[data-server-tabs-nav]') || tab.closest('[data-tab-strip]')) {
            if (isActive) {
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.removeAttribute('aria-current');
            }
            return;
        }

        if (isActive) {
            tab.setAttribute('aria-current', 'page');
            tab.classList.add(...pillActiveClasses);
            tab.classList.remove(...pillInactiveClasses, ...pillHoverClasses);
            if (badge) {
                badge.classList.add(...activeBadgeClasses);
                badge.classList.remove(...inactiveBadgeClasses);
            }
        } else {
            tab.removeAttribute('aria-current');
            tab.classList.remove(...pillActiveClasses);
            tab.classList.add(...pillInactiveClasses, ...pillHoverClasses);
            if (badge) {
                badge.classList.remove(...activeBadgeClasses);
                badge.classList.add(...inactiveBadgeClasses);
            }
        }
    });

    // 2. Update Metric Cards
    const cardTabs = container.querySelectorAll('[data-server-tab-card]');
    const cardActiveClasses = ['tw:border-primary', 'tw:ring-2', 'tw:ring-primary'];
    const cardInactiveClasses = ['tw:border-outline'];

    cardTabs.forEach((card) => {
        const tabName = card.dataset.tabName;
        const isActive = tabName === activeTab;

        if (isActive) {
            card.classList.add(...cardActiveClasses);
            card.classList.remove(...cardInactiveClasses);
        } else {
            card.classList.remove(...cardActiveClasses);
            card.classList.add(...cardInactiveClasses);
        }
    });
}

/**
 * Replace the tab nav with the server's copy and hand keyboard focus back to the tab the user activated,
 * otherwise re-rendering the nav would drop focus to <body>.
 */
function swapTabNav(container, navHtml) {
    const nav = container.querySelector('[data-server-tabs-nav]');
    if (!nav) return;

    const focusedTab = document.activeElement?.closest?.('[data-server-tab]');
    const focusedTabName = focusedTab?.closest('[data-server-tabs-nav]') ? focusedTab.dataset.tabName : null;

    applyServerFragment(nav, navHtml);

    if (focusedTabName) {
        [...nav.querySelectorAll('[data-server-tab]')]
            .find((tab) => tab.dataset.tabName === focusedTabName)
            ?.focus();
    }
}

function updateMetrics(container, metrics) {
    // Update tab count badges
    const badgeMap = {
        unpaid_count: '[data-tab-count="unpaid"]',
        paid_count: '[data-tab-count="paid"]',
        total_batches: '[data-tab-count="all"]',
    };

    for (const [key, selector] of Object.entries(badgeMap)) {
        if (metrics[key] !== undefined) {
            const badges = container.querySelectorAll(selector);
            badges.forEach((badge) => {
                badge.textContent = Number(metrics[key]).toLocaleString('id-ID');
            });
        }
    }

    // Update metric card values and meta descriptions
    const metricCardMap = {
        total_batches: '[data-metric="total_batches"]',
        unpaid_amount: '[data-metric="unpaid_amount"]',
        unpaid_count: '[data-metric="unpaid_count"]',
        paid_amount: '[data-metric="paid_amount"]',
        paid_count: '[data-metric="paid_count"]',
    };

    for (const [key, selector] of Object.entries(metricCardMap)) {
        if (metrics[key] !== undefined) {
            const elements = container.querySelectorAll(selector);
            elements.forEach((el) => {
                if (key.endsWith('_amount')) {
                    el.textContent = `Rp ${Number(metrics[key]).toLocaleString('id-ID')}`;
                } else if (key === 'total_batches') {
                    el.textContent = Number(metrics[key]).toLocaleString('id-ID');
                } else {
                    // count metrics used as meta descriptions
                    el.textContent = t(key === 'unpaid_count' ? 'js.server_tabs.unpaid' : 'js.server_tabs.paid', { count: Number(metrics[key]).toLocaleString('id-ID') });
                }
            });
        }
    }
}

function updateOverpaymentBadge(container, count) {
    const badge = container.querySelector('[data-overpayment-count]');
    if (!badge) return;

    badge.textContent = count;
    if (count > 0) {
        badge.classList.remove('tw:hidden');
    } else {
        badge.classList.add('tw:hidden');
    }
}

function reinitTooltips(container) {
    if (typeof window !== 'undefined') {
        window.AdasiTooltip?.refresh?.(container);
    }
}

function renderMmtError(target, message, retryUrl) {
    target?.querySelectorAll?.('[data-adasi-ag-grid]')?.forEach?.((gridEl) => {
        window.AdasiAgGrid?.destroy?.(gridEl);
    });
    clearContainer(target);
    if (typeof document.createElement !== 'function') {
        return;
    }
    const box = document.createElement('div');
    box.className = 'tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-error tw:bg-error-container tw:px-3.5 tw:py-3 tw:text-ui-sm tw:text-on-error-container';
    box.setAttribute('role', 'alert');

    const text = document.createElement('span');
    text.textContent = message;
    box.appendChild(text);

    if (retryUrl) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ui-data-action ui-data-action--danger ui-motion ui-focus-ring';
        btn.setAttribute('data-mmt-retry-url', retryUrl);
        btn.textContent = t('js.server_tabs.retry');
        box.appendChild(btn);
    }

    target.appendChild(box);
}

function clearMmtSelection(workspaceSelector) {
    if (typeof document === 'undefined') return;
    const workspace = typeof workspaceSelector === 'string'
        ? document.querySelector(workspaceSelector)
        : workspaceSelector;
    if (!workspace) return;

    const selectedRows = workspace.querySelectorAll('tr[data-mmt-row-url].is-mmt-selected');
    selectedRows.forEach((row) => {
        row.classList.remove('is-mmt-selected', 'tw:bg-primary-container');
        row.setAttribute('aria-selected', 'false');
    });

    const refBadge = workspace.querySelector('[data-mmt-active-ref]');
    const refBar = workspace.querySelector('[data-mmt-ref-bar]');
    const hadRef = Boolean(refBadge && !refBadge.hidden);
    if (refBadge) {
        refBadge.textContent = '';
        refBadge.hidden = true;
        refBadge.classList.add('tw:hidden');
    }
    if (refBar) {
        refBar.hidden = true;
    }

    const targetSelector = workspace.dataset?.mmtSatelliteTarget;
    const satellitePane = (targetSelector && document.querySelector(targetSelector))
        || workspace.querySelector('[data-mmt-satellite][data-server-tabs-container]');
    if (!satellitePane) return;

    const nav = satellitePane.querySelector('[data-server-tabs-nav]');
    const content = satellitePane.querySelector('[data-server-tabs-content]');
    const hadNav = Boolean(nav && nav.innerHTML.trim() !== '');
    const hadAlert = Boolean(content?.querySelector?.('[role="alert"]'));
    if (nav) {
        clearContainer(nav);
    }

    if (selectedRows.length === 0 && !hadRef && !hadNav && !hadAlert) {
        return;
    }

    const state = satellitePane.id ? instances.get(`#${satellitePane.id}`) : null;
    if (content && state && typeof state.initialContentHtml === 'string') {
        content.querySelectorAll?.('[data-adasi-ag-grid]')?.forEach?.((gridEl) => {
            window.AdasiAgGrid?.destroy?.(gridEl);
        });
        applyServerFragment(content, state.initialContentHtml);
    }
}

let mmtDelegationBound = false;

function activateMmtRow(row) {
    const workspace = row?.closest?.('[data-mmt-workspace]');
    if (!workspace || !row.closest('[data-mmt-master-pane]')) {
        return;
    }

    const rawUrl = row.dataset.mmtRowUrl;
    if (!rawUrl) {
        return;
    }

    const targetSelector = workspace.dataset.mmtSatelliteTarget;
    const satellitePane = (targetSelector && document.querySelector(targetSelector))
        || workspace.querySelector('[data-mmt-satellite][data-server-tabs-container]');
    if (!satellitePane?.id) {
        return;
    }

    let resolvedUrl;
    try {
        const origin = typeof window !== 'undefined' && window.location?.origin
            ? window.location.origin
            : 'http://localhost';
        resolvedUrl = new URL(rawUrl, origin);
        if (typeof window !== 'undefined' && window.location?.origin && resolvedUrl.origin !== window.location.origin) {
            return;
        }
    } catch {
        return;
    }

    const activeSatTab = satellitePane.querySelector('[data-server-tab][aria-current="page"]')?.dataset.tabName;
    if (activeSatTab && !resolvedUrl.searchParams.has('tab')) {
        resolvedUrl.searchParams.set('tab', activeSatTab);
    }

    const masterScope = row.closest('[data-mmt-master-pane]') || workspace;
    masterScope.querySelectorAll('tr[data-mmt-row-url].is-mmt-selected').forEach((prevRow) => {
        prevRow.classList.remove('is-mmt-selected', 'tw:bg-primary-container');
        prevRow.setAttribute('aria-selected', 'false');
    });
    row.classList.add('is-mmt-selected', 'tw:bg-primary-container');
    row.setAttribute('aria-selected', 'true');

    const refBadge = workspace.querySelector('[data-mmt-active-ref]');
    const refBar = workspace.querySelector('[data-mmt-ref-bar]');
    const refText = String(row.dataset.mmtRowRef || '').trim();
    if (refBadge) {
        const hasRef = refText !== '';
        refBadge.textContent = refText;
        refBadge.hidden = !hasRef;
        refBadge.classList.toggle('tw:hidden', !hasRef);
        if (refBar) {
            refBar.hidden = !hasRef;
        }
    }

    navigate(`#${satellitePane.id}`, resolvedUrl.toString(), { pushHistory: false });
}

function bindMmtWorkspaceDelegation() {
    if (mmtDelegationBound || typeof document === 'undefined' || typeof document.addEventListener !== 'function') {
        return;
    }
    mmtDelegationBound = true;

    const interactiveSelector = 'a, button, input, select, textarea, label, [role="button"], [data-ui-dropdown-trigger], [data-ui-modal-open], [data-ui-tab], [popovertarget], [data-mmt-ignore]';

    document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
            return;
        }
        const selectedText = typeof window !== 'undefined' ? window.getSelection?.()?.toString?.()?.trim() : '';
        if (selectedText) {
            return;
        }
        const row = e.target?.closest?.('tr[data-mmt-row-url]');
        if (!row || e.target?.closest?.(interactiveSelector)) {
            return;
        }
        activateMmtRow(row);
    });

    document.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.isComposing || e.keyCode === 229 || (e.key !== 'Enter' && e.key !== ' ')) {
            return;
        }
        const row = e.target?.closest?.('tr[data-mmt-row-url]');
        if (!row || e.target?.closest?.(interactiveSelector)) {
            return;
        }
        e.preventDefault();
        activateMmtRow(row);
    });
}

export function bootServerTabs() {
    if (typeof document === 'undefined') return;
    bindMmtWorkspaceDelegation();
    document.querySelectorAll('[data-server-tabs-container]').forEach((container) => {
        const selector = container.id ? `#${container.id}` : null;
        if (selector) {
            const prefetchAttr = container.dataset?.serverTabsPrefetch
                ?? container.getAttribute?.('data-server-tabs-prefetch');
            const options = prefetchAttr === 'false' ? { prefetch: false } : {};
            init(selector, options);
        }
    });
}

// Auto-boot on DOM ready or immediately if document is already interactive/complete
if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootServerTabs);
    } else {
        bootServerTabs();
    }
}

// ─── Public API ───────────────────────────────────────────────────────────

window.AdasiServerTabs = Object.freeze({
    init,
    navigate,
    boot: bootServerTabs,
    clearMmtSelection,
    invalidateCache: cacheInvalidateAll,
    invalidateCacheForTab: cacheInvalidateForTab,
});
