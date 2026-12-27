import { VALID_ANALYTICS_EVENT_SET } from './constants.js';
import { hasConsent } from './consent.js';

/**
 * Mutable adapter registry so tests can inject a recording sink without mounting network endpoints.
 * @type {Array<(event: string, props: Record<string, unknown>) => void>}
 */
export const analyticsAdapters = [];

const ALLOWED_PROP_KEYS = new Set([
    'audience',
    'route_key',
    'surface',
    'tab_id',
    'ratio',
    'chart_id',
    'analytics_kind',
    'export_format',
    'metric',
    'value',
    'rating',
    'status',
    'code',
]);

/**
 * Strip any unknown keys or PII-shaped strings before dispatching to adapters.
 */
export function sanitizeTelemetryProps(rawProps) {
    if (!rawProps || typeof rawProps !== 'object') {
        return {};
    }
    const clean = {};
    for (const [key, val] of Object.entries(rawProps)) {
        if (!ALLOWED_PROP_KEYS.has(key)) continue;
        if (typeof val === 'number' && Number.isFinite(val)) {
            clean[key] = val;
        } else if (typeof val === 'boolean') {
            clean[key] = val;
        } else if (typeof val === 'string') {
            const trimmed = val.trim().slice(0, 64);
            if (/^[A-Za-z0-9._:/-]+$/.test(trimmed)) {
                clean[key] = trimmed;
            }
        }
    }
    return clean;
}

/**
 * Single best-effort, non-blocking entry point for field observability.
 */
export function track(event, props = {}) {
    if (!VALID_ANALYTICS_EVENT_SET.has(event)) {
        return false;
    }
    if (!hasConsent()) {
        return false;
    }
    const safeProps = sanitizeTelemetryProps(props);
    for (const adapter of analyticsAdapters) {
        if (typeof adapter !== 'function') continue;
        try {
            adapter(event, safeProps);
        } catch {
            // Best-effort: a failing adapter must never affect the caller or sibling adapters.
        }
    }
    return true;
}
