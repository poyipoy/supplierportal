import { installFetchLaterPolyfill } from './fetch-later-polyfill.js';

const DEFAULT_BATCH_WINDOW_MS = 10_000;
const DEFAULT_MAX_QUEUE_SIZE = 50;

/**
 * Debounced, batched beacon adapter using fetchLater() + activateAfter + AbortController.
 * Never throws on quota errors and never blocks user interactions.
 */
export function createBeaconAdapter({
    endpoint,
    csrfToken = '',
    batchWindowMs = DEFAULT_BATCH_WINDOW_MS,
    maxQueueSize = DEFAULT_MAX_QUEUE_SIZE,
    target = globalThis,
} = {}) {
    const queue = [];
    let pendingResult = null;
    let pendingController = null;

    const adapter = (event, props = {}) => {
        if (!endpoint || typeof endpoint !== 'string') return;
        const fetchLaterFn = installFetchLaterPolyfill(target);
        if (typeof fetchLaterFn !== 'function') return;

        if (pendingResult?.activated || queue.length >= maxQueueSize) {
            pendingController = null;
            pendingResult = null;
            queue.length = 0;
        }

        queue.push({
            event,
            ts: Date.now(),
            props,
        });

        if (pendingController) {
            pendingController.abort();
        }
        pendingController = typeof target.AbortController === 'function' ? new target.AbortController() : null;

        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (csrfToken) {
            headers['X-CSRF-TOKEN'] = csrfToken;
        }

        try {
            pendingResult = fetchLaterFn.call(target, endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ events: queue }),
                signal: pendingController?.signal,
                activateAfter: batchWindowMs,
            });
        } catch {
            // QuotaExceededError or browser restriction: drop silently so UX is unaffected.
            pendingController = null;
            pendingResult = null;
            queue.length = 0;
        }
    };

    adapter.reset = () => {
        pendingController?.abort?.();
        pendingController = null;
        pendingResult = null;
        queue.length = 0;
    };

    return adapter;
}
