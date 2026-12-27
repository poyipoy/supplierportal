/**
 * Minimal fetchLater() polyfill per Modern Web Guidance (full-session-analytics & batch-analytics-events).
 * Falls back to visibilitychange + fetch(..., { keepalive: true }) or navigator.sendBeacon() on
 * browsers without native fetchLater() (Firefox, Safari).
 */
export function installFetchLaterPolyfill(target = globalThis) {
    if (typeof target.fetchLater === 'function') {
        return target.fetchLater;
    }

    target.fetchLater = function fetchLater(url, init = {}) {
        let timeoutHandle = null;
        let activated = false;
        const doc = target.document;

        function sendNow() {
            if (!(init.signal && init.signal.aborted)) {
                const supportsKeepalive = typeof target.Request === 'function' && 'keepalive' in target.Request.prototype;
                if (supportsKeepalive || init.method !== 'POST' || init.headers) {
                    if (typeof target.fetch === 'function') {
                        target.fetch(url, Object.assign({}, init, { keepalive: true })).catch(() => {});
                        activated = true;
                    }
                } else if (target.navigator && typeof target.navigator.sendBeacon === 'function') {
                    activated = target.navigator.sendBeacon(url, init.body);
                }
            }
            destroy();
        }

        function onVisibilityChange() {
            if (!doc || doc.visibilityState === 'hidden') {
                sendNow();
            }
        }

        function destroy() {
            doc?.removeEventListener?.('visibilitychange', onVisibilityChange);
            if (timeoutHandle !== null) {
                clearTimeout(timeoutHandle);
                timeoutHandle = null;
            }
        }

        if (doc?.visibilityState === 'hidden') {
            queueMicrotask(sendNow);
        } else {
            doc?.addEventListener?.('visibilitychange', onVisibilityChange);
            if (typeof init.activateAfter === 'number' && init.activateAfter >= 0) {
                timeoutHandle = setTimeout(sendNow, init.activateAfter);
            }
        }

        if (init.signal) {
            init.signal.addEventListener('abort', destroy, { once: true });
        }

        return {
            get activated() {
                return activated;
            },
        };
    };

    return target.fetchLater;
}
