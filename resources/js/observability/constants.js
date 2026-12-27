/**
 * Canonical frontend observability event taxonomy.
 * Never emit inline event-name strings outside this frozen catalog.
 */
export const ANALYTICS_EVENTS = Object.freeze({
    DASHBOARD_VIEW: 'dashboard_view',
    DASHBOARD_TAB_SWITCH: 'dashboard_tab_switch',
    DASHBOARD_SPLITTER_RESIZE: 'dashboard_splitter_resize',
    DASHBOARD_TILE_DRILL: 'dashboard_tile_drill',
    CHART_RENDERED: 'chart_rendered',
    CHART_LOAD_FAILED: 'chart_load_failed',
    CHART_EXPORTED: 'chart_exported',
    WEB_VITAL: 'web_vital',
    CLIENT_ERROR: 'client_error',
});

export const VALID_ANALYTICS_EVENT_SET = new Set(Object.values(ANALYTICS_EVENTS));

export const WEB_VITAL_THRESHOLDS = Object.freeze({
    LCP: Object.freeze({ good: 2500, poor: 4000 }),
    INP: Object.freeze({ good: 200, poor: 500 }),
    CLS: Object.freeze({ good: 0.1, poor: 0.25 }),
    FCP: Object.freeze({ good: 1800, poor: 3000 }),
    TTFB: Object.freeze({ good: 800, poor: 1800 }),
});

/**
 * Rate a Web Vital value into good | needs-improvement | poor.
 */
export function rateWebVital(name, value) {
    const threshold = WEB_VITAL_THRESHOLDS[name];
    const num = Number(value);
    if (!threshold || !Number.isFinite(num)) {
        return 'unknown';
    }
    if (num <= threshold.good) return 'good';
    if (num <= threshold.poor) return 'needs-improvement';
    return 'poor';
}
