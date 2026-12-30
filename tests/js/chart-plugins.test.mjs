import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { adasiCrosshairXY } from '../../resources/js/charts/plugins/crosshair-xy.js';
import { adasiReferenceLines } from '../../resources/js/charts/plugins/reference-lines.js';
import { adasiDirectLabels } from '../../resources/js/charts/plugins/direct-labels.js';
import { buildTonalStackDatasets, TONAL_ALPHAS } from '../../resources/js/charts/tonal-stack.js';
import { computeFallbackAnchorPosition } from '../../resources/js/charts/toolbar.js';

test('buildTonalStackDatasets applies grade hue + 6 tonal luminance steps + low-sample hatch', () => {
    let hatchCalls = 0;
    const datasets = buildTonalStackDatasets(
        [
            { grade: 'A', is_low_sample: false, weighted_kpis: { price: 24, quality: 19 } },
            { grade: 'C', is_low_sample: true, weighted_kpis: { price: 10, quality: 8 } },
        ],
        [
            { key: 'price', label: 'Price' },
            { key: 'quality', label: 'Quality' },
        ],
        {
            colors: { ok: '#198754', ng: '#B12B21', series1: '#1F5FA6', surface: '#FFFFFF' },
            hatch: (color) => {
                hatchCalls += 1;
                return `hatched(${color})`;
            },
        },
    );

    assert.equal(datasets.length, 2);
    assert.equal(TONAL_ALPHAS.length, 6);
    assert.equal(hatchCalls, 2);
    assert.match(datasets[0].backgroundColor[0], /^rgba\(25, 135, 84, 1\)$/);
    assert.match(datasets[0].backgroundColor[1], /^hatched\(rgba\(177, 43, 33, 1\)\)$/);
    assert.deepEqual(datasets[1].borderRadius, { topRight: 3, bottomRight: 3 });
});

test('computeFallbackAnchorPosition flips above trigger near bottom viewport edge', () => {
    const pos = computeFallbackAnchorPosition(
        { top: 760, bottom: 792, right: 980 },
        { width: 260, height: 120 },
        { width: 1024, height: 800 },
    );
    assert.equal(pos.top, 636);
    assert.equal(pos.left, 720);
});

test('adasiReferenceLines ignores null, empty-string, and boolean thresholds and draws valid SLA lines', () => {
    let strokeCalls = 0;
    const labelsDrawn = [];
    const mockCtx = {
        save() {},
        restore() {},
        beginPath() {},
        setLineDash() {},
        moveTo() {},
        lineTo() {},
        stroke() { strokeCalls += 1; },
        fillText(text) { labelsDrawn.push(text); },
    };
    const mockChart = {
        ctx: mockCtx,
        chartArea: { left: 20, right: 320, top: 10, bottom: 210 },
        scales: {
            x: { getPixelForValue: (v) => 20 + v * 2 },
        },
    };

    adasiReferenceLines.afterDatasetsDraw(mockChart, {}, {
        enabled: true,
        lines: [
            { value: null, label: 'Null SLA' },
            { value: '', label: 'Empty SLA' },
            { value: false, label: 'Bool SLA' },
            { value: 60, label: '60d SLA' },
            { value: 90, label: '90d SLA' },
        ],
    });

    assert.equal(strokeCalls, 2);
    assert.deepEqual(labelsDrawn, ['60d SLA', '90d SLA']);
});

test('adasiDirectLabels prints formatted labels beside horizontal bars and skips null values', () => {
    const drawn = [];
    const mockChart = {
        ctx: {
            save() {},
            restore() {},
            fillText(text, x, y) { drawn.push({ text, x, y }); },
        },
        chartArea: { left: 20, right: 300, top: 10, bottom: 160 },
        options: { indexAxis: 'y' },
        data: { datasets: [{ data: [32.5, null, 74.0] }] },
        isDatasetVisible: () => true,
        getDatasetMeta: () => ({
            data: [
                { x: 120, y: 40 },
                { x: 20, y: 72 },
                { x: 260, y: 104 },
            ],
        }),
    };

    adasiDirectLabels.afterDatasetsDraw(mockChart, {}, {
        enabled: true,
        mode: 'bar-values',
        totals: [32.5, null, 74.0],
        format: (v) => `${v.toFixed(1)} d`,
    });

    assert.deepEqual(drawn, [
        { text: '32.5 d', x: 126, y: 40 },
        { text: '74.0 d', x: 266, y: 104 },
    ]);
});

test('chart source guards prevent null reference_price coercion, bare iframe navigation, and invalid grid color token', () => {
    const pricingJs = fs.readFileSync('resources/js/charts/renderers/pricing.js', 'utf8');
    assert.doesNotMatch(pricingJs, /Number\.isFinite\(Number\(data\.reference_price\)\)/);
    assert.match(pricingJs, /const refPrice = toFiniteNumber\(data\.reference_price\)/);

    const operationsJs = fs.readFileSync('resources/js/charts/renderers/operations.js', 'utf8');
    assert.doesNotMatch(operationsJs, /window\.location\.assign\(row\.filter_url\)/);
    assert.match(operationsJs, /navigateChartUrl\(row\.filter_url/);

    const financeGaJs = fs.readFileSync('resources/js/alpine/finance-ga.js', 'utf8');
    assert.doesNotMatch(financeGaJs, /theme\.color\(['"]grid['"]\)/);
    assert.match(financeGaJs, /theme\.color\(['"]gridLine['"]\)/);

    const chartBlade = fs.readFileSync('resources/views/components/ui/chart.blade.php', 'utf8');
    assert.match(chartBlade, /popovertargetaction="toggle"/);
    assert.match(chartBlade, /id="\{\{ \$id \}\}" data-adasi-chart-custom/);
});

test('every Blade analytics-kind has a matching registered chart renderer', async () => {
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevGetComputedStyle = globalThis.getComputedStyle;
    globalThis.window ??= {
        location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test' },
        document: { documentElement: { dataset: {}, style: {} } },
        matchMedia: () => ({ matches: true }),
        getComputedStyle: () => ({ getPropertyValue: () => '' }),
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => {},
    };
    globalThis.document ??= {
        readyState: 'complete',
        documentElement: { dataset: {}, style: {} },
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => {},
        dispatchEvent: () => {},
    };
    globalThis.getComputedStyle ??= () => ({ getPropertyValue: () => '' });

    try {
        const [{ register: registerScorecard }, { register: registerPricing }, { register: registerOperations }] = await Promise.all([
            import('../../resources/js/charts/renderers/scorecard.js'),
            import('../../resources/js/charts/renderers/pricing.js'),
            import('../../resources/js/charts/renderers/operations.js'),
        ]);

        const registered = new Set();
        registerScorecard((kind) => registered.add(kind));
        registerPricing((kind) => registered.add(kind));
        registerOperations((kind) => registered.add(kind));

        const walkBlade = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
            const full = path.join(dir, entry.name);
            return entry.isDirectory() ? walkBlade(full) : (entry.name.endsWith('.blade.php') ? [full] : []);
        });

        const discovered = [];
        for (const file of walkBlade('resources/views')) {
            const src = fs.readFileSync(file, 'utf8');
            for (const match of src.matchAll(/(?<![a-z-])analytics-kind="([^"]+)"/g)) {
                if (match[1].includes('{')) continue;
                discovered.push({ file, kind: match[1] });
            }
        }

        assert.ok(discovered.length > 0, 'must find analytics-kind declarations in Blade views');
        for (const { file, kind } of discovered) {
            assert.ok(
                registered.has(kind),
                `${file} declares analytics-kind="${kind}" which has no registered renderer`,
            );
        }
    } finally {
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
        globalThis.getComputedStyle = prevGetComputedStyle;
    }
});

test('bootAnalyticsCharts fails visibly on unknown renderer and resizes deferred charts on content-visibility reveal', async () => {
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevFetch = globalThis.fetch;
    const prevRaf = globalThis.requestAnimationFrame;
    const prevCancelRaf = globalThis.cancelAnimationFrame;

    const dispatched = [];
    const createStubFrame = ({ kind, deferred = false }) => {
        const listeners = new Map();
        const progressEl = { hidden: true };
        const errorTextEl = { textContent: '' };
        const errorEl = {
            hidden: true,
            querySelector: (sel) => (sel === '[data-adasi-chart-error-text]' ? errorTextEl : null),
        };
        const emptyEl = { hidden: true };
        const plotEl = { hidden: false };
        const canvasEl = { id: `canvas-${kind}`, hidden: false, parentElement: plotEl };
        const pngBtn = { attrs: {}, setAttribute(k, v) { this.attrs[k] = v; } };
        const csvBtn = { attrs: {}, setAttribute(k, v) { this.attrs[k] = v; } };
        const frame = {
            isConnected: true,
            dataset: {
                analyticsEndpoint: '/analytics/test',
                analyticsKind: kind,
                errorFallback: 'Could not load chart.',
                ...(deferred ? { adasiChartDeferred: 'true' } : {}),
            },
            getBoundingClientRect: () => ({ top: 0 }),
            addEventListener(type, fn) {
                const list = listeners.get(type) || [];
                list.push(fn);
                listeners.set(type, list);
            },
            dispatch(type, event) {
                (listeners.get(type) || []).forEach((fn) => fn(event));
            },
            querySelector(sel) {
                if (sel === 'canvas') return canvasEl;
                if (sel === '[data-adasi-chart-progress]') return progressEl;
                if (sel === '[data-adasi-chart-error]') return errorEl;
                if (sel === '[data-adasi-chart-empty]') return emptyEl;
                if (sel === '[data-adasi-chart-plot]') return plotEl;
                return null;
            },
            querySelectorAll(sel) {
                if (sel === '[data-chart-action="export-png"]') return [pngBtn];
                if (sel === '[data-chart-action="export-csv"]') return [csvBtn];
                return [];
            },
        };
        return { frame, errorEl, errorTextEl, plotEl, canvasEl, pngBtn, csvBtn };
    };

    const docEl = { dataset: {}, style: { contentVisibility: 'visible' } };
    globalThis.window = {
        location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test' },
        innerHeight: 900,
        document: { documentElement: docEl },
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => {},
    };
    globalThis.document = {
        readyState: 'complete',
        documentElement: docEl,
        createElement: () => ({}),
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => {},
        dispatchEvent: (event) => dispatched.push(event),
    };
    globalThis.fetch = async () => ({
        ok: true,
        json: async () => ({ data: { rows: [1] } }),
    });
    globalThis.requestAnimationFrame = (fn) => {
        fn();
        return 1;
    };
    globalThis.cancelAnimationFrame = () => {};

    try {
        const { bootAnalyticsCharts, registerAnalyticsChartRenderer, destroyAnalyticsChart } = await import('../../resources/js/charts/index.js');

        // 1. Unknown analytics-kind must enter error state instead of silent blank ready state.
        const unknown = createStubFrame({ kind: 'unknown-missing-kind' });
        bootAnalyticsCharts({ querySelectorAll: () => [unknown.frame] });
        await new Promise((resolve) => setTimeout(resolve, 25));

        assert.equal(unknown.frame.dataset.chartState, 'error');
        assert.equal(unknown.errorEl.hidden, false);
        assert.equal(unknown.errorTextEl.textContent, 'Could not load chart.');
        assert.equal(unknown.plotEl.hidden, true);
        assert.equal(unknown.canvasEl.hidden, true);
        assert.equal(unknown.pngBtn.attrs['aria-disabled'], 'true');
        assert.equal(unknown.csvBtn.attrs['aria-disabled'], 'true');
        assert.ok(
            dispatched.some((e) => e.type === 'adasi:chart:failed' && e.detail?.kind === 'unknown-missing-kind'),
            'must dispatch adasi:chart:failed when renderer is missing',
        );
        destroyAnalyticsChart(unknown.frame);

        // 2. Deferred chart already mounted while offscreen must resize when content-visibility becomes visible.
        let resizeCalls = 0;
        registerAnalyticsChartRenderer('test-deferred-resize', async () => ({
            chart: {
                resize() { resizeCalls += 1; },
                destroy() {},
            },
        }));
        const deferred = createStubFrame({ kind: 'test-deferred-resize', deferred: true });
        bootAnalyticsCharts({ querySelectorAll: () => [deferred.frame] });
        // Second boot call on the same deferred frame must be a no-op (no duplicate listeners).
        bootAnalyticsCharts({ querySelectorAll: () => [deferred.frame] });
        await new Promise((resolve) => setTimeout(resolve, 25));

        assert.equal(deferred.frame.dataset.chartState, 'ready');
        deferred.frame.dispatch('contentvisibilityautostatechange', { skipped: true });
        assert.equal(resizeCalls, 0);
        deferred.frame.dispatch('contentvisibilityautostatechange', { skipped: false });
        assert.equal(resizeCalls, 1);
        destroyAnalyticsChart(deferred.frame);
        // After destroy, stale content-visibility events must not invoke resize.
        deferred.frame.dispatch('contentvisibilityautostatechange', { skipped: false });
        assert.equal(resizeCalls, 1);

        // 3. Pending offscreen deferred chart destroyed before mounting must cancel idle timer and never mount.
        let canceledTimeout = false;
        const prevClearTimeout = globalThis.clearTimeout;
        const prevSetTimeout = globalThis.setTimeout;
        let pendingMounts = 0;
        registerAnalyticsChartRenderer('test-pending-destroy', async () => {
            pendingMounts += 1;
            return { chart: { resize() {}, destroy() {} } };
        });
        globalThis.setTimeout = () => 999;
        globalThis.clearTimeout = (id) => {
            if (id === 999) canceledTimeout = true;
            return prevClearTimeout(id);
        };
        try {
            const offscreen = createStubFrame({ kind: 'test-pending-destroy', deferred: true });
            offscreen.frame.getBoundingClientRect = () => ({ top: 4000 });
            bootAnalyticsCharts({ querySelectorAll: () => [offscreen.frame] });
            bootAnalyticsCharts({ querySelectorAll: () => [offscreen.frame] });
            destroyAnalyticsChart(offscreen.frame);
            offscreen.frame.dispatch('contentvisibilityautostatechange', { skipped: false });
            assert.equal(canceledTimeout, true);
            assert.equal(pendingMounts, 0);
        } finally {
            globalThis.setTimeout = prevSetTimeout;
            globalThis.clearTimeout = prevClearTimeout;
        }

        // 4. Reload fetch failure preserves previously rendered plot; renderer throw after chart destroy hides dead canvas.
        let renderAttempt = 0;
        registerAnalyticsChartRenderer('test-reload-error', async () => {
            renderAttempt += 1;
            if (renderAttempt === 2) {
                throw new Error('Synthetic renderer crash');
            }
            return { chart: { resize() {}, destroy() {} } };
        });
        const reloadFrame = createStubFrame({ kind: 'test-reload-error' });
        bootAnalyticsCharts({ querySelectorAll: () => [reloadFrame.frame] });
        await new Promise((resolve) => setTimeout(resolve, 25));
        assert.equal(reloadFrame.frame.dataset.chartState, 'ready');
        assert.equal(reloadFrame.plotEl.hidden, false);

        // Network failure on reload keeps previous chart visible.
        const savedFetch = globalThis.fetch;
        globalThis.fetch = async () => ({ ok: false, status: 500 });
        reloadFrame.frame.dispatch('adasi:chart:reload', { detail: { bypassCache: true } });
        await new Promise((resolve) => setTimeout(resolve, 25));
        assert.equal(reloadFrame.frame.dataset.chartState, 'error');
        assert.equal(reloadFrame.plotEl.hidden, false, 'network error on reload must keep previous chart visible');

        // Renderer crash after destroying previous chart must hide the now-blank canvas.
        globalThis.fetch = savedFetch;
        reloadFrame.frame.dispatch('adasi:chart:reload', { detail: { bypassCache: true } });
        await new Promise((resolve) => setTimeout(resolve, 25));
        assert.equal(reloadFrame.frame.dataset.chartState, 'error');
        assert.equal(reloadFrame.plotEl.hidden, true, 'renderer crash after destroying old chart must hide blank plot');
        assert.equal(reloadFrame.canvasEl.hidden, true);
        destroyAnalyticsChart(reloadFrame.frame);
    } finally {
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
        globalThis.fetch = prevFetch;
        globalThis.requestAnimationFrame = prevRaf;
        globalThis.cancelAnimationFrame = prevCancelRaf;
    }
});

test('line chart renderers prevent bottom/edge clipping at zero baseline and keep clean y scale on all-zero series', async () => {
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevGetComputedStyle = globalThis.getComputedStyle;
    globalThis.window ??= {
        location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test' },
        document: { documentElement: { dataset: {}, style: {} } },
        matchMedia: () => ({ matches: true }),
        getComputedStyle: () => ({ getPropertyValue: () => '' }),
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => {},
    };
    globalThis.document ??= {
        readyState: 'complete',
        documentElement: { dataset: {}, style: {} },
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => {},
        dispatchEvent: () => {},
    };
    globalThis.getComputedStyle ??= () => ({ getPropertyValue: () => '' });

    try {
        const [{ register: registerScorecard }, { register: registerOperations }, { register: registerPricing }] = await Promise.all([
            import('../../resources/js/charts/renderers/scorecard.js'),
            import('../../resources/js/charts/renderers/operations.js'),
            import('../../resources/js/charts/renderers/pricing.js'),
        ]);
        const map = new Map();
        registerScorecard((k, fn) => map.set(k, fn));
        registerOperations((k, fn) => map.set(k, fn));
        registerPricing((k, fn) => map.set(k, fn));

        const makeFrame = (dataset = {}) => ({
            dataset: { ...dataset },
            style: {},
            closest: () => null,
            querySelector: () => null,
            querySelectorAll: () => [],
            addEventListener: () => {},
            replaceChildren: () => {},
            appendChild: () => {},
            setAttribute: () => {},
            dispatchEvent: () => {},
            contains: () => false,
        });
        const mockKit = {
            plugins: {
                adasiCrosshairXY: { id: 'adasiCrosshairXY' },
                adasiDirectLabels: { id: 'adasiDirectLabels' },
                adasiReferenceLines: { id: 'adasiReferenceLines' },
            },
        };
        const capture = async (kind, payload, frameDataset = {}) => {
            let cfg = null;
            class MockChart { constructor(_c, c) { cfg = c; } }
            await map.get(kind)({
                frameEl: makeFrame(frameDataset),
                canvas: makeFrame(),
                Chart: MockChart,
                payload,
                kit: mockKit,
            });
            return cfg;
        };

        // 1. Scorecard monthly trend: all-zero defect rate must not clip dots at 0% or emit 0.1%..1% ticks.
        const zeroTrend = await capture('scorecard-detail-trend', {
            data: {
                monthly_trend: [
                    { month: '2026-01', label: 'Jan 2026', defect_rate_pct: 0, avg_delivery_days: 14, shipment_count: 3 },
                    { month: '2026-02', label: 'Feb 2026', defect_rate_pct: 0, avg_delivery_days: 16, shipment_count: 4 },
                ],
            },
            meta: {},
        });
        assert.equal(zeroTrend.data.datasets[0].clip, false);
        assert.equal(zeroTrend.options.scales.x.offset, true);
        assert.ok(zeroTrend.options.scales.x.ticks.padding >= 8);
        assert.ok(zeroTrend.options.layout.padding.top >= 8);
        assert.equal(zeroTrend.options.scales.y.min, 0);
        assert.equal(zeroTrend.options.scales.y.suggestedMax, 5);
        assert.equal(zeroTrend.options.scales.y.grace, 0);

        // 2. Scorecard monthly trend: non-zero delivery days uses auto scale with 10% headroom.
        const deliveryTrend = await capture('scorecard-detail-trend', {
            data: {
                monthly_trend: [
                    { month: '2026-01', label: 'Jan 2026', defect_rate_pct: 0, avg_delivery_days: 14, shipment_count: 3 },
                    { month: '2026-02', label: 'Feb 2026', defect_rate_pct: 0, avg_delivery_days: 18, shipment_count: 4 },
                ],
            },
            meta: {},
        }, { detailTrendMetric: 'avg_delivery_days' });
        assert.equal(deliveryTrend.data.datasets[0].clip, false);
        assert.equal(deliveryTrend.options.scales.y.suggestedMax, undefined);
        assert.equal(deliveryTrend.options.scales.y.grace, '10%');

        // 3. QC monthly defect rate matches the same unclipped zero-baseline behavior.
        const qcZero = await capture('operations-qc-defect-rate', {
            data: {
                monthly_defect: [
                    { month: '2026-01', label: 'Jan 2026', good_qty: 50, ng_qty: 0, inspected_qty: 50, defect_rate_pct: 0 },
                ],
            },
            meta: { scope: {} },
        });
        assert.equal(qcZero.data.datasets[0].clip, false);
        assert.equal(qcZero.options.scales.x.offset, true);
        assert.ok(qcZero.options.scales.x.ticks.padding >= 8);
        assert.equal(qcZero.options.scales.y.suggestedMax, 5);

        // 4. Historical frontier line datasets disable clipping and pad x ticks.
        const frontier = await capture('pricing-frontier', {
            data: {
                points: [
                    { date: '2026-01-10', po_number: 'PO/01/2026/001', observed_price: 25000, frontier_best_price: 25000, is_new_best: true },
                ],
            },
            meta: { currency: 'IDR', scope: {} },
        });
        assert.equal(frontier.data.datasets[0].clip, false);
        assert.equal(frontier.data.datasets[1].clip, false);
        assert.equal(frontier.options.scales.x.offset, true);
        assert.ok(frontier.options.scales.x.ticks.padding >= 8);

        // 5. Purchasing PR inflow conversion line keeps clip:false and x tick clearance.
        const prInflow = await capture('operations-purchasing-pr-inflow', {
            data: {
                pr_inflow: [
                    { month: '2026-01', label: 'Jan 2026', pr_count: 5, converted_po_count: 0, conversion_rate_pct: 0 },
                ],
            },
            meta: { scope: {} },
        });
        assert.equal(prInflow.data.datasets[1].clip, false);
        assert.ok(prInflow.options.scales.x.ticks.padding >= 8);
    } finally {
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
        globalThis.getComputedStyle = prevGetComputedStyle;
    }
});

test('adasiCrosshairXY draws guides and bounded pills for exact zero-baseline points with sub-pixel rounding', () => {
    const rects = [];
    const labels = [];
    const mockCtx = {
        save() {},
        restore() {},
        beginPath() {},
        setLineDash() {},
        moveTo() {},
        lineTo() {},
        stroke() {},
        measureText: (txt) => ({ width: String(txt).length * 6 }),
        roundRect(x, y, w, h) { rects.push({ x, y, w, h }); },
        rect(x, y, w, h) { rects.push({ x, y, w, h }); },
        fill() {},
        fillText(txt) { labels.push(txt); },
    };
    const mockChart = {
        ctx: mockCtx,
        width: 400,
        height: 240,
        chartArea: { left: 48, right: 388, top: 10, bottom: 210 },
        scales: {
            x: { getValueForPixel: () => 0 },
            y: { getValueForPixel: () => 0 },
        },
        getActiveElements: () => [{ element: { x: 100, y: 210.4 } }],
    };

    adasiCrosshairXY.afterDatasetsDraw(mockChart, {}, {
        enabled: true,
        formatX: () => 'Jan 2026',
        formatY: () => '0.0%',
    });

    assert.deepEqual(labels, ['Jan 2026', '0.0%']);
    assert.equal(rects.length, 2);
    // X pill stays inside canvas height and clear below the 0% dot center.
    assert.ok(rects[0].y >= 216, `x pill y (${rects[0].y}) should sit clear below chartArea.bottom=210`);
    assert.ok(rects[0].y + rects[0].h <= mockChart.height, 'x pill must not overflow canvas bottom');
});
