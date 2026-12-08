import test from 'node:test';
import assert from 'node:assert/strict';
import { themeQuartz } from 'ag-grid-community';
import {
    DENSITY_METRICS,
    STACKED_ROW_HEIGHTS,
    buildAdasiThemeParams,
    createAdasiAgTheme,
    extractStyleNonce,
    observeRootThemeAndDensity,
    resolveDensityKey,
    resolveDensityMetrics,
    resolveThemeMode,
    syncGridDensity,
} from '../../resources/js/grid/adasi-ag-theme.js';

test('buildAdasiThemeParams binds exclusively to ADASI CSS custom properties with zero raw hex colors', () => {
    for (const variant of ['index', 'detail']) {
        for (const mode of ['light', 'dark']) {
            const params = buildAdasiThemeParams({ variant, density: 'comfortable', mode });
            const serialized = JSON.stringify(params);

            assert.doesNotMatch(serialized, /#[0-9a-fA-F]{3,8}/, `Raw hex found in ${variant}/${mode} theme params`);
            assert.doesNotMatch(serialized, /gradient\(/i, `Decorative gradient found in ${variant}/${mode} theme params`);

            assert.equal(params.backgroundColor, 'var(--md-surface)');
            assert.equal(params.foregroundColor, 'var(--md-on-surface)');
            assert.equal(params.headerBackgroundColor, 'var(--ui-table-header-bg)');
            assert.equal(params.accentColor, 'var(--md-primary)');
            assert.equal(params.rowHoverColor, 'var(--ui-table-row-hover-bg)');
            assert.equal(params.selectedRowBackgroundColor, 'var(--md-primary-container)');
            assert.equal(params.pinnedRowBackgroundColor, 'var(--md-surface-container-low)');
            assert.equal(params.fontFamily, 'var(--ui-font-sans)');
            assert.equal(params.browserColorScheme, mode);

            // DESIGN.md §6.2 Hybrid Striping
            if (variant === 'index') {
                assert.equal(params.oddRowBackgroundColor, 'var(--ui-table-row-stripe-bg)');
            } else {
                assert.equal(params.oddRowBackgroundColor, 'var(--md-surface)');
            }
        }
    }
});

test('5-tier density metrics scale monotonically and match DESIGN.md §3.5', () => {
    const order = ['spacious', 'comfortable', 'balanced', 'compact', 'dense'];
    const rowHeights = order.map((tier) => DENSITY_METRICS[tier].rowHeight);
    const headerHeights = order.map((tier) => DENSITY_METRICS[tier].headerHeight);
    const floatingHeights = order.map((tier) => DENSITY_METRICS[tier].floatingFiltersHeight);

    assert.deepEqual(rowHeights, [44, 40, 36, 32, 28]);
    assert.deepEqual(headerHeights, [38, 34, 32, 30, 28]);
    assert.deepEqual(floatingHeights, [36, 34, 32, 30, 28]);

    assert.equal(resolveDensityKey({ dataset: { density: 'dense' } }), 'dense');
    assert.equal(resolveDensityKey({ dataset: { density: 'unknown' } }), 'comfortable');
    assert.equal(resolveDensityKey(null), 'comfortable');
    assert.deepEqual(resolveDensityMetrics('compact'), {
        rowHeight: 32,
        headerHeight: 30,
        floatingFiltersHeight: 30,
        spacing: 4,
    });
    assert.equal(resolveThemeMode({ dataset: { theme: 'dark' } }), 'dark');
    assert.equal(resolveThemeMode({ dataset: { theme: 'light' } }), 'light');
});

test('createAdasiAgTheme builds a valid AG Grid themeQuartz instance with CSS var params', () => {
    const theme = createAdasiAgTheme({
        themeBase: themeQuartz,
        variant: 'index',
        rootEl: { dataset: { density: 'compact', theme: 'dark' } },
    });

    assert.equal(typeof theme, 'object');
    assert.equal(typeof theme._getParamsCss, 'function');
    const css = theme._getParamsCss('test');
    assert.match(css, /--ag-background-color:[\s\S]*var\(--md-surface\)/);
    assert.match(css, /--ag-odd-row-background-color:[\s\S]*var\(--ui-table-row-stripe-bg\)/);
});

test('syncGridDensity updates geometry dynamically without recreating the grid', () => {
    const calls = [];
    let resetCount = 0;
    const fakeApi = {
        setGridOption(key, value) {
            calls.push([key, value]);
        },
        resetRowHeights() {
            resetCount += 1;
        },
    };

    const metrics = syncGridDensity(fakeApi, 'dense');
    assert.deepEqual(metrics, { rowHeight: 28, headerHeight: 28, floatingFiltersHeight: 28, spacing: 3 });
    assert.deepEqual(calls, [
        ['rowHeight', 28],
        ['headerHeight', 28],
        ['floatingFiltersHeight', 28],
    ]);
    assert.equal(resetCount, 1);
});

test('observeRootThemeAndDensity responds to attribute mutations and adasi:density-change events', () => {
    let observerCallback = null;
    let disconnected = false;
    const listeners = new Map();

    const fakeWin = {
        MutationObserver: class {
            constructor(cb) { observerCallback = cb; }
            observe() {}
            disconnect() { disconnected = true; }
        },
        addEventListener(type, fn) { listeners.set(type, fn); },
        removeEventListener(type, fn) {
            if (listeners.get(type) === fn) listeners.delete(type);
        },
    };

    const rootEl = { dataset: { density: 'comfortable', theme: 'light' } };
    const densityChanges = [];
    const themeChanges = [];

    const stop = observeRootThemeAndDensity({
        rootEl,
        win: fakeWin,
        onDensityChange: (key, metrics) => densityChanges.push({ key, rowHeight: metrics.rowHeight }),
        onThemeChange: (mode) => themeChanges.push(mode),
    });

    rootEl.dataset.density = 'compact';
    rootEl.dataset.theme = 'dark';
    observerCallback();

    assert.deepEqual(densityChanges, [{ key: 'compact', rowHeight: 32 }]);
    assert.deepEqual(themeChanges, ['dark']);

    // Workspace Shell custom event sync
    listeners.get('adasi:density-change')({ detail: { density: 'dense' } });
    assert.deepEqual(densityChanges, [
        { key: 'compact', rowHeight: 32 },
        { key: 'dense', rowHeight: 28 },
    ]);

    stop();
    assert.equal(disconnected, true);
    assert.equal(listeners.size, 0);
});

test('extractStyleNonce prefers meta[name="csp-nonce"] and falls back to script[nonce]', () => {
    const docWithMeta = {
        querySelector(sel) {
            if (sel === 'meta[name="csp-nonce"]') return { getAttribute: () => 'meta-nonce-123' };
            return null;
        },
    };
    assert.equal(extractStyleNonce(docWithMeta), 'meta-nonce-123');

    const docWithScript = {
        querySelector(sel) {
            if (sel === 'script[nonce], style[nonce]') return { nonce: 'script-nonce-456', getAttribute: () => 'script-nonce-456' };
            return null;
        },
    };
    assert.equal(extractStyleNonce(docWithScript), 'script-nonce-456');

    const docEmpty = { querySelector: () => null };
    assert.equal(extractStyleNonce(docEmpty), undefined);
});

test('STACKED_ROW_HEIGHTS scales monotonically across all 5 density tiers without clipping two-line cells', () => {
    const order = ['spacious', 'comfortable', 'balanced', 'compact', 'dense'];
    const stackedHeights = order.map((tier) => STACKED_ROW_HEIGHTS[tier]);
    assert.deepEqual(stackedHeights, [52, 48, 44, 40, 36]);

    for (const tier of order) {
        const single = resolveDensityMetrics(tier, { stacked: false });
        const stacked = resolveDensityMetrics(tier, { stacked: true });
        assert.equal(stacked.rowHeight, STACKED_ROW_HEIGHTS[tier]);
        assert.equal(stacked.rowHeight - single.rowHeight, 8);
        assert.equal(stacked.headerHeight, single.headerHeight);
        assert.equal(stacked.spacing, single.spacing);
    }

    const calls = [];
    const fakeApi = {
        setGridOption: (k, v) => calls.push([k, v]),
        resetRowHeights: () => calls.push(['resetRowHeights']),
    };
    const synced = syncGridDensity(fakeApi, 'dense', { stacked: true });
    assert.equal(synced.rowHeight, 36);
    assert.deepEqual(calls[0], ['rowHeight', 36]);
    assert.equal(buildAdasiThemeParams({ density: 'compact', stacked: true }).rowHeight, 40);
});
