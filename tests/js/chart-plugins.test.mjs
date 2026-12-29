import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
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
