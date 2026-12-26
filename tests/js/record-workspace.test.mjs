import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    bindPaneSplitter,
    clampPaneRatio,
    paneRatioForKey,
    paneRatioFromPointer,
} from '../../resources/js/splitter.js';
import {
    recordFillFooter,
    recordTabStorageKey,
    resolveHashTarget,
    resolveRecordFillHeight,
    resolveRecordGridHeight,
} from '../../resources/js/record-workspace.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

function mockElement(rect = { top: 0, height: 300 }) {
    const listeners = new Map();
    const attrs = new Map();
    const styles = new Map();
    const classes = new Set();
    return {
        dataset: {},
        attrs,
        styles,
        classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), contains: (c) => classes.has(c) },
        style: { setProperty: (k, v) => styles.set(k, v), removeProperty: (k) => styles.delete(k) },
        setAttribute: (k, v) => attrs.set(k, String(v)),
        getAttribute: (k) => attrs.get(k) ?? null,
        removeAttribute: (k) => attrs.delete(k),
        getBoundingClientRect: () => ({ top: rect.top, height: rect.height, bottom: rect.top + rect.height }),
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: (type) => listeners.delete(type),
        fire: (type, event = {}) => listeners.get(type)?.({ preventDefault() {}, ...event }),
        hasListener: (type) => listeners.has(type),
        setPointerCapture() {},
        hasPointerCapture: () => false,
    };
}

function mockWindow(store = new Map()) {
    return {
        localStorage: {
            getItem: (k) => (store.has(k) ? store.get(k) : null),
            setItem: (k, v) => store.set(k, String(v)),
            removeItem: (k) => store.delete(k),
        },
        requestAnimationFrame: (fn) => { fn(); return 1; },
        cancelAnimationFrame() {},
    };
}

test('clampPaneRatio rounds and clamps, falling back on junk', () => {
    assert.equal(clampPaneRatio(45.6, 20, 70, 40), 46);
    assert.equal(clampPaneRatio(5, 20, 70, 40), 20);
    assert.equal(clampPaneRatio(99, 20, 70, 40), 70);
    assert.equal(clampPaneRatio('abc', 20, 70, 40), 40);
});

test('paneRatioFromPointer measures from the first pane top over both panes', () => {
    assert.equal(paneRatioFromPointer({ clientY: 300, firstTop: 100, span: 400 }), 50);
    assert.equal(paneRatioFromPointer({ clientY: 300, firstTop: 100, span: 0 }), null);
});

test('paneRatioForKey maps arrows, Home, End and Enter', () => {
    const ctx = { ratio: 40, min: 20, max: 70, fallback: 40 };
    assert.equal(paneRatioForKey('ArrowUp', ctx), 35);
    assert.equal(paneRatioForKey('ArrowDown', { ...ctx, shiftKey: true }), 50);
    assert.equal(paneRatioForKey('Home', ctx), 20);
    assert.equal(paneRatioForKey('End', ctx), 70);
    assert.equal(paneRatioForKey('Enter', { ...ctx, ratio: 60 }), 40);
    assert.equal(paneRatioForKey('a', ctx), null);
});

test('bindPaneSplitter restores, resizes full 0..100 by keyboard, ignores/clears stored extremes, and syncs ARIA & inert', () => {
    const store = new Map([['adasi.pane.record.po.ratio', '55']]);
    const rootEl = mockElement();
    const splitterEl = mockElement();
    const firstEl = mockElement({ top: 100, height: 200 });
    const secondEl = mockElement({ top: 300, height: 200 });
    const announced = [];
    let enabled = true;
    const binding = bindPaneSplitter({
        rootEl,
        splitterEl,
        firstEl,
        secondEl,
        storageKey: 'record.po',
        cssVar: '--ui-record-top-ratio',
        isEnabled: () => enabled,
        announce: (r) => announced.push(r),
        windowRef: mockWindow(store),
    });

    assert.equal(binding.getRatio(), 55);
    assert.equal(rootEl.styles.get('--ui-record-top-ratio'), '55');
    assert.equal(splitterEl.getAttribute('aria-valuemin'), '0');
    assert.equal(splitterEl.getAttribute('aria-valuemax'), '100');
    assert.equal(splitterEl.getAttribute('aria-valuenow'), '55');
    assert.equal(splitterEl.getAttribute('aria-valuetext'), '55%');

    splitterEl.fire('keydown', { key: 'End' });
    assert.equal(binding.getRatio(), 100);
    assert.equal(store.has('adasi.pane.record.po.ratio'), false, '100% extreme must not stay persisted');
    assert.equal(secondEl.dataset.paneCollapsed, 'true');
    assert.equal(secondEl.getAttribute('inert'), '');
    assert.equal(firstEl.dataset.paneCollapsed, undefined);
    assert.equal(splitterEl.dataset.paneEdge, 'end');
    assert.deepEqual(announced, [100]);

    splitterEl.fire('keydown', { key: 'Home' });
    assert.equal(binding.getRatio(), 0);
    assert.equal(store.has('adasi.pane.record.po.ratio'), false, '0% extreme must not stay persisted');
    assert.equal(firstEl.dataset.paneCollapsed, 'true');
    assert.equal(firstEl.getAttribute('inert'), '');
    assert.equal(secondEl.dataset.paneCollapsed, undefined);
    assert.equal(secondEl.getAttribute('inert'), null);
    assert.equal(splitterEl.dataset.paneEdge, 'start');

    // Dropping below desktop breakpoint clears collapsed/inert/edge attributes without altering ratio.
    enabled = false;
    binding.sync();
    assert.equal(firstEl.dataset.paneCollapsed, undefined);
    assert.equal(firstEl.getAttribute('inert'), null);
    assert.equal(splitterEl.dataset.paneEdge, undefined);

    enabled = true;
    splitterEl.fire('dblclick');
    assert.equal(binding.getRatio(), 40);
    assert.equal(store.get('adasi.pane.record.po.ratio'), '40');

    binding.destroy();
    assert.equal(splitterEl.hasListener('keydown'), false);

    // Pre-stored 0 / 100 extremes are ignored on restore so users never start trapped.
    const trappedZeroStore = new Map([['adasi.pane.record.trapped.ratio', '0']]);
    const trappedBinding = bindPaneSplitter({
        rootEl: mockElement(),
        splitterEl: mockElement(),
        firstEl: mockElement({ top: 100, height: 200 }),
        secondEl: mockElement({ top: 300, height: 200 }),
        storageKey: 'record.trapped',
        windowRef: mockWindow(trappedZeroStore),
    });
    assert.equal(trappedBinding.getRatio(), 40);
    trappedBinding.destroy();

    // Explicit minRatio/maxRatio bounds remain respected when supplied.
    const boundedStore = new Map();
    const boundedSplitter = mockElement();
    const bounded = bindPaneSplitter({
        rootEl: mockElement(),
        splitterEl: boundedSplitter,
        firstEl: mockElement({ top: 100, height: 200 }),
        secondEl: mockElement({ top: 300, height: 200 }),
        minRatio: 20,
        maxRatio: 70,
        storageKey: 'record.bounded',
        windowRef: mockWindow(boundedStore),
    });
    boundedSplitter.fire('keydown', { key: 'End' });
    assert.equal(bounded.getRatio(), 70);
    assert.equal(boundedStore.get('adasi.pane.record.bounded.ratio'), '70');
    bounded.destroy();
});

test('bindPaneSplitter drags relative to the panes and ignores input while disabled', () => {
    const store = new Map();
    const rootEl = mockElement();
    const splitterEl = mockElement();
    let enabled = false;
    const binding = bindPaneSplitter({
        rootEl,
        splitterEl,
        firstEl: mockElement({ top: 100, height: 200 }),
        secondEl: mockElement({ top: 300, height: 200 }),
        storageKey: 'record.x',
        isEnabled: () => enabled,
        windowRef: mockWindow(store),
    });

    splitterEl.fire('keydown', { key: 'Home' });
    assert.equal(binding.getRatio(), 40, 'disabled splitter keeps the ratio');

    enabled = true;
    splitterEl.fire('pointerdown', { button: 0, pointerId: 1 });
    splitterEl.fire('pointermove', { clientY: 340 });
    splitterEl.fire('pointerup', { pointerId: 1 });
    assert.equal(binding.getRatio(), 60);
    assert.equal(store.get('adasi.pane.record.x.ratio'), '60');
});

test('resolveRecordFillHeight needs a desktop-sized window', () => {
    assert.equal(resolveRecordFillHeight({ viewportWidth: 1280, viewportHeight: 800, offsetTop: 0 }), 800);
    assert.equal(resolveRecordFillHeight({ viewportWidth: 1280, viewportHeight: 800, offsetTop: 44 }), 756);
    assert.equal(resolveRecordFillHeight({ viewportWidth: 700, viewportHeight: 800, offsetTop: 0 }), null);
    assert.equal(resolveRecordFillHeight({ viewportWidth: 1280, viewportHeight: 400, offsetTop: 0 }), null);
    assert.equal(resolveRecordFillHeight({ viewportWidth: 1280, viewportHeight: 600, offsetTop: 400 }), null);
});

test('resolveRecordGridHeight ends the grid at the pane bottom with a floor', () => {
    assert.equal(resolveRecordGridHeight({ hostBottom: 900, viewportTop: 500, footerHeight: 39 }), 360);
    assert.equal(resolveRecordGridHeight({ hostBottom: 520, viewportTop: 500 }), 160);
    assert.equal(resolveRecordGridHeight({ hostBottom: NaN, viewportTop: 500 }), null);
});

test('tab storage keys and hash targets', () => {
    assert.equal(recordTabStorageKey('purchasing.po', 'top'), 'adasi.record.purchasing.po.tab.top');
    assert.equal(recordTabStorageKey('purchasing.po', 'x'), 'adasi.record.purchasing.po.tab.bottom');
    assert.deepEqual(resolveHashTarget('#tab-po-lines'), { paneId: 'po-lines', elementId: null });
    assert.deepEqual(resolveHashTarget('#documents'), { paneId: null, elementId: 'documents' });
    assert.equal(resolveHashTarget('#"><img>'), null);
    assert.equal(resolveHashTarget(''), null);
});

test('a scroll region that is not a grid fills its pane, with no room kept for a grid footer', () => {
    const region = { getBoundingClientRect: () => ({ top: 400, bottom: 912 }), closest: () => null };
    assert.equal(recordFillFooter(region), 0);
    const grid = { getBoundingClientRect: () => ({ bottom: 940 }) };
    assert.equal(recordFillFooter({ ...region, closest: () => grid }), 28);

    const module = read('resources/js/record-workspace.js');
    assert.ok(module.includes("'.ui-ag-grid__viewport, [data-record-fill-scroll]'"));
    assert.ok(read('resources/views/claims/_ng-comparison.blade.php').includes('data-record-fill-scroll'));
});

test('record workspace markup carries the ARIA and hook contract', () => {
    const ws = read('resources/views/components/ui/record-workspace.blade.php');
    for (const hook of ['data-record-workspace', 'data-record-top', 'data-record-bottom', 'data-record-splitter', 'data-record-live', 'role="region"', 'orientation="horizontal"']) {
        assert.ok(ws.includes(hook), `record-workspace renders ${hook}`);
    }
    const pane = read('resources/views/components/ui/record-pane.blade.php');
    for (const hook of ['role="tabpanel"', 'aria-labelledby="{{ $id }}-tab"', 'data-record-pane', 'data-record-fill-pane']) {
        assert.ok(pane.includes(hook), `record-pane renders ${hook}`);
    }
    const module = read('resources/js/record-workspace.js');
    assert.doesNotMatch(module, /innerHTML|outerHTML|insertAdjacentHTML/);
});
