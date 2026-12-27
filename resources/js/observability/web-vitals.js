import { ANALYTICS_EVENTS, rateWebVital } from './constants.js';
import { track } from './track.js';

/**
 * Zero-dependency real-user Core Web Vitals collector using native PerformanceObserver.
 * Reports LCP, INP, CLS, FCP, and TTFB through the consent-gated track() fan-out.
 */
export function observeWebVitals(context = {}) {
    if (typeof window === 'undefined' || typeof PerformanceObserver !== 'function') {
        return () => {};
    }

    const observers = [];
    let clsValue = 0;
    let lcpValue = null;
    let inpValue = 0;
    let reportedFinal = false;

    const emit = (metric, rawValue) => {
        if (!Number.isFinite(rawValue)) return;
        const value = metric === 'CLS' ? Math.round(rawValue * 1000) : Math.round(rawValue);
        track(ANALYTICS_EVENTS.WEB_VITAL, {
            ...context,
            metric,
            value,
            rating: rateWebVital(metric, rawValue),
        });
    };

    const safeObserve = (type, callback) => {
        try {
            if (Array.isArray(PerformanceObserver.supportedEntryTypes)
                && !PerformanceObserver.supportedEntryTypes.includes(type)) {
                return;
            }
            const observer = new PerformanceObserver((list) => {
                callback(list.getEntries());
            });
            observer.observe({ type, buffered: true });
            observers.push(observer);
        } catch {
            // Unsupported entry type on older browser: ignore cleanly.
        }
    };

    // TTFB from Navigation Timing Level 2.
    try {
        const nav = performance.getEntriesByType?.('navigation')?.[0];
        if (nav && Number.isFinite(nav.responseStart) && nav.responseStart > 0) {
            emit('TTFB', nav.responseStart);
        }
    } catch {
        // Ignore.
    }

    safeObserve('paint', (entries) => {
        for (const entry of entries) {
            if (entry.name === 'first-contentful-paint') {
                emit('FCP', entry.startTime);
            }
        }
    });

    safeObserve('largest-contentful-paint', (entries) => {
        const last = entries[entries.length - 1];
        if (last) lcpValue = last.startTime;
    });

    safeObserve('layout-shift', (entries) => {
        for (const entry of entries) {
            if (!entry.hadRecentInput && Number.isFinite(entry.value)) {
                clsValue += entry.value;
            }
        }
    });

    safeObserve('event', (entries) => {
        for (const entry of entries) {
            if (entry.interactionId && Number.isFinite(entry.duration) && entry.duration > inpValue) {
                inpValue = entry.duration;
            }
        }
    });

    const onVisibility = () => {
        if (document.visibilityState === 'hidden') {
            flushFinal();
        }
    };

    const flushFinal = () => {
        if (reportedFinal) return;
        reportedFinal = true;
        document.removeEventListener('visibilitychange', onVisibility);
        window.removeEventListener('pagehide', flushFinal);
        if (lcpValue !== null) emit('LCP', lcpValue);
        if (clsValue > 0) emit('CLS', clsValue);
        if (inpValue > 0) emit('INP', inpValue);
    };

    document.addEventListener('visibilitychange', onVisibility);
    window.addEventListener('pagehide', flushFinal, { once: true });

    return () => {
        document.removeEventListener('visibilitychange', onVisibility);
        window.removeEventListener('pagehide', flushFinal);
        observers.forEach((o) => {
            try { o.disconnect(); } catch { /* noop */ }
        });
    };
}
