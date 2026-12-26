/**
 * Initial embed page & data readiness coordinator.
 *
 * Ensures staged keep-alive workspace frames do not commit and reveal empty
 * table/widget shells while boot-time AG Grid module loads or boot GET fetches
 * are still rendering rows into the DOM.
 */

import { PRELOAD_MARKER } from './workspace-preload.js';

const IGNORED_BOOT_PATHS_RE = /(?:\/notifications\/unread-count|\/conversations\/unread-count|\/broadcasting\/auth|\/locale\/|\/_debugbar|\/up)(?:\/|$)/i;

function defaultTimers(win = globalThis.window) {
    const hasWin = Boolean(win && typeof win.setTimeout === 'function');
    return {
        setTimeout: (fn, ms) => (hasWin ? win.setTimeout(fn, ms) : globalThis.setTimeout(fn, ms)),
        clearTimeout: (id) => (hasWin ? win.clearTimeout(id) : globalThis.clearTimeout(id)),
        raf: (fn) => {
            if (hasWin && typeof win.requestAnimationFrame === 'function') {
                let done = false;
                let timer = 0;
                const run = () => {
                    if (done) return;
                    done = true;
                    if (timer) win.clearTimeout(timer);
                    fn();
                };
                win.requestAnimationFrame(run);
                // Fallback guarantees progress even if host window/tab is throttled or backgrounded.
                timer = win.setTimeout(run, 64);
                return;
            }
            (hasWin ? win.setTimeout : globalThis.setTimeout)(fn, 0);
        },
        microtask: (fn) => {
            if (typeof queueMicrotask === 'function') {
                queueMicrotask(fn);
            } else {
                Promise.resolve().then(fn);
            }
        },
    };
}

export function isTrackableBootGetRequest({ url, method = 'GET', origin = 'http://localhost' } = {}) {
    if (String(method || 'GET').toUpperCase() !== 'GET') return false;
    if (!url || typeof url !== 'string') return false;

    try {
        const parsed = new URL(url, origin);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return false;
        if (parsed.origin !== origin) return false;
        const normalizedPath = parsed.pathname.replace(/\/+$/, '') || '/';
        if (IGNORED_BOOT_PATHS_RE.test(normalizedPath)) return false;
        return true;
    } catch {
        return false;
    }
}

export function createEmbedReadinessController({
    origin = 'http://localhost',
    maxDataWaitMs = 60000,
    maxDomLoadWaitMs = 15000,
    timers = defaultTimers(),
    scanActiveTables = null,
    onReady = null,
} = {}) {
    let domReady = false;
    let windowLoaded = false;
    let settleWindowClosed = false;
    let settleClosingScheduled = false;
    let finalPaintScheduled = false;
    let ready = false;
    let fallbackTimerId = 0;
    let domLoadFallbackTimerId = 0;

    let pendingPromises = 0;
    const pendingTables = new Set();
    const settledTables = new Set();
    const seenPreXhrTables = new Set();
    const pendingRequests = new Set();

    const { promise: readyPromise, resolve: resolveReadyPromise } = Promise.withResolvers();

    const finalizeReady = (reason = 'settled') => {
        if (ready) return;
        ready = true;
        settleWindowClosed = true;
        if (fallbackTimerId) {
            timers.clearTimeout(fallbackTimerId);
            fallbackTimerId = 0;
        }
        if (domLoadFallbackTimerId) {
            timers.clearTimeout(domLoadFallbackTimerId);
            domLoadFallbackTimerId = 0;
        }
        const detail = { reason };
        resolveReadyPromise(detail);
        try {
            onReady?.(detail);
        } catch {}
    };

    const evaluate = () => {
        if (ready || !windowLoaded || !settleWindowClosed) return;
        if (pendingPromises > 0 || pendingTables.size > 0 || pendingRequests.size > 0) {
            return;
        }
        if (finalPaintScheduled) return;
        finalPaintScheduled = true;

        timers.raf(() => {
            finalPaintScheduled = false;
            if (ready) return;
            if (pendingPromises > 0 || pendingTables.size > 0 || pendingRequests.size > 0) {
                return;
            }
            finalizeReady('settled');
        });
    };

    const tryCloseSettleWindow = () => {
        if (ready || settleWindowClosed || settleClosingScheduled) return;
        if (!windowLoaded || pendingPromises > 0) return;

        settleClosingScheduled = true;
        timers.microtask(() => {
            timers.raf(() => {
                settleClosingScheduled = false;
                if (ready || settleWindowClosed) return;
                if (pendingPromises > 0) return;
                try {
                    scanActiveTables?.();
                } catch {}
                settleWindowClosed = true;
                evaluate();
            });
        });
    };

    return {
        get isReady() {
            return ready;
        },
        whenReady() {
            return readyPromise;
        },
        trackPromise(promise) {
            if (!promise || typeof promise.then !== 'function' || ready) {
                return promise;
            }
            pendingPromises += 1;
            Promise.resolve(promise).finally(() => {
                pendingPromises = Math.max(0, pendingPromises - 1);
                tryCloseSettleWindow();
                evaluate();
            });
            return promise;
        },
        markDomReady() {
            if (domReady) return;
            domReady = true;
            if (!windowLoaded && maxDomLoadWaitMs > 0 && !domLoadFallbackTimerId) {
                // Prevent a stalled external CDN asset or image from blocking readiness after DOM parsed.
                domLoadFallbackTimerId = timers.setTimeout(() => {
                    domLoadFallbackTimerId = 0;
                    if (ready || windowLoaded) return;
                    windowLoaded = true;
                    if (maxDataWaitMs > 0 && !fallbackTimerId) {
                        fallbackTimerId = timers.setTimeout(() => {
                            fallbackTimerId = 0;
                            finalizeReady('timeout-fallback');
                        }, maxDataWaitMs);
                    }
                    tryCloseSettleWindow();
                    evaluate();
                }, maxDomLoadWaitMs);
            }
            tryCloseSettleWindow();
        },
        markWindowLoaded() {
            domReady = true;
            if (domLoadFallbackTimerId) {
                timers.clearTimeout(domLoadFallbackTimerId);
                domLoadFallbackTimerId = 0;
            }
            if (!windowLoaded) {
                windowLoaded = true;
                if (maxDataWaitMs > 0 && !fallbackTimerId) {
                    fallbackTimerId = timers.setTimeout(() => {
                        fallbackTimerId = 0;
                        finalizeReady('timeout-fallback');
                    }, maxDataWaitMs);
                }
            }
            tryCloseSettleWindow();
            evaluate();
        },
        onTableInitStart(tableKey) {
            if (!tableKey || ready || settledTables.has(tableKey)) return;
            if (!settleWindowClosed || pendingTables.has(tableKey)) {
                pendingTables.add(tableKey);
            }
        },
        onTablePreXhr(tableKey) {
            if (!tableKey || ready) return;
            seenPreXhrTables.add(tableKey);
            if (!settleWindowClosed || pendingTables.has(tableKey)) {
                pendingTables.add(tableKey);
            }
        },
        hasSeenPreXhr(tableKey) {
            return seenPreXhrTables.has(tableKey);
        },
        onTableSettled(tableKey) {
            if (!tableKey) return;
            settledTables.add(tableKey);
            if (pendingTables.delete(tableKey)) {
                evaluate();
            }
        },
        onTableProcessing(tableKey, busy) {
            if (!tableKey || ready) return;
            if (busy) {
                if (!settleWindowClosed || pendingTables.has(tableKey)) {
                    pendingTables.add(tableKey);
                }
                return;
            }
            if (seenPreXhrTables.has(tableKey) || pendingTables.has(tableKey)) {
                settledTables.add(tableKey);
                if (pendingTables.delete(tableKey)) {
                    evaluate();
                }
            }
        },
        onRequestStart(reqId, { url, method = 'GET' } = {}) {
            if (ready || settleWindowClosed) return false;
            if (!isTrackableBootGetRequest({ url, method, origin })) return false;
            pendingRequests.add(reqId);
            return true;
        },
        onRequestEnd(reqId) {
            if (pendingRequests.delete(reqId)) {
                evaluate();
            }
        },
        getPendingState() {
            return {
                isReady: ready,
                domReady,
                windowLoaded,
                settleWindowClosed,
                pendingPromises,
                pendingTables: pendingTables.size,
                pendingRequests: pendingRequests.size,
            };
        },
    };
}

export function bootEmbedReadiness(win = globalThis.window) {
    if (!win?.document?.documentElement) return null;
    const isEmbed = win.document.documentElement.dataset.workspaceEmbed === 'true' && win.self !== win.top;
    if (!isEmbed) return null;
    if (win.AdasiEmbedReadiness) return win.AdasiEmbedReadiness;

    const origin = win.location?.origin || 'http://localhost';
    const doc = win.document;
    let reqSeq = 0;

    // Loaded ahead of the click: mark GETs as speculative so the server does not remember them as visited, and
    // keep the list feeds so adopt() can repeat them once the user really opens the page.
    let speculative = false;
    const listFeeds = [];
    try {
        const here = new URL(win.location.href);
        if (here.searchParams.get('_embed') === PRELOAD_MARKER) {
            speculative = true;
            here.searchParams.set('_embed', '1');
            win.history.replaceState(win.history.state, '', here.toString());
        }
    } catch {}

    const controller = createEmbedReadinessController({
        origin,
        timers: defaultTimers(win),
        onReady: () => {
            try {
                win.dispatchEvent(new win.CustomEvent('adasi:embed-ready'));
            } catch {}
        },
    });

    if (typeof win.fetch === 'function') {
        const prevFetch = win.fetch.bind(win);
        win.fetch = (input, init = {}) => {
            const method = String(init?.method || (input instanceof win.Request ? input.method : 'GET')).toUpperCase();
            const rawUrl = typeof input === 'string' ? input : (input && typeof input.url === 'string' ? input.url : '');
            let absUrl = '';
            try {
                absUrl = rawUrl ? new URL(rawUrl, win.location.href).toString() : '';
            } catch {
                absUrl = '';
            }
            if (speculative && method === 'GET' && absUrl.startsWith(`${origin}/`)) {
                const plain = { ...init, signal: undefined };
                if (/\/grid-data(?:[?#]|$)/.test(absUrl)) listFeeds.push(() => prevFetch(input, plain));
                const headers = new win.Headers(init?.headers ?? (input instanceof win.Request ? input.headers : undefined));
                headers.set('X-Adasi-Prefetch', '1');
                init = { ...init, headers };
            }
            const reqId = `fetch-${++reqSeq}`;
            const tracked = controller.onRequestStart(reqId, { url: absUrl, method });
            const promise = prevFetch(input, init);
            if (!tracked) return promise;
            return promise.finally(() => controller.onRequestEnd(reqId));
        };
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', () => {
            controller.markDomReady();
        }, { once: true });
    } else {
        controller.markDomReady();
    }

    if (doc.readyState === 'complete') {
        controller.markWindowLoaded();
    } else {
        win.addEventListener('load', () => {
            controller.markWindowLoaded();
        }, { once: true });
    }

    const api = Object.freeze({
        get isReady() {
            return controller.isReady;
        },
        whenReady: () => controller.whenReady(),
        trackPromise: (promise) => controller.trackPromise(promise),
        getPendingState: () => controller.getPendingState(),
        /** The page is being opened. Returns a function that repeats the held-back list feeds. */
        adopt() {
            speculative = false;
            const repeat = listFeeds.splice(0);
            return async () => {
                for (const send of repeat) {
                    try { await send(); } catch {}
                }
            };
        },
    });

    win.AdasiEmbedReadiness = api;
    return api;
}
