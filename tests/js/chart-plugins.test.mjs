import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { adasiParetoQuadrant, computeParetoFrontier } from '../../resources/js/charts/plugins/pareto-quadrant.js';
import { adasiWhiskerRange } from '../../resources/js/charts/plugins/whisker-range.js';
import { adasiTrajectoryArrows } from '../../resources/js/charts/plugins/trajectory-arrows.js';
import { placeLabels } from '../../resources/js/charts/plugins/direct-labels.js';
import { buildTonalStackDatasets, TONAL_ALPHAS } from '../../resources/js/charts/tonal-stack.js';
import { computeFallbackAnchorPosition } from '../../resources/js/charts/toolbar.js';

test('computeParetoFrontier excludes low-sample points and keeps monotonic frontier', () => {
    const pts = [
        { id: 'a', x: 100, y: 100, is_low_sample: true },
        { id: 'b', x: 65, y: 92, is_low_sample: false },
        { id: 'c', x: 75, y: 80, is_low_sample: false },
        { id: 'd', x: 85, y: 86, is_low_sample: false },
        { id: 'e', x: 92, y: 74, is_low_sample: false },
    ];
    const frontier = computeParetoFrontier(pts, { xDir: 'higher_is_better', yDir: 'higher_is_better' });
    assert.deepEqual(frontier.map((p) => p.id), ['b', 'd', 'e']);
});

test('placeLabels eliminates bounding-box collisions in a dense 40-point cluster', () => {
    const plotArea = { left: 40, right: 640, top: 20, bottom: 340 };
    const candidates = Array.from({ length: 40 }, (_, i) => ({
        text: `Supplier Steel Co ${i + 1}`,
        px: 280 + (i % 8) * 14,
        py: 140 + Math.floor(i / 8) * 14,
        width: 110,
        height: 14,
        priority: i < 5 ? 100 : 50,
    }));

    const placed = placeLabels(candidates, plotArea, { maxLabels: 8, padding: 3 });
    assert.ok(placed.length > 0 && placed.length <= 8);

    for (let i = 0; i < placed.length; i++) {
        const a = placed[i].box;
        assert.ok(a.x >= plotArea.left && a.x + a.w <= plotArea.right);
        assert.ok(a.y >= plotArea.top && a.y + a.h <= plotArea.bottom);
        for (let j = i + 1; j < placed.length; j++) {
            const b = placed[j].box;
            const overlaps = !(
                a.x + a.w <= b.x || b.x + b.w <= a.x || a.y + a.h <= b.y || b.y + b.h <= a.y
            );
            assert.equal(overlaps, false, `Labels ${i} and ${j} must not overlap`);
        }
    }
});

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

test('computeParetoFrontier ignores null, empty-string, and boolean coordinates instead of coercing to 0', () => {
    const pts = [
        { id: 'bad-null', x: null, y: 95, is_low_sample: false },
        { id: 'bad-empty', x: '', y: 99, is_low_sample: false },
        { id: 'bad-bool', x: false, y: 100, is_low_sample: false },
        { id: 'valid-low', x: 10, y: 80, is_low_sample: false },
        { id: 'valid-mid', x: 20, y: 92, is_low_sample: false },
    ];
    const frontier = computeParetoFrontier(pts, { xDir: 'lower_is_better', yDir: 'higher_is_better' });
    assert.deepEqual(frontier.map((p) => p.id), ['valid-low', 'valid-mid']);
});

test('chart plugins never treat null thresholds, medians, SLAs, or vector coordinates as 0', () => {
    let fillRectCalls = 0;
    let strokeCalls = 0;
    let arcCalls = 0;
    const mockCtx = {
        save() {},
        restore() {},
        beginPath() {},
        rect() {},
        clip() {},
        fillRect() { fillRectCalls += 1; },
        strokeRect() { strokeCalls += 1; },
        setLineDash() {},
        moveTo() {},
        lineTo() {},
        closePath() {},
        stroke() { strokeCalls += 1; },
        fill() {},
        arc() { arcCalls += 1; },
        fillText() {},
    };
    const mockChart = {
        ctx: mockCtx,
        chartArea: { left: 20, right: 320, top: 10, bottom: 210 },
        scales: {
            x: { getPixelForValue: (v) => 20 + v },
            y: { getPixelForValue: (v) => 210 - v },
        },
    };

    adasiParetoQuadrant.beforeDatasetsDraw(mockChart, {}, {
        enabled: true,
        thresholdX: null,
        thresholdY: null,
        frontierPoints: [{ x: null, y: 50 }, { x: '', y: 60 }],
        contextPoints: [{ x: null, y: 80 }],
    });
    // Only the single plot-ground fillRect runs; no quadrant rect, no Pareto stroke, no context dot.
    assert.equal(fillRectCalls, 1);
    assert.equal(strokeCalls, 0);
    assert.equal(arcCalls, 0);

    adasiWhiskerRange.afterDatasetsDraw(mockChart, {}, {
        enabled: true,
        slaLines: [{ value: null, label: 'Invalid SLA' }],
        rows: [{ mode: 'dots', raw_days: [null, ''], p50: null }],
    });
    assert.equal(strokeCalls, 0);
    assert.equal(arcCalls, 0);

    adasiTrajectoryArrows.beforeDatasetsDraw(mockChart, {}, {
        enabled: true,
        vectors: [{ from_x: null, from_y: 50, to_x: 80, to_y: 90, delta_score: 5 }],
    });
    assert.equal(strokeCalls, 0);
    assert.equal(arcCalls, 0);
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
