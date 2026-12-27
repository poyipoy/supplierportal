import { ANALYTICS_EVENTS } from './constants.js';
import { hasConsent, hydrateConsentFromDom, setConsent } from './consent.js';
import { analyticsAdapters, sanitizeTelemetryProps, track } from './track.js';
import { createBeaconAdapter } from './beacon-adapter.js';
import { observeWebVitals } from './web-vitals.js';

let booted = false;

function currentContext(root = document) {
    const audienceEl = root.querySelector('[data-dashboard-audience]');
    const surface = document.documentElement?.dataset?.surface === 'card' ? 'card' : 'flush';
    const audience = audienceEl?.dataset?.dashboardAudience || 'portal';
    return {
        audience,
        route_key: `dashboard.${audience}`,
        surface,
    };
}

/**
 * Boot consent-gated, zero-third-party field observability for dashboards.
 * Safe to invoke multiple times; mounts once per page document.
 */
export function bootDashboardObservability(root = document) {
    if (booted || typeof document === 'undefined') {
        return;
    }
    booted = true;

    hydrateConsentFromDom(document);

    const endpoint = document.querySelector('meta[name="adasi-telemetry-url"]')?.getAttribute('content') || '';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    if (endpoint && analyticsAdapters.length === 0) {
        analyticsAdapters.push(createBeaconAdapter({ endpoint, csrfToken }));
    }

    const ctx = currentContext(root);
    track(ANALYTICS_EVENTS.DASHBOARD_VIEW, ctx);
    observeWebVitals(ctx);

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const tabBtn = target.closest('[role="tab"][data-ui-tab]');
        if (tabBtn) {
            track(ANALYTICS_EVENTS.DASHBOARD_TAB_SWITCH, {
                ...ctx,
                tab_id: tabBtn.id || 'tab',
            });
            return;
        }

        const tileLink = target.closest('[data-infor-figure-tile]');
        if (tileLink) {
            track(ANALYTICS_EVENTS.DASHBOARD_TILE_DRILL, ctx);
        }
    });

    document.addEventListener('adasi:chart:rendered', (event) => {
        const detail = event?.detail || {};
        track(ANALYTICS_EVENTS.CHART_RENDERED, {
            ...ctx,
            chart_id: detail.chartId,
            analytics_kind: detail.kind,
        });
    });

    document.addEventListener('adasi:chart:failed', (event) => {
        const detail = event?.detail || {};
        track(ANALYTICS_EVENTS.CHART_LOAD_FAILED, {
            ...ctx,
            chart_id: detail.chartId,
            analytics_kind: detail.kind,
        });
    });

    document.addEventListener('adasi:chart:exported', (event) => {
        const detail = event?.detail || {};
        track(ANALYTICS_EVENTS.CHART_EXPORTED, {
            ...ctx,
            chart_id: detail.chartId,
            export_format: detail.format,
        });
    });
}

export {
    ANALYTICS_EVENTS,
    analyticsAdapters,
    createBeaconAdapter,
    hasConsent,
    hydrateConsentFromDom,
    observeWebVitals,
    sanitizeTelemetryProps,
    setConsent,
    track,
};
