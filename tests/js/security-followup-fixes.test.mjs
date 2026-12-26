import test from 'node:test';
import assert from 'node:assert/strict';
import { paymentForecastModule } from '../../resources/js/alpine/finance-ga.js';
import { adasiSavedViews } from '../../resources/js/alpine/auth-profile.js';

test('paymentForecastModule ignores stale out-of-order month responses and aborts superseded requests', async () => {
    const originalFetch = globalThis.fetch;
    const calls = [];
    const resolvers = [];

    globalThis.fetch = (url, options = {}) => {
        const idx = calls.length;
        calls.push({ url, signal: options.signal, aborted: false });
        options.signal?.addEventListener?.('abort', () => {
            calls[idx].aborted = true;
        });
        return new Promise((resolve) => {
            resolvers[idx] = resolve;
        });
    };

    try {
        const mod = paymentForecastModule({
            selectedMonth: '2026-10',
            forecastUrl: '/finance/forecast',
            weeklyData: [{ start: '2026-10-01', period_amount: 10, cumulative_amount: 10, count: 1 }],
            monthlyData: [],
        });
        mod.$el = { dataset: {}, children: [] };
        mod.init();

        const first = mod.changeMonth('2026-09');
        const second = mod.changeMonth('2026-11');

        assert.equal(calls.length, 2);
        assert.equal(calls[0].aborted, true);
        assert.equal(mod.isLoading, true);

        // Resolve newer request first.
        resolvers[1]({
            ok: true,
            json: async () => ({ weekly: [{ start: '2026-11-01', period_amount: 200, cumulative_amount: 200, count: 2 }] }),
        });
        await second;
        assert.equal(mod.isLoading, false);
        assert.equal(mod.weeklyData[0].start, '2026-11-01');

        // Stale request resolves later and must not overwrite newer data.
        resolvers[0]({
            ok: true,
            json: async () => ({ weekly: [{ start: '2026-09-01', period_amount: 99, cumulative_amount: 99, count: 9 }] }),
        });
        await first;
        assert.equal(mod.weeklyData[0].start, '2026-11-01');
        assert.equal(mod.isLoading, false);
        assert.equal(mod.loadError, false);
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('adasiSavedViews.confirmDelete blocks cross-origin URLs before sending CSRF token', async () => {
    const originalFetch = globalThis.fetch;
    let fetched = false;
    const toasts = [];
    globalThis.fetch = async () => {
        fetched = true;
        return { ok: true };
    };

    try {
        const cmp = adasiSavedViews({
            tableViews: [{ id: 1, name: 'External', delete_url: 'https://evil.example/delete' }],
            printDefaults: [],
            copy: { failed: 'Delete failed' },
        });
        cmp.$el = {
            dataset: {},
            children: [],
            ownerDocument: {
                querySelector: (sel) => (sel === 'meta[name="csrf-token"]' ? { content: 'secret-csrf' } : null),
                defaultView: {
                    location: { origin: 'https://portal.test' },
                    AdasiToast: { error: (msg) => toasts.push(msg), success: () => {} },
                },
            },
        };
        cmp.$dispatch = () => {};
        cmp.init();
        cmp.askDelete('view', 1, 'External', 'https://evil.example/delete');
        await cmp.confirmDelete();

        assert.equal(fetched, false);
        assert.deepEqual(toasts, ['Delete failed']);
        assert.equal(cmp.busy, false);
    } finally {
        globalThis.fetch = originalFetch;
    }
});
