import test from 'node:test';
import assert from 'node:assert/strict';
import { ANALYTICS_EVENTS, rateWebVital } from '../../resources/js/observability/constants.js';
import { hasConsent, setConsent } from '../../resources/js/observability/consent.js';
import { analyticsAdapters, sanitizeTelemetryProps, track } from '../../resources/js/observability/track.js';
import { createBeaconAdapter } from '../../resources/js/observability/beacon-adapter.js';

test('track enforces consent gate and canonical event allowlist', () => {
    analyticsAdapters.length = 0;
    const seen = [];
    analyticsAdapters.push((event, props) => seen.push({ event, props }));

    setConsent(false);
    assert.equal(hasConsent(), false);
    assert.equal(track(ANALYTICS_EVENTS.DASHBOARD_VIEW, { audience: 'finance' }), false);
    assert.equal(seen.length, 0);

    setConsent(true);
    assert.equal(track('unregistered_inline_event', { audience: 'finance' }), false);
    assert.equal(track(ANALYTICS_EVENTS.DASHBOARD_VIEW, { audience: 'finance', surface: 'flush' }), true);
    assert.equal(seen.length, 1);
    assert.deepEqual(seen[0], {
        event: 'dashboard_view',
        props: { audience: 'finance', surface: 'flush' },
    });

    setConsent(false);
    analyticsAdapters.length = 0;
});

test('track isolates adapter exceptions and scrubs PII/unknown properties', () => {
    analyticsAdapters.length = 0;
    const seen = [];
    analyticsAdapters.push(() => {
        throw new Error('broken adapter');
    });
    analyticsAdapters.push((event, props) => seen.push({ event, props }));

    setConsent(true);
    const ok = track(ANALYTICS_EVENTS.CHART_RENDERED, {
        chart_id: 'qcDefectRateChart',
        email: 'supplier@example.com',
        supplier_name: 'PT Secret Vendor',
        audience: 'qc',
    });

    assert.equal(ok, true);
    assert.equal(seen.length, 1);
    assert.deepEqual(seen[0].props, {
        chart_id: 'qcDefectRateChart',
        audience: 'qc',
    });

    assert.deepEqual(
        sanitizeTelemetryProps({ route_key: 'dashboard.purchasing', free_text: 'hello world', metric: 'LCP', value: 1200 }),
        { route_key: 'dashboard.purchasing', metric: 'LCP', value: 1200 },
    );

    setConsent(false);
    analyticsAdapters.length = 0;
});

test('beacon adapter batches via fetchLater and aborts prior pending beacon on new events', () => {
    const calls = [];
    const fakeTarget = {
        AbortController,
        fetchLater(url, init) {
            if (this !== fakeTarget) {
                throw new TypeError('Illegal invocation');
            }
            const record = { url, init, aborted: false, activated: false };
            init.signal?.addEventListener('abort', () => {
                record.aborted = true;
            });
            calls.push(record);
            return {
                get activated() {
                    return record.activated;
                },
            };
        },
    };

    const adapter = createBeaconAdapter({
        endpoint: '/telemetry/frontend',
        csrfToken: 'test-token',
        batchWindowMs: 10000,
        maxQueueSize: 50,
        target: fakeTarget,
    });

    adapter(ANALYTICS_EVENTS.DASHBOARD_VIEW, { audience: 'purchasing' });
    adapter(ANALYTICS_EVENTS.DASHBOARD_TAB_SWITCH, { tab_id: 'arrivals-tab' });

    assert.equal(calls.length, 2);
    assert.equal(calls[0].aborted, true);
    assert.equal(calls[1].aborted, false);
    assert.equal(calls[1].init.activateAfter, 10000);
    assert.equal(calls[1].init.headers['X-CSRF-TOKEN'], 'test-token');
    const body = JSON.parse(calls[1].init.body);
    assert.equal(body.events.length, 2);
    assert.equal(body.events[0].event, 'dashboard_view');
    assert.equal(body.events[1].event, 'dashboard_tab_switch');

    adapter.reset();
});

test('rateWebVital applies standard Core Web Vitals thresholds', () => {
    assert.equal(rateWebVital('LCP', 1800), 'good');
    assert.equal(rateWebVital('LCP', 3200), 'needs-improvement');
    assert.equal(rateWebVital('LCP', 4500), 'poor');
    assert.equal(rateWebVital('INP', 180), 'good');
    assert.equal(rateWebVital('CLS', 0.05), 'good');
    assert.equal(rateWebVital('CLS', 0.3), 'poor');
});
