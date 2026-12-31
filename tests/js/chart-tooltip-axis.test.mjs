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
const { a11yPlugin, describeChart, formatChartNumber } = await import('../../resources/js/chart-theme.js');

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
        adasiReferenceLines: { id: 'adasiReferenceLines' },
        adasiCrosshairXY: { id: 'adasiCrosshairXY' },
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
        ['scorecard-delivery', await capture(scorecardMap.get('scorecard-delivery'), {
            data: { delivery_averages: [{ supplier_name: 'A', sample_n: 5, avg_days: 30, min_days: 15, max_days: 45 }] },
            meta: {},
        })],
        ['scorecard-detail-kpi', await capture(scorecardMap.get('scorecard-detail-kpi'), {
            data: { summary: { grade: 'A' }, kpi_breakdown: [{ key: 'price', label: 'Price', weight: 25, raw_score: 90, weighted_score: 22.5, is_available: true }] },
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
        ['operations-qc-defect-types', await capture(opsMap.get('operations-qc-defect-types'), {
            data: { defect_types: [{ code: 'rust', label: 'Rust', ng_qty: 5, material_count: 1, share_pct: 100 }] },
            meta: {},
        })],
        ['operations-finance-leadtime', await capture(opsMap.get('operations-finance-leadtime'), {
            data: { verification_lead_time: [{ label: 'Cashier', sample_n: 5, avg_days: 3, min_days: 1, max_days: 5 }] },
            meta: {},
        })],
    ];

    for (const [name, cfg] of cases) {
        assert.equal(cfg.options.indexAxis, 'y', `${name} must be horizontal`);
        assert.equal(cfg.options.interaction?.axis, 'y', `${name} must set interaction.axis = 'y'`);
        assert.deepEqual(hitTestHorizontalBars(cfg.options.interaction, { x: 650, y: 168 }), [4], `${name} must resolve hovered Y row`);
    }
});

test('NG units by defect type keep the order of the server, one colour, and say how much of the NG they cover', async () => {
    const renderers = new Map();
    registerOperations((kind, fn) => renderers.set(kind, fn));
    const scope = createMockElement();
    const frameEl = { ...createMockElement(), querySelector: (selector) => (selector === '[data-adasi-chart-scope]' ? scope : null) };
    let config = null;
    class MockChart { constructor(_canvas, chartConfig) { config = chartConfig; } }
    const draw = (payload) => renderers.get('operations-qc-defect-types')({
        frameEl, canvas: createMockElement(), Chart: MockChart, payload, kit: mockKit,
    });

    const drawn = await draw({
        data: {
            defect_types: [
                { code: 'hardness_composition', label: 'Hardness or composition', ng_qty: 7, material_count: 2, share_pct: 58.33 },
                { code: 'rust', label: 'Rust', ng_qty: 5, material_count: 1, share_pct: 41.67 },
            ],
        },
        meta: { scope: { total_ng_qty: 18, typed_ng_qty: 12 } },
    });

    assert.deepEqual(config.data.labels, ['Hardness or composition', 'Rust']);
    assert.deepEqual(config.data.datasets.map((set) => set.data), [[7, 5]]);
    assert.equal(Array.isArray(config.data.datasets[0].backgroundColor), false, 'the length of the bar ranks the types, not a second colour');
    const { title, label } = config.options.plugins.tooltip.callbacks;
    assert.equal(title([{ dataIndex: 0 }]), 'Hardness or composition');
    assert.deepEqual(label({ dataIndex: 0 }), [`NG Qty: 7 (${formatChartNumber(58.33)}%)`, 'NG Materials: 2']);
    assert.equal(describeChart({ config, data: config.data }), 'Total 12. Largest: Hardness or composition 7 (58%).');
    assert.equal(scope.textContent, 'Covers 12 of 18 NG units');
    assert.deepEqual(drawn.csvData().columns, ['Defect Type', 'NG Qty', 'NG Materials', 'Share %']);
    assert.deepEqual(drawn.csvData().rows, [['Hardness or composition', 7, 2, 58.33], ['Rust', 5, 1, 41.67]]);

    // On a phone the axis has too little room for a long name: two lines, not a name without its start.
    const axisLabel = (label, width) => config.options.scales.y.ticks.callback.call({ chart: { width }, getLabelForValue: () => label }, 0);
    assert.equal(axisLabel('Hardness or composition', 1088), 'Hardness or composition');
    assert.deepEqual(axisLabel('Hardness or composition', 326), ['Hardness or', 'composition']);
    assert.deepEqual(axisLabel('Bengkok atau tidak rata', 256), ['Bengkok atau', 'tidak rata']);
    assert.equal(axisLabel('Karat', 256), 'Karat');

    // A payload cached before this chart existed has no list yet.
    assert.deepEqual(await draw({ data: {}, meta: {} }), { empty: true });
    assert.deepEqual(await draw({ data: { defect_types: [] }, meta: { scope: { total_ng_qty: 6, typed_ng_qty: 0 } } }), { empty: true });
    assert.equal(scope.textContent, 'Covers 0 of 6 NG units');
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
