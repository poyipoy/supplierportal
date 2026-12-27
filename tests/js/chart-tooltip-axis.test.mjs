import test from 'node:test';
import assert from 'node:assert/strict';
import { Interaction } from 'chart.js';

globalThis.window ??= {
    location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test' },
    document: { documentElement: { dataset: {} } },
    matchMedia: () => ({ matches: true }),
    getComputedStyle: () => ({ getPropertyValue: () => '' }),
    addEventListener: () => {},
};
globalThis.document ??= {
    documentElement: { dataset: {} },
    querySelector: () => null,
    addEventListener: () => {},
};
globalThis.getComputedStyle ??= () => ({ getPropertyValue: () => '' });
globalThis.MutationObserver ??= class {
    observe() {}
    disconnect() {}
};

const { register: registerScorecard } = await import('../../resources/js/charts/renderers/scorecard.js');
const { register: registerOperations } = await import('../../resources/js/charts/renderers/operations.js');
const { a11yPlugin } = await import('../../resources/js/chart-theme.js');

function createMockElement() {
    return {
        dataset: {},
        style: {},
        options: [],
        value: 'all',
        hidden: false,
        textContent: '',
        closest: () => null,
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => {},
        replaceChildren: () => {},
        appendChild: () => {},
        setAttribute: () => {},
        dispatchEvent: () => {},
        contains: () => false,
    };
}

const mockKit = {
    plugins: {
        adasiDirectLabels: { id: 'adasiDirectLabels' },
        adasiWhiskerRange: { id: 'adasiWhiskerRange' },
        adasiCrosshairXY: { id: 'adasiCrosshairXY' },
        adasiParetoQuadrant: { id: 'adasiParetoQuadrant' },
        adasiTrajectoryArrows: { id: 'adasiTrajectoryArrows' },
    },
    buildTonalStackDatasets: () => [],
    renderGrayscaleLegend: () => {},
    ensureRadarController: async () => {},
};

/**
 * Simulate Chart.js Interaction.modes.index hit-testing on a horizontal bar chart.
 * Verifies hovering over row index 4 (bottom bar, shorter value) resolves to index 4,
 * NOT row index 0 (top bar, longer value whose X center is closer to cursor.x).
 */
function hitTestHorizontalBars(interactionOptions, cursor) {
    // Mirrors the user screenshot: 5 horizontal bars sorted highest (top) to lowest (bottom).
    const bars = [
        { x: 441, y: 40 },   // PT. Posco Indonesia (88.2)
        { x: 438, y: 72 },   // PT. Supplier Satu (87.7)
        { x: 438, y: 104 },  // PT. Krakatau Steel Intl (87.7)
        { x: 431, y: 136 },  // PT. Nippon Steel Trading (86.3)
        { x: 421, y: 168 },  // PT. Supplier Dua (84.2)
    ].map((center) => ({
        skip: false,
        getCenterPoint: () => center,
        inRange: (px, py) => Math.abs(py - center.y) <= 11 && px >= 0 && px <= center.x * 2,
    }));

    const meta = {
        index: 0,
        data: bars,
        _sorted: false,
        iScale: { axis: 'y' },
        controller: { _cachedMeta: { _sorted: false, iScale: { axis: 'y' } } },
    };
    const fakeChart = {
        canvas: {},
        chartArea: { left: 0, right: 1000, top: 0, bottom: 200 },
        getSortedVisibleDatasetMetas: () => [meta],
        getDatasetMeta: () => meta,
        isDatasetVisible: () => true,
        isPointInArea: () => true,
    };

    const hits = Interaction.modes.index(
        fakeChart,
        { type: 'mousemove', x: cursor.x, y: cursor.y, native: null },
        interactionOptions,
        false,
    );

    return hits.map((h) => h.index);
}

test('scorecard ranked horizontal bar tooltip & interaction match the hovered Y row', async () => {
    const map = new Map();
    registerScorecard((kind, fn) => map.set(kind, fn));

    let capturedConfig = null;
    class MockChart {
        constructor(_canvas, config) {
            capturedConfig = config;
        }
    }

    await map.get('scorecard-ranked')({
        frameEl: createMockElement(),
        canvas: createMockElement(),
        Chart: MockChart,
        payload: {
            data: {
                ranked_bars: [
                    { supplier_name: 'PT. Posco Indonesia', grade: 'A', total_score: 88.2, po_count: 5 },
                    { supplier_name: 'PT. Supplier Satu', grade: 'A', total_score: 87.7, po_count: 4 },
                    { supplier_name: 'PT. Krakatau Steel Intl', grade: 'A', total_score: 87.7, po_count: 4 },
                    { supplier_name: 'PT. Nippon Steel Trading', grade: 'A', total_score: 86.3, po_count: 3 },
                    { supplier_name: 'PT. Supplier Dua', grade: 'A', total_score: 84.2, po_count: 3 },
                ],
            },
            meta: { scope: { visible_count: 5, total_suppliers: 5, rated_count: 5 } },
        },
        kit: mockKit,
    });

    const interactionOpts = capturedConfig.options.interaction || { mode: 'index', intersect: false };
    const tooltipOpts = capturedConfig.options.plugins.tooltip;

    assert.equal(interactionOpts.axis, 'y', 'ranked bar interaction must track the Y category axis');
    assert.equal(tooltipOpts.axis, 'y', 'ranked bar tooltip must track the Y category axis');

    // Prove the underlying Chart.js defect: without axis:'y', hovering row 4 snaps to row 0!
    assert.deepEqual(hitTestHorizontalBars({ mode: 'index', intersect: false }, { x: 650, y: 168 }), [0]);

    // With axis:'y', cursor on the bottom bar (PT. Supplier Dua, y=168) hits index 4.
    assert.deepEqual(hitTestHorizontalBars(tooltipOpts, { x: 650, y: 168 }), [4]);
    assert.deepEqual(hitTestHorizontalBars(interactionOpts, { x: 650, y: 168 }), [4]);

    // Cursor on middle bar (PT. Krakatau Steel Intl, y=104) near left edge (x=50) hits index 2.
    assert.deepEqual(hitTestHorizontalBars(tooltipOpts, { x: 50, y: 104 }), [2]);
});

test('all other horizontal bar renderers in scorecard and operations bind interaction.axis to y', async () => {
    const scorecardMap = new Map();
    const opsMap = new Map();
    registerScorecard((kind, fn) => scorecardMap.set(kind, fn));
    registerOperations((kind, fn) => opsMap.set(kind, fn));

    const capture = async (fn, payload) => {
        let cfg = null;
        class MockChart { constructor(_c, c) { cfg = c; } }
        await fn({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload,
            kit: mockKit,
        });
        return cfg;
    };

    const cases = [
        ['scorecard-whisker', await capture(scorecardMap.get('scorecard-whisker'), {
            data: { delivery_whiskers: [{ supplier_name: 'A', sample_n: 5, mode: 'whisker', p10: 10, p25: 20, p50: 30, p75: 40, p90: 50 }] },
            meta: {},
        })],
        ['scorecard-detail-kpi', await capture(scorecardMap.get('scorecard-detail-kpi'), {
            data: { summary: { grade: 'A' }, kpi_breakdown: [{ key: 'price', label: 'Price', weight: 25, raw_score: 90, weighted_score: 22.5, is_available: true }] },
            meta: {},
        })],
        ['scorecard-detail-spread', await capture(scorecardMap.get('scorecard-detail-spread'), {
            data: { lead_time_spread: { delivery_days: { sample_n: 5, mode: 'whisker', p10: 1, p25: 2, p50: 3, p75: 4, p90: 5 } } },
            meta: {},
        })],
        ['operations-audit-sections', await capture(opsMap.get('operations-audit-sections'), {
            data: { sections: [{ code: 'S1', title: 'Quality', achievement_pct: 80, raw_score: 4, max_score: 5, scored_count: 1, criteria_count: 1, na_count: 0, is_low_coverage: false }] },
            meta: { scope: {} },
        })],
        ['operations-qc-top-ng', await capture(opsMap.get('operations-qc-top-ng'), {
            data: { top_ng_suppliers: [{ name: 'A', ng_qty: 10, good_qty: 90, defect_rate_pct: 10, inspection_count: 2 }] },
            meta: {},
        })],
        ['operations-finance-leadtime', await capture(opsMap.get('operations-finance-leadtime'), {
            data: { verification_lead_time: [{ label: 'Cashier', sample_n: 5, mode: 'whisker', p10: 1, p25: 2, p50: 3, p75: 4, p90: 5 }] },
            meta: {},
        })],
    ];

    for (const [name, cfg] of cases) {
        assert.equal(cfg.options.indexAxis, 'y', `${name} must be horizontal`);
        assert.equal(cfg.options.interaction?.axis, 'y', `${name} must set interaction.axis = 'y'`);
        assert.deepEqual(hitTestHorizontalBars(cfg.options.interaction, { x: 650, y: 168 }), [4], `${name} must resolve hovered Y row`);
    }
});

test('a11yPlugin.beforeInit defaults axis to y on horizontal charts when omitted', () => {
    const horizontalChart = {
        config: {
            options: {
                indexAxis: 'y',
                plugins: {
                    tooltip: { mode: 'index', intersect: false },
                },
            },
        },
    };
    a11yPlugin.beforeInit(horizontalChart);
    assert.equal(horizontalChart.config.options.interaction.axis, 'y');
    assert.equal(horizontalChart.config.options.plugins.tooltip.axis, 'y');

    const verticalChart = {
        config: {
            options: {
                plugins: { tooltip: { mode: 'index', intersect: false } },
            },
        },
    };
    a11yPlugin.beforeInit(verticalChart);
    assert.equal(verticalChart.config.options.interaction, undefined);
    assert.equal(verticalChart.config.options.plugins.tooltip.axis, undefined);
});
