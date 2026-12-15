import test from 'node:test';
import assert from 'node:assert/strict';

import { CHART_DIALOG_TYPES, clampRecordIndex, horizontalPlotHeight, presentDialogConfig, resolveDialogAxes } from '../../resources/js/chart-dialog.js';

const barConfig = () => ({
    type: 'bar',
    data: { labels: ['Jan', 'Feb'], datasets: [{ label: 'Avg', data: [10, 20] }] },
    options: {
        scales: {
            x: { title: { text: 'Period' } },
            y: { title: { text: 'IDR / Kg' }, grid: { borderDash: [2, 3] } },
        },
        plugins: {
            tooltip: { enabled: false, external: () => 'page tooltip' },
            legend: { display: false, labels: { color: '#000' } },
        },
    },
});

test('the dialog offers bar, horizontal bar and line', () => {
    assert.deepEqual(CHART_DIALOG_TYPES, ['bar', 'barH', 'line']);
});

test('barH turns bars horizontal and swaps the value and category scales', () => {
    const presented = presentDialogConfig(barConfig(), { type: 'barH' });
    assert.equal(presented.options.indexAxis, 'y');
    assert.equal(presented.options.scales.x.title.text, 'IDR / Kg', 'the value axis keeps its title and dotted grid');
    assert.deepEqual(presented.options.scales.x.grid.borderDash, [2, 3]);
    assert.equal(presented.options.scales.y.title.text, 'Period');
    assert.equal(presented.options.interaction.axis, 'y');
});

test('the tooltip reads the active value axis through formatValue', () => {
    const formatValue = (value) => `Rp ${value}`;
    const vertical = presentDialogConfig(barConfig(), { type: 'bar', formatValue });
    const horizontal = presentDialogConfig(barConfig(), { type: 'barH', formatValue });
    const context = { dataset: { label: 'Avg' }, parsed: { x: 7, y: 42 } };

    assert.equal(vertical.options.plugins.tooltip.enabled, true);
    assert.equal(vertical.options.plugins.tooltip.external, undefined, 'the page tooltip is replaced in the dialog');
    assert.equal(vertical.options.plugins.tooltip.callbacks.label(context), ' Avg: Rp 42');
    assert.equal(horizontal.options.plugins.tooltip.callbacks.label(context), ' Avg: Rp 7');
});

test('bars get a square legend at the bottom; lines keep their point shapes', () => {
    const bar = presentDialogConfig(barConfig(), { type: 'bar' });
    assert.equal(bar.options.plugins.legend.display, true);
    assert.equal(bar.options.plugins.legend.position, 'bottom');
    assert.equal(bar.options.plugins.legend.align, 'center');
    assert.equal(bar.options.plugins.legend.labels.pointStyle, 'rect');
    assert.equal(bar.options.plugins.legend.labels.color, '#000', 'theme label color survives');

    const line = presentDialogConfig({ ...barConfig(), type: 'line' }, { type: 'line' });
    assert.equal(line.options.plugins.legend.labels.pointStyle, undefined);
    assert.equal(line.options.indexAxis, undefined);
});

test('barH on a line config stays a vertical line chart', () => {
    const presented = presentDialogConfig({ ...barConfig(), type: 'line' }, { type: 'barH' });
    assert.equal(presented.options.indexAxis, undefined);
    assert.equal(presented.options.scales.y.title.text, 'IDR / Kg');
});

test('the page config is never mutated and reduced motion turns animation off', () => {
    const config = barConfig();
    const snapshot = JSON.stringify(config);
    const presented = presentDialogConfig(config, { type: 'barH', reducedMotion: true });
    assert.equal(JSON.stringify(config), snapshot);
    assert.equal(presented.options.animation, false);
    assert.equal(presented.options.maintainAspectRatio, false);
    assert.equal(presentDialogConfig(barConfig(), { type: 'bar' }).options.animation, undefined);
});

test('an empty build presents nothing', () => {
    assert.equal(presentDialogConfig(null), null);
    assert.equal(presentDialogConfig(undefined), null);
});

test('record indexes clamp into the list', () => {
    assert.equal(clampRecordIndex(-1, 4), 0);
    assert.equal(clampRecordIndex(9, 4), 3);
    assert.equal(clampRecordIndex(2, 4), 2);
    assert.equal(clampRecordIndex(3, 0), 0);
    assert.equal(clampRecordIndex('x', 4), 0);
});

test('a long horizontal list gets one readable row per category', () => {
    assert.equal(horizontalPlotHeight(0), 0);
    assert.equal(horizontalPlotHeight(83, 1), 83 * 14 + 96);
    assert.equal(horizontalPlotHeight(3, 6), 3 * 44 + 96);
    assert.equal(horizontalPlotHeight(2, 20), 2 * 48 + 96, 'rows are capped');
});

test('ownTooltip keeps the page tooltip callbacks; barH adds room past the longest bar', () => {
    const config = barConfig();
    config.options.plugins.tooltip = { callbacks: { label: () => 'page label' } };
    config.options.layout = { padding: { top: 16 } };
    const presented = presentDialogConfig(config, { type: 'barH', ownTooltip: true });
    assert.equal(presented.options.plugins.tooltip.callbacks.label(), 'page label');
    assert.equal(presented.options.layout.padding.right, 16);
    assert.equal(presented.options.layout.padding.top, 16);
    assert.equal(config.options.layout.padding.right, undefined, 'page config untouched');
});

test('resolveDialogAxes forwards both record index and chart type to provider.axes', () => {
    const provider = {
        axes: (index, type) => (index === 0 && type !== 'line' ? [{ value: 'period' }, { value: 'material' }] : []),
    };
    assert.deepEqual(resolveDialogAxes(provider, 0, 'bar'), [{ value: 'period' }, { value: 'material' }]);
    assert.deepEqual(resolveDialogAxes(provider, 0, 'barH'), [{ value: 'period' }, { value: 'material' }]);
    assert.deepEqual(resolveDialogAxes(provider, 0, 'line'), []);
    assert.deepEqual(resolveDialogAxes(provider, 1, 'bar'), []);
    assert.deepEqual(resolveDialogAxes(null, 0, 'bar'), []);
});
